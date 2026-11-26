import type { Installation } from '@/types';
import { Badge } from '@/ui/badge';

type InstallationTableProps = {
    installations: Installation[];
};

export function InstallationTable({ installations }: InstallationTableProps) {
    if (installations.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    No installations registered.
                </p>
            </div>
        );
    }

    return (
        <div className="overflow-x-auto rounded-lg border">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/50">
                        <th className="px-4 py-3 text-left font-medium">ID</th>
                        <th className="px-4 py-3 text-left font-medium">
                            Device Type
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Push Type
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Token
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            User
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Version
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Registered
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {installations.map((inst) => (
                        <tr
                            key={inst.id}
                            className="border-b transition-colors hover:bg-muted/25"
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
