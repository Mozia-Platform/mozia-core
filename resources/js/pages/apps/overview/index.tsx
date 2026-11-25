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
import { usePlatformFeatures } from '@/hooks/use-platform-features';
import AppLayout from '@/layouts/app-layout';
import type { AppOverviewStats, BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    stats: AppOverviewStats;
};

export default function OverviewPage({ app, stats }: Props) {
    const appData = app.data;
    const features = usePlatformFeatures();

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Overview', href: `/apps/${appData.id}/overview` },
    ];

    const allMetrics = [
        {
            label: 'Collections',
            value: stats.collections_count,
            icon: Database,
            href: `/apps/${appData.id}/collections`,
        },
        {
            label: 'Records',
            value: stats.records_count,
            icon: Layers,
            href: `/apps/${appData.id}/collections`,
        },
        {
            label: 'Files',
            value: stats.files_count,
            icon: FileText,
            href: `/apps/${appData.id}/files`,
        },
        {
            label: 'App users',
            value: stats.app_users_count,
            icon: Users,
            href: `/apps/${appData.id}/users`,
        },
        {
            label: 'Installations',
            value: stats.installations_count,
            icon: Bell,
            href: `/apps/${appData.id}/push`,
        },
        {
            label: 'Cloud functions',
            value: stats.cloud_functions_count,
            icon: Cloud,
            href: `/apps/${appData.id}/cloud-code/functions`,
        },
    ];

    // REL-06: features this server does not serve are not presented as working.
    const metrics = allMetrics.filter(
        (m) => features.cloudCode || m.label !== 'Cloud functions',
    );

    const allQuickLinks = [
        {
            title: 'Realtime',
            description: 'Monitor live query subscriptions',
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
            title: 'Query playground',
            description: 'Test Parse-style queries',
            icon: Database,
            href: `/apps/${appData.id}/devtools/query-playground`,
        },
    ];

    const quickLinks = allQuickLinks.filter(
        (link) =>
            (features.push || link.title !== 'Push notifications') &&
            (features.devtools || link.title !== 'Query playground'),
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Overview`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-8 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title={appData.name}
                    description={appData.description || 'Application overview'}
                    actions={
                        <Badge
                            variant="neutral"
                            className="font-mono font-medium"
                        >
                            {appData.slug}
                        </Badge>
                    }
                />

                <ul className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    {metrics.map((m) => (
                        <li key={m.label}>
                            <Link
                                href={m.href}
                                className="flex h-full flex-col gap-2 rounded-xl border bg-card p-5 transition-colors duration-150 ease-out hover:border-input hover:bg-accent"
                            >
                                <span className="flex items-center justify-between text-sm font-semibold text-muted-foreground">
                                    {m.label}
                                    <m.icon
                                        className="size-4 text-link"
                                        aria-hidden
                                    />
                                </span>
                                <span className="text-3xl font-bold tracking-[-0.02em] tabular-nums">
                                    {m.value.toLocaleString()}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>

                {quickLinks.length > 0 && (
                    <section aria-labelledby="quick-access">
                        <h2
                            id="quick-access"
                            className="mb-3 text-base font-bold tracking-[-0.01em]"
                        >
                            Quick access
                        </h2>
                        <ul className="grid gap-3 md:grid-cols-3">
                            {quickLinks.map((link) => (
                                <li key={link.title}>
                                    <Link
                                        href={link.href}
                                        className="flex h-full items-start gap-3 rounded-xl border bg-card p-4 transition-colors duration-150 ease-out hover:border-input hover:bg-accent"
                                    >
                                        <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-info-soft text-link">
                                            <link.icon className="size-5" />
                                        </span>
                                        <span>
                                            <span className="block font-semibold">
                                                {link.title}
                                            </span>
                                            <span className="mt-0.5 block text-sm text-muted-foreground">
                                                {link.description}
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
