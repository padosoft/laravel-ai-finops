<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Pricing;

use Illuminate\Contracts\Config\Repository as Config;
use Padosoft\LaravelAiFinOps\Contracts\IndexedPricingSource;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Models\PricingOverride;
use Throwable;

/**
 * Resolves the effective price for a model across multiple feeds:
 *   1. a local Padosoft DB override (the `manual` source) WINS when present and
 *      `pricing.overrides_win` is true;
 *   2. otherwise `pricing.provider_source_map` picks the authoritative source for
 *      the call's provider ("who actually bills you");
 *   3. otherwise the enabled source with the freshest `syncedAt()` wins, ties
 *      broken by `pricing.default_winner` order.
 * Memoized per process for `pricing.memo_ttl` seconds (2.0), so a long-lived queue
 * worker sees a fresh sync or a new manual price without being restarted.
 */
class PricingRegistry
{
    /** @var array<string,array{0: ModelPrice|null, 1: int}> */
    private array $memo = [];

    public function __construct(
        private readonly PricingSourceManager $manager,
        private readonly Config $config,
    ) {}

    public function priceFor(string $model, ?string $provider = null): ?ModelPrice
    {
        $key = $provider.'::'.$model;

        if (isset($this->memo[$key]) && (time() - $this->memo[$key][1]) < $this->memoTtl()) {
            return $this->memo[$key][0];
        }

        $override = $this->override($model, $provider);
        $base = $this->resolveFromSources($model, $provider);

        $overridesWin = (bool) $this->config->get('ai-finops.pricing.overrides_win', true);

        $price = match (true) {
            $override !== null && ($overridesWin || $base === null) => $override,
            $base !== null => $base,
            default => $override, // overrides_win=false but no base → still use override
        };

        $this->memo[$key] = [$price, time()];

        return $price;
    }

    /** Drop the per-process memo (after a sync or a manual price change). */
    public function flush(): void
    {
        $this->memo = [];
    }

    private function memoTtl(): int
    {
        return (int) $this->config->get('ai-finops.pricing.memo_ttl', 60);
    }

    public function sync(): int
    {
        $this->memo = [];

        return array_sum($this->manager->syncAll());
    }

    private function override(string $model, ?string $provider): ?ModelPrice
    {
        try {
            $query = PricingOverride::query()->where('model', $model);

            // Prefer an exact provider match, then a provider-agnostic (null) row.
            $row = (clone $query)->where('provider', $provider)->first()
                ?? (clone $query)->whereNull('provider')->first();
        } catch (Throwable) {
            return null; // table not migrated yet / DB unavailable
        }

        return $row?->toModelPrice();
    }

    /**
     * Resolve a base price from the feed sources: provider_source_map first, then
     * freshest-synced among enabled feeds, ties broken by default_winner order.
     */
    private function resolveFromSources(string $model, ?string $provider): ?ModelPrice
    {
        $map = (array) $this->config->get('ai-finops.pricing.provider_source_map', []);

        if ($provider !== null && isset($map[$provider])) {
            $name = (string) $map[$provider];

            // 'manual' resolves through the currency-aware override lookup.
            if ($name === 'manual') {
                return $this->override($model, $provider);
            }

            $source = $this->manager->source($name);

            return $source !== null ? $this->fromFeed($source, $model) : null;
        }

        $winnerOrder = array_flip(array_values((array) $this->config->get('ai-finops.pricing.default_winner', [])));

        $best = null;
        $bestAt = null;
        $bestRank = PHP_INT_MAX;

        foreach ($this->manager->sources() as $source) {
            if ($source->name() === 'manual') {
                continue; // manual = override, already handled by precedence/map
            }

            if ($this->lookup($source, $model) === null) {
                continue;
            }

            $at = $source->syncedAt();
            $rank = $winnerOrder[$source->name()] ?? PHP_INT_MAX;

            if ($this->isFresher($at, $rank, $bestAt, $bestRank)) {
                $best = $source;
                $bestAt = $at;
                $bestRank = $rank;
            }
        }

        return $best !== null ? $this->fromFeed($best, $model) : null;
    }

    private function fromFeed(PricingSource $source, string $model): ?ModelPrice
    {
        $attr = $this->lookup($source, $model);

        return $attr === null ? null : ModelPrice::fromLiteLLM($model, $attr, $source->name(), $source->syncedAt());
    }

    /**
     * One model's attributes: a single small cache read for indexed feeds, the
     * catalog for plain sources.
     *
     * @return array<string,mixed>|null
     */
    private function lookup(PricingSource $source, string $model): ?array
    {
        if ($source instanceof IndexedPricingSource) {
            return $source->find($model);
        }

        $all = $source->all();

        return isset($all[$model]) && is_array($all[$model]) ? $all[$model] : null;
    }

    /** A later sync wins; equal/unknown freshness falls back to default_winner rank. */
    private function isFresher(?\DateTimeInterface $at, int $rank, ?\DateTimeInterface $bestAt, int $bestRank): bool
    {
        if ($at === null && $bestAt === null) {
            return $rank < $bestRank;
        }
        if ($at === null) {
            return false;
        }
        if ($bestAt === null) {
            return true;
        }
        if ($at->getTimestamp() === $bestAt->getTimestamp()) {
            return $rank < $bestRank;
        }

        return $at->getTimestamp() > $bestAt->getTimestamp();
    }
}
