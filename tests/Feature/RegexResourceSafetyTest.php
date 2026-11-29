<?php

use App\Models\User;
use App\Support\Database\Dialect\Contracts\SessionSql;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\QueryErrorKind;
use App\Support\Database\Dialect\SqlDialect;
use App\Support\Query\Operators;
use App\Support\Query\QueryDTO;
use App\Support\Query\RecordQueryBuilder;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppSession;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Tests\Support\DelegatingSqlDialect;

/**
 * REL-09B -- `$regex` cannot hold a database backend. D3 -- and means the same everywhere.
 *
 * REL-09 measured, on PostgreSQL 18, `^(.*)(.*)(.*)\3\2\1$` against ONE 401-character value
 * at 9.8 s, and past a 20 s timeout at 1,601 characters. A public app key was enough to
 * send it, the only check was that PCRE could compile it, and nothing bounded the
 * statement. Three layers now, on every engine:
 *
 *   Validation  a pattern longer than mozia.query.regex.max_length, or one outside the
 *               portable subset (D3) -- backreferences, the construct behind the polynomial
 *               blow-up, among them -- is refused with 422 under `errors.where`, with the
 *               reason, before any SQL runs.
 *   Execution   a read that carries a `$regex` runs under the engine's statement limit
 *               (statement_timeout, max_execution_time, max_statement_time), so cost from a
 *               large stored value is bounded too, and the setting cannot outlive the read.
 *   Errors      a timeout is a 422 under `errors.where` -- not a 500, and never the SQL.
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

function rrsEngine(): Engine
{
    return app(DialectResolver::class)->for(DB::connection())->engine();
}

/** The session's own statement limit, read with the engine's own SQL. */
function rrsStatementTimeout(): string
{
    return (string) match (rrsEngine()) {
        Engine::Postgres => DB::selectOne("select current_setting('statement_timeout') as v")->v,
        Engine::MySql => DB::selectOne('SELECT @@SESSION.max_execution_time AS v')->v,
        default => DB::selectOne('SELECT @@SESSION.max_statement_time AS v')->v,
    };
}

/** True for a statement that sets the session limit. */
function rrsSetsLimit(string $sql): bool
{
    return str_contains($sql, "set_config('statement_timeout'") || str_starts_with($sql, 'SET SESSION max_');
}

/** True for a statement that applies a `$regex`. */
function rrsIsRegex(string $sql): bool
{
    return preg_match('/ ~ \?| REGEXP \?/', $sql) === 1;
}

// --- validation ---------------------------------------------------------------------------

it('keeps answering ordinary patterns', function (string $pattern, array $expected): void {
    $f = rrs();

    // Which records match, not the order they come back in.
    expect(rrsTitles(rrsGet($this, $f, $pattern)->assertOk()))->toEqualCanonicalizing($expected);
})->with([
    'anchored prefix' => ['^John', ['John Smith', 'Johnny']],
    'class and anchors' => ['^Jo[h]n(ny)?$', ['Johnny']],
    'ranges instead of a POSIX class' => ['^[a-zA-Z]+$', ['Johnny', 'Mary']],
    'alternation' => ['^(Mary|Johnny)$', ['Johnny', 'Mary']],
    // An escaped backslash followed by a digit is a literal "\" then "1", not a backreference.
    'escaped backslash then digit' => ['h\\\\1$', ['path\\1']],
    'bounded repetition' => ['^J[a-z]{2,3}n', ['John Smith', 'Johnny']],
]);

it('refuses a backreference before any SQL runs', function (string $pattern): void {
    $f = rrs();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (rrsIsRegex($query->sql)) {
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
    'named' => ['(a)\\k<x>'],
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

it('refuses a construct outside the portable subset with its reason, never the SQL', function (string $pattern, string $reason): void {
    $f = rrs();
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        if (rrsIsRegex($query->sql)) {
            $statements[] = $query->sql;
        }
    });

    $response = rrsGet($this, $f, $pattern)->assertStatus(422);
    $body = $response->getContent();

    expect($response->json('errors.where.0'))->toStartWith('$regex for title ')
        ->and($response->json('errors.where.0'))->toContain($reason)
        ->and($body)->not->toContain('SQLSTATE')
        ->and($body)->not->toContain('select')
        ->and($statements)->toBe([]);
})->with([
    // The three PostgreSQL used to reject only after PCRE had accepted them.
    'named group' => ['(?<n>a)', 'named group'],
    'possessive quantifier' => ['a++', 'possessive'],
    'repetition count over 255' => ['a{1,1000}', 'over 255'],
    // PGC-3: constructs an engine read differently, now refused everywhere.
    'POSIX class' => ['^[[:alpha:]]+$', 'POSIX'],
    'lookahead' => ['J(?=o)', 'lookaround'],
    'inline flag' => ['(?i)john', 'inline flags'],
    'lazy quantifier' => ['J.*?n', 'lazy'],
    'class escape' => ['\\d+', 'class escapes'],
    'word boundary' => ['\\bJohn', 'word boundaries'],
    'Unicode property' => ['\\p{L}', 'Unicode property'],
    'hex escape' => ['\\x41', 'hex'],
    'embedded options' => ['***:a', 'embedded options'],
    'unescaped brace' => ['a{x}', 'write \\{'],
    'unbalanced group' => ['(John', 'unmatched'],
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

it('stops a slow statement at the session limit and restores the limit after the timeout and after success', function (): void {
    rrs();
    $dialect = app(DialectResolver::class)->for(DB::connection());
    $before = rrsStatementTimeout();

    // Slow on purpose: no portable pattern is guaranteed slow on PostgreSQL's
    // automaton-based engine, so the limit itself is exercised with the engine's sleep.
    $slow = match (rrsEngine()) {
        Engine::Postgres => 'select pg_sleep(3)',
        // SLEEP() alone returns 1 when interrupted; as part of a query the query fails.
        default => 'SELECT COUNT(*) AS c FROM records WHERE SLEEP(3) = 0',
    };
    $started = microtime(true);

    try {
        $dialect->session()->withStatementTimeout(250, fn () => DB::select($slow));
        $this->fail('the statement was expected to hit the limit');
    } catch (QueryException $e) {
        expect($dialect->errors()->classify($e))->toBe(QueryErrorKind::StatementTimeout);
    }

    expect(microtime(true) - $started)->toBeLessThan(2.5)
        ->and(rrsStatementTimeout())->toBe($before)
        // The connection is still usable.
        ->and(Record::query()->count())->toBe(4);

    expect($dialect->session()->withStatementTimeout(1500, fn () => Record::query()->count()))->toBe(4)
        ->and(rrsStatementTimeout())->toBe($before);
});

it('answers a timeout during a $regex read with a 422 that carries no SQL', function (): void {
    $f = rrs();
    $real = app(DialectResolver::class)->for(DB::connection());

    // The timeout this engine raises, as the engine raises it: a SQLSTATE on PostgreSQL,
    // a driver code on the MySQL family.
    $timeout = new QueryException('db', 'select ... from records', [], new PDOException('timed out'));
    match ($real->engine()) {
        Engine::Postgres => (new ReflectionProperty($timeout, 'code'))->setValue($timeout, '57014'),
        Engine::MySql => $timeout->errorInfo = ['HY000', 3024, 'maximum statement execution time exceeded'],
        default => $timeout->errorInfo = ['70100', 1969, 'max_statement_time exceeded'],
    };

    expect($real->errors()->classify($timeout))->toBe(QueryErrorKind::StatementTimeout);

    app()->instance(DialectResolver::class, new class($real, $timeout) extends DialectResolver
    {
        public function __construct(private SqlDialect $real, private QueryException $timeout) {}

        public function for(?Connection $connection = null): SqlDialect
        {
            return new class($this->real, $this->timeout) extends DelegatingSqlDialect
            {
                public function __construct(SqlDialect $real, private QueryException $timeout)
                {
                    parent::__construct($real);
                }

                public function session(): SessionSql
                {
                    $timeout = $this->timeout;

                    return new class($timeout) implements SessionSql
                    {
                        public function __construct(private QueryException $timeout) {}

                        public function withStatementTimeout(int $milliseconds, callable $callback): mixed
                        {
                            throw $this->timeout;
                        }
                    };
                }
            };
        }
    });

    try {
        app(RecordQueryBuilder::class)->execute(
            $f['collection'],
            new QueryDTO(conditions: [['field' => 'title', 'operator' => Operators::Regex, 'value' => '^John']]),
        );
        $this->fail('the read was expected to report the timeout');
    } catch (ValidationException $e) {
        expect($e->errors()['where'][0])->toContain('time limit')
            ->and($e->errors()['where'][0])->not->toContain('SQLSTATE')
            ->and($e->errors()['where'][0])->not->toContain('select');
    }
});

it('answers a pattern a backtracking engine gives up on with 422, never 500 and never silently', function (string $pattern, string $title): void {
    $f = rrs();
    Record::factory()->create([
        'app_id' => $f['app']->id,
        'collection_id' => $f['collection']->id,
        'data' => ['title' => $title],
        'acl' => ['read' => ['public' => true]],
    ]);

    // Exponential for ICU and PCRE2 backtracking, linear for PostgreSQL's ARE. MySQL stops at
    // regexp_time_limit (3699). MariaDB's PCRE2 stops at its match limit with only a WARNING
    // and reads the row as "no match" (probe run 173, C2): the read must still say so.
    $response = rrsGet($this, $f, $pattern);

    if (rrsEngine() === Engine::Postgres) {
        expect($response->status())->toBe(200)
            ->and(rrsTitles($response))->toBe([]);

        return;
    }

    expect($response->status())->toBe(422)
        ->and($response->json('errors.where.0'))->toContain('time limit')
        ->and($response->getContent())->not->toContain('SQLSTATE');
})->with([
    // The PRB-13 cases from probe run 173.
    'nested plus' => ['^(a+)+$', str_repeat('a', 30).'!'],
    'alternation inside plus' => ['^((a|aa)+)+$', str_repeat('a', 40).'b'],
    'alternation inside star' => ['^(a|a)*$', str_repeat('a', 40).'b'],
]);

it('applies the limit to the regex read only, and restores the session setting', function (): void {
    $f = rrs();
    config(['mozia.query.regex.timeout_ms' => 1500]);
    $before = rrsStatementTimeout();
    $seen = [];
    DB::listen(function ($query) use (&$seen): void {
        if (rrsSetsLimit($query->sql)) {
            $seen[] = $query->sql;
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

    // Set for the read, then put back to what it was; nothing for the plain read.
    expect($withRegex)->toBe(2)
        ->and($afterRegex)->toBe($before)
        ->and(count($seen))->toBe($withRegex)
        ->and(rrsStatementTimeout())->toBe($before);
});
