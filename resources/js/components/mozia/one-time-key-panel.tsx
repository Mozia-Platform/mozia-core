import { router } from '@inertiajs/react';
import {
    Check,
    Copy,
    KeyRound,
    ShieldAlert,
    TriangleAlert,
} from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import type { AppKey } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';

/**
 * Writes text to the clipboard and reports whether it really happened.
 * Never throws: a missing Clipboard API (insecure context) or a denied
 * permission both resolve to false so callers can offer a manual fallback.
 */
export async function copyToClipboard(value: string): Promise<boolean> {
    try {
        if (!navigator.clipboard?.writeText) {
            return false;
        }

        await navigator.clipboard.writeText(value);

        return true;
    } catch {
        return false;
    }
}

type CopyState = 'idle' | 'copied' | 'failed';

/**
 * A copy button that only claims success after the clipboard write resolved.
 * On failure it calls `onFailure` (used to select the text for a manual copy)
 * and says so. The copied value never reaches toasts, logs or the URL.
 */
export function CopyButton({
    value,
    onFailure,
    label = 'Copy',
    className,
}: {
    value: string;
    onFailure?: () => void;
    label?: string;
    className?: string;
}) {
    const [state, setState] = useState<CopyState>('idle');
    const timer = useRef<number | null>(null);

    useEffect(
        () => () => {
            if (timer.current !== null) {
                window.clearTimeout(timer.current);
            }
        },
        [],
    );

    async function handleCopy() {
        const ok = await copyToClipboard(value);

        if (timer.current !== null) {
            window.clearTimeout(timer.current);
            timer.current = null;
        }

        if (ok) {
            setState('copied');
            timer.current = window.setTimeout(() => setState('idle'), 2500);

            return;
        }

        setState('failed');
        onFailure?.();
    }

    return (
        <div className={cn('flex flex-col items-start gap-1', className)}>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => void handleCopy()}
            >
                {state === 'copied' ? (
                    <Check className="size-4" />
                ) : (
                    <Copy className="size-4" />
                )}
                {state === 'copied' ? 'Copied' : label}
            </Button>
            <p
                role="status"
                aria-live="polite"
                className={cn(
                    'text-xs',
                    state === 'failed'
                        ? 'text-destructive'
                        : 'text-muted-foreground',
                    state === 'idle' && 'sr-only',
                )}
            >
                {state === 'copied' && 'Copied to the clipboard.'}
                {state === 'failed' &&
                    'Copy failed — select the value and copy it manually.'}
            </p>
        </div>
    );
}

/** Display name for a key; legacy keys created before naming have none. */
export function keyDisplayName(key: AppKey): string {
    return key.name?.trim() ? key.name : `${key.key_type_label} (unnamed)`;
}

const LEAVE_WARNING =
    "This key is shown only once and can't be retrieved later. Leave without storing it?";

/**
 * Shows a newly issued key value exactly once. The value lives only in the
 * parent's React state; dismissing requires an explicit confirmation and the
 * parent is expected to drop the value in `onDismiss`. While mounted, leaving
 * the page (tab close, reload or an Inertia navigation) asks for confirmation.
 */
export function OneTimeKeyPanel({
    appKey,
    rawKey,
    onDismiss,
    title,
    autoFocus = false,
}: {
    appKey: AppKey;
    rawKey: string;
    onDismiss: () => void;
    title?: string;
    autoFocus?: boolean;
}) {
    const inputId = useId();
    const headingId = useId();
    const inputRef = useRef<HTMLInputElement>(null);
    const headingRef = useRef<HTMLHeadingElement>(null);
    const dismissedRef = useRef(false);

    useEffect(() => {
        if (autoFocus) {
            headingRef.current?.focus();
        }
    }, [autoFocus]);

    useEffect(() => {
        function onBeforeUnload(event: BeforeUnloadEvent) {
            if (dismissedRef.current) {
                return;
            }

            event.preventDefault();
            // Legacy browsers only show the prompt when returnValue is set.
            event.returnValue = '';
        }

        window.addEventListener('beforeunload', onBeforeUnload);

        // In-app (Inertia) navigations do not fire beforeunload. Partial
        // reloads stay on the page, and prefetches are not navigations.
        const removeInertiaGuard = router.on('before', (event) => {
            const visit = event.detail.visit;

            if (
                dismissedRef.current ||
                visit.prefetch ||
                visit.only.length > 0
            ) {
                return;
            }

            if (!window.confirm(LEAVE_WARNING)) {
                event.preventDefault();
            }
        });

        return () => {
            window.removeEventListener('beforeunload', onBeforeUnload);
            removeInertiaGuard();
        };
    }, []);

    function selectValue() {
        inputRef.current?.focus();
        inputRef.current?.select();
    }

    function handleDismiss() {
        dismissedRef.current = true;
        onDismiss();
    }

    const secret = appKey.is_secret;

    return (
        <section
            aria-labelledby={headingId}
            className="space-y-4 rounded-lg border-2 border-primary/40 bg-card p-4 text-card-foreground shadow-sm sm:p-5"
        >
            <div className="flex items-start gap-3">
                <div className="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted">
                    <KeyRound className="size-4" aria-hidden />
                </div>
                <div className="min-w-0 flex-1 space-y-1">
                    <h3
                        id={headingId}
                        ref={headingRef}
                        tabIndex={-1}
                        className="font-semibold break-words outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background"
                    >
                        {title ??
                            `Copy your new key: ${keyDisplayName(appKey)}`}
                    </h3>
                    <div className="flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                        <span>{appKey.key_type_label}</span>
                        <KeyKindBadge appKey={appKey} />
                    </div>
                    {appKey.key_type_description && (
                        <p className="text-sm text-muted-foreground">
                            {appKey.key_type_description}
                        </p>
                    )}
                </div>
            </div>

            {secret ? (
                <div
                    role="note"
                    className="flex gap-2 rounded-md border border-destructive/40 bg-destructive/5 p-3 text-sm"
                >
                    <ShieldAlert
                        className="mt-0.5 size-4 shrink-0 text-destructive"
                        aria-hidden
                    />
                    <div className="space-y-1">
                        <p className="font-medium text-destructive">
                            Server key — never put it in a browser or mobile
                            app.
                        </p>
                        <p className="text-muted-foreground">
                            Keep it in your backend's secret store or
                            environment variables.
                            {appKey.is_master &&
                                ' This is a master key: it has full access and bypasses access rules.'}
                        </p>
                    </div>
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    Public key — safe to ship in browser and mobile apps. Your
                    access rules still decide what it can read and write.
                </p>
            )}

            <div className="space-y-2">
                <label htmlFor={inputId} className="text-sm font-medium">
                    Key value
                </label>
                <div className="flex flex-col gap-2 sm:flex-row sm:items-start">
                    <input
                        id={inputId}
                        ref={inputRef}
                        readOnly
                        value={rawKey}
                        spellCheck={false}
                        autoComplete="off"
                        onFocus={(e) => e.currentTarget.select()}
                        className="h-9 w-full min-w-0 flex-1 rounded-md border border-input bg-muted px-3 font-mono text-sm outline-none focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50"
                    />
                    <CopyButton value={rawKey} onFailure={selectValue} />
                </div>
            </div>

            <div className="flex items-start gap-2 text-sm">
                <TriangleAlert
                    className="mt-0.5 size-4 shrink-0 text-muted-foreground"
                    aria-hidden
                />
                <p>
                    This value is shown once and can&apos;t be retrieved later.
                    If you lose it, rotate the key.
                </p>
            </div>

            <div className="flex justify-end">
                <Button type="button" onClick={handleDismiss}>
                    I&apos;ve stored this key
                </Button>
            </div>
        </section>
    );
}

/** Public / Secret / Identifier badge shared by the panel and key rows. */
export function KeyKindBadge({ appKey }: { appKey: AppKey }) {
    if (appKey.is_identifier) {
        return <Badge variant="outline">Identifier</Badge>;
    }

    if (appKey.is_secret) {
        return (
            <Badge
                variant="outline"
                className="border-destructive/50 text-destructive"
            >
                Secret
            </Badge>
        );
    }

    return <Badge variant="secondary">Public</Badge>;
}
