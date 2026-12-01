import { router } from '@inertiajs/react';
import { Loader2, Smartphone, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, installationsApi } from '@/services/api';
import type { PushInstallation } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';

type Props = {
    appId: number;
    installations: PushInstallation[];
    canManage: boolean;
};

export function InstallationsTab({ appId, installations, canManage }: Props) {
    const [busyId, setBusyId] = useState<number | null>(null);

    if (installations.length === 0) {
        return (
            <EmptyState
                icon={Smartphone}
                title="No devices registered yet"
                description="Devices appear here when an app registers an installation through an SDK."
            />
        );
    }

    async function remove(id: number) {
        setBusyId(id);
        try {
            await installationsApi.remove(appId, id);
            toast.success('Installation removed');
            router.reload({ only: ['installations', 'stats'] });
        } catch (err) {
            const message =
                err instanceof ApiError
                    ? err.message
                    : 'Could not remove installation';
            toast.error(message);
        } finally {
            setBusyId(null);
        }
    }

    return (
        <div className="overflow-x-auto rounded-xl border bg-card">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/60 text-left">
                        <th className="h-11 px-4 font-semibold">Device</th>
                        <th className="h-11 px-4 font-semibold">Provider</th>
                        <th className="h-11 px-4 font-semibold">Token</th>
                        <th className="h-11 px-4 font-semibold">User</th>
                        <th className="h-11 px-4 font-semibold">Registered</th>
                        {canManage && <th className="h-11 px-4" />}
                    </tr>
                </thead>
                <tbody>
                    {installations.map((inst) => (
                        <tr
                            key={inst.id}
                            className="border-b transition-colors last:border-0 hover:bg-accent/40"
                        >
                            <td className="px-4 py-3">
                                <Badge variant="outline">
                                    {inst.device_type}
                                </Badge>
                                {inst.app_version && (
                                    <span className="ml-2 text-xs text-muted-foreground">
                                        v{inst.app_version}
                                    </span>
                                )}
                            </td>
                            <td className="px-4 py-3">
                                {inst.push_type ? (
                                    <Badge variant="secondary">
                                        {inst.push_type.toUpperCase()}
                                    </Badge>
                                ) : (
                                    <span className="text-muted-foreground">
                                        —
                                    </span>
                                )}
                            </td>
                            <td className="px-4 py-3 font-mono text-xs text-muted-foreground">
                                {inst.device_token_suffix
                                    ? `…${inst.device_token_suffix}`
                                    : '—'}
                            </td>
                            <td className="px-4 py-3">
                                {inst.app_user?.name ?? (
                                    <span className="text-muted-foreground">
                                        Anonymous
                                    </span>
                                )}
                            </td>
                            <td className="px-4 py-3 text-xs text-muted-foreground">
                                {new Date(
                                    inst.created_at,
                                ).toLocaleDateString()}
                            </td>
                            {canManage && (
                                <td className="px-4 py-3 text-right">
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        disabled={busyId === inst.id}
                                        onClick={() => remove(inst.id)}
                                        aria-label="Remove installation"
                                    >
                                        {busyId === inst.id ? (
                                            <Loader2 className="size-4 animate-spin" />
                                        ) : (
                                            <Trash2 className="size-4" />
                                        )}
                                    </Button>
                                </td>
                            )}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
