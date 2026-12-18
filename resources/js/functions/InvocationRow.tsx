import { ChevronDown, ChevronRight, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { functionsRuntimeApi } from '@/services/api';
import type { FunctionInvocation } from '@/types';
import { Badge } from '@/ui/badge';
import { statusLabel, statusVariant } from './functionStatus';

type Props = {
    appId: number;
    functionId: number;
    invocation: FunctionInvocation;
};

function when(value: string | null | undefined): string {
    return value ? new Date(value).toLocaleString() : '—';
}

/**
 * One invocation summary row. Expanding lazily loads the bounded, redacted detail (result, logs,
 * error) — the server never sends a secret or unbounded body.
 */
export function InvocationRow({ appId, functionId, invocation }: Props) {
    const [expanded, setExpanded] = useState(false);
    const [detail, setDetail] = useState<FunctionInvocation | null>(null);
    const [loading, setLoading] = useState(false);

    async function toggle() {
        const next = !expanded;
        setExpanded(next);
        if (next && detail === null) {
            setLoading(true);
            try {
                const res = await functionsRuntimeApi.invocation(
                    appId,
                    functionId,
                    invocation.id,
                );
                setDetail(res.data);
            } catch {
                setDetail(invocation);
            } finally {
                setLoading(false);
            }
        }
    }

    return (
        <div className="text-sm">
            <button
                type="button"
                onClick={toggle}
                className="flex w-full flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-left"
                aria-expanded={expanded}
            >
                {expanded ? (
                    <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                ) : (
                    <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                )}
                <Badge variant={statusVariant(invocation.status)}>
                    {statusLabel(invocation.status)}
                </Badge>
                <span className="text-muted-foreground">{invocation.mode}</span>
                <span className="text-muted-foreground">
                    {invocation.trigger}
                </span>
                {invocation.duration_ms != null && (
                    <span className="text-muted-foreground">
                        {invocation.duration_ms} ms
                    </span>
                )}
                {invocation.error_code && (
                    <span className="text-destructive">
                        {invocation.error_code}
                    </span>
                )}
                <span className="ml-auto font-mono text-xs text-muted-foreground">
                    {invocation.correlation_id.slice(0, 8)}
                </span>
                <span className="text-xs text-muted-foreground">
                    {when(invocation.created_at)}
                </span>
            </button>

            {expanded && (
                <div className="border-t bg-muted/30 px-3 py-3">
                    {loading ? (
                        <p className="flex items-center gap-2 text-sm text-muted-foreground">
                            <Loader2 className="size-4 animate-spin" />
                            Loading…
                        </p>
                    ) : (
                        <div className="flex flex-col gap-2">
                            {detail?.error_message && (
                                <p className="text-sm text-destructive">
                                    {detail.error_message}
                                </p>
                            )}
                            {detail?.result !== undefined &&
                                detail?.result !== null && (
                                    <div>
                                        <p className="text-xs font-semibold">
                                            Result
                                        </p>
                                        <pre className="overflow-x-auto rounded bg-background p-2 font-mono text-xs">
                                            {JSON.stringify(
                                                detail.result,
                                                null,
                                                2,
                                            )}
                                        </pre>
                                    </div>
                                )}
                            {detail?.logs && (
                                <div>
                                    <p className="text-xs font-semibold">
                                        Logs
                                    </p>
                                    <pre className="overflow-x-auto rounded bg-background p-2 font-mono text-xs whitespace-pre-wrap">
                                        {detail.logs}
                                    </pre>
                                </div>
                            )}
                            {detail?.truncated && (
                                <p className="text-xs text-warning">
                                    Output was truncated.
                                </p>
                            )}
                            {!detail?.error_message &&
                                (detail?.result === undefined ||
                                    detail?.result === null) &&
                                !detail?.logs && (
                                    <p className="text-sm text-muted-foreground">
                                        No output recorded.
                                    </p>
                                )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
