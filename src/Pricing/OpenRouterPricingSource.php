<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Pricing;

/**
 * Pricing fed by the OpenRouter live models API (https://openrouter.ai/api/v1/models).
 * OpenRouter passes provider list prices through WITHOUT an inference markup, so the
 * per-token figures map directly. Responses are normalized into the LiteLLM-style
 * attribute map so ModelPrice::fromLiteLLM keeps working. The public list needs no
 * key; a configured key (never serialized) only raises limits / unlocks endpoints.
 * Read-only on the request path: only `sync()` downloads (see CachedFeedPricingSource).
 */
class OpenRouterPricingSource extends CachedFeedPricingSource
{
    public function name(): string
    {
        return 'openrouter';
    }

    protected function cacheKey(): string
    {
        return 'ai-finops:pricing:openrouter';
    }

    protected function fetch(): ?array
    {
        $url = (string) $this->config->get(
            'ai-finops.pricing.openrouter.url',
            'https://openrouter.ai/api/v1/models'
        );

        try {
            $request = $this->http->acceptJson()->timeout(60);
            $key = $this->config->get('ai-finops.pricing.openrouter.key');
            if (is_string($key) && $key !== '') {
                $request = $request->withToken($key);
            }
            $response = $request->get($url);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful()) {
            return null;
        }

        $rows = $response->json('data');

        if (! is_array($rows)) {
            return null;
        }

        $map = [];
        foreach ($rows as $model) {
            if (! is_array($model) || ! isset($model['id']) || ! is_string($model['id'])) {
                continue;
            }
            $map[$model['id']] = $this->normalize($model);
        }

        return $map;
    }

    /**
     * Map an OpenRouter model entry to the LiteLLM-style attribute array.
     *
     * @param  array<string,mixed>  $model
     * @return array<string,mixed>
     */
    private function normalize(array $model): array
    {
        $pricing = is_array($model['pricing'] ?? null) ? $model['pricing'] : [];

        $attr = [
            'input_cost_per_token' => isset($pricing['prompt']) ? (float) $pricing['prompt'] : null,
            'output_cost_per_token' => isset($pricing['completion']) ? (float) $pricing['completion'] : null,
            'cache_read_input_token_cost' => isset($pricing['input_cache_read']) ? (float) $pricing['input_cache_read'] : null,
            'cache_creation_input_token_cost' => isset($pricing['input_cache_write']) ? (float) $pricing['input_cache_write'] : null,
            'litellm_provider' => $this->provider($model),
            'mode' => 'chat',
        ];

        return array_filter($attr, static fn ($value) => $value !== null);
    }

    /**
     * @param  array<string,mixed>  $model
     */
    private function provider(array $model): ?string
    {
        $top = $model['top_provider'] ?? null;
        if (is_array($top) && isset($top['provider']) && is_string($top['provider'])) {
            return $top['provider'];
        }

        $id = (string) $model['id'];
        $prefix = explode('/', $id)[0] ?? '';

        return $prefix !== '' ? $prefix : null;
    }

    protected function enabled(): bool
    {
        if (! (bool) $this->config->get('ai-finops.pricing.openrouter.enabled', false)) {
            return false;
        }

        $key = $this->config->get('ai-finops.pricing.openrouter.key');

        return (bool) $this->config->get('ai-finops.pricing.openrouter.allow_keyless', true)
            || (is_string($key) && $key !== '');
    }
}
