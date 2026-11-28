<?php

use App\Enums\AppKeyType;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\Query\QueryDTO;
use Illuminate\Support\Facades\Event;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

beforeEach(function (): void {
    // PROD-01: these assert on subscription authorization, which needs a deployment
    // that can serve realtime at all.
    enableRealtimeTransport();
});

/**
 * FIX-02B.1 — public client keys do not implicitly reach server-only collections.
 *
 * FIX-02B closed collections to app-user sessions. A public key type — the credential
 * shipped inside a browser bundle or an app binary, which anyone can extract — still read
 * every record carrying no read ACL, and server-written rows carry none. These tests are
 * about that boundary: public keys read a collection only where the owner said so, and
 * they never write.
 */
dataset('public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

/** @param array<string, bool>|null $publicKey */
function b1Collection(App $app, ?array $publicKey, string $name = 'items', ?array $appUser = null): Collection
{
    return Collection::factory()->create([
        'app_id' => $app->id,
        'name' => $name,
        'schema' => null,
        'app_user_permissions' => $appUser,
        'public_key_permissions' => $publicKey,
    ]);
}

function b1Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

function b1Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

function b1Record(App $app, Collection $collection, string $title = 'server secret', ?array $acl = null): Record
{
    return Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => $title],
        'acl' => $acl,
    ]);
}

/*
|--------------------------------------------------------------------------
| Default-deny for public keys
|--------------------------------------------------------------------------
*/

test('a public key cannot list or show records in a collection it was not granted', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'entitlements');
    $record = b1Record($app, $collection);
    $headers = b1Key($app, $type);

    // The record carries no ACL, which before FIX-02B.1 was exactly what made it readable.
    $this->getJson(b1Url($app, $collection), $headers)->assertNotFound();
    $this->getJson(b1Url($app, $collection, $record), $headers)->assertNotFound();
})->with('public key types');

test('opting a collection in for app users does not open it to public keys', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'notes', appUser: ['create' => true, 'read' => true]);
    $record = b1Record($app, $collection, 'members only');
    $headers = b1Key($app, $type);

    $this->getJson(b1Url($app, $collection), $headers)->assertNotFound();
    $this->getJson(b1Url($app, $collection, $record), $headers)->assertNotFound();
})->with('public key types');

test('an explicitly public collection is readable by a public key', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, ['read' => true], 'announcements');
    $record = b1Record($app, $collection, 'launch day');
    $headers = b1Key($app, $type);

    $this->getJson(b1Url($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data');
    $this->getJson(b1Url($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'launch day');
})->with('public key types');

test('only boolean true opens a collection to a public key', function (mixed $value): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, ['read' => $value], 'coerced');
    b1Record($app, $collection);

    $this->getJson(b1Url($app, $collection), b1Key($app, AppKeyType::JavascriptKey))->assertNotFound();
})->with([
    'string true' => 'true',
    'integer one' => 1,
    'string one' => '1',
    'string yes' => 'yes',
]);

/*
|--------------------------------------------------------------------------
| The record ACL still applies on top
|--------------------------------------------------------------------------
*/

test('a public collection still hides records carrying a read ACL', function (): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, ['read' => true], 'announcements');
    $open = b1Record($app, $collection, 'public post', null);
    $restricted = b1Record($app, $collection, 'private post', ['read' => ['users' => [4242]]]);
    $headers = b1Key($app, AppKeyType::JavascriptKey);

    $this->getJson(b1Url($app, $collection, $open), $headers)->assertOk();
    $this->getJson(b1Url($app, $collection, $restricted), $headers)->assertNotFound();

    $this->getJson(b1Url($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.data.title', 'public post');
});

/*
|--------------------------------------------------------------------------
| Public keys never write, however the collection is configured
|--------------------------------------------------------------------------
*/

test('a public key cannot write an explicitly public collection', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, ['read' => true], 'announcements', appUser: ['create' => true, 'update' => true, 'delete' => true]);
    $record = b1Record($app, $collection, 'original');
    $headers = b1Key($app, $type);

    $this->postJson(b1Url($app, $collection), ['data' => ['title' => 'injected']], $headers)->assertForbidden();
    $this->putJson(b1Url($app, $collection, $record), ['data' => ['title' => 'tampered']], $headers)->assertForbidden();
    $this->patchJson(b1Url($app, $collection, $record), ['data' => ['title' => 'tampered']], $headers)->assertForbidden();
    $this->deleteJson(b1Url($app, $collection, $record), [], $headers)->assertForbidden();

    expect(Record::query()->count())->toBe(1)
        ->and($record->fresh()->data['title'])->toBe('original');
})->with('public key types');

test('granting a write action to a public key is rejected outright', function (string $action): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'notes');
    $master = b1Key($app, AppKeyType::MasterKey);

    // The message matters: an operator opening a collection needs to be told why the
    // grant was refused, not just that validation failed.
    $response = $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'public_key_permissions' => ['read' => true, $action => true],
    ], $master)->assertStatus(422);

    // The error key itself contains a dot, so it cannot be addressed as a JSON path.
    expect($response->json('errors')["public_key_permissions.{$action}"][0])
        ->toBe('Public app keys cannot be granted write access.');

    expect($collection->fresh()->public_key_permissions)->toBeNull();
})->with(['create', 'update', 'delete']);

test('the same refusal message is given when creating a collection', function (string $action): void {
    $app = App::factory()->create();
    $master = b1Key($app, AppKeyType::MasterKey);

    $response = $this->postJson("/api/apps/{$app->id}/collections", [
        'name' => 'notes',
        'public_key_permissions' => ['read' => true, $action => true],
    ], $master)->assertStatus(422);

    expect($response->json('errors')["public_key_permissions.{$action}"][0])
        ->toBe('Public app keys cannot be granted write access.');

    expect(Collection::query()->count())->toBe(0);
})->with(['create', 'update', 'delete']);

/*
|--------------------------------------------------------------------------
| Collection metadata
|--------------------------------------------------------------------------
*/

test('a public key does not see server-only collections in the listing', function (AppKeyType $type): void {
    $app = App::factory()->create();
    b1Collection($app, null, 'entitlements');
    b1Collection($app, ['read' => true], 'announcements');
    $headers = b1Key($app, $type);

    $response = $this->getJson("/api/apps/{$app->id}/collections", $headers)->assertOk();

    expect(array_column($response->json('data'), 'name'))->toBe(['announcements'])
        ->and($response->json('meta.total'))->toBe(1);
})->with('public key types');

test('a public key cannot read a server-only collections schema by id', function (): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'entitlements');

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}", b1Key($app, AppKeyType::JavascriptKey))
        ->assertNotFound();
});

test('a secret key still sees every collection', function (): void {
    $app = App::factory()->create();
    b1Collection($app, null, 'entitlements');
    b1Collection($app, ['read' => true], 'announcements');
    $headers = b1Key($app, AppKeyType::RestApiKey);

    $this->getJson("/api/apps/{$app->id}/collections", $headers)
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

/*
|--------------------------------------------------------------------------
| Search and relations
|--------------------------------------------------------------------------
*/

test('search does not return server-only records to a public key', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $serverOnly = b1Collection($app, null, 'entitlements');
    $public = b1Collection($app, ['read' => true], 'announcements');
    b1Record($app, $serverOnly, 'NEEDLE enterprise plan');
    b1Record($app, $public, 'NEEDLE launch day');

    $response = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE", b1Key($app, $type))->assertOk();

    expect($response->json('data'))->toHaveCount(1)
        ->and($response->json('data.0.data.title'))->toBe('NEEDLE launch day');
})->with('public key types');

test('a public key cannot target a server-only collection through search', function (): void {
    $app = App::factory()->create();
    $serverOnly = b1Collection($app, null, 'entitlements');
    b1Collection($app, ['read' => true], 'announcements');
    b1Record($app, $serverOnly, 'NEEDLE enterprise plan');

    $response = $this->getJson(
        "/api/apps/{$app->id}/search?q=NEEDLE&collection_id={$serverOnly->id}",
        b1Key($app, AppKeyType::JavascriptKey),
    )->assertOk();

    expect($response->json('data'))->toBeEmpty();
});

test('a relation include cannot pull a server-only collection for a public key', function (): void {
    $app = App::factory()->create();

    $serverOnly = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'prices',
        'public_key_permissions' => null,
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string', 'required' => true]]],
    ]);

    $public = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'products',
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'price', 'type' => 'relation', 'target_collection' => 'prices', 'mode' => 'one'],
        ]],
    ]);

    $price = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $serverOnly->id,
        'data' => ['title' => 'WHOLESALE-SECRET'],
        'acl' => null,
    ]);
    $product = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $public->id,
        'data' => ['title' => 'Widget', 'price' => $price->id],
        'acl' => null,
    ]);

    $body = $this->getJson(b1Url($app, $public, $product).'?include=price', b1Key($app, AppKeyType::JavascriptKey))
        ->assertOk()
        ->getContent();

    expect($body)->not->toContain('WHOLESALE-SECRET');
});

/*
|--------------------------------------------------------------------------
| Realtime
|--------------------------------------------------------------------------
*/

test('a public key cannot subscribe to a server-only collection', function (AppKeyType $type): void {
    $app = App::factory()->create();
    b1Collection($app, null, 'entitlements');

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => 'entitlements'], b1Key($app, $type))
        ->assertNotFound();
})->with('public key types');

test('a public key can subscribe to an explicitly public collection', function (): void {
    $app = App::factory()->create();
    b1Collection($app, ['read' => true], 'announcements');

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => 'announcements'], b1Key($app, AppKeyType::JavascriptKey))
        ->assertCreated();
});

test('a secret key can still subscribe to a server-only collection', function (): void {
    $app = App::factory()->create();
    b1Collection($app, null, 'entitlements');

    $this->postJson("/api/apps/{$app->id}/realtime/subscribe", ['collection' => 'entitlements'], b1Key($app, AppKeyType::RestApiKey))
        ->assertCreated();
});

test('closing a collection stops delivery to a public keys existing subscription', function (): void {
    Event::fake([RealtimeRecordEvent::class]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = b1Collection($app, ['read' => true], 'announcements');
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);

    app(RealtimeSubscriptionManager::class)->subscribe(new RealtimeSubscription(
        id: 'b1-sub',
        appId: $app->id,
        collectionId: $collection->id,
        connectionId: 'b1-conn',
        channelToken: 'b1-channel',
        queryDto: new QueryDTO(conditions: []),
        credential: new RealtimeCredentialReference(RealtimeCredentialReference::APP_KEY, $key->id),
        createdAt: now()->toISOString(),
    ));

    $record = b1Record($app, $collection, 'live');

    $emit = function () use ($app, $collection, $record): void {
        app()->call([
            new BroadcastRealtimeEventJob($app->id, $collection->id, 'record.created', [
                'id' => $record->id,
                'collection_id' => $collection->id,
                'data' => $record->data ?? [],
                'acl' => $record->acl,
                'created_at' => $record->created_at?->toISOString(),
                'updated_at' => now()->addSecond()->toISOString(),
            ], null),
            'handle',
        ]);
    };

    $emit();
    expect(Event::dispatched(RealtimeRecordEvent::class))->toHaveCount(1);

    $collection->update(['public_key_permissions' => null]);

    $emit();
    expect(Event::dispatched(RealtimeRecordEvent::class))->toHaveCount(1);
});

/*
|--------------------------------------------------------------------------
| No uplift from a denied or expired session to the key
|--------------------------------------------------------------------------
*/

test('an expired session does not fall back to the app keys privileges', function (): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, ['read' => true], 'announcements');
    $record = b1Record($app, $collection, 'public post');
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $raw = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->subMinute(),
    ]);

    // Both headers present. The session is dead and the key alone could read this
    // collection -- the request must still be rejected rather than silently downgraded
    // to the broader credential.
    $headers = ['X-Mozia-Session-Token' => $raw] + b1Key($app, AppKeyType::JavascriptKey);

    $this->getJson(b1Url($app, $collection, $record), $headers)->assertUnauthorized();
    $this->getJson(b1Url($app, $collection), $headers)->assertUnauthorized();
    $this->getJson("/api/apps/{$app->id}/search?q=public", $headers)->assertUnauthorized();
});

test('a session denied by the collection gate does not fall back to the key', function (): void {
    $app = App::factory()->create();
    // Readable by a public key, closed to app users: the session must not be downgraded
    // into the more permissive credential when the gate refuses it.
    $collection = b1Collection($app, ['read' => true], 'announcements', appUser: null);
    $record = b1Record($app, $collection, 'public post');
    $appUser = AppUser::factory()->create(['app_id' => $app->id]);

    $raw = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    $headers = ['X-Mozia-Session-Token' => $raw] + b1Key($app, AppKeyType::JavascriptKey);

    $this->getJson(b1Url($app, $collection, $record), $headers)->assertNotFound();
    $this->getJson(b1Url($app, $collection), $headers)->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Cross-app isolation
|--------------------------------------------------------------------------
*/

test('a public key from one app cannot read another apps public collection', function (): void {
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $collectionB = b1Collection($appB, ['read' => true], 'announcements');
    b1Record($appB, $collectionB, 'other app post');

    $this->getJson(b1Url($appB, $collectionB), b1Key($appA, AppKeyType::JavascriptKey))
        ->assertForbidden();
});

test('a public key cannot search another app', function (): void {
    $appA = App::factory()->create();
    $appB = App::factory()->create();
    $collectionB = b1Collection($appB, ['read' => true], 'announcements');
    b1Record($appB, $collectionB, 'NEEDLE other app');

    // A1: search now authenticates through AuthenticateAppUser like the records route, so
    // it refuses a foreign key the same way, 403. It used to answer 401 through
    // ResolveAppContext, which scoped the key lookup by app.
    $this->getJson("/api/apps/{$appB->id}/search?q=NEEDLE", b1Key($appA, AppKeyType::JavascriptKey))
        ->assertForbidden()
        ->assertJsonMissingPath('data');
});

/*
|--------------------------------------------------------------------------
| Server-key semantics unchanged
|--------------------------------------------------------------------------
*/

test('a secret key still reads a server-only collection', function (): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'entitlements');
    $record = b1Record($app, $collection, 'enterprise plan');
    $headers = b1Key($app, AppKeyType::RestApiKey);

    $this->getJson(b1Url($app, $collection), $headers)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson(b1Url($app, $collection, $record), $headers)->assertOk();
});

test('a master key still reads everything, ACL included', function (): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'entitlements');
    $record = b1Record($app, $collection, 'enterprise plan', ['read' => ['users' => [4242]]]);

    $this->getJson(b1Url($app, $collection, $record), b1Key($app, AppKeyType::MasterKey))->assertOk();
});

test('the permission map is withheld from public keys and shown to managers', function (): void {
    $app = App::factory()->create();
    b1Collection($app, ['read' => true], 'announcements');

    $this->getJson("/api/apps/{$app->id}/collections", b1Key($app, AppKeyType::JavascriptKey))
        ->assertOk()
        ->assertJsonMissingPath('data.0.public_key_permissions');

    $this->getJson("/api/apps/{$app->id}/collections", b1Key($app, AppKeyType::MasterKey))
        ->assertOk()
        ->assertJsonPath('data.0.public_key_permissions.read', true);
});

test('a secret key can grant and revoke public-key read access', function (): void {
    $app = App::factory()->create();
    $collection = b1Collection($app, null, 'announcements');
    b1Record($app, $collection, 'launch day');
    $master = b1Key($app, AppKeyType::MasterKey);
    $public = b1Key($app, AppKeyType::JavascriptKey);

    $this->getJson(b1Url($app, $collection), $public)->assertNotFound();

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'public_key_permissions' => ['read' => true],
    ], $master)->assertOk()->assertJsonPath('data.public_key_permissions.read', true);

    $this->getJson(b1Url($app, $collection), $public)->assertOk()->assertJsonCount(1, 'data');

    $this->putJson("/api/apps/{$app->id}/collections/{$collection->id}", [
        'public_key_permissions' => null,
    ], $master)->assertOk();

    $this->getJson(b1Url($app, $collection), $public)->assertNotFound();
});

test('a collection created without public-key permissions is closed to them', function (): void {
    $app = App::factory()->create();
    $master = b1Key($app, AppKeyType::MasterKey);

    $id = $this->postJson("/api/apps/{$app->id}/collections", ['name' => 'fresh'], $master)
        ->assertCreated()->json('data.id');

    $collection = Collection::query()->findOrFail($id);

    expect($collection->public_key_permissions)->toBeNull();

    $this->getJson(b1Url($app, $collection), b1Key($app, AppKeyType::JavascriptKey))->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Schema history is schema
|--------------------------------------------------------------------------
*/

test('a public key cannot read the migration history of a server-only collection', function (AppKeyType $type): void {
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'prices',
        'public_key_permissions' => null,
        'schema' => ['fields' => [['name' => 'wholesale_cost', 'type' => 'number']]],
    ]);
    app(\App\Services\CollectionMigrationService::class)->record($collection, null, $collection->schema, 'Initial');

    $response = $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/migrations", b1Key($app, $type));

    $response->assertNotFound();
    expect($response->getContent())->not->toContain('wholesale_cost');
})->with('public key types');

test('a public key reads the migration history of a collection it was granted', function (): void {
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'announcements',
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [['name' => 'title', 'type' => 'string']]],
    ]);
    app(\App\Services\CollectionMigrationService::class)->record($collection, null, $collection->schema, 'Initial');

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/migrations", b1Key($app, AppKeyType::JavascriptKey))
        ->assertOk();
});

test('a secret key still reads migration history of a server-only collection', function (): void {
    $app = App::factory()->create();
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'prices',
        'public_key_permissions' => null,
        'schema' => ['fields' => [['name' => 'wholesale_cost', 'type' => 'number']]],
    ]);
    app(\App\Services\CollectionMigrationService::class)->record($collection, null, $collection->schema, 'Initial');

    $this->getJson("/api/apps/{$app->id}/collections/{$collection->id}/migrations", b1Key($app, AppKeyType::RestApiKey))
        ->assertOk();
});

/*
|--------------------------------------------------------------------------
| The listing pages over what the caller can see, not over gaps
|--------------------------------------------------------------------------
*/

test('the collections listing does not leave gaps where hidden collections sat', function (): void {
    $app = App::factory()->create();

    foreach (range(1, 25) as $i) {
        b1Collection($app, null, "server-{$i}");
    }
    foreach (range(1, 3) as $i) {
        b1Collection($app, ['read' => true], "public-{$i}");
    }

    $headers = b1Key($app, AppKeyType::JavascriptKey);

    $page = $this->getJson("/api/apps/{$app->id}/collections?limit=20&skip=0", $headers)->assertOk();

    // Every granted collection on the first page, a stable total, and no empty pages to
    // walk: paging with limit=1 would otherwise count and locate the hidden ones exactly.
    expect($page->json('data'))->toHaveCount(3)
        ->and($page->json('meta.total'))->toBe(3);

    $names = array_column($page->json('data'), 'name');
    sort($names);
    expect($names)->toBe(['public-1', 'public-2', 'public-3']);

    $secondPage = $this->getJson("/api/apps/{$app->id}/collections?limit=20&skip=20", $headers)->assertOk();
    expect($secondPage->json('data'))->toBeEmpty()
        ->and($secondPage->json('meta.total'))->toBe(3);
});

test('walking the listing one at a time reveals no hidden positions', function (): void {
    $app = App::factory()->create();
    b1Collection($app, null, 'hidden-a');
    b1Collection($app, ['read' => true], 'visible');
    b1Collection($app, null, 'hidden-b');

    $headers = b1Key($app, AppKeyType::JavascriptKey);
    $seen = [];

    foreach (range(0, 2) as $skip) {
        $page = $this->getJson("/api/apps/{$app->id}/collections?limit=1&skip={$skip}", $headers)->assertOk();
        $seen[] = count($page->json('data'));
        expect($page->json('meta.total'))->toBe(1);
    }

    // One page with the single visible collection, then genuinely past the end -- not a
    // hole at position 0 and another at position 2.
    expect($seen)->toBe([1, 0, 0]);
});

test('a secret key still pages the full listing', function (): void {
    $app = App::factory()->create();
    b1Collection($app, null, 'server-only');
    b1Collection($app, ['read' => true], 'public');

    $this->getJson("/api/apps/{$app->id}/collections", b1Key($app, AppKeyType::RestApiKey))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.total', 2);
});

/*
|--------------------------------------------------------------------------
| A hidden collection id is indistinguishable from one that does not exist
|--------------------------------------------------------------------------
*/

test('search answers the same for a hidden collection id as for a missing one', function (): void {
    $app = App::factory()->create();
    $serverOnly = b1Collection($app, null, 'entitlements');
    b1Collection($app, ['read' => true], 'announcements');
    b1Record($app, $serverOnly, 'NEEDLE enterprise plan');

    $headers = b1Key($app, AppKeyType::JavascriptKey);

    $hidden = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE&collection_id={$serverOnly->id}", $headers);
    $missing = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE&collection_id=999999", $headers);

    expect($hidden->status())->toBe($missing->status())
        ->and($hidden->json('data'))->toBe($missing->json('data'))
        ->and($hidden->json('meta.total'))->toBe($missing->json('meta.total'));
});

test('an app user also cannot distinguish a hidden collection id from a missing one', function (): void {
    $app = App::factory()->create();
    $serverOnly = b1Collection($app, null, 'entitlements');
    b1Collection($app, ['read' => true], 'announcements', appUser: ['read' => true]);
    b1Record($app, $serverOnly, 'NEEDLE enterprise plan');

    $appUser = AppUser::factory()->create(['app_id' => $app->id]);
    $raw = 'mz_session_'.bin2hex(random_bytes(32));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);
    $headers = ['X-Mozia-Session-Token' => $raw];

    $hidden = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE&collection_id={$serverOnly->id}", $headers);
    $missing = $this->getJson("/api/apps/{$app->id}/search?q=NEEDLE&collection_id=999999", $headers);

    expect($hidden->status())->toBe($missing->status())
        ->and($hidden->json('data'))->toBe($missing->json('data'));
});
