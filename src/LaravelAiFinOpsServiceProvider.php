<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ServiceProvider;
use Laravel\Ai\Events\AgentFailed;
use Laravel\Ai\Events\AgentPrompted;
use Laravel\Ai\Events\AgentStreamed;
use Laravel\Ai\Events\EmbeddingsGenerated;
use Laravel\Ai\Events\GeneratingEmbeddings;
use Laravel\Ai\Events\PromptingAgent;
use Laravel\Ai\Events\StepCompleted;
use Laravel\Ai\Events\StepFailed;
use Laravel\Ai\Events\StreamingAgent;
use Laravel\Ai\Events\ToolFailed;
use Laravel\Ai\Events\ToolInvoked;
use Padosoft\Iam\Contracts\Delegation\DelegationBudgetGuard;
use Padosoft\LaravelAiFinOps\Audit\AuditObserver;
use Padosoft\LaravelAiFinOps\Budgets\SpendCounters;
use Padosoft\LaravelAiFinOps\Console\CapturePricesCommand;
use Padosoft\LaravelAiFinOps\Console\CheckAlertsCommand;
use Padosoft\LaravelAiFinOps\Console\PruneLedgerCommand;
use Padosoft\LaravelAiFinOps\Console\ReportCommand;
use Padosoft\LaravelAiFinOps\Console\SyncPricesCommand;
use Padosoft\LaravelAiFinOps\Contracts\ActualCostResolver;
use Padosoft\LaravelAiFinOps\Contracts\CopilotProvider;
use Padosoft\LaravelAiFinOps\Contracts\GuardrailProvider;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Contracts\QualityScoreProvider;
use Padosoft\LaravelAiFinOps\Contracts\RunEventRecorder;
use Padosoft\LaravelAiFinOps\Contracts\TokenEstimator;
use Padosoft\LaravelAiFinOps\Contracts\UsageRecorder;
use Padosoft\LaravelAiFinOps\Copilot\NullCopilotProvider;
use Padosoft\LaravelAiFinOps\Delegation\LedgerDelegationBudgetGuard;
use Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException;
use Padosoft\LaravelAiFinOps\Guardrails\NullGuardrailProvider;
use Padosoft\LaravelAiFinOps\Ledger\DatabaseRunEventRecorder;
use Padosoft\LaravelAiFinOps\Ledger\DatabaseUsageRecorder;
use Padosoft\LaravelAiFinOps\Ledger\DeferredLedgerBuffer;
use Padosoft\LaravelAiFinOps\Metering\MeteringListener;
use Padosoft\LaravelAiFinOps\Metering\RunObserver;
use Padosoft\LaravelAiFinOps\Models\Budget;
use Padosoft\LaravelAiFinOps\Models\CostCenter;
use Padosoft\LaravelAiFinOps\Models\KillSwitch;
use Padosoft\LaravelAiFinOps\Models\Policy;
use Padosoft\LaravelAiFinOps\Models\PricingOverride;
use Padosoft\LaravelAiFinOps\Models\SpendApproval;
use Padosoft\LaravelAiFinOps\Models\SubscriptionWindow;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Padosoft\LaravelAiFinOps\Policies\EnforcementListener;
use Padosoft\LaravelAiFinOps\Pricing\Cost\ActualCostResolverManager;
use Padosoft\LaravelAiFinOps\Pricing\Cost\FalUnitCostResolver;
use Padosoft\LaravelAiFinOps\Pricing\Cost\HeuristicTokenEstimator;
use Padosoft\LaravelAiFinOps\Pricing\Cost\HttpUsageCaptureMiddleware;
use Padosoft\LaravelAiFinOps\Pricing\Cost\OpenRouterCostResolver;
use Padosoft\LaravelAiFinOps\Pricing\Cost\RawResponseCapture;
use Padosoft\LaravelAiFinOps\Pricing\Cost\TiktokenTokenEstimator;
use Padosoft\LaravelAiFinOps\Pricing\LiteLLMPricingSource;
use Padosoft\LaravelAiFinOps\Pricing\ManualPricingSource;
use Padosoft\LaravelAiFinOps\Pricing\OpenRouterPricingSource;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Routing\NullQualityScoreProvider;
use Padosoft\LaravelAiFinOps\Support\TraceContext;
use Throwable;
use Yethee\Tiktoken\EncoderProvider;

class LaravelAiFinOpsServiceProvider extends ServiceProvider
{
    private const CONFIG_PATH = __DIR__.'/../config/ai-finops.php';

    public function register(): void
    {
        $this->mergeConfigFrom(self::CONFIG_PATH, 'ai-finops');

        // Scoped (not singleton): reset at each request/job boundary so a worker
        // (Octane/Swoole/queue) never bleeds one run's trace/tenant into the next.
        $this->app->scoped(TraceContext::class);
        // Scoped like TraceContext: per-request/job buffer of captured provider cost.
        $this->app->scoped(RawResponseCapture::class);
        $this->app->singleton(UsageRecorder::class, DatabaseUsageRecorder::class);
        $this->app->singleton(RunEventRecorder::class, DatabaseRunEventRecorder::class);

        // Singleton, not bound per resolution: the observer keeps the in-flight
        // usage accumulator that lets a terminal failure be billed for the steps
        // that already completed. A fresh instance per event would lose it.
        $this->app->singleton(RunObserver::class);
        $this->app->singleton(FailureReporter::class);
        $this->app->singleton(SpendCounters::class);
        $this->app->singleton(DeferredLedgerBuffer::class);

        // Network price feeds read/write the PLATFORM pricing cache
        // (`pricing.cache_store`): one shared copy, never a per-tenant one.
        $this->app->singleton(LiteLLMPricingSource::class, fn ($app) => new LiteLLMPricingSource(
            $app->make(Factory::class), self::pricingCache($app), $app['config'],
        ));
        $this->app->singleton(OpenRouterPricingSource::class, fn ($app) => new OpenRouterPricingSource(
            $app->make(Factory::class), self::pricingCache($app), $app['config'],
        ));

        // Back-compat: the bare PricingSource binding stays the LiteLLM base.
        $this->app->singleton(PricingSource::class, fn ($app) => $app->make(LiteLLMPricingSource::class));

        // The manager owns every source; PricingRegistry resolves through it.
        $this->app->singleton(PricingSourceManager::class, fn ($app) => new PricingSourceManager([
            'litellm' => $app->make(LiteLLMPricingSource::class),
            'openrouter' => $app->make(OpenRouterPricingSource::class),
            'manual' => $app->make(ManualPricingSource::class),
        ], $app['config']));

        $this->app->singleton(PricingRegistry::class);

        // Token estimator (cost cascade case c): exact via optional yethee/tiktoken
        // when installed, else the zero-dependency heuristic.
        $this->app->singleton(TokenEstimator::class, function () {
            if (class_exists(EncoderProvider::class)) {
                return new TiktokenTokenEstimator;
            }

            return new HeuristicTokenEstimator;
        });

        // Actual-cost resolvers (cost cascade case a), routed per provider. Scoped so
        // the OpenRouter resolver reads the current request's RawResponseCapture.
        $this->app->scoped(ActualCostResolver::class, fn ($app) => new ActualCostResolverManager([
            'openrouter' => new OpenRouterCostResolver(
                $app->make(RawResponseCapture::class),
                $app['config'],
                $app->make(Factory::class),
            ),
            'fal' => new FalUnitCostResolver,
        ], $app['config']));

        // Seam for eval-harness quality scores; host binds a real adapter when wired.
        $this->app->singleton(
            QualityScoreProvider::class,
            NullQualityScoreProvider::class,
        );

        // Seam for pii-redactor / ai-act-compliance guardrails (toggle gated).
        $this->app->singleton(
            GuardrailProvider::class,
            NullGuardrailProvider::class,
        );

        // Seam for the FinOps copilot (laravel-ai-chat / AskMyDocs).
        $this->app->singleton(
            CopilotProvider::class,
            NullCopilotProvider::class,
        );

        // Seam for laravel-iam-agents budget-bounded delegation. Double-gated:
        // the toggle is an explicit host opt-in AND the contract must exist
        // (padosoft/laravel-iam-contracts installed). When bound, every RFC 8693
        // token exchange consults the ledger; a budgeted grant with NO guard bound
        // is refused by iam-agents itself (fail-closed on their side, not ours).
        if (interface_exists(DelegationBudgetGuard::class)
            && (bool) config('ai-finops.integrations.iam_delegation.enabled')) {
            $this->app->singleton(DelegationBudgetGuard::class, LedgerDelegationBudgetGuard::class);
        }
    }

    public function boot(): void
    {
        $migrations = __DIR__.'/../database/migrations';
        if (is_dir($migrations)) {
            $this->loadMigrationsFrom($migrations);
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                self::CONFIG_PATH => $this->app->configPath('ai-finops.php'),
            ], 'ai-finops-config');

            if (is_dir($migrations)) {
                $this->publishes([
                    $migrations => $this->app->databasePath('migrations'),
                ], 'ai-finops-migrations');
            }

            $this->commands([
                ReportCommand::class,
                PruneLedgerCommand::class,
                CheckAlertsCommand::class,
                CapturePricesCommand::class,
                SyncPricesCommand::class,
            ]);
        }

        $this->bootPriceSyncSchedule();

        if (! config('ai-finops.enabled', true)) {
            return;
        }

        $this->bootRoutes();
        $this->bootMeteringHook();
        $this->bootEnforcementHook();
        $this->bootAuditObservers();
        $this->bootActualCostCapture();
    }

    /**
     * Recover the provider's billed cost that laravel/ai discards: a global Http
     * handler middleware captures OpenRouter-shaped `usage.cost` into the scoped
     * RawResponseCapture — only for `actual_cost.hosts`, never on streams, only
     * JSON bodies. Opt-in; captures ONLY the usage/cost block, never content.
     * The capture is resolved lazily so it stays request-scoped (Octane-safe).
     */
    private function bootActualCostCapture(): void
    {
        if (! config('ai-finops.pricing.actual_cost.enabled', false)) {
            return;
        }

        $storeRaw = (bool) config('ai-finops.pricing.actual_cost.store_raw', false);
        $hosts = array_values((array) config('ai-finops.pricing.actual_cost.hosts', ['openrouter.ai']));

        Http::globalMiddleware(HttpUsageCaptureMiddleware::handler(
            fn () => $this->app->make(RawResponseCapture::class),
            $storeRaw,
            $hosts,
        ));
    }

    /** The cache store holding the downloaded price feeds (`pricing.cache_store`). */
    public static function pricingCache(Application $app): CacheRepository
    {
        $store = $app['config']->get('ai-finops.pricing.cache_store');

        return $app->make(CacheFactory::class)->store(is_string($store) && $store !== '' ? $store : null);
    }

    /**
     * Price feeds are refreshed ONLY by `ai-finops:sync-prices`, scheduled here on
     * `pricing.sync_cron` (the host just runs `schedule:run`). Opt out with
     * `pricing.schedule=false` and schedule the command yourself.
     */
    private function bootPriceSyncSchedule(): void
    {
        if (! config('ai-finops.pricing.schedule', true)) {
            return;
        }

        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('ai-finops:sync-prices')
                ->cron((string) config('ai-finops.pricing.sync_cron', '0 4 * * *'))
                ->withoutOverlapping();
        });
    }

    /**
     * laravel/ai events that other events extend. Laravel's dispatcher delivers an
     * event only to listeners of its exact class or of an interface it implements,
     * never to listeners of a parent class: a hook on the parent must be registered
     * on every subclass too.
     *
     * @var array<class-string, list<class-string>>
     */
    private const EVENT_SUBCLASSES = [
        PromptingAgent::class => [StreamingAgent::class],
        AgentPrompted::class => [AgentStreamed::class],
    ];

    /**
     * The event plus the subclasses laravel/ai dispatches instead of it (only the
     * ones that exist in the installed version).
     *
     * @param  class-string  $event
     * @return list<class-string>
     */
    public static function eventFamily(string $event): array
    {
        return array_values(array_filter(
            [$event, ...(self::EVENT_SUBCLASSES[$event] ?? [])],
            static fn (string $class): bool => class_exists($class),
        ));
    }

    /**
     * Register a laravel/ai listener that can never break the AI call: resolving
     * the handler or running it may fail, the failure is reported and swallowed.
     *
     * @param  class-string  $event
     * @param  class-string  $class
     */
    private function safeListen(Dispatcher $events, string $event, string $class, string $method, string $stage): void
    {
        $events->listen($event, function (object $payload) use ($class, $method, $stage): void {
            try {
                $this->app->make($class)->{$method}($payload);
            } catch (Throwable $e) {
                $this->app->make(FailureReporter::class)->report($stage, $e, ['event' => $payload::class]);
            }
        });
    }

    /** Observe governance models so mutations land in the audit log. */
    private function bootAuditObservers(): void
    {
        if (! config('ai-finops.audit.enabled', true)) {
            return;
        }

        foreach ([
            Budget::class,
            Policy::class,
            KillSwitch::class,
            CostCenter::class,
            SpendApproval::class,
            PricingOverride::class,
            SubscriptionWindow::class,
        ] as $model) {
            $model::observe(AuditObserver::class);
        }
    }

    /**
     * Register the single metering hook on the laravel/ai lifecycle. Guarded by
     * class_exists so the package works (metering becomes a manual no-op) when
     * laravel/ai is not installed.
     */
    private function bootMeteringHook(): void
    {
        if (! config('ai-finops.metering', true)) {
            return;
        }

        if (! config('ai-finops.hook.auto_register', true)) {
            return;
        }

        if (! class_exists(AgentPrompted::class)) {
            return;
        }

        $events = $this->app['events'];

        foreach (self::eventFamily(AgentPrompted::class) as $event) {
            $this->safeListen($events, $event, MeteringListener::class, 'handleAgentPrompted', 'metering');
        }
        $this->safeListen($events, EmbeddingsGenerated::class, MeteringListener::class, 'handleEmbeddingsGenerated', 'metering');

        $this->bootRunObserver($events);
    }

    /**
     * Register the run-shape hook. These events arrived in laravel/ai 0.11, so the
     * class_exists guard is what lets the package keep metering on 0.7 rather than
     * fatal on a missing event class.
     *
     * @param  Dispatcher  $events
     */
    private function bootRunObserver($events): void
    {
        if (! config('ai-finops.run_events.enabled', true)) {
            return;
        }

        if (! class_exists(StepCompleted::class)) {
            return;
        }

        $this->safeListen($events, StepCompleted::class, RunObserver::class, 'handleStepCompleted', 'run_events');
        $this->safeListen($events, StepFailed::class, RunObserver::class, 'handleStepFailed', 'run_events');
        $this->safeListen($events, ToolInvoked::class, RunObserver::class, 'handleToolInvoked', 'run_events');
        $this->safeListen($events, ToolFailed::class, RunObserver::class, 'handleToolFailed', 'run_events');
        $this->safeListen($events, AgentFailed::class, RunObserver::class, 'handleAgentFailed', 'run_events');

        // Releases the in-flight accumulator: a run that succeeded was already
        // billed as a whole by the metering listener.
        // Streamed runs end with AgentStreamed: without it their accumulator was never released.
        foreach (self::eventFamily(AgentPrompted::class) as $event) {
            $this->safeListen($events, $event, RunObserver::class, 'handleAgentPrompted', 'run_events');
        }
    }

    /**
     * Register pre-flight enforcement on the laravel/ai lifecycle. Kill switches
     * apply even when budget enforcement is off (the PolicyEngine decides), so this
     * is registered whenever the hook is active and laravel/ai is present.
     */
    private function bootEnforcementHook(): void
    {
        if (! config('ai-finops.hook.auto_register', true)) {
            return;
        }

        if (! class_exists(PromptingAgent::class)) {
            return;
        }

        $events = $this->app['events'];

        // A deliberate block (BudgetExceededException) must reach the caller; any
        // other error — even resolving the listener — fails open and is reported.
        // StreamingAgent (a subclass of PromptingAgent) is listened to explicitly:
        // without it streamed calls were never checked before reaching the provider.
        $hooks = [];
        foreach (self::eventFamily(PromptingAgent::class) as $event) {
            $hooks[$event] = 'handlePromptingAgent';
        }
        $hooks[GeneratingEmbeddings::class] = 'handleGeneratingEmbeddings';

        foreach ($hooks as $event => $method) {
            $events->listen($event, function (object $payload) use ($method): void {
                try {
                    $this->app->make(EnforcementListener::class)->{$method}($payload);
                } catch (BudgetExceededException $e) {
                    throw $e;
                } catch (Throwable $e) {
                    $this->app->make(FailureReporter::class)->report('enforcement', $e, ['event' => $payload::class]);
                }
            });
        }
    }

    private function bootRoutes(): void
    {
        if (! config('ai-finops.routes.enabled', true)) {
            return;
        }

        // 2.0: `routes.domain` pins every package route to one host (e.g. the
        // platform console) instead of answering on every domain of the app.
        $routes = __DIR__.'/../routes/api.php';
        if (is_file($routes) && ! ($this->app instanceof CachesRoutes && $this->app->routesAreCached())) {
            $domain = config('ai-finops.routes.domain');

            $router = $this->app['router'];
            $group = is_string($domain) && $domain !== '' ? ['domain' => $domain] : [];
            $router->group($group, $routes);
        }
    }
}
