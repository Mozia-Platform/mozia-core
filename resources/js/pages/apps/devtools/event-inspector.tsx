import { Head } from '@inertiajs/react';
import { Activity, Pause, Play, Trash2 } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { JsonViewer } from '@/devtools/JsonViewer';
import AppLayout from '@/layouts/app-layout';
import { getEcho } from '@/services/realtime';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { EmptyState } from '@/ui/empty-state';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

type PlatformEvent = {
    id: string;
    type: string;
    payload: unknown;
    timestamp: string;
};

const EVENT_TYPE_COLORS: Record<string, string> = {
    RecordCreated:
        'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-200',
    RecordUpdated:
        'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-200',
    RecordDeleted: 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-200',
    FileUploaded:
        'bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200',
    AppUserLoggedIn:
        'bg-cyan-100 text-cyan-800 dark:bg-cyan-900 dark:text-cyan-200',
    PushSent:
        'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200',
};

export default function EventInspectorPage({ app, collections }: Props) {
    const appData = app.data;
    const [events, setEvents] = useState<PlatformEvent[]>([]);
    const [paused, setPaused] = useState(false);
    const [expandedId, setExpandedId] = useState<string | null>(null);
    const [connected, setConnected] = useState(false);
    const pausedRef = useRef(paused);
    const counterRef = useRef(0);

    useEffect(() => {
        pausedRef.current = paused;
    }, [paused]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Event Inspector',
            href: `/apps/${appData.id}/devtools/event-inspector`,
        },
    ];

    const addEvent = useCallback((type: string, payload: unknown) => {
        if (pausedRef.current) return;
        counterRef.current += 1;
        setEvents((prev) =>
            [
                {
                    id: `${Date.now()}-${counterRef.current}`,
                    type,
                    payload,
                    timestamp: new Date().toISOString(),
                },
                ...prev,
            ].slice(0, 500),
        );
    }, []);

    useEffect(() => {
        const echo = getEcho();

        const eventTypes = [
            '.record.created',
            '.record.updated',
            '.record.deleted',
            '.file.uploaded',
            '.user.logged_in',
            '.push.sent',
        ];

        const displayNames: Record<string, string> = {
            '.record.created': 'RecordCreated',
            '.record.updated': 'RecordUpdated',
            '.record.deleted': 'RecordDeleted',
            '.file.uploaded': 'FileUploaded',
            '.user.logged_in': 'AppUserLoggedIn',
            '.push.sent': 'PushSent',
        };

        for (const coll of collections) {
            const channelName = `apps.${appData.id}.collections.${coll.id}`;
            const channel = echo.private(channelName);
            for (const evt of eventTypes) {
                channel.listen(evt, (data: unknown) => {
                    addEvent(displayNames[evt] ?? evt, data);
                });
            }
        }

        queueMicrotask(() => setConnected(true));

        return () => {
            for (const coll of collections) {
                echo.leave(`apps.${appData.id}.collections.${coll.id}`);
            }
            setConnected(false);
        };
    }, [appData.id, collections, addEvent]);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Event Inspector`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Live Event Inspector"
                    description="Monitor all events flowing through the Event Bus"
                    actions={
                        <div className="flex items-center gap-2">
                            {connected && (
                                <div className="flex items-center gap-1.5">
                                    <div className="size-2 animate-pulse rounded-full bg-green-500" />
                                    <span className="text-xs text-muted-foreground">
                                        Connected
                                    </span>
                                </div>
                            )}
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setPaused(!paused)}
                            >
                                {paused ? (
                                    <Play className="size-4" />
                                ) : (
                                    <Pause className="size-4" />
                                )}
                                {paused ? 'Resume' : 'Pause'}
                            </Button>
                            <Button
                                variant="ghost"
                                size="sm"
                                onClick={() => setEvents([])}
                            >
                                <Trash2 className="size-4" />
                                Clear
                            </Button>
                        </div>
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Activity className="size-4" />
                            Events ({events.length})
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {events.length === 0 ? (
                            <EmptyState
                                icon={Activity}
                                title="No events yet"
                                description="Events will appear here as they flow through the platform."
                            />
                        ) : (
                            <div className="max-h-[600px] space-y-2 overflow-y-auto">
                                {events.map((evt) => (
                                    <div
                                        key={evt.id}
                                        className="rounded-lg border p-3"
                                    >
                                        <div className="flex items-center justify-between">
                                            <div className="flex items-center gap-2">
                                                <Badge
                                                    className={
                                                        EVENT_TYPE_COLORS[
                                                            evt.type
                                                        ] ?? ''
                                                    }
                                                >
                                                    {evt.type}
                                                </Badge>
                                                <span className="text-xs text-muted-foreground">
                                                    {new Date(
                                                        evt.timestamp,
                                                    ).toLocaleTimeString()}
                                                </span>
                                            </div>
                                            <button
                                                onClick={() =>
                                                    setExpandedId(
                                                        expandedId === evt.id
                                                            ? null
                                                            : evt.id,
                                                    )
                                                }
                                                className="text-xs text-primary hover:underline"
                                            >
                                                {expandedId === evt.id
                                                    ? 'Hide'
                                                    : 'Show'}{' '}
                                                payload
                                            </button>
                                        </div>
                                        {expandedId === evt.id && (
                                            <div className="mt-2">
                                                <JsonViewer
                                                    data={evt.payload}
                                                />
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
