<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Events\PromptingAgent;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException;
use Padosoft\LaravelAiFinOps\Models\Budget;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Support\TraceContext;
use Padosoft\LaravelAiFinOps\Tests\Support\ArrayPricingSource;
use Padosoft\LaravelAiFinOps\Tests\Support\BuildsLaravelAiEvents;
use Padosoft\LaravelAiFinOps\Tests\TestCase;
use ReflectionClass;

/**
 * 2.0.1 — laravel/ai dispatches subclasses for streams (StreamingAgent extends
 * PromptingAgent, AgentStreamed extends AgentPrompted) and Laravel's dispatcher
 * does not deliver an event to listeners of its parent class.
 */
class StreamingEventsTest extends TestCase
{
    use BuildsLaravelAiEvents;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(PricingSource::class, new ArrayPricingSource([
            'gpt-5.1' => ['input_cost_per_token' => 0.000001, 'output_cost_per_token' => 0.000002],
        ]));
        $this->app->forgetInstance(PricingSourceManager::class);
        $this->app->forgetInstance(PricingRegistry::class);
    }

    public function test_a_hard_budget_blocks_a_streamed_call_before_the_provider(): void
    {
        Budget::create([
            'name' => 'acme cap', 'scope_type' => 'tenant', 'scope_id' => 'acme',
            'limit_amount' => 0.000001, 'currency' => 'USD', 'period' => 'monthly', 'hard' => true,
        ]);
        $trace = $this->app->make(TraceContext::class);
        $trace->within(['tenant_id' => 'acme'], fn () => event($this->agentPrompted('inv', 10, 10)));

        $this->expectException(BudgetExceededException::class);
        $trace->within(['tenant_id' => 'acme'], fn () => event($this->streamingAgent()));
    }

    public function test_every_laravel_ai_subclass_event_is_listened_to_when_its_parent_is(): void
    {
        $events = $this->app['events'];
        $directory = dirname((string) (new ReflectionClass(PromptingAgent::class))->getFileName());
        $checked = 0;

        foreach (glob($directory.'/*.php') ?: [] as $file) {
            $class = 'Laravel\\Ai\\Events\\'.basename($file, '.php');
            if (! class_exists($class)) {
                continue;
            }
            $parent = get_parent_class($class);
            if ($parent === false || ! $events->hasListeners($parent)) {
                continue;
            }
            $checked++;
            $this->assertTrue($events->hasListeners($class), "{$parent} has listeners but its subclass {$class} has none: Laravel never delivers {$class} to {$parent} listeners.");
        }

        $this->assertGreaterThanOrEqual(2, $checked, 'Expected at least PromptingAgent and AgentPrompted to be hooked.');
    }
}
