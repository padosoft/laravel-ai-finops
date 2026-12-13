<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Support\Facades\Cache;
use Padosoft\LaravelAiFinOps\Models\PricingOverride;
use Padosoft\LaravelAiFinOps\Pricing\LiteLLMPricingSource;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/** 2.0 point 2 — price feeds live in a platform cache and are synced only by the scheduled command. */
class PricingCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('cache.stores.ai-pricing', ['driver' => 'array']);
        $app['config']->set('ai-finops.pricing.cache_store', 'ai-pricing');
        $app['config']->set('ai-finops.pricing.sources', ['manual', 'litellm']);
    }

    protected function setUp(): void
    {
        parent::setUp();

        // Undo the hermetic TestCase fake: these tests exercise the real feed source.
        $this->app->forgetInstance(PricingRegistry::class);
        $this->app->forgetInstance(PricingSourceManager::class);
        $this->app->singleton(PricingSourceManager::class, fn ($app) => new PricingSourceManager(
            ['litellm' => $app->make(LiteLLMPricingSource::class)],
            $app['config'],
        ));
    }

    private function http(): Http
    {
        return $this->app->make(Http::class);
    }

    private function fakeFeed(float $input = 0.000001): void
    {
        $this->http()->fake(['*' => $this->http()->response([
            'gpt-5.1' => ['input_cost_per_token' => $input, 'output_cost_per_token' => 0.000002, 'litellm_provider' => 'openai'],
            'sample_spec' => [],
        ])]);
    }

    public function test_an_empty_cache_never_triggers_a_download_on_the_request_path(): void
    {
        $this->fakeFeed();

        $source = $this->app->make(LiteLLMPricingSource::class);
        $this->assertSame([], $source->all());
        $this->assertNull($source->find('gpt-5.1'));
        $this->assertNull($this->app->make(PricingRegistry::class)->priceFor('gpt-5.1', 'openai'));

        $this->http()->assertNothingSent();
    }

    public function test_the_sync_command_fills_the_platform_store_with_one_key_per_model(): void
    {
        $this->fakeFeed();

        $this->artisan('ai-finops:sync-prices')->assertSuccessful();

        $this->assertIsArray(Cache::store('ai-pricing')->get('ai-finops:pricing:litellm'));
        $this->assertIsString(Cache::store('ai-pricing')->get('ai-finops:pricing:litellm:generation'));
        $this->assertNull(Cache::store()->get('ai-finops:pricing:litellm'), 'nothing lands in the default (tenant) store');

        $this->assertSame(0.000001, $this->app->make(LiteLLMPricingSource::class)->find('gpt-5.1')['input_cost_per_token']);
        $this->assertSame('litellm', $this->app->make(PricingRegistry::class)->priceFor('gpt-5.1', 'openai')?->source);
    }

    public function test_a_failed_sync_keeps_the_last_known_prices(): void
    {
        $this->http()->fake(['*' => $this->http()->sequence()
            ->push(['gpt-5.1' => ['input_cost_per_token' => 0.000001, 'output_cost_per_token' => 0.000002]])
            ->push('down', 500)]);

        $source = $this->app->make(LiteLLMPricingSource::class);
        $this->assertSame(1, $source->sync());
        $this->assertSame(0, $source->sync());

        $this->assertNotNull($source->find('gpt-5.1'));
        $this->assertNotNull($source->syncedAt());
    }

    public function test_a_model_dropped_by_the_feed_stops_resolving_and_its_old_key_is_deleted(): void
    {
        $this->http()->fake(['*' => $this->http()->sequence()
            ->push([
                'gpt-5.1' => ['input_cost_per_token' => 0.000001, 'output_cost_per_token' => 0.000002],
                'retired-model' => ['input_cost_per_token' => 0.5, 'output_cost_per_token' => 0.5],
            ])
            ->push(['gpt-5.1' => ['input_cost_per_token' => 0.000001, 'output_cost_per_token' => 0.000002]])]);

        $store = Cache::store('ai-pricing');
        $source = $this->app->make(LiteLLMPricingSource::class);

        $source->sync();
        $oldKey = 'ai-finops:pricing:litellm:model:'.$store->get('ai-finops:pricing:litellm:generation').':'.sha1('retired-model');
        $this->assertNotNull($store->get($oldKey));

        $source->sync();

        // A fresh process (memo empty) must not find the retired price any more.
        $this->app->forgetInstance(LiteLLMPricingSource::class);
        $fresh = $this->app->make(LiteLLMPricingSource::class);
        $this->assertNull($fresh->find('retired-model'));
        $this->assertNotNull($fresh->find('gpt-5.1'));
        $this->assertNull($store->get($oldKey), 'the previous generation key is cleaned up');
    }

    public function test_manual_prices_are_the_fallback_while_the_feed_cache_is_empty(): void
    {
        $this->fakeFeed();

        PricingOverride::create([
            'model' => 'gpt-5.1', 'provider' => 'openai',
            'input_cost_per_token' => 1.0, 'output_cost_per_token' => 2.0,
            'unit' => 'per_million', 'currency' => 'EUR',
        ]);

        $price = $this->app->make(PricingRegistry::class)->priceFor('gpt-5.1', 'openai');

        $this->assertNotNull($price);
        $this->assertSame('EUR', $price->currency);
        $this->http()->assertNothingSent();
    }

    public function test_the_process_memo_expires_so_workers_see_a_new_sync(): void
    {
        config(['ai-finops.pricing.memo_ttl' => 0]);
        $this->fakeFeed(0.000001);

        $registry = $this->app->make(PricingRegistry::class);
        $this->assertNull($registry->priceFor('gpt-5.1', 'openai'));

        // A sync running in another process (the scheduler) fills the shared store.
        $this->app->make(LiteLLMPricingSource::class)->sync();

        $this->assertSame(0.000001, $registry->priceFor('gpt-5.1', 'openai')?->inputPerToken);
    }

    public function test_the_sync_command_is_scheduled_on_the_configured_cron(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'ai-finops:sync-prices'));

        $this->assertCount(1, $events);
        $this->assertSame('0 4 * * *', $events->first()->expression);
    }
}
