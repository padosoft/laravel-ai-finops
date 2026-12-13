<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Auth\GenericUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Enums\Modality;
use Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException;
use Padosoft\LaravelAiFinOps\Models\Budget;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Policies\EnforcementListener;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Support\TraceContext;
use Padosoft\LaravelAiFinOps\Tests\Support\ArrayPricingSource;
use Padosoft\LaravelAiFinOps\Tests\Support\BuildsLaravelAiEvents;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/** 2.0 point 6 — user id and TraceContext feed the pre-flight budget check too. */
class PreflightContextTest extends TestCase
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

    private function hardBudget(string $scope, string $id): Budget
    {
        return Budget::create([
            'name' => "{$scope} cap", 'scope_type' => $scope, 'scope_id' => $id,
            'limit_amount' => 0.000001, 'currency' => 'USD', 'period' => 'monthly', 'hard' => true,
        ]);
    }

    private function trace(): TraceContext
    {
        return $this->app->make(TraceContext::class);
    }

    private function assertBlocked(callable $call): BudgetExceededException
    {
        try {
            $call();
        } catch (BudgetExceededException $e) {
            $this->assertTrue($e->isBudget());

            return $e;
        }

        $this->fail('The call should have been blocked by the budget.');
    }

    public function test_a_user_budget_blocks_when_the_user_comes_from_the_trace_context(): void
    {
        $budget = $this->hardBudget('user', 'u-1');

        // Spend recorded for u-1 by the metering hook...
        $this->trace()->within(['user_id' => 'u-1'], fn () => event($this->agentPrompted('inv-u1', 100, 100)));
        $this->assertSame('u-1', UsageRecord::query()->sole()->user_id);

        // ...is enforced pre-flight for the same user, and nobody else.
        $e = $this->assertBlocked(fn () => $this->trace()->within(['user_id' => 'u-1'], fn () => event($this->promptingAgent())));
        $this->assertSame($budget->id, $e->budgetId);

        $this->trace()->within(['user_id' => 'u-2'], fn () => event($this->promptingAgent()));
        $this->addToAssertionCount(1);
    }

    public function test_the_authenticated_user_is_used_when_no_resolver_is_configured(): void
    {
        Auth::setUser(new GenericUser(['id' => 42]));

        $envelope = $this->app->make(EnforcementListener::class)->envelope('inv', 'openai', 'gpt-5.1', Modality::Text);

        $this->assertSame(42, $envelope->userId);
    }

    public function test_a_configured_user_resolver_wins_over_auth(): void
    {
        config(['ai-finops.users.resolver' => fn () => 'staff-7']);
        Auth::setUser(new GenericUser(['id' => 42]));
        $this->hardBudget('user', 'staff-7');

        event($this->agentPrompted('inv', 10, 10));
        $this->assertSame('staff-7', UsageRecord::query()->sole()->user_id);

        $this->assertBlocked(fn () => event($this->promptingAgent()));
    }

    public function test_purpose_and_tenant_from_the_trace_context_match_preflight(): void
    {
        $this->hardBudget('purpose', 'assistant');

        $this->trace()->within(['purpose_tag' => 'assistant'], fn () => event($this->agentPrompted('inv', 10, 10)));
        $this->assertBlocked(fn () => $this->trace()->within(['purpose_tag' => 'assistant'], fn () => event($this->promptingAgent())));

        // Another feature of the same app is not affected.
        $this->trace()->within(['purpose_tag' => 'insights'], fn () => event($this->promptingAgent()));

        $this->hardBudget('tenant', 'acme');
        $this->trace()->within(['tenant_id' => 'acme'], fn () => event($this->agentPrompted('inv2', 10, 10)));
        $e = $this->assertBlocked(fn () => $this->trace()->within(['tenant_id' => 'acme'], fn () => event($this->promptingAgent())));
        $this->assertSame('acme', $e->tenantId);
    }
}
