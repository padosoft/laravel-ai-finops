# Laravel AI FinOps

> **Govern every euro your AI spends.** Cross-provider metering, budgets, policy enforcement,
> chargeback, forecasting and cost‑aware routing for Laravel — the FinOps/governance brick for AI agents.

Official documentation: **https://doc.laravel-ai-finops.padosoft.com**

<p>
  <a href="https://github.com/padosoft/laravel-ai-finops/actions/workflows/ci.yml"><img src="https://github.com/padosoft/laravel-ai-finops/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <img src="https://img.shields.io/badge/PHP-8.3%20%7C%208.4%20%7C%208.5-777BB4" alt="PHP">
  <img src="https://img.shields.io/badge/Laravel-12%20%7C%2013-FF2D20" alt="Laravel">
  <img src="https://img.shields.io/badge/laravel%2Fai-%5E1.6-6366F1" alt="laravel/ai">
  <img src="https://img.shields.io/badge/license-Apache--2.0-blue" alt="License">
</p>

![Laravel AI FinOps](resources/laravel-ai-finops-banner.png)

`laravel-ai-finops` plugs into the official [`laravel/ai`](https://github.com/laravel/ai) SDK at a
**single point** and meters **every** AI call — any provider, any model — then lets you set budgets,
enforce policies, attribute spend, forecast overruns and route by quality‑per‑dollar. It is
**zero‑hard‑dependency** on the rest of your stack: every sibling integration is an opt‑in seam.

---

## Table of Contents
- [Why it's different](#why-its-different)
- [Quick start](#quick-start)
- [How it works](#how-it-works)
- [Running it in production (2.0)](#running-it-in-production-20)
- [Features](#features)
- [Web Admin Panel](#web-admin-panel)
- [API overview](#api-overview)
- [Artisan commands](#artisan-commands)
- [Integrations (opt‑in seams)](#integrations-optin-seams)
- [Configuration](#configuration)
- [Testing](#testing)
- [License](#license)

---

## Why it's different

Most tools either **track** cost or **block** it. This package does both, and goes further:

- 🎯 **One hook, every provider.** A single listener on the `laravel/ai` lifecycle meters OpenAI,
  Anthropic, Gemini, Mistral, DeepSeek, xAI, Bedrock, Azure, **and `padosoft/laravel-ai-regolo`** —
  no per‑provider wiring.
- 💸 **Always‑fresh, multi‑source pricing.** LiteLLM's 2,600+ model price DB **⊕ OpenRouter's live
  models API ⊕ your local manual prices** (for feed‑less providers like **regolo.ai** — EUR / per‑1M
  entry). A per‑provider authority map picks *who actually bills you*; unmapped providers fall back
  to the **freshest‑synced** feed (env‑configurable tie‑break). Manual overrides always win. Never
  ship stale hard‑coded prices again.
- 🧾 **Flat‑rate subscription coverage.** Pay a monthly plan (Claude Max, OpenAI Pro…)? Define a
  `[from, to]` window per provider and calls are metered at **€0** while covered (tokens still
  tracked); routing prefers covered providers to "stay within the plan", and you shorten the window
  the moment the provider says the quota is spent. Plus an optional per‑provider overhead % (e.g.
  OpenRouter's ~5.5% credit fee) folded into estimates — the raw ledger stays pass‑through.
- 🎯 **Truest‑cost cascade + we recover what `laravel/ai` throws away.** The official SDK normalizes
  every response to **tokens only** and **drops the provider's real billed cost** (and raw payload).
  We get it back: a global HTTP capture reads e.g. OpenRouter's `usage.cost` before it's discarded, so
  each call is priced by the truest number available — **(a) actual billed cost → (b) actual tokens ×
  your tariff → (c) estimated tokens × tariff** — and every ledger row records **which method** and
  **whether tokens were estimated**. Token estimation is built‑in (heuristic), with **exact counts via
  the optional [`yethee/tiktoken`](https://github.com/yethee/tiktoken-php)**. Media providers (fal.ai)
  are priced per second/image/megapixel.
- 🧱 **N‑scope budgets** (global → tenant → user → cost‑center → provider → model → agent → purpose) ×
  periods (daily…yearly + rolling), with soft/hard limits. A hard budget blocks further calls with
  HTTP **402**; pass a pre‑flight cost estimate (or use `diagnostics/estimate`) to also block the
  single call that *would* exceed.
- 🛡️ **Policy DSL + approvals** — declarative `block / require_approval / downgrade / throttle / queue`
  with a human approval workflow; scoped **kill switches**; HTTP **402** enforcement.
- 🧠 **Cost‑aware routing** — pick the cheapest model that clears a quality bar (quality from
  `eval-harness`).
- 🔮 **Forecasting & anomalies**, 🧪 **what‑if simulator** (replay traffic re‑priced on another model),
  📡 **live streaming meter with mid‑stream cutoff**, 🌱 **CO₂/ESG footprint**, 💳 **prepaid credit
  pools**, 📈 **provider price‑change watcher**, 🗣️ **NL FinOps copilot**.
- 🧾 **Chargeback/showback**, immutable **audit trail**, multi‑currency, multi‑tenant, GDPR‑friendly.
- 🔗 **Agentic glue** — a `trace‑id` + per‑step attribution stamps every call in an agent run, so a
  `laravel-flow` run's cost is broken down step‑by‑step under one trace.

Everything is **config‑toggleable** and **EU‑compliant by default**.

---

## Quick start

```bash
composer require padosoft/laravel-ai-finops
php artisan vendor:publish --tag=ai-finops-config
php artisan vendor:publish --tag=ai-finops-migrations
php artisan migrate
```

That's it — if you're already using `laravel/ai` (**^1.6**; older versions are declared in
`conflict`), **metering starts automatically**. Every agent prompt, embedding and stream is priced and
written to the usage ledger. Price feeds are downloaded **only** by the scheduled
`ai-finops:sync-prices` command (the package schedules it; make sure `schedule:run` is running) — never
inside a request. Upgrading from 1.x? Read [UPGRADE.md](UPGRADE.md).

Add a budget and watch enforcement kick in:

```php
use Padosoft\LaravelAiFinOps\Models\Budget;

Budget::create([
    'name' => 'Monthly cap', 'scope_type' => 'global',
    // Budgets compare against spend in the base currency (default USD). Set
    // ai-finops.currency.base = 'EUR' (plus currency.rates for USD feeds) to budget in euro.
    'limit_amount' => 500, 'currency' => 'USD', 'period' => 'monthly',
    'soft_limit_pct' => 80, 'hard' => true,
]);
// Once the hard limit is reached, further AI calls abort with HTTP 402.
// Pass a pre-flight estimate to also block the single call that would exceed.
```

Attribute an agent run's cost per step:

```php
app(\Padosoft\LaravelAiFinOps\Support\TraceContext::class)->within(
    ['trace_id' => $runId, 'agent_step' => 'summarize', 'tenant_id' => $tenantId],
    fn () => $agent->respond($prompt), // every laravel/ai call here is metered under this trace+step
);
```

---

## How it works

Each call becomes an **`AiCallEnvelope`** — a provider‑agnostic record (provider, model, tokens,
cost, currency, tenant, cost‑center, agent step, purpose, `trace‑id`). It flows through the hook:

1. **Pre‑flight** — estimate + `PolicyEngine` → `allow | block | throttle | downgrade | queue |
   require‑approval` (kill switches, guardrails, hard budgets, declarative policies).
2. **Post‑flight** — the **cost cascade** picks the truest number — provider's actual billed cost →
   actual tokens × tariff → estimated tokens × tariff (multi‑source pricing ⊕ overrides ⊕ subscription
   coverage) → append‑only **ledger**, recording `cost_method` (actual/computed/estimated/covered),
   `tokens_estimated`, `billed_cost`, and frozen price provenance (source, exact rates, upstream
   provider) → budgets, forecasts and alerts update.

3. **Run shape** — alongside the one row that prices the run, each
   generation **step** and each **tool** invocation is recorded with its usage, its wall time and,
   when it threw, its exception. A run delegated from another agent's tool records the invocation and
   the tool call it came from, so the chain can be walked in either direction.

The envelope is also the **cross‑package contract**: any Padosoft package can populate its context
tags so FinOps attributes and governs spend consistently.

**The hooks never break the AI call (2.0).** Metering, run events and budget counters swallow their own
errors: each one is logged as `ai-finops.<stage>.failed` (no prompt text), counted
(`FailureReporter::failures('metering')`) and dispatched as `Events\MeteringFailed` for your metrics.
Only a deliberate block — `BudgetExceededException` — ever stops a call; an infrastructure error in the
pre‑flight check fails open and is reported the same way.

---

## Running it in production (2.0)

| Concern | What the package does | Config |
|---|---|---|
| Price feeds | Read‑only on the request path; one small cache key per model; downloaded only by `ai-finops:sync-prices` (auto‑scheduled on `pricing.sync_cron`); a failed sync keeps the last known prices; manual prices are the fallback | `pricing.cache_store` (a **platform‑wide** store, not a tenant‑prefixed one), `pricing.schedule`, `pricing.memo_ttl` |
| Actual billed cost | The HTTP middleware only inspects responses of requests to `actual_cost.hosts`, never streams (`stream` option, `text/event-stream`, non‑seekable bodies) and only JSON | `pricing.actual_cost.*` |
| Ledger writes | `sync`, `terminating` (after the response) or `queue` (`RecordUsageJob`, retried). Every fallback is a direct write; a row that still cannot be written is logged in full for replay | `recording.mode`, `recording.queue.*` |
| Budget spend | Atomic per‑period counters (`ai_finops_spend_counters`), seeded once from the ledger; the pre‑flight check reads one row per hard budget instead of a `SUM`. Composite ledger indexes `(tenant_id, created_at)`, `(tenant_id, purpose_tag, created_at)`, `(user_id, created_at)` | `budgets.spend_source` (`counters` \| `ledger`) |
| Attribution | Tenant, **user**, purpose, cost center, agent step and key source come from `TraceContext` first, then the resolvers — identically in metering and in the pre‑flight check, so user/purpose budgets work | `tenancy.resolver`, `users.resolver`, `users.from_auth` |
| Currency | Any base currency (e.g. EUR) without an FX service: manual EUR prices are stored as‑is, USD feed prices are converted with a static rate; with no rate a cost keeps its own currency (never relabelled 1:1) | `currency.base`, `currency.rates`, `currency.fx_provider` |
| HTTP routes | Can be switched off, pinned to one domain, wrapped in your middleware | `routes.enabled`, `routes.domain`, `routes.middleware`, `routes.auth_middleware` |

### Multi‑tenant with one database per customer

Keep the FinOps tables on the **platform** connection and stamp each row with the customer key:

```php
// config/ai-finops.php
'storage' => ['connection' => 'platform'],          // ledger, budgets, counters, prices: platform DB
'tenancy' => [
    'enabled'  => true,
    'resolver' => fn () => app(TenantManager::class)->current()?->key, // works in jobs too
],
'routes' => ['enabled' => false],                    // or 'domain' => 'console.example.com'
```

Run the package migrations once, on the platform database. Around each AI feature, set what the
resolvers cannot know:

```php
app(TraceContext::class)->within(
    ['purpose_tag' => 'assistant', 'key_source' => $customerOwnKey ? 'tenant' : 'platform'],
    fn () => $agent->stream($prompt),
);
```

Read it back for a console page with `Reporting\SpendReport` — every method takes a `[from, to)` window
and an optional tenant, groups by currency and returns plain arrays (`calls`, `tokens_input`,
`tokens_output`, `cost`, `avg_cost`):

```php
$report = app(\Padosoft\LaravelAiFinOps\Reporting\SpendReport::class);
$report->byTenant($from, $to);              // spend per customer
$report->byPurpose($from, $to, 'acme');     // per feature (purpose_tag)
$report->byModel($from, $to);               // per provider + model
$report->daily($from, $to, 'acme');         // trend
$report->byKeySource($from, $to);           // platform key vs customer key
$report->byCostMethod($from, $to);          // actual vs computed vs estimated vs covered
```

A hard budget per customer is a `Budget` with `scope_type = 'tenant'`, `scope_id = <customer key>`.
When it blocks, the caller gets a typed exception it can tell apart from a provider error (laravel/ai
never fails over on it):

```php
try {
    $response = $agent->prompt($text);
} catch (\Padosoft\LaravelAiFinOps\Exceptions\BudgetExceededException $e) {
    // $e->kind: BlockKind::Budget | KillSwitch | Policy | Approval | Guardrail
    // $e->budgetId, $e->policyId, $e->tenantId, $e->blockReason (internal, not for end users)
}
```

---

## Features

| Area | What you get |
|------|--------------|
| Metering | Single `laravel/ai` hook; immutable usage ledger; multimodal token tracking |
| **Run shape** *(new)* | Per‑step cost, per‑tool wall time and the **who‑called‑whom chain** of agents invoked as tools — from the run events `laravel/ai` emits. A five‑step run stops being one number |
| **Failed‑run spend** *(new)* | A run that dies mid‑way never emits `AgentPrompted`, so every token it burned was invisible. Steps are accumulated and billed once, when the failure is terminal |
| Pricing | Multi‑source: LiteLLM ⊕ OpenRouter (live) ⊕ manual (regolo, EUR/per‑1M); per‑provider authority map → freshest‑sync → env tie‑break; overrides win; cache/discount aware |
| Subscriptions | Flat‑rate coverage windows → covered calls cost €0 (tokens tracked); per‑provider overhead % for estimates |
| Cost accuracy | Cascade: **actual billed cost** (recovered from the provider response that laravel/ai drops) → **actual tokens × tariff** → **estimated tokens × tariff**; per‑call `cost_method` + `tokens_estimated` + `billed_cost`. Token estimator (heuristic; exact via optional `yethee/tiktoken`). fal.ai priced per second/image/megapixel |
| Budgets | N‑scope hierarchy × periods; soft/hard; burndown; in‑flight enforcement |
| Delegation budgets | The meter behind [laravel-iam-agents](https://github.com/padosoft/laravel-iam-agents) budget-bounded delegated access: ledger-backed `DelegationBudgetGuard` — IAM refuses the agent's next token exchange when a delegation grant's caps (amount/tokens/calls) are consumed |
| Policies | DSL (scope + min‑cost + model) → block/approval/downgrade/throttle/queue; simulate |
| Approvals | Pending → approve/reject workflow |
| Kill switch | Global + per provider/tenant; config or stored |
| Chargeback | Cost centers + allocation report (showback/chargeback) |
| Forecast | Run‑rate projection + will‑exceed/exceed‑on; spike anomaly detection + ack |
| Routing | Quality‑per‑dollar model selection (eval‑harness seam) |
| What‑if | Replay historical traffic re‑priced on a target model → savings |
| Streaming | Live cost meter + mid‑stream cutoff helper |
| Credits | Prepaid pools + top‑up + ledger |
| Alerts | Multi‑channel rules (mail/Slack/Teams/webhook/SMS) at % thresholds |
| Footprint | Energy (kWh) + CO₂e estimate |
| Audit | Immutable log of every governance mutation |
| Copilot | Natural‑language questions over your spend (ai‑chat/AskMyDocs seam) |
| Price watch | Detect provider list‑price changes for watched models |

---

## Web Admin Panel

A **WOW, production-grade web admin panel** ships separately as
[`padosoft/laravel-ai-finops-admin`](https://github.com/padosoft/laravel-ai-finops-admin) — a
React + Vite + Tailwind console that drives every endpoint below: live cost dashboards, budgets &
burndown, policies & approvals, cost-aware routing, forecasting & anomalies, what-if, chargeback,
alerts, credit pools, CO₂/ESG and a natural-language FinOps copilot.

![AI FinOps admin dashboard](resources/screenshoots/Ai-Finops-Web-Panel-Dashboard-Dark.png)

```bash
composer require padosoft/laravel-ai-finops-admin
```

Then open `/admin/ai-finops`. The panel consumes this package's API (session + CSRF) — no mocks.

---

## API overview

All endpoints are mounted under `config('ai-finops.routes.prefix')` (default `api/ai-finops`, i.e.
URL path `/api/ai-finops`). The public `health` probe is open; every other endpoint is wrapped with
`auth_middleware`. Set `routes.domain` to answer on one host only, or `routes.enabled=false` to
register none.

`usage` (rows carry `cost_method` · `tokens_estimated` · `billed_cost`) · `usage/{id}` ·
`usage/{traceId}/trace` · `runs` (one row per invocation: steps, tools, failures, cost) · `runs/{invocationId}` (steps, tools, ledger rows, parent run and the runs it delegated to) · `diagnostics/estimate` (token counts **or** a `prompt`/`messages` to estimate) ·
`pricing/models` (`?source=`) ·
`pricing/sync` (queues a `SyncPricesJob`, 202) · `pricing/sync/status` (per‑source + `has_openrouter_key`) · `pricing/overrides` ·
`pricing/subscription-windows` (flat‑rate €0 canoni) · `budgets/*` · `policies/*` ·
`approvals/*` · `cost-centers` · `chargeback/report` · `routing/*` · `forecast` · `anomalies` ·
`whatif/*` · `footprint/*` · `credits/pools/*` · `alerts/*` · `price-watch/*` · `copilot/*` ·
`audit` · `settings` · `settings/kill-switch` · `dashboard/*`

> The companion **`laravel-ai-finops-admin`** (React + Vite + Tailwind) consumes this surface.

### Money precision (v1.3)

Money is financial data, so every cost amount is also exposed as a **fixed-precision
formatted decimal string** at 8 decimals — a stable, deterministic serialization for APIs
and storage (`number_format`'d from the float, not true arbitrary-precision decimal
arithmetic). `CostBreakdown` adds
`total_decimal` / `input_decimal` / `output_decimal` / `cached_decimal` (and the `*Decimal()` accessors);
`BudgetStatus` adds `limit_decimal` / `spent_decimal` / `remaining_decimal`. These are **additive** — the
existing `total` / `spent` / … float keys (and `percent`, a ratio) are kept, so existing consumers and the
admin cockpit are unaffected; consumers that want a stable, fixed-precision string representation of money
(rather than a float that varies in printed form) should read the `*_decimal` strings.

---

## Artisan commands

```bash
php artisan ai-finops:report --days=30     # spend summary
php artisan ai-finops:prune --days=730     # ledger retention
php artisan ai-finops:check-alerts         # evaluate alert thresholds (schedule it)
php artisan ai-finops:capture-prices       # snapshot watched model prices
php artisan ai-finops:sync-prices          # download price feeds into the platform cache (auto-scheduled)
```

---

## Integrations (opt‑in seams)

No hard dependency on sibling packages — bind an adapter to enable each:

| Contract | Enables | Backed by |
|----------|---------|-----------|
| `QualityScoreProvider` | cost‑aware routing | `padosoft/eval-harness` |
| `GuardrailProvider` | guardrail‑linked spend | `laravel-pii-redactor` / `laravel-ai-act-compliance` |
| `CopilotProvider` | NL FinOps copilot | `laravel-ai-chat` / `AskMyDocs` |
| `DelegationBudgetGuard` (from `padosoft/laravel-iam-contracts`) | budget‑bounded delegated access for AI agents — auto‑bound when `integrations.iam_delegation.enabled` is on | `laravel-iam-agents` — [guide](https://doc.laravel-ai-finops.padosoft.com/guides/delegation-budgets) |

```php
$this->app->singleton(\Padosoft\LaravelAiFinOps\Contracts\QualityScoreProvider::class, MyEvalHarnessScores::class);
```

Then flip the matching toggle under `config('ai-finops.integrations.*')` / `features.*`.

---

## Configuration

`config/ai-finops.php` toggles everything: master `enabled` / `metering` / `enforcement`, scoped
`kill_switch`, multi‑tenancy resolver, currency + FX, **multi‑source pricing**, per‑feature flags,
alert channels, footprint factors, retention. Sensible, EU‑friendly defaults out of the box.

**Multi‑source pricing** is config‑driven — enable feeds, pick who's authoritative per provider, and
break ties by freshness:

```php
'pricing' => [
    'overrides_win'  => true,                                   // manual prices always win
    'sources'        => ['manual', 'litellm', 'openrouter'],    // enabled, in precedence order
    'default_winner' => ['manual', 'litellm', 'openrouter'],    // tie / unknown-freshness order

    'openrouter' => [
        'enabled'       => env('AI_FINOPS_PRICING_OPENROUTER', false),
        'key'           => env('AI_FINOPS_PRICING_OPENROUTER_KEY'), // optional; exposed only as has_*
        'allow_keyless' => true,                                    // public list works without a key
    ],

    // "Who actually bills you": route a provider's price to a specific feed.
    'provider_source_map' => ['openrouter' => 'openrouter', 'regolo' => 'manual'],

    // Account-level overhead for ESTIMATES only (e.g. OpenRouter ~5.5% credit fee). Never the ledger.
    'fees' => ['openrouter' => ['markup_pct' => 5.5]],
],
```

Resolution order: **manual override → `provider_source_map` → freshest `synced_at` → `default_winner`**.
Feed‑less providers (e.g. **regolo.ai**, EUR / per‑1M) are entered by hand via `pricing/overrides`.
**Flat‑rate subscription windows** (`pricing/subscription-windows`) meter covered calls at **€0** while
active — the raw ledger stays pass‑through truth.

**Cost cascade & actual‑cost recovery.** Opt in to recover the provider's real billed cost that
`laravel/ai` discards (it keeps tokens only); a global HTTP middleware captures `usage.cost` only from
JSON responses of the listed hosts, never from streams (and never message content). Token estimation (cascade case c) is built‑in; install the
optional **`yethee/tiktoken`** for exact OpenAI/compatible counts (the heuristic is used otherwise):

```php
'pricing' => [
    // …sources / provider_source_map / fees as above…

    'actual_cost' => [
        'enabled'   => env('AI_FINOPS_ACTUAL_COST', false), // capture provider usage.cost (e.g. OpenRouter)
        'hosts'     => ['openrouter.ai'],
        // credit_to_currency null: credits are USD, converted via currency.rates
        'openrouter' => ['generation_lookup' => false, 'credit_to_currency' => null],
    ],
    'token_estimation' => ['enabled' => true, 'expected_output_ratio' => 1.0],
],
```

Each ledger row records `cost_method` (`actual` | `computed` | `estimated` | `covered`),
`tokens_estimated`, and `billed_cost` — so you can tell invoiced truth from a tariff estimate.
(For `actual` rows, `cost_total` is the provider's billed amount; the `cost_input`/`cost_output` split
is tariff‑derived for analytics and may not sum exactly to `cost_total`.)
Media providers (**fal.ai**) are priced per second/image/megapixel via a manual `unit` + `unit_rate`.

---

## Testing

```bash
composer install
vendor/bin/phpunit          # Unit + Feature + E2E
vendor/bin/pint --test      # code style
```

The suite is hermetic (no network). CI runs it on PHP 8.3 / 8.4 / 8.5 × Laravel 12 / 13 ×
`laravel/ai` 1.6 (lowest) and the newest ^1.6, so a rename in a laravel/ai minor breaks CI, not
production.

---

## License

Apache‑2.0 © [Padosoft](https://github.com/padosoft)
