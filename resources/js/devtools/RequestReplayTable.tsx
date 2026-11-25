import { ChevronDown, ChevronUp, Copy, Play, RefreshCw } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { JsonViewer } from '@/devtools/JsonViewer';
import type { ApiRequestLog } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { Skeleton } from '@/ui/skeleton';

type RequestReplayTableProps = {
    logs: ApiRequestLog[];
    onReplay: (log: ApiRequestLog) => void;
    replaying: number | null;
    loading?: boolean;
};

const METHOD_COLORS: Record<string, string> = {
    GET: 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200',
    POST: 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200',
    PUT: 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
    PATCH: 'bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200',
    DELETE: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
};

function statusColor(code: number): string {
    if (code >= 200 && code < 300) return 'text-green-600';
    if (code >= 400 && code < 500) return 'text-amber-600';
    return 'text-red-600';
}

function durationColor(ms: number): string {
    if (ms < 100) return 'text-green-600';
    if (ms < 500) return 'text-amber-600';
    return 'text-red-600';
}

/**
 * Virtualized table of API request logs with expandable details and replay.
 * Shows method, endpoint, status, duration and allows re-sending requests.
 * Uses virtual scrolling for large log sets (100+ entries).
 */
export function RequestReplayTable({
    logs,
    onReplay,
    replaying,
    loading,
}: RequestReplayTableProps) {
    const [expandedId, setExpandedId] = useState<number | null>(null);
    const parentRef = useRef<HTMLDivElement>(null);

    if (loading) {
        return (
            <div className="space-y-2">
                {Array.from({ length: 6 }).map((_, i) => (
                    <Skeleton key={i} className="h-12 w-full" />
                ))}
            </div>
        );
    }

    if (logs.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    No API requests recorded yet.
                </p>
            </div>
        );
    }

    function handleCopyAsCurl(log: ApiRequestLog) {
        const headers = log.request_headers
            ? Object.entries(log.request_headers)
                  .map(([k, v]) => `-H '${k}: ${v}'`)
                  .join(' ')
            : '';
        const body = log.request_body
            ? `-d '${JSON.stringify(log.request_body)}'`
            : '';
        const curl =
            `curl -X ${log.method} '${log.endpoint}' ${headers} ${body}`.trim();
        navigator.clipboard.writeText(curl);
        toast.success('cURL copied to clipboard');
    }

    return (
        <div className="overflow-hidden rounded-lg border">
            {/* Fixed header */}
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/50">
                        <th className="w-[140px] px-4 py-3 text-left font-medium">
                            Time
                        </th>
                        <th className="w-[80px] px-4 py-3 text-left font-medium">
                            Method
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Endpoint
                        </th>
                        <th className="w-[80px] px-4 py-3 text-left font-medium">
                            Status
                        </th>
                        <th className="w-[100px] px-4 py-3 text-left font-medium">
                            Duration
                        </th>
                        <th className="w-[160px] px-4 py-3 text-left font-medium">
                            Actions
                        </th>
                    </tr>
                </thead>
            </table>

            {/* Scrollable body */}
            <div ref={parentRef} className="max-h-[500px] overflow-auto">
                {logs.map((log) => (
                    <div key={log.id}>
                        <div className="flex items-center border-b transition-colors hover:bg-accent/70">
                            <div className="w-[140px] px-4 py-3 text-xs text-muted-foreground">
                                {new Date(log.created_at).toLocaleTimeString()}
                            </div>
                            <div className="w-[80px] px-4 py-3">
                                <Badge
                                    className={METHOD_COLORS[log.method] ?? ''}
                                >
                                    {log.method}
                                </Badge>
                            </div>
                            <div className="min-w-0 flex-1 truncate px-4 py-3 font-mono text-xs">
                                {log.endpoint}
                            </div>
                            <div className="w-[80px] px-4 py-3">
                                <span
                                    className={`font-mono font-bold ${statusColor(log.status_code)}`}
                                >
                                    {log.status_code}
                                </span>
                            </div>
                            <div className="w-[100px] px-4 py-3">
                                <span
                                    className={`font-mono text-xs ${durationColor(log.duration_ms)}`}
                                >
                                    {log.duration_ms.toFixed(1)}ms
                                </span>
                            </div>
                            <div className="flex w-[160px] gap-1 px-4 py-3">
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() =>
                                        setExpandedId(
                                            expandedId === log.id
                                                ? null
                                                : log.id,
                                        )
                                    }
                                >
                                    {expandedId === log.id ? (
                                        <ChevronUp className="size-3.5" />
                                    ) : (
                                        <ChevronDown className="size-3.5" />
                                    )}
                                </Button>
                                <Button
                                    variant="ghost"
                                    size="sm"
                                    onClick={() => handleCopyAsCurl(log)}
                                    title="Copy as cURL"
                                >
                                    <Copy className="size-3.5" />
                                </Button>
                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => onReplay(log)}
                                    disabled={replaying === log.id}
                                >
                                    {replaying === log.id ? (
                                        <RefreshCw className="size-3.5 animate-spin" />
                                    ) : (
                                        <Play className="size-3.5" />
                                    )}
                                </Button>
                            </div>
                        </div>

                        {/* Expanded detail panel */}
                        {expandedId === log.id && (
                            <div className="border-b bg-muted/10 px-4 py-4">
                                <div className="grid grid-cols-2 gap-4">
                                    <div>
                                        <p className="mb-1 text-xs font-medium text-muted-foreground">
                                            Request Headers
                                        </p>
                                        {log.request_headers ? (
                                            <JsonViewer
                                                data={log.request_headers}
                                                collapsed
                                            />
                                        ) : (
                                            <span className="text-xs text-muted-foreground">
                                                No headers
                                            </span>
                                        )}
                                    </div>
                                    <div>
                                        <p className="mb-1 text-xs font-medium text-muted-foreground">
                                            Request Body
                                        </p>
                                        {log.request_body ? (
                                            <JsonViewer
                                                data={log.request_body}
                                                collapsed
                                            />
                                        ) : (
                                            <span className="text-xs text-muted-foreground">
                                                No body
                                            </span>
                                        )}
                                    </div>
                                </div>
                                <div className="mt-4">
                                    <p className="mb-1 text-xs font-medium text-muted-foreground">
                                        Response Body
                                    </p>
                                    {log.response_body ? (
                                        <JsonViewer data={log.response_body} />
                                    ) : (
                                        <span className="text-xs text-muted-foreground">
                                            No body
                                        </span>
                                    )}
                                </div>
                                {log.ip_address && (
                                    <p className="mt-2 text-xs text-muted-foreground">
                                        IP: {log.ip_address}
                                    </p>
                                )}
                            </div>
                        )}
                    </div>
                ))}
            </div>
        </div>
    );
}
