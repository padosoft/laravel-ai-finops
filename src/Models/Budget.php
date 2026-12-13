<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Models;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Padosoft\LaravelAiFinOps\Budgets\SpendCounters;
use Padosoft\LaravelAiFinOps\Data\BudgetStatus;
use Padosoft\LaravelAiFinOps\Enums\BudgetPeriod;
use Padosoft\LaravelAiFinOps\Enums\BudgetScope;

/**
 * A spend limit over a scope (global/tenant/user/cost-center/provider/model/...)
 * for a period. Hierarchy is expressed via parent_id. Hard budgets block;
 * soft limits warn.
 *
 * @property int $id
 * @property string $scope_type
 * @property string|null $scope_id
 * @property float $limit_amount
 * @property string $period
 * @property bool $hard
 */
class Budget extends Model
{
    protected $fillable = [
        'name', 'parent_id', 'scope_type', 'scope_id',
        'limit_amount', 'currency', 'period', 'rolling_days',
        'soft_limit_pct', 'hard', 'enabled',
    ];

    protected $casts = [
        'limit_amount' => 'float',
        'rolling_days' => 'int',
        'soft_limit_pct' => 'int',
        'hard' => 'bool',
        'enabled' => 'bool',
    ];

    protected static function booted(): void
    {
        // A counter is only kept current while some enabled budget covers its scope.
        // On (re)activation or a scope/period change, reseed it from the ledger.
        static::saved(function (self $budget): void {
            if ($budget->enabled && ($budget->wasRecentlyCreated || $budget->wasChanged(['enabled', 'scope_type', 'scope_id', 'period', 'rolling_days']))) {
                app(SpendCounters::class)->forget($budget);
            }
        });
    }

    public function getTable(): string
    {
        return config('ai-finops.storage.table_prefix', 'ai_finops_').'budgets';
    }

    public function getConnectionName(): ?string
    {
        return config('ai-finops.storage.connection') ?? parent::getConnectionName();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    public function scope(): BudgetScope
    {
        return BudgetScope::from($this->scope_type);
    }

    public function period(): BudgetPeriod
    {
        return BudgetPeriod::from($this->period);
    }

    public function currentPeriodStart(?DateTimeInterface $now = null): string
    {
        return $this->period()
            ->currentStart($now ?? now(), (int) $this->rolling_days)
            ->toDateTimeString();
    }

    /**
     * Spend in the current period for this budget's scope. 2.0: read from the
     * atomic spend counters ({@see SpendCounters}); `budgets.spend_source=ledger`
     * (or a rolling period) falls back to {@see ledgerSpend()}.
     */
    public function spend(?DateTimeInterface $now = null): float
    {
        return app(SpendCounters::class)->spend($this, $now);
    }

    /** Spend summed from the ledger (1.x behaviour; also seeds the counters). */
    public function ledgerSpend(?DateTimeInterface $now = null): float
    {
        $start = $this->currentPeriodStart($now);

        $query = UsageRecord::query()->where('created_at', '>=', $start);

        $column = $this->scope()->ledgerColumn();
        if ($column !== null) {
            $query->where($column, (string) $this->scope_id);
        }

        return (float) $query->sum('cost_total');
    }

    public function status(?DateTimeInterface $now = null): BudgetStatus
    {
        return new BudgetStatus(
            budgetId: (int) $this->id,
            name: (string) $this->name,
            limit: (float) $this->limit_amount,
            spent: $this->spend($now),
            currency: (string) $this->currency,
            hard: (bool) $this->hard,
            periodStart: $this->currentPeriodStart($now),
        );
    }
}
