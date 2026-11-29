<?php

use App\Models\User;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\Database\Dialect\Engine;
use App\Support\Database\Dialect\MySql\MySqlFamilyRecordAclSql;
use App\Support\Database\Dialect\Postgres\PostgresRecordAclSql;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * D10 -- the legacy ACL audit in docs/operations/UPGRADES.md runs, and selects and changes
 * exactly what it says.
 *
 * The audit ("Legacy ACL audit (required before upgrading)") is the one mandatory operator
 * step for installations that ran 1.1.0 or earlier, and its SQL had never been executed
 * against a database. These tests read the SQL blocks of that section, plus the detail
 * query in ACL_PRINCIPAL_SEPARATION.md ("Finding stored records"), out of the docs
 * themselves and run them unchanged, so the documented SQL and the verified SQL cannot
 * drift apart: a block added, removed or reshaped fails the shape test, and a block that
 * mis-selects or mis-writes fails the execution tests.
 *
 * DB-14: one block set per engine. ```sql blocks are PostgreSQL's, ```sql mysql blocks are
 * MySQL 8.4's and MariaDB's, and a ```sql mariadb block right after a ```sql mysql block
 * replaces it on MariaDB (none is needed yet: PRB-19). Each engine runs its own set against
 * the same fixtures and must select, back up, propose, change and restore the same rows.
 * Stored ACLs are compared in the engine's own JSON normal form (jsonb text; MySQL's
 * JSON text; MariaDB's JSON_NORMALIZE), never as the text a client sent.
 *
 * MySQL and MariaDB commit any open transaction on CREATE TABLE ... AS SELECT, which would
 * end the test's RefreshDatabase transaction and leave the fixtures behind. There the test
 * creates and drops the backup table as TEMPORARY, which commits nothing; it is the one
 * change made to the documented text, and only to the DDL keyword.
 *
 * The reference for "public by omission" is the code's own rule, RecordReadScope::allows()
 * for a caller that is not an app user (Record's `empty($acl) || ! isset($acl['read'])`,
 * which RecordAuthorizationService::canKeyRead and Record::canPrincipalRead share). PHP's
 * isset() makes `read: null` "not set", while `read: {}`, `read: []` and `read: false` are
 * set and therefore NOT public by omission.
 *
 * Placeholders. Only the backup statement has operator placeholders, `:app_id` and
 * `(:approved_collection_ids)`, written in psql's variable syntax (MySQL operators type the
 * ids in). psql substitutes a variable's text literally, so the test does the same with
 * integer ids it created (cast with intval, never user input) and nothing else in the SQL
 * is touched.
 *
 * The statements run inside the test's RefreshDatabase transaction, which is what
 * "Apply, in one transaction" asks of an operator.
 */
function d10Engine(): Engine
{
    return app(DialectResolver::class)->for(DB::connection())->engine();
}

/** The engine whose blocks run here: 'pgsql', 'mysql' or 'mariadb'. */
function d10EngineName(): string
{
    return match (d10Engine()) {
        Engine::Postgres => 'pgsql',
        Engine::MariaDb => 'mariadb',
        default => 'mysql',
    };
}

/**
 * The SQL blocks of one section for one engine: ```sql for PostgreSQL, ```sql mysql for
 * MySQL, and for MariaDB the ```sql mysql blocks with any ```sql mariadb block that follows
 * one taking its place.
 */
function d10SqlBlocks(string $file, string $heading, ?string $engine = null): array
{
    $engine ??= d10EngineName();
    $doc = file_get_contents(base_path($file));

    expect($doc)->toBeString("{$file} is missing");

    $found = preg_match('/^'.preg_quote($heading, '/').'[ \t]*$(.*?)(?=^#{1,3} |\z)/ms', $doc, $section);

    expect($found)->toBe(1, "{$file}: the heading \"{$heading}\" is gone; update this test with the documented SQL");

    // A fence may be indented inside a list item; its closing fence has the same indent.
    preg_match_all('/^([ \t]*)```(sql(?: mysql| mariadb)?)[ \t]*\n(.*?)\n\1```[ \t]*$/ms', $section[1], $fences, PREG_SET_ORDER);

    $blocks = [];

    foreach ($fences as [, $indent, $tag, $body]) {
        $lines = array_map(
            static fn (string $line): string => str_starts_with($line, $indent) ? substr($line, strlen($indent)) : $line,
            explode("\n", $body),
        );
        $sql = trim(implode("\n", $lines));

        if ($engine === 'pgsql' && $tag === 'sql') {
            $blocks[] = $sql;
        } elseif ($engine !== 'pgsql' && $tag === 'sql mysql') {
            $blocks[] = $sql;
        } elseif ($engine === 'mariadb' && $tag === 'sql mariadb') {
            expect($blocks)->not->toBe([], "{$file}: a ```sql mariadb block must follow the ```sql mysql block it replaces");
            $blocks[count($blocks) - 1] = $sql;
        }
    }

    return $blocks;
}

/**
 * Runs one documented statement as written, except: on PostgreSQL the jsonb `?` operator
 * goes to PDO as `??`, which PDO would otherwise read as a placeholder; on MySQL and
 * MariaDB the backup table is created and dropped TEMPORARY (see the class docblock).
 */
function d10Prepare(string $sql): string
{
    if (d10EngineName() === 'pgsql') {
        return preg_replace('/(?<=\s)\?(?=\s)/', '??', $sql);
    }

    return preg_replace(['/^CREATE TABLE\b/', '/^DROP TABLE\b/'], ['CREATE TEMPORARY TABLE', 'DROP TEMPORARY TABLE'], $sql);
}

function d10TableExists(string $table): bool
{
    if (d10EngineName() === 'pgsql') {
        return Schema::hasTable($table);
    }

    // A TEMPORARY table is not listed in information_schema. A failed statement does not
    // end a MySQL transaction, so asking for the table directly is safe there.
    try {
        DB::select("SELECT 1 FROM {$table} LIMIT 1");

        return true;
    } catch (QueryException) {
        return false;
    }
}

/**
 * The record listing's own "no read grant" clause for an engine (RecordAclSql), without
 * the parentheses the dialect adds for composition and without whitespace, which the docs
 * lay out for reading.
 */
function d10UnrestrictedClause(string $engine): string
{
    $sql = $engine === 'pgsql'
        ? (new PostgresRecordAclSql)->unrestrictedRead('r.acl')->sql
        : (new MySqlFamilyRecordAclSql)->unrestrictedRead('r.acl')->sql;

    return preg_replace('/\s+/', '', preg_replace('/^\((.*)\)$/s', '$1', $sql));
}

/** @return array{count: string, backup: string, dry_run: string, apply: string, rollback: string} */
function d10AuditSql(?string $engine = null): array
{
    $engine ??= d10EngineName();
    $blocks = d10SqlBlocks('docs/operations/UPGRADES.md', '### Legacy ACL audit (required before upgrading)', $engine);

    $shapes = $engine === 'pgsql' ? [
        'count' => '/^SELECT\b.*\bpublic_by_omission\b.*\bGROUP BY\b/s',
        'backup' => '/^CREATE TABLE \w+ AS\s+SELECT\b/s',
        'dry_run' => '/^SELECT\b.*\bproposed_acl\b/s',
        'apply' => '/^UPDATE records r\s+SET acl = jsonb_set\(/s',
        'rollback' => '/^UPDATE records r\s+SET acl = b\.acl\b/s',
    ] : [
        'count' => '/^SELECT\b.*\bpublic_by_omission\b.*\bGROUP BY\b/s',
        'backup' => '/^CREATE TABLE \w+ AS\s+SELECT\b/s',
        'dry_run' => '/^SELECT\b.*\bproposed_acl\b/s',
        'apply' => '/^UPDATE records r\s+JOIN \w+ b\b.*\bSET r\.acl = JSON_SET\(/s',
        'rollback' => '/^UPDATE records r\s+JOIN \w+ b\b.*\bSET r\.acl = b\.acl;?$/s',
    ];

    expect($blocks)->toHaveCount(count($shapes), "UPGRADES.md \"Legacy ACL audit\" no longer has exactly five {$engine} SQL blocks (count, backup, dry run, apply, rollback); update this test with the documented SQL");

    $sql = [];

    foreach ($shapes as $name => $pattern) {
        $matching = array_values(array_filter($blocks, static fn (string $block): bool => preg_match($pattern, $block) === 1));

        expect($matching)->toHaveCount(1, "UPGRADES.md \"Legacy ACL audit\" must have exactly one {$name} ```sql block matching {$pattern}");

        $sql[$name] = $matching[0];
    }

    return $sql;
}

function d10DetailSql(?string $engine = null): string
{
    $engine ??= d10EngineName();
    $blocks = d10SqlBlocks('docs/operations/ACL_PRINCIPAL_SEPARATION.md', '### Finding stored records', $engine);

    expect($blocks)->toHaveCount(1, "ACL_PRINCIPAL_SEPARATION.md \"Finding stored records\" must have exactly one {$engine} SQL block (the detail query UPGRADES.md links to)")
        ->and($blocks[0])->toMatch('/^SELECT\b.*\bFROM records r\b/s');

    return $blocks[0];
}

function d10BackupTable(string $backupSql): string
{
    preg_match('/^CREATE TABLE (\w+) AS\b/', $backupSql, $m);

    return $m[1];
}

/** psql-style `:name` placeholders, ignoring `::type` casts. */
function d10Placeholders(string $sql): array
{
    preg_match_all('/(?<![:\w]):[A-Za-z_]\w*/', $sql, $m);

    return $m[0];
}

/** The backup statement with its two placeholders replaced, as psql would. */
function d10Bind(string $backupSql, int $appId, array $collectionIds): string
{
    expect(d10Placeholders($backupSql))->toBe([':app_id', ':approved_collection_ids']);

    return preg_replace(
        ['/:app_id\b/', '/:approved_collection_ids\b/'],
        [(string) $appId, implode(', ', array_map('intval', $collectionIds))],
        $backupSql,
    );
}

/**
 * The engine's own normal form of a JSON text, so comparisons are exact; null is SQL NULL.
 * jsonb text on PostgreSQL, MySQL's JSON text, JSON_NORMALIZE() on MariaDB (which stores
 * the text as written).
 */
function d10Jsonb(?string $json): ?string
{
    if ($json === null) {
        return null;
    }

    return DB::selectOne('SELECT '.d10Normalized('?').' AS t', [$json])->t;
}

/** An SQL expression giving $expression (JSON text or a JSON column) in normal form. */
function d10Normalized(string $expression): string
{
    return match (d10EngineName()) {
        'pgsql' => "CAST({$expression} AS jsonb)::text",
        'mariadb' => "JSON_NORMALIZE({$expression})",
        default => "CAST(CAST({$expression} AS JSON) AS CHAR)",
    };
}

function d10Key(int|string $collectionId, int|string $id): string
{
    return $collectionId.':'.$id;
}

/** Every fixture row's stored ACL in normal form (null = SQL NULL), soft-deleted rows included. */
function d10Snapshot(array $appIds): array
{
    $ids = implode(', ', array_map('intval', $appIds));

    return collect(DB::select('SELECT id, collection_id, '.d10Normalized('acl')." AS acl FROM records WHERE app_id IN ({$ids})"))
        ->mapWithKeys(fn (object $r): array => [d10Key($r->collection_id, $r->id) => $r->acl])
        ->sortKeys()
        ->all();
}

/** The count query's rows for the fixture apps, as "app:collection" => count. */
function d10Counts(string $countSql, array $appIds): array
{
    return collect(DB::select(d10Prepare($countSql)))
        ->filter(fn (object $r): bool => in_array((int) $r->app_id, $appIds, true))
        ->mapWithKeys(fn (object $r): array => [$r->app_id.':'.$r->collection_id => (int) $r->public_by_omission])
        ->sortKeys()
        ->all();
}

/** The ACL the documented UPDATE should write: the stored object (or {}) with read = {app_users: [creator]}. */
function d10Remediated(?string $acl, int $creator): string
{
    $decoded = $acl === null ? null : json_decode($acl, false, flags: JSON_THROW_ON_ERROR);
    $base = $decoded instanceof stdClass ? $decoded : new stdClass;
    $base->read = (object) ['app_users' => [$creator]];

    return json_encode($base, JSON_THROW_ON_ERROR);
}

function d10Principal(App $app, AppUser $user): PrincipalDTO
{
    return new PrincipalDTO(type: 'app_user', appId: $app->id, appUserId: $user->id);
}

/**
 * Two apps; app A has collections a1 and a2, app B has b1. Every ACL shape an installation
 * may hold, each stored exactly (JSON text, or SQL NULL) after the factory created the row.
 */
function d10Fixture(): array
{
    $owner = User::factory()->create();
    $appA = App::factory()->create(['owner_id' => $owner->id]);
    $appB = App::factory()->create(['owner_id' => $owner->id]);

    $a1 = Collection::factory()->create(['app_id' => $appA->id]);
    $a2 = Collection::factory()->create(['app_id' => $appA->id]);
    $b1 = Collection::factory()->create(['app_id' => $appB->id]);

    $ann = AppUser::factory()->create(['app_id' => $appA->id]);
    $bob = AppUser::factory()->create(['app_id' => $appA->id]);
    $eve = AppUser::factory()->create(['app_id' => $appA->id]); // creates nothing
    $cat = AppUser::factory()->create(['app_id' => $appB->id]);

    // [label, collection, creator (null = server-written), stored ACL (null = SQL NULL; __C__ = creator id), soft-deleted, names no reader]
    $layout = [
        ['sql-null', $a1, $ann, null, false, true],
        ['json-null', $a1, $ann, 'null', false, true],
        ['empty-object', $a1, $ann, '{}', false, true],
        ['empty-array', $a1, $ann, '[]', false, true],
        ['list-array', $a1, $ann, '["read"]', false, true],
        ['scalar-string', $a1, $ann, '"legacy"', false, true],
        ['scalar-number', $a1, $ann, '42', false, true],
        ['write-only', $a1, $ann, '{"write": {"app_users": [__C__]}}', false, true],
        ['field-access-only', $a1, $ann, '{"field_access": {"hidden_fields": {"app_users": {"__C__": ["content"]}}}}', false, true],
        ['read-null', $a1, $ann, '{"read": null, "write": {"app_users": [__C__]}, "field_access": {"readonly_fields": {"app_users": {"__C__": ["title"]}}}}', false, true],
        ['other-creator-empty-object', $a1, $bob, '{}', false, true],
        ['read-empty-object', $a1, $ann, '{"read": {}}', false, false],
        ['read-empty-array', $a1, $ann, '{"read": []}', false, false],
        ['read-false', $a1, $ann, '{"read": false}', false, false],
        ['read-app-users', $a1, $ann, '{"read": {"app_users": [__C__]}, "write": {"app_users": [__C__]}}', false, false],
        ['read-public', $a1, $ann, '{"read": {"public": true}}', false, false],
        ['deleted-sql-null', $a1, $ann, null, true, true],
        ['deleted-write-only', $a1, $ann, '{"write": {"app_users": [__C__]}}', true, true],
        ['server-sql-null', $a1, null, null, false, true],
        ['server-empty-object', $a1, null, '{}', false, true],
        ['a2-sql-null', $a2, $bob, null, false, true],
        ['a2-read-null', $a2, $bob, '{"read": null}', false, true],
        ['a2-read-app-users', $a2, $bob, '{"read": {"app_users": [__C__]}}', false, false],
        ['b-empty-object', $b1, $cat, '{}', false, true],
        ['b-write-only', $b1, $cat, '{"write": {"app_users": [__C__]}}', false, true],
        ['b-read-app-users', $b1, $cat, '{"read": {"app_users": [__C__]}}', false, false],
        ['b-deleted-empty-object', $b1, $cat, '{}', true, true],
    ];

    $rows = [];

    foreach ($layout as [$label, $collection, $creator, $acl, $deleted, $omits]) {
        $record = Record::factory()->create([
            'app_id' => $collection->app_id,
            'collection_id' => $collection->id,
            'created_by' => $creator?->id,
            'data' => ['title' => $label],
        ]);

        $acl = $acl === null ? null : strtr($acl, ['__C__' => (string) $creator?->id]);

        DB::update(
            'UPDATE records SET acl = ?, deleted_at = '.($deleted ? 'CURRENT_TIMESTAMP' : 'NULL').' WHERE id = ? AND collection_id = ?',
            [$acl, $record->id, $collection->id],
        );

        $rows[d10Key($collection->id, $record->id)] = [
            'label' => $label,
            'id' => $record->id,
            'app_id' => $collection->app_id,
            'collection_id' => $collection->id,
            'created_by' => $creator?->id,
            'creator' => $creator,
            'acl' => $acl,
            'deleted' => $deleted,
            'omits' => $omits,
            // UPGRADES.md "What counts as affected": app-user-written, not deleted, names no reader.
            'affected' => $omits && $creator !== null && ! $deleted,
        ];
    }

    ksort($rows);

    return compact('appA', 'appB', 'a1', 'a2', 'b1', 'ann', 'bob', 'eve', 'cat', 'rows');
}

it('documents the audit SQL for every engine, with the record listing\'s own read clause', function (string $engine): void {
    $sql = d10AuditSql($engine);
    $detail = d10DetailSql($engine);
    $table = d10BackupTable($sql['backup']);
    $clause = d10UnrestrictedClause($engine);
    $compact = fn (string $text): string => preg_replace('/\s+/', '', $text);

    foreach (['count', 'backup', 'apply'] as $name) {
        // toContain() takes needles only (a second argument is another needle), so the
        // label goes on a boolean assertion.
        expect(str_contains($compact($sql[$name]), $clause))->toBeTrue("{$engine} {$name}: the selection must be the dialect's unrestrictedRead");
    }

    $join = $engine === 'pgsql' ? 'FROM' : 'JOIN';

    expect($compact($detail))->toContain($clause)
        ->and($sql['dry_run'])->toContain("JOIN {$table} b ")
        ->and($sql['apply'])->toContain("{$join} {$table} b")
        ->and($sql['rollback'])->toContain("{$join} {$table} b")
        ->and(d10Placeholders($sql['backup']))->toBe([':app_id', ':approved_collection_ids']);

    foreach (['count', 'dry_run', 'apply', 'rollback'] as $name) {
        expect(d10Placeholders($sql[$name]))->toBe([], "the {$engine} {$name} block has an operator placeholder this test does not fill");
    }

    expect(d10Placeholders($detail))->toBe([]);
})->with(['pgsql', 'mysql', 'mariadb']);

it('counts and lists exactly the live app-user rows the code treats as public by omission, per app', function (): void {
    $f = d10Fixture();
    $sql = d10AuditSql();
    $apps = [$f['appA']->id => $f['appA'], $f['appB']->id => $f['appB']];
    $appIds = array_keys($apps);

    // The fixture's labels agree with the code's own rule, row by row.
    foreach ($f['rows'] as $row) {
        $record = Record::withTrashed()->whereKey($row['id'])->firstOrFail();

        expect(RecordReadScope::resolve(null, $apps[$row['app_id']])->allows($record))
            ->toBe($row['omits'], "RecordReadScope::allows() for fixture {$row['label']}");
    }

    $affected = array_filter($f['rows'], fn (array $row): bool => $row['affected']);

    expect($affected)->toHaveCount(15);

    // 1. Count, per app and collection.
    $expectedCounts = collect($affected)
        ->countBy(fn (array $row): string => $row['app_id'].':'.$row['collection_id'])
        ->sortKeys()
        ->all();

    // toEqual: key order of the literal below is not the string order of its keys.
    expect(d10Counts($sql['count'], $appIds))->toBe($expectedCounts)
        ->and($expectedCounts)->toEqual([
            $f['appA']->id.':'.$f['a1']->id => 11,
            $f['appA']->id.':'.$f['a2']->id => 2,
            $f['appB']->id.':'.$f['b1']->id => 2,
        ]);

    // Detail query: one row per affected record, nothing else.
    $detail = collect(DB::select(d10Prepare(d10DetailSql())))
        ->filter(fn (object $r): bool => in_array((int) $r->app_id, $appIds, true))
        ->keyBy(fn (object $r): string => d10Key($r->collection_id, $r->id));

    expect($detail->keys()->all())->toEqualCanonicalizing(array_keys($affected));

    foreach ($affected as $key => $row) {
        expect((int) $detail[$key]->app_id)->toBe($row['app_id'], $row['label'])
            ->and((int) $detail[$key]->created_by)->toBe($row['created_by'], $row['label'])
            ->and(d10Jsonb($detail[$key]->acl))->toBe(d10Jsonb($row['acl']), $row['label']);
    }

    // The documented limit: server-written rows (created_by NULL, also what deleting an app
    // user leaves behind) stay public by omission but are outside the audit.
    foreach (['server-sql-null', 'server-empty-object'] as $label) {
        $row = collect($f['rows'])->firstWhere('label', $label);

        expect($row['omits'])->toBeTrue($label)
            ->and($detail->has(d10Key($row['collection_id'], $row['id'])))->toBeFalse($label);
    }
});

it('backs up, dry-runs, applies idempotently and rolls back exactly the approved rows', function (): void {
    $f = d10Fixture();
    $sql = d10AuditSql();
    $table = d10BackupTable($sql['backup']);
    $appA = $f['appA'];
    $appIds = [$f['appA']->id, $f['appB']->id];
    $countsBefore = d10Counts($sql['count'], $appIds);
    $before = d10Snapshot($appIds);

    expect(array_keys($before))->toBe(array_keys($f['rows']))
        ->and(d10TableExists($table))->toBeFalse();

    // The owner approved app A, collections a1 and a2. App B is not part of this run.
    $targets = array_filter($f['rows'], fn (array $row): bool => $row['affected'] && $row['app_id'] === $appA->id);
    $expected = array_map(fn (array $row): string => d10Jsonb(d10Remediated($row['acl'], $row['created_by'])), $targets);

    expect($targets)->toHaveCount(13);

    // Before remediation, an unrelated app user of the app reads every target row.
    foreach ($targets as $row) {
        $record = Record::query()->whereKey($row['id'])->firstOrFail();

        expect($record->canPrincipalRead(d10Principal($appA, $f['eve']), $appA))->toBeTrue("{$row['label']} is readable before remediation");
    }

    // 1. Back up the rows to change.
    DB::statement(d10Prepare(d10Bind($sql['backup'], $appA->id, [$f['a1']->id, $f['a2']->id])));

    $saved = collect(DB::select('SELECT id, collection_id, app_id, '.d10Normalized('acl')." AS acl FROM {$table}"))
        ->mapWithKeys(fn (object $r): array => [d10Key($r->collection_id, $r->id) => $r]);

    expect($saved->keys()->all())->toEqualCanonicalizing(array_keys($targets));

    foreach ($saved as $key => $r) {
        expect($r->acl)->toBe($before[$key], "backup of {$f['rows'][$key]['label']}")
            ->and((int) $r->app_id)->toBe($appA->id);
    }

    // 2. Dry run: proposes exactly the remediated ACL and writes nothing.
    $dry = collect(DB::select(d10Prepare($sql['dry_run'])))->keyBy(fn (object $r): string => d10Key($r->collection_id, $r->id));

    expect($dry->keys()->all())->toEqualCanonicalizing(array_keys($targets));

    foreach ($targets as $key => $row) {
        expect(d10Jsonb($dry[$key]->current_acl))->toBe($before[$key], "dry run current_acl of {$row['label']}")
            ->and(d10Jsonb($dry[$key]->proposed_acl))->toBe($expected[$key], "dry run proposed_acl of {$row['label']}");
    }

    expect(d10Snapshot($appIds))->toBe($before);

    // 3. Apply: read = {app_users: [created_by]}, write and field_access kept, nothing else touched.
    expect(DB::update(d10Prepare($sql['apply'])))->toBe(count($targets));

    $after = d10Snapshot($appIds);

    foreach ($before as $key => $acl) {
        $label = $f['rows'][$key]['label'];

        expect($after[$key])->toBe($expected[$key] ?? $acl, isset($expected[$key]) ? "remediated ACL of {$label}" : "{$label} must be untouched");
    }

    foreach ($targets as $row) {
        $record = Record::query()->whereKey($row['id'])->firstOrFail();

        expect(RecordReadScope::resolve(null, $appA)->allows($record))->toBeFalse("{$row['label']} still names no reader")
            ->and($record->canPrincipalRead(d10Principal($appA, $row['creator']), $appA))->toBeTrue("the creator still reads {$row['label']}")
            ->and($record->canPrincipalRead(d10Principal($appA, $f['eve']), $appA))->toBeFalse("another app user still reads {$row['label']}");
    }

    expect(d10Counts($sql['count'], $appIds))->toBe([$f['appB']->id.':'.$f['b1']->id => 2]);

    // Idempotent: a second run changes nothing.
    expect(DB::update(d10Prepare($sql['apply'])))->toBe(0)
        ->and(d10Snapshot($appIds))->toBe($after);

    // 5. Roll back: every ACL is exactly what it was, SQL NULL and JSON null included.
    expect(DB::update(d10Prepare($sql['rollback'])))->toBe(count($targets))
        ->and(d10Snapshot($appIds))->toBe($before)
        ->and(d10Counts($sql['count'], $appIds))->toBe($countsBefore);

    // "Keep acl_audit_backup_111 until the owner signs off, then drop it."
    DB::statement(d10Prepare("DROP TABLE {$table}"));

    expect(d10TableExists($table))->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| ACL_PRINCIPAL_SEPARATION.md "Migration": the legacy `users` key, per engine
|--------------------------------------------------------------------------
|
| Steps 1 (audit), 2 (classify), 2b (field-entry collisions) and 3 (rewrite) run from the
| docs for this engine against one fixture of shapes on which the PostgreSQL queries do
| not fail, and must return the same records on every engine.
*/

/** The SQL blocks of one migration step for this engine: one, or for step 3 the dry run and the update. */
function d10SeparationSql(string $heading, int $count = 1): array|string
{
    $blocks = d10SqlBlocks('docs/operations/ACL_PRINCIPAL_SEPARATION.md', $heading);

    expect($blocks)->toHaveCount($count, "ACL_PRINCIPAL_SEPARATION.md \"{$heading}\" must have exactly {$count} ".d10EngineName().' SQL block(s)');

    return $count === 1 ? $blocks[0] : $blocks;
}

it('documents every legacy-users migration query for every engine', function (string $engine): void {
    $steps = [
        '### 1. Audit' => 1,
        '### 2. Classify' => 1,
        '### 2b. Field entries are not urgent, and are migrated for precision' => 1,
        '### 3. Rewrite, per record, by hand' => 2,
    ];

    foreach ($steps as $heading => $count) {
        expect(d10SqlBlocks('docs/operations/ACL_PRINCIPAL_SEPARATION.md', $heading, $engine))->toHaveCount($count, "{$engine}: {$heading}");
    }

    [$dryRun, $update] = d10SqlBlocks('docs/operations/ACL_PRINCIPAL_SEPARATION.md', '### 3. Rewrite, per record, by hand', $engine);

    expect($dryRun)->toMatch('/\bAS proposed_acl\b/')
        ->and($update)->toStartWith('-- One record, one decision.')
        ->and($update)->toContain('UPDATE records');
})->with(['pgsql', 'mysql', 'mariadb']);

it('finds, classifies and rewrites the same legacy-users records on this engine', function (): void {
    $owner = User::factory()->create();
    $app = App::factory()->create(['owner_id' => $owner->id]);
    $collection = Collection::factory()->create(['app_id' => $app->id]);
    $member = User::factory()->create();
    $stranger = User::factory()->create();
    $app->users()->attach($member->id, ['role' => 'member']);

    $m = $member->id;
    $n = $stranger->id;
    // Ids no user or member of this test has: the merge case must not depend on membership.
    $seven = 900000007;
    $nine = 900000009;

    // label => [stored ACL, audit, classify, collision]
    $layout = [
        'read users member' => ["{\"read\": {\"users\": [{$m}]}}", true, true, false],
        'write users stranger' => ["{\"write\": {\"users\": [{$n}]}}", true, false, false],
        'read users strings' => ["{\"read\": {\"users\": [\"{$m}\"]}}", true, false, false],
        'read users object' => ["{\"read\": {\"users\": {\"a\": {$m}}}}", false, false, false],
        'hidden users member' => ["{\"field_access\": {\"hidden_fields\": {\"users\": {\"{$m}\": [\"x\"]}}}}", true, false, true],
        'hidden users padded member' => ["{\"field_access\": {\"hidden_fields\": {\"users\": {\"00{$m}\": [\"x\"]}}}}", true, false, true],
        'readonly users stranger' => ["{\"field_access\": {\"readonly_fields\": {\"users\": {\"{$n}\": [\"x\"]}}}}", true, false, false],
        'typed only' => ["{\"read\": {\"app_users\": [{$m}], \"dashboard_users\": [{$m}]}}", false, false, false],
        'no acl' => [null, false, false, false],
        // R5-F1: the field part of step 1 is exact on every engine.
        'hidden list holding users' => ['{"field_access": {"hidden_fields": ["users"]}}', true, false, false],
        'hidden string users' => ['{"field_access": {"hidden_fields": "users"}}', true, false, false],
        'hidden nested list holding users' => ['{"field_access": {"hidden_fields": [["users"]]}}', false, false, false],
        // R5-F2: step 3 adds to an existing app_users list, de-duplicated, existing first.
        'app_users and legacy users' => ["{\"read\": {\"app_users\": [{$seven}], \"users\": [{$nine}, {$seven}]}}", true, false, false],
        'app_users object and legacy users' => ["{\"read\": {\"app_users\": {\"x\": {$seven}}, \"users\": [{$nine}]}}", true, false, false],
    ];

    $ids = [];

    foreach ($layout as $label => [$acl]) {
        $record = Record::factory()->create(['app_id' => $app->id, 'collection_id' => $collection->id, 'data' => ['title' => $label]]);
        DB::update('UPDATE records SET acl = ? WHERE id = ? AND collection_id = ?', [$acl, $record->id, $collection->id]);
        $ids[$label] = $record->id;
    }

    $selected = function (string $heading) use ($app): array {
        return collect(DB::select(d10Prepare(d10SeparationSql($heading))))
            ->filter(fn (object $r): bool => (int) $r->app_id === $app->id)
            ->pluck('id')->map(fn ($id): int => (int) $id)->sort()->values()->all();
    };

    $expected = fn (int $column): array => collect($layout)
        ->filter(fn (array $row): bool => $row[$column])
        ->keys()->map(fn (string $label): int => $ids[$label])->sort()->values()->all();

    expect($selected('### 1. Audit'))->toBe($expected(1))
        ->and($selected('### 2. Classify'))->toBe($expected(2))
        ->and($selected('### 2b. Field entries are not urgent, and are migrated for precision'))->toBe($expected(3));

    // 3. Rewrite one reviewed record: read.users is added to read.app_users, nothing else.
    [$dryRun, $rewrite] = d10SeparationSql('### 3. Rewrite, per record, by hand', 2);

    expect(d10Placeholders($dryRun))->toBe([':record_id'])
        ->and(d10Placeholders($rewrite))->toBe([':record_id']);

    $bind = fn (string $sql, int $id): string => d10Prepare(preg_replace('/:record_id\b/', (string) $id, $sql));
    $proposed = fn (int $id): ?string => ($row = DB::selectOne($bind($dryRun, $id))) === null ? null : d10Jsonb($row->proposed_acl);
    $stored = fn (int $id): ?string => DB::selectOne('SELECT '.d10Normalized('acl').' AS acl FROM records WHERE id = ?', [$id])->acl;
    $run = fn (int $id): int => DB::update($bind($rewrite, $id));

    // The merged list as compared on this engine. PostgreSQL orders it by position
    // (jsonb_agg ... ORDER BY), so the order is asserted there. MySQL documents
    // JSON_ARRAYAGG's element order as undefined, so on the MySQL family the list is
    // compared as a set: the same members, each once (grants do not depend on order).
    $merged = function (?string $json): ?string {
        if ($json === null || d10EngineName() === 'pgsql') {
            return $json;
        }

        $acl = json_decode($json, false, flags: JSON_THROW_ON_ERROR);
        $list = $acl->read->app_users ?? null;

        if (is_array($list)) {
            $texts = array_map(fn (mixed $v): string => json_encode($v, JSON_THROW_ON_ERROR), $list);

            expect(count(array_unique($texts)))->toBe(count($texts), "app_users holds a duplicate: {$json}");

            sort($texts);
            $acl->read->app_users = array_map(fn (string $t): mixed => json_decode($t, false, flags: JSON_THROW_ON_ERROR), $texts);
        }

        return d10Jsonb(json_encode($acl, JSON_THROW_ON_ERROR));
    };

    $cases = [
        'read users member' => "{\"read\": {\"app_users\": [{$m}]}}",
        // app user 7 keeps access: [7] + legacy [9, 7] is [7, 9] (as a set on MySQL), not [9].
        'app_users and legacy users' => "{\"read\": {\"app_users\": [{$seven}, {$nine}]}}",
    ];

    foreach ($cases as $label => $acl) {
        $before = $stored($ids[$label]);

        expect($merged($proposed($ids[$label])))->toBe($merged(d10Jsonb($acl)), "dry run of {$label}")
            ->and($stored($ids[$label]))->toBe($before, "the dry run of {$label} writes nothing")
            ->and($run($ids[$label]))->toBe(1, $label)
            ->and($merged($stored($ids[$label])))->toBe($merged(d10Jsonb($acl)), "rewritten {$label}")
            ->and($run($ids[$label]))->toBe(0, "{$label} a second time");
    }

    // A target that is not a list is left alone, and so is a record with no legacy list.
    foreach (['app_users object and legacy users', 'typed only'] as $label) {
        $before = $stored($ids[$label]);

        expect($proposed($ids[$label]))->toBeNull($label)
            ->and($run($ids[$label]))->toBe(0, $label)
            ->and($stored($ids[$label]))->toBe($before, $label);
    }

    expect($selected('### 1. Audit'))->toBe(array_values(array_diff($expected(1), [$ids['read users member'], $ids['app_users and legacy users']])));
});
