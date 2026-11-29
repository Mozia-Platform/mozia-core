<?php

use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryBuilder;
use App\Support\Query\RecordReadScope;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Tests\Support\Differential\AclShapeCorpus;

/**
 * DB-6 -- the record read ACL in SQL equals the model rule, on whichever engine runs this.
 *
 * Every engine is held to the same PHP oracle: RecordReadScope::allows(), which is
 * Record::canPrincipalRead / canUserRead, applied to each record AS READ BACK FROM THE
 * ENGINE UNDER TEST. Equality with one oracle on every engine is what makes the engines
 * equal to each other; there is no runtime fallback to compare with any more.
 *
 * Shape corpus (AclShapeCorpus) x principal kinds:
 *  - unrestricted only: an API key, and a request with no principal;
 *  - app user: named by the grants, and the creator of half the records; named nowhere;
 *    without an id;
 *  - dashboard member: role slug "member" and named by the grants; numeric slug "7";
 *    role "viewer" and named nowhere;
 *  - full: the owner (no clause at all), as a control.
 * For each: the SQL id set, the count and a whole cursor walk equal the oracle.
 */
function acldFixture(): array
{
    $id = 7_000_000 + random_int(0, 999_999);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id, 'name' => 'acl_shapes']);

    // One id in both spaces: the grants name it, and must reach only the right principal.
    $member = User::factory()->create(['id' => $id]);
    $ann = AppUser::factory()->create(['id' => $id, 'app_id' => $app->id]);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $seven = User::factory()->create();
    $viewer = User::factory()->create();

    $app->users()->attach($member->id, ['role' => 'member']);
    $app->users()->attach($seven->id, ['role' => '7']);
    $app->users()->attach($viewer->id, ['role' => 'viewer']);

    // Each shape twice: created by nobody, and created by ann. Inserted as raw JSON text,
    // so each engine stores the value its own way (see AclShapeCorpus).
    $labels = [];
    $n = 0;

    foreach (AclShapeCorpus::shapes($id) as $label => $json) {
        foreach ([null, $ann->id] as $createdBy) {
            $recordId = DB::table('records')->insertGetId([
                'app_id' => $app->id,
                'collection_id' => $collection->id,
                'data' => json_encode(['n' => ++$n]),
                'acl' => $json,
                'created_by' => $createdBy,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $labels[$recordId] = [$label, $createdBy !== null];
        }
    }

    $principals = [
        'api key' => [null, new PrincipalDTO(type: 'key', appId: $app->id)],
        'no principal' => [null, null],
        'app user named by the grants' => [null, new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $ann->id)],
        'app user named nowhere' => [null, new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $bob->id)],
        'app user without an id' => [null, new PrincipalDTO(type: 'app_user', appId: $app->id)],
        'dashboard member "member"' => [$member, null],
        'dashboard member "7"' => [$seven, null],
        'dashboard member named nowhere' => [$viewer, null],
        'owner' => [$owner, null],
    ];

    return compact('app', 'collection', 'labels', 'principals');
}

/**
 * The oracle: the ids the model rule admits, over the records as the engine returns them.
 * The model must answer every shape without throwing (D2: malformed grants fail closed).
 *
 * @return array<int, int>
 */
function acldOracle(array $f, RecordReadScope $scope): array
{
    return Record::query()->where('collection_id', $f['collection']->id)->orderBy('id')->get()
        ->filter(fn (Record $record): bool => $scope->allows($record))
        ->pluck('id')->values()->all();
}

/** @return array{items: array<int, int>, total: int|null, next_cursor: string|null} */
function acldPage(array $f, RecordReadScope $scope, string $direction, int $limit, int $skip = 0, ?string $cursor = null): array
{
    $result = app(RecordQueryBuilder::class)->execute(
        $f['collection'],
        new QueryDTO(orders: [['field' => 'id', 'direction' => $direction]], limit: $limit, skip: $skip, cursor: $cursor),
        $scope,
    );

    return ['items' => $result['items']->pluck('id')->all(), 'total' => $result['total'], 'next_cursor' => $result['next_cursor'] ?? null];
}

it('admits in SQL exactly the records the model rule admits, for every shape and principal', function (): void {
    $f = acldFixture();

    foreach ($f['principals'] as $label => [$user, $principal]) {
        $scope = RecordReadScope::resolve($user, $f['app'], $principal);
        $expected = acldOracle($f, $scope);

        $all = acldPage($f, $scope, 'asc', 1000);
        $mismatch = array_map(fn (int $id): string => $f['labels'][$id][0], array_merge(
            array_diff($all['items'], $expected),
            array_diff($expected, $all['items']),
        ));

        expect($mismatch)->toBe([], "{$label}: shapes on which SQL and the model disagree")
            ->and($all['items'])->toBe($expected, $label)
            ->and($all['total'])->toBe(count($expected), "{$label} total");
    }
})->group('security', 'db-differential');

it('pages, counts and walks cursors over the oracle set only', function (): void {
    $f = acldFixture();

    foreach ($f['principals'] as $label => [$user, $principal]) {
        $scope = RecordReadScope::resolve($user, $f['app'], $principal);
        $ascending = acldOracle($f, $scope);

        foreach (['asc' => $ascending, 'desc' => array_reverse($ascending)] as $direction => $expected) {
            foreach ([[7, 0], [7, 14], [50, 3]] as [$limit, $skip]) {
                $page = acldPage($f, $scope, $direction, $limit, $skip);

                expect($page['items'])->toBe(array_slice($expected, $skip, $limit), "{$label} {$direction} limit {$limit} skip {$skip}")
                    ->and($page['total'])->toBe(count($expected), "{$label} {$direction} total");
            }

            $walked = [];
            $cursor = null;

            for ($guard = 0; ($guard === 0 || $cursor !== null) && $guard < 100; $guard++) {
                $page = acldPage($f, $scope, $direction, 9, cursor: $cursor);
                $walked = array_merge($walked, $page['items']);
                $cursor = $page['next_cursor'];

                $token = $cursor === null ? null : json_decode(base64_decode($cursor, true) ?: 'null', true);
                expect($token === null || in_array($token['id'] ?? null, $expected, true))->toBeTrue("{$label} {$direction} cursor names a readable record");
            }

            expect($walked)->toBe($expected, "{$label} {$direction} cursor walk");
        }
    }
})->group('security', 'db-differential');

it('denies malformed grants without an exception, in SQL and in the model', function (): void {
    $f = acldFixture();
    $malformed = AclShapeCorpus::malformed();

    foreach ($f['principals'] as $label => [$user, $principal]) {
        $scope = RecordReadScope::resolve($user, $f['app'], $principal);

        if ($scope->kind === RecordReadScope::FULL) {
            continue;
        }

        $admitted = acldPage($f, $scope, 'asc', 1000)['items'];

        foreach ($f['labels'] as $id => [$shape, $byAnn]) {
            if (! in_array($shape, $malformed, true) || $byAnn) {
                continue;
            }

            $record = Record::query()->findOrFail($id);

            expect(in_array($id, $admitted, true))->toBeFalse("{$label}: SQL admits malformed shape {$shape}")
                ->and($scope->allows($record))->toBeFalse("{$label}: the model admits malformed shape {$shape}");
        }
    }
})->group('security', 'db-differential');

it('grants roles strictly: true and numbers never match, "7" only as the string "7" (D2)', function (): void {
    $f = acldFixture();

    foreach (AclShapeCorpus::roleGrants() as $slug => $granting) {
        $label = "dashboard member \"{$slug}\"";
        [$user] = $f['principals'][$label];
        $scope = RecordReadScope::resolve($user, $f['app'], null);
        $admitted = acldPage($f, $scope, 'asc', 1000)['items'];

        $roleShapes = collect($f['labels'])
            ->filter(fn (array $entry): bool => str_starts_with($entry[0], 'roles ') && ! $entry[1]);

        $sql = $roleShapes->filter(fn (array $entry, int $id): bool => in_array($id, $admitted, true))
            ->map(fn (array $entry): string => $entry[0])->sort()->values()->all();

        $model = $roleShapes->filter(fn (array $entry, int $id): bool => $scope->allows(Record::query()->findOrFail($id)))
            ->map(fn (array $entry): string => $entry[0])->sort()->values()->all();

        $expected = collect($granting)->sort()->values()->all();

        expect($sql)->toBe($expected, "{$label} SQL")
            ->and($model)->toBe($expected, "{$label} model");
    }
})->group('security', 'db-differential');

it('keeps write and delete role grants as strict as read (D2)', function (): void {
    $f = acldFixture();
    $app = $f['app'];
    $seven = $f['principals']['dashboard member "7"'][0];
    $member = $f['principals']['dashboard member "member"'][0];

    $write = fn (mixed $roles): Record => new Record(['acl' => ['write' => ['roles' => $roles]]]);

    expect($write([true])->canUserWrite($member, $app))->toBeFalse()
        ->and($write(['member'])->canUserWrite($member, $app))->toBeTrue()
        ->and($write([7])->canUserWrite($seven, $app))->toBeFalse()
        ->and($write([7.0])->canUserWrite($seven, $app))->toBeFalse()
        ->and($write(['07'])->canUserWrite($seven, $app))->toBeFalse()
        ->and($write(['7'])->canUserWrite($seven, $app))->toBeTrue()
        // F-4: a scalar where the list belongs used to raise a TypeError (500).
        ->and($write('member')->canUserWrite($member, $app))->toBeFalse()
        ->and($write(true)->canUserWrite($member, $app))->toBeFalse()
        ->and((new Record(['acl' => ['write' => 'x']]))->canUserWrite($member, $app))->toBeFalse()
        ->and((new Record(['acl' => ['read' => 'x']]))->canUserRead($member, $app))->toBeFalse();
})->group('security', 'db-differential');
