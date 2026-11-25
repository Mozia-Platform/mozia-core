import { cn } from '@/lib/utils';

type Column<T> = {
    key: string;
    label: string;
    render?: (row: T) => React.ReactNode;
    className?: string;
};

type DataTableProps<T> = {
    columns: Column<T>[];
    data: T[];
    keyField?: string;
    onRowClick?: (row: T) => void;
    className?: string;
};

export function DataTable<T extends Record<string, unknown>>({
    columns,
    data,
    keyField = 'id',
    onRowClick,
    className,
}: DataTableProps<T>) {
    if (data.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-8 text-center">
                <p className="text-sm text-muted-foreground">
                    No data to display.
                </p>
            </div>
        );
    }

    return (
        <div
            className={cn(
                'overflow-x-auto rounded-xl border bg-card',
                className,
            )}
        >
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/50">
                        {columns.map((col) => (
                            <th
                                key={col.key}
                                className={cn(
                                    'px-4 py-3 text-left font-medium',
                                    col.className,
                                )}
                            >
                                {col.label}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {data.map((row) => (
                        <tr
                            key={String(row[keyField])}
                            className={cn(
                                'border-b transition-colors hover:bg-accent/70',
                                onRowClick && 'cursor-pointer',
                            )}
                            onClick={() => onRowClick?.(row)}
                        >
                            {columns.map((col) => (
                                <td
                                    key={col.key}
                                    className={cn('px-4 py-3', col.className)}
                                >
                                    {col.render
                                        ? col.render(row)
                                        : String(row[col.key] ?? '—')}
                                </td>
                            ))}
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
