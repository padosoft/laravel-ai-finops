<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Http\Controllers;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Padosoft\LaravelAiFinOps\Jobs\SyncPricesJob;
use Padosoft\LaravelAiFinOps\Models\PricingOverride;
use Padosoft\LaravelAiFinOps\Pricing\PricingSourceManager;

class PricingController
{
    private const SYNC_AT_KEY = 'ai-finops:pricing:synced_at';

    public function models(Request $request, PricingSourceManager $sources): JsonResponse
    {
        $search = strtolower((string) $request->string('search'));
        $sourceFilter = (string) $request->string('source');
        $limit = min(500, max(1, (int) $request->integer('limit', 100)));

        $models = [];
        foreach ($sources->merged() as $model => $attr) {
            if ($search !== '' && ! str_contains(strtolower((string) $model), $search)) {
                continue;
            }
            if ($sourceFilter !== '' && ($attr['_source'] ?? null) !== $sourceFilter) {
                continue;
            }
            $models[] = [
                'model' => $model,
                'provider' => $attr['litellm_provider'] ?? null,
                'input_cost_per_token' => $attr['input_cost_per_token'] ?? null,
                'output_cost_per_token' => $attr['output_cost_per_token'] ?? null,
                'source' => $attr['_source'] ?? null,
            ];
            if (count($models) >= $limit) {
                break;
            }
        }

        return response()->json(['data' => $models, 'count' => count($models)]);
    }

    /**
     * 2.0: the download never runs inside this request — a SyncPricesJob is queued
     * (202). With the `sync` queue driver it completes before the response, so the
     * returned `synced_at` / `models` already reflect it; on a real queue they show
     * the last known state and `pricing/sync/status` reports the result later.
     */
    public function sync(Dispatcher $bus, PricingSourceManager $sources): JsonResponse
    {
        $bus->dispatch(new SyncPricesJob);

        $latest = null;
        $models = 0;
        foreach ($sources->sources() as $source) {
            $at = $source->syncedAt();
            if ($at !== null && ($latest === null || $at > $latest)) {
                $latest = $at;
            }
            $models += count($source->all());
        }

        return response()->json([
            'queued' => true,
            'models' => $models,
            'synced_at' => $latest?->format(\DateTimeInterface::ATOM) ?? Cache::get(self::SYNC_AT_KEY),
        ], 202);
    }

    public function syncStatus(PricingSourceManager $sources): JsonResponse
    {
        $list = [];
        $total = 0;

        foreach ($sources->sources() as $source) {
            $count = count($source->all());
            $total += $count;
            $list[] = [
                'name' => $source->name(),
                'synced_at' => $source->syncedAt()?->format(\DateTimeInterface::ATOM),
                'models' => $count,
            ];
        }

        return response()->json([
            'synced_at' => Cache::get(self::SYNC_AT_KEY),
            'models' => $total,
            'sources' => $list,
            // Secret presence only — the key itself is never serialized.
            'has_openrouter_key' => filled(config('ai-finops.pricing.openrouter.key')),
        ]);
    }

    public function overrides(): JsonResponse
    {
        return response()->json(['data' => PricingOverride::query()->orderBy('model')->get()]);
    }

    public function storeOverride(Request $request): JsonResponse
    {
        $data = $this->validateOverride($request);

        $override = PricingOverride::updateOrCreate(
            ['model' => $data['model'], 'provider' => $data['provider'] ?? null],
            $data,
        );

        return response()->json($override, $override->wasRecentlyCreated ? 201 : 200);
    }

    public function updateOverride(Request $request, string $id): JsonResponse
    {
        $override = PricingOverride::query()->findOrFail($id);
        $override->update($this->validateOverride($request));

        return response()->json($override);
    }

    public function destroyOverride(string $id): JsonResponse
    {
        PricingOverride::query()->findOrFail($id)->delete();

        return response()->json(['deleted' => true]);
    }

    /** @return array<string,mixed> */
    private function validateOverride(Request $request): array
    {
        return $request->validate([
            'model' => ['required', 'string', 'max:128'],
            'provider' => ['nullable', 'string', 'max:64'],
            'input_cost_per_token' => ['required', 'numeric', 'min:0'],
            'output_cost_per_token' => ['required', 'numeric', 'min:0'],
            'cache_read_cost_per_token' => ['nullable', 'numeric', 'min:0'],
            'cache_write_cost_per_token' => ['nullable', 'numeric', 'min:0'],
            // `sometimes` (not nullable): the column is non-null with a default, so
            // omit it when absent rather than persisting NULL.
            'currency' => ['sometimes', 'string', 'size:3'],
            // Operators can enter feed-less prices per-million (e.g. regolo, EUR) or,
            // for media providers (fal.ai), a non-token unit + its rate.
            'unit' => ['sometimes', 'in:per_token,per_million,per_second,per_image,per_megapixel,per_request'],
            'unit_rate' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
    }
}
