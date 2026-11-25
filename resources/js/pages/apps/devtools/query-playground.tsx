import { Head } from '@inertiajs/react';
import { Terminal } from 'lucide-react';
import { useState } from 'react';
import { JsonViewer } from '@/devtools/JsonViewer';
import { useQueryBuilder } from '@/hooks/useQueryBuilder';
import AppLayout from '@/layouts/app-layout';
import { QueryBuilder } from '@/query/QueryBuilder';
import type { BreadcrumbItem, MoziaApp, QueryParams } from '@/types';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { Label } from '@/ui/label';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

export default function QueryPlayground({ app, collections }: Props) {
    const appData = app.data;
    const [selectedCollection, setSelectedCollection] = useState<number | null>(
        null,
    );

    const queryBuilder = useQueryBuilder(appData.id, selectedCollection ?? 0);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Query Playground',
            href: `/apps/${appData.id}/devtools/query-playground`,
        },
    ];

    function handleExecute(params: QueryParams) {
        if (!selectedCollection) return;
        queryBuilder.execute(params);
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Query Playground`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Query Playground"
                    description="Test Parse-style queries against your collections"
                    actions={
                        <Terminal className="size-5 text-muted-foreground" />
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Query Builder
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4">
                        <div className="space-y-2">
                            <Label>Collection</Label>
                            <select
                                value={selectedCollection ?? ''}
                                onChange={(e) =>
                                    setSelectedCollection(
                                        e.target.value
                                            ? Number(e.target.value)
                                            : null,
                                    )
                                }
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                            >
                                <option value="">Select a collection…</option>
                                {collections.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>

                        {selectedCollection && (
                            <QueryBuilder
                                onExecute={handleExecute}
                                loading={queryBuilder.loading}
                            />
                        )}
                    </CardContent>
                </Card>

                {queryBuilder.error && (
                    <div className="rounded-lg border border-destructive/50 bg-destructive/10 p-4 text-sm text-destructive">
                        {queryBuilder.error}
                    </div>
                )}

                {queryBuilder.meta && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Results
                                <span className="ml-2 text-sm font-normal text-muted-foreground">
                                    ({queryBuilder.meta.total as number} total)
                                </span>
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="mb-4 flex flex-wrap gap-3 text-xs text-muted-foreground">
                                {Object.entries(queryBuilder.meta).map(
                                    ([key, value]) => (
                                        <span key={key}>
                                            <strong>{key}:</strong>{' '}
                                            {String(value ?? 'null')}
                                        </span>
                                    ),
                                )}
                            </div>
                            <JsonViewer data={queryBuilder.data} />
                        </CardContent>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
