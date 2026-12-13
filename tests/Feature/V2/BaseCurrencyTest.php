<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Models\PricingOverride;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Support\FxConverter;
use Padosoft\LaravelAiFinOps\Tests\Support\ArrayPricingSource;
use Padosoft\LaravelAiFinOps\Tests\Support\BuildsLaravelAiEvents;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/** 2.0 point 7 — EUR (or any code) as base currency, no FX service required. */
class BaseCurrencyTest extends TestCase
{
    use BuildsLaravelAiEvents;
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('ai-finops.currency.base', 'EUR');
    }

    private function usdFeed(): void
    {
        $this->app->instance(PricingSource::class, new ArrayPricingSource([
            'gpt-5.1' => ['input_cost_per_token' => 0.000002, 'output_cost_per_token' => 0.000004],
        ]));
        $this->app->forgetInstance(PricingSourceManager::class);
        $this->app->forgetInstance(PricingRegistry::class);
    }

    public function test_a_manual_eur_price_is_recorded_in_eur_without_any_conversion(): void
    {
        PricingOverride::create([
            'model' => 'llama-3.3-70b', 'provider' => 'regolo',
            'input_cost_per_token' => 0.60, 'output_cost_per_token' => 2.70,
            'unit' => 'per_million', 'currency' => 'EUR',
        ]);

        event($this->agentPrompted('inv', 1_000_000, 1_000_000, 'regolo', 'llama-3.3-70b'));

        $row = UsageRecord::query()->sole();
        $this->assertSame('EUR', $row->currency);
        $this->assertSame('3.30000000', (string) $row->cost_total);
        $this->assertArrayNotHasKey('fx_rate', $row->metadata ?? []);
    }

    public function test_usd_feed_prices_are_converted_with_the_static_rate(): void
    {
        config(['ai-finops.currency.rates' => ['USD' => 0.5]]);
        $this->usdFeed();

        event($this->agentPrompted('inv', 1000, 1000));

        $row = UsageRecord::query()->sole();
        $this->assertSame('EUR', $row->currency);
        // (1000 × 0.000002 + 1000 × 0.000004) USD = 0.006 USD × 0.5 = 0.003 EUR
        $this->assertSame('0.00300000', (string) $row->cost_total);
        $this->assertSame(0.5, $row->metadata['fx_rate']);
        $this->assertSame('USD', $row->metadata['original_currency']);
    }

    public function test_without_a_rate_the_cost_keeps_its_currency_instead_of_a_silent_relabel(): void
    {
        $this->usdFeed();

        event($this->agentPrompted('inv', 1000, 1000));

        $row = UsageRecord::query()->sole();
        $this->assertSame('USD', $row->currency);
        $this->assertSame('0.00600000', (string) $row->cost_total);
    }

    public function test_rates_are_relative_to_the_base_currency(): void
    {
        config(['ai-finops.currency.rates' => ['USD' => 0.5, 'GBP' => 1.25]]);
        $fx = $this->app->make(FxConverter::class);

        $this->assertSame(0.5, $fx->knownRate('USD', 'EUR'));
        $this->assertSame(2.0, $fx->knownRate('EUR', 'USD'));
        $this->assertSame(2.5, $fx->knownRate('GBP', 'USD'));
        $this->assertNull($fx->knownRate('JPY', 'EUR'));
        $this->assertSame(1.0, $fx->rate('JPY', 'EUR'), 'rate() keeps the 1.x 1:1 fallback');
    }
}
