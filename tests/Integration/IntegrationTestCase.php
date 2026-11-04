<?php

namespace Tests\Integration;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;

/**
 * Base case for tests that talk to a running system.
 *
 * There is no RefreshDatabase here, and that is the point: the application under test is
 * a *separate process*, so a transaction opened in this process would hide every fixture
 * from the server and roll back nothing the server wrote. Fixtures are committed, and
 * each test cleans up what it made.
 */
abstract class IntegrationTestCase extends BaseTestCase
{
    use CreatesApplication;

    protected function setUp(): void
    {
        parent::setUp();

        $this->guardDisposableTarget();
    }

    /**
     * These tests write and delete real rows and real objects. Refuse to run unless the
     * environment has declared itself disposable -- a misconfigured DB_DATABASE is
     * otherwise indistinguishable from a correct one until the damage is done.
     */
    protected function guardDisposableTarget(): void
    {
        $marker = env('MOZIA_INTEGRATION');

        if ($marker !== true && $marker !== 'true') {
            $this->fail('MOZIA_INTEGRATION is not true. The integration suite writes and deletes real data and will not run against an environment that has not declared itself disposable.');
        }

        $database = (string) DB::connection()->getDatabaseName();

        if (! str_contains($database, 'integration') && ! str_contains($database, 'test')) {
            $this->fail("Refusing to run destructive integration tests against database '{$database}'.");
        }
    }

    public function baseUrl(): string
    {
        $url = (string) env('MOZIA_INTEGRATION_BASE_URL');

        if ($url === '') {
            $this->fail('MOZIA_INTEGRATION_BASE_URL is not set; there is no running application to test.');
        }

        return rtrim($url, '/');
    }

    /**
     * Public, not protected: the suite's helper functions live at file scope and need
     * to build URLs for the test they are given.
     */
    public function apiUrl(string $path): string
    {
        return $this->baseUrl().'/api/'.ltrim($path, '/');
    }
}
