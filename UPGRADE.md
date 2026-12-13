# Upgrade guide

## From 1.x to 2.0

2.0 keeps the package name and the public surface of 1.x; it makes the package safe to run inside a
production request path with `laravel/ai` 1.x. Plan for about an hour: update the dependency, run two
migrations, make sure the scheduler runs, re-read the config keys below.

### 1. Requirements

| | 1.x | 2.0 |
|---|---|---|
| `laravel/ai` | ^0.6.8 – ^0.11 | **^1.6** (`conflict: <1.6`) |
| PHP | ^8.3 | ^8.3 (8.5 now a blocking CI gate) |
| Laravel | 12 \| 13 | 12 \| 13 |

`laravel/ai` 1.0 renamed the usage properties (`promptTokens` → `inputTokens`, `completionTokens` →
`outputTokens`; cache and reasoning counts moved to `TextUsage`) and `EmbeddingsResponse` now carries a
`Usage` object instead of an integer. 1.x of this package would throw inside the AI call on those
versions; composer now refuses the combination.

```bash
composer require padosoft/laravel-ai-finops:^2.0 laravel/ai:^1.6
php artisan migrate
```

### 2. Migrations (run them on `storage.connection`)

- `add_key_source_and_indexes_to_ai_finops_usage_ledger_table` — new nullable `key_source` column and
  the composite indexes `(tenant_id, created_at)`, `(tenant_id, purpose_tag, created_at)`,
  `(user_id, created_at)`. On a large ledger build the indexes in a maintenance window.
- `create_ai_finops_spend_counters_table` — running spend per budget scope and period. No backfill is
  needed: a counter seeds itself from the ledger the first time it is read or incremented.

If you published the migrations, publish again (`--tag=ai-finops-migrations`) to get the two new files.

### 3. Price feeds are no longer downloaded inside a request

1.x downloaded the LiteLLM file (≈5.6 MB) or the OpenRouter list the first time a price was needed
with an empty cache — inside the AI call. In 2.0 `all()` / `find()` only read the cache.

- Run the scheduler (`php artisan schedule:run` every minute). The package schedules
  `ai-finops:sync-prices` on `pricing.sync_cron` (default `0 4 * * *`). Set `pricing.schedule=false` to
  schedule it yourself.
- Run `php artisan ai-finops:sync-prices` once after deploying, or feed prices stay empty until the
  first scheduled run (manual prices and estimates are used meanwhile).
- Point `pricing.cache_store` at a store **shared by the whole platform**. In a multi-tenant app whose
  default cache is tenant-prefixed, each tenant would otherwise keep its own copy.
- `POST pricing/sync` now queues a `SyncPricesJob` and answers **202** `{queued, models, synced_at}`
  (the `synced` key is gone). With the `sync` queue driver the job completes before the response.

### 4. Behaviour changes to check

| Area | 1.x | 2.0 | To keep the old behaviour |
|---|---|---|---|
| Budget spend | `SUM(cost_total)` on the ledger per hard budget per call | atomic counters (rolling periods still read the ledger) | `budgets.spend_source = 'ledger'` |
| `user_id` on the ledger | never set | TraceContext `user_id` → `users.resolver` → authenticated user id | `users.from_auth = false` |
| Pre-flight attribution | tenant from the resolver only | tenant, user, purpose, cost center, agent step from TraceContext, then resolvers | — |
| Actual-cost middleware | global response middleware on every HTTP response, matched by body shape | handler middleware only on `actual_cost.hosts`, never on streams, only JSON bodies | add hosts to `actual_cost.hosts` |
| OpenRouter `credit_to_currency` | default `1.0`: credits relabelled as base currency | default `null`: credits are USD, converted via `currency.rates` | set `credit_to_currency => 1.0` |
| Currency of feed prices | stored in USD even when `currency.base` is not USD | converted to the base currency when `currency.rates` / `fx_provider` knows the rate; otherwise unchanged | leave `currency.rates` empty |
| Errors in the hooks | metering: thrown inside the AI call; run events: silently ignored | logged, counted, `MeteringFailed` dispatched, never thrown | — |
| Errors in the pre-flight check | DB errors fail open, other errors thrown | every error except a block fails open and is reported | — |
| Package routes | registered on every domain | `routes.domain` can pin them to one host; `routes.enabled` reads `AI_FINOPS_ROUTES` | — |

### 5. Code-level breaking changes

Only relevant if you extend or construct package classes by hand:

- `MeteringListener::__construct()` gained `FxConverter $fx, FailureReporter $failures`;
  `RunObserver::__construct()` gained the same two; `EnforcementListener::__construct()` gained
  `TraceContext $trace, FailureReporter $failures`; `DatabaseUsageRecorder::__construct()` now takes
  `(Config, SpendCounters, DeferredLedgerBuffer, FailureReporter, Application)`. Resolve them from the
  container instead of `new`.
- `MeteringListener::tokensFromUsage()` expects the laravel/ai 1.x `Usage` / `TextUsage`.
- `LiteLLMPricingSource` / `OpenRouterPricingSource` now extend `CachedFeedPricingSource` and implement
  the new `IndexedPricingSource` (`find(string $model)`); `all()` never syncs. Custom `PricingSource`
  implementations keep working unchanged (the registry falls back to `all()`).
- `HttpUsageCaptureMiddleware::make()` was replaced by `handler(Closure $capture, bool $storeRaw, array $hosts)`
  (a Guzzle handler middleware for `Http::globalMiddleware`) and the static `capture()`.
- `BudgetExceededException` keeps its constructor's first three arguments and adds
  `kind` (`Enums\BlockKind`), `tenantId`, `policyId`, `approvalId`; build it with `fromDecision()`.
- `AiCallEnvelope` gained a trailing `keySource`; `TraceContext::set()/within()` accept `user_id` and
  `key_source`.

### 6. New, optional

- `recording.mode = terminating | queue` to take the ledger INSERT off the response time.
- `Reporting\SpendReport` for console pages (per tenant, purpose, model, day, key source, cost method).
- `observability.log_channel` / `observability.metrics_store`, `Events\MeteringFailed`.

### Companion admin

`padosoft/laravel-ai-finops-admin` (^1.5) requires `padosoft/laravel-ai-finops:^1.7`, so composer will
not install it next to 2.0 until a release of the admin widens that constraint. Its pricing page reads
`models` from `POST pricing/sync`, which 2.0 still returns.
