<?php

declare(strict_types=1);

namespace Padosoft\LaravelAiFinOps\Tests\Feature\V2;

use Illuminate\Support\Facades\Route;
use Padosoft\LaravelAiFinOps\Tests\TestCase;

/** 2.0 — package routes can be pinned to one domain (and extra middleware). */
class RouteScopeTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('ai-finops.routes.domain', 'console.example.test');
    }

    public function test_routes_answer_only_on_the_configured_domain(): void
    {
        $this->assertSame('console.example.test', Route::getRoutes()->getByName('ai-finops.pricing.sync')?->getDomain());

        $this->getJson('http://console.example.test/api/ai-finops/health')->assertOk();
        $this->getJson('http://customer.example.test/api/ai-finops/health')->assertNotFound();
    }
}
