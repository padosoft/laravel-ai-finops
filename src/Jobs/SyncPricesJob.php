<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;

/**
 * "Sync now" from the API (2.0): the download runs on a worker, never inside the
 * HTTP request that asked for it.
 */
class SyncPricesJob implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function handle(PricingRegistry $registry): void
    {
        $registry->sync();
    }
}
