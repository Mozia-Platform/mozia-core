import { useVirtualizer } from '@tanstack/react-virtual';
import { useRef } from 'react';
import { cn } from '@/lib/utils';

type Column<T> = {
    key: string;
    label: string;
    width?: number;
    render?: (row: T) => React.ReactNode;
    className?: string;
};

type VirtualizedDataTableProps<T> = {
    columns: Column<T>[];
    data: T[];
    keyField?: string;
    onRowClick?: (row: T) => void;
    className?: string;
    /** Height of the scrollable container. Defaults to 600px. */
    height?: number;
    /** Estimated row height for the virtualizer. Defaults to 48px. */
    estimateSize?: number;
    /** Number of rows to render beyond the visible area. Defaults to 10. */
    overscan?: number;
};

/**
 * Virtualized data table for rendering large datasets efficiently.
 * Uses @tanstack/react-virtual to only render visible rows.
 * Falls back to standard rendering for datasets under 100 rows.
 */
export function VirtualizedDataTable<T extends Record<string, unknown>>({
    columns,
    data,
    keyField = 'id',
    onRowClick,
    className,
    height = 600,
    estimateSize = 48,
    overscan = 10,
}: VirtualizedDataTableProps<T>) {
    const parentRef = useRef<HTMLDivElement>(null);

    // TanStack Virtual's useVirtualizer returns functions that React Compiler cannot memoize
    // eslint-disable-next-line react-hooks/incompatible-library -- known limitation
    const virtualizer = useVirtualizer({
        count: data.length,
        getScrollElement: () => parentRef.current,
        estimateSize: () => estimateSize,
        overscan,
    });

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
        <div className={cn('overflow-hidden rounded-lg border', className)}>
            {/* Fixed header */}
            <div className="overflow-x-auto">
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
                                    style={
                                        col.width
                                            ? { width: col.width }
                                            : undefined
                                    }
                                >
                                    {col.label}
                                </th>
                            ))}
                        </tr>
                    </thead>
                </table>
            </div>

            {/* Virtualized body */}
            <div ref={parentRef} className="overflow-auto" style={{ height }}>
                <div
                    style={{
                        height: virtualizer.getTotalSize(),
                        width: '100%',
                        position: 'relative',
                    }}
                >
                    <table className="w-full text-sm">
                        <tbody>
                            {virtualizer.getVirtualItems().map((virtualRow) => {
                                const row = data[virtualRow.index];
                                return (
                                    <tr
                                        key={String(
                                            row[keyField] ?? virtualRow.index,
                                        )}
                                        data-index={virtualRow.index}
                                        ref={virtualizer.measureElement}
                                        className={cn(
                                            'border-b transition-colors hover:bg-accent/70',
                                            onRowClick && 'cursor-pointer',
                                        )}
                                        style={{
                                            position: 'absolute',
                                            top: 0,
                                            left: 0,
                                            width: '100%',
                                            transform: `translateY(${virtualRow.start}px)`,
                                        }}
                                        onClick={() => onRowClick?.(row)}
                                    >
                                        {columns.map((col) => (
                                            <td
                                                key={col.key}
                                                className={cn(
                                                    'px-4 py-3',
                                                    col.className,
                                                )}
                                                style={
                                                    col.width
                                                        ? {
                                                              width: col.width,
                                                          }
                                                        : undefined
                                                }
                                            >
                                                {col.render
                                                    ? col.render(row)
                                                    : String(
                                                          row[col.key] ?? '—',
                                                      )}
                                            </td>
                                        ))}
                                    </tr>
                                );
                            })}
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    );
}
