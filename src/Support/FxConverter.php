<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Padosoft\LaravelAiFinOps\Data\CostBreakdown;

/**
 * Converts amounts between currencies.
 *
 * Rates come, in order, from:
 *   1. `currency.rates` — a static map "1 unit of X = n units of the BASE currency"
 *      (e.g. base EUR, `['USD' => 0.92]`). No external service needed.
 *   2. `currency.fx_provider` — callable|class-string returning rate(from, to).
 * `rate()` keeps the 1.x behaviour (1:1 when nothing is known); `knownRate()` returns
 * null instead, so callers can choose not to convert rather than convert wrongly.
 */
class FxConverter
{
    public function __construct(private readonly Config $config) {}

    public function rate(string $from, string $to): float
    {
        return $this->knownRate($from, $to) ?? 1.0;
    }

    /** The rate from → to, or null when neither the static map nor the provider knows it. */
    public function knownRate(string $from, string $to): ?float
    {
        $from = strtoupper($from);
        $to = strtoupper($to);

        if ($from === $to) {
            return 1.0;
        }

        $static = $this->staticRate($from, $to);
        if ($static !== null) {
            return $static;
        }

        $provider = $this->config->get('ai-finops.currency.fx_provider');

        if (is_string($provider) && class_exists($provider)) {
            $provider = app($provider);
        }

        if (is_callable($provider)) {
            try {
                $rate = $provider($from, $to);
            } catch (\Throwable) {
                return null;
            }

            if (is_numeric($rate) && $rate > 0) {
                return (float) $rate;
            }
        }

        return null;
    }

    public function convert(float $amount, string $from, string $to): float
    {
        return round($amount * $this->rate($from, $to), 8);
    }

    public function base(): string
    {
        return strtoupper((string) $this->config->get('ai-finops.currency.base', 'USD'));
    }

    /**
     * Express a cost in the base currency when the rate is known. Without a rate the
     * cost is returned untouched (never converted 1:1 by accident) and the second
     * element is null; with one, the second element is the rate applied.
     *
     * @return array{0: CostBreakdown, 1: float|null}
     */
    public function toBase(CostBreakdown $cost): array
    {
        $base = $this->base();

        if (strtoupper($cost->currency) === $base) {
            return [$cost, null];
        }

        $rate = $this->knownRate($cost->currency, $base);
        if ($rate === null) {
            return [$cost, null];
        }

        return [new CostBreakdown(
            total: round($cost->total * $rate, CostBreakdown::SCALE),
            input: round($cost->input * $rate, CostBreakdown::SCALE),
            output: round($cost->output * $rate, CostBreakdown::SCALE),
            cached: round($cost->cached * $rate, CostBreakdown::SCALE),
            currency: $base,
        ), $rate];
    }

    private function staticRate(string $from, string $to): ?float
    {
        $rates = array_change_key_case((array) $this->config->get('ai-finops.currency.rates', []), CASE_UPPER);
        $base = $this->base();
        $rates[$base] = 1.0;

        $fromRate = $rates[$from] ?? null;
        $toRate = $rates[$to] ?? null;

        if (! is_numeric($fromRate) || ! is_numeric($toRate) || (float) $fromRate <= 0 || (float) $toRate <= 0) {
            return null;
        }

        return (float) $fromRate / (float) $toRate;
    }
}
