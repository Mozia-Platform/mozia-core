<?php

use App\Enums\AppKeyType;
use App\Models\User;
use App\Support\Database\Dialect\HiddenFieldSubject;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
use Illuminate\Support\Facades\DB;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Plugins\Search\SearchService;
use Tests\Support\Differential\SearchOracle;

/**
 * DB-7 -- search membership in SQL equals the D1 reference, on whichever engine runs this.
 *
 * Every engine is held to one PHP oracle (SearchOracle), applied to each record AS READ
 * BACK FROM THE ENGINE UNDER TEST, and to the record read ACL (RecordReadScope::allows).
 * Equality with that one oracle on every engine is what makes the engines agree.
 *
 * Corpus: data shapes (nested strings, lists, numbers, booleans, nulls, dotted and numeric
 * keys, non-object data, punctuation inside strings) x ACL shapes (nothing hidden; hidden
 * by app-user id, legacy `users`, list index, dotted name, integer name, role, dashboard
 * id; public-key level 3; poisoned typed and role entries; scalar maps; a JSON null map;
 * unreadable records) x terms (key and value substrings, nested key names, numbers,
 * booleans, `%`, `_`, `!`, JSON punctuation) x subjects (master and secret keys, a public
 * key, two app users, a dashboard member, a super admin).
 */
function sdiffFixture(): array
{
    config(['mozia.rate_limit.sdk_requests_per_minute' => 100_000]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'search_shapes',
        'app_user_permissions' => ['read' => true],
        'public_key_permissions' => ['read' => true],
    ]);

    // A small id: the list-index ACL below is a list as long as it (Tests\Support\SmallAppUserId).
    $ann = \Tests\Support\SmallAppUserId::create($app);
    $bob = AppUser::factory()->create(['app_id' => $app->id]);
    $member = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'member']);
    $super = User::factory()->create(['is_super_admin' => true]);

    $a = $ann->id;
    $m = $member->id;
    $indexed = array_fill(0, $a + 1, null);
    $indexed[$a] = ['salary'];

    $data = [
        'plain' => '{"title":"Alpha Beta","count":42,"flag":true,"none":null}',
        'nested' => '{"nested":{"deep":{"word":"gamma"}},"list":["delta",["epsilon"],{"k":"zeta"}]}',
        'specials' => '{"Gamma_key":"x","percent":"50% off","under":"snake_case","bang":"wow!"}',
        'profile' => '{"profile":{"ssn":"secret-ssn","city":"rome"},"title":"dotted"}',
        'payslip' => '{"salary":"pay-123","title":"payslip"}',
        'numeric key' => '{"7":"seven-value","title":"numkey"}',
        'dotted key' => '{"a.b":"dotted-literal","a":{"b":"nested-b"}}',
        'punctuation' => '{"text":"He said \"hi\", {ok}"}',
        'numbers' => '{"num":100,"float":1.5,"big":12345678901234567890}',
        'accents' => '{"Ünïcödé":"Ünïcödé Wert","empty":""}',
        'empty object' => '{}',
        'string data' => '"gamma alpha"',
        'list data' => '["alpha","beta"]',
    ];

    $acls = [
        'none' => null,
        'no hidden' => ['write' => ['app_users' => [$a]]],
        'salary from ann' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $a => ['salary']]]]],
        'title from ann, legacy' => ['field_access' => ['hidden_fields' => ['users' => [(string) $a => ['title']]]]],
        'salary from ann, list index' => ['field_access' => ['hidden_fields' => ['app_users' => $indexed]]],
        'profile.ssn from ann' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $a => ['profile.ssn']]]]],
        'a.b from ann' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $a => ['a.b']]]]],
        'integer name from ann' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $a => [7]]]]],
        'poisoned for ann' => ['field_access' => ['hidden_fields' => ['app_users' => [(string) $a => [1.5]]]]],
        'title from member role' => ['field_access' => ['hidden_fields' => ['roles' => ['member' => ['title']]]]],
        'poisoned member role' => ['field_access' => ['hidden_fields' => ['roles' => ['member' => [true]]]]],
        'nested from member id' => ['field_access' => ['hidden_fields' => ['dashboard_users' => [(string) $m => ['nested']]]]],
        'list for viewers (public keys)' => ['field_access' => ['hidden_fields' => ['roles' => ['viewer' => ['list', 'text']]]]],
        'scalar map' => ['field_access' => ['hidden_fields' => 'x']],
        'null map' => ['field_access' => ['hidden_fields' => null]],
        'unreadable but public-only' => ['read' => ['app_users' => [$bob->id]]],
    ];

    $n = 0;
    foreach ($data as $dataLabel => $json) {
        foreach ($acls as $aclLabel => $acl) {
            DB::table('records')->insert([
                'app_id' => $app->id,
                'collection_id' => $collection->id,
                'data' => $json,
                'acl' => $acl === null ? null : json_encode($acl),
                'created_at' => now()->subSeconds(++$n),
                'updated_at' => now(),
            ]);
        }
    }

    $subjects = [
        'master key' => [new PrincipalDTO(type: 'key', appId: $app->id, isMasterKey: true), null],
        'secret key' => [new PrincipalDTO(type: 'key', appId: $app->id, appKey: AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $app->id])), null],
        'public key' => [new PrincipalDTO(type: 'key', appId: $app->id), HiddenFieldSubject::publicKey()],
        'app user ann' => [new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $a), HiddenFieldSubject::appUser($a)],
        'app user bob' => [new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $bob->id), HiddenFieldSubject::appUser($bob->id)],
        'dashboard member' => [new PrincipalDTO(type: 'dashboard_user', appId: $app->id, dashboardUserId: $m), HiddenFieldSubject::dashboardUser($m, 'member')],
        'super admin' => [new PrincipalDTO(type: 'dashboard_user', appId: $app->id, dashboardUserId: $super->id), null],
    ];

    return compact('app', 'collection', 'subjects');
}

/**
 * F1 instrumentation (MySQL 8.4 run: the Pest process was OOM-killed at about 4 GiB in
 * this file). One STDERR line per subject/term batch, and a test failure instead of a kill
 * once the process holds more than SDIFF_MEMORY_LIMIT bytes.
 */
const SDIFF_MEMORY_LIMIT = 1_610_612_736; // 1.5 GiB

function sdiffCheckpoint(string $test, string $batch, int $rows, float $started): void
{
    $memory = memory_get_usage(true);
    $line = sprintf(
        '[sdiff] %s | %s | engine=%s | memory=%d (peak %d) | rows=%d | elapsed=%.3fs',
        $test,
        $batch,
        DB::connection()->getDriverName(),
        $memory,
        memory_get_peak_usage(true),
        $rows,
        microtime(true) - $started,
    );

    fwrite(STDERR, $line.PHP_EOL);

    expect($memory)->toBeLessThanOrEqual(SDIFF_MEMORY_LIMIT, 'memory limit passed: '.$line);
}

/** @return array<int, string> */
function sdiffTerms(): array
{
    return [
        'alpha', 'GAMMA', 'gamma_k', 'pay-123', 'secret-ssn', 'rome', 'title', 'salary', 'seven',
        'nested-b', 'dotted', 'a.b', 'zeta', 'epsilon', 'deep', 'word', 'k',
        '42', '100', '1.5', 'true', 'null',
        '50%', '%', '_', '!', 'wow!', '!!',
        '", "', '{', '":"', 'hi', 'ünïcödé', 'WERT',
    ];
}

/**
 * The oracle's ids for one subject and term, newest first (the search order).
 *
 * @return array<int, int>
 */
function sdiffExpected(array $f, PrincipalDTO $principal, ?HiddenFieldSubject $subject, string $term): array
{
    $scope = RecordReadScope::resolve(null, $f['app'], $principal);

    return Record::query()->where('collection_id', $f['collection']->id)
        ->orderByDesc('created_at')->orderByDesc('id')->get()
        ->filter(fn (Record $record): bool => $scope->allows($record)
            && SearchOracle::matches($record->getRawOriginal('data'), $record->getRawOriginal('acl'), $subject, $term))
        ->pluck('id')->values()->all();
}

it('matches in SQL exactly what the D1 reference matches, for every subject and term', function (): void {
    $f = sdiffFixture();
    $service = app(SearchService::class);

    sdiffCheckpoint('matches', 'fixture', Record::query()->where('collection_id', $f['collection']->id)->count(), microtime(true));

    foreach ($f['subjects'] as $label => [$principal, $subject]) {
        foreach (sdiffTerms() as $term) {
            $started = microtime(true);
            $expected = sdiffExpected($f, $principal, $subject, $term);
            sdiffCheckpoint('matches', "{$label} [{$term}] oracle", count($expected), $started);

            $started = microtime(true);
            $result = $service->search($f['app'], $term, limit: 1000, principal: $principal);
            sdiffCheckpoint('matches', "{$label} [{$term}] search", $result['items']->count(), $started);

            expect($result['items']->pluck('id')->all())->toBe($expected, "{$label}, term [{$term}]")
                ->and($result['total'])->toBe(count($expected), "{$label}, term [{$term}] total");
        }
    }
})->group('security', 'db-differential');

it('pages over the same set the total counts', function (): void {
    $f = sdiffFixture();
    $service = app(SearchService::class);

    foreach (['app user ann', 'public key', 'dashboard member'] as $label) {
        [$principal, $subject] = $f['subjects'][$label];

        foreach (['alpha', 'title', 'a'] as $term) {
            $expected = sdiffExpected($f, $principal, $subject, $term);
            $walked = [];

            for ($skip = 0; $skip <= count($expected); $skip += 3) {
                $started = microtime(true);
                $page = $service->search($f['app'], $term, limit: 3, skip: $skip, principal: $principal);
                sdiffCheckpoint('pages', "{$label} [{$term}] skip {$skip}", $page['items']->count(), $started);

                expect($page['total'])->toBe(count($expected), "{$label} [{$term}] total at skip {$skip}");
                $walked = array_merge($walked, $page['items']->pluck('id')->all());
            }

            expect($walked)->toBe($expected, "{$label} [{$term}] page union");
        }
    }
})->group('security', 'db-differential');

it('no longer matches numbers, booleans, nested key names or JSON punctuation (PGC-1)', function (): void {
    $f = sdiffFixture();
    $master = $f['subjects']['master key'][0];
    $service = app(SearchService::class);

    // Up to 1.1 PostgreSQL matched each of these against data::text. Only a string that
    // holds the characters still matches: the punctuation record's text has `"hi", {ok}`.
    $punctuation = Record::query()->where('collection_id', $f['collection']->id)->get()
        ->filter(fn (Record $r): bool => ($r->data['text'] ?? null) === 'He said "hi", {ok}')
        ->pluck('id')->sortDesc()->values()->all();

    foreach (['42', '100', '1.5', 'true', 'null', 'deep', 'word', '":"'] as $term) {
        expect($service->search($f['app'], $term, limit: 1000, principal: $master)['total'])->toBe(0, "term [{$term}]");
    }

    expect($service->search($f['app'], '{', limit: 1000, principal: $master)['items']->pluck('id')->sortDesc()->values()->all())
        ->toBe($punctuation);
})->group('security', 'db-differential');
