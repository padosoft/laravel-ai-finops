<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Composer\InstalledVersions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Responses\Data\TextUsage;
use Laravel\Ai\Responses\Data\Usage;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Contracts\UsageRecorder;
use Padosoft\LaravelAiFinOps\Data\AiCallEnvelope;
use Padosoft\LaravelAiFinOps\Enums\BlockKind;
use Padosoft\LaravelAiFinOps\Events\MeteringFailed;
use Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException;
use Padosoft\LaravelAiFinOps\Metering\MeteringListener;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Padosoft\LaravelAiFinOps\Policies\PolicyEngine;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Tests\Support\ArrayPricingSource;
use Padosoft\LaravelAiFinOps\Tests\Support\BuildsLaravelAiEvents;
use Padosoft\LaravelAiFinOps\Tests\TestCase;
use RuntimeException;

/** 2.0 point 1 — laravel/ai ^1.6 and "metering never fails the AI call". */
class LaravelAiCompatibilityTest extends TestCase
{
    use BuildsLaravelAiEvents;
    use RefreshDatabase;

    public function test_composer_declares_laravel_ai_16_and_conflicts_with_older_versions(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__.'/../../../composer.json'), true);

        // require-dev is re-pinned by the CI matrix (1.6.* / ^1.6); the conflict is the contract.
        $this->assertSame('<1.6', $composer['conflict']['laravel/ai']);
        $this->assertTrue(version_compare(ltrim((string) InstalledVersions::getVersion('laravel/ai'), 'v'), '1.6.0', '>='));
    }

    public function test_text_usage_maps_input_output_cache_and_reasoning(): void
    {
        $tokens = $this->app->make(MeteringListener::class)->tokensFromUsage(
            new TextUsage(inputTokens: 1000, outputTokens: 200, cacheReadInputTokens: 300, cacheWriteInputTokens: 50, reasoningTokens: 40),
        );

        $this->assertSame(1000, $tokens->input);   // cache reads/writes are already inside
        $this->assertSame(200, $tokens->output);   // reasoning is already inside
        $this->assertSame(300, $tokens->cached);
        $this->assertSame(40, $tokens->reasoning);
    }

    public function test_plain_usage_and_unreported_counts_map_to_zero(): void
    {
        $listener = $this->app->make(MeteringListener::class);

        $plain = $listener->tokensFromUsage(new Usage(inputTokens: 10, outputTokens: 5));
        $this->assertSame([10, 5, 0, 0], [$plain->input, $plain->output, $plain->cached, $plain->reasoning]);

        $unreported = $listener->tokensFromUsage(new TextUsage(inputTokens: 7));
        $this->assertSame(0, $unreported->cached);
        $this->assertSame(0, $unreported->reasoning);
    }

    public function test_a_real_agent_prompted_event_is_metered_with_laravel_ai_16(): void
    {
        $this->app->instance(PricingSource::class, new ArrayPricingSource([
            'gpt-5.1' => ['input_cost_per_token' => 0.000001, 'output_cost_per_token' => 0.000002],
        ]));
        $this->app->forgetInstance(PricingSourceManager::class);
        $this->app->forgetInstance(PricingRegistry::class);

        event($this->agentPrompted('inv-16', 1000, 500));

        $row = UsageRecord::query()->sole();
        $this->assertSame('inv-16', $row->invocation_id);
        $this->assertSame(1000, $row->tokens_input);
        $this->assertSame(500, $row->tokens_output);
        $this->assertSame('0.00200000', (string) $row->cost_total);
    }

    public function test_a_failing_recorder_never_breaks_the_call_and_is_logged_counted_and_dispatched(): void
    {
        $this->app->instance(UsageRecorder::class, new class implements UsageRecorder
        {
            public function record(AiCallEnvelope $envelope): void
            {
                throw new RuntimeException('database is down');
            }
        });
        $this->app->forgetInstance(MeteringListener::class);

        Log::spy();
        Event::fake([MeteringFailed::class]);

        event($this->agentPrompted('inv-fail'));

        Event::assertDispatched(MeteringFailed::class, fn (MeteringFailed $e) => $e->stage === 'metering'
            && $e->context['invocation_id'] === 'inv-fail');
        Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context) => $message === 'ai-finops.metering.failed'
            && $context['exception'] === RuntimeException::class);
        $this->assertSame(1, $this->app->make(FailureReporter::class)->failures('metering'));
    }

    public function test_a_listener_that_cannot_even_be_resolved_does_not_reach_the_call(): void
    {
        $this->app->bind(MeteringListener::class, fn () => throw new RuntimeException('misconfigured'));

        event($this->agentPrompted('inv-unresolvable'));

        $this->assertSame(1, $this->app->make(FailureReporter::class)->failures('metering'));
    }

    public function test_enforcement_fails_open_on_infrastructure_errors(): void
    {
        $engine = $this->createStub(PolicyEngine::class);
        $engine->method('evaluate')->willThrowException(new RuntimeException('policies table unavailable'));
        $this->app->instance(PolicyEngine::class, $engine);

        event($this->promptingAgent());

        $this->assertSame(1, $this->app->make(FailureReporter::class)->failures('enforcement'));
    }

    public function test_a_deliberate_block_still_stops_the_call_with_a_typed_exception(): void
    {
        config(['ai-finops.kill_switch' => true]);

        try {
            event($this->promptingAgent());
            $this->fail('The kill switch should have blocked the call.');
        } catch (BudgetExceededException $e) {
            $this->assertSame(BlockKind::KillSwitch, $e->kind);
            $this->assertTrue($e->isKillSwitch());
            $this->assertSame(402, $e->getStatusCode());
        }
    }
}
