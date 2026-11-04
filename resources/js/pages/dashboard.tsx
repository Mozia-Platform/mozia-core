import { Head, Link, usePage } from '@inertiajs/react';
import { Boxes, Database, FileText, Plus, Users } from 'lucide-react';
import AppLayout from '@/layouts/app-layout';
import { dashboard } from '@/routes';
import type { BreadcrumbItem } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';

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
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                {/* Welcome Header */}
                <div>
                    <h1 className="text-2xl font-bold">
                        Welcome back, {auth.user.name}
                    </h1>
                    <p className="text-muted-foreground">
                        Manage your applications and backend services
                    </p>
                </div>

                {/* Stats Overview */}
                <div className="grid gap-4 md:grid-cols-4">
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Total Apps
                            </CardTitle>
                            <Boxes className="size-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">
                                {apps.length}
                            </div>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Platform
                            </CardTitle>
                            <Database className="size-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">Mozia</div>
                            <p className="text-xs text-muted-foreground">
                                MBaaS
                            </p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Modules
                            </CardTitle>
                            <FileText className="size-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">7</div>
                            <p className="text-xs text-muted-foreground">
                                Active modules
                            </p>
                        </CardContent>
                    </Card>
                    <Card>
                        <CardHeader className="flex flex-row items-center justify-between space-y-0 pb-2">
                            <CardTitle className="text-sm font-medium">
                                Auth
                            </CardTitle>
                            <Users className="size-4 text-muted-foreground" />
                        </CardHeader>
                        <CardContent>
                            <div className="text-2xl font-bold">Active</div>
                            <p className="text-xs text-muted-foreground">
                                Sanctum + Per-App
                            </p>
                        </CardContent>
                    </Card>
                </div>

                {/* Apps Quick Access */}
                <div>
                    <div className="mb-4 flex items-center justify-between">
                        <h2 className="text-lg font-semibold">Your Apps</h2>
                        <Button asChild size="sm">
                            <Link href="/apps">
                                <Plus className="size-4" />
                                Manage Apps
                            </Link>
                        </Button>
                    </div>

                    {apps.length === 0 ? (
                        <Card>
                            <CardContent className="flex flex-col items-center justify-center py-12">
                                <Boxes className="mb-4 size-12 text-muted-foreground" />
                                <h3 className="text-lg font-semibold">
                                    No apps yet
                                </h3>
                                <p className="mb-4 text-muted-foreground">
                                    Create your first app to get started with
                                    Mozia MBaaS.
                                </p>
                                <Button asChild>
                                    <Link href="/apps">
                                        <Plus className="size-4" />
                                        Create App
                                    </Link>
                                </Button>
                            </CardContent>
                        </Card>
                    ) : (
                        <div className="grid gap-3 md:grid-cols-2 lg:grid-cols-3">
                            {apps.map((app) => (
                                <Link
                                    key={app.id}
                                    href={`/apps/${app.id}`}
                                    className="block"
                                >
                                    <Card className="transition-shadow hover:shadow-md">
                                        <CardHeader className="pb-3">
                                            <div className="flex items-center justify-between">
                                                <CardTitle className="text-base">
                                                    {app.name}
                                                </CardTitle>
                                                <Badge
                                                    variant="secondary"
                                                    className="text-xs"
                                                >
                                                    {app.slug}
                                                </Badge>
                                            </div>
                                        </CardHeader>
                                        <CardContent>
                                            <CardDescription className="text-xs">
                                                Click to manage collections,
                                                files, analytics, and settings.
                                            </CardDescription>
                                        </CardContent>
                                    </Card>
                                </Link>
                            ))}
                        </div>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
