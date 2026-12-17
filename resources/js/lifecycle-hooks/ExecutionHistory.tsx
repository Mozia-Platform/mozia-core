import { History as HistoryIcon, Loader2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { lifecycleHooksApi } from '@/services/api';
import type { LifecycleHookExecution } from '@/types';
import { Badge } from '@/ui/badge';
import { outcomeLabel, outcomeVariant } from './hookStatus';

type Props = {
    appId: number;
    hookId: number;
};

function when(value: string | null): string {
    return value ? new Date(value).toLocaleString() : '—';
}

/**
 * Lazily-loaded execution history / diagnostics for one hook. Shows each run's outcome, HTTP code,
 * duration and a bounded, pre-redacted error reason — the server never sends a secret, signature or
 * full body. Executions are append-only diagnostics, so there is nothing to retry here.
 */
export function ExecutionHistory({ appId, hookId }: Props) {
    const [executions, setExecutions] = useState<
        LifecycleHookExecution[] | null
    >(null);
    const [loading, setLoading] = useState(false);

    async function load() {
        setLoading(true);
        try {
            const res = await lifecycleHooksApi.executions(appId, hookId);
            setExecutions(res.data);
        } catch {
            setExecutions([]);
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => {
        void load();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [appId, hookId]);

    if (loading && executions === null) {
        return (
            <p className="flex items-center gap-2 px-4 py-4 text-sm text-muted-foreground">
                <Loader2 className="size-4 animate-spin" />
                Loading execution history…
            </p>
        );
    }

    if (!executions || executions.length === 0) {
        return (
            <p className="flex items-center gap-2 px-4 py-4 text-sm text-muted-foreground">
                <HistoryIcon className="size-4" />
                No executions recorded yet.
            </p>
        );
    }

    return (
        <div className="divide-y">
            {executions.map((e) => (
                <div
                    key={e.id}
                    className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm"
                >
                    <Badge variant={outcomeVariant(e.outcome)}>
                        {outcomeLabel(e.outcome)}
                    </Badge>
                    {e.correlation_id && (
                        <span className="font-mono text-xs text-muted-foreground">
                            {e.correlation_id}
                        </span>
                    )}
                    {e.attempt != null && (
                        <span className="text-muted-foreground">
                            attempt {e.attempt}
                        </span>
                    )}
                    {e.status_code != null && (
                        <span className="text-muted-foreground">
                            HTTP {e.status_code}
                        </span>
                    )}
                    {e.duration_ms != null && (
                        <span className="text-muted-foreground">
                            {e.duration_ms} ms
                        </span>
                    )}
                    {e.error_reason && (
                        <span className="text-destructive">
                            {e.error_reason}
                        </span>
                    )}
                    <span className="ml-auto text-xs text-muted-foreground">
                        {when(e.created_at)}
                    </span>
                </div>
            ))}
        </div>
    );
}
