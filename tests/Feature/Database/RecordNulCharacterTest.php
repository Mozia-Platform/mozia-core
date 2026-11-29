<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| O24 (Core 1.2.0) -- a NUL character in record data is refused on every engine
|--------------------------------------------------------------------------
|
| PostgreSQL's jsonb cannot store U+0000 (22P05), and such a write failed as a 500; MySQL
| and MariaDB stored it. RecordSchemaValidator now refuses it, in a field name or a string
| value at any depth, with or without a schema: 422, nothing written. The request log,
| also jsonb on PostgreSQL, spells the NUL out instead of failing after the response.
*/

/** @return array{0: User, 1: App, 2: Collection, 3: Collection} */
function nulFixture(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $typed = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'typed',
        'schema' => ['fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'meta', 'type' => 'object'],
        ]],
    ]);
    $loose = Collection::factory()->create(['app_id' => $app->id, 'name' => 'loose', 'schema' => null]);

    return [$owner, $app, $typed, $loose];
}

function nulUrl(App $app, Collection $collection, ?Record $record = null): string
{
    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    return $record ? "{$base}/{$record->id}" : $base;
}

test('a NUL in a record is refused with a 422 naming the field, never the value', function (string $collection, array $data, array $errors): void {
    [$owner, $app, $typed, $loose] = nulFixture();
    $target = $collection === 'typed' ? $typed : $loose;

    $this->actingAs($owner, 'sanctum')
        ->postJson(nulUrl($app, $target), ['data' => $data])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors', $errors);

    expect(Record::query()->where('collection_id', $target->id)->count())->toBe(0);
})->with([
    'string value, schema' => ['typed', ['title' => "a\0b"], ['data.title' => ['The title field must not contain the NUL character (\\u0000).']]],
    'nested key, schema' => ['typed', ['meta' => ['k' => ['x' => 1, "y\0" => 2]]], ['data.meta' => ['The meta field must not contain the NUL character (\\u0000).']]],
    'list item, no schema' => ['loose', ['tags' => ['ok', "b\0ad"]], ['data.tags' => ['The tags field must not contain the NUL character (\\u0000).']]],
    'field name, no schema' => ['loose', ["na\0me" => 'v'], ['data' => ['Field names must not contain the NUL character (\\u0000).']]],
]);

test('an update carrying a NUL is refused and leaves the record as it was', function (string $method): void {
    [$owner, $app, $typed] = nulFixture();
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $typed->id, 'data' => ['title' => 'before']]);

    $this->actingAs($owner, 'sanctum')
        ->json($method, nulUrl($app, $typed, $record), ['data' => ['title' => "af\0ter"]])
        ->assertStatus(422)
        ->assertJsonPath('errors', ['data.title' => ['The title field must not contain the NUL character (\\u0000).']]);

    expect($record->fresh()->data)->toBe(['title' => 'before']);
})->with(['PUT', 'PATCH']);

test('a NUL in the ACL is refused with a 422 naming where it is, never the value', function (string $method, array $acl, array $errors): void {
    [$owner, $app, $typed] = nulFixture();
    $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $typed->id, 'data' => ['title' => 'before'], 'acl' => null]);
    $url = $method === 'POST' ? nulUrl($app, $typed) : nulUrl($app, $typed, $record);

    $this->actingAs($owner, 'sanctum')
        ->json($method, $url, ['data' => ['title' => 'ok'], 'acl' => $acl])
        ->assertStatus(422)
        ->assertJsonPath('errors', $errors);

    expect(Record::query()->where('collection_id', $typed->id)->count())->toBe(1)
        ->and($record->fresh()->data)->toBe(['title' => 'before'])
        ->and($record->fresh()->acl)->toBeNull();
})->with(['POST', 'PUT', 'PATCH'])->with([
    'role' => [['read' => ['public' => false, 'roles' => ['ok', "ed\0itor"]]], ['acl.read.roles' => ['The acl.read.roles field must not contain the NUL character (\\u0000).']]],
    'hidden field name' => [['field_access' => ['hidden_fields' => ["sal\0ary"]]], ['acl.field_access.hidden_fields' => ['The acl.field_access.hidden_fields field must not contain the NUL character (\\u0000).']]],
    'key' => [['read' => ["ro\0les" => ['x']]], ['acl.read' => ['ACL keys must not contain the NUL character (\\u0000).']]],
]);

test('the request log keeps a refused request, with the NUL spelled out', function (): void {
    [$owner, $app, $typed] = nulFixture();

    $this->actingAs($owner, 'sanctum')
        ->postJson(nulUrl($app, $typed), ['data' => ['title' => "a\0b"]])
        ->assertStatus(422);

    $logged = json_decode((string) DB::table('api_request_logs')->where('app_id', $app->id)->latest('id')->value('request_body'), true);

    expect($logged['data']['title'] ?? null)->toBe('a\\u0000b');
});

test('text without a NUL, including an escaped-looking sequence, is stored as sent', function (): void {
    [$owner, $app, $typed] = nulFixture();

    $this->actingAs($owner, 'sanctum')
        ->postJson(nulUrl($app, $typed), ['data' => ['title' => 'literal \\u0000 and é']])
        ->assertCreated();

    expect(Record::query()->where('collection_id', $typed->id)->first()->data['title'])->toBe('literal \\u0000 and é');
});
