<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiRequestLog;
use App\Models\RecordVersion;
use App\Support\Database\Dialect\DialectResolver;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordQueryBuilder;
use App\Support\Query\RecordQueryParser;
use App\Support\Query\RecordReadScope;
use App\Support\Records\RecordJsonShape;
use App\Support\Security\FieldVisibility;
use App\Support\Security\SensitiveDataRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

/**
 * DevTools API (off unless MOZIA_DEVTOOLS_ENABLED=true; every route then needs
 * `devtools.read`, replay `devtools.replay`). Only dashboard members reach it: no app key
 * type holds either capability, and app users are not dashboard users.
 *
 * What each route may return:
 *  - record diagnostics (record versions, records by collection, query explain): record
 *    data, so they also need `records.read`, and each record passes its read ACL and
 *    loses its hidden fields, as on the records API;
 *  - request logs and replay: method, endpoint, status, duration, address and redacted
 *    headers for anyone with `devtools.read`. The stored request and response bodies are
 *    other callers' traffic, which no record ACL or field privacy filtered for this
 *    reader, so they are returned only to a reader who can read all of the app's data
 *    anyway (canReadLoggedBodies); for everyone else they are null and
 *    `bodies_withheld` is true;
 *  - everything passes SensitiveDataRedactor: keys, tokens, secrets, passwords, cookies,
 *    credentials and email addresses never leave, whoever reads.
 */
class DevtoolsController extends Controller
{
    public const DEFAULT_LOG_LIMIT = 100;

    /** The most request logs one call returns: the size of the API debugger page. */
    public const MAX_LOG_LIMIT = 200;

    public function __construct(private readonly SensitiveDataRedactor $redactor) {}

    /**
     * The number of request logs actually returned for a requested one.
     *
     * `limit` used to reach the query as sent. A negative value makes the query builder
     * drop the LIMIT clause, so `?limit=-1` returned every stored request of the app
     * (30 days by default), as did any very large value.
     */
    public static function clampLogLimit(int $limit): int
    {
        return max(1, min($limit, self::MAX_LOG_LIMIT));
    }

    /**
     * Whether the caller may see the stored request and response bodies of the app's
     * logged requests.
     *
     * Those bodies are what other principals sent and received: an app user's private
     * record, a field hidden from this member's role. Re-serving them under
     * `devtools.read` alone let a member read data the records API refuses them. They
     * are shown only to a caller who could read every record and field of the app
     * already: one who may create a master key (AppPolicy::manageMasterKeys), since that
     * key bypasses record ACL and field privacy. That is the owner and a member of the
     * system Admin role that still holds `keys.manage`; super admins pass Gate::before.
     * A custom role with `keys.manage` manages the other keys but cannot create a master
     * key (MZ-2026-009), so it does not qualify.
     *
     * manageMasterKeys comes with the MZ-2026-009 fix, which is merged before this
     * change. Where it is missing the ability is undefined and Gate refuses everyone
     * but super admins: the bodies are withheld, never shown.
     */
    public static function canReadLoggedBodies(App $app): bool
    {
        return Gate::allows('manageMasterKeys', $app);
    }

    /**
     * One request log as DevTools returns it: redacted, with the bodies withheld unless
     * $showBodies.
     *
     * @return array<string, mixed>
     */
    public static function presentLog(ApiRequestLog $log, SensitiveDataRedactor $redactor, bool $showBodies): array
    {
        $payload = $log->toArray();

        if (! $showBodies) {
            $payload['request_body'] = null;
            $payload['response_body'] = null;
        }

        $payload = $redactor->redact($payload);
        $payload['bodies_withheld'] = ! $showBodies;

        return $payload;
    }

    /**
     * Record diagnostics return record data: `devtools.read` and `records.read`.
     */
    protected function authorizeRecordDiagnostics(App $app): void
    {
        Gate::authorize('viewDevtools', $app);
        Gate::authorize('readRecords', $app);
    }

    public function recordVersions(Request $request, App $app): JsonResponse
    {
        $this->authorizeRecordDiagnostics($app);

        $request->validate([
            'record_id' => 'required|integer',
        ]);

        $record = Record::query()
            ->where('app_id', $app->id)
            ->whereKey($request->integer('record_id'))
            ->firstOrFail();
        $user = $request->user();

        if ($user === null || ! $record->canUserRead($user, $app)) {
            abort(404);
        }

        $hiddenFields = $record->getHiddenFieldsForUser($user, $app);
        $versions = RecordVersion::where('app_id', $app->id)
            ->where('record_id', $request->input('record_id'))
            ->orderBy('created_at')
            ->get()
            ->map(function (RecordVersion $version) use ($hiddenFields): array {
                $payload = $version->toArray();
                $payload['data'] = array_diff_key($version->data ?? [], array_flip($hiddenFields));
                $payload = $this->redactor->redact($payload);

                // Stage 2 G1: a version's data is a JSON object like the record's own,
                // also when it was stored as a list or what is left has keys 0..n-1.
                if (is_array($payload['data'] ?? null)) {
                    $payload['data'] = RecordJsonShape::object($payload['data']);
                }

                return $payload;
            });

        return response()->json([
            'success' => true,
            'data' => $versions,
        ]);
    }

    public function recordsByCollection(Request $request, App $app): JsonResponse
    {
        $this->authorizeRecordDiagnostics($app);

        $request->validate([
            'collection_id' => 'required|integer',
        ]);

        $user = $request->user();

        if ($user === null) {
            return response()->json(['success' => true, 'data' => []]);
        }

        // The read ACL is part of the query (RecordReadScope), so the 200 rows are the 200
        // newest READABLE records. They used to be the 200 newest records, thinned in PHP
        // afterwards: short whenever newer records were hidden from the reader.
        $query = Record::where('app_id', $app->id)
            ->where('collection_id', $request->input('collection_id'));

        RecordReadScope::resolve($user, $app)->apply($query);

        $records = $query
            ->select('id', 'data', 'acl', 'created_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            // Defence in depth over the returned rows only (contract rule 2).
            ->filter(fn (Record $record): bool => $record->canUserRead($user, $app))
            ->map(fn (Record $record): array => [
                'id' => $record->id,
                // Stage 2 G1: a JSON object, as in every other record body.
                'data' => RecordJsonShape::object((array) $this->redactor->redact($record->getFilteredDataForUser($user, $app))),
                'created_at' => $record->created_at,
            ])
            ->values();

        return response()->json([
            'success' => true,
            'data' => $records,
        ]);
    }

    public function queryExplain(Request $request, App $app): JsonResponse
    {
        $this->authorizeRecordDiagnostics($app);

        $request->validate([
            'collection_id' => 'required|integer',
        ]);

        $collection = Collection::where('app_id', $app->id)
            ->where('id', $request->input('collection_id'))
            ->firstOrFail();

        $parser = app(RecordQueryParser::class);
        $queryBuilder = app(RecordQueryBuilder::class);
        $queryDto = $parser->fromRequest($request);

        // Same parser and same query surface as the records listing, so it needs the
        // same gate. The plan and rows_examined move with the queried value, which is
        // a weaker oracle than a result count but an oracle on the same field.
        $hidden = app(FieldVisibility::class)->hiddenInCollection(
            $collection->id,
            $request->user(),
            $request->attributes->get('principal') instanceof PrincipalDTO
                ? $request->attributes->get('principal')
                : null,
            $app,
        );

        $offending = app(FieldVisibility::class)->firstHiddenFieldIn($queryDto->referencedDataFields(), $hidden);

        abort_if(
            $offending !== null,
            422,
            "Cannot filter or order by '{$offending}': it is not readable for you.",
        );

        $query = $queryBuilder->buildForExplain($collection, $queryDto);

        $sql = $query->toSql();
        $bindings = $query->getBindings();

        $explain = [];
        try {
            $explainResults = DB::select('EXPLAIN '.$sql, $bindings);
            $explain = $this->redactor->redactQueryPlan(
                array_map(fn ($row) => (array) $row, $explainResults),
            );
        } catch (\Throwable) {
            $explain = [['plan' => 'EXPLAIN not available for this database driver']];
        }

        $indexInfo = $this->analyzeIndexUsage($explain);

        return response()->json([
            'success' => true,
            'data' => [
                // The plan's shape is the engine's own; say which engine produced it.
                'engine' => app(DialectResolver::class)->for(DB::connection())->engine()->value,
                'sql' => $sql,
                'bindings' => $this->redactor->redactBindings($bindings),
                'explain' => $explain,
                'index_used' => $indexInfo['index'],
                'cost' => $indexInfo['cost'],
                'rows_examined' => $indexInfo['rows'],
                'conditions_count' => $this->countConditions($queryDto->conditions),
            ],
        ]);
    }

    public function apiRequestLogs(Request $request, App $app): JsonResponse
    {
        Gate::authorize('viewDevtools', $app);

        $showBodies = self::canReadLoggedBodies($app);

        $logs = ApiRequestLog::where('app_id', $app->id)
            ->orderByDesc('created_at')
            ->limit(self::clampLogLimit((int) $request->input('limit', self::DEFAULT_LOG_LIMIT)))
            ->get()
            ->map(fn (ApiRequestLog $log): mixed => self::presentLog($log, $this->redactor, $showBodies));

        return response()->json([
            'success' => true,
            'data' => $logs,
        ]);
    }

    public function replayRequest(Request $request, App $app): JsonResponse
    {
        Gate::authorize('replayDevtools', $app);

        $request->validate([
            'log_id' => 'required|integer',
        ]);

        $log = ApiRequestLog::where('app_id', $app->id)
            ->where('id', $request->input('log_id'))
            ->firstOrFail();

        $showBodies = self::canReadLoggedBodies($app);

        return response()->json([
            'success' => true,
            'data' => [
                'method' => $log->method,
                'endpoint' => $log->endpoint,
                'request_body' => $showBodies ? $this->redactor->redact($log->request_body) : null,
                'bodies_withheld' => ! $showBodies,
                'original_status' => $log->status_code,
                'original_duration_ms' => $log->duration_ms,
            ],
        ]);
    }

    /**
     * @param  array<int, array{field?: string, operator?: mixed, value?: mixed}|array{logic?: string, conditions?: array}>  $conditions
     */
    protected function countConditions(array $conditions): int
    {
        $count = 0;
        foreach ($conditions as $c) {
            if (isset($c['logic'], $c['conditions'])) {
                $count += $this->countConditions($c['conditions']);
            } else {
                $count++;
            }
        }

        return $count;
    }

    protected function analyzeIndexUsage(array $explain): array
    {
        $index = 'sequential_scan';
        $cost = 0.0;
        $rows = 0;

        foreach ($explain as $row) {
            // MySQL and MariaDB answer EXPLAIN with one row per table and named columns
            // (type, key, rows) rather than PostgreSQL's plan text.
            if (array_key_exists('key', $row) && array_key_exists('rows', $row)) {
                if (is_string($row['key']) && $row['key'] !== '') {
                    $index = $row['key'];
                }

                $rows += (int) $row['rows'];

                continue;
            }

            $plan = implode(' ', array_values($row));

            if (preg_match('/Index Scan|Index Only Scan|Bitmap Index Scan/i', $plan)) {
                if (preg_match('/using\s+(\w+)/i', $plan, $m)) {
                    $index = $m[1];
                } else {
                    $index = 'index_scan';
                }
            }

            if (preg_match('/cost=[\d.]+\.\.([\d.]+)/i', $plan, $m)) {
                $cost = (float) $m[1];
            }

            if (preg_match('/rows=(\d+)/i', $plan, $m)) {
                $rows = (int) $m[1];
            }
        }

        if ($index === 'sequential_scan' && str_contains(strtolower(implode(' ', array_map(fn ($r) => implode(' ', array_values($r)), $explain))), 'scan')) {
            $index = 'sequential_scan';
        }

        return [
            'index' => $index,
            'cost' => round($cost, 2),
            'rows' => $rows,
        ];
    }
}
