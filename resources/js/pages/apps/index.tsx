import { Head, Link } from '@inertiajs/react';
import { Boxes, Plus } from 'lucide-react';
import { AppCard } from '@/components/mozia/app-card';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { PageSkeleton } from '@/ui/page-skeleton';
import { SectionHeader } from '@/ui/section-header';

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
            <div className="flex h-full flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Apps"
                    description="Each app has its own collections, users, files and keys on this server."
                    actions={
                        <Button asChild>
                            <Link href="/apps/create">
                                <Plus />
                                Create app
                            </Link>
                        </Button>
                    }
                />

                {apps.data.length === 0 ? (
                    <EmptyState
                        icon={Boxes}
                        title="Create your first app"
                        description="Start blank or from a template. Mozia Core creates the collections and a server key for you."
                        action={
                            <Button asChild>
                                <Link href="/apps/create">
                                    <Plus />
                                    Create app
                                </Link>
                            </Button>
                        }
                    />
                ) : (
                    <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {apps.data.map((app) => (
                            <AppCard key={app.id} app={app} />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
