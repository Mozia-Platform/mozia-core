// Mirrors the variants declared in @/ui/badge. Kept as a local union so this pure-logic module has
// no runtime dependency on the component.
type BadgeVariant =
    | 'default'
    | 'secondary'
    | 'destructive'
    | 'outline'
    | 'neutral'
    | 'info'
    | 'success'
    | 'warning';

/**
 * Human labels and non-alarming tones for push delivery statuses. The single most important rule
 * here (and in the UI that uses it): `provider_accepted` means the PROVIDER accepted the message,
 * NOT that the device received it. It is never shown as "Delivered".
 */
const STATUS_META: Record<string, { label: string; variant: BadgeVariant }> = {
    scheduled: { label: 'Scheduled', variant: 'info' },
    queued: { label: 'Queued', variant: 'neutral' },
    processing: { label: 'Sending', variant: 'info' },
    provider_accepted: { label: 'Provider accepted', variant: 'success' },
    retry_pending: { label: 'Retry pending', variant: 'warning' },
    outcome_unknown: { label: 'Outcome unknown', variant: 'warning' },
    failed: { label: 'Failed', variant: 'destructive' },
    cancelled: { label: 'Cancelled', variant: 'neutral' },
};

export function statusLabel(status: string): string {
    return STATUS_META[status]?.label ?? status;
}

export function statusVariant(status: string): BadgeVariant {
    return STATUS_META[status]?.variant ?? 'neutral';
}

/** Order used when rendering a map of status → count, most meaningful first. */
export const DELIVERY_STATUS_ORDER = [
    'provider_accepted',
    'retry_pending',
    'outcome_unknown',
    'failed',
    'cancelled',
    'processing',
    'queued',
    'scheduled',
];

/** A terminal status can no longer change; its in-flight cancellation is a no-op. */
export function isTerminalStatus(status: string): boolean {
    return (
        status === 'provider_accepted' ||
        status === 'failed' ||
        status === 'cancelled'
    );
}
