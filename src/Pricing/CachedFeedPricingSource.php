<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Pricing;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Http\Client\Factory as Http;
use Padosoft\LaravelAiFinOps\Contracts\IndexedPricingSource;

/**
 * Base for price feeds downloaded from the network (LiteLLM, OpenRouter). 2.0 rules:
 *
 *  - **Never downloaded inside a request.** `all()` / `find()` only READ the cache;
 *    `sync()` — called by `ai-finops:sync-prices` (scheduled) or the queued sync
 *    job — is the only path that touches the network. An empty cache means "no
 *    feed price": the registry then falls back to manual prices or estimates.
 *  - **Platform cache.** The injected store is `pricing.cache_store` (bind a shared,
 *    non-tenant-prefixed store there), so every tenant reads the same copy.
 *  - **Last known price wins on failure.** A failed sync leaves the previous data in
 *    place (cached forever until the next good sync).
 *  - **Per-model keys.** `sync()` also writes one small key per model, namespaced by
 *    a feed generation, so pricing a call reads a few hundred bytes instead of
 *    unserializing the whole catalog, and a model dropped from the feed stops
 *    resolving at the next good sync (the old generation's keys are deleted).
 *  - **Short per-process memo** (`pricing.memo_ttl` seconds), so long-lived workers
 *    pick up a new sync without a restart.
 */
abstract class CachedFeedPricingSource implements IndexedPricingSource
{
    private const MEMO_LIMIT = 1000;

    /** @var array<string,mixed>|null */
    private ?array $catalog = null;

    private int $catalogAt = 0;

    /** @var array<string,array{0: array<string,mixed>|null, 1: int}> */
    private array $models = [];

    public function __construct(
        protected readonly Http $http,
        protected readonly Cache $cache,
        protected readonly Config $config,
    ) {}

    /** Cache key prefix, e.g. `ai-finops:pricing:litellm`. */
    abstract protected function cacheKey(): string;

    abstract protected function enabled(): bool;

    /**
     * Download and normalize the feed. Null on any failure (network, status, shape).
     *
     * @return array<string,array<string,mixed>>|null
     */
    abstract protected function fetch(): ?array;

    public function all(): array
    {
        if (! $this->enabled()) {
            return [];
        }

        if ($this->catalog !== null && ! $this->expired($this->catalogAt)) {
            return $this->catalog;
        }

        $cached = $this->cache->get($this->cacheKey());
        $this->catalog = is_array($cached) ? $cached : [];
        $this->catalogAt = time();

        return $this->catalog;
    }

    public function find(string $model): ?array
    {
        if (! $this->enabled()) {
            return null;
        }

        if (isset($this->models[$model]) && ! $this->expired($this->models[$model][1])) {
            return $this->models[$model][0];
        }

        $generation = $this->cache->get($this->cacheKey().':generation');

        if (is_string($generation) && $generation !== '') {
            $attr = $this->cache->get($this->modelKey($model, $generation));
        } else {
            // Cache written by 1.x (catalog only): read it once, until the next sync.
            $attr = $this->all()[$model] ?? null;
        }

        $attr = is_array($attr) ? $attr : null;

        if (count($this->models) >= self::MEMO_LIMIT) {
            array_shift($this->models);
        }
        $this->models[$model] = [$attr, time()];

        return $attr;
    }

    public function sync(): int
    {
        if (! $this->enabled()) {
            return 0;
        }

        $data = $this->fetch();

        if ($data === null || $data === []) {
            return 0; // keep the last known prices
        }

        // Per-model keys are namespaced by a feed generation: a model the new feed no
        // longer lists simply has no key in the new generation, so it can never be
        // resolved again. The previous generation's keys are deleted afterwards.
        $previous = $this->cache->get($this->cacheKey().':generation');
        $previousModels = is_array($old = $this->cache->get($this->cacheKey())) ? array_keys($old) : [];
        $generation = bin2hex(random_bytes(6));

        foreach (array_chunk($data, 500, true) as $chunk) {
            $keyed = [];
            foreach ($chunk as $model => $attr) {
                if (is_array($attr)) {
                    $keyed[$this->modelKey((string) $model, $generation)] = $attr;
                }
            }
            $this->cache->putMany($keyed);
        }

        // Publish the catalog and the generation only once every key is written.
        $this->cache->forever($this->cacheKey(), $data);
        $this->cache->forever($this->cacheKey().':generation', $generation);

        if (is_string($previous) && $previous !== '') {
            foreach ($previousModels as $model) {
                $this->cache->forget($this->modelKey((string) $model, $previous));
            }
        }
        $this->cache->forever($this->cacheKey().':synced_at', now()->toIso8601String());

        $this->catalog = null;
        $this->models = [];

        return count($data);
    }

    public function syncedAt(): ?\DateTimeInterface
    {
        $at = $this->cache->get($this->cacheKey().':synced_at');

        return is_string($at) ? CarbonImmutable::parse($at) : null;
    }

    private function modelKey(string $model, string $generation): string
    {
        return $this->cacheKey().':model:'.$generation.':'.sha1($model);
    }

    private function expired(int $at): bool
    {
        $ttl = (int) $this->config->get('ai-finops.pricing.memo_ttl', 60);

        return $ttl <= 0 || (time() - $at) >= $ttl;
    }
}
