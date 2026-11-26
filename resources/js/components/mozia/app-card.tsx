import { Link } from '@inertiajs/react';
import { Database, Layers, Users } from 'lucide-react';
import type { MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';

export function AppCard({ app }: { app: MoziaApp }) {
    return (
        <Link
            href={`/apps/${app.id}`}
            className="flex h-full flex-col gap-3 rounded-xl border bg-card p-5 transition-colors duration-150 ease-out hover:border-input hover:bg-accent"
        >
            <div className="flex items-start justify-between gap-3">
                <span className="min-w-0 truncate text-base font-bold tracking-[-0.01em]">
                    {app.name}
                </span>
                <Badge variant="neutral" className="font-mono font-medium">
                    {app.slug}
                </Badge>
            </div>
            <p className="line-clamp-2 text-sm text-muted-foreground">
                {app.description || 'No description'}
            </p>
            <div className="mt-auto flex flex-wrap gap-x-4 gap-y-1 text-sm text-muted-foreground">
                {app.collections_count !== undefined && (
                    <span className="flex items-center gap-1.5 tabular-nums">
                        <Database className="size-4" aria-hidden />
                        {app.collections_count}{' '}
                        {app.collections_count === 1
                            ? 'collection'
                            : 'collections'}
                    </span>
                )}
                {app.users_count !== undefined && (
                    <span className="flex items-center gap-1.5 tabular-nums">
                        <Users className="size-4" aria-hidden />
                        {app.users_count}{' '}
                        {app.users_count === 1 ? 'user' : 'users'}
                    </span>
                )}
                <span className="flex items-center gap-1.5">
                    <Layers className="size-4" aria-hidden />
                    <span className="sr-only">Owner:</span>
                    {app.owner?.name || 'You'}
                </span>
            </div>
        </Link>
    );
}
