import { Head, Link, usePage } from '@inertiajs/react';
import { Boxes, ChevronRight, Plus } from 'lucide-react';
import AppLayout from '@/layouts/app-layout';
import { dashboard } from '@/routes';
import type { BreadcrumbItem } from '@/types';
import { Button } from '@/ui/button';

type SidebarApp = {
    id: number;
    name: string;
    slug: string;
};

const breadcrumbs: BreadcrumbItem[] = [
    {
        title: 'Dashboard',
        href: dashboard().url,
    },
];

export default function Dashboard() {
    const { auth, userApps } = usePage<{
        auth: { user: { name: string } };
        userApps: SidebarApp[];
    }>().props;

    const apps = userApps ?? [];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Dashboard" />
            <div className="flex h-full flex-1 flex-col gap-8 p-4 sm:p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                            Welcome back, {auth.user.name}
                        </h1>
                        <p className="mt-1 text-muted-foreground">
                            {apps.length === 0
                                ? 'You have no apps on this server yet.'
                                : `You can open ${apps.length} ${apps.length === 1 ? 'app' : 'apps'} on this server.`}
                        </p>
                    </div>
                    <div className="flex flex-wrap gap-2">
                        {apps.length > 0 && (
                            <Button asChild variant="outline">
                                <Link href="/apps">All apps</Link>
                            </Button>
                        )}
                        <Button asChild>
                            <Link href="/apps/create">
                                <Plus />
                                Create app
                            </Link>
                        </Button>
                    </div>
                </div>

                <section aria-labelledby="your-apps">
                    <h2
                        id="your-apps"
                        className="mb-3 text-base font-bold tracking-[-0.01em]"
                    >
                        Your apps
                    </h2>

                    {apps.length === 0 ? (
                        <div className="flex flex-col items-center justify-center rounded-xl border border-dashed bg-card px-6 py-14 text-center">
                            <Boxes className="mb-4 size-10 text-muted-foreground" />
                            <h3 className="text-lg font-bold">
                                Create your first app
                            </h3>
                            <p className="mt-1 mb-5 max-w-md text-muted-foreground">
                                An app holds its own collections, users, files
                                and keys. Start blank or from a template.
                            </p>
                            <Button asChild>
                                <Link href="/apps/create">
                                    <Plus />
                                    Create app
                                </Link>
                            </Button>
                        </div>
                    ) : (
                        <ul className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                            {apps.map((app) => (
                                <li key={app.id}>
                                    <Link
                                        href={`/apps/${app.id}`}
                                        className="group flex items-center gap-3 rounded-xl border bg-card p-4 transition-colors duration-150 ease-out hover:border-input hover:bg-accent"
                                    >
                                        <span className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-info-soft text-link">
                                            <Boxes className="size-5" />
                                        </span>
                                        <span className="min-w-0 flex-1">
                                            <span className="block truncate font-semibold">
                                                {app.name}
                                            </span>
                                            <span className="block truncate font-mono text-xs text-muted-foreground">
                                                {app.slug}
                                            </span>
                                        </span>
                                        <ChevronRight className="size-4 shrink-0 text-muted-foreground transition-transform duration-150 ease-out group-hover:translate-x-0.5" />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>
            </div>
        </AppLayout>
    );
}
