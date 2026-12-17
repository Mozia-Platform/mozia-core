/**
 * Presentation helpers for lifecycle hook events and execution outcomes. The server owns the
 * taxonomy and the outcome state machine; these only label and colour them.
 */

type BadgeVariant =
    | 'default'
    | 'secondary'
    | 'destructive'
    | 'outline'
    | 'success'
    | 'warning';

/** Humanize an event string, e.g. "beforeCreate" → "Before create". */
export function eventLabel(event: string): string {
    const spaced = event.replace(/([a-z])([A-Z])/g, '$1 $2').toLowerCase();
    return spaced.charAt(0).toUpperCase() + spaced.slice(1);
}

/** A before event may transform the write payload; an after event only observes it. */
export function isBeforeEvent(event: string): boolean {
    return event.startsWith('before');
}

const OUTCOME_LABELS: Record<string, string> = {
    allowed: 'Allowed',
    transformed: 'Transformed',
    rejected: 'Rejected',
    delivered: 'Delivered',
    failed: 'Failed',
    timeout: 'Timed out',
    blocked: 'Blocked',
    skipped: 'Skipped',
};

const OUTCOME_VARIANTS: Record<string, BadgeVariant> = {
    allowed: 'success',
    transformed: 'success',
    delivered: 'success',
    rejected: 'destructive',
    failed: 'destructive',
    timeout: 'warning',
    blocked: 'warning',
    skipped: 'outline',
};

export function outcomeLabel(outcome: string): string {
    return OUTCOME_LABELS[outcome] ?? outcome;
}

export function outcomeVariant(outcome: string): BadgeVariant {
    return OUTCOME_VARIANTS[outcome] ?? 'secondary';
}
