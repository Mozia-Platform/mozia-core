import { Head, router } from '@inertiajs/react';
import { Activity, RefreshCw, Radio, Zap } from 'lucide-react';
import {
    Area,
    AreaChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { useChartTheme } from '@/hooks/use-chart-theme';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';

type Metrics = {
    requests_per_minute: Record<number, number>;
    error_rate: number;
    p95_latency_ms: number;
    slow_queries: Array<{
        endpoint: string;
        method: string;
        duration_ms: number;
        status_code: number;
        created_at: string;
    }>;
    total_requests: number;
    total_errors: number;
};

type RealtimeMetrics = {
    connections_count: number;
    subscriptions_count: number;
    subscriptions_by_collection: Array<{
        collection_id: number;
        collection_name: string;
        count: number;
    }>;
    events_per_second: number;
};

type Props = {
    app: { data: MoziaApp };
    metrics: Metrics;
    realtime?: RealtimeMetrics;
};

export default function MonitoringPage({
    app,
    metrics,
    realtime = {
        connections_count: 0,
        subscriptions_count: 0,
        subscriptions_by_collection: [],
        events_per_second: 0,
    },
}: Props) {
    const appData = app.data;
    const {
        chartCursorStroke,
        chartGridStroke,
        chartLabelColor,
        chartSeriesFill,
        chartSeriesStroke,
        chartShellClassName,
        chartTooltipStyle,
    } = useChartTheme({ accent: 'emerald' });

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Monitoring', href: `/apps/${appData.id}/monitoring` },
    ];

    const chartData = Object.entries(metrics.requests_per_minute).map(
        ([ts, count]) => ({
            time: new Date(Number(ts)).toLocaleTimeString([], {
                hour: '2-digit',
                minute: '2-digit',
            }),
            requests: count,
        }),
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Monitoring`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold">Monitoring</h1>
                        <p className="text-muted-foreground">
                            API metrics for {appData.name} (last 24h)
                        </p>
                    </div>
                    <Button
                        variant="outline"
                        size="sm"
                        onClick={() => router.reload()}
                    >
                        <RefreshCw className="mr-2 size-4" />
                        Refresh
                    </Button>
                </div>

                {/* Realtime Visualization */}
                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <Radio className="size-5" />
                            Realtime
                        </CardTitle>
                        <CardDescription>
                            Live connections, subscriptions, and event
                            throughput
                        </CardDescription>
                    </CardHeader>
                    <CardContent className="space-y-6">
                        <div className="grid gap-4 sm:grid-cols-3">
                            <div className="flex items-center gap-4 rounded-lg border p-4">
                                <Activity className="size-8 text-primary" />
                                <div>
                                    <p className="text-2xl font-bold">
                                        {realtime.connections_count}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        Connections
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-center gap-4 rounded-lg border p-4">
                                <Zap className="size-8 text-primary" />
                                <div>
                                    <p className="text-2xl font-bold">
                                        {realtime.subscriptions_count}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        Subscriptions
                                    </p>
                                </div>
                            </div>
                            <div className="flex items-center gap-4 rounded-lg border p-4">
                                <div className="flex size-8 items-center justify-center rounded-lg bg-primary/10">
                                    <span className="text-lg font-bold text-primary">
                                        /s
                                    </span>
                                </div>
                                <div>
                                    <p className="text-2xl font-bold">
                                        {realtime.events_per_second}
                                    </p>
                                    <p className="text-sm text-muted-foreground">
                                        Events/sec
                                    </p>
                                </div>
                            </div>
                        </div>
                        {realtime.subscriptions_by_collection.length > 0 && (
                            <div>
                                <p className="mb-2 text-sm font-medium">
                                    Subscriptions by collection
                                </p>
                                <div className="flex flex-wrap gap-2">
                                    {realtime.subscriptions_by_collection.map(
                                        (c) => (
                                            <Badge
                                                key={c.collection_id}
                                                variant="secondary"
                                                className="gap-1"
                                            >
                                                {c.collection_name}: {c.count}
                                            </Badge>
                                        ),
                                    )}
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Summary Cards */}
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Total Requests
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">
                                {metrics.total_requests.toLocaleString()}
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Error Rate
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">
                                {metrics.error_rate}%
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {metrics.total_errors} errors
                            </p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                p95 Latency
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">
                                {metrics.p95_latency_ms} ms
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Slow Queries
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">
                                {metrics.slow_queries.length}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                &gt; 500ms
                            </p>
                        </CardContent>
                    </Card>
                </div>

                {/* Requests per minute chart */}
                <Card>
                    <CardHeader>
                        <CardTitle>Requests per Minute</CardTitle>
                        <CardDescription>
                            API request volume over the last 24 hours
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {chartData.length === 0 ? (
                            <div className="flex h-[200px] items-center justify-center rounded-lg border border-dashed">
                                <p className="text-muted-foreground">
                                    No request data yet. Make API calls to see
                                    metrics.
                                </p>
                            </div>
                        ) : (
                            <div className={chartShellClassName}>
                                <ResponsiveContainer width="100%" height={280}>
                                    <AreaChart data={chartData}>
                                        <CartesianGrid
                                            stroke={chartGridStroke}
                                            strokeDasharray="3 3"
                                            vertical={false}
                                        />
                                        <XAxis
                                            axisLine={false}
                                            className="text-xs"
                                            dataKey="time"
                                            tick={{
                                                fill: chartLabelColor,
                                                fontSize: 12,
                                            }}
                                            tickLine={false}
                                        />
                                        <YAxis
                                            axisLine={false}
                                            className="text-xs"
                                            tick={{
                                                fill: chartLabelColor,
                                                fontSize: 12,
                                            }}
                                            tickLine={false}
                                        />
                                        <Tooltip
                                            contentStyle={chartTooltipStyle}
                                            cursor={{
                                                stroke: chartCursorStroke,
                                                strokeWidth: 1,
                                            }}
                                            labelStyle={{
                                                color: 'hsl(var(--foreground))',
                                                fontWeight: 600,
                                            }}
                                        />
                                        <Area
                                            dataKey="requests"
                                            fill={chartSeriesFill}
                                            stroke={chartSeriesStroke}
                                            strokeWidth={2}
                                            type="monotone"
                                        />
                                    </AreaChart>
                                </ResponsiveContainer>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Slow queries table */}
                <Card>
                    <CardHeader>
                        <CardTitle>Slow Queries</CardTitle>
                        <CardDescription>
                            Requests exceeding 500ms (top 20)
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {metrics.slow_queries.length === 0 ? (
                            <div className="rounded-lg border border-dashed p-8 text-center">
                                <p className="text-muted-foreground">
                                    No slow queries in the last 24 hours.
                                </p>
                            </div>
                        ) : (
                            <div className="overflow-x-auto rounded-xl border bg-card">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b bg-muted/50">
                                            <th className="px-4 py-3 text-left font-medium">
                                                Endpoint
                                            </th>
                                            <th className="px-4 py-3 text-left font-medium">
                                                Method
                                            </th>
                                            <th className="px-4 py-3 text-left font-medium">
                                                Duration
                                            </th>
                                            <th className="px-4 py-3 text-left font-medium">
                                                Status
                                            </th>
                                            <th className="px-4 py-3 text-left font-medium">
                                                Time
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {metrics.slow_queries.map((q, i) => (
                                            <tr
                                                key={i}
                                                className="border-b last:border-0"
                                            >
                                                <td className="max-w-[200px] truncate px-4 py-3 font-mono text-xs">
                                                    {q.endpoint}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Badge variant="outline">
                                                        {q.method}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 font-medium">
                                                    {q.duration_ms} ms
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Badge
                                                        variant={
                                                            q.status_code >= 400
                                                                ? 'destructive'
                                                                : 'secondary'
                                                        }
                                                    >
                                                        {q.status_code}
                                                    </Badge>
                                                </td>
                                                <td className="px-4 py-3 text-xs text-muted-foreground">
                                                    {q.created_at
                                                        ? new Date(
                                                              q.created_at,
                                                          ).toLocaleString()
                                                        : '—'}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
