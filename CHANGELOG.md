# Changelog

All notable changes to `padosoft/laravel-ai-finops` are documented here. Earlier releases are described
in the [GitHub releases](https://github.com/padosoft/laravel-ai-finops/releases).

## 2.0.1 — unreleased

### Fixed
- **Streamed calls are checked before the provider.** laravel/ai dispatches `StreamingAgent` (a subclass of
  `PromptingAgent`) for streams, and Laravel's dispatcher delivers an event only to listeners of its exact
  class or of an interface, never of a parent class: budgets and kill switches never stopped a stream. The
  pre-flight check is now registered on `StreamingAgent` too.
- **Streamed runs release their run-events accumulator.** The run observer listened to `AgentPrompted` only;
  it now also listens to `AgentStreamed`.
- Every hook on a laravel/ai event goes through `LaravelAiFinOpsServiceProvider::eventFamily()`, which adds the
  known subclasses; a test fails if a laravel/ai event that extends a hooked one is left without listeners.

## 2.0.0

Breaking release: see [UPGRADE.md](UPGRADE.md).

### Changed
- **laravel/ai ^1.6.** Usage is read from `inputTokens` / `outputTokens` (cache and reasoning from
  `TextUsage`), embeddings from their `Usage` object; `conflict: laravel/ai <1.6`.
- **The hooks never fail the AI call.** Metering, run events, budget counters and listener resolution
  catch every error; each is logged (`ai-finops.<stage>.failed`), counted and dispatched as
  `MeteringFailed`. The pre-flight check fails open on anything but a deliberate block.
- **Price feeds out of the request path.** Feeds are read from `pricing.cache_store` only (one key per
  model, short per-process memo `pricing.memo_ttl`) and downloaded only by the new scheduled
  `ai-finops:sync-prices` command; a failed sync keeps the last known prices. `POST pricing/sync`
  queues `SyncPricesJob` (202).
- **Actual-cost middleware scoped.** Only requests to `pricing.actual_cost.hosts`, never streamed
  responses, only JSON bodies; OpenRouter credits are treated as USD unless `credit_to_currency` is set.
- **Budget spend from atomic counters** (`ai_finops_spend_counters`, self-seeding from the ledger);
  `budgets.spend_source=ledger` restores 1.x. Composite ledger indexes on `(tenant_id, created_at)`,
  `(tenant_id, purpose_tag, created_at)`, `(user_id, created_at)`.
- **User and ambient context in pre-flight.** `user_id` is resolved (TraceContext → `users.resolver` →
  auth) and recorded; tenant, user, purpose, cost center and agent step from TraceContext are used by the
  pre-flight check, so user- and purpose-scoped budgets block.
- **Base currency without mandatory FX.** `currency.rates` static map; feed prices are converted to the
  base currency when a rate is known and keep their own currency otherwise (never relabelled 1:1).
- **Routes** can be pinned to `routes.domain`; `routes.enabled` reads `AI_FINOPS_ROUTES`.

### Added
- `recording.mode` (`sync` | `terminating` | `queue`) with `RecordUsageJob` and direct-write fallbacks.
- `Reporting\SpendReport`: per tenant, purpose, model, day, key source and cost method.
- `key_source` ledger column (TraceContext `key_source`: platform key vs customer key).
- `BudgetExceededException::$kind` (`Enums\BlockKind`), `tenantId`, `policyId`, `approvalId`.
- CI matrix: PHP 8.3/8.4/8.5 × Laravel 12/13 × laravel/ai 1.6 and latest; Pint job.
