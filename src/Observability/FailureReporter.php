<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Observability;

use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\Facades\Log;
use Padosoft\LaravelAiFinOps\Events\MeteringFailed;
use Throwable;

/**
 * The one place a FinOps hook reports an error it swallowed. A metering/enforcement
 * hook must never be the reason an AI call fails, so instead of throwing it:
 *   1. writes a structured log line (`ai-finops.<stage>.failed`, no prompt text),
 *   2. bumps a per-stage counter in the platform cache (`failures()` reads it),
 *   3. dispatches {@see MeteringFailed} for the host's own metrics.
 * Every step is itself best-effort: reporting a failure can never fail.
 */
class FailureReporter
{
    public const COUNTER_PREFIX = 'ai-finops:failures:';

    public function __construct(
        private readonly Config $config,
        private readonly CacheFactory $cache,
        private readonly Dispatcher $events,
    ) {}

    /** @param array<string,mixed> $context */
    public function report(string $stage, Throwable $exception, array $context = []): void
    {
        try {
            $channel = $this->config->get('ai-finops.observability.log_channel');
            $logger = is_string($channel) && $channel !== '' ? Log::channel($channel) : Log::getFacadeRoot();

            $logger->warning("ai-finops.{$stage}.failed", [
                'stage' => $stage,
                'exception' => $exception::class,
                // Bounded: provider messages can quote the prompt back.
                'message' => mb_substr($exception->getMessage(), 0, 300),
                ...$context,
            ]);
        } catch (Throwable) {
            // Logging is best-effort.
        }

        try {
            $store = $this->store();
            $key = self::COUNTER_PREFIX.$stage;
            $store->add($key, 0, now()->addDays(30)); // seeds the TTL; no-op when present
            $store->increment($key);
        } catch (Throwable) {
            // Metric is best-effort.
        }

        try {
            $this->events->dispatch(new MeteringFailed($stage, $exception, $context));
        } catch (Throwable) {
            // A failing host listener must not escalate.
        }
    }

    /** How many failures were swallowed for a stage (metering, enforcement, recording, ...). */
    public function failures(string $stage): int
    {
        try {
            return (int) $this->store()->get(self::COUNTER_PREFIX.$stage, 0);
        } catch (Throwable) {
            return 0;
        }
    }

    private function store(): Repository
    {
        $name = $this->config->get('ai-finops.observability.metrics_store')
            ?? $this->config->get('ai-finops.pricing.cache_store');

        return $this->cache->store(is_string($name) && $name !== '' ? $name : null);
    }
}
