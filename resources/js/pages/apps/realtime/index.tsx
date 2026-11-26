import { Head } from '@inertiajs/react';
import { Radio } from 'lucide-react';
import { useState } from 'react';
import AppLayout from '@/layouts/app-layout';
import { EventStream } from '@/realtime/EventStream';
import { SubscriptionTable } from '@/realtime/SubscriptionTable';
import { realtimeApi } from '@/services/api';
import { useRealtimeStore } from '@/stores/realtimeStore';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

type ActiveSub = {
    id: string;
    collection: string;
    channel: string;
};

export default function RealtimePage({ app, collections }: Props) {
    const appData = app.data;
    const events = useRealtimeStore((s) => s.events);
    const clearEvents = useRealtimeStore((s) => s.clearEvents);

    const [subscriptions, setSubscriptions] = useState<ActiveSub[]>([]);
    const [selectedCollection, setSelectedCollection] = useState('');
    const [whereJson, setWhereJson] = useState('');
    const [subscribing, setSubscribing] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Realtime', href: `/apps/${appData.id}/realtime` },
    ];

    async function handleSubscribe() {
        if (!selectedCollection) return;
        setSubscribing(true);
        try {
            let where: Record<string, unknown> | undefined;
            if (whereJson.trim()) {
                where = JSON.parse(whereJson);
            }
            const res = await realtimeApi.subscribe(
                appData.id,
                selectedCollection,
                where,
            );
            setSubscriptions((prev) => [
                ...prev,
                {
                    id: res.data.subscription_id,
                    collection: res.data.collection,
                    channel: res.data.channel,
                },
            ]);
        } catch (err) {
            console.error('Subscribe failed:', err);
        } finally {
            setSubscribing(false);
        }
    }

    async function handleUnsubscribe(sub: ActiveSub) {
        try {
            await realtimeApi.unsubscribe(appData.id, sub.collection, sub.id);
            setSubscriptions((prev) => prev.filter((s) => s.id !== sub.id));
        } catch (err) {
            console.error('Unsubscribe failed:', err);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Realtime`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Realtime"
                    description="Live query subscriptions and event streaming"
                    actions={
                        <div className="flex items-center gap-2">
                            <Badge variant="info">Beta</Badge>
                            <Radio
                                className="size-4 text-muted-foreground"
                                aria-hidden
                            />
                            <span className="text-sm text-muted-foreground tabular-nums">
                                {subscriptions.length} active
                            </span>
                        </div>
                    }
                />

                {/* Subscribe Form */}
                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Subscribe to a collection
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-2">
                                <Label>Collection</Label>
                                <select
                                    value={selectedCollection}
                                    onChange={(e) =>
                                        setSelectedCollection(e.target.value)
                                    }
                                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                >
                                    <option value="">Select collection…</option>
                                    {collections.map((c) => (
                                        <option key={c.id} value={c.name}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-2">
                                <Label>Where (JSON, optional)</Label>
                                <Input
                                    value={whereJson}
                                    onChange={(e) =>
                                        setWhereJson(e.target.value)
                                    }
                                    placeholder='{"roomId": 123}'
                                    className="font-mono"
                                />
                            </div>
                        </div>
                        <Button
                            onClick={handleSubscribe}
                            disabled={!selectedCollection || subscribing}
                        >
                            {subscribing ? 'Subscribing…' : 'Subscribe'}
                        </Button>
                    </CardContent>
                </Card>

                {/* Active Subscriptions */}
                <div>
                    <h2 className="mb-3 text-lg font-semibold">
                        Active Subscriptions
                    </h2>
                    <SubscriptionTable
                        subscriptions={subscriptions}
                        onUnsubscribe={handleUnsubscribe}
                    />
                </div>

                {/* Event Stream */}
                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Event Stream
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <EventStream events={events} onClear={clearEvents} />
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
