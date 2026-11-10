<?php

use App\Models\User;
use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * REL-09B -- `$regex` cannot hold a database backend.
 *
 * REL-09 measured, on PostgreSQL 18, `^(.*)(.*)(.*)\3\2\1$` against ONE 401-character value
 * at 9.8 s, and past a 20 s timeout at 1,601 characters. A public app key was enough to
 * send it, the only check was that PCRE could compile it, and nothing bounded the
 * statement. Three layers now:
 *
 *   Validation  a pattern longer than mozia.query.regex.max_length, or one with a
 *               backreference (the construct behind the polynomial blow-up; PostgreSQL's
 *               engine is otherwise automaton-based), is refused with 422 under
 *               `errors.where` before any SQL runs.
 *   Execution   a read that carries a `$regex` runs under a transaction-scoped
 *               statement_timeout, so cost from a large stored value is bounded too, and
 *               the setting cannot outlive the read.
 *   Errors      a timeout, or a pattern PCRE accepts and PostgreSQL rejects (2201B), is a
 *               422 under `errors.where` -- not a 500, and never the SQL.
 *
 * Length alone is not ReDoS protection: the 22-byte pattern above is the proof. The time
 * limit is what bounds the work.
 */
function rrs(): array
{
    config(['mozia.rate_limit.sdk_requests_per_minute' => 100_000]);

    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $app->users()->attach($owner->id, ['role' => 'admin']);

    $collection = Collection::factory()->create([
        'app_id' => $app->id,
        'name' => 'notes',
        'app_user_permissions' => ['read' => true],
    ]);

    $ann = AppUser::factory()->create(['app_id' => $app->id]);
    $raw = 'mz_session_'.bin2hex(random_bytes(16));
    AppSession::factory()->create([
        'app_id' => $app->id,
        'app_user_id' => $ann->id,
        'token_hash' => AppSession::hashToken($raw),
        'expires_at' => now()->addDay(),
    ]);

    foreach (['John Smith', 'Johnny', 'Mary', 'path\\1'] as $title) {
        Record::factory()->create([
            'app_id' => $app->id,
            'collection_id' => $collection->id,
            'data' => ['title' => $title],
            'acl' => ['read' => ['public' => true]],
        ]);
    }

    return ['app' => $app, 'collection' => $collection, 'owner' => $owner, 'session' => ['X-Mozia-Session-Token' => $raw]];
}

function rrsGet($test, array $f, mixed $pattern, string $field = 'title')
{
    $test->flushHeaders();
    app('auth')->forgetGuards();
    app()->forgetScopedInstances();

    $where = urlencode(json_encode([$field => ['$regex' => $pattern]]));

    return $test->withHeaders($f['session'])
        ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?where={$where}&order=title");
}

function rrsTitles($response): array
{
    return collect($response->json('data'))->pluck('data.title')->all();
}

function rrsStatementTimeout(): string
{
    return (string) DB::selectOne("select current_setting('statement_timeout') as v")->v;
}

// --- validation ---------------------------------------------------------------------------

it('keeps answering ordinary patterns', function (string $pattern, array $expected): void {
    $f = rrs();

    // Which records match, not the order they come back in. `order=title` follows the
    // database collation (QUERY_SEMANTICS_CONTRACT C5.3 is not implemented): glibc
    // en_US.utf8 on PostgreSQL 16 sorts "Johnny" before "John Smith", byte order does not.
    expect(rrsTitles(rrsGet($this, $f, $pattern)->assertOk()))->toEqualCanonicalizing($expected);
})->with([
    'anchored prefix' => ['^John', ['John Smith', 'Johnny']],
    'class and anchors' => ['^Jo[h]n(ny)?$', ['Johnny']],
    'POSIX class' => ['^[[:alpha:]]+$', ['Johnny', 'Mary']],
    'alternation' => ['^(Mary|Johnny)$', ['Johnny', 'Mary']],
    // An escaped backslash followed by a digit is a literal "\" then "1", not a backreference.
    'escaped backslash then digit' => ['h\\\\1$', ['path\\1']],
]);

it('refuses a backreference before any SQL runs', function (string $pattern): void {
    $f = rrs();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (str_contains($query->sql, '~')) {
            $statements[] = $query->sql;
        }
    });

    $response = rrsGet($this, $f, $pattern)->assertStatus(422);

    expect($response->json('code'))->toBe('VALIDATION_ERROR')
        ->and($response->json('errors.where.0'))->toContain('backreference')
        ->and($statements)->toBe([]);
})->with([
    'the REL-09 pattern' => ['^(.*)(.*)(.*)\\3\\2\\1$'],
    'single group' => ['(a+)\\1'],
]);

it('refuses a backreference nested in $or and $and', function (): void {
    $f = rrs();

    foreach (['$or', '$and'] as $logic) {
        $this->flushHeaders();
        app('auth')->forgetGuards();
        $where = urlencode(json_encode([$logic => [['title' => 'Mary'], ['title' => ['$regex' => '(.)\\1']]]]));
        $this->withHeaders($f['session'])
            ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?where={$where}")
            ->assertStatus(422)
            ->assertJsonPath('code', 'VALIDATION_ERROR');
    }
});

it('refuses a pattern longer than the configured maximum', function (): void {
    $f = rrs();
    config(['mozia.query.regex.max_length' => 64]);

    rrsGet($this, $f, str_repeat('a', 64))->assertOk();

    $response = rrsGet($this, $f, str_repeat('a', 65))->assertStatus(422);
    expect($response->json('errors.where.0'))->toContain('64 characters');
});

it('answers 422, not 500, for a pattern PCRE accepts and PostgreSQL rejects', function (string $pattern): void {
    $f = rrs();

    $response = rrsGet($this, $f, $pattern)->assertStatus(422);
    $body = $response->getContent();

    expect($response->json('errors.where.0'))->toBe('Invalid regex pattern for title.')
        ->and($body)->not->toContain('SQLSTATE')
        ->and($body)->not->toContain('select')
        ->and($body)->not->toContain('quantifier');
})->with([
    'named group' => ['(?<n>a)'],
    'possessive quantifier' => ['a++'],
    'repetition count over 255' => ['a{1,1000}'],
]);

it('refuses a non-string pattern', function (): void {
    rrsGet($this, rrs(), ['$ne' => 1])->assertStatus(422);
});

it('refuses a backreference in a realtime subscription filter', function (): void {
    enableRealtimeTransport();
    $f = rrs();

    $this->actingAs($f['owner'], 'sanctum')
        ->postJson("/api/apps/{$f['app']->id}/realtime/subscribe", [
            'collection' => 'notes',
            'where' => ['title' => ['$regex' => '^(.*)\\1$']],
        ])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_ERROR');
});

// --- execution bound ---------------------------------------------------------------------

it('stops an expensive regex at the time limit and says so, without the SQL', function (): void {
    $f = rrs();
    config(['mozia.query.regex.timeout_ms' => 250]);
    Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'data' => ['title' => str_repeat('a', 1600).'b'],
        'acl' => ['read' => ['public' => true]],
    ]);

    // Validation refuses this pattern over HTTP. Built directly, it stands for any input
    // whose cost the validator cannot see -- it took 4.4 s on PostgreSQL 18 (REL-09).
    $query = new QueryDTO(conditions: [['field' => 'title', 'operator' => Operators::Regex, 'value' => '^(.*)(.*)\2\1$']]);
    $before = rrsStatementTimeout();
    $started = microtime(true);

    try {
        app(RecordQueryBuilder::class)->execute($f['collection'], $query);
        $this->fail('the query was expected to time out');
    } catch (ValidationException $e) {
        expect($e->errors()['where'][0])->toContain('time limit')
            ->and($e->errors()['where'][0])->not->toContain('SQLSTATE');
    }

    expect(microtime(true) - $started)->toBeLessThan(2.0)
        // The limit is scoped to the read: the session is back where it was, and usable.
        ->and(rrsStatementTimeout())->toBe($before)
        ->and(Record::query()->where('collection_id', $f['collection']->id)->count())->toBe(5);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'statement_timeout is PostgreSQL-only');

it('applies the limit to the regex read only, and restores the session setting', function (): void {
    $f = rrs();
    config(['mozia.query.regex.timeout_ms' => 1500]);
    $before = rrsStatementTimeout();
    $seen = [];
    DB::listen(function ($query) use (&$seen): void {
        if (str_contains($query->sql, 'set_config')) {
            $seen[] = $query->bindings;
        }
    });

    rrsGet($this, $f, '^John')->assertOk();
    $afterRegex = rrsStatementTimeout();
    $withRegex = count($seen);

    $this->flushHeaders();
    app('auth')->forgetGuards();
    $this->withHeaders($f['session'])
        ->getJson("/api/apps/{$f['app']->id}/collections/{$f['collection']->id}/records?where=".urlencode(json_encode(['title' => 'Mary'])))
        ->assertOk();

    // Set for the read, then put back to what it was.
    expect($seen)->toBe([['1500ms'], [$before]])
        ->and($afterRegex)->toBe($before)
        ->and(count($seen))->toBe($withRegex)
        ->and(rrsStatementTimeout())->toBe($before);
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'statement_timeout is PostgreSQL-only');
