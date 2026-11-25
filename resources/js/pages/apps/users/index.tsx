import { Head } from '@inertiajs/react';
import { Users } from 'lucide-react';
import AppLayout from '@/layouts/app-layout';
import type { AppUser, BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { EmptyState } from '@/ui/empty-state';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    appUsers: { data: AppUser[] };
};

export default function AppUsersPage({ app, appUsers }: Props) {
    const appData = app.data;
    const users = appUsers.data ?? [];

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'App Users', href: `/apps/${appData.id}/users` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - App users`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="App users"
                    description={`People who sign in to ${appData.name} through the SDKs or the REST API.`}
                />

                {users.length === 0 ? (
                    <EmptyState
                        icon={Users}
                        title="No app users yet"
                        description="App users appear here once they sign up from your app through an SDK or the REST API auth endpoints."
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/60">
                                    <th className="h-11 px-4 text-left font-semibold">
                                        ID
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Name
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Email
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Verified
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Registered
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {users.map((user) => (
                                    <tr
                                        key={user.id}
                                        className="border-b transition-colors last:border-b-0 hover:bg-accent/70"
                                    >
                                        <td className="px-4 py-3 font-mono text-xs text-muted-foreground">
                                            {user.id}
                                        </td>
                                        <td className="px-4 py-3 font-medium">
                                            {user.name}
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {user.email}
                                        </td>
                                        <td className="px-4 py-3">
                                            {user.email_verified_at ? (
                                                <Badge variant="success">
                                                    <span
                                                        aria-hidden
                                                        className="size-1.5 rounded-full bg-current"
                                                    />
                                                    Verified
                                                </Badge>
                                            ) : (
                                                <Badge variant="neutral">
                                                    <span
                                                        aria-hidden
                                                        className="size-1.5 rounded-full bg-current"
                                                    />
                                                    Not verified
                                                </Badge>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-xs text-muted-foreground">
                                            {new Date(
                                                user.created_at,
                                            ).toLocaleDateString()}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
