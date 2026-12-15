<?php

declare(strict_types=1);

namespace Tests;

use App\Models\Organization;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\URL;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        foreach ([
            'APP_CONFIG_CACHE',
            'APP_EVENTS_CACHE',
            'APP_PACKAGES_CACHE',
            'APP_ROUTES_CACHE',
            'APP_SERVICES_CACHE',
        ] as $cacheEnvVar) {
            $cachePath = getenv($cacheEnvVar);

            if (is_string($cachePath) && $cachePath !== '' && file_exists($cachePath)) {
                unlink($cachePath);
            }
        }

        parent::setUp();

        // Keep projections/reactors synchronous in tests, even if local
        // docker-compose defaults use redis queues for app runtime.
        config()->set('queue.default', 'sync');
        config()->set('broadcasting.default', 'log');

        // Tests should not be blocked by API rate limiting.
        $this->withoutMiddleware(ThrottleRequests::class);

        // RefreshDatabase migrates once and rolls each test back. This still
        // migrates so tests that do not use that trait have a schema.
        $this->artisan('migrate');

        // The admin panel has tenancy (ADR-0067 decision 16). Tests that build
        // panel URLs without a tenant act in the default organization, as a
        // single-organization installation does.
        URL::defaults(['tenant' => Organization::DEFAULT_SLUG]);
    }
}
