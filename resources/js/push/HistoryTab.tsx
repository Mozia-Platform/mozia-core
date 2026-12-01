import { router } from '@inertiajs/react';
import {
    Bell,
    ChevronDown,
    ChevronRight,
    Clock,
    Loader2,
    RefreshCw,
    XCircle,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, pushApi } from '@/services/api';
import type { PushNotificationSummary } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import {
    DELIVERY_STATUS_ORDER,
    isTerminalStatus,
    statusLabel,
    statusVariant,
} from './pushStatus';

type Props = {
    appId: number;
    notifications: PushNotificationSummary[];
    canManage: boolean;
    scheduledOnly?: boolean;
};

function errorMessage(err: unknown, fallback: string): string {
    return err instanceof ApiError ? err.message : fallback;
}

function NotificationRow({
    appId,
    notification,
    canManage,
}: {
    appId: number;
    notification: PushNotificationSummary;
    canManage: boolean;
}) {
    const [expanded, setExpanded] = useState(false);
    const [counts, setCounts] = useState<Record<string, number> | null>(
        notification.delivery_status_counts ?? null,
    );
    const [loading, setLoading] = useState(false);
    const [busy, setBusy] = useState(false);

    async function toggle() {
        const next = !expanded;
        setExpanded(next);
        if (next && counts === null) {
            setLoading(true);
            try {
                const res = await pushApi.showNotification(
                    appId,
                    notification.id,
                );
                setCounts(res.data.delivery_status_counts ?? {});
            } catch {
                setCounts({});
            } finally {
                setLoading(false);
            }
        }
    }

    async function cancel() {
        setBusy(true);
        try {
            const res = await pushApi.cancelNotification(
                appId,
                notification.id,
            );
            toast.success(
                `Cancelled ${res.data.cancelled_deliveries} pending delivery(ies).`,
            );
            router.reload({ only: ['notifications', 'stats'] });
        } catch (err) {
            toast.error(errorMessage(err, 'Could not cancel notification.'));
        } finally {
            setBusy(false);
        }
    }

    async function retry() {
        setBusy(true);
        try {
            const res = await pushApi.retryNotification(appId, notification.id);
            toast.success(
                `Requeued ${res.data.requeued_deliveries} delivery(ies).`,
            );
            router.reload({ only: ['notifications', 'stats'] });
        } catch (err) {
            toast.error(errorMessage(err, 'Could not retry notification.'));
        } finally {
            setBusy(false);
        }
    }

    const terminal = isTerminalStatus(notification.status);
    const retryable =
        (counts?.failed ?? 0) > 0 || (counts?.outcome_unknown ?? 0) > 0;

    return (
        <div className="border-b last:border-0">
            <div className="flex items-center gap-3 px-4 py-3">
                <button
                    type="button"
                    onClick={toggle}
                    className="flex min-w-0 flex-1 items-center gap-3 text-left"
                    aria-expanded={expanded}
                >
                    {expanded ? (
                        <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                    ) : (
                        <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                    )}
                    <div className="min-w-0">
                        <p className="truncate font-medium">
                            {notification.title}
                        </p>
                        <p className="text-xs text-muted-foreground">
                            {notification.scheduled_at
                                ? `Scheduled ${new Date(notification.scheduled_at).toLocaleString()}`
                                : notification.created_at
                                  ? new Date(
                                        notification.created_at,
                                    ).toLocaleString()
                                  : ''}
                        </p>
                    </div>
                </button>
                <Badge variant={statusVariant(notification.status)}>
                    {statusLabel(notification.status)}
                </Badge>
                {canManage && !terminal && (
                    <Button
                        variant="ghost"
                        size="sm"
                        onClick={cancel}
                        disabled={busy}
                        aria-label="Cancel notification"
                    >
                        {busy ? (
                            <Loader2 className="size-4 animate-spin" />
                        ) : (
                            <XCircle className="size-4" />
                        )}
                    </Button>
                )}
            </div>

            {expanded && (
                <div className="bg-muted/30 px-4 pb-4 pl-11">
                    {loading ? (
                        <p className="py-2 text-sm text-muted-foreground">
                            <Loader2 className="mr-1 inline size-3.5 animate-spin" />
                            Loading delivery status…
                        </p>
                    ) : counts && Object.keys(counts).length > 0 ? (
                        <>
                            <div className="flex flex-wrap gap-2 py-2">
                                {DELIVERY_STATUS_ORDER.filter(
                                    (s) => (counts[s] ?? 0) > 0,
                                ).map((s) => (
                                    <Badge key={s} variant={statusVariant(s)}>
                                        {statusLabel(s)}: {counts[s]}
                                    </Badge>
                                ))}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                “Provider accepted” means the provider took the
                                message, not that the device received it.
                            </p>
                            {canManage && retryable && (
                                <Button
                                    variant="outline"
                                    size="sm"
                                    className="mt-3"
                                    onClick={retry}
                                    disabled={busy}
                                >
                                    {busy ? (
                                        <Loader2 className="size-4 animate-spin" />
                                    ) : (
                                        <RefreshCw className="size-4" />
                                    )}
                                    Retry failed &amp; unknown
                                </Button>
                            )}
                        </>
                    ) : (
                        <p className="py-2 text-sm text-muted-foreground">
                            No delivery rows recorded.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}

function NotificationList({
    appId,
    notifications,
    canManage,
    emptyTitle,
    emptyDescription,
    emptyIcon,
}: Props & {
    emptyTitle: string;
    emptyDescription: string;
    emptyIcon: typeof Bell;
}) {
    if (notifications.length === 0) {
        return (
            <EmptyState
                icon={emptyIcon}
                title={emptyTitle}
                description={emptyDescription}
            />
        );
    }

    return (
        <div className="rounded-xl border bg-card">
            {notifications.map((n) => (
                <NotificationRow
                    key={n.id}
                    appId={appId}
                    notification={n}
                    canManage={canManage}
                />
            ))}
        </div>
    );
}

export function HistoryTab({ appId, notifications, canManage }: Props) {
    return (
        <NotificationList
            appId={appId}
            notifications={notifications}
            canManage={canManage}
            emptyIcon={Bell}
            emptyTitle="No notifications yet"
            emptyDescription="Notifications you send appear here with their per-status delivery counts."
        />
    );
}

export function ScheduledTab({ appId, notifications, canManage }: Props) {
    const scheduled = notifications.filter((n) => n.status === 'scheduled');
    return (
        <div className="flex flex-col gap-3">
            <p className="text-sm text-muted-foreground">
                Scheduled notifications can be cancelled before their time. Once
                a notification is queued and a provider accepts a delivery, that
                delivery can no longer be recalled.
            </p>
            <NotificationList
                appId={appId}
                notifications={scheduled}
                canManage={canManage}
                emptyIcon={Clock}
                emptyTitle="Nothing scheduled"
                emptyDescription="Use Compose and pick a future time to schedule a notification."
            />
        </div>
    );
}
