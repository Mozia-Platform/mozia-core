/**
 * Presentation helpers for webhook delivery status. The server owns the state machine; these only
 * label and colour it. "Delivered" means the endpoint returned 2xx, not that the receiver acted.
 */

type BadgeVariant =
    | 'default'
    | 'secondary'
    | 'destructive'
    | 'outline'
    | 'success'
    | 'warning';

const LABELS: Record<string, string> = {
    queued: 'Queued',
    processing: 'Processing',
    delivered: 'Delivered',
    retry_pending: 'Retry pending',
    failed: 'Failed',
    cancelled: 'Cancelled',
};

const VARIANTS: Record<string, BadgeVariant> = {
    queued: 'secondary',
    processing: 'secondary',
    delivered: 'success',
    retry_pending: 'warning',
    failed: 'destructive',
    cancelled: 'outline',
};

/** Order used when rendering grouped status counts. */
export const DELIVERY_STATUS_ORDER = [
    'delivered',
    'processing',
    'queued',
    'retry_pending',
    'failed',
    'cancelled',
] as const;

export function statusLabel(status: string): string {
    return LABELS[status] ?? status;
}

export function statusVariant(status: string): BadgeVariant {
    return VARIANTS[status] ?? 'secondary';
}

/** Only a failed (terminal, non-delivered) delivery may be manually retried — mirrors the API. */
export function isRetryable(status: string): boolean {
    return status === 'failed';
}
