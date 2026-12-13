<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Ledger;

use Illuminate\Contracts\Foundation\Application;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Throwable;

/**
 * Holds ledger rows recorded during an HTTP request in `recording.mode=terminating`
 * and writes them once the response has been sent (`app()->terminating()`). A
 * shutdown function is the safety net for a request that never reaches the
 * terminate phase. A row whose INSERT fails is reported and logged in full, so it
 * can be replayed; it is never silently discarded.
 */
class DeferredLedgerBuffer
{
    /** @var array<int,array<string,mixed>> */
    private array $rows = [];

    private bool $hooked = false;

    public function __construct(
        private readonly Application $app,
        private readonly FailureReporter $failures,
    ) {}

    /** @param array<string,mixed> $row */
    public function push(array $row): void
    {
        $this->rows[] = $row;

        if (! $this->hooked) {
            $this->hooked = true;
            $this->app->terminating(fn () => $this->flush());
            register_shutdown_function(fn () => $this->flush());
        }
    }

    /** Rows still waiting to be written. */
    public function pending(): int
    {
        return count($this->rows);
    }

    public function flush(): int
    {
        $rows = $this->rows;
        $this->rows = [];
        $written = 0;

        foreach ($rows as $row) {
            try {
                DatabaseUsageRecorder::write($row);
                $written++;
            } catch (Throwable $e) {
                $this->failures->report('recording', $e, ['row' => $row]);
            }
        }

        return $written;
    }
}
