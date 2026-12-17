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
import { ApiError, lifecycleHooksApi } from '@/services/api';
import type { LifecycleHook } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { ExecutionHistory } from './ExecutionHistory';
import { eventLabel, outcomeLabel } from './hookStatus';

type Props = {
    appId: number;
    hook: LifecycleHook;
    canManage: boolean;
    onEdit: () => void;
    onChanged: () => void;
    onRotated: (secret: string, secretVersion: number) => void;
    onDelete: () => void;
};

function err(e: unknown, fallback: string): string {
    return e instanceof ApiError ? e.message : fallback;
}

export function HookCard({
    appId,
    hook,
    canManage,
    onEdit,
    onChanged,
    onRotated,
    onDelete,
}: Props) {
    const [expanded, setExpanded] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);

    async function toggleActive() {
        setBusy('active');
        try {
            if (hook.active) {
                await lifecycleHooksApi.deactivate(appId, hook.id);
                toast.success('Lifecycle hook deactivated.');
            } else {
                await lifecycleHooksApi.activate(appId, hook.id);
                toast.success('Lifecycle hook activated.');
            }
            onChanged();
        } catch (e) {
            toast.error(err(e, 'Could not change the hook state.'));
        } finally {
            setBusy(null);
        }
    }

    async function rotate() {
        setBusy('rotate');
        try {
            const res = await lifecycleHooksApi.rotateSecret(appId, hook.id);
            onRotated(res.data.secret, res.data.secret_version);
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
            const res = await lifecycleHooksApi.test(appId, hook.id);
            toast.success(
                `Test request sent — ${outcomeLabel(res.data.result.outcome)}.`,
            );
            if (expanded) {
                // Nudge the history to reflect the new execution.
                setExpanded(false);
                setTimeout(() => setExpanded(true), 50);
            }
        } catch (e) {
            toast.error(err(e, 'Could not send a test request.'));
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
                            {hook.description || eventLabel(hook.event)}
                        </p>
                        <p className="truncate font-mono text-xs text-muted-foreground">
                            {hook.url}
                        </p>
                    </div>
                </button>

                <div className="flex flex-wrap items-center gap-1.5">
                    <Badge variant="outline">{hook.event}</Badge>
                    <Badge variant="secondary">{hook.phase}</Badge>
                    <Badge variant="outline">priority {hook.priority}</Badge>
                    {hook.transform_allowed && (
                        <Badge variant="outline">transform</Badge>
                    )}
                </div>

                <Badge variant={hook.active ? 'success' : 'secondary'}>
                    {hook.active ? 'Active' : 'Inactive'}
                </Badge>

                {canManage && (
                    <div className="flex items-center gap-1">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={test}
                            disabled={busy !== null}
                            aria-label="Send test request"
                            title="Send a signed test request"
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
                            onClick={toggleActive}
                            disabled={busy !== null}
                            aria-label={hook.active ? 'Deactivate' : 'Activate'}
                            title={
                                hook.active
                                    ? 'Deactivate this hook'
                                    : 'Activate this hook'
                            }
                        >
                            {busy === 'active' ? (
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
                            title="Edit hook"
                        >
                            <Pencil className="size-4" />
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={onDelete}
                            disabled={busy !== null}
                            aria-label="Delete"
                            title="Delete hook"
                        >
                            <Trash2 className="size-4 text-destructive" />
                        </Button>
                    </div>
                )}
            </div>

            {expanded && (
                <div className="border-t bg-muted/30">
                    <ExecutionHistory appId={appId} hookId={hook.id} />
                </div>
            )}
        </div>
    );
}
