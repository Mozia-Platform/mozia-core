import { Head } from '@inertiajs/react';
import { Eye } from 'lucide-react';
import { useState } from 'react';
import { SubscriptionVisualizer } from '@/devtools/SubscriptionVisualizer';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { Label } from '@/ui/label';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

export default function SubscriptionVisualizerPage({ app }: Props) {
    const appData = app.data;
    const [queryJson, setQueryJson] = useState('{\n  "roomId": 123\n}');
    const [recordJson, setRecordJson] = useState(
        '{\n  "roomId": 123,\n  "text": "hello"\n}',
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Subscription Visualizer',
            href: `/apps/${appData.id}/devtools/subscription-visualizer`,
        },
    ];

    let parsedRecord: Record<string, unknown> | null = null;
    try {
        parsedRecord = recordJson.trim() ? JSON.parse(recordJson) : null;
    } catch {
        parsedRecord = null;
    }

    const recordParseError = recordJson.trim() !== '' && parsedRecord === null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Subscription Visualizer`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Subscription Visualizer"
                    description="Understand why subscriptions trigger by testing query conditions against records"
                    actions={<Eye className="size-5 text-muted-foreground" />}
                />

                <div className="grid grid-cols-2 gap-4">
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Subscription Query
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="space-y-2">
                                <Label>Where conditions (JSON)</Label>
                                <textarea
                                    value={queryJson}
                                    onChange={(e) =>
                                        setQueryJson(e.target.value)
                                    }
                                    rows={6}
                                    className="w-full rounded-md border border-input bg-background p-3 font-mono text-sm"
                                    placeholder='{"roomId": 123}'
                                />
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Incoming Record
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="space-y-2">
                                <Label>Record data (JSON)</Label>
                                <textarea
                                    value={recordJson}
                                    onChange={(e) =>
                                        setRecordJson(e.target.value)
                                    }
                                    rows={6}
                                    className={`w-full rounded-md border border-input bg-background p-3 font-mono text-sm ${
                                        recordParseError
                                            ? 'border-destructive'
                                            : ''
                                    }`}
                                    placeholder='{"roomId": 123, "text": "hello"}'
                                />
                                {recordParseError && (
                                    <p className="text-xs text-destructive">
                                        Invalid JSON
                                    </p>
                                )}
                            </div>
                        </CardContent>
                    </Card>
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Match Evaluation
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <SubscriptionVisualizer
                            queryJson={queryJson}
                            record={parsedRecord}
                        />
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
