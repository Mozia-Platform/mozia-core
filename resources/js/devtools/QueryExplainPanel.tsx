import {
    AlertTriangle,
    CheckCircle2,
    Database,
    Gauge,
    Search,
    Zap,
} from 'lucide-react';
import { JsonViewer } from '@/devtools/JsonViewer';
import type { QueryExplainResult } from '@/types';
import { Badge } from '@/ui/badge';
import { Skeleton } from '@/ui/skeleton';

type QueryExplainPanelProps = {
    result: QueryExplainResult | null;
    loading: boolean;
};

/**
 * Displays SQL EXPLAIN analysis with performance metrics.
 * Shows index usage, estimated cost, rows examined, and a performance
 * score with actionable recommendations.
 */
export function QueryExplainPanel({ result, loading }: QueryExplainPanelProps) {
    if (loading) {
        return (
            <div className="space-y-4">
                <div className="grid grid-cols-4 gap-3">
                    {Array.from({ length: 4 }).map((_, i) => (
                        <div
                            key={i}
                            className="space-y-2 rounded-lg border p-3"
                        >
                            <Skeleton className="h-3 w-16" />
                            <Skeleton className="h-6 w-12" />
                        </div>
                    ))}
                </div>
                <Skeleton className="h-12 w-full" />
                <Skeleton className="h-24 w-full" />
            </div>
        );
    }

    if (!result) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    Execute a query to see the explain plan.
                </p>
            </div>
        );
    }

    const isIndexed = result.index_used !== 'sequential_scan';
    const performanceScore = calculatePerformanceScore(result);
    const scoreColor = getScoreColor(performanceScore);

    return (
        <div className="space-y-4">
            {/* Metric cards */}
            <div className="grid grid-cols-4 gap-3">
                <MetricCard
                    icon={Search}
                    label="Index Used"
                    value={
                        <Badge variant={isIndexed ? 'default' : 'destructive'}>
                            {result.index_used}
                        </Badge>
                    }
                />
                <MetricCard
                    icon={Gauge}
                    label="Est. Cost"
                    value={
                        <span className="text-lg font-bold">{result.cost}</span>
                    }
                />
                <MetricCard
                    icon={Database}
                    label="Rows Examined"
                    value={
                        <span className="text-lg font-bold">
                            {result.rows_examined.toLocaleString()}
                        </span>
                    }
                />
                <MetricCard
                    icon={Zap}
                    label="Performance"
                    value={
                        <div className="flex items-center gap-2">
                            <span className={`text-lg font-bold ${scoreColor}`}>
                                {performanceScore}/100
                            </span>
                        </div>
                    }
                />
            </div>

            {/* Performance indicator */}
            <div
                className={`flex items-center gap-3 rounded-lg border p-3 ${
                    isIndexed
                        ? 'border-green-200 bg-green-50 dark:border-green-800 dark:bg-green-950'
                        : 'border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-950'
                }`}
            >
                {isIndexed ? (
                    <CheckCircle2 className="size-5 shrink-0 text-green-600" />
                ) : (
                    <AlertTriangle className="size-5 shrink-0 text-amber-600" />
                )}
                <div className="min-w-0">
                    <p className="text-sm font-medium">
                        {isIndexed
                            ? 'Query is using an index — good performance expected.'
                            : 'Query performs a sequential scan — consider adding an index.'}
                    </p>
                    {!isIndexed && result.conditions_count > 0 && (
                        <p className="mt-1 text-xs text-muted-foreground">
                            {result.conditions_count} condition(s) could benefit
                            from a composite index on the queried fields.
                        </p>
                    )}
                </div>
            </div>

            {/* SQL with copy */}
            <div>
                <p className="mb-1 text-xs font-medium text-muted-foreground">
                    Generated SQL
                </p>
                <pre className="overflow-x-auto rounded-lg border bg-muted/30 p-3 font-mono text-xs leading-relaxed">
                    {formatSql(result.sql)}
                </pre>
                {result.bindings.length > 0 && (
                    <p className="mt-1 text-xs text-muted-foreground">
                        Bindings: [{result.bindings.map(String).join(', ')}]
                    </p>
                )}
            </div>

            {/* Explain plan */}
            <div>
                <p className="mb-1 text-xs font-medium text-muted-foreground">
                    Explain Plan
                </p>
                <JsonViewer data={result.explain} />
            </div>
        </div>
    );
}

function MetricCard({
    icon: Icon,
    label,
    value,
}: {
    icon: React.ComponentType<{ className?: string }>;
    label: string;
    value: React.ReactNode;
}) {
    return (
        <div className="rounded-lg border p-3">
            <div className="mb-1 flex items-center gap-2 text-xs font-medium text-muted-foreground">
                <Icon className="size-3.5" />
                {label}
            </div>
            <div>{value}</div>
        </div>
    );
}

function calculatePerformanceScore(result: QueryExplainResult): number {
    let score = 100;
    if (result.index_used === 'sequential_scan') score -= 40;
    if (result.rows_examined > 10000) score -= 20;
    else if (result.rows_examined > 1000) score -= 10;
    if (result.cost > 100) score -= 15;
    else if (result.cost > 50) score -= 5;
    return Math.max(0, score);
}

function getScoreColor(score: number): string {
    if (score >= 80) return 'text-green-600';
    if (score >= 50) return 'text-amber-600';
    return 'text-red-600';
}

function formatSql(sql: string): string {
    return sql
        .replace(
            /\b(SELECT|FROM|WHERE|AND|OR|ORDER BY|LIMIT|JOIN|LEFT JOIN|INNER JOIN|GROUP BY|HAVING)\b/gi,
            '\n$1',
        )
        .trim();
}
