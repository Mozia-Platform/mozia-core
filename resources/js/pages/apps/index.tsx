import { Head, Link } from '@inertiajs/react';
import { Plus } from 'lucide-react';
import { AppCard } from '@/components/mozia/app-card';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import { PageSkeleton } from '@/ui/page-skeleton';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Apps', href: '/apps' },
];

export default function AppsIndex({ apps }: { apps: { data: MoziaApp[] } }) {
    if (!apps) {
        return (
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title="Apps" />
                <PageSkeleton cards={6} />
            </AppLayout>
        );
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Apps" />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold">Your Apps</h1>
                        <p className="text-muted-foreground">
                            Manage your MBaaS applications
                        </p>
                    </div>
                    <Button asChild>
                        <Link href="/apps/create">
                            <Plus className="size-4" />
                            Create App
                        </Link>
                    </Button>
                </div>

                {apps.data.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center rounded-lg border border-dashed p-12">
                        <h3 className="text-lg font-semibold">No apps yet</h3>
                        <p className="mb-4 text-muted-foreground">
                            Create your first app to get started.
                        </p>
                        <Button asChild>
                            <Link href="/apps/create">
                                <Plus className="size-4" />
                                Create App
                            </Link>
                        </Button>
                    </div>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2 lg:grid-cols-3">
                        {apps.data.map((app) => (
                            <AppCard key={app.id} app={app} />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
