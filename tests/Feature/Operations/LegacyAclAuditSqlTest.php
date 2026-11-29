<?php

use App\Models\User;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordReadScope;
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
 * against a database. These tests read every ```sql block of that section, plus the
 * detail query in ACL_PRINCIPAL_SEPARATION.md ("Finding stored records"), out of the docs
 * themselves and run them unchanged on PostgreSQL, so the documented SQL and the verified
 * SQL cannot drift apart: a block added, removed or reshaped fails the shape test, and a
 * block that mis-selects or mis-writes fails the execution tests.
 *
 * The reference for "public by omission" is the code's own rule, RecordReadScope::allows()
 * for a caller that is not an app user (Record's `empty($acl) || ! isset($acl['read'])`,
 * which RecordAuthorizationService::canKeyRead and Record::canPrincipalRead share). PHP's
 * isset() makes `read: null` "not set", while `read: {}`, `read: []` and `read: false` are
 * set and therefore NOT public by omission.
 *
 * Placeholders. Only the backup statement has operator placeholders, `:app_id` and
 * `(:approved_collection_ids)`, written in psql's variable syntax. psql substitutes a
 * variable's text literally, so the test does the same with integer ids it created
 * (cast with intval, never user input) and nothing else in the SQL is touched.
 *
 * The statements run inside the test's RefreshDatabase transaction, which is what
 * "Apply, in one transaction" asks of an operator.
 */
function d10SqlBlocks(string $file, string $heading): array
{
    $doc = file_get_contents(base_path($file));

    expect($doc)->toBeString("{$file} is missing");

    $found = preg_match('/^'.preg_quote($heading, '/').'[ \t]*$(.*?)(?=^#{1,3} |\z)/ms', $doc, $section);

    expect($found)->toBe(1, "{$file}: the heading \"{$heading}\" is gone; update this test with the documented SQL");

    // A fence may be indented inside a list item; its closing fence has the same indent.
    preg_match_all('/^([ \t]*)```sql[ \t]*\n(.*?)\n\1```[ \t]*$/ms', $section[1], $blocks, PREG_SET_ORDER);

    return array_map(static function (array $block): string {
        $indent = $block[1];
        $lines = array_map(
            static fn (string $line): string => str_starts_with($line, $indent) ? substr($line, strlen($indent)) : $line,
            explode("\n", $block[2]),
        );

        return trim(implode("\n", $lines));
    }, $blocks);
}

/** @return array{count: string, backup: string, dry_run: string, apply: string, rollback: string} */
function d10AuditSql(): array
{
    $blocks = d10SqlBlocks('docs/operations/UPGRADES.md', '### Legacy ACL audit (required before upgrading)');

    $shapes = [
        'count' => '/^SELECT\b.*\bpublic_by_omission\b.*\bGROUP BY\b/s',
        'backup' => '/^CREATE TABLE \w+ AS\s+SELECT\b/s',
        'dry_run' => '/^SELECT\b.*\bproposed_acl\b/s',
        'apply' => '/^UPDATE records r\s+SET acl = jsonb_set\(/s',
        'rollback' => '/^UPDATE records r\s+SET acl = b\.acl\b/s',
    ];

    expect($blocks)->toHaveCount(count($shapes), 'UPGRADES.md "Legacy ACL audit" no longer has exactly five ```sql blocks (count, backup, dry run, apply, rollback); update this test with the documented SQL');

    $sql = [];

    foreach ($shapes as $name => $pattern) {
        $matching = array_values(array_filter($blocks, static fn (string $block): bool => preg_match($pattern, $block) === 1));

        expect($matching)->toHaveCount(1, "UPGRADES.md \"Legacy ACL audit\" must have exactly one {$name} ```sql block matching {$pattern}");

        $sql[$name] = $matching[0];
    }

    return $sql;
}

function d10DetailSql(): string
{
    $blocks = d10SqlBlocks('docs/operations/ACL_PRINCIPAL_SEPARATION.md', '### Finding stored records');

    expect($blocks)->toHaveCount(1, 'ACL_PRINCIPAL_SEPARATION.md "Finding stored records" must have exactly one ```sql block (the detail query UPGRADES.md links to)')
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

/** PostgreSQL's own text of a jsonb value, so comparisons are exact; null is SQL NULL. */
function d10Jsonb(?string $json): ?string
{
    return $json === null ? null : DB::selectOne('SELECT CAST(? AS jsonb)::text AS t', [$json])->t;
}

function d10Key(int|string $collectionId, int|string $id): string
{
    return $collectionId.':'.$id;
}

/** Every fixture row's stored ACL as jsonb text (null = SQL NULL), soft-deleted rows included. */
function d10Snapshot(array $appIds): array
{
    $ids = implode(', ', array_map('intval', $appIds));

    return collect(DB::select("SELECT id, collection_id, acl::text AS acl FROM records WHERE app_id IN ({$ids})"))
        ->mapWithKeys(fn (object $r): array => [d10Key($r->collection_id, $r->id) => $r->acl])
        ->sortKeys()
        ->all();
}

/** The count query's rows for the fixture apps, as "app:collection" => count. */
function d10Counts(string $countSql, array $appIds): array
{
    return collect(DB::select($countSql))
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
 * may hold, each stored exactly (jsonb text, or SQL NULL) after the factory created the row.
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
            'UPDATE records SET acl = CAST(? AS jsonb), deleted_at = '.($deleted ? 'now()' : 'NULL').' WHERE id = ? AND collection_id = ?',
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

it('documents the audit SQL this test executes', function (): void {
    $sql = d10AuditSql();
    $detail = d10DetailSql();
    $table = d10BackupTable($sql['backup']);
    $clause = "COALESCE(jsonb_typeof(r.acl -> 'read'), 'null') = 'null'";

    foreach (['count', 'backup', 'apply'] as $name) {
        expect($sql[$name])->toContain($clause);
    }

    expect($detail)->toContain($clause)
        ->and($sql['dry_run'])->toContain("JOIN {$table} b ")
        ->and($sql['apply'])->toContain("FROM {$table} b")
        ->and($sql['rollback'])->toContain("FROM {$table} b")
        ->and(d10Placeholders($sql['backup']))->toBe([':app_id', ':approved_collection_ids']);

    foreach (['count', 'dry_run', 'apply', 'rollback'] as $name) {
        expect(d10Placeholders($sql[$name]))->toBe([], "the {$name} block has an operator placeholder this test does not fill");
    }

    expect(d10Placeholders($detail))->toBe([]);
});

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
    $detail = collect(DB::select(d10DetailSql()))
        ->filter(fn (object $r): bool => in_array((int) $r->app_id, $appIds, true))
        ->keyBy(fn (object $r): string => d10Key($r->collection_id, $r->id));

    expect($detail->keys()->all())->toEqualCanonicalizing(array_keys($affected));

    foreach ($affected as $key => $row) {
        expect((int) $detail[$key]->app_id)->toBe($row['app_id'], $row['label'])
            ->and((int) $detail[$key]->created_by)->toBe($row['created_by'], $row['label'])
            ->and($detail[$key]->acl)->toBe(d10Jsonb($row['acl']), $row['label']);
    }

    // The documented limit: server-written rows (created_by NULL, also what deleting an app
    // user leaves behind) stay public by omission but are outside the audit.
    foreach (['server-sql-null', 'server-empty-object'] as $label) {
        $row = collect($f['rows'])->firstWhere('label', $label);

        expect($row['omits'])->toBeTrue($label)
            ->and($detail->has(d10Key($row['collection_id'], $row['id'])))->toBeFalse($label);
    }
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'The audit SQL is PostgreSQL-only (jsonb)');

it('backs up, dry-runs, applies idempotently and rolls back exactly the approved rows', function (): void {
    $f = d10Fixture();
    $sql = d10AuditSql();
    $table = d10BackupTable($sql['backup']);
    $appA = $f['appA'];
    $appIds = [$f['appA']->id, $f['appB']->id];
    $countsBefore = d10Counts($sql['count'], $appIds);
    $before = d10Snapshot($appIds);

    expect(array_keys($before))->toBe(array_keys($f['rows']))
        ->and(Schema::hasTable($table))->toBeFalse();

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
    DB::statement(d10Bind($sql['backup'], $appA->id, [$f['a1']->id, $f['a2']->id]));

    $saved = collect(DB::select("SELECT id, collection_id, app_id, acl::text AS acl FROM {$table}"))
        ->mapWithKeys(fn (object $r): array => [d10Key($r->collection_id, $r->id) => $r]);

    expect($saved->keys()->all())->toEqualCanonicalizing(array_keys($targets));

    foreach ($saved as $key => $r) {
        expect($r->acl)->toBe($before[$key], "backup of {$f['rows'][$key]['label']}")
            ->and((int) $r->app_id)->toBe($appA->id);
    }

    // 2. Dry run: proposes exactly the remediated ACL and writes nothing.
    $dry = collect(DB::select($sql['dry_run']))->keyBy(fn (object $r): string => d10Key($r->collection_id, $r->id));

    expect($dry->keys()->all())->toEqualCanonicalizing(array_keys($targets));

    foreach ($targets as $key => $row) {
        expect($dry[$key]->current_acl)->toBe($before[$key], "dry run current_acl of {$row['label']}")
            ->and($dry[$key]->proposed_acl)->toBe($expected[$key], "dry run proposed_acl of {$row['label']}");
    }

    expect(d10Snapshot($appIds))->toBe($before);

    // 3. Apply: read = {app_users: [created_by]}, write and field_access kept, nothing else touched.
    expect(DB::update($sql['apply']))->toBe(count($targets));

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
    expect(DB::update($sql['apply']))->toBe(0)
        ->and(d10Snapshot($appIds))->toBe($after);

    // 5. Roll back: every ACL is exactly what it was, SQL NULL and JSON null included.
    expect(DB::update($sql['rollback']))->toBe(count($targets))
        ->and(d10Snapshot($appIds))->toBe($before)
        ->and(d10Counts($sql['count'], $appIds))->toBe($countsBefore);

    // "Keep acl_audit_backup_111 until the owner signs off, then drop it."
    DB::statement("DROP TABLE {$table}");

    expect(Schema::hasTable($table))->toBeFalse();
})->skip(fn (): bool => DB::connection()->getDriverName() !== 'pgsql', 'The audit SQL is PostgreSQL-only (jsonb)');
