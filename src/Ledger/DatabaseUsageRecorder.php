<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Ledger;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Padosoft\LaravelAiFinOps\Budgets\SpendCounters;
use Padosoft\LaravelAiFinOps\Contracts\UsageRecorder;
use Padosoft\LaravelAiFinOps\Data\AiCallEnvelope;
use Padosoft\LaravelAiFinOps\Jobs\RecordUsageJob;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Throwable;

/**
 * Writes metered calls to the append-only usage ledger. No-ops when the package
 * or metering is disabled, so listeners can call it unconditionally.
 *
 * 2.0 — `recording.mode`:
 *   - `sync` (default): INSERT now.
 *   - `terminating`: buffer the row and INSERT after the HTTP response is sent.
 *     Outside an HTTP request (queue workers, console, Octane workers) it writes
 *     synchronously, because there is no "after the response" to wait for.
 *   - `queue`: dispatch {@see RecordUsageJob}; if the dispatch itself fails the row
 *     is written synchronously.
 * Rows are never dropped: every deferred path falls back to a direct write, and a
 * write that still fails is logged with the full row so it can be replayed.
 * Budget counters are incremented synchronously in every mode, so the next
 * pre-flight check already sees this call's spend.
 */
class DatabaseUsageRecorder implements UsageRecorder
{
    public function __construct(
        private readonly Config $config,
        private readonly SpendCounters $counters,
        private readonly DeferredLedgerBuffer $buffer,
        private readonly FailureReporter $failures,
        private readonly Application $app,
    ) {}

    public function record(AiCallEnvelope $envelope): void
    {
        if (! $this->config->get('ai-finops.enabled', true)) {
            return;
        }

        if (! $this->config->get('ai-finops.metering', true)) {
            return;
        }

        try {
            $this->counters->increment($envelope);
        } catch (Throwable $e) {
            $this->failures->report('budget_counters', $e, ['trace_id' => $envelope->traceId]);
        }

        $row = $envelope->toLedgerRow();
        // Freeze the time of the call: a deferred INSERT must not move the row into
        // the next budget period.
        $row['created_at'] = now()->toDateTimeString();

        match ((string) $this->config->get('ai-finops.recording.mode', 'sync')) {
            'terminating' => $this->app->runningInConsole() ? self::write($row) : $this->buffer->push($row),
            'queue' => $this->dispatch($row),
            default => self::write($row),
        };
    }

    /**
     * The one INSERT path, shared by the sync, buffered and queued modes.
     *
     * @param  array<string,mixed>  $row
     */
    public static function write(array $row): void
    {
        $record = new UsageRecord($row);
        $record->created_at = $row['created_at'] ?? now();
        $record->save();
    }

    /** @param array<string,mixed> $row */
    private function dispatch(array $row): void
    {
        try {
            $job = new RecordUsageJob($row);

            $connection = $this->config->get('ai-finops.recording.queue.connection');
            $queue = $this->config->get('ai-finops.recording.queue.queue');
            if (is_string($connection) && $connection !== '') {
                $job->onConnection($connection);
            }
            if (is_string($queue) && $queue !== '') {
                $job->onQueue($queue);
            }

            $this->app->make(BusDispatcher::class)->dispatch($job);
        } catch (Throwable $e) {
            $this->failures->report('recording_dispatch', $e, ['trace_id' => $row['trace_id'] ?? null]);
            self::write($row); // never lose the row: fall back to a direct write
        }
    }
}
