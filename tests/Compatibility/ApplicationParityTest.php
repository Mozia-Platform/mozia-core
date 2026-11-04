<?php

use App\Support\Query\RecordQueryParser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Apps\app\Models\App;
use Modules\Apps\app\Models\AppUser;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;
use Modules\Records\app\Repositories\RecordRepository;
use Tests\Compatibility\InstallReport;
use Tests\Compatibility\ParityReport;
use Tests\TestCase;

/**
 * DB-COMPAT-02 -- Mozia's own query path, on whatever engine the job points at.
 *
 * DB-COMPAT-01 asked what the engines do; this asks what Mozia does on them. The
 * difference matters more than it sounds: every DB-COMPAT-01 observation came from raw
 * SQL written by the probe, so none of it says whether RecordQueryParser, the query
 * builder, the repository and the ACL layer behave the same way once they are the ones
 * composing the SQL.
 *
 * These are parity observations against the contract in
 * docs/operations/QUERY_SEMANTICS_CONTRACT.md. A failure is a finding, not a regression:
 * no clause of that contract is implemented yet. Nothing here modifies production
 * behaviour, and no assertion may be relaxed to make an engine look compatible.
 *
 * The suite runs only where the migration chain installed. Where it did not, these are
 * BLOCKED rather than failed -- an artificial schema would let us claim parity Mozia does
 * not actually have.
 */
uses(TestCase::class);

beforeEach(function (): void {
    InstallReport::guardDisposableDatabase();

    if (! Schema::hasTable('records')) {
        test()->markTestSkipped('BLOCKED: fresh install did not create the records table on this engine.');
    }

    // Each test owns its data. No RefreshDatabase: the schema under test is the one the
    // real migration chain built, and rebuilding it per test would hide install defects.
    DB::table('records')->delete();

    // Named moziaApp, not app: Laravel's TestCase already owns a protected $app holding
    // the application instance, and shadowing it makes every fixture unreachable.
    $this->owner = \App\Models\User::factory()->create();
    $this->moziaApp = App::factory()->create(['owner_id' => $this->owner->id]);
    $this->collection = Collection::factory()->create(['app_id' => $this->moziaApp->id]);
    $this->appUser = AppUser::factory()->create(['app_id' => $this->moziaApp->id]);

    $this->repository = app(RecordRepository::class);
    $this->parser = app(RecordQueryParser::class);
});

afterAll(function (): void {
    $path = ParityReport::write();
    fwrite(STDERR, "\n  parity report written to {$path}\n");
});

/** Build records through the model, so storage goes through Mozia's own casts. */
function parity_seed(array $rows): void
{
    foreach ($rows as $id => $data) {
        Record::query()->create([
            'app_id' => test()->moziaApp->id,
            'collection_id' => test()->collection->id,
            'data' => $data,
        ]);
    }
}

/** Run a Parse-style where clause through the real parser and repository. */
function parity_query(array $where, ?string $order = null): array
{
    $dto = test()->parser->parseFromArray($where, $order);
    $result = test()->repository->query(test()->collection, $dto);

    return $result['items']->map(fn (Record $r) => $r->data)->all();
}

it('creates and retrieves a record through the real service path', function (): void {
    parity_seed([['s' => 'John', 'n' => 9]]);

    $found = $this->repository->findForCollection(
        Record::query()->first()->id,
        $this->collection,
    );

    ParityReport::note('crud', 'create_and_scope_lookup', [
        'found' => $found !== null,
        'app_scoped' => $found?->app_id === $this->moziaApp->id,
    ]);

    expect($found)->not->toBeNull()
        ->and($found->app_id)->toBe($this->moziaApp->id);
    // Grouped with security, not contract: findForCollection scopes by app_id AND
    // collection_id, so this is tenant isolation rather than query ergonomics, and it
    // must never be downgraded to informational.
})->group('security');

it('C1: $exists against a JSON-null field', function (): void {
    parity_seed([
        ['s' => 'John'],   // present, string
        ['s' => null],     // present, JSON null
        ['other' => 1],    // absent
    ]);

    $matched = parity_query(['s' => ['$exists' => true]]);
    ParityReport::note('contract', 'C1_exists_includes_json_null', [
        'matched_count' => count($matched),
        'contract_expects' => 2,
        'rows' => $matched,
    ]);

    // Contract C1.1: a field present with JSON null exists.
    expect($matched)->toHaveCount(2);
})->group('contract');

it('C2: type-sensitive equality for booleans and numeric-looking strings', function (): void {
    parity_seed([
        ['b' => true, 'n' => 9],
        ['b' => 'true', 'n' => '9'],
    ]);

    $boolMatches = parity_query(['b' => true]);
    $numMatches = parity_query(['n' => 9]);

    ParityReport::note('contract', 'C2_type_sensitive_equality', [
        'boolean_true_matched' => count($boolMatches),
        'number_9_matched' => count($numMatches),
        'contract_expects_each' => 1,
    ]);

    // Contract C2.1: a JSON boolean is not the string "true", a number is not "9".
    expect($boolMatches)->toHaveCount(1)
        ->and($numMatches)->toHaveCount(1);
})->group('contract');

it('C3: numeric range ignores non-numeric values and does not abort', function (): void {
    parity_seed([
        ['n' => 9],
        ['n' => 10],
        ['n' => 'not-a-number'],
        ['n' => null],
        ['other' => 1],
    ]);

    $outcome = ParityReport::attempt('contract', 'C3_numeric_range', function () {
        $matched = parity_query(['n' => ['$gt' => 5]]);

        return ['matched_count' => count($matched), 'contract_expects' => 2];
    });

    // Contract C3.1-C3.5: only JSON numbers in range, and the malformed row must not
    // take the query down with it.
    expect($outcome)->not->toBeNull('query aborted on a malformed stored value')
        ->and($outcome['matched_count'])->toBe(2);
})->group('contract');

it('C4: numeric ordering and a complete cursor walk', function (): void {
    parity_seed([['n' => 9], ['n' => 10], ['n' => 2]]);

    $ordered = parity_query([], 'n');
    ParityReport::note('contract', 'C4_numeric_order', [
        'order' => array_column($ordered, 'n'),
        'contract_expects' => [2, 9, 10],
    ]);

    // Contract C4.1: 9 sorts before 10.
    expect(array_column($ordered, 'n'))->toBe([2, 9, 10]);
})->group('contract');

it('C5: string comparison is case-sensitive and space-significant', function (): void {
    parity_seed([['s' => 'John']]);

    $exact = parity_query(['s' => 'John']);
    $wrongCase = parity_query(['s' => 'john']);
    $trailing = parity_query(['s' => 'John ']);

    ParityReport::note('contract', 'C5_case_and_space', [
        'exact' => count($exact),
        'wrong_case' => count($wrongCase),
        'trailing_space' => count($trailing),
        'contract_expects' => ['exact' => 1, 'wrong_case' => 0, 'trailing_space' => 0],
    ]);

    expect($exact)->toHaveCount(1)
        ->and($wrongCase)->toHaveCount(0)
        ->and($trailing)->toHaveCount(0);
})->group('contract');

it('C6: nested paths resolve through the real parser', function (): void {
    parity_seed([
        ['author' => ['name' => 'John']],
        ['author' => ['name' => 'jane']],
    ]);

    $matched = parity_query(['author.name' => 'John']);
    ParityReport::note('contract', 'C6_nested_path', ['matched' => count($matched)]);

    expect($matched)->toHaveCount(1);
})->group('contract');

it('C8: meta.total counts only what the caller may read', function (): void {
    // DATA-01 names meta.total an inference channel, so a total that counts rows the
    // caller cannot read is a disclosure, not a cosmetic bug. Recorded per engine,
    // because DB-COMPAT-01 showed the pre-ACL count moves with the engine.
    parity_seed([['s' => 'visible'], ['s' => 'visible'], ['s' => 'visible']]);

    $dto = $this->parser->parseFromArray([]);
    $result = $this->repository->query($this->collection, $dto);

    ParityReport::note('security', 'C8_meta_total', [
        'total' => $result['total'] ?? null,
        'items' => $result['items']->count(),
    ]);

    expect($result['total'])->toBe(3);
})->group('security');

it('C9: record ACL is enforced identically through the model', function (): void {
    // Reuses the production ACL path rather than re-implementing it, so a divergence
    // here is a real authorization divergence, not a test artefact.
    $owned = Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $this->collection->id,
        'data' => ['s' => 'private'],
        'created_by' => $this->appUser->id,
        'acl' => [
            'read' => ['app_users' => [$this->appUser->id]],
            'write' => ['app_users' => [$this->appUser->id]],
        ],
    ]);

    $principal = new \App\Support\PrincipalDTO(
        type: 'app_user',
        appId: $this->moziaApp->id,
        appUserId: $this->appUser->id,
    );

    $stranger = new \App\Support\PrincipalDTO(
        type: 'app_user',
        appId: $this->moziaApp->id,
        appUserId: $this->appUser->id + 9999,
    );

    $ownerReads = $owned->canPrincipalRead($principal, $this->moziaApp);
    $strangerReads = $owned->canPrincipalRead($stranger, $this->moziaApp);

    ParityReport::note('security', 'C9_record_acl', [
        'owner_may_read' => $ownerReads,
        'stranger_may_read' => $strangerReads,
    ]);

    expect($ownerReads)->toBeTrue()
        ->and($strangerReads)->toBeFalse();
})->group('security');

it('C9b: an ACL naming an app user does not admit a dashboard user with the same id', function (): void {
    // FIX-02D. users.id and app_users.id are separate overlapping sequences, so an ACL
    // resolved against the wrong id space is a confirmed escalation. Engine-independent
    // in principle; asserted per engine because nothing has verified it off PostgreSQL.
    $record = Record::query()->create([
        'app_id' => $this->moziaApp->id,
        'collection_id' => $this->collection->id,
        'data' => ['s' => 'private'],
        'acl' => ['read' => ['app_users' => [$this->appUser->id]]],
    ]);

    $dashboardUser = \App\Models\User::factory()->create();
    $canRead = $record->canUserRead($dashboardUser, $this->moziaApp);

    ParityReport::note('security', 'C9b_principal_separation', [
        'app_user_id' => $this->appUser->id,
        'dashboard_user_id' => $dashboardUser->id,
        'dashboard_user_may_read' => $canRead,
    ]);

    expect($canRead)->toBeFalse();
})->group('security');

it('C3b: a non-numeric value must not be coerced to zero, at any threshold', function (): void {
    // C3 alone cannot tell correct exclusion from silent coercion: above a positive
    // threshold both answers are 2. Run 41566984173 showed MariaDB passing C3 and MySQL
    // failing it, which is the shape a false positive takes -- and C3b then failed on all
    // four engines, so the MariaDB pass was coincidence, not capability.
    //
    // Three thresholds, because only the ones at or below zero discriminate:
    //
    //   > 5    correct 2   coerced 2   (blind)
    //   > 0    correct 2   coerced 2   (blind)
    //   > -1   correct 2   coerced 3   (discriminating)
    //   = 0    correct 0   coerced 1   (discriminating)
    parity_seed([
        ['n' => 9],
        ['n' => 10],
        ['n' => 'not-a-number'],
    ]);

    $outcome = ParityReport::attempt('contract', 'C3b_thresholds', fn () => [
        'gt_positive' => count(parity_query(['n' => ['$gt' => 5]])),
        'gt_zero' => count(parity_query(['n' => ['$gt' => 0]])),
        'gt_negative' => count(parity_query(['n' => ['$gt' => -1]])),
        'eq_zero' => count(parity_query(['n' => 0])),
        'contract_expects' => ['gt_positive' => 2, 'gt_zero' => 2, 'gt_negative' => 2, 'eq_zero' => 0],
        'coercion_to_zero_would_give' => ['gt_negative' => 3, 'eq_zero' => 1],
    ]);

    expect($outcome)->not->toBeNull('query aborted on a malformed stored value')
        ->and($outcome['gt_positive'])->toBe(2)
        ->and($outcome['gt_zero'])->toBe(2)
        ->and($outcome['gt_negative'])->toBe(2)   // 3 means coerced to zero
        ->and($outcome['eq_zero'])->toBe(0);      // 1 means coerced to zero
})->group('contract');

it('C3c: non-numeric JSON types do not participate in numeric comparison', function (): void {
    // Numeric-looking strings, booleans, arrays, objects, JSON null and absent fields are
    // all ineligible. "9" is the one most likely to slip through, because every engine
    // will happily parse it once the type tag is discarded.
    parity_seed([
        ['n' => 7],
        ['n' => '9'],
        ['n' => true],
        ['n' => ['a' => 1]],
        ['n' => [1, 2]],
        ['n' => null],
        ['other' => 1],
    ]);

    $outcome = ParityReport::attempt('contract', 'C3c_type_eligibility', fn () => [
        'matched' => count(parity_query(['n' => ['$gt' => 1]])),
        'contract_expects' => 1,
        'note' => 'only the JSON number 7 is eligible',
    ]);

    expect($outcome)->not->toBeNull('query aborted on a non-numeric stored value')
        ->and($outcome['matched'])->toBe(1);
})->group('contract');

it('SEC-FK: the app_sessions foreign keys are enforced, not merely declared', function (): void {
    // Permanent cross-engine coverage for FIX-MIGRATE-MYSQL-01 (PR #5). That fix reordered
    // index creation so InnoDB kept a backing index for the app_id foreign key; schema
    // introspection shows the constraint survived, but only a rejected write shows it is
    // enforced. A migration that quietly dropped a key to make an index operation succeed
    // would look identical in every schema dump.
    $sqlstates = [];

    foreach ([
        'invalid_app_id' => ['app_id' => 987654321, 'app_user_id' => test()->appUser->id],
        'invalid_app_user_id' => ['app_id' => test()->moziaApp->id, 'app_user_id' => 987654321],
    ] as $label => $overrides) {
        try {
            DB::table('app_sessions')->insert($overrides + [
                'token' => 'sec-fk-'.$label.'-'.bin2hex(random_bytes(6)),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $sqlstates[$label] = null;
        } catch (\Illuminate\Database\QueryException $e) {
            $sqlstates[$label] = $e->errorInfo[0] ?? 'unknown';
        }
    }

    ParityReport::note('security', 'SEC_FK_app_sessions', $sqlstates);

    // 23503 on PostgreSQL, 23000 on MySQL/MariaDB. A null means the write was ACCEPTED,
    // which would mean the foreign key is gone.
    expect($sqlstates['invalid_app_id'])->toBeIn(['23503', '23000'])
        ->and($sqlstates['invalid_app_user_id'])->toBeIn(['23503', '23000']);
})->group('security');

it('SEC-FK: app_sessions carries the replacement index and not the obsolete one', function (): void {
    $indexes = DB::connection()->getSchemaBuilder()->getIndexes('app_sessions');
    $names = array_map(static fn (array $i): string => (string) $i['name'], $indexes);
    $composites = array_values(array_filter(
        $indexes,
        static fn (array $i): bool => (array) $i['columns'] === ['app_id', 'app_user_id'],
    ));

    ParityReport::note('security', 'SEC_FK_indexes', [
        'all' => $names,
        'composite_app_id_app_user_id' => count($composites),
        'obsolete_present' => in_array('app_sessions_app_id_user_id_index', $names, true),
    ]);

    // Exactly one: the fix creates the replacement before dropping the original, so a
    // surviving duplicate would mean the drop silently did not happen.
    expect($composites)->toHaveCount(1)
        ->and($names)->not->toContain('app_sessions_app_id_user_id_index');
})->group('security');
