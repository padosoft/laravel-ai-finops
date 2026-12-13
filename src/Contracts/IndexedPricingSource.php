<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Contracts;

/**
 * A PricingSource that can answer for one model without loading its whole catalog
 * (2.0). The registry prefers `find()` on the hot path — the AI call — and keeps
 * `all()` for listings.
 */
interface IndexedPricingSource extends PricingSource
{
    /**
     * LiteLLM-style attributes for one model, or null when unknown.
     *
     * @return array<string,mixed>|null
     */
    public function find(string $model): ?array;
}
