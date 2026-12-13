<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Pricing;

/**
 * Pricing mirror backed by the LiteLLM model price database (2,600+ models).
 * Read-only on the request path: only `sync()` (scheduled `ai-finops:sync-prices`)
 * downloads the file. See {@see CachedFeedPricingSource} for the cache rules.
 */
class LiteLLMPricingSource extends CachedFeedPricingSource
{
    public function name(): string
    {
        return 'litellm';
    }

    protected function cacheKey(): string
    {
        return 'ai-finops:pricing:litellm';
    }

    protected function enabled(): bool
    {
        return (bool) $this->config->get('ai-finops.pricing.litellm.enabled', true);
    }

    protected function fetch(): ?array
    {
        $url = (string) $this->config->get(
            'ai-finops.pricing.litellm.url',
            'https://raw.githubusercontent.com/BerriAI/litellm/main/model_prices_and_context_window.json'
        );

        try {
            $response = $this->http->timeout(60)->get($url);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $data = $response->json();

        if (! is_array($data)) {
            return null;
        }

        // The LiteLLM file includes a non-model "sample_spec" entry; drop it.
        unset($data['sample_spec']);

        return $data;
    }
}
