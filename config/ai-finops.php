<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Master switches
    |--------------------------------------------------------------------------
    | `enabled` gates RUNTIME behavior: route registration and (from M1) the
    | metering hook. Config and migration publishing remain available even when
    | disabled, so the package can still be installed and managed.
    | `metering` records usage; `enforcement` applies budgets/policies
    | (block/throttle/etc) — disabling it keeps observability without blocking.
    */
    'enabled' => env('AI_FINOPS_ENABLED', true),
    'metering' => env('AI_FINOPS_METERING', true),
    'enforcement' => env('AI_FINOPS_ENFORCEMENT', true),

    /*
    | Global kill switch. When true, ALL governed AI calls are blocked.
    | Scoped kill switches (per provider/tenant/feature) live in storage.
    */
    'kill_switch' => env('AI_FINOPS_KILL_SWITCH', false),

    /*
    |--------------------------------------------------------------------------
    | Multi-tenancy
    |--------------------------------------------------------------------------
    | Resolver returns the current tenant id (string|int|null). Default null
    | = single-tenant. Override with a callable/class in the host app.
    */
    'tenancy' => [
        'enabled' => env('AI_FINOPS_TENANCY', false),
        'resolver' => null, // callable|class-string resolving the current tenant id
    ],

    /*
    | The user a call is made for (2.0) — recorded on the ledger and matched by
    | user-scoped budgets, both when metering and in the pre-flight check. A
    | TraceContext `user_id` always wins; otherwise `resolver`
    | (callable|class-string), otherwise the authenticated user's id.
    */
    'users' => [
        'resolver' => null,
        'from_auth' => env('AI_FINOPS_USER_FROM_AUTH', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Currency
    |--------------------------------------------------------------------------
    */
    /*
    | `base` is the currency the ledger and budgets are kept in (USD or EUR, or any
    | ISO code). No FX service is required: manual prices entered in the base
    | currency are recorded as-is, and feed prices (LiteLLM/OpenRouter are USD) are
    | converted with the static `rates` map — "1 unit of X = n units of base" — or
    | the optional `fx_provider`. When no rate is known a cost keeps its own
    | currency instead of being relabelled 1:1.
    */
    'currency' => [
        'base' => env('AI_FINOPS_CURRENCY', 'USD'),
        'display' => env('AI_FINOPS_DISPLAY_CURRENCY', 'EUR'),
        'rates' => [
            // e.g. with base EUR: 'USD' => (float) env('AI_FINOPS_USD_RATE', 0.92),
        ],
        'fx_provider' => null, // callable|class-string returning rate(from, to): float
    ],

    /*
    |--------------------------------------------------------------------------
    | Pricing (multi-source)
    |--------------------------------------------------------------------------
    | Multiple price feeds resolve together. A local Padosoft DB override (the
    | `manual` source) always wins when `overrides_win` is true. Otherwise the
    | per-provider `provider_source_map` decides which feed is authoritative for
    | a given provider ("who actually bills you"); when a provider is unmapped,
    | the source with the freshest `synced_at` wins, and ties fall back to the
    | `default_winner` order. NB: neither LiteLLM nor OpenRouter timestamps
    | individual prices — "freshness" is OUR last successful per-source sync.
    */
    'pricing' => [
        'overrides_win' => true, // local Padosoft DB entries (manual) override feeds

        // Enabled sources, in default-precedence order (first = highest).
        'sources' => ['manual', 'litellm', 'openrouter'],

        // Tie / unknown-freshness winner order.
        'default_winner' => ['manual', 'litellm', 'openrouter'],

        'litellm' => [
            'enabled' => env('AI_FINOPS_PRICING_LITELLM', true),
            'url' => env('AI_FINOPS_PRICING_LITELLM_URL', 'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json'),
        ],

        // OpenRouter live models API. The public listing needs no key; a key
        // (never serialized) raises rate limits and unlocks per-endpoint prices
        // (Phase 2). OpenRouter passes provider list prices through WITHOUT an
        // inference markup; its ~5.5% credit top-up fee is modeled in `fees`.
        'openrouter' => [
            'enabled' => env('AI_FINOPS_PRICING_OPENROUTER', false),
            'url' => env('AI_FINOPS_PRICING_OPENROUTER_URL', 'https://openrouter.ai/api/v1/models'),
            'key' => env('AI_FINOPS_PRICING_OPENROUTER_KEY'), // optional; exposed only as has_* boolean
            'allow_keyless' => true, // the public model list works without a key
            'use_endpoints' => false, // Phase 2: per-provider endpoint prices (3–10× spread)
        ],

        // Feeds are downloaded ONLY by `ai-finops:sync-prices`, never inside a
        // request; with `schedule` on, the package schedules it on `sync_cron`.
        'sync_cron' => env('AI_FINOPS_PRICING_SYNC_CRON', '0 4 * * *'),
        'schedule' => env('AI_FINOPS_PRICING_SCHEDULE', true),

        // Cache store holding the downloaded feeds. Use a store SHARED by the whole
        // platform (not a tenant-prefixed one), e.g. a dedicated Redis store.
        // null = the default cache store.
        'cache_store' => env('AI_FINOPS_PRICING_CACHE_STORE'),

        // Seconds a process keeps a resolved price before re-reading the cache, so
        // long-lived workers pick up a new sync / manual price without a restart.
        'memo_ttl' => env('AI_FINOPS_PRICING_MEMO_TTL', 60),

        // Which source is authoritative per provider (the "who bills you" rule).
        // Unmapped providers fall through to freshest-sync / default_winner.
        'provider_source_map' => [
            'openrouter' => 'openrouter',
            'regolo' => 'manual',
            // openai/anthropic/azure/bedrock/vertex/fal_ai/… default to litellm
        ],

        // Per-provider account-level overhead applied to ESTIMATES only (what-if,
        // forecast, preflight) — never to the raw metered ledger. Percent.
        'fees' => [
            // 'openrouter' => ['markup_pct' => 5.5],
        ],

        // Recover the provider's ACTUAL billed cost that laravel/ai drops during
        // normalization (it keeps tokens only). When enabled, a global Http handler
        // middleware reads usage.cost ONLY from responses of requests to `hosts`
        // (exact host or subdomain), never from streamed responses, and only from
        // JSON bodies. Every other HTTP call of the app is left untouched.
        'actual_cost' => [
            'enabled' => env('AI_FINOPS_ACTUAL_COST', false),
            'hosts' => ['openrouter.ai'],
            'store_raw' => false, // also stash the captured usage/cost block in metadata
            'openrouter' => [
                'generation_lookup' => false,   // confirm via GET /generation?id= (+1 HTTP)
                // null (default): credits are USD and converted via currency.rates.
                // A number: amount × factor, labelled in the base currency (1.x).
                'credit_to_currency' => null,
            ],
        ],

        // Cost cascade fallback: when a response carries neither cost nor token usage,
        // estimate tokens then apply the tariff (flagged tokens_estimated). Heuristic by
        // default; auto-upgrades to exact counts if the optional yethee/tiktoken is installed.
        'token_estimation' => [
            'enabled' => true,
            'expected_output_ratio' => 1.0, // preflight: assume output ≈ input × ratio
        ],

        'discounts' => [
            'prompt_cache' => true,
            'batch_api' => true,
            'committed_use' => true,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | laravel/ai hook
    |--------------------------------------------------------------------------
    | The single metering point. The package degrades gracefully if laravel/ai
    | is absent (metering becomes a no-op until calls are reported manually).
    */
    'hook' => [
        'auto_register' => true,
        'estimate_preflight' => true,
        'stream_meter' => true, // live token/cost meter + mid-stream cutoff
    ],

    /*
    |--------------------------------------------------------------------------
    | Storage / retention
    |--------------------------------------------------------------------------
    */
    /*
    |--------------------------------------------------------------------------
    | Run events (laravel/ai 0.11+)
    |--------------------------------------------------------------------------
    |
    | Per-step and per-tool observability of an agent run: where the cost went,
    | what a failed run had already spent, and which tool is slow or throwing.
    | Needs laravel/ai ^0.11 — on older versions the listener is simply never
    | registered and the rest of the package is unaffected.
    |
    */

    'run_events' => [
        'enabled' => env('AI_FINOPS_RUN_EVENTS', true),

        // Exception messages are provider text and can quote the prompt back at
        // you, so capture is opt-out and what is stored is bounded.
        'capture_error_messages' => env('AI_FINOPS_RUN_EVENT_ERROR_MESSAGES', true),
        'error_message_limit' => env('AI_FINOPS_RUN_EVENT_ERROR_LIMIT', 500),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ledger writes (2.0)
    |--------------------------------------------------------------------------
    | `sync` writes the row during the call. `terminating` writes it after the
    | HTTP response is sent (synchronously outside HTTP: queue, console, Octane).
    | `queue` dispatches a RecordUsageJob (retried; a failed dispatch writes
    | directly). No mode drops rows: every fallback is a direct write and a write
    | that keeps failing is logged in full. Budget counters are always updated
    | synchronously, and the pre-flight check always runs synchronously.
    */
    'recording' => [
        'mode' => env('AI_FINOPS_RECORDING_MODE', 'sync'), // sync|terminating|queue
        'queue' => [
            'connection' => env('AI_FINOPS_RECORDING_QUEUE_CONNECTION'),
            'queue' => env('AI_FINOPS_RECORDING_QUEUE'),
        ],
    ],

    /*
    | Budget spend source (2.0). `counters` reads the atomic per-period spend
    | counters (one row per scope+period, incremented when a call is metered);
    | `ledger` is the 1.x SUM over the ledger. Rolling periods always use the
    | ledger.
    */
    'budgets' => [
        'spend_source' => env('AI_FINOPS_BUDGET_SPEND_SOURCE', 'counters'),
    ],

    /*
    | Swallowed hook errors (2.0): logged as `ai-finops.<stage>.failed` on this
    | channel (null = default) and counted in `metrics_store` (null = the pricing
    | cache store, else default). Listen to Events\MeteringFailed for your metrics.
    */
    'observability' => [
        'log_channel' => env('AI_FINOPS_LOG_CHANNEL'),
        'metrics_store' => env('AI_FINOPS_METRICS_STORE'),
    ],

    'storage' => [
        // Multi-tenant apps with one database per customer: point this at the
        // PLATFORM connection; `tenant_id` then carries the customer key.
        'connection' => env('AI_FINOPS_DB_CONNECTION', null),
        'table_prefix' => 'ai_finops_',
        'retention_days' => env('AI_FINOPS_RETENTION_DAYS', 730),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP / API
    |--------------------------------------------------------------------------
    | `middleware` wraps ALL package routes (default ['api'] — portable and
    | available even outside a full HTTP kernel). `auth_middleware` is applied
    | ON TOP of privileged (non-public) endpoints introduced from M1 onward;
    | only the public `health` probe omits it, and no endpoint returns secrets.
    | When serving the admin, set `middleware` => ['web'] so session + CSRF are
    | active; the admin package also adds session/CSRF wrappers under
    | `/admin/ai-finops/*`.
    */
    'routes' => [
        'enabled' => env('AI_FINOPS_ROUTES', true),
        // 2.0: restrict every package route to one host (e.g. the platform console
        // domain). null = all domains (1.x behaviour).
        'domain' => env('AI_FINOPS_ROUTES_DOMAIN'),
        'prefix' => 'api/ai-finops',
        'middleware' => ['api'],
        'auth_middleware' => ['auth'],
    ],

    /*
    | The HTTP status returned when a hard budget/policy blocks a request.
    */
    'block_status' => 402,

    /*
    |--------------------------------------------------------------------------
    | Audit trail
    |--------------------------------------------------------------------------
    | Records created/updated/deleted events for governance models (budgets,
    | policies, kill-switches, cost-centers, approvals, pricing overrides).
    */
    'audit' => [
        'enabled' => env('AI_FINOPS_AUDIT', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Feature toggles (enterprise + WOW)
    |--------------------------------------------------------------------------
    */
    'features' => [
        'budgets' => true,
        'policies' => true,
        'approvals' => true,
        'chargeback' => true,
        'alerts' => true,
        'forecast' => true,
        'anomaly_detection' => true,
        'cost_aware_routing' => false, // requires eval-harness quality scores
        'whatif' => true,
        'price_watch' => true,
        'credit_pools' => false,
        'copilot' => false, // requires laravel-ai-chat / AskMyDocs
        'carbon_footprint' => true,
        'guardrail_linked_spend' => false, // requires pii-redactor / ai-act-compliance
    ],

    /*
    |--------------------------------------------------------------------------
    | Alerting channels (configured; secrets resolved from env/storage)
    |--------------------------------------------------------------------------
    */
    'alerts' => [
        'default_thresholds' => [50, 80, 100], // percent of budget
        'channels' => [
            'mail' => ['enabled' => true],
            'slack' => ['enabled' => false],
            'teams' => ['enabled' => false],
            'webhook' => ['enabled' => false],
            'sms' => ['enabled' => false],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Carbon / energy footprint (ESG)
    |--------------------------------------------------------------------------
    | Rough estimate: energy (kWh) = tokens/1000 × kwh_per_1k_tokens; emissions
    | (gCO2e) = energy × grid_gco2_per_kwh. Defaults are conservative placeholders;
    | tune per your providers/region.
    */
    'footprint' => [
        'kwh_per_1k_tokens' => env('AI_FINOPS_KWH_PER_1K', 0.0005),
        'grid_gco2_per_kwh' => env('AI_FINOPS_GCO2_PER_KWH', 400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Integrations with sibling Padosoft packages (optional, off by default)
    |--------------------------------------------------------------------------
    */
    'integrations' => [
        'eval_harness' => ['enabled' => false],
        'ai_act_compliance' => ['enabled' => false],
        'pii_redactor' => ['enabled' => false],
        'price_intelligence' => ['enabled' => false],
        'flow' => ['enabled' => false], // trace-id propagation for per-step cost
        // Budget-bounded delegation (laravel-iam-agents): bind the ledger-backed
        // DelegationBudgetGuard so IAM refuses token exchanges once a delegation
        // grant's budget (amount/tokens/calls) is exhausted. Requires
        // padosoft/laravel-iam-contracts (dev-suggested).
        'iam_delegation' => ['enabled' => false],
    ],
];
