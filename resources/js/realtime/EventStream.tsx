import { Trash2 } from 'lucide-react';
import { JsonViewer } from '@/devtools/JsonViewer';
import type { RealtimeEvent } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';

type EventStreamProps = {
    events: RealtimeEvent[];
    onClear: () => void;
};

const eventColors: Record<string, string> = {
    'record.created':
        'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200',
    'record.updated':
        'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200',
    'record.deleted':
        'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
};

export function EventStream({ events, onClear }: EventStreamProps) {
    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <h3 className="text-sm font-semibold">
                    Event Stream ({events.length})
                </h3>
                {events.length > 0 && (
                    <Button variant="ghost" size="sm" onClick={onClear}>
                        <Trash2 className="size-4" />
                        Clear
                    </Button>
                )}
            </div>
            {events.length === 0 ? (
                <div className="rounded-lg border border-dashed p-6 text-center">
                    <p className="text-sm text-muted-foreground">
                        Waiting for events…
                    </p>
                </div>
            ) : (
                <div className="max-h-[400px] space-y-2 overflow-y-auto">
                    {events.map((event, i) => (
                        <div
                            key={`${event.timestamp}-${i}`}
                            className="rounded-lg border p-3"
                        >
                            <div className="mb-2 flex items-center gap-2">
                                <Badge
                                    className={eventColors[event.type] ?? ''}
                                >
                                    {event.type}
                                </Badge>
                                <span className="text-xs text-muted-foreground">
                                    {new Date(
                                        event.timestamp,
                                    ).toLocaleTimeString()}
                                </span>
                            </div>
                            <JsonViewer data={event.record} collapsed />
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}
