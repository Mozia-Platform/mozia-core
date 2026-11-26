import { Head } from '@inertiajs/react';
import { Radio } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AppLayout from '@/layouts/app-layout';
import { EventStream } from '@/realtime/EventStream';
import { realtimeApi } from '@/services/api';
import { useRealtimeStore } from '@/stores/realtimeStore';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

export default function RealtimeTester({ app, collections }: Props) {
    const appData = app.data;
    const events = useRealtimeStore((s) => s.events);
    const clearEvents = useRealtimeStore((s) => s.clearEvents);

    const [collection, setCollection] = useState('');
    const [whereJson, setWhereJson] = useState('');
    const [subId, setSubId] = useState<string | null>(null);
    const [channel, setChannel] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Realtime Tester',
            href: `/apps/${appData.id}/devtools/realtime-tester`,
        },
    ];

    async function handleSubscribe() {
        if (!collection) return;
        setBusy(true);
        try {
            let where: Record<string, unknown> | undefined;
            if (whereJson.trim()) {
                try {
                    where = JSON.parse(whereJson);
                } catch {
                    toast.error('Invalid JSON in where clause');
                    setBusy(false);
                    return;
                }
            }
            const res = await realtimeApi.subscribe(
                appData.id,
                collection,
                where,
            );
            setSubId(res.data.subscription_id);
            setChannel(res.data.channel);
            toast.success(`Subscribed to ${collection}`);
        } catch {
            toast.error('Subscription failed');
        } finally {
            setBusy(false);
        }
    }

    async function handleUnsubscribe() {
        if (!subId || !collection) return;
        setBusy(true);
        try {
            await realtimeApi.unsubscribe(appData.id, collection, subId);
            setSubId(null);
            setChannel(null);
            toast.success('Unsubscribed successfully');
        } catch {
            toast.error('Unsubscribe failed');
        } finally {
            setBusy(false);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Realtime Tester`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Realtime Tester"
                    description="Test live query subscriptions interactively"
                />

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Subscribe</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-2">
                                <Label>Collection</Label>
                                <select
                                    value={collection}
                                    onChange={(e) =>
                                        setCollection(e.target.value)
                                    }
                                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                >
                                    <option value="">Select…</option>
                                    {collections.map((c) => (
                                        <option key={c.id} value={c.name}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-2">
                                <Label>Where JSON</Label>
                                <Input
                                    value={whereJson}
                                    onChange={(e) =>
                                        setWhereJson(e.target.value)
                                    }
                                    placeholder='{"status": "active"}'
                                    className="font-mono"
                                />
                            </div>
                        </div>

                        <div className="flex items-center gap-3">
                            {!subId ? (
                                <Button
                                    onClick={handleSubscribe}
                                    disabled={!collection || busy}
                                >
                                    <Radio className="size-4" />
                                    Subscribe
                                </Button>
                            ) : (
                                <Button
                                    variant="destructive"
                                    onClick={handleUnsubscribe}
                                    disabled={busy}
                                >
                                    Unsubscribe
                                </Button>
                            )}
                            {subId && (
                                <span className="text-xs text-muted-foreground">
                                    Sub: {subId} · Channel: {channel}
                                </span>
                            )}
                        </div>
                    </CardContent>
                </Card>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Live Events</CardTitle>
                    </CardHeader>
                    <CardContent>
                        <EventStream events={events} onClear={clearEvents} />
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
