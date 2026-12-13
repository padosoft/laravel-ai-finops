<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Reporting;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;

/**
 * Read-side aggregates of the usage ledger for a console page (2.0).
 *
 * Built for the "one database per customer" setup: the ledger lives on a platform
 * connection (`storage.connection`) with `tenant_id` = the customer key, so one
 * query answers across all customers. Every method takes a [from, to) window and
 * an optional tenant filter, and groups by currency too — amounts in different
 * currencies are never added together. Only numbers come out: no prompt, no text.
 *
 * Each row: the grouping key(s), `currency`, `calls`, `tokens_input`,
 * `tokens_output`, `cost` (float) and `avg_cost` (float).
 */
class SpendReport
{
    /** Spend per customer. @return array<int,array<string,mixed>> */
    public function byTenant(DateTimeInterface $from, DateTimeInterface $to): array
    {
        return $this->grouped($from, $to, null, ['tenant_id'], 'cost');
    }

    /** Spend per feature (`purpose_tag`, set via TraceContext). @return array<int,array<string,mixed>> */
    public function byPurpose(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId = null): array
    {
        return $this->grouped($from, $to, $tenantId, ['purpose_tag'], 'cost');
    }

    /** Spend per provider + model. @return array<int,array<string,mixed>> */
    public function byModel(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId = null): array
    {
        return $this->grouped($from, $to, $tenantId, ['provider', 'model'], 'cost');
    }

    /** Platform key vs the customer's own key (`key_source`). @return array<int,array<string,mixed>> */
    public function byKeySource(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId = null): array
    {
        return $this->grouped($from, $to, $tenantId, ['key_source'], 'cost');
    }

    /**
     * How each amount was obtained: `actual` (provider-billed), `computed` (tokens ×
     * tariff), `estimated` (estimated tokens), `covered` (subscription).
     *
     * @return array<int,array<string,mixed>>
     */
    public function byCostMethod(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId = null): array
    {
        return $this->grouped($from, $to, $tenantId, ['cost_method'], 'cost');
    }

    /** Day-by-day trend (`day` = Y-m-d), oldest first. @return array<int,array<string,mixed>> */
    public function daily(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId = null): array
    {
        $rows = $this->base($from, $to, $tenantId)
            ->selectRaw('DATE(created_at) as day')
            ->selectRaw(self::METRICS)
            ->groupByRaw('DATE(created_at), currency')
            ->orderBy('day')
            ->toBase()
            ->get();

        return $rows->map(fn ($row) => $this->normalise((array) $row))->all();
    }

    /** One line per currency for the window. @return array<int,array<string,mixed>> */
    public function totals(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId = null): array
    {
        return $this->grouped($from, $to, $tenantId, [], 'cost');
    }

    private const METRICS = 'currency, COUNT(*) as calls, COALESCE(SUM(tokens_input),0) as tokens_input, '
        .'COALESCE(SUM(tokens_output),0) as tokens_output, COALESCE(SUM(cost_total),0) as cost';

    /**
     * @param  array<int,string>  $columns
     * @return array<int,array<string,mixed>>
     */
    private function grouped(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId, array $columns, string $orderBy): array
    {
        $query = $this->base($from, $to, $tenantId);

        foreach ($columns as $column) {
            $query->addSelect($column);
        }

        $rows = $query
            ->selectRaw(self::METRICS)
            ->groupBy([...$columns, 'currency'])
            ->orderByDesc(DB::raw('COALESCE(SUM(cost_total),0)'))
            ->toBase()
            ->get();

        return $rows->map(fn ($row) => $this->normalise((array) $row))->all();
    }

    private function base(DateTimeInterface $from, DateTimeInterface $to, string|int|null $tenantId): Builder
    {
        $query = UsageRecord::query()
            ->where('created_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('created_at', '<', $to->format('Y-m-d H:i:s'));

        if ($tenantId !== null) {
            $query->where('tenant_id', (string) $tenantId);
        }

        return $query;
    }

    /**
     * @param  array<string,mixed>  $row
     * @return array<string,mixed>
     */
    private function normalise(array $row): array
    {
        $calls = (int) $row['calls'];
        $cost = round((float) $row['cost'], 8);

        return [
            ...$row,
            'calls' => $calls,
            'tokens_input' => (int) $row['tokens_input'],
            'tokens_output' => (int) $row['tokens_output'],
            'cost' => $cost,
            'avg_cost' => $calls > 0 ? round($cost / $calls, 8) : 0.0,
        ];
    }
}
