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
            <Head title={`${appData.name} - App Users`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <SectionHeader
                    title="App Users"
                    description={`SDK/mobile users for ${appData.name}`}
                />

                {users.length === 0 ? (
                    <EmptyState
                        icon={Users}
                        title="No app users yet"
                        description="Users will appear here when they register via the SDK."
                    />
                ) : (
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/50">
                                    <th className="px-4 py-3 text-left font-medium">
                                        ID
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Name
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Email
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Verified
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Registered
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {users.map((user) => (
                                    <tr
                                        key={user.id}
                                        className="border-b transition-colors hover:bg-muted/25"
                                    >
                                        <td className="px-4 py-3 font-mono text-xs">
                                            {user.id}
                                        </td>
                                        <td className="px-4 py-3 font-medium">
                                            {user.name}
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {user.email}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge
                                                variant={
                                                    user.email_verified_at
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {user.email_verified_at
                                                    ? 'Verified'
                                                    : 'Pending'}
                                            </Badge>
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
