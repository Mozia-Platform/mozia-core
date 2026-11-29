<?php

use App\Enums\Permission;
use App\Models\User;
use App\Support\PrincipalDTO;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * DATA-01 — a protected field must not be retrievable OR inferable.
 *
 * Redacting a field from the response body is not enough. The same value still decides
 * which rows a `?where=` returns, how many `meta.total` reports, what order they come
 * back in, what `next_cursor` encodes, whether a search term matches, and what a
 * dashboard page or a relation picker prints. Each of those is a channel, and each was
 * open. Encoding a channel (base64, or encrypting the cursor) hides none of them: the
 * leak is the shape of the answer, not its representation.
 */
function data01Fixture(array $memberPermissions = [Permission::CollectionsRead, Permission::RecordsRead]): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    $member = User::factory()->create();
    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => 'member'], [
        'name' => 'Member',
        'is_system' => false,
        'permissions' => array_fill_keys(
            array_map(fn (Permission $p): string => $p->value, $memberPermissions),
            true,
        ),
    ]);
    $app->users()->attach($member->id, ['role' => 'member']);

    $appUser = AppUser::factory()->create([
        'app_id' => $app->id, 'name' => 'Ann', 'email' => 'ann@data01.test',
    ]);

    return [$app, $collection, $appUser, data01Session($app, $appUser), $member];
}

function data01Session(App $app, AppUser $appUser): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));

    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $appUser->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/** A record whose `salary` is hidden from the given app user, by the chosen key space. */
function data01HiddenRecord(App $app, Collection $collection, AppUser $appUser, mixed $salary, string $space = 'app_users'): Record
{
    return Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'note', 'salary' => $salary],
        'acl' => [
            'read' => ['public' => true],
            'field_access' => ['hidden_fields' => [$space => [(string) $appUser->id => ['salary']]]],
        ],
    ]);
}

function data01Principal(App $app, AppUser $appUser): PrincipalDTO
{
    return new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $appUser->id);
}

function data01Url(App $app, Collection $collection): string
{
    return "/api/apps/{$app->id}/collections/{$collection->id}/records";
}

/*
|--------------------------------------------------------------------------
| P0 — the cursor carried the plaintext value
|--------------------------------------------------------------------------
*/

test('ordering by a hidden field is refused instead of returning a cursor', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 'AAA');
    data01HiddenRecord($app, $collection, $appUser, 'SECRET-42');

    $seed = base64_encode(json_encode(['id' => 0, 'field' => 'salary', 'value' => '']));

    $res = $this->getJson(data01Url($app, $collection)."?order=salary&limit=1&cursor={$seed}", $headers)
        ->assertStatus(422);

    expect($res->getContent())->not->toContain('AAA')
        ->and($res->getContent())->not->toContain('SECRET-42');
});

test('a cursor crafted for a hidden field cannot be replayed without an order', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 'AAA');
    data01HiddenRecord($app, $collection, $appUser, 'SECRET-42');

    $seed = base64_encode(json_encode(['id' => 0, 'field' => 'salary', 'value' => '']));

    // REL-04C: a token for another order field is refused (422) instead of being ignored,
    // so the replay now ends at validation. Whatever the status, no part of the response --
    // body or token -- may carry the hidden field or its values.
    $res = $this->getJson(data01Url($app, $collection)."?limit=1&cursor={$seed}", $headers)->assertStatus(422);

    $cursor = $res->json('meta.next_cursor') ?? $res->json('next_cursor');
    $decoded = ($cursor !== null ? base64_decode($cursor) : '').$res->getContent();

    expect($decoded)->not->toContain('AAA')
        ->and($decoded)->not->toContain('SECRET-42')
        ->and($decoded)->not->toContain('salary');
});

test('cursor pagination still works on a field that is not hidden', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 'AAA');
    data01HiddenRecord($app, $collection, $appUser, 'BBB');

    $seed = base64_encode(json_encode(['id' => 0, 'field' => 'title', 'value' => '']));

    $res = $this->getJson(data01Url($app, $collection)."?order=title&limit=1&cursor={$seed}", $headers)
        ->assertOk();

    $cursor = $res->json('meta.next_cursor') ?? $res->json('next_cursor');

    expect($cursor)->not->toBeNull()
        ->and(base64_decode($cursor))->toContain('title');
});

/*
|--------------------------------------------------------------------------
| Inference through filtering, ordering and totals
|--------------------------------------------------------------------------
*/

test('filtering on a hidden field is refused rather than answered', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 90000);

    $url = data01Url($app, $collection);

    $this->getJson($url.'?where='.urlencode('{"salary":{"$gt":100000}}'), $headers)->assertStatus(422);
    $this->getJson($url.'?where='.urlencode('{"salary":{"$gt":50000}}'), $headers)->assertStatus(422);
    $this->getJson($url.'?order=-salary', $headers)->assertStatus(422);
});

test('a nested or-condition cannot smuggle a hidden field past the check', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 90000);

    $where = json_encode(['$or' => [['title' => 'note'], ['salary' => ['$gt' => 50000]]]]);

    $this->getJson(data01Url($app, $collection).'?where='.urlencode($where), $headers)->assertStatus(422);
});

test('a dot path into a hidden field is refused', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, ['amount' => 90000]);

    $this->getJson(
        data01Url($app, $collection).'?where='.urlencode('{"salary.amount":{"$gt":1}}'),
        $headers,
    )->assertStatus(422);
});

test('querying a visible field is unaffected', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 90000);

    $this->getJson(data01Url($app, $collection).'?where='.urlencode('{"title":"note"}'), $headers)
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

test('a legacy users entry restricts querying exactly as the typed key does', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 90000, 'users');

    $this->getJson(data01Url($app, $collection).'?where='.urlencode('{"salary":{"$gt":1}}'), $headers)
        ->assertStatus(422);
});

test('a numeric hidden field name is refused like any other, with one answer for every guess', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'note', '100' => 'NUMERIC-SECRET'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['app_users' => [(string) $appUser->id => [100]]],
        ]],
    ]);

    // `json_decode` makes the object key `"100"` an int. RecordQueryParser used to skip
    // non-string field keys, so the condition vanished and nothing guarded it; since F1
    // (70976bc) the key is read as the field name "100", like any other (R6). The
    // hidden-field guard then refuses the query before any SQL runs, naming only the field
    // the caller sent -- so a right and a wrong guess get the same 422, with no value in it.
    $hit = $this->getJson(data01Url($app, $collection).'?where='.urlencode('{"100":"NUMERIC-SECRET"}'), $headers)
        ->assertStatus(422);
    $miss = $this->getJson(data01Url($app, $collection).'?where='.urlencode('{"100":"WRONG-GUESS"}'), $headers)
        ->assertStatus(422);

    // Compared field by field, not as raw bodies: with APP_DEBUG on (as in testing) each
    // 422 also carries a stack trace whose line numbers differ between the two calls.
    foreach (['success', 'code', 'message', 'errors'] as $key) {
        expect($hit->json($key))->toBe($miss->json($key), "the {$key} of a right and a wrong guess");
    }

    expect($hit->json('message'))->toBeString()->not->toBe('')
        ->and($hit->getContent())->not->toContain('NUMERIC-SECRET')
        ->and($miss->getContent())->not->toContain('NUMERIC-SECRET');
});

test('a numeric field name is still redacted from the body', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'note', '100' => 'NUMERIC-SECRET'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['app_users' => [(string) $appUser->id => [100]]],
        ]],
    ]);

    expect($this->getJson(data01Url($app, $collection)."/{$record->id}", $headers)->assertOk()->getContent())
        ->not->toContain('NUMERIC-SECRET');
});

test('a field hidden on one record restricts the whole collection, not just that row', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();

    // Hidden on one record only. Querying would still be an oracle on that one.
    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'open', 'salary' => 1],
        'acl' => ['read' => ['public' => true]],
    ]);
    data01HiddenRecord($app, $collection, $appUser, 99);

    $this->getJson(data01Url($app, $collection).'?where='.urlencode('{"salary":{"$gt":50}}'), $headers)
        ->assertStatus(422);
});

/*
|--------------------------------------------------------------------------
| Search matched on text the caller cannot see
|--------------------------------------------------------------------------
*/

test('a term appearing only in a hidden field is not a match', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 'ZZQQ-SECRET');

    $res = $this->getJson("/api/apps/{$app->id}/search?q=ZZQQ-SECRET", $headers)->assertOk();

    expect($res->json('data'))->toBe([])
        ->and($res->getContent())->not->toContain('ZZQQ-SECRET');
});

test('a term in a visible field still matches', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 'ZZQQ-SECRET');

    $res = $this->getJson("/api/apps/{$app->id}/search?q=note", $headers)->assertOk();

    expect($res->json('data'))->toHaveCount(1)
        ->and($res->getContent())->not->toContain('ZZQQ-SECRET');
});

/*
|--------------------------------------------------------------------------
| Relation includes and app-user PII
|--------------------------------------------------------------------------
*/

function data01PostsWithAuthor(App $app): Collection
{
    return Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'posts',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string', 'required' => true],
            ['name' => 'author', 'type' => 'relation', 'target_collection' => 'app_users', 'mode' => 'one'],
        ]],
    ]);
}

test('an app user resolving a relation to another app user sees neither name nor contact details', function (): void {
    [$app, , $appUser, $headers] = data01Fixture();
    $posts = data01PostsWithAuthor($app);
    $other = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Bob', 'email' => 'bob@data01.test']);

    $post = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $posts->id, 'created_by' => $appUser->id,
        'data' => ['title' => 'P', 'author' => $other->id],
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
    ]);

    // R4 (1.1.2): DATA-01 kept the name; another app user now gets the id only.
    $response = $this->getJson(
        "/api/apps/{$app->id}/collections/{$posts->id}/records/{$post->id}?include=author",
        $headers,
    )->assertOk()->assertJsonPath('data.included.author', [
        'id' => $other->id, 'app_id' => $app->id, 'data' => [], 'created_at' => null, 'updated_at' => null,
    ]);
    $body = $response->getContent();

    expect($body)->not->toContain('Bob')
        ->and($body)->not->toContain('bob@data01.test')
        ->and($body)->not->toContain('email_verified_at');
});

test('a dashboard member sees contact details only with app_users.read', function (): void {
    // DATA-01 let any dashboard member see an included app user's address, on the
    // grounds that they administer the app. AUTH-04 made that an explicit capability:
    // `records.read` is not a reason to read the customer's address book, and
    // `?include=` was the way around the roster page.
    [$app, , $appUser, , $member] = data01Fixture([
        Permission::CollectionsRead, Permission::RecordsRead, Permission::AppUsersRead,
    ]);
    $posts = data01PostsWithAuthor($app);
    $other = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Bob', 'email' => 'bob@data01.test']);

    $post = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $posts->id, 'created_by' => $appUser->id,
        'data' => ['title' => 'P', 'author' => $other->id],
        'acl' => null,
    ]);

    $body = $this->actingAs($member, 'sanctum')->getJson(
        "/api/apps/{$app->id}/collections/{$posts->id}/records/{$post->id}?include=author",
    )->assertOk()->getContent();

    expect($body)->toContain('bob@data01.test');
});

test('a dashboard member without app_users.read sees the name but not the address', function (): void {
    [$app, , $appUser, , $member] = data01Fixture();
    $posts = data01PostsWithAuthor($app);
    $other = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Bob', 'email' => 'bob@data01.test']);

    $post = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $posts->id, 'created_by' => $appUser->id,
        'data' => ['title' => 'P', 'author' => $other->id],
        'acl' => null,
    ]);

    $body = $this->actingAs($member, 'sanctum')->getJson(
        "/api/apps/{$app->id}/collections/{$posts->id}/records/{$post->id}?include=author",
    )->assertOk()->getContent();

    // The relation still resolves to a person -- that is what the relation is for.
    expect($body)->toContain('Bob')
        ->and($body)->not->toContain('bob@data01.test');
});

/*
|--------------------------------------------------------------------------
| The dashboard renders through the same rules
|--------------------------------------------------------------------------
*/

test('the dashboard page payload redacts a field hidden from that member', function (): void {
    [$app, $collection, , , $member] = data01Fixture();

    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'note', 'salary' => 'DASH-SECRET'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['dashboard_users' => [(string) $member->id => ['salary']]],
        ]],
    ]);

    // The serialized page payload, not the rendered UI.
    $body = html_entity_decode(
        $this->actingAs($member)->get("/apps/{$app->id}/collections/{$collection->id}/records")
            ->assertOk()->getContent(),
    );

    expect($body)->toContain('note')
        ->and($body)->not->toContain('DASH-SECRET');
});

test('a relation picker omits records the member cannot read', function (): void {
    [$app, , $appUser, , $member] = data01Fixture();

    $secrets = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'secrets',
        'app_user_permissions' => ['read' => true],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'posts2',
        'app_user_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'secret', 'type' => 'relation', 'target_collection' => 'secrets', 'mode' => 'one'],
        ]],
    ]);

    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $secrets->id,
        'data' => ['name' => 'OPTION-SECRET'],
        'acl' => ['read' => ['app_users' => [$appUser->id]]],
    ]);
    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $secrets->id,
        'data' => ['name' => 'OPTION-OPEN'],
        'acl' => null,
    ]);

    $body = html_entity_decode(
        $this->actingAs($member)->get("/apps/{$app->id}/collections/{$posts->id}/records")
            ->assertOk()->getContent(),
    );

    expect($body)->toContain('OPTION-OPEN')
        ->and($body)->not->toContain('OPTION-SECRET');
});

test('a relation picker label omits a field hidden from that member', function (): void {
    [$app, , , , $member] = data01Fixture();

    $secrets = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'secrets2',
        'app_user_permissions' => ['read' => true],
    ]);
    $posts = Collection::factory()->create([
        'app_id' => $app->id, 'name' => 'posts3',
        'app_user_permissions' => ['read' => true],
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'secret', 'type' => 'relation', 'target_collection' => 'secrets2', 'mode' => 'one'],
        ]],
    ]);

    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $secrets->id,
        'data' => ['name' => 'LABEL-SECRET'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['dashboard_users' => [(string) $member->id => ['name']]],
        ]],
    ]);

    $body = html_entity_decode(
        $this->actingAs($member)->get("/apps/{$app->id}/collections/{$posts->id}/records")
            ->assertOk()->getContent(),
    );

    expect($body)->not->toContain('LABEL-SECRET');
});

/*
|--------------------------------------------------------------------------
| Preserved access, and cross-app isolation
|--------------------------------------------------------------------------
*/

test('a master key may still query a field hidden from app users', function (): void {
    [$app, $collection, $appUser] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 90000);

    $visibility = app(\App\Support\Security\FieldVisibility::class);
    $master = new PrincipalDTO(type: 'key', appId: $app->id, isMasterKey: true);

    expect($visibility->hiddenInCollection($collection->id, null, $master))->toBe([]);
});

test('an unrelated app user is unaffected by another users field restrictions', function (): void {
    [$app, $collection, $appUser] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 90000);

    $stranger = AppUser::factory()->create(['app_id' => $app->id]);

    $this->getJson(
        data01Url($app, $collection).'?where='.urlencode('{"salary":{"$gt":1}}'),
        data01Session($app, $stranger),
    )->assertOk();
});

test('field restrictions do not leak across apps with colliding ids', function (): void {
    [$appA, $collectionA, $appUserA] = data01Fixture();
    data01HiddenRecord($appA, $collectionA, $appUserA, 90000);

    // A different app, whose own collection hides nothing.
    [$appB, $collectionB, $appUserB, $headersB] = data01Fixture();

    Record::factory()->create([
        'app_id' => $appB->id, 'collection_id' => $collectionB->id,
        'data' => ['title' => 'note', 'salary' => 5],
        'acl' => ['read' => ['public' => true]],
    ]);

    $this->getJson(
        data01Url($appB, $collectionB).'?where='.urlencode('{"salary":{"$gt":1}}'),
        $headersB,
    )->assertOk();

    $visibility = app(\App\Support\Security\FieldVisibility::class);
    $principalB = new PrincipalDTO(type: 'app_user', appId: $appB->id, appUserId: $appUserA->id);

    expect($visibility->hiddenInCollection($collectionB->id, null, $principalB))->toBe([]);
});

test('public data with no field restrictions is still fully queryable', function (): void {
    [$app, $collection, , $headers] = data01Fixture();

    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'note', 'salary' => 10],
        'acl' => ['read' => ['public' => true]],
    ]);

    $this->getJson(data01Url($app, $collection).'?where='.urlencode('{"salary":{"$gt":1}}'), $headers)
        ->assertOk()
        ->assertJsonPath('meta.total', 1);
});

/*
|--------------------------------------------------------------------------
| Role-based redaction gates queries too
|--------------------------------------------------------------------------
*/

/** A record hiding `internal_notes` from a dashboard role, the shape the ACL docblock uses. */
function data01RoleHidden(App $app, Collection $collection, string $value): Record
{
    return Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'note', 'internal_notes' => $value],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['roles' => ['member' => ['internal_notes']]],
        ]],
    ]);
}

test('a role-hidden field is redacted AND unqueryable', function (): void {
    [$app, $collection, , , $member] = data01Fixture();
    data01RoleHidden($app, $collection, 'ROLE-CANARY');

    $record = Record::query()->firstOrFail();

    expect($record->getHiddenFieldsForUser($member, $app))->toBe(['internal_notes'])
        ->and(app(\App\Support\Security\FieldVisibility::class)
            ->hiddenInCollection($collection->id, $member, null, $app))
        ->toBe(['internal_notes']);

    $this->actingAs($member, 'sanctum')
        ->getJson(data01Url($app, $collection).'?where='.urlencode('{"internal_notes":{"$gt":"A"}}'))
        ->assertStatus(422);
});

test('a role-hidden field never reaches next_cursor', function (): void {
    [$app, $collection, , , $member] = data01Fixture();
    data01RoleHidden($app, $collection, 'AAA-FIRST');
    data01RoleHidden($app, $collection, 'ZZZ-SECOND');

    $seed = base64_encode(json_encode(['id' => 0, 'field' => 'internal_notes', 'value' => '']));

    $res = $this->actingAs($member, 'sanctum')
        ->getJson(data01Url($app, $collection)."?order=internal_notes&limit=1&cursor={$seed}")
        ->assertStatus(422);

    expect($res->getContent())->not->toContain('AAA-FIRST')
        ->and($res->getContent())->not->toContain('ZZZ-SECOND');
});

test('the refusal names the field so a caller can act on it', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();
    data01HiddenRecord($app, $collection, $appUser, 1);

    $res = $this->getJson(data01Url($app, $collection).'?order=salary', $headers)->assertStatus(422);

    expect($res->getContent())->toContain('salary');
});

/*
|--------------------------------------------------------------------------
| Preserved access that the gate must not contradict
|--------------------------------------------------------------------------
*/

test('a super admin may query a field hidden from ordinary members', function (): void {
    [$app, $collection, , , $member] = data01Fixture();
    data01RoleHidden($app, $collection, 'ROLE-CANARY');

    // Attached on the very role the ACL redacts, so without the super-admin exemption
    // the role branch would match and the gate would contradict the body.
    $admin = User::factory()->create(['is_super_admin' => true]);
    $app->users()->attach($admin->id, ['role' => 'member']);

    $record = Record::query()->firstOrFail();

    expect($record->getHiddenFieldsForUser($admin, $app))->toBe([])
        ->and(app(\App\Support\Security\FieldVisibility::class)
            ->hiddenInCollection($collection->id, $admin, null, $app))
        ->toBe([]);
});

test('a public client key does not receive app user contact details', function (\App\Enums\AppKeyType $type): void {
    // R4 (1.1.2): DATA-01 kept the name and signup time for a public key. A public key
    // ships inside the client, so an included app user is now the id the relation already
    // holds and nothing else -- the same for an id with no app user behind it -- and the
    // app user is not looked up at all. A server key still gets the whole entry.
    [$app] = data01Fixture();
    $posts = data01PostsWithAuthor($app);
    $other = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Bob', 'email' => 'bob@data01.test']);
    $missing = (int) AppUser::query()->max('id') + 1000;

    $resolver = app(\App\Support\Schema\RecordRelationResolver::class);

    $post = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $posts->id,
        'data' => ['title' => 'P', 'author' => $other->id],
        'acl' => null,
    ]);
    $dangling = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $posts->id,
        'data' => ['title' => 'D', 'author' => $missing],
        'acl' => null,
    ]);
    $records = Record::query()->whereKey([$post->id, $dangling->id])->get();

    $key = \Modules\Apps\app\Models\AppKey::factory()->ofType($type)->create(['app_id' => $app->id]);
    $public = new PrincipalDTO(type: 'key', appId: $app->id, appKey: $key);

    expect($public->isPublicKey())->toBeTrue();

    $appUserQueries = fn (): int => collect(\Illuminate\Support\Facades\DB::getQueryLog())
        ->filter(fn (array $query): bool => preg_match('/\bapp_users\b/', $query['query']) === 1)
        ->count();

    \Illuminate\Support\Facades\DB::flushQueryLog();
    \Illuminate\Support\Facades\DB::enableQueryLog();
    $resolved = $resolver->resolveForRecords($posts, $records, ['author'], null, $app, $public);
    $publicLookups = $appUserQueries();
    \Illuminate\Support\Facades\DB::disableQueryLog();

    // The entry is exactly the withheld shape: no name, email, verification state,
    // signup or update time, and no key beyond these five.
    $withheld = fn (int $id): string => '{"id":'.$id.',"app_id":'.$app->id.',"data":{},"created_at":null,"updated_at":null}';

    expect(json_encode($resolved[$post->id]['author']))->toBe($withheld($other->id))
        ->and((array) $resolved[$post->id]['author']['data'])->toBe([])
        ->and(json_encode($resolved))->not->toContain('Bob')
        ->and(json_encode($resolved))->not->toContain('bob@data01.test')
        ->and(json_encode($resolved))->not->toContain('email_verified_at')
        ->and(json_encode($resolved))->not->toContain($other->created_at->toISOString());

    // Nothing tells an existing app user from a missing id: same shape, and no query
    // whose cost or result depends on the answer.
    expect(json_encode($resolved[$dangling->id]['author']))->toBe($withheld($missing))
        ->and($publicLookups)->toBe(0);

    // Positive control: a server-side key resolves the same records to the person,
    // contact details included, so the assertions above are about the caller and not
    // about an empty fixture. It looks the app user up, and a missing id resolves to
    // nothing, as before.
    foreach ([\App\Enums\AppKeyType::MasterKey, \App\Enums\AppKeyType::RestApiKey] as $serverType) {
        $serverKey = \Modules\Apps\app\Models\AppKey::factory()->ofType($serverType)->create(['app_id' => $app->id]);
        $server = new PrincipalDTO(type: 'key', appId: $app->id, appKey: $serverKey, isMasterKey: $serverKey->isMasterKey());

        expect($server->isPublicKey())->toBeFalse();

        \Illuminate\Support\Facades\DB::flushQueryLog();
        \Illuminate\Support\Facades\DB::enableQueryLog();
        $full = $resolver->resolveForRecords($posts, $records, ['author'], null, $app, $server);
        $serverLookups = $appUserQueries();
        \Illuminate\Support\Facades\DB::disableQueryLog();

        expect($full[$post->id]['author']['id'])->toBe($other->id)
            ->and($full[$post->id]['author']['data']['name'])->toBe('Bob')
            ->and($full[$post->id]['author']['data']['email'])->toBe('bob@data01.test')
            ->and($full[$post->id]['author']['data']['email_verified_at'])->not->toBeNull()
            ->and($full[$post->id]['author']['created_at'])->not->toBeNull()
            ->and($full[$dangling->id]['author'])->toBeNull()
            ->and($serverLookups)->toBeGreaterThan(0);
    }
})->with([
    'javascript key' => \App\Enums\AppKeyType::JavascriptKey,
    'client key' => \App\Enums\AppKeyType::ClientKey,
    'dotnet key' => \App\Enums\AppKeyType::DotnetKey,
]);

/*
|--------------------------------------------------------------------------
| Search must not lose legitimate matches to an encoding mismatch
|--------------------------------------------------------------------------
*/

test('a term with a slash or an accent still matches a visible field', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();

    // This record has redaction for the caller, so the match is re-checked in PHP --
    // the path where comparing against json_encode() silently dropped these terms.
    Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'note', 'url' => 'http://example.test/path', 'who' => 'Zoé', 'salary' => 'HIDDEN'],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['app_users' => [(string) $appUser->id => ['salary']]],
        ]],
    ]);

    foreach (['example.test/path', 'Zoé'] as $term) {
        $res = $this->getJson("/api/apps/{$app->id}/search?q=".urlencode($term), $headers)->assertOk();

        expect($res->json('data'))->toHaveCount(1, "term [{$term}] should still match");
        expect($res->getContent())->not->toContain('HIDDEN');
    }
});

/*
|--------------------------------------------------------------------------
| A redaction that cannot work must not be reported as working
|--------------------------------------------------------------------------
*/

test('a dotted hidden field name actually removes the nested value', function (): void {
    [$app, $collection, $appUser, $headers] = data01Fixture();

    $record = Record::factory()->create([
        'app_id' => $app->id, 'collection_id' => $collection->id,
        'data' => ['title' => 'note', 'profile' => ['ssn' => 'NESTED-CANARY', 'city' => 'Rome']],
        'acl' => ['read' => ['public' => true], 'field_access' => [
            'hidden_fields' => ['app_users' => [(string) $appUser->id => ['profile.ssn']]],
        ]],
    ]);

    $filtered = $record->getFilteredDataForPrincipal(data01Principal($app, $appUser), $app);

    expect($filtered['profile'] ?? [])->not->toHaveKey('ssn')
        ->and($filtered['profile']['city'] ?? null)->toBe('Rome');

    expect($this->getJson(data01Url($app, $collection)."/{$record->id}", $headers)->assertOk()->getContent())
        ->not->toContain('NESTED-CANARY');
});

/*
|--------------------------------------------------------------------------
| Devtools shares the query surface, so it shares the gate
|--------------------------------------------------------------------------
*/

test('the devtools query planner refuses a hidden-field query', function (): void {
    [$app, $collection, , , $member] = data01Fixture([
        Permission::CollectionsRead, Permission::RecordsRead, Permission::DevtoolsRead,
    ]);
    data01RoleHidden($app, $collection, 'ROLE-CANARY');

    config()->set('mozia.devtools.enabled', true);

    // RecordQueryParser reads the query string, not the body, so that is where a
    // caller puts `where` on this POST route -- and where the gate has to catch it.
    $res = $this->actingAs($member, 'sanctum')->postJson(
        "/api/apps/{$app->id}/devtools/query/explain?where="
        .urlencode('{"internal_notes":{"$gt":"A"}}'),
        ['collection_id' => $collection->id],
    );

    expect($res->getStatusCode())->toBe(422);
    expect($res->getContent())->not->toContain('ROLE-CANARY');
});
