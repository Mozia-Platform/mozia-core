<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

beforeEach(function (): void {
    config()->set('mozia.devtools.enabled', true);
});

test('query explain endpoint returns explain metadata for valid queries', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'schema' => null,
    ]);

    Record::factory()->count(3)->create([
        'app_id' => $app->id,
        'collection_id' => $collection->id,
        'data' => ['price' => 150, 'author' => ['name' => 'John']],
    ]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/query/explain?where=".urlencode(json_encode(['author.name' => 'John', 'price' => ['$gte' => 100]])).'&order=-createdAt', [
            'collection_id' => $collection->id,
        ]);

    $response->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonStructure([
            'success',
            'data' => [
                'sql',
                'bindings',
                'explain',
                'index_used',
                'cost',
                'rows_examined',
                'conditions_count',
            ],
        ]);

    expect($response->json('data.conditions_count'))->toBe(2);
    expect($response->getContent())->not->toContain('John')
        ->and(collect($response->json('data.bindings'))->every(
            fn (array $binding): bool => $binding['redacted'] === true,
        ))->toBeTrue();
});

test('query explain endpoint rejects invalid field names', function () {
    $user = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $user->id]);
    $app->users()->attach($user->id, ['role' => 'admin']);
    $collection = Collection::factory()->create(['app_id' => $app->id]);

    $response = $this->actingAs($user, 'sanctum')
        ->postJson("/api/apps/{$app->id}/devtools/query/explain?where=".urlencode(json_encode(['author.name;DROP TABLE records' => 'John'])), [
            'collection_id' => $collection->id,
        ]);

    $response->assertUnprocessable()
        ->assertJsonPath('success', false);
});
