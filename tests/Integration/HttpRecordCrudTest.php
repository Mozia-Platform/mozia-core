<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Integration\IntegrationFixture;
use Tests\Integration\IntegrationTestCase;

/**
 * Real HTTP against a served application, real PostgreSQL, real Redis.
 *
 * Nothing is faked and nothing is mocked: every request below crosses a socket to a
 * separate PHP process, which reads and writes the same PostgreSQL database this test
 * inspects directly, and whose cache, session and queue all live in a real Redis.
 */
uses(IntegrationTestCase::class);

beforeEach(function (): void {
    $this->fixture = IntegrationFixture::create('notes');
});

afterEach(function (): void {
    $this->fixture->destroy();
});

it('refuses an unauthenticated record read over real HTTP', function (): void {
    $response = IntegrationFixture::http()
        ->withHeaders(['Accept' => 'application/json'])
        ->get($this->apiUrl("apps/{$this->fixture->app->id}/collections/{$this->fixture->collection->id}/records"));

    expect($response->status())->toBe(401);
});

it('refuses a key belonging to another app', function (): void {
    $other = IntegrationFixture::create('other-notes');

    try {
        $response = IntegrationFixture::http()
            ->withHeaders($other->masterHeaders())
            ->get($this->apiUrl("apps/{$this->fixture->app->id}/collections/{$this->fixture->collection->id}/records"));

        expect($response->status())->toBeIn([401, 403, 404]);
    } finally {
        $other->destroy();
    }
});

it('performs an authorized record lifecycle end to end', function (): void {
    $appId = $this->fixture->app->id;
    $collectionId = $this->fixture->collection->id;
    $base = $this->apiUrl("apps/{$appId}/collections/{$collectionId}/records");

    // CREATE
    $created = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())
        ->post($base, ['data' => ['title' => 'integration', 'body' => 'written over HTTP']]);

    expect($created->status())->toBe(201);
    $recordId = $created->json('data.id');
    expect($recordId)->toBeInt();

    // The row is in PostgreSQL, written by the *other* process.
    $row = DB::table('records')->where('id', $recordId)->first();
    expect($row)->not->toBeNull()
        ->and(json_decode((string) $row->data, true)['title'])->toBe('integration');

    // READ
    $shown = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())->get("{$base}/{$recordId}");
    expect($shown->status())->toBe(200)
        ->and($shown->json('data.data.title'))->toBe('integration');

    // UPDATE
    $updated = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())
        ->put("{$base}/{$recordId}", ['data' => ['title' => 'updated', 'body' => 'still over HTTP']]);
    expect($updated->status())->toBe(200);
    expect(json_decode((string) DB::table('records')->where('id', $recordId)->value('data'), true)['title'])
        ->toBe('updated');

    // LIST
    $listed = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())->get($base);
    expect($listed->status())->toBe(200)
        ->and(collect($listed->json('data'))->pluck('id'))->toContain($recordId);

    // DELETE
    $deleted = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())->delete("{$base}/{$recordId}");
    expect($deleted->status())->toBeIn([200, 204]);

    $after = IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())->get("{$base}/{$recordId}");
    expect($after->status())->toBe(404);
});

it('refuses a write from a public client key', function (): void {
    // FIX-02: a public key never authorizes a record write, whatever the route allows.
    $response = IntegrationFixture::http()->withHeaders($this->fixture->clientHeaders())
        ->post(
            $this->apiUrl("apps/{$this->fixture->app->id}/collections/{$this->fixture->collection->id}/records"),
            ['data' => ['title' => 'should not land']],
        );

    expect($response->status())->toBeIn([401, 403]);
    expect(DB::table('records')->where('collection_id', $this->fixture->collection->id)->count())->toBe(0);
});

it('uses a real Redis for application cache', function (): void {
    expect(config('cache.default'))->toBe('redis');

    $key = 'integration:probe:'.bin2hex(random_bytes(6));
    cache()->put($key, 'present', 60);

    // Read it back through the Redis client rather than the cache facade, so the
    // assertion is about Redis holding the value and not about the cache abstraction.
    $prefix = config('cache.prefix');
    expect(Redis::connection('cache')->exists($prefix.$key))->toBe(1);

    cache()->forget($key);
    expect(Redis::connection('cache')->exists($prefix.$key))->toBe(0);
});

it('records api request logs for served traffic', function (): void {
    $before = DB::table('api_request_logs')->where('app_id', $this->fixture->app->id)->count();

    IntegrationFixture::http()->withHeaders($this->fixture->masterHeaders())
        ->get($this->apiUrl("apps/{$this->fixture->app->id}/collections/{$this->fixture->collection->id}/records"));

    expect(DB::table('api_request_logs')->where('app_id', $this->fixture->app->id)->count())
        ->toBeGreaterThan($before);
});
