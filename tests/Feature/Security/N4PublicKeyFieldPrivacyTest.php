<?php

use App\Enums\AppKeyType;
use App\Jobs\BroadcastRealtimeEventJob;
use App\Models\User;
use App\Realtime\RealtimeCredentialReference;
use App\Realtime\RealtimeRecordEvent;
use App\Realtime\RealtimeSubscription;
use App\Realtime\RealtimeSubscriptionManager;
use App\Support\PrincipalDTO;
use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use App\Support\Security\FieldVisibility;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * N4 — a public client key never receives a field that `hidden_fields` withholds.
 *
 * `Record::getHiddenFieldsForPrincipal()` returned [] for every key principal, so the
 * javascript_key, client_key and dotnet_key -- shipped inside the client for anyone to
 * extract -- read every hidden field in full. The app user a field was hidden from only
 * had to drop their session token and present the key alone.
 *
 * A public key cannot be told apart from any principal the map names, so it is denied
 * every field named under any entry, and may not filter or order by one. Which records a
 * public key reads is untouched, and so is what master and secret keys, app users and
 * dashboard members receive.
 */
dataset('n4 public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

dataset('n4 server key types', [
    'rest api key' => AppKeyType::RestApiKey,
    'master key' => AppKeyType::MasterKey,
    'read-only api key' => AppKeyType::Read,
]);

dataset('n4 hidden_fields spaces', [
    'app_users' => 'app_users',
    'dashboard_users' => 'dashboard_users',
    'legacy users' => 'users',
    'roles' => 'roles',
]);

const N4_SECRET = 'N4-SECRET-SALARY';

function n4Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

function n4Session(App $app, AppUser $appUser): array
{
    $rawToken = 'mz_session_'.bin2hex(random_bytes(32));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($rawToken),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $rawToken];
}

function n4Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * The SEC-PUBKEY-01 shape: a collection open to public-key and app-user reads, holding a
 * record with no `read` grant (so a public key may read it) whose `salary` is hidden from
 * one app user, Ann. Bob is named nowhere.
 *
 * @return array{app: App, collection: Collection, ann: AppUser, bob: AppUser, record: Record, admin: User}
 */
function n4Fixture(string $space = 'app_users'): array
{
    $admin = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $admin->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);

    $subject = $space === 'roles' ? 'viewer' : (string) $ann->id;

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $ann->id,
        'data' => ['title' => 'N4-TITLE', 'salary' => N4_SECRET],
        'acl' => [
            'write' => ['app_users' => [$ann->id]],
            'field_access' => ['hidden_fields' => [$space => [$subject => ['salary']]]],
        ],
    ]);

    return compact('app', 'collection', 'ann', 'bob', 'record', 'admin');
}

function n4AssertNoSecret(TestResponse $response): void
{
    expect((string) $response->getContent())->not->toContain(N4_SECRET);
}

/*
|--------------------------------------------------------------------------
| Public keys: the record, without the hidden field
|--------------------------------------------------------------------------
*/

test('a public key reading a record does not receive a hidden field', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n4Fixture();

    $response = $this->getJson(n4Url($app, $collection, $record), n4Key($app, $type))
        ->assertOk()
        ->assertJsonPath('data.id', $record->id)
        ->assertJsonPath('data.data.title', 'N4-TITLE')
        ->assertJsonMissingPath('data.data.salary');

    n4AssertNoSecret($response);
})->with('n4 public key types');

test('a public key listing a collection does not receive a hidden field', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n4Fixture();

    $response = $this->getJson(n4Url($app, $collection), n4Key($app, $type))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.data.title', 'N4-TITLE')
        ->assertJsonMissingPath('data.0.data.salary');

    n4AssertNoSecret($response);
})->with('n4 public key types');

test('a public key searching does not receive a hidden field', function (AppKeyType $type): void {
    ['app' => $app, 'record' => $record] = n4Fixture();

    $response = $this->getJson("/api/apps/{$app->id}/search?q=N4-TITLE", n4Key($app, $type))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.data.title', 'N4-TITLE')
        ->assertJsonMissingPath('data.0.data.salary')
        ->assertJsonPath('meta.total', 1);

    n4AssertNoSecret($response);
})->with('n4 public key types');

test('a public key searching for a value only a hidden field holds gets no hit and no count', function (AppKeyType $type): void {
    ['app' => $app] = n4Fixture();

    // The SQL prefilter matches the raw `data`, hidden fields included. Membership of the
    // page, or a non-zero `total`, would confirm the guessed value on its own.
    $response = $this->getJson("/api/apps/{$app->id}/search?q=".N4_SECRET, n4Key($app, $type))
        ->assertOk()
        ->assertJsonCount(0, 'data')
        ->assertJsonPath('meta.total', 0);

    n4AssertNoSecret($response);
})->with('n4 public key types');

test('a secret key searching for the hidden value still finds the record', function (AppKeyType $type): void {
    ['app' => $app, 'record' => $record] = n4Fixture();

    $this->getJson("/api/apps/{$app->id}/search?q=".N4_SECRET, n4Key($app, $type))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.data.salary', N4_SECRET)
        ->assertJsonPath('meta.total', 1);
})->with('n4 server key types');

test('searching for the hidden value finds it for an app user who may see it and not for the one it is hidden from', function (): void {
    ['app' => $app, 'ann' => $ann, 'bob' => $bob, 'record' => $record] = n4Fixture();

    $this->getJson("/api/apps/{$app->id}/search?q=".N4_SECRET, n4Session($app, $bob))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.data.salary', N4_SECRET)
        ->assertJsonPath('meta.total', 1);

    n4AssertNoSecret(
        $this->getJson("/api/apps/{$app->id}/search?q=".N4_SECRET, n4Session($app, $ann))
            ->assertOk()
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total', 0),
    );
});

test('every hidden_fields space withholds the field from a public key', function (string $space): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n4Fixture($space);
    $headers = n4Key($app, AppKeyType::JavascriptKey);

    n4AssertNoSecret(
        $this->getJson(n4Url($app, $collection, $record), $headers)
            ->assertOk()
            ->assertJsonPath('data.data.title', 'N4-TITLE')
            ->assertJsonMissingPath('data.data.salary'),
    );

    $this->getJson(n4Url($app, $collection).'?order=salary', $headers)->assertStatus(422);
})->with('n4 hidden_fields spaces');

test('a public key cannot filter or order by a hidden field', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection] = n4Fixture();
    $headers = n4Key($app, $type);

    // A record with no field ACL at all: the rule is collection-wide, as it is for app
    // users, so its `salary` is not a way to page past the refusal.
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'open', 'salary' => 'N4-OPEN'],
    ]);

    $where = urlencode(json_encode(['salary' => N4_SECRET]));

    foreach ([
        "?where={$where}",
        '?where='.urlencode('{"salary":{"$gt":"A"}}'),
        '?order=salary',
        '?order=-salary&limit=1',
    ] as $query) {
        n4AssertNoSecret(
            $this->getJson(n4Url($app, $collection).$query, $headers)
                ->assertStatus(422)
                ->assertJsonFragment(['message' => "Cannot filter or order by 'salary': it is not readable for you."]),
        );
    }

    // A field nobody hides stays queryable.
    $this->getJson(n4Url($app, $collection).'?order=title', $headers)
        ->assertOk()
        ->assertJsonCount(2, 'data');
})->with('n4 public key types');

test('a public key cannot order by the parent of a hidden nested field', function (): void {
    ['app' => $app, 'collection' => $collection, 'ann' => $ann] = n4Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'nested', 'profile' => ['name' => 'Ann', 'ssn' => 'N4-SSN']],
        'acl' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['profile.ssn']]]]],
    ]);
    $headers = n4Key($app, AppKeyType::JavascriptKey);

    $show = $this->getJson(n4Url($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data.profile.name', 'Ann')
        ->assertJsonMissingPath('data.data.profile.ssn');

    expect((string) $show->getContent())->not->toContain('N4-SSN');

    $this->getJson(n4Url($app, $collection).'?order=profile', $headers)->assertStatus(422);
    $this->getJson(n4Url($app, $collection).'?order=profile.name', $headers)->assertOk();
});

test('a public key resolving an include gets neither a hidden relation nor a hidden field of the related record', function (AppKeyType $type): void {
    ['app' => $app, 'ann' => $ann] = n4Fixture();

    $authors = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'authors',
        'schema' => null,
        'public_key_permissions' => ['read' => true],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'posts',
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
            ['name' => 'reviewer', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
        ]],
    ]);

    $author = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $authors->id,
        'data' => ['name' => 'N4-AUTHOR', 'salary' => N4_SECRET],
        'acl' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['salary']]]]],
    ]);
    $reviewer = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $authors->id,
        'data' => ['name' => 'N4-REVIEWER-HIDDEN'],
    ]);
    $post = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $posts->id,
        'data' => ['title' => 'N4-POST', 'author' => $author->id, 'reviewer' => $reviewer->id],
        'acl' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $ann->id => ['reviewer']]]]],
    ]);
    $headers = n4Key($app, $type);

    foreach ([
        ['url' => n4Url($app, $posts, $post), 'path' => 'data'],
        ['url' => n4Url($app, $posts), 'path' => 'data.0'],
    ] as ['url' => $url, 'path' => $path]) {
        $response = $this->getJson($url.'?include=author,reviewer', $headers)
            ->assertOk()
            ->assertJsonPath("{$path}.data.title", 'N4-POST')
            ->assertJsonMissingPath("{$path}.data.reviewer")
            ->assertJsonPath("{$path}.included.author.data.name", 'N4-AUTHOR')
            ->assertJsonMissingPath("{$path}.included.author.data.salary")
            ->assertJsonMissingPath("{$path}.included.reviewer");

        n4AssertNoSecret($response);
        expect((string) $response->getContent())->not->toContain('N4-REVIEWER-HIDDEN');
    }
})->with('n4 public key types');

test('a public key realtime subscription receives no hidden field and no oracle on it', function (): void {
    enableRealtimeTransport();
    Event::fake([RealtimeRecordEvent::class]);

    ['app' => $app, 'collection' => $collection, 'record' => $record] = n4Fixture();
    $key = AppKey::factory()->ofType(AppKeyType::JavascriptKey)->create(['app_id' => $app->id]);
    $manager = app(RealtimeSubscriptionManager::class);

    foreach ([
        'n4-all' => [],
        'n4-oracle' => [['field' => 'salary', 'operator' => Operators::Eq, 'value' => N4_SECRET]],
    ] as $id => $conditions) {
        $manager->subscribe(new RealtimeSubscription(
            id: $id,
            appId: $app->id,
            collectionId: $collection->id,
            connectionId: "{$id}-conn",
            channelToken: str_pad("{$id}-channel", 40, 'x'),
            queryDto: new QueryDTO(conditions: $conditions),
            credential: new RealtimeCredentialReference(RealtimeCredentialReference::APP_KEY, $key->id),
            createdAt: now()->toISOString(),
        ));
    }

    app()->call([
        new BroadcastRealtimeEventJob($app->id, $collection->id, 'record.created', [
            'id' => $record->id,
            'collection_id' => $collection->id,
            'data' => $record->data ?? [],
            'acl' => $record->acl,
            'created_at' => $record->created_at?->toISOString(),
            'updated_at' => $record->updated_at?->toISOString(),
        ], null),
        'handle',
    ]);

    $events = collect(Event::dispatched(RealtimeRecordEvent::class))
        ->map(fn (array $dispatch): RealtimeRecordEvent => $dispatch[0])
        ->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->subscriptionId)->toBe('n4-all')
        ->and($events[0]->payload['record']['data'])->toBe(['title' => 'N4-TITLE']);
});

test('the per-record answer fails closed for a key principal with no resolved key', function (): void {
    ['app' => $app, 'record' => $record] = n4Fixture('roles');

    $unresolved = new PrincipalDTO(type: 'key', appId: $app->id);

    expect($record->getHiddenFieldsForPrincipal($unresolved, $app))->toBe(['salary'])
        ->and($record->getFilteredDataForPrincipal($unresolved, $app))->toBe(['title' => 'N4-TITLE']);
});

test('a malformed hidden_fields map withholds nothing extra and raises nothing', function (mixed $map): void {
    expect(Record::everyRestrictedFieldIn($map))->toBe([]);
})->with([
    'null' => [null],
    'scalar' => ['salary'],
    'flat list' => [['salary']],
    'scalar subjects' => [['app_users' => 'salary']],
    'scalar entry' => [['app_users' => ['5' => 'salary']]],
]);

test('every entry of every space is collected, numeric names included', function (): void {
    expect(Record::everyRestrictedFieldIn([
        'app_users' => ['5' => ['salary', 100]],
        'dashboard_users' => ['3' => ['notes']],
        'users' => ['9' => ['salary']],
        'roles' => ['viewer' => ['profile.ssn']],
        'future_space' => ['x' => ['internal']],
    ]))->toBe(['salary', '100', 'notes', 'profile.ssn', 'internal']);
});

test('a record without a field acl is unchanged for a public key', function (): void {
    ['app' => $app, 'collection' => $collection] = n4Fixture();

    $open = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'open', 'salary' => 'N4-OPEN'],
    ]);

    $this->getJson(n4Url($app, $collection, $open), n4Key($app, AppKeyType::JavascriptKey))
        ->assertOk()
        ->assertJsonPath('data.data', ['title' => 'open', 'salary' => 'N4-OPEN']);
});

test('withholding fields changes nothing about which records a public key reads', function (): void {
    ['app' => $app, 'collection' => $collection, 'ann' => $ann, 'record' => $readable] = n4Fixture();

    $granted = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_by' => $ann->id,
        'acl' => ['read' => ['app_users' => [$ann->id]]],
    ]);
    $headers = n4Key($app, AppKeyType::JavascriptKey);

    $this->getJson(n4Url($app, $collection), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $readable->id);

    $this->getJson(n4Url($app, $collection, $granted), $headers)->assertNotFound();
});

/*
|--------------------------------------------------------------------------
| Everyone else: unchanged
|--------------------------------------------------------------------------
*/

test('a server-side key still reads and queries the hidden field', function (AppKeyType $type): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record] = n4Fixture();
    $headers = n4Key($app, $type);

    $this->getJson(n4Url($app, $collection, $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data.salary', N4_SECRET);

    $this->getJson(n4Url($app, $collection).'?order=salary', $headers)
        ->assertOk()
        ->assertJsonPath('data.0.data.salary', N4_SECRET);

    $principal = new PrincipalDTO(
        type: 'key',
        appId: $app->id,
        appKey: AppKey::factory()->ofType($type)->create(['app_id' => $app->id]),
        isMasterKey: $type === AppKeyType::MasterKey,
    );

    expect($record->getHiddenFieldsForPrincipal($principal, $app))->toBe([])
        ->and(app(FieldVisibility::class)->hiddenInCollection($collection->id, null, $principal, $app))->toBe([]);
})->with('n4 server key types');

test('the app user the field is hidden from is still refused it, and another app user still sees it', function (): void {
    ['app' => $app, 'collection' => $collection, 'ann' => $ann, 'bob' => $bob, 'record' => $record] = n4Fixture();

    n4AssertNoSecret(
        $this->getJson(n4Url($app, $collection, $record), n4Session($app, $ann))
            ->assertOk()
            ->assertJsonPath('data.data.title', 'N4-TITLE')
            ->assertJsonMissingPath('data.data.salary'),
    );
    $this->getJson(n4Url($app, $collection).'?order=salary', n4Session($app, $ann))->assertStatus(422);

    $this->getJson(n4Url($app, $collection, $record), n4Session($app, $bob))
        ->assertOk()
        ->assertJsonPath('data.data.salary', N4_SECRET);
    $this->getJson(n4Url($app, $collection).'?order=salary', n4Session($app, $bob))->assertOk();
});

test('a dashboard member the field is not hidden from still sees it over the api', function (): void {
    ['app' => $app, 'collection' => $collection, 'record' => $record, 'admin' => $admin] = n4Fixture();

    $this->actingAs($admin, 'sanctum')
        ->getJson(n4Url($app, $collection, $record))
        ->assertOk()
        ->assertJsonPath('data.data.salary', N4_SECRET);
});
