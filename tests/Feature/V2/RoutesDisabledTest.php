<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Support\Facades\Route;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/** 2.0 — an app that only meters can switch every package route off. */
class RoutesDisabledTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('ai-finops.routes.enabled', false);
    }

    public function test_no_package_route_is_registered(): void
    {
        $this->assertNull(Route::getRoutes()->getByName('ai-finops.pricing.sync'));
        $this->getJson('/api/ai-finops/health')->assertNotFound();
    }
}
