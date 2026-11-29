<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * R6 -- record `data` keeps its numeric keys over REST.
 *
 * JsonResource::resolve() runs ConditionallyLoadsAttributes::filter() over the payload,
 * which recurses into every nested array and passes any array whose keys are all numeric
 * through array_values(). A record stored as `{"10": "a", "20": "b"}` -- or holding such
 * a map anywhere inside it -- reached show, index, search and `?include=` as
 * `["a", "b"]`, while realtime delivered the same record intact. 1.1.1 shielded the ACL
 * from that filter; `data` and `included` now get the same treatment.
 *
 * Which fields a caller receives is unchanged: the field ACL is applied first and only
 * the encoding of what is left differs. Lists, string-keyed maps and an empty `data` are
 * encoded as before.
 *
 * Known limitation, not covered here: PHP decodes a request's JSON objects into arrays,
 * so `{"0": "a", "1": "b"}` is indistinguishable from `["a", "b"]` before it is stored
 * and is persisted as a list. Only maps whose keys are not exactly 0..n-1 survive.
 */
dataset('r6 server key types', [
    'rest api key' => AppKeyType::RestApiKey,
    'master key' => AppKeyType::MasterKey,
]);

dataset('r6 public key types', [
    'javascript key' => AppKeyType::JavascriptKey,
    'client key' => AppKeyType::ClientKey,
    'dotnet key' => AppKeyType::DotnetKey,
]);

/**
 * @return array{app: App, collection: Collection, owner: AppUser, other: AppUser, admin: User}
 */
function r6Fixture(): array
{
    $admin = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $admin->id]);
    $app->users()->attach($admin->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'ledger',
        'schema' => null,
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    $owner = AppUser::factory()->create(['app_id' => $app->id]);
    $other = AppUser::factory()->create(['app_id' => $app->id]);

    return compact('app', 'collection', 'owner', 'other', 'admin');
}

/**
 * A record the owner created, carrying no `read` grant, so app users and public keys
 * may read it.
 *
 * @param  array<array-key, mixed>  $data
 * @param  array<string, mixed>|null  $acl
 */
function r6Record(array $fixture, array $data, ?array $acl = null, ?Collection $collection = null): Record
{
    return Record::factory()->create([
        'app_id' => $fixture['app']->id,
        'collection_id' => ($collection ?? $fixture['collection'])->id,
        'created_by' => $fixture['owner']->id,
        'data' => $data,
        'acl' => $acl ?? ['write' => ['app_users' => [$fixture['owner']->id]]],
    ]);
}

function r6Key(App $app, AppKeyType $type): array
{
    return ['X-Mozia-App-Key' => AppKey::factory()->ofType($type)->create(['app_id' => $app->id])->rawKey];
}

function r6Session(App $app, AppUser $appUser): array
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

function r6Url(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

/**
 * A record whose field ACL hides `title` and `salary` from `other`; what is left after
 * redaction is keyed by numbers alone.
 *
 * @return array<string, mixed>
 */
function r6RedactedAcl(array $fixture): array
{
    return [
        'write' => ['app_users' => [$fixture['owner']->id]],
        'field_access' => ['hidden_fields' => ['app_users' => [
            (string) $fixture['other']->id => ['title', 'salary'],
        ]]],
    ];
}

/** @return array<array-key, mixed> */
function r6RedactedData(): array
{
    return ['title' => 'R6-HIDDEN-TITLE', 'salary' => 'R6-HIDDEN-SALARY', 10 => 'R6-TEN', 20 => 'R6-TWENTY'];
}

/*
|--------------------------------------------------------------------------
| Sparse numeric keys: show, index, search
|--------------------------------------------------------------------------
*/

test('a numeric-keyed data map comes back as the object it was stored as', function (AppKeyType $type): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, [10 => 'R6-TEN', 20 => 'R6-TWENTY']);
    $headers = r6Key($fixture['app'], $type);
    $stored = [10 => 'R6-TEN', 20 => 'R6-TWENTY'];
    $encoded = '"data":{"10":"R6-TEN","20":"R6-TWENTY"}';

    $show = $this->getJson(r6Url($fixture['app'], $fixture['collection'], $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data', $stored);
    expect((string) $show->getContent())->toContain($encoded);

    // A listing is filtered twice, per record and again by the resource collection.
    $index = $this->getJson(r6Url($fixture['app'], $fixture['collection']), $headers)
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.data', $stored);
    expect((string) $index->getContent())->toContain($encoded);

    $search = $this->getJson("/api/apps/{$fixture['app']->id}/search?q=R6-TEN", $headers)
        ->assertOk()
        ->assertJsonPath('data.0.id', $record->id)
        ->assertJsonPath('data.0.data', $stored);
    expect((string) $search->getContent())->toContain($encoded);
})->with('r6 server key types');

test('numeric-keyed maps nested anywhere in data keep their keys', function (): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, [
        'title' => 'R6-NESTED',
        'scores' => [7 => 1, 9 => 2],
        'rows' => [[5 => 'e', 6 => 'f'], ['k' => 'v']],
        'tags' => ['x', 'y'],
    ]);
    $headers = r6Key($fixture['app'], AppKeyType::RestApiKey);

    foreach ([
        ['url' => r6Url($fixture['app'], $fixture['collection'], $record), 'path' => 'data.data'],
        ['url' => r6Url($fixture['app'], $fixture['collection']), 'path' => 'data.0.data'],
    ] as $read) {
        $response = $this->getJson($read['url'], $headers)
            ->assertOk()
            ->assertJsonPath($read['path'].'.scores', [7 => 1, 9 => 2])
            ->assertJsonPath($read['path'].'.rows', [[5 => 'e', 6 => 'f'], ['k' => 'v']])
            ->assertJsonPath($read['path'].'.tags', ['x', 'y']);

        expect((string) $response->getContent())
            ->toContain('"scores":{"7":1,"9":2}')
            ->toContain('"rows":[{"5":"e","6":"f"},{"k":"v"}]')
            ->toContain('"tags":["x","y"]');
    }
});

/*
|--------------------------------------------------------------------------
| Includes
|--------------------------------------------------------------------------
*/

test('an included record keeps its numeric-keyed data, and a many relation stays a list', function (): void {
    $fixture = r6Fixture();
    $authors = Collection::factory()->create([
        'app_id' => $fixture['app']->id,
        'name' => 'authors',
        'schema' => null,
        'public_key_permissions' => ['read' => true],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $fixture['app']->id,
        'name' => 'posts',
        'public_key_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'one'],
            ['name' => 'coauthors', 'type' => 'relation', 'target_collection' => 'authors', 'mode' => 'many'],
        ]],
    ]);

    $author = r6Record($fixture, [10 => 'R6-A', 20 => 'R6-B'], collection: $authors);
    $post = r6Record($fixture, [
        'title' => 'R6-POST',
        'author' => $author->id,
        'coauthors' => [$author->id],
    ], collection: $posts);
    $headers = r6Key($fixture['app'], AppKeyType::RestApiKey);

    $show = $this->getJson(r6Url($fixture['app'], $posts, $post).'?include=author,coauthors', $headers)
        ->assertOk()
        ->assertJsonPath('data.included.author.id', $author->id)
        ->assertJsonPath('data.included.author.data', [10 => 'R6-A', 20 => 'R6-B'])
        ->assertJsonPath('data.included.coauthors.0.id', $author->id)
        ->assertJsonPath('data.included.coauthors.0.data', [10 => 'R6-A', 20 => 'R6-B']);

    expect((string) $show->getContent())
        ->toContain('"data":{"10":"R6-A","20":"R6-B"}')
        ->toContain('"coauthors":[{');

    $index = $this->getJson(r6Url($fixture['app'], $posts).'?include=author,coauthors', $headers)
        ->assertOk()
        ->assertJsonPath('data.0.included.author.data', [10 => 'R6-A', 20 => 'R6-B'])
        ->assertJsonPath('data.0.included.coauthors.0.data', [10 => 'R6-A', 20 => 'R6-B']);

    expect((string) $index->getContent())
        ->toContain('"data":{"10":"R6-A","20":"R6-B"}')
        ->toContain('"coauthors":[{');
});

/*
|--------------------------------------------------------------------------
| Field ACL: redaction first, then the encoding
|--------------------------------------------------------------------------
*/

test('an app user a field is hidden from still gets it redacted, and the rest keeps its keys', function (): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, r6RedactedData(), r6RedactedAcl($fixture));
    $headers = r6Session($fixture['app'], $fixture['other']);

    $show = $this->getJson(r6Url($fixture['app'], $fixture['collection'], $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data', [10 => 'R6-TEN', 20 => 'R6-TWENTY'])
        ->assertJsonMissingPath('data.acl');

    expect((string) $show->getContent())
        ->toContain('"data":{"10":"R6-TEN","20":"R6-TWENTY"}')
        ->not->toContain('R6-HIDDEN');

    $index = $this->getJson(r6Url($fixture['app'], $fixture['collection']), $headers)
        ->assertOk()
        ->assertJsonPath('data.0.data', [10 => 'R6-TEN', 20 => 'R6-TWENTY']);

    expect((string) $index->getContent())
        ->toContain('"data":{"10":"R6-TEN","20":"R6-TWENTY"}')
        ->not->toContain('R6-HIDDEN');
});

test('a public key is still denied every restricted field, and the rest keeps its keys', function (AppKeyType $type): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, r6RedactedData(), r6RedactedAcl($fixture));
    $headers = r6Key($fixture['app'], $type);

    $show = $this->getJson(r6Url($fixture['app'], $fixture['collection'], $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data', [10 => 'R6-TEN', 20 => 'R6-TWENTY'])
        ->assertJsonMissingPath('data.acl');

    expect((string) $show->getContent())
        ->toContain('"data":{"10":"R6-TEN","20":"R6-TWENTY"}')
        ->not->toContain('R6-HIDDEN')
        ->not->toContain('field_access');

    $index = $this->getJson(r6Url($fixture['app'], $fixture['collection']), $headers)
        ->assertOk()
        ->assertJsonPath('data.0.data', [10 => 'R6-TEN', 20 => 'R6-TWENTY']);

    expect((string) $index->getContent())
        ->not->toContain('R6-HIDDEN')
        ->not->toContain('field_access');
})->with('r6 public key types');

test('the creator still sees every field and the acl exactly as stored', function (): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, r6RedactedData(), r6RedactedAcl($fixture));
    $headers = r6Session($fixture['app'], $fixture['owner']);

    $show = $this->getJson(r6Url($fixture['app'], $fixture['collection'], $record), $headers)
        ->assertOk()
        ->assertJsonPath('data.data.title', 'R6-HIDDEN-TITLE')
        ->assertJsonPath('data.data.salary', 'R6-HIDDEN-SALARY')
        ->assertJsonPath('data.data.10', 'R6-TEN')
        ->assertJsonPath('data.data.20', 'R6-TWENTY')
        ->assertJsonPath('data.acl', r6RedactedAcl($fixture))
        ->assertJsonPath('data.is_owner', true);

    expect((string) $show->getContent())
        ->toContain('"hidden_fields":{"app_users":{"'.$fixture['other']->id.'":["title","salary"]}}');

    $this->getJson(r6Url($fixture['app'], $fixture['collection']), $headers)
        ->assertOk()
        ->assertJsonPath('data.0.acl', r6RedactedAcl($fixture));
});

/*
|--------------------------------------------------------------------------
| Unchanged shapes
|--------------------------------------------------------------------------
*/

test('string-keyed data is encoded as before; list-shaped and empty data are objects (G1)', function (): void {
    $fixture = r6Fixture();
    $headers = r6Key($fixture['app'], AppKeyType::RestApiKey);

    $plain = r6Record($fixture, ['name' => 'R6-PLAIN', 'tags' => ['a', 'b'], 'meta' => ['k' => 'v']]);
    $list = r6Record($fixture, ['a', 'b']);
    $empty = r6Record($fixture, []);

    $this->getJson(r6Url($fixture['app'], $fixture['collection'], $plain), $headers)
        ->assertOk()
        ->assertJsonPath('data.data.name', 'R6-PLAIN')
        ->assertJsonPath('data.data.tags', ['a', 'b'])
        ->assertJsonPath('data.data.meta', ['k' => 'v']);

    $listBody = $this->getJson(r6Url($fixture['app'], $fixture['collection'], $list), $headers)
        ->assertOk()
        ->assertJsonPath('data.data', ['a', 'b']);
    expect((string) $listBody->getContent())->toContain('"data":{"0":"a","1":"b"}');

    // An empty `data` was `[]` up to 1.1.2 -- the filter's array_values() of nothing. Since
    // 1.2.0 (Stage 2 G1) top-level `data` is always a JSON object.
    $emptyBody = $this->getJson(r6Url($fixture['app'], $fixture['collection'], $empty), $headers)
        ->assertOk()
        ->assertJsonPath('data.data', []);
    expect((string) $emptyBody->getContent())->toContain('"data":{}');
});

/*
|--------------------------------------------------------------------------
| Dashboard
|--------------------------------------------------------------------------
*/

test('the dashboard records page keeps a numeric-keyed data map', function (): void {
    $fixture = r6Fixture();
    r6Record($fixture, [10 => 'R6-TEN', 20 => 'R6-TWENTY']);

    $this->actingAs($fixture['admin'])
        ->get("/apps/{$fixture['app']->id}/collections/{$fixture['collection']->id}/records")
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('apps/collections/records/index')
            ->where('records.data.0.data', [10 => 'R6-TEN', 20 => 'R6-TWENTY'])
        );
});

/*
|--------------------------------------------------------------------------
| Update: the merge keeps numeric keys
|--------------------------------------------------------------------------
*/

dataset('r6 update methods', ['PATCH' => 'patchJson', 'PUT' => 'putJson']);

test('an update merges numeric keys by key instead of renumbering them', function (string $method): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, ['name' => 'R6-NAME', 10 => 'R6-TEN']);
    $headers = r6Key($fixture['app'], AppKeyType::RestApiKey);

    $response = $this->{$method}(
        r6Url($fixture['app'], $fixture['collection'], $record),
        ['data' => [20 => 'R6-TWENTY']],
        $headers,
    )->assertOk();

    $expected = ['name' => 'R6-NAME', 10 => 'R6-TEN', 20 => 'R6-TWENTY'];

    expect($record->fresh()->data)->toEqual($expected)
        ->and($response->json('data.data'))->toEqual($expected);
})->with('r6 update methods');

test('an update replaces the value under an existing numeric key', function (string $method): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, [10 => 'R6-OLD', 20 => 'R6-KEPT']);
    $headers = r6Key($fixture['app'], AppKeyType::RestApiKey);

    $response = $this->{$method}(
        r6Url($fixture['app'], $fixture['collection'], $record),
        ['data' => [10 => 'R6-NEW']],
        $headers,
    )->assertOk();

    expect($record->fresh()->data)->toEqual([10 => 'R6-NEW', 20 => 'R6-KEPT'])
        ->and((string) $response->getContent())->toContain('"data":{"10":"R6-NEW","20":"R6-KEPT"}');
})->with('r6 update methods');

test('an update of string keys merges exactly as before', function (string $method): void {
    $fixture = r6Fixture();
    $record = r6Record($fixture, ['name' => 'R6-NAME', 'note' => 'R6-OLD']);
    $headers = r6Key($fixture['app'], AppKeyType::RestApiKey);

    $this->{$method}(
        r6Url($fixture['app'], $fixture['collection'], $record),
        ['data' => ['note' => 'R6-NEW', 'extra' => 'R6-EXTRA']],
        $headers,
    )->assertOk()
        ->assertJsonPath('data.data.name', 'R6-NAME')
        ->assertJsonPath('data.data.note', 'R6-NEW')
        ->assertJsonPath('data.data.extra', 'R6-EXTRA');

    expect($record->fresh()->data)->toEqual(['name' => 'R6-NAME', 'note' => 'R6-NEW', 'extra' => 'R6-EXTRA']);
})->with('r6 update methods');
