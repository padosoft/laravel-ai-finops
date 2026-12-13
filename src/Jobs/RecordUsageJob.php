<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Padosoft\LaravelAiFinOps\Ledger\DatabaseUsageRecorder;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Throwable;

/**
 * Writes one ledger row off the request path (`recording.mode=queue`). Retried
 * with backoff; when every attempt fails, the full row is reported/logged by
 * `failed()` so the spend can be replayed rather than lost.
 */
class RecordUsageJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 5;

    /** @var array<int,int> */
    public array $backoff = [5, 30, 120, 600];

    /** @param array<string,mixed> $row a ledger row (AiCallEnvelope::toLedgerRow + created_at) */
    public function __construct(public readonly array $row) {}

    public function handle(): void
    {
        DatabaseUsageRecorder::write($this->row);
    }

    public function failed(Throwable $exception): void
    {
        app(FailureReporter::class)->report('recording', $exception, ['row' => $this->row]);
    }
}
