<?php

use App\Enums\AppKeyType;
use App\Support\Schema\RecordSchemaValidator;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/*
|--------------------------------------------------------------------------
| Issue #26 -- a required field needs a value, not just a key
|--------------------------------------------------------------------------
|
| On v1.1.0 a required field of any type accepted "", "   " and null on create and
| stored null; only an omitted key was refused. An update (PUT or PATCH) could set a
| required field to null. Two causes:
|
| - Laravel's global TrimStrings and ConvertEmptyStringsToNull turn "" and whitespace
|   into null before Core sees the body (JSON bodies included), and
| - RecordSchemaValidator checked required only as key presence, let null through every
|   type check, and never looked at required on update.
|
| Contract now:
|
| - create: a required field must be present with a non-null, non-blank value;
| - update: PUT and PATCH both merge into the stored data (one controller action,
|   RecordService::update array_merge()s). An omitted required field keeps its value; a
|   required field that is sent may not be null or blank;
| - falsy values are values: 0, false, "0" and [] are accepted;
| - optional fields still clear with null, and the global normalisation is unchanged.
|
| Errors are the usual 422 VALIDATION_ERROR keyed data.<field>, "The <field> field is
| required." -- the same answer an omitted field already got.
*/

/** @return array<string, mixed> */
function rqvFixture(array $appUserPermissions = []): array
{
    $app = App::factory()->create();

    // The relation target is readable by app users -- collection `read` gate and an
    // explicitly public record ACL -- so these tests are about required values only. An
    // unreadable target answers as missing for an app user (F6), which is not under test.
    $targets = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'rqv_targets',
        'app_user_permissions' => ['read' => true],
    ]);
    $target = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $targets->id,
        'acl' => ['read' => ['public' => true]],
    ]);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'rqv_items',
        'app_user_permissions' => $appUserPermissions ?: null,
        'schema' => [
            'strict' => true,
            'fields' => [
                ['name' => 'f_string', 'type' => 'string', 'required' => true],
                ['name' => 'f_text', 'type' => 'text', 'required' => true],
                ['name' => 'f_number', 'type' => 'number', 'required' => true],
                ['name' => 'f_integer', 'type' => 'integer', 'required' => true],
                ['name' => 'f_boolean', 'type' => 'boolean', 'required' => true],
                ['name' => 'f_array', 'type' => 'array', 'required' => true],
                ['name' => 'f_object', 'type' => 'object', 'required' => true],
                ['name' => 'f_date', 'type' => 'date', 'required' => true],
                [
                    'name' => 'f_relation',
                    'type' => 'relation',
                    'target_collection' => 'rqv_targets',
                    'mode' => 'one',
                    'required' => true,
                ],
                ['name' => 'note', 'type' => 'string'],
            ],
        ],
    ]);

    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    return [
        'app' => $app,
        'collection' => $collection,
        'target' => $target,
        'key' => ['X-Mozia-App-Key' => $key->rawKey],
    ];
}

/** A payload in which every field is valid. */
function rqvValid(array $f): array
{
    return [
        'f_string' => 'hello',
        'f_text' => 'some longer text',
        'f_number' => 1.5,
        'f_integer' => 3,
        'f_boolean' => true,
        'f_array' => ['a', 'b'],
        'f_object' => ['k' => 'v'],
        'f_date' => '2026-11-28',
        'f_relation' => $f['target']->id,
        'note' => 'optional note',
    ];
}

function rqvUrl(array $f, ?int $recordId = null): string
{
    $base = "/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records";

    return $recordId ? "{$base}/{$recordId}" : $base;
}

function rqvSession(App $app, AppUser $appUser): array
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

/** Creates a valid record through the API and returns its id. */
function rqvCreate(array $f, array $headers): int
{
    return test()->postJson(rqvUrl($f), ['data' => rqvValid($f)], $headers)
        ->assertCreated()
        ->json('data.id');
}

/** 422 VALIDATION_ERROR naming exactly this one field as required. */
function rqvAssertRequired(TestResponse $response, string $field): void
{
    $response->assertUnprocessable()
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'VALIDATION_ERROR');

    expect($response->json('errors'))->toBe([
        "data.{$field}" => ["The {$field} field is required."],
    ]);
}

dataset('required fields', [
    'string' => 'f_string',
    'text' => 'f_text',
    'number' => 'f_number',
    'integer' => 'f_integer',
    'boolean' => 'f_boolean',
    'array' => 'f_array',
    'object' => 'f_object',
    'date' => 'f_date',
    'relation' => 'f_relation',
]);

// Everything here reaches the validator as null over HTTP: TrimStrings trims, then
// ConvertEmptyStringsToNull turns "" into null.
dataset('blank values', [
    'null' => [null],
    'empty string' => [''],
    'spaces' => ['   '],
    'tab and newline' => ["\t\n "],
]);

/*
|--------------------------------------------------------------------------
| Create
|--------------------------------------------------------------------------
*/

test('create refuses a required field sent blank, for every type', function (string $field, mixed $blank): void {
    $f = rqvFixture();
    $data = rqvValid($f);
    $data[$field] = $blank;

    rqvAssertRequired($this->postJson(rqvUrl($f), ['data' => $data], $f['key']), $field);

    expect(Record::query()->where('collection_id', $f['collection']->id)->count())->toBe(0);
})->with('required fields')->with('blank values');

test('create still refuses an omitted required field, for every type', function (string $field): void {
    $f = rqvFixture();
    $data = rqvValid($f);
    unset($data[$field]);

    rqvAssertRequired($this->postJson(rqvUrl($f), ['data' => $data], $f['key']), $field);

    expect(Record::query()->where('collection_id', $f['collection']->id)->count())->toBe(0);
})->with('required fields');

test('create accepts a record whose required fields all have values', function (): void {
    $f = rqvFixture();

    $this->postJson(rqvUrl($f), ['data' => rqvValid($f)], $f['key'])
        ->assertCreated()
        ->assertJsonPath('data.data.f_string', 'hello')
        ->assertJsonPath('data.data.f_relation', $f['target']->id);
});

test('create accepts falsy values in required fields', function (): void {
    $f = rqvFixture();
    $data = array_merge(rqvValid($f), [
        'f_string' => '0',
        'f_text' => '0',
        'f_number' => 0,
        'f_integer' => 0,
        'f_boolean' => false,
        'f_array' => [],
    ]);

    $id = $this->postJson(rqvUrl($f), ['data' => $data], $f['key'])
        ->assertCreated()
        ->json('data.id');

    $stored = Record::query()->findOrFail($id)->data;

    expect($stored['f_string'])->toBe('0')
        ->and($stored['f_text'])->toBe('0')
        ->and($stored['f_number'])->toBe(0)
        ->and($stored['f_integer'])->toBe(0)
        ->and($stored['f_boolean'])->toBeFalse()
        ->and($stored['f_array'])->toBe([]);
});

test('create reports every blank required field at once', function (): void {
    $f = rqvFixture();
    $data = array_merge(rqvValid($f), ['f_string' => '', 'f_boolean' => null, 'f_date' => '  ']);

    $response = $this->postJson(rqvUrl($f), ['data' => $data], $f['key'])->assertUnprocessable();

    expect($response->json('errors'))->toBe([
        'data.f_string' => ['The f_string field is required.'],
        'data.f_boolean' => ['The f_boolean field is required.'],
        'data.f_date' => ['The f_date field is required.'],
    ]);
});

test('create through an app-user session refuses blank required fields too', function (mixed $blank): void {
    $f = rqvFixture(['create' => true, 'read' => true, 'update' => true, 'delete' => true]);
    $user = AppUser::factory()->create(['app_id' => $f['app']->id]);
    $headers = rqvSession($f['app'], $user);

    $data = rqvValid($f);
    $data['f_string'] = $blank;

    rqvAssertRequired($this->postJson(rqvUrl($f), ['data' => $data], $headers), 'f_string');
    expect(Record::query()->where('collection_id', $f['collection']->id)->count())->toBe(0);

    $this->postJson(rqvUrl($f), ['data' => rqvValid($f)], $headers)->assertCreated();
})->with('blank values');

/*
|--------------------------------------------------------------------------
| Update: PUT and PATCH both merge
|--------------------------------------------------------------------------
*/

dataset('update methods', ['PATCH' => 'patchJson', 'PUT' => 'putJson']);

test('an update that omits required fields leaves them unchanged', function (string $method): void {
    $f = rqvFixture();
    $id = rqvCreate($f, $f['key']);
    $before = Record::query()->findOrFail($id)->data;

    $this->{$method}(rqvUrl($f, $id), ['data' => ['note' => 'changed']], $f['key'])
        ->assertOk()
        ->assertJsonPath('data.data.note', 'changed')
        ->assertJsonPath('data.data.f_string', 'hello');

    expect(Record::query()->findOrFail($id)->data)->toBe(array_merge($before, ['note' => 'changed']));
})->with('update methods');

test('an update cannot blank a required field, and the stored value is kept', function (string $method, string $field, mixed $blank): void {
    $f = rqvFixture();
    $id = rqvCreate($f, $f['key']);
    $before = Record::query()->findOrFail($id)->data;

    rqvAssertRequired(
        $this->{$method}(rqvUrl($f, $id), ['data' => [$field => $blank]], $f['key']),
        $field,
    );

    expect(Record::query()->findOrFail($id)->data)->toBe($before);
})->with('update methods')->with('required fields')->with('blank values');

test('a refused update writes none of its fields', function (string $method): void {
    $f = rqvFixture();
    $id = rqvCreate($f, $f['key']);
    $before = Record::query()->findOrFail($id)->data;

    rqvAssertRequired(
        $this->{$method}(rqvUrl($f, $id), ['data' => ['note' => 'changed', 'f_text' => null]], $f['key']),
        'f_text',
    );

    expect(Record::query()->findOrFail($id)->data)->toBe($before);
})->with('update methods');

test('an update accepts falsy values in required fields', function (string $method): void {
    $f = rqvFixture();
    $id = rqvCreate($f, $f['key']);

    $this->{$method}(rqvUrl($f, $id), ['data' => [
        'f_number' => 0,
        'f_integer' => 0,
        'f_boolean' => false,
        'f_array' => [],
        'f_string' => '0',
    ]], $f['key'])->assertOk();

    $stored = Record::query()->findOrFail($id)->data;

    expect($stored['f_number'])->toBe(0)
        ->and($stored['f_integer'])->toBe(0)
        ->and($stored['f_boolean'])->toBeFalse()
        ->and($stored['f_array'])->toBe([])
        ->and($stored['f_string'])->toBe('0');
})->with('update methods');

test('an app user cannot blank a required field of their own record', function (string $method): void {
    $f = rqvFixture(['create' => true, 'read' => true, 'update' => true, 'delete' => true]);
    $user = AppUser::factory()->create(['app_id' => $f['app']->id]);
    $headers = rqvSession($f['app'], $user);
    $id = rqvCreate($f, $headers);

    rqvAssertRequired(
        $this->{$method}(rqvUrl($f, $id), ['data' => ['f_string' => '']], $headers),
        'f_string',
    );
    expect(Record::query()->findOrFail($id)->data['f_string'])->toBe('hello');

    $this->{$method}(rqvUrl($f, $id), ['data' => ['f_string' => 'renamed']], $headers)->assertOk();
    expect(Record::query()->findOrFail($id)->data['f_string'])->toBe('renamed');
})->with('update methods');

/*
|--------------------------------------------------------------------------
| Optional fields and strict schemas are unchanged
|--------------------------------------------------------------------------
*/

test('an optional field can still be omitted or sent as null on create', function (): void {
    $f = rqvFixture();

    $omitted = rqvValid($f);
    unset($omitted['note']);
    $this->postJson(rqvUrl($f), ['data' => $omitted], $f['key'])->assertCreated();

    $id = $this->postJson(rqvUrl($f), ['data' => array_merge(rqvValid($f), ['note' => null])], $f['key'])
        ->assertCreated()
        ->json('data.id');

    $stored = Record::query()->findOrFail($id)->data;
    expect($stored)->toHaveKey('note')->and($stored['note'])->toBeNull();
});

test('an optional field is still cleared with null on update', function (string $method): void {
    $f = rqvFixture();
    $id = rqvCreate($f, $f['key']);

    $this->{$method}(rqvUrl($f, $id), ['data' => ['note' => null]], $f['key'])
        ->assertOk()
        ->assertJsonPath('data.data.note', null);

    $stored = Record::query()->findOrFail($id)->data;
    expect($stored)->toHaveKey('note')
        ->and($stored['note'])->toBeNull()
        ->and($stored['f_string'])->toBe('hello');
})->with('update methods');

test('a strict schema still refuses unknown fields alongside required ones', function (): void {
    $f = rqvFixture();
    $data = array_merge(rqvValid($f), ['f_string' => null, 'unknown' => 'x']);

    $response = $this->postJson(rqvUrl($f), ['data' => $data], $f['key'])->assertUnprocessable();

    expect($response->json('errors'))->toBe([
        'data.f_string' => ['The f_string field is required.'],
        'data.unknown' => ['The unknown field is not allowed by the schema.'],
    ]);

    $id = rqvCreate($f, $f['key']);

    $this->patchJson(rqvUrl($f, $id), ['data' => ['unknown' => 'x']], $f['key'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['data.unknown'], 'errors');
});

test('a type error on a required field is still a type error', function (): void {
    $f = rqvFixture();
    $data = array_merge(rqvValid($f), ['f_boolean' => 'yes']);

    $response = $this->postJson(rqvUrl($f), ['data' => $data], $f['key'])->assertUnprocessable();

    expect($response->json('errors'))->toBe([
        'data.f_boolean' => ['The f_boolean field must be of type boolean.'],
    ]);
});

/*
|--------------------------------------------------------------------------
| The validator does not rely on the request normalisation
|--------------------------------------------------------------------------
|
| Over HTTP the middleware has already turned blank strings into null. Whether record
| strings should be normalised at all is an open 1.2.0 question; if that middleware is
| ever relaxed for data.*, a blank string must still count as no value.
*/

test('the validator treats a raw blank string as missing without the middleware', function (string $method, string $blank): void {
    $f = rqvFixture();
    $validator = app(RecordSchemaValidator::class);

    $data = rqvValid($f);
    $data['f_string'] = $blank;

    $call = $method === 'create'
        ? fn () => $validator->validateForCreate($data, $f['collection'])
        : fn () => $validator->validateForUpdate(['f_string' => $blank], $f['collection']);

    try {
        $call();
        $this->fail('A blank required string was accepted.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['data.f_string' => ['The f_string field is required.']]);
    }
})->with(['create', 'update'])->with([
    'empty string' => [''],
    'spaces' => ['   '],
    'tab and newline' => ["\t\n "],
]);

test('the validator accepts falsy and blank-looking values that are not blank', function (): void {
    $f = rqvFixture();
    $validator = app(RecordSchemaValidator::class);

    $validator->validateForCreate(array_merge(rqvValid($f), [
        'f_string' => ' x ',
        'f_number' => 0.0,
        'f_integer' => 0,
        'f_boolean' => false,
        'f_array' => [],
    ]), $f['collection']);

    $validator->validateForUpdate(['f_text' => '0', 'f_boolean' => false, 'note' => ''], $f['collection']);

    expect(true)->toBeTrue();
});
