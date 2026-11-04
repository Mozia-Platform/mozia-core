<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ApiRequestLog;
use App\Models\RecordVersion;
use App\Support\PrincipalDTO;
use App\Support\Query\RecordQueryBuilder;
use App\Support\Query\RecordQueryParser;
use App\Support\Security\FieldVisibility;
use App\Support\Security\SensitiveDataRedactor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Modules\Apps\app\Models\App;
use Modules\Collections\app\Models\Collection;
use Modules\Records\app\Models\Record;

class DevtoolsController extends Controller
{
    public function __construct(private readonly SensitiveDataRedactor $redactor) {}

    public function recordVersions(Request $request, App $app): JsonResponse
    {
        Gate::authorize('viewDevtools', $app);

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

                return $this->redactor->redact($payload);
            });

        return response()->json([
            'success' => true,
            'data' => $versions,
        ]);
    }

    public function recordsByCollection(Request $request, App $app): JsonResponse
    {
        Gate::authorize('viewDevtools', $app);

        $request->validate([
            'collection_id' => 'required|integer',
        ]);

        $user = $request->user();
        $records = Record::where('app_id', $app->id)
            ->where('collection_id', $request->input('collection_id'))
            ->select('id', 'data', 'acl', 'created_at')
            ->orderByDesc('created_at')
            ->limit(200)
            ->get()
            ->filter(fn (Record $record): bool => $user !== null && $record->canUserRead($user, $app))
            ->map(fn (Record $record): array => [
                'id' => $record->id,
                'data' => $this->redactor->redact($record->getFilteredDataForUser($user, $app)),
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
        Gate::authorize('viewDevtools', $app);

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

        $logs = ApiRequestLog::where('app_id', $app->id)
            ->orderByDesc('created_at')
            ->limit((int) $request->input('limit', 100))
            ->get()
            ->map(fn (ApiRequestLog $log): mixed => $this->redactor->redact($log->toArray()));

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

        return response()->json([
            'success' => true,
            'data' => [
                'method' => $log->method,
                'endpoint' => $log->endpoint,
                'request_body' => $this->redactor->redact($log->request_body),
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
