import type { EventCounts } from '@/types';
import { Badge } from '@/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';

export function AnalyticsChart({ eventCounts }: { eventCounts: EventCounts }) {
    const entries = Object.entries(eventCounts);
    const total = entries.reduce((sum, [, count]) => sum + count, 0);

    if (entries.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-8 text-center">
                <p className="text-muted-foreground">
                    No analytics events recorded yet.
                </p>
            </div>
        );
    }

    const maxCount = Math.max(...entries.map(([, count]) => count));

    return (
        <Card>
            <CardHeader>
                <CardTitle>Event Distribution</CardTitle>
                <CardDescription>Total events: {total}</CardDescription>
            </CardHeader>
            <CardContent>
                <div className="space-y-3">
                    {entries.map(([event, count]) => (
                        <div key={event} className="space-y-1">
                            <div className="flex items-center justify-between text-sm">
                                <span className="font-medium">{event}</span>
                                <Badge variant="outline">{count}</Badge>
                            </div>
                            <div className="h-2 w-full overflow-hidden rounded-full bg-muted">
                                <div
                                    className="h-full rounded-full bg-primary transition-all"
                                    style={{
                                        width: `${(count / maxCount) * 100}%`,
                                    }}
                                />
                            </div>
                        </div>
                    ))}
                </div>
            </CardContent>
        </Card>
    );
}
