import { Head, Link } from '@inertiajs/react';
import {
    BarChart3,
    Bell,
    Cloud,
    Database,
    FileText,
    Gauge,
    Key,
    Layers,
    Radio,
    Settings,
    Terminal,
    Users,
    Webhook,
} from 'lucide-react';
import { usePlatformFeatures } from '@/hooks/use-platform-features';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';

export default function AppShow({ app }: { app: { data: MoziaApp } }) {
    const appData = app.data;
    const features = usePlatformFeatures();

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
    ];

    const sections = [
        {
            title: 'Overview',
            description: 'Metrics and quick access',
            icon: BarChart3,
            href: `/apps/${appData.id}/overview`,
        },
        {
            title: 'Collections',
            description: 'Data schemas and collections',
            icon: Database,
            href: `/apps/${appData.id}/collections`,
            count: appData.collections_count,
        },
        {
            title: 'Files',
            description: 'Upload and manage files',
            icon: FileText,
            href: `/apps/${appData.id}/files`,
        },
        {
            title: 'Monitoring',
            description: 'API metrics and performance',
            icon: Gauge,
            href: `/apps/${appData.id}/monitoring`,
        },
        {
            title: 'Realtime',
            description: 'Live query subscriptions',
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
            title: 'Cloud Functions',
            description: 'Server-side logic',
            icon: Cloud,
            href: `/apps/${appData.id}/cloud-code/functions`,
        },
        {
            title: 'Cloud Hooks',
            description: 'Event-driven triggers',
            icon: Webhook,
            href: `/apps/${appData.id}/cloud-code/hooks`,
        },
        {
            title: 'App Users',
            description: 'SDK/mobile users',
            icon: Users,
            href: `/apps/${appData.id}/users`,
        },
        {
            title: 'Query Playground',
            description: 'Test queries interactively',
            icon: Terminal,
            href: `/apps/${appData.id}/devtools/query-playground`,
        },
        {
            title: 'Analytics',
            description: 'View app usage and events',
            icon: BarChart3,
            href: `/apps/${appData.id}/analytics`,
        },
        {
            title: 'Settings',
            description: 'Keys, sessions, installations',
            icon: Settings,
            href: `/apps/${appData.id}/settings`,
        },
    ];

    // REL-06: no tile for a feature this server does not serve.
    const hidden = new Set<string>([
        ...(features.push ? [] : ['Push Notifications']),
        ...(features.cloudCode ? [] : ['Cloud Functions', 'Cloud Hooks']),
        ...(features.devtools ? [] : ['Query Playground']),
    ]);
    const available = sections.filter((section) => !hidden.has(section.title));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={appData.name} />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <div className="flex items-start justify-between">
                    <div>
                        <div className="flex items-center gap-3">
                            <h1 className="text-2xl font-bold">
                                {appData.name}
                            </h1>
                            <Badge variant="secondary">{appData.slug}</Badge>
                        </div>
                        <p className="mt-1 text-muted-foreground">
                            {appData.description || 'No description'}
                        </p>
                    </div>
                    <div className="flex items-center gap-2 text-sm text-muted-foreground">
                        <Users className="size-4" />
                        <span>{appData.users_count ?? 0} members</span>
                        <Layers className="ml-3 size-4" />
                        <span>Owner: {appData.owner?.name || 'You'}</span>
                    </div>
                </div>

                <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {available.map((section) => (
                        <Link key={section.title} href={section.href}>
                            <Card className="transition-shadow hover:shadow-md">
                                <CardHeader>
                                    <div className="flex items-center gap-3">
                                        <div className="flex size-10 items-center justify-center rounded-lg bg-primary/10">
                                            <section.icon className="size-5 text-primary" />
                                        </div>
                                        <div>
                                            <CardTitle className="text-base">
                                                {section.title}
                                            </CardTitle>
                                            {section.count !== undefined && (
                                                <Badge
                                                    variant="outline"
                                                    className="mt-1"
                                                >
                                                    {section.count}
                                                </Badge>
                                            )}
                                        </div>
                                    </div>
                                </CardHeader>
                                <CardContent>
                                    <CardDescription>
                                        {section.description}
                                    </CardDescription>
                                </CardContent>
                            </Card>
                        </Link>
                    ))}
                </div>

                <Card>
                    <CardHeader>
                        <CardTitle className="flex items-center gap-2">
                            <Key className="size-5" />
                            Quick Start
                        </CardTitle>
                    </CardHeader>
                    <CardContent>
                        <div className="rounded-lg bg-muted p-4 font-mono text-sm">
                            <p className="text-muted-foreground">
                                # Create a record via API
                            </p>
                            <p>
                                curl -X POST /api/apps/{appData.id}
                                /collections/&#123;id&#125;/records \
                            </p>
                            <p className="pl-4">
                                -H &quot;Authorization: Bearer YOUR_TOKEN&quot;
                                \
                            </p>
                            <p className="pl-4">
                                -d &#39;&#123;&quot;data&quot;:
                                &#123;&quot;title&quot;: &quot;Hello
                                World&quot;&#125;&#125;&#39;
                            </p>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
