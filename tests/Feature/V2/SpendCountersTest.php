<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelAiFinOps\Contracts\UsageRecorder;
use Padosoft\LaravelAiFinOps\Data\AiCallEnvelope;
use Padosoft\LaravelAiFinOps\Data\CostBreakdown;
use Padosoft\LaravelAiFinOps\Enums\BlockKind;
use Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException;
use Padosoft\LaravelAiFinOps\Models\Budget;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Support\TraceContext;
use Padosoft\LaravelAiFinOps\Tests\Support\BuildsLaravelAiEvents;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/** 2.0 point 5 — budget spend from atomic per-period counters + composite indexes. */
class SpendCountersTest extends TestCase
{
    use BuildsLaravelAiEvents;
    use RefreshDatabase;

    private function budget(array $attributes = []): Budget
    {
        return Budget::create([
            'name' => 'Acme monthly', 'scope_type' => 'tenant', 'scope_id' => 'acme',
            'limit_amount' => 10.0, 'currency' => 'USD', 'period' => 'monthly', 'hard' => true,
            ...$attributes,
        ]);
    }

    private function meter(float $cost, string $tenant = 'acme'): void
    {
        $this->app->make(UsageRecorder::class)->record(new AiCallEnvelope(
            traceId: 'call', provider: 'openai', model: 'gpt-5.1',
            cost: new CostBreakdown(total: $cost, currency: 'USD'), tenantId: $tenant,
        ));
    }

    private function counters()
    {
        return DB::table('ai_finops_spend_counters');
    }

    public function test_each_metered_call_increments_the_period_counter(): void
    {
        $budget = $this->budget();

        $this->meter(2.0);
        $this->meter(2.0);
        $this->meter(2.0);
        $this->meter(5.0, 'other-tenant');

        $row = $this->counters()->where(['scope_type' => 'tenant', 'scope_id' => 'acme'])->sole();
        $this->assertEqualsWithDelta(6.0, (float) $row->amount, 1e-9);
        $this->assertSame(3, (int) $row->calls);
        $this->assertEqualsWithDelta(6.0, $budget->spend(), 1e-9);
    }

    public function test_the_hot_path_reads_one_counter_row_instead_of_summing_the_ledger(): void
    {
        $budget = $this->budget();
        $this->meter(1.0);

        DB::enableQueryLog();
        $budget->spend();
        $queries = collect(DB::getQueryLog())->pluck('query')->map(fn ($q) => strtolower($q));

        $this->assertCount(1, $queries);
        $this->assertFalse($queries->contains(fn ($q) => str_contains($q, 'sum(')));
        $this->assertTrue($queries->contains(fn ($q) => str_contains($q, 'ai_finops_spend_counters')));
    }

    public function test_a_new_counter_is_seeded_once_from_the_ledger(): void
    {
        UsageRecord::create(['trace_id' => 'old', 'provider' => 'openai', 'model' => 'm', 'tenant_id' => 'acme', 'cost_total' => 4.0, 'currency' => 'USD', 'created_at' => now()]);
        UsageRecord::create(['trace_id' => 'last-month', 'provider' => 'openai', 'model' => 'm', 'tenant_id' => 'acme', 'cost_total' => 50.0, 'currency' => 'USD', 'created_at' => now()->subMonthNoOverflow()->startOfMonth()]);

        $budget = $this->budget();

        $this->assertEqualsWithDelta(4.0, $budget->spend(), 1e-9);
        $this->meter(1.0);
        $this->assertEqualsWithDelta(5.0, $budget->spend(), 1e-9);
    }

    public function test_budgets_sharing_scope_and_period_share_one_counter(): void
    {
        $this->budget();
        $this->budget(['name' => 'Acme soft', 'hard' => false, 'limit_amount' => 3]);

        $this->meter(2.0);

        $this->assertSame(1, $this->counters()->count());
        $this->assertEqualsWithDelta(2.0, (float) $this->counters()->value('amount'), 1e-9);
    }

    public function test_a_reenabled_budget_reseeds_its_counter_from_the_ledger(): void
    {
        $budget = $this->budget();
        $this->meter(2.0);
        $this->assertEqualsWithDelta(2.0, $budget->spend(), 1e-9);

        $budget->update(['enabled' => false]);
        $this->meter(20.0); // no enabled budget covers acme: the counter is not touched
        $this->assertEqualsWithDelta(2.0, (float) $this->counters()->value('amount'), 1e-9);

        $budget->update(['enabled' => true]);

        $this->assertEqualsWithDelta(22.0, $budget->fresh()->spend(), 1e-9);
        $this->meter(1.0);
        $this->assertEqualsWithDelta(23.0, $budget->fresh()->spend(), 1e-9);
    }

    public function test_ledger_mode_and_rolling_windows_read_the_ledger(): void
    {
        $rolling = $this->budget(['period' => 'rolling', 'rolling_days' => 7]);
        $this->meter(3.0);
        $this->assertSame(0, $this->counters()->count(), 'rolling windows have no counter');
        $this->assertEqualsWithDelta(3.0, $rolling->spend(), 1e-9);

        config(['ai-finops.budgets.spend_source' => 'ledger']);
        $monthly = $this->budget();
        UsageRecord::create(['trace_id' => 'x', 'provider' => 'openai', 'model' => 'm', 'tenant_id' => 'acme', 'cost_total' => 1.0, 'currency' => 'USD', 'created_at' => now()]);
        $this->assertEqualsWithDelta(4.0, $monthly->spend(), 1e-9);
    }

    public function test_the_preflight_check_blocks_from_the_counter(): void
    {
        $budget = $this->budget(['limit_amount' => 5.0]);
        $this->meter(5.0);

        try {
            $this->app->make(TraceContext::class)->within(['tenant_id' => 'acme'], fn () => event($this->promptingAgent()));
            $this->fail('An exhausted hard budget must block the call.');
        } catch (BudgetExceededException $e) {
            $this->assertSame(BlockKind::Budget, $e->kind);
            $this->assertSame($budget->id, $e->budgetId);
            $this->assertSame('acme', $e->tenantId);
        }
    }

    public function test_the_ledger_has_the_composite_indexes_the_tenant_reads_need(): void
    {
        $indexes = collect(Schema::getIndexes('ai_finops_usage_ledger'))->pluck('columns', 'name');

        $this->assertSame(['tenant_id', 'created_at'], $indexes['ai_finops_ledger_tenant_created_idx']);
        $this->assertSame(['tenant_id', 'purpose_tag', 'created_at'], $indexes['ai_finops_ledger_tenant_purpose_created_idx']);
        $this->assertSame(['user_id', 'created_at'], $indexes['ai_finops_ledger_user_created_idx']);
    }
}
