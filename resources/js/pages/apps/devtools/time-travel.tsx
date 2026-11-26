import { Head } from '@inertiajs/react';
import { Clock, History } from 'lucide-react';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import { TimelineViewer } from '@/devtools/TimelineViewer';
import AppLayout from '@/layouts/app-layout';
import { devtoolsApi } from '@/services/api';
import type { BreadcrumbItem, MoziaApp, RecordVersion } from '@/types';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { EmptyState } from '@/ui/empty-state';
import { Label } from '@/ui/label';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

export default function TimeTravelPage({ app, collections }: Props) {
    const appData = app.data;
    const [selectedCollection, setSelectedCollection] = useState<number | null>(
        null,
    );
    const [records, setRecords] = useState<
        { id: number; data: Record<string, unknown> }[]
    >([]);
    const [selectedRecordId, setSelectedRecordId] = useState<number | null>(
        null,
    );
    const [versions, setVersions] = useState<RecordVersion[]>([]);
    const [selectedVersionIdx, setSelectedVersionIdx] = useState(0);
    const [loadingRecords, setLoadingRecords] = useState(false);
    const [loadingVersions, setLoadingVersions] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Time Travel',
            href: `/apps/${appData.id}/devtools/time-travel`,
        },
    ];

    const handleCollectionChange = useCallback(
        async (collId: number | null) => {
            setSelectedCollection(collId);
            setSelectedRecordId(null);
            setVersions([]);
            setRecords([]);

            if (!collId) return;

            setLoadingRecords(true);
            try {
                const res = await devtoolsApi.recordsByCollection(
                    appData.id,
                    collId,
                );
                setRecords(res.data);
                if (res.data.length === 0) {
                    toast.info('No records in this collection');
                }
            } catch {
                toast.error('Failed to load records');
            } finally {
                setLoadingRecords(false);
            }
        },
        [appData.id],
    );

    const handleRecordChange = useCallback(
        async (recordId: number | null) => {
            setSelectedRecordId(recordId);
            setVersions([]);
            setSelectedVersionIdx(0);

            if (!recordId) return;

            setLoadingVersions(true);
            try {
                const res = await devtoolsApi.recordVersions(
                    appData.id,
                    recordId,
                );
                setVersions(res.data);
                toast.success(`Loaded ${res.data.length} versions`);
            } catch {
                toast.error('Failed to load version history');
            } finally {
                setLoadingVersions(false);
            }
        },
        [appData.id],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Time Travel`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Time Travel Data Explorer"
                    description="View past states of any record"
                    actions={
                        <History className="size-5 text-muted-foreground" />
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Select Record
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="grid grid-cols-2 gap-4">
                            <div className="space-y-2">
                                <Label>Collection</Label>
                                <select
                                    value={selectedCollection ?? ''}
                                    onChange={(e) =>
                                        handleCollectionChange(
                                            e.target.value
                                                ? Number(e.target.value)
                                                : null,
                                        )
                                    }
                                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                >
                                    <option value="">Select collection…</option>
                                    {collections.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name}
                                        </option>
                                    ))}
                                </select>
                            </div>
                            <div className="space-y-2">
                                <Label>Record</Label>
                                <select
                                    value={selectedRecordId ?? ''}
                                    onChange={(e) =>
                                        handleRecordChange(
                                            e.target.value
                                                ? Number(e.target.value)
                                                : null,
                                        )
                                    }
                                    className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                    disabled={
                                        !selectedCollection || loadingRecords
                                    }
                                >
                                    <option value="">
                                        {loadingRecords
                                            ? 'Loading…'
                                            : 'Select record…'}
                                    </option>
                                    {records.map((r) => (
                                        <option key={r.id} value={r.id}>
                                            #{r.id} —{' '}
                                            {JSON.stringify(r.data).slice(
                                                0,
                                                50,
                                            )}
                                        </option>
                                    ))}
                                </select>
                            </div>
                        </div>
                    </CardContent>
                </Card>

                {selectedRecordId ? (
                    <Card>
                        <CardHeader>
                            <CardTitle className="flex items-center gap-2 text-base">
                                <Clock className="size-4" />
                                Version History — Record #{selectedRecordId}
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <TimelineViewer
                                versions={versions}
                                selectedIndex={selectedVersionIdx}
                                onSelect={setSelectedVersionIdx}
                                loading={loadingVersions}
                            />
                        </CardContent>
                    </Card>
                ) : (
                    <EmptyState
                        icon={History}
                        title="Select a record"
                        description="Choose a collection and record to explore its version history."
                    />
                )}
            </div>
        </AppLayout>
    );
}
