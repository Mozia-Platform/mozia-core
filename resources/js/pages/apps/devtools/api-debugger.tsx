import { Head, router } from '@inertiajs/react';
import { Bug, RefreshCw } from 'lucide-react';
import { useCallback, useState } from 'react';
import { toast } from 'sonner';
import { JsonViewer } from '@/devtools/JsonViewer';
import { RequestReplayTable } from '@/devtools/RequestReplayTable';
import AppLayout from '@/layouts/app-layout';
import { devtoolsApi } from '@/services/api';
import type { ApiRequestLog, BreadcrumbItem, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { EmptyState } from '@/ui/empty-state';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    logs: ApiRequestLog[];
};

export default function ApiDebuggerPage({ app, logs }: Props) {
    const appData = app.data;
    const [replaying, setReplaying] = useState<number | null>(null);
    const [replayResult, setReplayResult] = useState<{
        success: boolean;
        data?: unknown;
        error?: string;
    } | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'API Debugger',
            href: `/apps/${appData.id}/devtools/api-debugger`,
        },
    ];

    const handleReplay = useCallback(
        async (log: ApiRequestLog) => {
            setReplaying(log.id);
            setReplayResult(null);
            try {
                const res = await devtoolsApi.replayRequest(appData.id, log.id);
                setReplayResult({ success: true, data: res.data });
                toast.success(`Replayed ${log.method} ${log.endpoint}`);
            } catch (err) {
                const message =
                    err instanceof Error ? err.message : 'Replay failed';
                setReplayResult({ success: false, error: message });
            } finally {
                setReplaying(null);
            }
        },
        [appData.id],
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - API Debugger`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="API Request Debugger"
                    description="Inspect and replay SDK API requests"
                    actions={
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => router.reload({ only: ['logs'] })}
                        >
                            <RefreshCw className="size-4" />
                            Refresh
                        </Button>
                    }
                />

                {replayResult && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Replay Result
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            {replayResult.success ? (
                                <JsonViewer data={replayResult.data} />
                            ) : (
                                <div className="rounded-lg border border-destructive/50 bg-destructive/10 p-3 text-sm text-destructive">
                                    {replayResult.error}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                )}

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2 text-base">
                            <Bug className="size-4" />
                            Recent Requests ({logs.length})
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        {logs.length === 0 ? (
                            <EmptyState
                                icon={Bug}
                                title="No API requests recorded"
                                description="SDK requests will appear here once the API logging middleware is active."
                            />
                        ) : (
                            <RequestReplayTable
                                logs={logs}
                                onReplay={handleReplay}
                                replaying={replaying}
                            />
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
