import { Link } from '@inertiajs/react';
import { Database, FileText } from 'lucide-react';
import type { Collection } from '@/types';
import { Badge } from '@/ui/badge';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';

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
            className="block"
        >
            <Card className="transition-shadow hover:shadow-md">
                <CardHeader>
                    <div className="flex items-center justify-between">
                        <div className="flex items-center gap-2">
                            <Database className="size-5 text-primary" />
                            <CardTitle className="text-base">
                                {collection.name}
                            </CardTitle>
                        </div>
                        {collection.records_count !== undefined && (
                            <Badge variant="outline">
                                <FileText className="size-3" />
                                {collection.records_count} record
                                {collection.records_count !== 1 ? 's' : ''}
                            </Badge>
                        )}
                    </div>
                </CardHeader>
                <CardContent>
                    {collection.schema?.fields &&
                    collection.schema.fields.length > 0 ? (
                        <div className="flex flex-wrap gap-1">
                            {collection.schema.fields.map((field) => (
                                <Badge
                                    key={field.name}
                                    variant="secondary"
                                    className="text-xs"
                                >
                                    {field.name}: {field.type}
                                </Badge>
                            ))}
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">
                            No schema defined
                        </p>
                    )}
                </CardContent>
            </Card>
        </Link>
    );
}
