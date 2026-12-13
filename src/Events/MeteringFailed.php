<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Events;

use Throwable;

/**
 * A FinOps hook swallowed an error so the AI call could carry on. Listen to it to
 * feed your own metrics/alerting; the package already logs it and bumps a counter.
 */
final class MeteringFailed
{
    /** @param array<string,mixed> $context */
    public function __construct(
        public readonly string $stage,
        public readonly Throwable $exception,
        public readonly array $context = [],
    ) {}
}
