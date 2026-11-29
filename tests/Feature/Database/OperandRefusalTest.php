<?php

use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;

/**
 * R-4c-1: the records listing, realtime subscribe and DevTools EXPLAIN refuse the operands
 * DB-4c refuses (a range operand that is not a number or a string; equality with an array or
 * an object) alike, at the parser, with a 422 under errors.where -- a realtime subscription
 * is refused when it subscribes, not left to match nothing.
 */
beforeEach(function (): void {
    config()->set('mozia.devtools.enabled', true);

    $this->owner = User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $this->owner->id]);
    $this->moziaApp->users()->attach($this->owner->id, ['role' => 'admin']);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id, 'name' => 'notes', 'schema' => null]);
});

dataset('refused operands', [
    'boolean range' => [['v' => ['$gt' => true]], '$gt for v requires a number or a string.'],
    'list equality' => [['v' => ['$eq' => [1]]], 'Comparing v with an array or an object is not supported; use $in for a list of values.'],
    'object in $in' => [['v' => ['$in' => ['x', ['a' => 1]]]], 'Comparing v with an array or an object is not supported; use $in for a list of values.'],
]);

it('refuses the operand in the records listing', function (array $where, string $message): void {
    $this->actingAs($this->owner, 'sanctum')
        ->getJson("/api/apps/{$this->moziaApp->id}/collections/{$this->collection->id}/records?where=".urlencode(json_encode($where)))
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.where.0', $message);
})->with('refused operands');

it('refuses the operand when a realtime subscription is made', function (array $where, string $message): void {
    enableRealtimeTransport();

    $this->actingAs($this->owner, 'sanctum')
        ->postJson("/api/apps/{$this->moziaApp->id}/realtime/subscribe", ['collection' => 'notes', 'where' => $where])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR')
        ->assertJsonPath('errors.where.0', $message);
})->with('refused operands');

it('refuses the operand in DevTools EXPLAIN', function (array $where, string $message): void {
    $this->actingAs($this->owner, 'sanctum')
        ->postJson("/api/apps/{$this->moziaApp->id}/devtools/query/explain?where=".urlencode(json_encode($where)), [
            'collection_id' => $this->collection->id,
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.where.0', $message);
})->with('refused operands');
