import { Head } from '@inertiajs/react';
import { Search } from 'lucide-react';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import { QueryExplainPanel } from '@/devtools/QueryExplainPanel';
import AppLayout from '@/layouts/app-layout';
import { QueryBuilder } from '@/query/QueryBuilder';
import { devtoolsApi } from '@/services/api';
import type {
    BreadcrumbItem,
    MoziaApp,
    QueryExplainResult,
    QueryParams,
} from '@/types';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { ErrorState } from '@/ui/error-state';
import { Label } from '@/ui/label';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    collections: { id: number; name: string }[];
};

export default function QueryAnalyzerPage({ app, collections }: Props) {
    const appData = app.data;
    const [selectedCollection, setSelectedCollection] = useState<number | null>(
        null,
    );
    const [explainResult, setExplainResult] =
        useState<QueryExplainResult | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Query Analyzer',
            href: `/apps/${appData.id}/devtools/query-analyzer`,
        },
    ];

    const handleExecute = useCallback(
        async (params: QueryParams) => {
            if (!selectedCollection) return;
            setLoading(true);
            setError(null);
            try {
                const res = await devtoolsApi.queryExplain(
                    appData.id,
                    selectedCollection,
                    params,
                );
                setExplainResult(res.data);
                toast.success('Query analyzed successfully');
            } catch (err) {
                const message =
                    err instanceof Error ? err.message : 'Explain failed';
                setError(message);
            } finally {
                setLoading(false);
            }
        },
        [appData.id, selectedCollection],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Query Analyzer`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Query Analyzer"
                    description="Understand query performance with EXPLAIN plans"
                    actions={
                        <Search className="size-5 text-muted-foreground" />
                    }
                />

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">Build Query</CardTitle>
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
                                loading={loading}
                            />
                        )}
                    </CardContent>
                </Card>

                {error && (
                    <ErrorState
                        title="Query Analysis Failed"
                        message={error}
                        onRetry={() => setError(null)}
                    />
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="text-base">
                            Explain Plan
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <QueryExplainPanel
                            result={explainResult}
                            loading={loading}
                        />
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
