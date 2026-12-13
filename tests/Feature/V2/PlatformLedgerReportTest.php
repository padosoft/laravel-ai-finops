<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelAiFinOps\Contracts\PricingSource;
use Padosoft\LaravelAiFinOps\Models\UsageRecord;
use Padosoft\LaravelAiFinOps\Pricing\PricingRegistry;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;
use Padosoft\LaravelAiFinOps\Reporting\SpendReport;
use Padosoft\LaravelAiFinOps\Support\TraceContext;
use Padosoft\LaravelAiFinOps\Tests\Support\ArrayPricingSource;
use Padosoft\LaravelAiFinOps\Tests\Support\BuildsLaravelAiEvents;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/**
 * 2.0 point 8 — "one database per customer": the ledger lives on a platform
 * connection with tenant_id = customer key, and SpendReport aggregates across
 * customers for a console page.
 */
class PlatformLedgerReportTest extends TestCase
{
    use BuildsLaravelAiEvents;
    use RefreshDatabase;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('database.connections.platform', ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']);
        $app['config']->set('ai-finops.storage.connection', 'platform');
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(PricingSource::class, new ArrayPricingSource([
            'gpt-5.1' => ['input_cost_per_token' => 0.000001, 'output_cost_per_token' => 0.000002],
            'gpt-5.1-mini' => ['input_cost_per_token' => 0.0000001, 'output_cost_per_token' => 0.0000002],
        ]));
        $this->app->forgetInstance(PricingSourceManager::class);
        $this->app->forgetInstance(PricingRegistry::class);
    }

    /** One call made "inside" a customer, as the host app would wrap it. */
    private function callFor(string $tenant, string $purpose, string $keySource, string $model = 'gpt-5.1', int $tokens = 1000): void
    {
        $this->app->make(TraceContext::class)->within(
            ['tenant_id' => $tenant, 'purpose_tag' => $purpose, 'key_source' => $keySource],
            fn () => event($this->agentPrompted('inv-'.uniqid(), $tokens, $tokens, 'openai', $model)),
        );
    }

    private function seedCalls(): void
    {
        Carbon::setTestNow('2026-12-10 09:00:00');
        $this->callFor('acme', 'assistant', 'platform');
        $this->callFor('acme', 'assistant', 'platform');
        Carbon::setTestNow('2026-12-11 09:00:00');
        $this->callFor('acme', 'automations', 'tenant', 'gpt-5.1-mini');
        $this->callFor('beta', 'assistant', 'platform');
        Carbon::setTestNow('2026-12-12 09:00:00');
    }

    public function test_the_ledger_is_written_on_the_platform_connection_with_the_customer_key(): void
    {
        $this->seedCalls();

        $this->assertFalse(Schema::connection('testing')->hasTable('ai_finops_usage_ledger'), 'nothing in the customer/default DB');
        $this->assertSame(4, UsageRecord::query()->count());
        $this->assertSame('platform', (new UsageRecord)->getConnectionName());
        $this->assertSame(['acme', 'beta'], UsageRecord::query()->distinct()->orderBy('tenant_id')->pluck('tenant_id')->all());
    }

    public function test_the_report_aggregates_per_customer_feature_model_day_key_and_cost_method(): void
    {
        $this->seedCalls();
        $report = $this->app->make(SpendReport::class);
        $from = Carbon::parse('2026-12-01');
        $to = Carbon::parse('2027-01-01');

        $tenants = collect($report->byTenant($from, $to))->keyBy('tenant_id');
        $this->assertSame(3, $tenants['acme']['calls']);
        $this->assertEqualsWithDelta(0.0063, $tenants['acme']['cost'], 1e-9); // 2 × 0.003 + 0.0003
        $this->assertEqualsWithDelta(0.0021, $tenants['acme']['avg_cost'], 1e-9);
        $this->assertSame(1, $tenants['beta']['calls']);
        $this->assertSame('acme', $report->byTenant($from, $to)[0]['tenant_id'], 'ordered by cost, highest first');

        $purposes = collect($report->byPurpose($from, $to, 'acme'))->keyBy('purpose_tag');
        $this->assertSame(2, $purposes['assistant']['calls']);
        $this->assertSame(1, $purposes['automations']['calls']);

        $models = collect($report->byModel($from, $to))->keyBy('model');
        $this->assertSame(3, $models['gpt-5.1']['calls']);
        $this->assertSame('openai', $models['gpt-5.1']['provider']);

        $daily = $report->daily($from, $to, 'acme');
        $this->assertSame(['2026-12-10', '2026-12-11'], array_column($daily, 'day'));
        $this->assertSame([2, 1], array_column($daily, 'calls'));

        $keys = collect($report->byKeySource($from, $to))->keyBy('key_source');
        $this->assertSame(3, $keys['platform']['calls']);
        $this->assertSame(1, $keys['tenant']['calls']);

        $methods = collect($report->byCostMethod($from, $to))->keyBy('cost_method');
        $this->assertSame(4, $methods['computed']['calls']);

        $totals = $report->totals($from, $to);
        $this->assertCount(1, $totals);
        $this->assertSame('USD', $totals[0]['currency']);
        $this->assertSame(4000, $totals[0]['tokens_input']);
    }

    public function test_the_window_is_half_open_and_the_tenant_filter_isolates_customers(): void
    {
        $this->seedCalls();
        $report = $this->app->make(SpendReport::class);

        $this->assertSame([], $report->byTenant(Carbon::parse('2026-12-12'), Carbon::parse('2026-12-13')));
        $this->assertSame(1, $report->totals(Carbon::parse('2026-12-01'), Carbon::parse('2027-01-01'), 'beta')[0]['calls']);
    }
}
