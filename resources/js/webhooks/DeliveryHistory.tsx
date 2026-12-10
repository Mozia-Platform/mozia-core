import { Loader2, RefreshCw, History as HistoryIcon } from 'lucide-react';
import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ApiError, webhooksApi } from '@/services/api';
import type { WebhookDelivery } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { isRetryable, statusLabel, statusVariant } from './webhookStatus';

type Props = {
    appId: number;
    webhookId: number;
    canManage: boolean;
};

function when(value: string | null): string {
    return value ? new Date(value).toLocaleString() : '—';
}

/**
 * Lazily-loaded delivery history for one subscription. Shows each attempt's status, HTTP code and
 * a bounded, pre-redacted error summary — the server never sends a secret, signature or full body.
 * A failed delivery can be manually re-queued when the viewer may manage webhooks.
 */
export function DeliveryHistory({ appId, webhookId, canManage }: Props) {
    const [deliveries, setDeliveries] = useState<WebhookDelivery[] | null>(
        null,
    );
    const [loading, setLoading] = useState(false);
    const [retrying, setRetrying] = useState<number | null>(null);

    async function load() {
        setLoading(true);
        try {
            const res = await webhooksApi.deliveries(appId, webhookId);
            setDeliveries(res.data);
        } catch {
            setDeliveries([]);
        } finally {
            setLoading(false);
        }
    }

    useEffect(() => {
        void load();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [appId, webhookId]);

    async function retry(delivery: WebhookDelivery) {
        setRetrying(delivery.id);
        try {
            await webhooksApi.retryDelivery(appId, webhookId, delivery.id);
            toast.success('Delivery re-queued.');
            await load();
        } catch (err) {
            toast.error(
                err instanceof ApiError
                    ? err.message
                    : 'Could not retry the delivery.',
            );
        } finally {
            setRetrying(null);
        }
    }

    if (loading && deliveries === null) {
        return (
            <p className="flex items-center gap-2 px-4 py-4 text-sm text-muted-foreground">
                <Loader2 className="size-4 animate-spin" />
                Loading delivery history…
            </p>
        );
    }

    if (!deliveries || deliveries.length === 0) {
        return (
            <p className="flex items-center gap-2 px-4 py-4 text-sm text-muted-foreground">
                <HistoryIcon className="size-4" />
                No deliveries recorded yet.
            </p>
        );
    }

    return (
        <div className="divide-y">
            {deliveries.map((d) => (
                <div
                    key={d.id}
                    className="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-3 text-sm"
                >
                    <Badge variant={statusVariant(d.status)}>
                        {statusLabel(d.status)}
                    </Badge>
                    <span className="font-mono text-xs text-muted-foreground">
                        {d.event_id}
                    </span>
                    <span className="text-muted-foreground">
                        {d.attempts} attempt{d.attempts === 1 ? '' : 's'}
                    </span>
                    {d.last_status_code != null && (
                        <span className="text-muted-foreground">
                            HTTP {d.last_status_code}
                        </span>
                    )}
                    {d.last_error_code && (
                        <span className="text-destructive">
                            {d.last_error_code}
                        </span>
                    )}
                    <span className="ml-auto text-xs text-muted-foreground">
                        {d.delivered_at
                            ? `Delivered ${when(d.delivered_at)}`
                            : `Last tried ${when(d.last_attempt_at)}`}
                    </span>
                    {canManage && isRetryable(d.status) && (
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => retry(d)}
                            disabled={retrying === d.id}
                        >
                            {retrying === d.id ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <RefreshCw className="size-4" />
                            )}
                            Retry
                        </Button>
                    )}
                    {d.response_summary && (
                        <p className="w-full truncate font-mono text-xs text-muted-foreground">
                            {d.response_summary}
                        </p>
                    )}
                </div>
            ))}
        </div>
    );
}
