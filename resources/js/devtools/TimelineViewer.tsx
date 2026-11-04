import { useCallback, useMemo } from 'react';
import { JsonViewer } from '@/devtools/JsonViewer';
import type { RecordVersion } from '@/types';
import { Badge } from '@/ui/badge';
import { Skeleton } from '@/ui/skeleton';

type TimelineViewerProps = {
    versions: RecordVersion[];
    selectedIndex: number;
    onSelect: (index: number) => void;
    loading?: boolean;
};

const OP_COLORS: Record<string, string> = {
    created:
        'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200',
    updated: 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200',
    deleted: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
};

/**
 * Interactive timeline for record version history (Time Travel).
 * Features a draggable slider, clickable event chips, and diff view
 * between consecutive versions.
 */
export function TimelineViewer({
    versions,
    selectedIndex,
    onSelect,
    loading,
}: TimelineViewerProps) {
    const selected = versions[selectedIndex] ?? null;
    const previousVersion =
        selectedIndex < versions.length - 1 && versions.length > 0
            ? (versions[selectedIndex + 1] ?? null)
            : null;

    const changedFields = useMemo(() => {
        if (!selected?.data || !previousVersion?.data) return null;
        const changes: { field: string; from: unknown; to: unknown }[] = [];
        const allKeys = new Set([
            ...Object.keys(selected.data),
            ...Object.keys(previousVersion.data),
        ]);
        for (const key of allKeys) {
            const prev = previousVersion.data[key];
            const curr = selected.data[key];
            if (JSON.stringify(prev) !== JSON.stringify(curr)) {
                changes.push({ field: key, from: prev, to: curr });
            }
        }
        return changes.length > 0 ? changes : null;
    }, [selected, previousVersion]);

    const handleSliderChange = useCallback(
        (e: React.ChangeEvent<HTMLInputElement>) => {
            onSelect(Number(e.target.value));
        },
        [onSelect],
    );

    if (loading) {
        return (
            <div className="space-y-4">
                <Skeleton className="h-6 w-full" />
                <Skeleton className="h-8 w-full" />
                <div className="flex gap-2">
                    {Array.from({ length: 4 }).map((_, i) => (
                        <Skeleton key={i} className="h-16 w-20" />
                    ))}
                </div>
                <Skeleton className="h-40 w-full" />
            </div>
        );
    }

    if (versions.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    No version history available.
                </p>
            </div>
        );
    }

    const sliderPercentage =
        versions.length > 1
            ? (selectedIndex / (versions.length - 1)) * 100
            : 50;

    return (
        <div className="space-y-4">
            {/* Interactive slider */}
            <div className="space-y-2">
                <div className="flex items-center justify-between text-xs text-muted-foreground">
                    <span>
                        {new Date(
                            versions[versions.length - 1].created_at,
                        ).toLocaleString()}
                    </span>
                    <span className="font-medium text-foreground">
                        Version {selectedIndex + 1} of {versions.length}
                    </span>
                    <span>
                        {new Date(versions[0].created_at).toLocaleString()}
                    </span>
                </div>
                <div className="relative">
                    <input
                        type="range"
                        min={0}
                        max={versions.length - 1}
                        value={selectedIndex}
                        onChange={handleSliderChange}
                        className="w-full cursor-pointer accent-primary"
                    />
                    <div
                        className="pointer-events-none absolute -top-7 -translate-x-1/2 rounded bg-primary px-2 py-0.5 text-[10px] font-medium text-primary-foreground"
                        style={{ left: `${sliderPercentage}%` }}
                    >
                        v{selectedIndex + 1}
                    </div>
                </div>
            </div>

            {/* Timeline event chips */}
            <div className="flex gap-1 overflow-x-auto pb-2">
                {versions.map((v, i) => (
                    <button
                        key={v.id}
                        onClick={() => onSelect(i)}
                        className={`flex shrink-0 flex-col items-center gap-1 rounded-lg border px-3 py-2 text-xs transition-all ${
                            i === selectedIndex
                                ? 'border-primary bg-primary/10 ring-1 ring-primary/50'
                                : 'hover:bg-muted/50'
                        }`}
                    >
                        <Badge className={OP_COLORS[v.operation] ?? ''}>
                            {v.operation}
                        </Badge>
                        <span className="text-muted-foreground">
                            {new Date(v.created_at).toLocaleTimeString()}
                        </span>
                    </button>
                ))}
            </div>

            {/* Selected version detail */}
            {selected && (
                <div className="rounded-lg border p-4">
                    <div className="mb-3 flex items-center gap-3">
                        <Badge className={OP_COLORS[selected.operation] ?? ''}>
                            {selected.operation}
                        </Badge>
                        <span className="text-sm text-muted-foreground">
                            {new Date(selected.created_at).toLocaleString()}
                        </span>
                        {selected.actor_id && (
                            <span className="text-xs text-muted-foreground">
                                by user #{selected.actor_id}
                            </span>
                        )}
                    </div>

                    {/* Diff view for updated operations */}
                    {changedFields && selected.operation === 'updated' && (
                        <div className="mb-4 space-y-2">
                            <p className="text-xs font-medium text-muted-foreground">
                                Changed Fields
                            </p>
                            <div className="space-y-1.5">
                                {changedFields.map(({ field, from, to }) => (
                                    <div
                                        key={field}
                                        className="rounded-md border bg-muted/20 px-3 py-2 text-xs"
                                    >
                                        <span className="font-mono font-medium">
                                            {field}
                                        </span>
                                        <div className="mt-1 flex gap-3">
                                            <span className="text-red-500 line-through">
                                                {JSON.stringify(from ?? null)}
                                            </span>
                                            <span className="text-green-600">
                                                {JSON.stringify(to ?? null)}
                                            </span>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    )}

                    {selected.data ? (
                        <JsonViewer data={selected.data} />
                    ) : (
                        <p className="text-sm text-muted-foreground italic">
                            Record was deleted — no data snapshot.
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}
