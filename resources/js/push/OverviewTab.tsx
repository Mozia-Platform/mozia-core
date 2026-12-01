import { Clock, Send, Smartphone, TriangleAlert } from 'lucide-react';
import type { PushCan, PushStats } from '@/types';
import { Badge } from '@/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import { DELIVERY_STATUS_ORDER, statusLabel, statusVariant } from './pushStatus';

type Props = {
    stats: PushStats;
    can: PushCan;
    pushAvailable: boolean;
    onConfigure: () => void;
    onCompose: () => void;
};

function Stat({ label, value }: { label: string; value: string | number }) {
    return (
        <div className="rounded-lg border bg-card p-4">
            <p className="text-xs font-medium tracking-wide text-muted-foreground uppercase">
                {label}
            </p>
            <p className="mt-1 text-2xl font-bold tracking-[-0.02em]">{value}</p>
        </div>
    );
}

function ProviderStatus({
    name,
    configured,
    enabled,
}: {
    name: string;
    configured: boolean;
    enabled: boolean;
}) {
    return (
        <div className="flex items-center justify-between rounded-lg border bg-card px-4 py-3">
            <span className="font-semibold">{name}</span>
            {enabled ? (
                <Badge variant="success">Enabled</Badge>
            ) : configured ? (
                <Badge variant="warning">Configured, disabled</Badge>
            ) : (
                <Badge variant="neutral">Not configured</Badge>
            )}
        </div>
    );
}

export function OverviewTab({
    stats,
    can,
    pushAvailable,
    onConfigure,
    onCompose,
}: Props) {
    const counts = stats.delivery_status_counts ?? {};
    const orderedCounts = DELIVERY_STATUS_ORDER.filter(
        (s) => (counts[s] ?? 0) > 0,
    );
    const anyProviderEnabled =
        stats.provider_availability.fcm.enabled ||
        stats.provider_availability.apns.enabled;

    return (
        <div className="flex flex-col gap-6">
            {!pushAvailable && (
                <Card className="border-warning/40 bg-warning-soft/40">
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <TriangleAlert className="size-4 text-warning" />
                            Push delivery is turned off for this deployment
                        </CardTitle>
                        <CardDescription>
                            An operator has disabled push delivery
                            (MOZIA_PUSH_AVAILABLE). Configuration is still
                            editable, but sends will be refused until it is
                            re-enabled.
                        </CardDescription>
                    </CardHeader>
                </Card>
            )}

            <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <Stat
                    label="Installations"
                    value={stats.installations_total}
                />
                <Stat
                    label="iOS / APNs"
                    value={stats.installations_by_push_type.apns ?? 0}
                />
                <Stat
                    label="Android / FCM"
                    value={stats.installations_by_push_type.fcm ?? 0}
                />
                <Stat
                    label="No push token"
                    value={
                        stats.installations_by_push_type[''] ??
                        stats.installations_by_push_type.null ??
                        0
                    }
                />
            </div>

            <div className="grid gap-4 lg:grid-cols-2">
                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Provider configuration
                        </CardTitle>
                        <CardDescription>
                            A push cannot be delivered to a device unless its
                            provider is enabled and configured.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-2">
                        <ProviderStatus
                            name="Firebase (FCM)"
                            configured={
                                stats.provider_availability.fcm.configured
                            }
                            enabled={stats.provider_availability.fcm.enabled}
                        />
                        <ProviderStatus
                            name="Apple (APNs)"
                            configured={
                                stats.provider_availability.apns.configured
                            }
                            enabled={stats.provider_availability.apns.enabled}
                        />
                        {can.manageProviders && !anyProviderEnabled && (
                            <button
                                type="button"
                                onClick={onConfigure}
                                className="mt-1 text-left text-sm font-semibold text-link hover:underline"
                            >
                                Configure a provider →
                            </button>
                        )}
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Delivery &amp; worker health
                        </CardTitle>
                        <CardDescription>
                            Sending runs on your queue worker. Status counts
                            reflect provider acceptance, never confirmed device
                            delivery.
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="flex flex-col gap-3">
                        {!can.viewPush ? (
                            <p className="text-sm text-muted-foreground">
                                You do not have permission to view delivery
                                history.
                            </p>
                        ) : (
                            <>
                                <div className="flex items-center gap-2 text-sm">
                                    <Smartphone className="size-4 text-muted-foreground" />
                                    <span className="text-muted-foreground">
                                        Queue dispatcher:
                                    </span>
                                    {stats.dispatch_schedule_enabled ? (
                                        <Badge variant="success">
                                            Scheduled
                                        </Badge>
                                    ) : (
                                        <Badge variant="warning">
                                            Not scheduled
                                        </Badge>
                                    )}
                                </div>
                                {stats.oldest_pending_at && (
                                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                                        <Clock className="size-4" />
                                        Oldest pending delivery since{' '}
                                        {new Date(
                                            stats.oldest_pending_at,
                                        ).toLocaleString()}
                                    </div>
                                )}
                                {orderedCounts.length === 0 ? (
                                    <p className="text-sm text-muted-foreground">
                                        No deliveries yet.
                                    </p>
                                ) : (
                                    <div className="flex flex-wrap gap-2">
                                        {orderedCounts.map((s) => (
                                            <Badge
                                                key={s}
                                                variant={statusVariant(s)}
                                            >
                                                {statusLabel(s)}:{' '}
                                                {counts[s]}
                                            </Badge>
                                        ))}
                                    </div>
                                )}
                            </>
                        )}
                        {can.sendPush && (
                            <button
                                type="button"
                                onClick={onCompose}
                                className="mt-1 inline-flex w-fit items-center gap-1.5 text-sm font-semibold text-link hover:underline"
                            >
                                <Send className="size-3.5" />
                                Compose a notification
                            </button>
                        )}
                    </CardContent>
                </Card>
            </div>
        </div>
    );
}
