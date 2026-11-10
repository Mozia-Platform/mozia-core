<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;

/**
 * REL-11B -- docs/GETTING_STARTED.md section 12 creates a collection whose fields are
 * actually validated.
 *
 * Since the initial snapshot the guide sent `"schema": {"title": {"type": "string"}, ...}`,
 * a bare property map. The request accepts any array under `schema`, and both schema
 * validators return early when `schema.fields` is absent, so the collection was created
 * and nothing it declared was ever enforced. These tests read the payloads out of the
 * guide itself, so the guide cannot drift from the contract again unnoticed.
 */
function gsSection12(): string
{
    $guide = file_get_contents(base_path('docs/GETTING_STARTED.md'));
    preg_match('/\n## 12\. .*?(?=\n## )/s', $guide, $section);

    return $section[0] ?? '';
}

/** The JSON body of the curl request in section 12 that posts to $path. */
function gsPayload(string $path): array
{
    $pattern = '#-X POST "\$\{API\}'.preg_quote($path, '#').'" \\\\\s*-d \'([^\']+)\'#';
    preg_match_all($pattern, gsSection12(), $m);

    expect($m[1])->toHaveCount(1, "section 12 has no single POST to {$path}");

    return json_decode($m[1][0], true, flags: JSON_THROW_ON_ERROR);
}

function gsApp(): array
{
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);
    $key = AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id]);

    return [$app, ['X-Mozia-App-Key' => $key->key_value, 'Accept' => 'application/json']];
}

it('declares the collection fields under schema.fields', function (): void {
    $schema = gsPayload('/collections')['schema'] ?? null;

    expect($schema)->toBeArray()->toHaveKey('fields')
        ->and(collect($schema['fields'])->pluck('type', 'name')->all())
        ->toBe(['title' => 'string', 'views' => 'number', 'published' => 'boolean']);
});

it('creates the collection the guide describes and enforces its field types', function (): void {
    [$app, $headers] = gsApp();

    $created = $this->withHeaders($headers)->postJson("/api/apps/{$app->id}/collections", gsPayload('/collections'))
        ->assertCreated();
    $collectionId = $created->json('data.id');

    // Read the stored schema back.
    $fields = collect($this->withHeaders($headers)->getJson("/api/apps/{$app->id}/collections/{$collectionId}")
        ->assertOk()->json('data.schema.fields'))->pluck('type', 'name')->all();
    expect($fields)->toBe(['title' => 'string', 'views' => 'number', 'published' => 'boolean']);

    // The guide's own record is accepted ...
    $this->withHeaders($headers)
        ->postJson("/api/apps/{$app->id}/collections/{$collectionId}/records", gsPayload('/collections/${COLLECTION_ID}/records'))
        ->assertCreated();

    // ... and a value of the wrong type is refused, which the old payload never did.
    $this->withHeaders($headers)
        ->postJson("/api/apps/{$app->id}/collections/{$collectionId}/records", ['data' => ['title' => 'Hello', 'views' => 'many', 'published' => true]])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['data.views']);
});

it('refuses a schema field with an unknown type', function (): void {
    [$app, $headers] = gsApp();
    $payload = gsPayload('/collections');
    $payload['name'] = 'posts_bad';
    $payload['schema']['fields'][1]['type'] = 'json';

    $this->withHeaders($headers)->postJson("/api/apps/{$app->id}/collections", $payload)
        ->assertStatus(422);
});
