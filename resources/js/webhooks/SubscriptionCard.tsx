import {
    ChevronDown,
    ChevronRight,
    KeyRound,
    Loader2,
    Pencil,
    Power,
    Send,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, webhooksApi } from '@/services/api';
import type { WebhookSubscription } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { DeliveryHistory } from './DeliveryHistory';

type Props = {
    appId: number;
    subscription: WebhookSubscription;
    canManage: boolean;
    onEdit: () => void;
    onChanged: () => void;
    onRotated: (secret: string, secretVersion: number) => void;
    onDelete: () => void;
};

function err(e: unknown, fallback: string): string {
    return e instanceof ApiError ? e.message : fallback;
}

export function SubscriptionCard({
    appId,
    subscription,
    canManage,
    onEdit,
    onChanged,
    onRotated,
    onDelete,
}: Props) {
    const [expanded, setExpanded] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);

    async function toggleEnabled() {
        setBusy('enabled');
        try {
            if (subscription.enabled) {
                await webhooksApi.disable(appId, subscription.id);
                toast.success('Webhook disabled.');
            } else {
                await webhooksApi.enable(appId, subscription.id);
                toast.success('Webhook enabled.');
            }
            onChanged();
        } catch (e) {
            toast.error(err(e, 'Could not change the webhook state.'));
        } finally {
            setBusy(null);
        }
    }

    async function rotate() {
        setBusy('rotate');
        try {
            const res = await webhooksApi.rotateSecret(appId, subscription.id);
            onRotated(res.data.signing_secret, res.data.secret_version);
            onChanged();
        } catch (e) {
            toast.error(err(e, 'Could not rotate the signing secret.'));
        } finally {
            setBusy(null);
        }
    }

    async function test() {
        setBusy('test');
        try {
            await webhooksApi.test(appId, subscription.id);
            toast.success('Test delivery queued.');
            if (expanded) {
                // Nudge the history to reflect the new delivery.
                setExpanded(false);
                setTimeout(() => setExpanded(true), 50);
            }
        } catch (e) {
            toast.error(err(e, 'Could not send a test delivery.'));
        } finally {
            setBusy(null);
        }
    }

    return (
        <div className="rounded-xl border bg-card">
            <div className="flex flex-wrap items-center gap-3 px-4 py-3">
                <button
                    type="button"
                    onClick={() => setExpanded((v) => !v)}
                    className="flex min-w-0 flex-1 items-center gap-3 text-left"
                    aria-expanded={expanded}
                >
                    {expanded ? (
                        <ChevronDown className="size-4 shrink-0 text-muted-foreground" />
                    ) : (
                        <ChevronRight className="size-4 shrink-0 text-muted-foreground" />
                    )}
                    <div className="min-w-0">
                        <p className="truncate font-semibold">
                            {subscription.name || subscription.url}
                        </p>
                        <p className="truncate font-mono text-xs text-muted-foreground">
                            {subscription.url}
                        </p>
                    </div>
                </button>

                <div className="flex flex-wrap items-center gap-1.5">
                    {subscription.events.map((e) => (
                        <Badge key={e} variant="outline">
                            {e}
                        </Badge>
                    ))}
                </div>

                <Badge
                    variant={subscription.enabled ? 'success' : 'secondary'}
                >
                    {subscription.enabled ? 'Enabled' : 'Disabled'}
                </Badge>

                {canManage && (
                    <div className="flex items-center gap-1">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={test}
                            disabled={busy !== null}
                            aria-label="Send test delivery"
                            title="Send a test delivery"
                        >
                            {busy === 'test' ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Send className="size-4" />
                            )}
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={rotate}
                            disabled={busy !== null}
                            aria-label="Rotate signing secret"
                            title="Rotate the signing secret"
                        >
                            {busy === 'rotate' ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <KeyRound className="size-4" />
                            )}
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={toggleEnabled}
                            disabled={busy !== null}
                            aria-label={
                                subscription.enabled ? 'Disable' : 'Enable'
                            }
                            title={
                                subscription.enabled
                                    ? 'Disable deliveries'
                                    : 'Enable deliveries'
                            }
                        >
                            {busy === 'enabled' ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Power className="size-4" />
                            )}
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={onEdit}
                            disabled={busy !== null}
                            aria-label="Edit"
                            title="Edit webhook"
                        >
                            <Pencil className="size-4" />
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={onDelete}
                            disabled={busy !== null}
                            aria-label="Delete"
                            title="Delete webhook"
                        >
                            <Trash2 className="size-4 text-destructive" />
                        </Button>
                    </div>
                )}
            </div>

            {expanded && (
                <div className="border-t bg-muted/30">
                    <DeliveryHistory
                        appId={appId}
                        webhookId={subscription.id}
                        canManage={canManage}
                    />
                </div>
            )}
        </div>
    );
}
