<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Console;

use Illuminate\Console\Command;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;

/**
 * The only path that downloads price feeds (2.0). Scheduled automatically on
 * `pricing.sync_cron` when `pricing.schedule` is true; a failed source keeps its
 * last known prices.
 */
class SyncPricesCommand extends Command
{
    protected $signature = 'ai-finops:sync-prices';

    protected $description = 'Download the price feeds (LiteLLM, OpenRouter) into the platform pricing cache.';

    public function handle(PricingSourceManager $sources, PricingRegistry $registry): int
    {
        $counts = $sources->syncAll();
        $registry->flush();

        foreach ($counts as $name => $count) {
            $this->line(sprintf('%-12s %s', $name, $count > 0 ? "{$count} models" : 'kept last known prices'));
        }

        return self::SUCCESS;
    }
}
