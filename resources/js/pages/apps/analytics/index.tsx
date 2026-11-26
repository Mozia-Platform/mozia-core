import { Head } from '@inertiajs/react';
import {
    Bar,
    BarChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { AnalyticsChart } from '@/components/mozia/analytics-chart';
import { useChartTheme } from '@/hooks/use-chart-theme';
import AppLayout from '@/layouts/app-layout';
import type { Analytic, BreadcrumbItem, EventCounts, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';

export default function AnalyticsIndex({
    app,
    eventCounts,
    eventsOverTime,
    recentEvents,
}: {
    app: { data: MoziaApp };
    eventCounts: EventCounts;
    eventsOverTime?: Record<string, number>;
    recentEvents: { data: Analytic[] };
}) {
    const eventsOverTimeData = eventsOverTime ?? {};
    const appData = app.data;
    const {
        chartCursorFill,
        chartGridStroke,
        chartLabelColor,
        chartSeriesFill,
        chartShellClassName,
        chartTooltipStyle,
    } = useChartTheme({ accent: 'blue' });

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Analytics', href: `/apps/${appData.id}/analytics` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Analytics`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div>
                    <h1 className="text-2xl font-bold">Analytics</h1>
                    <p className="text-muted-foreground">
                        Event tracking for {appData.name}
                    </p>
                </div>

                <AnalyticsChart eventCounts={eventCounts} />

                {/* Events over time chart */}
                <Card>
                    <CardHeader>
                        <CardTitle>Events over time</CardTitle>
                        <CardDescription>
                            Event volume over the last 7 days
                        </CardDescription>
                    </CardHeader>
                    <CardContent>
                        {Object.keys(eventsOverTimeData).length === 0 ? (
                            <div className="flex h-[200px] items-center justify-center rounded-lg border border-dashed">
                                <p className="text-muted-foreground">
                                    No events recorded yet.
                                </p>
                            </div>
                        ) : (
                            <div className={chartShellClassName}>
                                <ResponsiveContainer width="100%" height={280}>
                                    <BarChart
                                        data={Object.entries(
                                            eventsOverTimeData,
                                        ).map(([date, count]) => ({
                                            date: new Date(
                                                date,
                                            ).toLocaleDateString([], {
                                                month: 'short',
                                                day: 'numeric',
                                            }),
                                            events: count,
                                        }))}
                                    >
                                        <CartesianGrid
                                            stroke={chartGridStroke}
                                            strokeDasharray="3 3"
                                            vertical={false}
                                        />
                                        <XAxis
                                            axisLine={false}
                                            className="text-xs"
                                            dataKey="date"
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
                                                fill: chartCursorFill,
                                            }}
                                            labelStyle={{
                                                color: 'hsl(var(--foreground))',
                                                fontWeight: 600,
                                            }}
                                        />
                                        <Bar
                                            dataKey="events"
                                            fill={chartSeriesFill}
                                            radius={[8, 8, 0, 0]}
                                        />
                                    </BarChart>
                                </ResponsiveContainer>
                            </div>
                        )}
                    </CardContent>
                </Card>

                {/* Recent Events */}
                <div>
                    <h2 className="mb-3 text-lg font-semibold">
                        Recent Events
                    </h2>
                    {recentEvents.data.length === 0 ? (
                        <div className="rounded-lg border border-dashed p-8 text-center">
                            <p className="text-muted-foreground">
                                No events recorded yet.
                            </p>
                        </div>
                    ) : (
                        <div className="overflow-x-auto rounded-xl border bg-card">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b bg-muted/50">
                                        <th className="px-4 py-3 text-left font-medium">
                                            Event
                                        </th>
                                        <th className="px-4 py-3 text-left font-medium">
                                            Payload
                                        </th>
                                        <th className="px-4 py-3 text-left font-medium">
                                            Time
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {recentEvents.data.map((event) => (
                                        <tr key={event.id} className="border-b">
                                            <td className="px-4 py-3">
                                                <Badge variant="outline">
                                                    {event.event}
                                                </Badge>
                                            </td>
                                            <td className="max-w-[300px] truncate px-4 py-3 font-mono text-xs">
                                                {event.payload
                                                    ? JSON.stringify(
                                                          event.payload,
                                                      )
                                                    : '—'}
                                            </td>
                                            <td className="px-4 py-3 text-xs text-muted-foreground">
                                                {new Date(
                                                    event.created_at,
                                                ).toLocaleString()}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
