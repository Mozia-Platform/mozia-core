<?php

use App\Enums\Permission;
use App\Models\User;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppRole;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * DB-6b -- the two remaining record lists that took a window of the newest records and
 * dropped the unreadable ones in PHP now put the read ACL in the query (RecordReadScope):
 *
 *  - the Dashboard relation picker (RecordPageController, 100 newest);
 *  - DevTools records-by-collection (200 newest).
 *
 * The fixtures put more unreadable records inside the old window than it can hold beside
 * the readable ones, with readable records on both sides of them. The old code answered
 * with the readable records that happened to fall in the window; the list is now the
 * window's worth of the newest READABLE records, and never an unreadable one.
 */
function rasMember(App $app, string $slug, array $permissions): User
{
    $member = User::factory()->create();

    AppRole::query()->updateOrCreate(['app_id' => $app->id, 'slug' => $slug], [
        'name' => ucfirst($slug),
        'is_system' => false,
        'permissions' => array_fill_keys(array_map(fn (Permission $p): string => $p->value, $permissions), true),
    ]);
    $app->users()->attach($member->id, ['role' => $slug]);

    return $member;
}

/**
 * $older readable, then $hidden unreadable, then $newer readable records, in creation
 * (id) order. Readable through the role $slug or through `public: true`, alternately;
 * unreadable through `public: false` or another role, alternately.
 *
 * @return array{readable: array<int, int>, hidden: array<int, int>}
 */
function rasRecords(App $app, Collection $collection, string $slug, int $older, int $hidden, int $newer): array
{
    $make = function (int $count, bool $readable) use ($app, $collection, $slug): array {
        $ids = [];

        for ($i = 0; $i < $count; $i++) {
            $acl = $readable
                ? ($i % 2 === 0 ? ['read' => ['roles' => [$slug]]] : ['read' => ['public' => true]])
                : ($i % 2 === 0 ? ['read' => ['public' => false]] : ['read' => ['roles' => ['someone-else']]]);

            $ids[] = Record::factory()->create([
                'app_id' => $app->id,
                'collection_id' => $collection->id,
                'data' => ['name' => ($readable ? 'open-' : 'HIDDEN-').$i],
                'acl' => $acl,
            ])->id;
        }

        return $ids;
    };

    $first = $make($older, true);
    $hiddenIds = $make($hidden, false);
    $last = $make($newer, true);

    return ['readable' => array_merge($first, $last), 'hidden' => $hiddenIds];
}

test('the relation picker offers the 100 newest readable records, not the readable part of the 100 newest', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $customers = Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers']);
    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => ['fields' => [
            ['name' => 'customer', 'type' => 'relation', 'target_collection' => 'customers', 'mode' => 'one'],
        ]],
    ]);
    $member = rasMember($app, 'picker', [Permission::RecordsRead]);

    // Newest first: 70 readable, then 120 hidden, then 50 readable. The old window (100)
    // held 70 readable and 30 hidden records.
    $fixture = rasRecords($app, $customers, 'picker', older: 50, hidden: 120, newer: 70);

    $response = $this->actingAs($member)->get("/apps/{$app->id}/collections/{$orders->id}/records")->assertOk();
    $options = $response->viewData('page')['props']['relationFieldOptions']['customer']['options'];
    $offered = array_column($options, 'id');

    $expected = collect($fixture['readable'])->sortDesc()->take(100)->values()->all();

    expect($offered)->toBe($expected)
        ->and(array_intersect($offered, $fixture['hidden']))->toBe([])
        ->and((string) $response->getContent())->not->toContain('HIDDEN-');
});

test('the relation picker keeps the owner reading every record', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $customers = Collection::factory()->create(['app_id' => $app->id, 'name' => 'customers']);
    $orders = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'orders',
        'schema' => ['fields' => [
            ['name' => 'customer', 'type' => 'relation', 'target_collection' => 'customers', 'mode' => 'one'],
        ]],
    ]);

    $fixture = rasRecords($app, $customers, 'picker', older: 3, hidden: 4, newer: 2);

    $options = $this->actingAs($owner)->get("/apps/{$app->id}/collections/{$orders->id}/records")
        ->assertOk()->viewData('page')['props']['relationFieldOptions']['customer']['options'];

    expect(array_column($options, 'id'))
        ->toBe(collect([...$fixture['readable'], ...$fixture['hidden']])->sortDesc()->values()->all());
});

test('DevTools records-by-collection returns the 200 newest readable records, not the readable part of the 200 newest', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'diagnosed']);
    $reader = rasMember($app, 'diag', [Permission::DevtoolsRead, Permission::RecordsRead]);

    // Newest first: 150 readable, then 210 hidden, then 60 readable. The old window (200)
    // held 150 readable and 50 hidden records.
    $fixture = rasRecords($app, $collection, 'diag', older: 60, hidden: 210, newer: 150);

    $response = $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/records-by-collection?collection_id={$collection->id}")
        ->assertOk();
    $returned = array_column($response->json('data'), 'id');

    // created_at only has one-second precision; the list breaks ties by id, newest first.
    $expected = Record::query()->whereIn('id', $fixture['readable'])
        ->orderByDesc('created_at')->orderByDesc('id')->limit(200)->pluck('id')->all();

    expect($returned)->toBe($expected)
        ->and(count($returned))->toBe(200)
        ->and(array_intersect($returned, $fixture['hidden']))->toBe([])
        ->and((string) $response->getContent())->not->toContain('HIDDEN-');
});

test('DevTools records-by-collection still refuses a reader without records.read', function (): void {
    config()->set('mozia.devtools.enabled', true);
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'diagnosed']);
    $reader = rasMember($app, 'diag-only', [Permission::DevtoolsRead]);
    rasRecords($app, $collection, 'diag-only', older: 1, hidden: 1, newer: 1);

    $this->actingAs($reader, 'sanctum')
        ->getJson("/api/apps/{$app->id}/devtools/records-by-collection?collection_id={$collection->id}")
        ->assertForbidden();
});
