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
import { useDatabaseProfile } from '@/hooks/use-database-profile';
import { usePlatformFeatures } from '@/hooks/use-platform-features';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';

export default function AppShow({ app }: { app: { data: MoziaApp } }) {
    const appData = app.data;
    const features = usePlatformFeatures();
    const database = useDatabaseProfile();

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
            description: 'Data schemas and records',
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
            title: 'Push notifications',
            description: 'Send push to devices',
            icon: Bell,
            href: `/apps/${appData.id}/push`,
        },
        {
            title: 'Cloud functions',
            description: 'Server-side logic',
            icon: Cloud,
            href: `/apps/${appData.id}/cloud-code/functions`,
        },
        {
            title: 'Cloud hooks',
            description: 'Event-driven triggers',
            icon: Webhook,
            href: `/apps/${appData.id}/cloud-code/hooks`,
        },
        {
            title: 'App users',
            description: 'People who sign in to this app through the SDKs',
            icon: Users,
            href: `/apps/${appData.id}/users`,
        },
        {
            title: 'Query playground',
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
        ...(features.push ? [] : ['Push notifications']),
        ...(features.cloudCode ? [] : ['Cloud functions', 'Cloud hooks']),
        ...(features.devtools ? [] : ['Query playground']),
    ]);
    const available = sections.filter((section) => !hidden.has(section.title));

    const members = appData.users_count ?? 0;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={appData.name} />
            <div className="flex h-full flex-1 flex-col gap-8 p-4 sm:p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div className="min-w-0">
                        <div className="flex flex-wrap items-center gap-3">
                            <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                                {appData.name}
                            </h1>
                            <Badge
                                variant="neutral"
                                className="font-mono font-medium"
                            >
                                {appData.slug}
                            </Badge>
                        </div>
                        <p className="mt-1 text-muted-foreground">
                            {appData.description || 'No description'}
                        </p>
                    </div>
                    <dl className="flex flex-wrap items-center gap-x-5 gap-y-1 text-sm text-muted-foreground">
                        <div className="flex items-center gap-1.5">
                            <Users className="size-4" aria-hidden />
                            <dt className="sr-only">Members</dt>
                            <dd className="tabular-nums">
                                {members} {members === 1 ? 'member' : 'members'}
                            </dd>
                        </div>
                        <div className="flex items-center gap-1.5">
                            <Layers className="size-4" aria-hidden />
                            <dt>Owner</dt>
                            <dd className="font-medium text-foreground">
                                {appData.owner?.name || 'You'}
                            </dd>
                        </div>
                        {database && (
                            <div className="flex items-center gap-1.5">
                                <Database className="size-4" aria-hidden />
                                <dt>Database</dt>
                                <dd className="font-medium text-foreground">
                                    {database.label}
                                </dd>
                            </div>
                        )}
                    </dl>
                </div>

                <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                    {available.map((section) => (
                        <li key={section.title}>
                            <Link
                                href={section.href}
                                className="group flex h-full items-start gap-3 rounded-xl border bg-card p-4 transition-colors duration-150 ease-out hover:border-input hover:bg-accent"
                            >
                                <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-info-soft text-link">
                                    <section.icon className="size-5" />
                                </span>
                                <span className="min-w-0">
                                    <span className="flex items-baseline gap-2 font-semibold">
                                        {section.title}
                                        {section.count !== undefined && (
                                            <span className="text-sm font-medium text-muted-foreground tabular-nums">
                                                {section.count}
                                            </span>
                                        )}
                                    </span>
                                    <span className="mt-0.5 block text-sm text-muted-foreground">
                                        {section.description}
                                    </span>
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>

                <section aria-labelledby="quick-start">
                    <h2
                        id="quick-start"
                        className="mb-1 flex items-center gap-2 text-base font-bold tracking-[-0.01em]"
                    >
                        <Key className="size-4 text-muted-foreground" />
                        Quick start
                    </h2>
                    <p className="mb-3 text-sm text-muted-foreground">
                        Create a record over the REST API.
                    </p>
                    <pre className="overflow-x-auto rounded-xl bg-code p-4 font-mono text-[0.8125rem] leading-relaxed text-code-foreground">
                        <code>
                            <span className="text-code-muted">
                                # Create a record via API
                            </span>
                            {`
curl -X POST /api/apps/${appData.id}/collections/{id}/records \\
  -H "Authorization: Bearer YOUR_TOKEN" \\
  -d '{"data": {"title": "Hello World"}}'`}
                        </code>
                    </pre>
                </section>
            </div>
        </AppLayout>
    );
}
