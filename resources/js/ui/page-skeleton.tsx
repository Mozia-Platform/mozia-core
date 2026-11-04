import { Skeleton } from '@/ui/skeleton';

type PageSkeletonProps = {
    /** Number of card skeletons to render. Defaults to 3. */
    cards?: number;
    /** Show a table skeleton. */
    table?: boolean;
    /** Number of table rows. Defaults to 8. */
    tableRows?: number;
};

/**
 * Full-page loading skeleton with configurable card and table placeholders.
 * Used as the loading state before Inertia props or React Query data resolves.
 */
export function PageSkeleton({
    cards = 0,
    table = false,
    tableRows = 8,
}: PageSkeletonProps) {
    return (
        <div className="flex flex-col gap-6 p-6">
            {/* Header skeleton */}
            <div className="flex items-center justify-between">
                <div className="space-y-2">
                    <Skeleton className="h-8 w-48" />
                    <Skeleton className="h-4 w-72" />
                </div>
                <Skeleton className="h-9 w-28" />
            </div>

            {/* Cards skeleton */}
            {cards > 0 && (
                <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                    {Array.from({ length: cards }).map((_, i) => (
                        <div
                            key={i}
                            className="space-y-3 rounded-lg border p-6"
                        >
                            <Skeleton className="h-5 w-32" />
                            <Skeleton className="h-4 w-full" />
                            <Skeleton className="h-4 w-2/3" />
                        </div>
                    ))}
                </div>
            )}

            {/* Table skeleton */}
            {table && (
                <div className="rounded-lg border">
                    <div className="border-b bg-muted/50 p-3">
                        <div className="flex gap-4">
                            {Array.from({ length: 5 }).map((_, i) => (
                                <Skeleton
                                    key={i}
                                    className="h-4"
                                    style={{ width: `${12 + i * 4}%` }}
                                />
                            ))}
                        </div>
                    </div>
                    {Array.from({ length: tableRows }).map((_, i) => (
                        <div key={i} className="flex gap-4 border-b p-3">
                            {Array.from({ length: 5 }).map((_, j) => (
                                <Skeleton
                                    key={j}
                                    className="h-4"
                                    style={{ width: `${12 + j * 4}%` }}
                                />
                            ))}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
