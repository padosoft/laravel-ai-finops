<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Support;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Container\Container;

/**
 * Resolves the current tenant id (and, since 2.0, the current user id) from the
 * configured resolvers (callable|class-string). Attribution only: a resolver that
 * throws yields null instead of breaking the AI call.
 */
class TenantResolver
{
    public function __construct(
        private readonly Config $config,
        private readonly Container $container,
    ) {}

    public function resolve(): string|int|null
    {
        if (! $this->config->get('ai-finops.tenancy.enabled', false)) {
            return null;
        }

        return $this->call($this->config->get('ai-finops.tenancy.resolver'));
    }

    /**
     * The user the call is made for: `users.resolver` when configured, otherwise the
     * authenticated user's id when `users.from_auth` is true (default). Needed for
     * user-scoped budgets, which never matched in 1.x because the id was never set.
     */
    public function resolveUser(): string|int|null
    {
        $resolver = $this->config->get('ai-finops.users.resolver');

        if ($resolver !== null) {
            return $this->call($resolver);
        }

        if (! $this->config->get('ai-finops.users.from_auth', true) || ! $this->container->bound('auth')) {
            return null;
        }

        try {
            $id = $this->container->make('auth')->id();
        } catch (\Throwable) {
            return null;
        }

        return is_string($id) || is_int($id) ? $id : null;
    }

    private function call(mixed $resolver): string|int|null
    {
        if ($resolver === null) {
            return null;
        }

        // Accept a class-string (invokable) even when not explicitly bound — a
        // common Laravel pattern; the container can resolve concrete classes.
        if (is_string($resolver) && ($this->container->bound($resolver) || class_exists($resolver))) {
            $resolver = $this->container->make($resolver);
        }

        if (is_callable($resolver)) {
            try {
                $value = $resolver();
            } catch (\Throwable) {
                return null;
            }

            return is_string($value) || is_int($value) ? $value : null;
        }

        return null;
    }
}
