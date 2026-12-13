<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Policies;

use Laravel\Ai\Events\GeneratingEmbeddings;
use Laravel\Ai\Events\PromptingAgent;
use Padosoft\LaravelAiFinOps\Data\AiCallEnvelope;
use Padosoft\LaravelAiFinOps\Enums\Modality;
use Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Padosoft\LaravelAiFinOps\Support\TenantResolver;
use Padosoft\LaravelAiFinOps\Support\TraceContext;
use Throwable;

/**
 * Pre-flight enforcement on the laravel/ai lifecycle. Evaluates kill switches and
 * hard budgets BEFORE the provider call; a Block throws BudgetExceededException
 * (HTTP 402), aborting the call.
 *
 * 2.0:
 *  - the envelope carries the same attribution the metering hook records — tenant,
 *    user, purpose, cost center and agent step from the ambient TraceContext first,
 *    then the resolvers — so tenant/user/purpose budgets match pre-flight too;
 *  - only a deliberate block stops the call. Any other error (DB down, a broken
 *    resolver) is reported via FailureReporter and the call proceeds (fail-open).
 */
class EnforcementListener
{
    public function __construct(
        private readonly PolicyEngine $engine,
        private readonly TenantResolver $tenants,
        private readonly TraceContext $trace,
        private readonly FailureReporter $failures,
    ) {}

    public function handlePromptingAgent(PromptingAgent $event): void
    {
        $this->guarded($event->invocationId, fn () => $this->envelope(
            $event->invocationId,
            $this->providerName($event->prompt->provider ?? null),
            (string) ($event->prompt->model ?? 'unknown'),
            Modality::Text,
        ));
    }

    public function handleGeneratingEmbeddings(GeneratingEmbeddings $event): void
    {
        $this->guarded($event->invocationId, fn () => $this->envelope(
            $event->invocationId,
            $this->providerName($event->provider),
            $event->model,
            Modality::Embedding,
        ));
    }

    public function enforce(AiCallEnvelope $envelope): void
    {
        $decision = $this->engine->evaluate($envelope);

        // Block and RequireApproval halt the call; Downgrade/Throttle/Queue are advisory
        // (surfaced via diagnostics/estimate; auto-application is a pipeline follow-up).
        if ($decision->halts()) {
            throw BudgetExceededException::fromDecision($decision, $envelope->tenantId);
        }
    }

    /** The ambient attribution of the call about to run. */
    public function envelope(string $invocationId, string $provider, string $model, Modality $modality): AiCallEnvelope
    {
        return new AiCallEnvelope(
            traceId: $this->trace->traceId() ?? $invocationId,
            provider: $provider,
            model: $model,
            modality: $modality,
            tenantId: $this->trace->tenantId() ?? $this->tenants->resolve(),
            userId: $this->trace->userId() ?? $this->tenants->resolveUser(),
            costCenter: $this->trace->costCenter(),
            agentStep: $this->trace->agentStep(),
            purposeTag: $this->trace->purposeTag(),
            delegationGrantId: $this->trace->delegationGrantId(),
            invocationId: $invocationId,
            keySource: $this->trace->keySource(),
        );
    }

    /** @param callable():AiCallEnvelope $build */
    private function guarded(string $invocationId, callable $build): void
    {
        try {
            $this->enforce($build());
        } catch (BudgetExceededException $e) {
            throw $e; // the one exception that is meant to stop the call
        } catch (Throwable $e) {
            $this->failures->report('enforcement', $e, ['invocation_id' => $invocationId]);
        }
    }

    private function providerName(mixed $provider): string
    {
        if (is_string($provider) && $provider !== '') {
            return $provider;
        }

        if (is_object($provider) && method_exists($provider, 'name')) {
            try {
                return (string) $provider->name();
            } catch (Throwable) {
                return 'unknown';
            }
        }

        return 'unknown';
    }
}
