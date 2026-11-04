<?php

namespace Tests;

use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\FileStore;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Cache;

abstract class TestCase extends BaseTestCase
{
    /**
     * Give every test its own cache namespace.
     *
     * Rate limiter state lives in the default cache store. On the array store each test
     * gets a fresh container, which hid a leak for the life of the project; CI runs
     * CACHE_STORE=redis, where the state survives the whole run. Because the per-IP
     * limits are keyed on the request address and every test calls from 127.0.0.1, the
     * whole suite shared one bucket and later tests got 429.
     *
     * The prefix is randomised before the application boots, so config('cache.prefix')
     * and every store built from it — including the one the rate limiter holds — are
     * already namespaced by the time anything reads them. Nothing is deleted and
     * nothing is flushed, so pointing the suite at a shared or production Redis cannot
     * destroy data that is not this test's own. Keys carry their normal TTL and expire.
     *
     * FileStore ignores the prefix and ArrayStore has no namespace of its own, so those
     * two are cleared directly. Both are process- or project-local: the file cache lives
     * under storage/framework/cache in this checkout, never on a shared server.
     */
    protected function setUp(): void
    {
        $prefix = 'mozia-test-'.bin2hex(random_bytes(8)).'-';

        putenv("CACHE_PREFIX={$prefix}");
        $_ENV['CACHE_PREFIX'] = $prefix;
        $_SERVER['CACHE_PREFIX'] = $prefix;

        parent::setUp();

        $store = Cache::store()->getStore();

        if ($store instanceof FileStore || $store instanceof ArrayStore) {
            $store->flush();
        }
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        putenv('CACHE_PREFIX');
        unset($_ENV['CACHE_PREFIX'], $_SERVER['CACHE_PREFIX']);
    }
}
