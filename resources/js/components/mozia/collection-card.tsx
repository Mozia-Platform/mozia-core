import { Link } from '@inertiajs/react';
import { Database } from 'lucide-react';
import type { Collection } from '@/types';
import { Badge } from '@/ui/badge';

export function CollectionCard({
    collection,
    appId,
}: {
    collection: Collection;
    appId: number;
}) {
    return (
        <Link
            href={`/apps/${appId}/collections/${collection.id}/records`}
            className="flex h-full flex-col gap-3 rounded-xl border bg-card p-5 transition-colors duration-150 ease-out hover:border-input hover:bg-accent"
        >
            <div className="flex items-start justify-between gap-3">
                <span className="flex min-w-0 items-center gap-2">
                    <Database
                        className="size-4 shrink-0 text-link"
                        aria-hidden
                    />
                    <span className="truncate font-mono text-[0.9375rem] font-semibold">
                        {collection.name}
                    </span>
                </span>
                {collection.records_count !== undefined && (
                    <span className="shrink-0 text-sm text-muted-foreground tabular-nums">
                        {collection.records_count}{' '}
                        {collection.records_count === 1 ? 'record' : 'records'}
                    </span>
                )}
            </div>
            {collection.schema?.fields &&
            collection.schema.fields.length > 0 ? (
                <div className="flex flex-wrap gap-1.5">
                    {collection.schema.fields.map((field) => (
                        <Badge
                            key={field.name}
                            variant="neutral"
                            className="font-mono font-medium"
                        >
                            {field.name}
                            <span className="text-muted-foreground/80">
                                {field.type}
                            </span>
                        </Badge>
                    ))}
                </div>
            ) : (
                <p className="text-sm text-muted-foreground">
                    No schema: records accept any JSON.
                </p>
            )}
        </Link>
    );
}
