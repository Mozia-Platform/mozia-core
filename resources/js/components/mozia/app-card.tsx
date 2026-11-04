import { Link } from '@inertiajs/react';
import { Database, Layers, Users } from 'lucide-react';
import type { MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';

export function AppCard({ app }: { app: MoziaApp }) {
    return (
        <Link href={`/apps/${app.id}`} className="block">
            <Card className="transition-shadow hover:shadow-md">
                <CardHeader>
                    <div className="flex items-center justify-between">
                        <CardTitle className="text-lg">{app.name}</CardTitle>
                        <Badge variant="secondary">{app.slug}</Badge>
                    </div>
                    <CardDescription className="line-clamp-2">
                        {app.description || 'No description'}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div className="flex gap-4 text-sm text-muted-foreground">
                        {app.collections_count !== undefined && (
                            <div className="flex items-center gap-1">
                                <Database className="size-4" />
                                <span>
                                    {app.collections_count} collection
                                    {app.collections_count !== 1 ? 's' : ''}
                                </span>
                            </div>
                        )}
                        {app.users_count !== undefined && (
                            <div className="flex items-center gap-1">
                                <Users className="size-4" />
                                <span>
                                    {app.users_count} user
                                    {app.users_count !== 1 ? 's' : ''}
                                </span>
                            </div>
                        )}
                        <div className="flex items-center gap-1">
                            <Layers className="size-4" />
                            <span>{app.owner?.name || 'You'}</span>
                        </div>
                    </div>
                </CardContent>
            </Card>
        </Link>
    );
}
