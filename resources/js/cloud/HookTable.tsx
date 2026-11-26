import type { CloudHook, Collection } from '@/types';
import { Badge } from '@/ui/badge';

type HookTableProps = {
    hooks: CloudHook[];
    collections: Collection[];
};

const eventBadgeColors: Record<string, string> = {
    beforeSave:
        'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
    afterSave:
        'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200',
    beforeDelete: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
    afterDelete:
        'bg-orange-100 text-orange-800 dark:bg-orange-900 dark:text-orange-200',
};

export function HookTable({ hooks, collections }: HookTableProps) {
    const collectionMap = Object.fromEntries(
        collections.map((c) => [c.id, c.name]),
    );

    if (hooks.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    No hooks configured.
                </p>
            </div>
        );
    }

    return (
        <div className="overflow-x-auto rounded-xl border bg-card">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/50">
                        <th className="px-4 py-3 text-left font-medium">
                            Collection
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Hook Type
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Function
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Status
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {hooks.map((hook) => (
                        <tr
                            key={hook.id}
                            className="border-b transition-colors hover:bg-accent/70"
                        >
                            <td className="px-4 py-3 font-medium">
                                {collectionMap[hook.collection_id] ??
                                    `#${hook.collection_id}`}
                            </td>
                            <td className="px-4 py-3">
                                <Badge
                                    className={
                                        eventBadgeColors[hook.event_type] ?? ''
                                    }
                                >
                                    {hook.event_type}
                                </Badge>
                            </td>
                            <td className="px-4 py-3 font-mono text-xs">
                                {hook.function_name}
                            </td>
                            <td className="px-4 py-3">
                                <Badge
                                    variant={
                                        hook.active ? 'default' : 'secondary'
                                    }
                                >
                                    {hook.active ? 'Active' : 'Inactive'}
                                </Badge>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
