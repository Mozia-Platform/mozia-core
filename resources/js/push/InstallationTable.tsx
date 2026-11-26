import type { Installation } from '@/types';
import { Badge } from '@/ui/badge';

type InstallationTableProps = {
    installations: Installation[];
};

export function InstallationTable({ installations }: InstallationTableProps) {
    if (installations.length === 0) {
        return (
            <div className="rounded-xl border border-dashed bg-card px-6 py-8 text-center">
                <p className="font-semibold">No devices registered yet</p>
                <p className="mt-1 text-sm text-muted-foreground">
                    Devices appear here when an app registers an installation
                    through an SDK.
                </p>
            </div>
        );
    }

    return (
        <div className="overflow-x-auto rounded-xl border bg-card">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/60">
                        <th className="h-11 px-4 text-left font-semibold">
                            ID
                        </th>
                        <th className="h-11 px-4 text-left font-semibold">
                            Device type
                        </th>
                        <th className="h-11 px-4 text-left font-semibold">
                            Push type
                        </th>
                        <th className="h-11 px-4 text-left font-semibold">
                            Token
                        </th>
                        <th className="h-11 px-4 text-left font-semibold">
                            User
                        </th>
                        <th className="h-11 px-4 text-left font-semibold">
                            Version
                        </th>
                        <th className="h-11 px-4 text-left font-semibold">
                            Registered
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {installations.map((inst) => (
                        <tr
                            key={inst.id}
                            className="border-b transition-colors hover:bg-accent/70"
                        >
                            <td className="px-4 py-3 font-mono text-xs">
                                {inst.id}
                            </td>
                            <td className="px-4 py-3">
                                <Badge variant="outline">
                                    {inst.device_type}
                                </Badge>
                            </td>
                            <td className="px-4 py-3">
                                <Badge variant="secondary">
                                    {inst.push_type ?? '—'}
                                </Badge>
                            </td>
                            <td className="max-w-[180px] truncate px-4 py-3 font-mono text-xs text-muted-foreground">
                                {inst.device_token}
                            </td>
                            <td className="px-4 py-3">
                                {inst.app_user?.name ?? '—'}
                            </td>
                            <td className="px-4 py-3">
                                {inst.app_version ?? '—'}
                            </td>
                            <td className="px-4 py-3 text-xs text-muted-foreground">
                                {new Date(inst.created_at).toLocaleDateString()}
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
