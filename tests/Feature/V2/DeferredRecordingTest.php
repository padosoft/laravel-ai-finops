<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Padosoft\LaravelAiFinOps\Contracts\UsageRecorder;
use Padosoft\LaravelAiFinOps\Data\AiCallEnvelope;
use Padosoft\LaravelAiFinOps\Data\CostBreakdown;
use Padosoft\LaravelAiFinOps\Events\MeteringFailed;
use Padosoft\LaravelAiFinOps\Jobs\RecordUsageJob;
use Padosoft\LaravelAiFinOps\Ledger\DeferredLedgerBuffer;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Observability\FailureReporter;
use Padosoft\LaravelAiFinOps\Tests\TestCase;
use RuntimeException;

/** 2.0 point 4 — optional deferred ledger writes that never lose a row. */
class DeferredRecordingTest extends TestCase
{
    use RefreshDatabase;

    private function envelope(string $trace = 'trace-1'): AiCallEnvelope
    {
        return new AiCallEnvelope(
            traceId: $trace,
            provider: 'openai',
            model: 'gpt-5.1',
            cost: new CostBreakdown(total: 1.5, currency: 'USD'),
            tenantId: 'acme',
        );
    }

    private function asHttpRequest(): void
    {
        $property = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $property->setValue($this->app, false);
    }

    public function test_terminating_mode_writes_after_the_response_with_the_time_of_the_call(): void
    {
        config(['ai-finops.recording.mode' => 'terminating']);
        $this->asHttpRequest();

        Carbon::setTestNow('2026-12-13 10:00:00');
        $this->app->make(UsageRecorder::class)->record($this->envelope());

        $this->assertSame(0, UsageRecord::query()->count(), 'nothing is written during the request');
        $this->assertSame(1, $this->app->make(DeferredLedgerBuffer::class)->pending());

        Carbon::setTestNow('2026-12-13 10:00:05');
        $this->app->terminate();

        $row = UsageRecord::query()->sole();
        $this->assertSame('2026-12-13 10:00:00', $row->created_at->toDateTimeString());
        $this->assertSame(0, $this->app->make(DeferredLedgerBuffer::class)->pending());
    }

    public function test_terminating_mode_writes_immediately_outside_http(): void
    {
        config(['ai-finops.recording.mode' => 'terminating']);

        $this->app->make(UsageRecorder::class)->record($this->envelope());

        $this->assertSame(1, UsageRecord::query()->count());
    }

    public function test_queue_mode_dispatches_a_job_that_writes_the_row(): void
    {
        config([
            'ai-finops.recording.mode' => 'queue',
            'ai-finops.recording.queue.queue' => 'finops',
        ]);
        Queue::fake();

        $this->app->make(UsageRecorder::class)->record($this->envelope('queued'));

        $this->assertSame(0, UsageRecord::query()->count());
        Queue::assertPushedOn('finops', RecordUsageJob::class, function (RecordUsageJob $job): bool {
            $job->handle();

            return $job->row['trace_id'] === 'queued';
        });
        $this->assertSame(1, UsageRecord::query()->count());
    }

    public function test_a_failed_dispatch_falls_back_to_a_direct_write(): void
    {
        config(['ai-finops.recording.mode' => 'queue']);

        $bus = $this->createStub(Dispatcher::class);
        $bus->method('dispatch')->willThrowException(new RuntimeException('redis unreachable'));
        $this->app->instance(Dispatcher::class, $bus);

        $this->app->make(UsageRecorder::class)->record($this->envelope());

        $this->assertSame(1, UsageRecord::query()->count(), 'the row is not lost');
        $this->assertSame(1, $this->app->make(FailureReporter::class)->failures('recording_dispatch'));
    }

    public function test_a_job_that_exhausts_its_retries_reports_the_full_row_for_replay(): void
    {
        Event::fake([MeteringFailed::class]);

        $job = new RecordUsageJob($this->envelope('lost')->toLedgerRow());
        $job->failed(new RuntimeException('db down'));

        Event::assertDispatched(MeteringFailed::class, fn (MeteringFailed $e) => $e->stage === 'recording'
            && $e->context['row']['trace_id'] === 'lost');
    }
}
