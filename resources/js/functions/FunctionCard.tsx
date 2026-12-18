import {
    ChevronDown,
    ChevronRight,
    Loader2,
    Pencil,
    Power,
    Trash2,
} from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, functionsRuntimeApi } from '@/services/api';
import type { MoziaFunction } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { FunctionDetail } from './FunctionDetail';

type Props = {
    appId: number;
    func: MoziaFunction;
    canManage: boolean;
    canInvoke: boolean;
    onEdit: () => void;
    onChanged: () => void;
    onDelete: () => void;
};

function err(e: unknown, fallback: string): string {
    return e instanceof ApiError ? e.message : fallback;
}

export function FunctionCard({
    appId,
    func,
    canManage,
    canInvoke,
    onEdit,
    onChanged,
    onDelete,
}: Props) {
    const [expanded, setExpanded] = useState(false);
    const [busy, setBusy] = useState(false);

    async function toggleActive() {
        setBusy(true);
        try {
            if (func.active) {
                await functionsRuntimeApi.deactivate(appId, func.id);
                toast.success('Function deactivated.');
            } else {
                await functionsRuntimeApi.activate(appId, func.id);
                toast.success('Function activated.');
            }
            onChanged();
        } catch (e) {
            toast.error(err(e, 'Could not change the function state.'));
        } finally {
            setBusy(false);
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
                        <p className="truncate font-mono font-semibold">
                            {func.name}
                        </p>
                        <p className="truncate text-xs text-muted-foreground">
                            {func.description || `${func.runtime} function`}
                        </p>
                    </div>
                </button>

                <div className="flex flex-wrap items-center gap-1.5">
                    <Badge variant="outline">{func.runtime}</Badge>
                    {func.allow_net && <Badge variant="outline">net</Badge>}
                </div>

                <Badge variant={func.active ? 'success' : 'secondary'}>
                    {func.active ? 'Active' : 'Inactive'}
                </Badge>

                {canManage && (
                    <div className="flex items-center gap-1">
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={toggleActive}
                            disabled={busy || func.active_revision_id === null}
                            aria-label={func.active ? 'Deactivate' : 'Activate'}
                            title={
                                func.active_revision_id === null
                                    ? 'Deploy a revision before activating'
                                    : func.active
                                      ? 'Deactivate this function'
                                      : 'Activate this function'
                            }
                        >
                            {busy ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Power className="size-4" />
                            )}
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={onEdit}
                            disabled={busy}
                            aria-label="Edit"
                            title="Edit function config"
                        >
                            <Pencil className="size-4" />
                        </Button>
                        <Button
                            variant="ghost"
                            size="sm"
                            onClick={onDelete}
                            disabled={busy}
                            aria-label="Delete"
                            title="Delete function"
                        >
                            <Trash2 className="size-4 text-destructive" />
                        </Button>
                    </div>
                )}
            </div>

            {expanded && (
                <div className="border-t bg-muted/30">
                    <FunctionDetail
                        appId={appId}
                        func={func}
                        canManage={canManage}
                        canInvoke={canInvoke}
                        onChanged={onChanged}
                    />
                </div>
            )}
        </div>
    );
}
