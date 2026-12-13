<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Budgets;

use DateTimeInterface;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelAiFinOps\Data\AiCallEnvelope;
use Padosoft\LaravelAiFinOps\Enums\BudgetPeriod;
use Padosoft\LaravelAiFinOps\Models\Budget;

/**
 * Running spend per budget scope and period (2.0).
 *
 * The pre-flight budget check used to run `SUM(cost_total)` over the ledger for
 * every hard budget on every AI call. Now each metered call atomically increments
 * one counter row per applicable (scope, period, period start), and the check reads
 * that single row.
 *
 *  - Atomic: `amount = amount + ?` in one UPDATE; the row is created with
 *    insertOrIgnore under a unique key, so concurrent first calls cannot lose an
 *    increment.
 *  - Self-seeding: a counter that does not exist yet (new budget, new period,
 *    upgrade from 1.x) starts from the ledger SUM for that window, once.
 *  - Rolling windows have no fixed start, so they keep reading the ledger (served by
 *    the composite (tenant_id, created_at) / (user_id, created_at) indexes).
 *  - `budgets.spend_source = 'ledger'` restores the 1.x behaviour everywhere.
 */
class SpendCounters
{
    public function __construct(
        private readonly Config $config,
        private readonly BudgetResolver $budgets,
    ) {}

    public function enabled(): bool
    {
        return $this->config->get('ai-finops.budgets.spend_source', 'counters') === 'counters';
    }

    /** Add a metered call's cost to every counter of the budgets that apply to it. */
    public function increment(AiCallEnvelope $envelope, ?DateTimeInterface $now = null): void
    {
        if (! $this->enabled()) {
            return;
        }

        $amount = round(max(0.0, $envelope->cost->total), 8);
        $now ??= now();

        $done = [];
        foreach ($this->budgets->applicableTo($envelope) as $budget) {
            if ($budget->period() === BudgetPeriod::Rolling) {
                continue;
            }

            $key = $this->key($budget, $now);
            $hash = implode('|', $key);
            if (isset($done[$hash])) {
                continue; // two budgets on the same scope+period share one counter
            }
            $done[$hash] = true;

            $this->add($budget, $key, $amount, $now);
        }
    }

    /**
     * Drop the current-period counter of a budget so the next read or increment
     * reseeds it from the ledger. Called when a budget is (re)enabled or its scope
     * or period changes: while a budget is disabled nothing increments its counter,
     * so the stored amount would otherwise lag behind the ledger.
     */
    public function forget(Budget $budget, ?DateTimeInterface $now = null): void
    {
        if (! $this->enabled() || $budget->period() === BudgetPeriod::Rolling) {
            return;
        }

        $this->table()->where($this->key($budget, $now ?? now()))->delete();
    }

    /** Spend of a budget in its current period. */
    public function spend(Budget $budget, ?DateTimeInterface $now = null): float
    {
        $now ??= now();

        if (! $this->enabled() || $budget->period() === BudgetPeriod::Rolling) {
            return $budget->ledgerSpend($now);
        }

        $key = $this->key($budget, $now);
        $amount = $this->table()->where($key)->value('amount');

        if ($amount !== null) {
            return (float) $amount;
        }

        $this->seed($budget, $key, $now);

        return (float) ($this->table()->where($key)->value('amount') ?? 0.0);
    }

    /**
     * @param  array<string,string>  $key
     */
    private function add(Budget $budget, array $key, float $amount, DateTimeInterface $now): void
    {
        $updated = $this->table()->where($key)->incrementEach(
            ['amount' => $amount, 'calls' => 1],
            ['updated_at' => now()],
        );

        if ($updated > 0) {
            return;
        }

        // First call of this window: start from what the ledger already holds, then
        // apply this call. Whoever wins the insert, both increments land.
        $this->seed($budget, $key, $now);

        $this->table()->where($key)->incrementEach(
            ['amount' => $amount, 'calls' => 1],
            ['updated_at' => now()],
        );
    }

    /**
     * @param  array<string,string>  $key
     */
    private function seed(Budget $budget, array $key, DateTimeInterface $now): void
    {
        $this->table()->insertOrIgnore([
            ...$key,
            'amount' => round($budget->ledgerSpend($now), 8),
            'calls' => 0,
            'updated_at' => now(),
        ]);
    }

    /** @return array<string,string> */
    private function key(Budget $budget, DateTimeInterface $now): array
    {
        return [
            'scope_type' => (string) $budget->scope_type,
            'scope_id' => (string) ($budget->scope_id ?? ''),
            'period' => (string) $budget->period,
            'period_start' => $budget->currentPeriodStart($now),
        ];
    }

    private function table(): Builder
    {
        return $this->connection()->table(
            $this->config->get('ai-finops.storage.table_prefix', 'ai_finops_').'spend_counters'
        );
    }

    private function connection(): ConnectionInterface
    {
        return DB::connection($this->config->get('ai-finops.storage.connection'));
    }
}
