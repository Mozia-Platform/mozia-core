import { CheckCircle2, XCircle, MinusCircle } from 'lucide-react';
import { useMemo } from 'react';
import { JsonViewer } from '@/devtools/JsonViewer';
import { Badge } from '@/ui/badge';

type MatchCondition = {
    field: string;
    operator: string;
    value: unknown;
    recordValue: unknown;
    matched: boolean;
    fieldExists: boolean;
};

type SubscriptionVisualizerProps = {
    queryJson: string;
    record: Record<string, unknown> | null;
};

/**
 * Evaluates subscription query conditions against a test record.
 * Supports MongoDB-style operators ($eq, $ne, $gt, $gte, $lt, $lte,
 * $in, $nin, $exists, $regex).
 */
function evaluateConditions(
    query: Record<string, unknown>,
    record: Record<string, unknown>,
): MatchCondition[] {
    const conditions: MatchCondition[] = [];

    for (const [field, spec] of Object.entries(query)) {
        const recordValue = record[field];
        const fieldExists = field in record;

        if (typeof spec === 'object' && spec !== null && !Array.isArray(spec)) {
            for (const [op, expected] of Object.entries(
                spec as Record<string, unknown>,
            )) {
                const matched = evaluateOp(op, recordValue, expected);
                conditions.push({
                    field,
                    operator: op,
                    value: expected,
                    recordValue,
                    matched,
                    fieldExists,
                });
            }
        } else {
            conditions.push({
                field,
                operator: '$eq',
                value: spec,
                recordValue,
                matched: recordValue === spec,
                fieldExists,
            });
        }
    }

    return conditions;
}

function evaluateOp(
    op: string,
    recordValue: unknown,
    expected: unknown,
): boolean {
    switch (op) {
        case '$eq':
            return recordValue === expected;
        case '$ne':
            return recordValue !== expected;
        case '$gt':
            return (
                typeof recordValue === 'number' &&
                typeof expected === 'number' &&
                recordValue > expected
            );
        case '$gte':
            return (
                typeof recordValue === 'number' &&
                typeof expected === 'number' &&
                recordValue >= expected
            );
        case '$lt':
            return (
                typeof recordValue === 'number' &&
                typeof expected === 'number' &&
                recordValue < expected
            );
        case '$lte':
            return (
                typeof recordValue === 'number' &&
                typeof expected === 'number' &&
                recordValue <= expected
            );
        case '$in':
            return Array.isArray(expected) && expected.includes(recordValue);
        case '$nin':
            return Array.isArray(expected) && !expected.includes(recordValue);
        case '$exists':
            return expected
                ? recordValue !== undefined && recordValue !== null
                : recordValue === undefined || recordValue === null;
        case '$regex':
            return (
                typeof recordValue === 'string' &&
                typeof expected === 'string' &&
                new RegExp(expected).test(recordValue)
            );
        default:
            return false;
    }
}

/**
 * Visualizes subscription match evaluation with per-field breakdown.
 * Shows each condition as match/no-match with actual vs expected values,
 * plus a summary verdict for the overall subscription trigger result.
 */
export function SubscriptionVisualizer({
    queryJson,
    record,
}: SubscriptionVisualizerProps) {
    const { query, parseError } = useMemo(() => {
        try {
            const parsed = queryJson.trim() ? JSON.parse(queryJson) : {};
            return {
                query: parsed as Record<string, unknown>,
                parseError: false,
            };
        } catch {
            return { query: {} as Record<string, unknown>, parseError: true };
        }
    }, [queryJson]);

    if (parseError) {
        return (
            <div className="rounded-lg border border-destructive/50 bg-destructive/10 p-3 text-sm text-destructive">
                Invalid query JSON — check syntax and try again.
            </div>
        );
    }

    if (!record || Object.keys(query).length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    Enter a subscription query and a test record to see matching
                    results.
                </p>
            </div>
        );
    }

    const conditions = evaluateConditions(query, record);
    const matchedCount = conditions.filter((c) => c.matched).length;
    const allMatched = conditions.every((c) => c.matched);

    return (
        <div className="space-y-4">
            {/* Overall verdict */}
            <div
                className={`flex items-center gap-3 rounded-lg border p-4 ${
                    allMatched
                        ? 'border-green-200 bg-green-50 dark:border-green-800 dark:bg-green-950'
                        : 'border-red-200 bg-red-50 dark:border-red-800 dark:bg-red-950'
                }`}
            >
                {allMatched ? (
                    <CheckCircle2 className="size-6 shrink-0 text-green-600" />
                ) : (
                    <XCircle className="size-6 shrink-0 text-red-600" />
                )}
                <div>
                    <p className="font-semibold">
                        {allMatched
                            ? 'MATCH — Subscription would trigger'
                            : 'NO MATCH — Subscription would NOT trigger'}
                    </p>
                    <p className="text-sm text-muted-foreground">
                        {matchedCount} / {conditions.length} conditions passed
                    </p>
                </div>
                {/* Progress bar */}
                <div className="ml-auto flex items-center gap-2">
                    <div className="h-2 w-24 overflow-hidden rounded-full bg-muted">
                        <div
                            className={`h-full transition-all ${allMatched ? 'bg-green-500' : 'bg-red-500'}`}
                            style={{
                                width: `${(matchedCount / conditions.length) * 100}%`,
                            }}
                        />
                    </div>
                    <span className="text-xs font-medium text-muted-foreground">
                        {Math.round((matchedCount / conditions.length) * 100)}%
                    </span>
                </div>
            </div>

            {/* Per-field condition breakdown */}
            <div className="space-y-2">
                {conditions.map((c, i) => (
                    <div
                        key={i}
                        className={`flex items-center gap-3 rounded-lg border p-3 transition-colors ${
                            c.matched
                                ? 'border-green-200 bg-green-50/50 dark:border-green-800/50 dark:bg-green-950/30'
                                : 'border-red-200 bg-red-50/50 dark:border-red-800/50 dark:bg-red-950/30'
                        }`}
                    >
                        {c.matched ? (
                            <CheckCircle2 className="size-4 shrink-0 text-green-600" />
                        ) : !c.fieldExists ? (
                            <MinusCircle className="size-4 shrink-0 text-amber-500" />
                        ) : (
                            <XCircle className="size-4 shrink-0 text-red-600" />
                        )}
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center gap-1.5 text-sm">
                                <span className="font-mono font-medium">
                                    {c.field}
                                </span>
                                <Badge
                                    variant="outline"
                                    className="mx-1 text-[10px]"
                                >
                                    {c.operator}
                                </Badge>
                                <span className="font-mono text-muted-foreground">
                                    {JSON.stringify(c.value)}
                                </span>
                            </div>
                            {!c.fieldExists && (
                                <p className="mt-0.5 text-[10px] text-amber-600">
                                    Field does not exist in record
                                </p>
                            )}
                        </div>
                        <div className="shrink-0 text-right text-xs text-muted-foreground">
                            <span className="text-[10px] tracking-wider uppercase">
                                actual
                            </span>
                            <br />
                            <span className="font-mono">
                                {JSON.stringify(c.recordValue ?? null)}
                            </span>
                        </div>
                    </div>
                ))}
            </div>

            {/* Side-by-side JSON view */}
            <div className="grid grid-cols-2 gap-4">
                <div>
                    <p className="mb-1 text-xs font-medium text-muted-foreground">
                        Subscription Query
                    </p>
                    <JsonViewer data={query} />
                </div>
                <div>
                    <p className="mb-1 text-xs font-medium text-muted-foreground">
                        Test Record
                    </p>
                    <JsonViewer data={record} />
                </div>
            </div>
        </div>
    );
}
