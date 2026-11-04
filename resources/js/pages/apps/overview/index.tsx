import { Head, Link } from '@inertiajs/react';
import {
    Bell,
    Cloud,
    Database,
    FileText,
    Layers,
    Radio,
    Users,
} from 'lucide-react';
import AppLayout from '@/layouts/app-layout';
import type { AppOverviewStats, BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    stats: AppOverviewStats;
};

export default function OverviewPage({ app, stats }: Props) {
    const appData = app.data;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Overview', href: `/apps/${appData.id}/overview` },
    ];

    const metrics = [
        {
            label: 'Collections',
            value: stats.collections_count,
            icon: Database,
            href: `/apps/${appData.id}/collections`,
            color: 'text-blue-600',
        },
        {
            label: 'Records',
            value: stats.records_count,
            icon: Layers,
            href: `/apps/${appData.id}/collections`,
            color: 'text-indigo-600',
        },
        {
            label: 'Files',
            value: stats.files_count,
            icon: FileText,
            href: `/apps/${appData.id}/files`,
            color: 'text-green-600',
        },
        {
            label: 'App Users',
            value: stats.app_users_count,
            icon: Users,
            href: `/apps/${appData.id}/users`,
            color: 'text-purple-600',
        },
        {
            label: 'Installations',
            value: stats.installations_count,
            icon: Bell,
            href: `/apps/${appData.id}/push`,
            color: 'text-orange-600',
        },
        {
            label: 'Cloud Functions',
            value: stats.cloud_functions_count,
            icon: Cloud,
            href: `/apps/${appData.id}/cloud-code/functions`,
            color: 'text-cyan-600',
        },
    ];

    const quickLinks = [
        {
            title: 'Realtime',
            description: 'Monitor live query subscriptions',
            icon: Radio,
            href: `/apps/${appData.id}/realtime`,
        },
        {
            title: 'Push Notifications',
            description: 'Send push to devices',
            icon: Bell,
            href: `/apps/${appData.id}/push`,
        },
        {
            title: 'Query Playground',
            description: 'Test Parse-style queries',
            icon: Database,
            href: `/apps/${appData.id}/devtools/query-playground`,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Overview`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <SectionHeader
                    title={appData.name}
                    description={appData.description || 'Application overview'}
                    actions={<Badge variant="secondary">{appData.slug}</Badge>}
                />

                {/* Metric Cards */}
                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {metrics.map((m) => (
                        <Link key={m.label} href={m.href}>
                            <Card className="transition-shadow hover:shadow-md">
                                <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                                    <CardTitle className="text-sm font-medium">
                                        {m.label}
                                    </CardTitle>
                                    <m.icon className={`size-4 ${m.color}`} />
                                </CardHeader>
                                <CardContent>
                                    <div className="text-3xl font-bold">
                                        {m.value.toLocaleString()}
                                    </div>
                                </CardContent>
                            </Card>
                        </Link>
                    ))}
                </div>

                {/* Quick Links */}
                <div>
                    <h2 className="mb-3 text-lg font-semibold">Quick Access</h2>
                    <div className="grid gap-4 md:grid-cols-3">
                        {quickLinks.map((link) => (
                            <Link key={link.title} href={link.href}>
                                <Card className="transition-shadow hover:shadow-md">
                                    <CardHeader>
                                        <div className="flex items-center gap-3">
                                            <div className="flex size-10 items-center justify-center rounded-lg bg-primary/10">
                                                <link.icon className="size-5 text-primary" />
                                            </div>
                                            <div>
                                                <CardTitle className="text-base">
                                                    {link.title}
                                                </CardTitle>
                                            </div>
                                        </div>
                                    </CardHeader>
                                    <CardContent>
                                        <CardDescription>
                                            {link.description}
                                        </CardDescription>
                                    </CardContent>
                                </Card>
                            </Link>
                        ))}
                    </div>
                </div>
            </div>
        </AppLayout>
    );
}
