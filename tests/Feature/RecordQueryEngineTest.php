<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

function createQueryTestContext(): array
{
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => null,
    ]);

    return [$user, $app, $collection];
}

test('parse-style where with $eq operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['category' => 'books', 'title' => 'Laravel in Action'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['category' => 'music', 'title' => 'Jazz Album'],
    ]);

    $where = json_encode(['category' => 'books']);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.data.category'))->toBe('books');
});

test('parse-style where with $gt operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 50],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 150],
    ]);

    $where = json_encode(['price' => ['$gt' => 100]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
});

test('parse-style where with $gte operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 100],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 150],
    ]);

    $where = json_encode(['price' => ['$gte' => 100]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(2);
});

test('parse-style where with $lt operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 50],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 150],
    ]);

    $where = json_encode(['price' => ['$lt' => 100]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
});

test('parse-style where with $lte operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 100],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 150],
    ]);

    $where = json_encode(['price' => ['$lte' => 100]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
});

test('parse-style where with $ne operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'active'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'archived'],
    ]);

    $where = json_encode(['status' => ['$ne' => 'archived']]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.data.status'))->toBe('active');
});

test('parse-style where with $in operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'active'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'archived'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'draft'],
    ]);

    $where = json_encode(['status' => ['$in' => ['active', 'draft']]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(2);
});

test('parse-style where with $nin operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'active'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'archived'],
    ]);

    $where = json_encode(['status' => ['$nin' => ['archived']]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.data.status'))->toBe('active');
});

test('parse-style where with $regex operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'John Carter'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Jane Smith'],
    ]);

    $where = json_encode(['title' => ['$regex' => '^John']]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.data.title'))->toBe('John Carter');
})->skip(
    // D3: the portable pattern is rendered for every supported engine; SQLite has no REGEXP.
    fn (): bool => ! app(\App\Support\Database\Dialect\DialectResolver::class)->for()->engine()->isSupported(),
    'Requires a supported engine: SQLite has no REGEXP.',
);

test('parse-style where with $exists operator', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['email' => 'john@example.com'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Missing email'],
    ]);

    $where = json_encode(['email' => ['$exists' => true]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.data.email'))->toBe('john@example.com');
});

test('limit and skip pagination', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->count(5)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?limit=2&skip=1");

    $response->assertOk();
    expect(count($response->json('data')))->toBe(2);
    expect($response->json('meta.limit'))->toBe(2);
    expect($response->json('meta.skip'))->toBe(1);
});

test('parse-style order ascending', function () {
    [$user, $app, $collection] = createQueryTestContext();

    $older = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_at' => now()->subDay(),
    ]);
    $newer = Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'created_at' => now(),
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?order=createdAt");

    $response->assertOk();
    $data = $response->json('data');
    expect($data[0]['id'])->toBe($older->id);
    expect($data[1]['id'])->toBe($newer->id);
});

test('legacy filter[field]=value still works', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['color' => 'red'],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['color' => 'blue'],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?filter[color]=red");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
});

test('invalid where json is rejected', function () {
    [$user, $app, $collection] = createQueryTestContext();

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where=not-json");

    $response->assertUnprocessable();
});

test('unknown operator is rejected', function () {
    [$user, $app, $collection] = createQueryTestContext();

    $where = json_encode(['price' => ['$unknown' => 100]]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertUnprocessable();
});

test('$or logical operator returns records matching any condition', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'active', 'views' => 50],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'draft', 'views' => 150],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['status' => 'archived', 'views' => 10],
    ]);

    $where = json_encode([
        '$or' => [
            ['status' => 'active'],
            ['views' => ['$gt' => 100]],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(2);
});

test('$and logical operator returns records matching all conditions', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['category' => 'tech', 'published' => true],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['category' => 'tech', 'published' => false],
    ]);

    $where = json_encode([
        '$and' => [
            ['category' => 'tech'],
            ['published' => true],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
})->skip(
    // Typed boolean equality is SQL on every supported engine (FIX-QUERY-C2); only an
    // unsupported driver such as SQLite lacks it.
    fn (): bool => ! app(\App\Support\Database\Dialect\DialectResolver::class)->for()->engine()->isSupported(),
    'Requires a supported engine: SQLite json_extract has no typed boolean comparison.',
);

test('nested JSON field query with dot notation', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'author' => ['name' => 'John', 'email' => 'john@example.com'],
            'address' => ['city' => 'Cairo'],
        ],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'author' => ['name' => 'Jane', 'email' => 'jane@example.com'],
            'address' => ['city' => 'Alexandria'],
        ],
    ]);

    $where = json_encode(['author.name' => 'John']);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1);
    expect($response->json('data.0.data.author.name'))->toBe('John');
});

test('nested JSON field query supports multiple nested paths', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'author' => ['name' => 'John'],
            'address' => ['city' => 'Cairo'],
        ],
    ]);
    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => [
            'author' => ['name' => 'John'],
            'address' => ['city' => 'Alexandria'],
        ],
    ]);

    $where = json_encode([
        '$and' => [
            ['author.name' => 'John'],
            ['address.city' => 'Cairo'],
        ],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?where={$where}");

    $response->assertOk();
    expect($response->json('meta.total'))->toBe(1)
        ->and($response->json('data.0.data.address.city'))->toBe('Cairo');
});

test('query listing filters ACL-restricted records for dashboard users', function () {
    $owner = User::factory()->create();
    $allowed = User::factory()->create();
    $denied = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($allowed->id, ['role' => 'viewer']);
    $app->users()->attach($denied->id, ['role' => 'viewer']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Public'],
        'acl' => null,
    ]);

    Record::factory()->withDashboardAcl(readUsers: [$allowed->id])->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'Allowed only'],
    ]);

    $allowedResponse = $this->actingAs($allowed, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $allowedResponse->assertOk();
    expect($allowedResponse->json('meta.total'))->toBe(2);

    $deniedResponse = $this->actingAs($denied, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records");

    $deniedResponse->assertOk();
    expect($deniedResponse->json('meta.total'))->toBe(1)
        ->and($deniedResponse->json('data.0.data.title'))->toBe('Public');
});

test('include_total=false omits total from meta', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?include_total=false&limit=2");

    $response->assertOk();
    expect($response->json('meta'))->not->toHaveKey('total');
    expect($response->json('meta.limit'))->toBe(2);
    expect($response->json('meta.skip'))->toBe(0);
});

test('includeTotal=false omits total from meta', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->count(2)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?includeTotal=false&limit=2");

    $response->assertOk();
    expect($response->json('meta.total'))->toBeNull()
        ->and($response->json('meta.limit'))->toBe(2)
        ->and($response->json('meta.skip'))->toBe(0);
});

test('a NUL character in a where value or a cursor is a 422, not a 500', function () {
    [$user, $app, $collection] = createQueryTestContext();

    Record::factory()->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['title' => 'a'],
    ]);

    $base = "/api/apps/{$app->id}/collections/{$collection->id}/records";

    // O24: PostgreSQL cannot bind U+0000 (SQLSTATE 22021); every engine refuses it alike.
    foreach ([
        ['title' => "a\u{0000}b"],
        ['title' => ['$ne' => "\u{0000}"]],
        ['title' => ['$in' => ['a', "x\u{0000}"]]],
        ['$or' => [['title' => 'a'], ['title' => ['$gt' => "\u{0000}"]]]],
    ] as $where) {
        $this->actingAs($user, 'sanctum')
            ->getJson($base.'?where='.urlencode(json_encode($where)))
            ->assertStatus(422)
            ->assertJsonPath('errors.where.0', \App\Support\Query\RecordQueryBuilder::NUL_IN_WHERE);
    }

    $cursor = base64_encode(json_encode(['id' => 1, 'field' => 'title', 'value' => "a\u{0000}"]));

    $this->actingAs($user, 'sanctum')
        ->getJson($base.'?order=title&cursor='.urlencode($cursor))
        ->assertStatus(422)
        ->assertJsonPath('errors.cursor.0', \App\Support\Query\RecordQueryBuilder::CURSOR_INVALID);
});
