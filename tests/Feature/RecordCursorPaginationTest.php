<?php

use App\Enums\AppKeyType;
use App\Models\User;
use Illuminate\Support\Carbon;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppKey;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * REL-04 -- stable ordering and cursors that walk both ways (#13, #14).
 *
 *   #13  The default listing ordered by created_at alone. created_at has one-second
 *        precision, so records written in the same second came back in whatever order
 *        the engine chose, while the cursor comparator assumed (created_at, id). A walk
 *        could skip or repeat records sharing a second.
 *   #14  The first page carried no next_cursor, so a client could not start a keyset walk
 *        without forging a token.
 *   prev The `before` direction flipped the comparison but kept the forward ORDER BY and
 *        took the first rows, so "the page before page 3" was page 1, and prev_cursor was
 *        set even when nothing came before.
 *
 * The fixture has three created_at seconds shared by twelve records, repeated and missing
 * values of n, and readable records interleaved with unreadable ones, so every tie and
 * every ACL gap falls inside some page window.
 */
function rcp(): array
{
    config(['mozia.rate_limit.sdk_requests_per_minute' => 100_000]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['create' => true, 'read' => true, 'update' => true, 'delete' => true],
    ]);

    $ann = AppUser::factory()->create(['app_id' => $app->id, 'name' => 'Ann']);

    $t0 = Carbon::parse('2026-01-01 10:00:00');
    $open = null;
    $public = ['read' => ['public' => true]];
    $annOnly = ['read' => ['app_users' => [$ann->id]]];
    $hidden = ['read' => ['public' => false]];

    // [second, n (null = missing), acl]
    $layout = [
        [0, 3, $open], [0, 1, $hidden], [0, 3, $annOnly], [0, null, $public],
        [1, 2, $hidden], [1, 1, $open], [1, 3, $public], [1, null, $hidden],
        [2, 2, $annOnly], [2, 5, $open], [2, 1, $public], [2, null, $open],
    ];

    $records = [];
    foreach ($layout as $i => [$second, $n, $acl]) {
        $data = ['k' => $i];
        if ($n !== null) {
            $data['n'] = $n;
        }

        $record = Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => $data,
            'acl' => $acl,
        ]);
        Record::query()->whereKey($record->id)->update(['created_at' => $t0->copy()->addSeconds($second), 'updated_at' => $t0]);
        $records[$i] = $record->fresh();
    }

    return compact('app', 'collection', 'owner', 'ann', 'records');
}

function rcpSession(App $app, AppUser $user): array
{
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $user->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    return ['X-Mozia-Session-Token' => $raw];
}

/** @return array<string, array{0: array<string, string>, 1: callable(Record): bool}> */
function rcpPrincipals(array $f): array
{
    $unrestricted = fn (Record $r) => empty($r->acl) || ! isset($r->acl['read']);

    return [
        'master key' => [['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::MasterKey)->create(['app_id' => $f['app']->id])->rawKey], fn () => true],
        'app user ann' => [rcpSession($f['app'], $f['ann']), fn (Record $r) => $unrestricted($r)
            || ($r->acl['read']['public'] ?? null) === true
            || in_array($f['ann']->id, $r->acl['read']['app_users'] ?? [], true)],
        'read-only secret key' => [['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::Read)->create(['app_id' => $f['app']->id])->rawKey], $unrestricted],
        'secret rest key' => [['X-Mozia-App-Key' => AppKey::factory()->ofType(AppKeyType::RestApiKey)->create(['app_id' => $f['app']->id])->rawKey], fn () => true],
    ];
}

function rcpGet($test, array $headers, App $app, Collection $collection, string $query): array
{
    $test->flushHeaders();
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    return $test->withHeaders($headers)
        ->getJson("/api/apps/{$app->id}/collections/{$collection->id}/records?{$query}")
        ->assertOk()
        ->json();
}

/**
 * The documented order, computed in PHP: the primary key with missing values last in both
 * directions, then the id in the primary direction. The default is -createdAt.
 *
 * @param  array<int, Record>  $records
 * @return array<int, int> record ids
 */
function rcpExpected(array $records, string $order): array
{
    $field = ltrim($order === '' ? '-createdAt' : $order, '-');
    $desc = $order === '' || str_starts_with($order, '-');

    usort($records, function (Record $a, Record $b) use ($field, $desc): int {
        $va = $field === 'createdAt' ? $a->created_at->timestamp : ($a->data[$field] ?? null);
        $vb = $field === 'createdAt' ? $b->created_at->timestamp : ($b->data[$field] ?? null);

        if (($va === null) !== ($vb === null)) {
            return $va === null ? 1 : -1;
        }

        $cmp = ($va <=> $vb) ?: ($a->id <=> $b->id);

        return $desc ? -$cmp : $cmp;
    });

    return array_map(fn (Record $r) => $r->id, $records);
}

/** @return array{id: int, field: string, value: mixed}|null */
function rcpToken(?string $cursor): ?array
{
    return $cursor === null ? null : json_decode(base64_decode($cursor, true) ?: 'null', true);
}

/*
|--------------------------------------------------------------------------
| Forward and backward walks: every principal, order, direction and limit
|--------------------------------------------------------------------------
*/

it('walks forward from the first page and back again without gaps, repeats or foreign cursors', function (): void {
    $f = rcp();

    foreach (rcpPrincipals($f) as $label => [$headers, $readable]) {
        $authorized = array_values(array_filter($f['records'], $readable));
        $authorizedIds = array_map(fn (Record $r) => $r->id, $authorized);

        foreach (['', '-createdAt', 'createdAt', 'n', '-n'] as $order) {
            $expected = rcpExpected($authorized, $order);

            foreach ([1, 2, 3, 5, 50] as $limit) {
                $ctx = "{$label}, order '{$order}', limit {$limit}";
                $base = ($order === '' ? '' : "order={$order}&")."limit={$limit}";

                // Forward, starting from a request that carries no cursor at all.
                $pages = [];
                $body = rcpGet($this, $headers, $f['app'], $f['collection'], $base);
                expect($body['meta'])->toHaveKey('next_cursor')
                    ->and($body['meta'])->toHaveKey('prev_cursor')
                    ->and($body['meta']['prev_cursor'])->toBeNull("{$ctx}: first page prev_cursor");

                for ($guard = 0; ; $guard++) {
                    expect($guard)->toBeLessThan(20, "{$ctx}: forward walk does not terminate");
                    $pages[] = ['ids' => collect($body['data'])->pluck('id')->all(), 'meta' => $body['meta']];
                    expect($body['meta']['total'])->toBe(count($expected), "{$ctx}: total");

                    foreach (['next_cursor', 'prev_cursor'] as $key) {
                        $token = rcpToken($body['meta'][$key] ?? null);
                        if ($token !== null) {
                            expect(in_array($token['id'], $authorizedIds, true))->toBeTrue("{$ctx}: {$key} names an unauthorized record");
                        }
                    }

                    if (($body['meta']['next_cursor'] ?? null) === null) {
                        break;
                    }

                    $body = rcpGet($this, $headers, $f['app'], $f['collection'], "{$base}&cursor=".urlencode($body['meta']['next_cursor']));
                }

                $walked = array_merge(...array_column($pages, 'ids'));
                expect($walked)->toBe($expected, "{$ctx}: forward walk");

                foreach ($pages as $i => $page) {
                    $size = $i < count($pages) - 1 ? $limit : (count($expected) - $i * $limit);
                    expect(count($page['ids']))->toBe(max(0, $size), "{$ctx}: page {$i} size");
                }

                // Backward from the last page, following prev_cursor with cursorDirection=before.
                $back = [];
                $prev = $pages[count($pages) - 1]['meta']['prev_cursor'] ?? null;

                for ($guard = 0; $prev !== null; $guard++) {
                    expect($guard)->toBeLessThan(20, "{$ctx}: backward walk does not terminate");
                    $body = rcpGet($this, $headers, $f['app'], $f['collection'], "{$base}&cursorDirection=before&cursor=".urlencode($prev));
                    $back[] = collect($body['data'])->pluck('id')->all();
                    expect($body['meta']['next_cursor'] ?? null)->not->toBeNull("{$ctx}: a page reached backwards has a next page");
                    $prev = $body['meta']['prev_cursor'] ?? null;
                }

                expect(array_reverse($back))->toBe(array_slice(array_column($pages, 'ids'), 0, count($pages) - 1), "{$ctx}: backward walk");
            }
        }
    }
})->group('pagination');

it('returns the page immediately before a cursor, and no prev_cursor at the start', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['master key'];
    $expected = rcpExpected($f['records'], 'n');
    $byId = collect($f['records'])->keyBy('id');

    // A token for the first record of page 3 (limit 2), built by hand so this test does not
    // depend on the first page handing one out.
    $third = $byId[$expected[4]];
    $cursor = base64_encode(json_encode(['id' => $third->id, 'field' => 'n', 'value' => $third->data['n'] ?? null]));

    $page2 = rcpGet($this, $headers, $f['app'], $f['collection'], 'order=n&limit=2&cursorDirection=before&cursor='.urlencode($cursor));
    expect(collect($page2['data'])->pluck('id')->all())->toBe(array_slice($expected, 2, 2))
        ->and($page2['meta']['prev_cursor'])->not->toBeNull();

    $page1 = rcpGet($this, $headers, $f['app'], $f['collection'], 'order=n&limit=2&cursorDirection=before&cursor='.urlencode($page2['meta']['prev_cursor']));
    expect(collect($page1['data'])->pluck('id')->all())->toBe(array_slice($expected, 0, 2))
        ->and($page1['meta']['prev_cursor'])->toBeNull()
        ->and($page1['meta']['next_cursor'])->not->toBeNull();
})->group('pagination');

it('returns the same first page through the cursor path as through offset paging', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['app user ann'];

    foreach (['', 'n', '-n', 'createdAt'] as $order) {
        $base = ($order === '' ? '' : "order={$order}&").'limit=3';

        $first = rcpGet($this, $headers, $f['app'], $f['collection'], $base);
        $second = rcpGet($this, $headers, $f['app'], $f['collection'], "{$base}&skip=3");

        expect($first['meta']['next_cursor'])->not->toBeNull($order)
            ->and($second['meta'])->not->toHaveKey('next_cursor')
            ->and($second['meta'])->not->toHaveKey('prev_cursor');

        $viaCursor = rcpGet($this, $headers, $f['app'], $f['collection'], "{$base}&cursor=".urlencode($first['meta']['next_cursor']));
        expect(collect($viaCursor['data'])->pluck('id')->all())->toBe(collect($second['data'])->pluck('id')->all(), $order);
    }
})->group('pagination');

it('orders same-second records by id on the default listing', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['master key'];

    $body = rcpGet($this, $headers, $f['app'], $f['collection'], 'limit=50');

    expect(collect($body['data'])->pluck('id')->all())->toBe(rcpExpected($f['records'], ''));
})->group('pagination');

it('answers an empty collection and a single short page with null cursors', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['master key'];
    $empty = Collection::factory()->create(['app_id' => $f['app']->id, 'name' => 'empty']);

    $body = rcpGet($this, $headers, $f['app'], $empty, 'limit=2');
    expect($body['data'])->toBe([])
        ->and($body['meta']['total'])->toBe(0)
        ->and($body['meta'])->toHaveKey('next_cursor')
        ->and($body['meta']['next_cursor'])->toBeNull()
        ->and($body['meta']['prev_cursor'])->toBeNull();

    $body = rcpGet($this, $headers, $f['app'], $f['collection'], 'limit=50');
    expect($body['data'])->toHaveCount(12)
        ->and($body['meta']['next_cursor'])->toBeNull()
        ->and($body['meta']['prev_cursor'])->toBeNull();
})->group('pagination');

it('omits meta.total on a first page that asked for no total', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['master key'];

    foreach (['limit=2&includeTotal=false', 'limit=2&includeTotal=false&cursor='.urlencode(base64_encode(json_encode(['id' => 0, 'field' => 'n', 'value' => 0]))).'&order=n'] as $query) {
        $body = rcpGet($this, $headers, $f['app'], $f['collection'], $query);
        expect($body['meta'])->not->toHaveKey('total', $query)
            ->and($body['meta']['next_cursor'])->not->toBeNull($query);
    }
})->group('pagination');

/*
|--------------------------------------------------------------------------
| ACL changes between page requests
|--------------------------------------------------------------------------
*/

it('continues past a cursor whose record the caller lost between pages', function (): void {
    $f = rcp();
    [$headers, $readable] = rcpPrincipals($f)['app user ann'];
    $expected = rcpExpected(array_values(array_filter($f['records'], $readable)), 'n');

    $page1 = rcpGet($this, $headers, $f['app'], $f['collection'], 'order=n&limit=3');
    expect(collect($page1['data'])->pluck('id')->all())->toBe(array_slice($expected, 0, 3));

    // The record the cursor names, and the first record of the next page, both become
    // unreadable before page 2 is requested.
    $lost = [$expected[2], $expected[3]];
    Record::query()->whereKey($lost)->get()->each->update(['acl' => ['read' => ['public' => false]]]);

    $page2 = rcpGet($this, $headers, $f['app'], $f['collection'], 'order=n&limit=3&cursor='.urlencode($page1['meta']['next_cursor']));

    expect(collect($page2['data'])->pluck('id')->all())->toBe(array_slice($expected, 4, 3))
        ->and($page2['meta']['total'])->toBe(count($expected) - 2);

    foreach (['next_cursor', 'prev_cursor'] as $key) {
        $token = rcpToken($page2['meta'][$key] ?? null);
        expect($token === null || ! in_array($token['id'], $lost, true))->toBeTrue($key);
    }
})->group('pagination', 'security');

/*
|--------------------------------------------------------------------------
| Cursor misuse
|--------------------------------------------------------------------------
*/

it('treats a cursor from another application as a position only', function (): void {
    $a = rcp();
    $b = rcp();
    [$headers, $readable] = rcpPrincipals($a)['app user ann'];
    [$bHeaders] = rcpPrincipals($b)['master key'];

    $bPage = rcpGet($this, $bHeaders, $b['app'], $b['collection'], 'order=n&limit=2');
    $foreign = $bPage['meta']['next_cursor'];
    $bIds = collect($b['records'])->pluck('id')->all();

    $body = rcpGet($this, $headers, $a['app'], $a['collection'], 'order=n&limit=50&cursor='.urlencode($foreign));
    $ids = collect($body['data'])->pluck('id')->all();
    $authorized = collect($a['records'])->filter($readable)->pluck('id')->all();

    expect(array_intersect($ids, $bIds))->toBe([])
        ->and(array_diff($ids, $authorized))->toBe([]);
})->group('pagination', 'security');

it('refuses malformed and mismatched cursors with a 422 and no rows', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['app user ann'];
    $token = fn (array $payload) => base64_encode(json_encode($payload));

    $cases = [
        'not base64' => ['order=n', '%%%not-base64'],
        'not json' => ['order=n', base64_encode('not json')],
        'no id' => ['order=n', $token(['field' => 'n', 'value' => 1])],
        'array value' => ['order=n', $token(['id' => 1, 'field' => 'n', 'value' => [1, 2]])],
        'object value' => ['order=n', $token(['id' => 1, 'field' => 'n', 'value' => ['a' => 1]])],
        'array id' => ['order=n', $token(['id' => [1], 'field' => 'n', 'value' => 1])],
        'other field' => ['order=n', $token(['id' => 1, 'field' => 'k', 'value' => 1])],
        'unparseable time' => ['', $token(['id' => 1, 'field' => 'created_at', 'value' => 'not a time'])],
        'array time' => ['', $token(['id' => 1, 'field' => 'created_at', 'value' => ['x']])],
        'legacy unparseable time' => ['', $token(['id' => 1, 'created_at' => 'not a time'])],
    ];

    foreach ($cases as $label => [$order, $cursor]) {
        $query = ($order === '' ? '' : "{$order}&").'limit=50&cursor='.urlencode($cursor);
        // REL-04C: refused, not ignored -- no 500, no page one, and no rows at all.
        $this->flushHeaders();
        $response = $this->withHeaders($headers)
            ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?{$query}");

        expect($response->status())->toBe(422, $label)
            ->and($response->json('code'))->toBe('VALIDATION_ERROR', $label)
            ->and($response->json())->not->toHaveKey('data');
    }
})->group('pagination', 'security');

it('refuses a cursor walk ordered by a field hidden from the caller', function (): void {
    $f = rcp();
    [$headers] = rcpPrincipals($f)['app user ann'];

    Record::query()->whereKey($f['records'][0]->id)->first()->update(['acl' => [
        'field_access' => ['hidden_fields' => ['app_users' => [(string) $f['ann']->id => ['n']]]],
    ]]);

    $cursor = base64_encode(json_encode(['id' => 0, 'field' => 'n', 'value' => 0]));

    $this->withHeaders($headers)
        ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?order=n&limit=2&cursor=".urlencode($cursor))
        ->assertStatus(422);

    $this->withHeaders($headers)
        ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?order=n&limit=2")
        ->assertStatus(422);
})->group('pagination', 'security');
