/**
 * Presentation helpers for Functions Runtime invocation status and invoke-auth modes. The server owns
 * the status state machine (contract §3); these only label and colour them for the dashboard.
 */

type BadgeVariant =
    | 'default'
    | 'secondary'
    | 'destructive'
    | 'outline'
    | 'neutral'
    | 'info'
    | 'success'
    | 'warning';

const STATUS_LABELS: Record<string, string> = {
    queued: 'Queued',
    processing: 'Processing',
    succeeded: 'Succeeded',
    failed: 'Failed',
    timeout: 'Timed out',
    oom: 'Out of memory',
    cancelled: 'Cancelled',
    rejected: 'Rejected',
};

const STATUS_VARIANTS: Record<string, BadgeVariant> = {
    queued: 'neutral',
    processing: 'info',
    succeeded: 'success',
    failed: 'destructive',
    timeout: 'warning',
    oom: 'warning',
    cancelled: 'outline',
    rejected: 'destructive',
};

export function statusLabel(status: string): string {
    return STATUS_LABELS[status] ?? status;
}

export function statusVariant(status: string): BadgeVariant {
    return STATUS_VARIANTS[status] ?? 'secondary';
}

const INVOKE_AUTH_LABELS: Record<string, string> = {
    server: 'Server key',
    dashboard: 'Dashboard',
    app_user: 'App user',
};

export function invokeAuthLabel(mode: string): string {
    return INVOKE_AUTH_LABELS[mode] ?? mode;
}

/** The invoke-auth modes a function can opt into (contract §5). */
export const INVOKE_AUTH_MODES = ['server', 'dashboard', 'app_user'] as const;
