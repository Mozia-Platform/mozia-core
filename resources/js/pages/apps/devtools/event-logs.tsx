import { Head } from '@inertiajs/react';
import { BarChart3 } from 'lucide-react';
import { useState } from 'react';
import { JsonViewer } from '@/devtools/JsonViewer';
import AppLayout from '@/layouts/app-layout';
import type { Analytic, BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { EmptyState } from '@/ui/empty-state';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    events: Analytic[];
};

export default function EventLogs({ app, events }: Props) {
    const appData = app.data;
    const [expandedId, setExpandedId] = useState<number | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Event Logs',
            href: `/apps/${appData.id}/devtools/event-logs`,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Event Logs`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Event Logs"
                    description={`${events.length} recent events`}
                />

                {events.length === 0 ? (
                    <EmptyState
                        icon={BarChart3}
                        title="No events recorded"
                        description="Events will appear here as they're dispatched."
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/50">
                                    <th className="px-4 py-3 text-left font-medium">
                                        Timestamp
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Event
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Payload
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {events.map((event) => (
                                    <tr
                                        key={event.id}
                                        className="border-b transition-colors hover:bg-accent/70"
                                    >
                                        <td className="px-4 py-3 text-xs text-muted-foreground">
                                            {new Date(
                                                event.created_at,
                                            ).toLocaleString()}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge variant="outline">
                                                {event.event}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3">
                                            {event.payload ? (
                                                <div>
                                                    <button
                                                        onClick={() =>
                                                            setExpandedId(
                                                                expandedId ===
                                                                    event.id
                                                                    ? null
                                                                    : event.id,
                                                            )
                                                        }
                                                        className="text-xs text-primary hover:underline"
                                                    >
                                                        {expandedId === event.id
                                                            ? 'Hide'
                                                            : 'Show'}{' '}
                                                        payload
                                                    </button>
                                                    {expandedId ===
                                                        event.id && (
                                                        <div className="mt-2">
                                                            <JsonViewer
                                                                data={
                                                                    event.payload
                                                                }
                                                                collapsed
                                                            />
                                                        </div>
                                                    )}
                                                </div>
                                            ) : (
                                                <span className="text-xs text-muted-foreground">
                                                    —
                                                </span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
