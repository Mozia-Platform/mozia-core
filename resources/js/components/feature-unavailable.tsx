import { CircleSlash } from 'lucide-react';
import type { ReactNode } from 'react';
import { Badge } from '@/ui/badge';

/**
 * A feature this server does not provide. Neutral on purpose: it is not an
 * error and never a success (brand spec section 5, "Status").
 */
export default function FeatureUnavailable({
    title,
    children,
}: {
    title: string;
    children: ReactNode;
}) {
    return (
        <div
            role="note"
            className="flex flex-col gap-3 rounded-xl border bg-muted/60 p-4 sm:flex-row sm:items-start sm:gap-4 sm:p-5"
        >
            <CircleSlash
                className="hidden size-5 shrink-0 text-muted-foreground sm:mt-0.5 sm:block"
                aria-hidden
            />
            <div className="min-w-0 space-y-1.5">
                <div className="flex flex-wrap items-center gap-2">
                    <p className="font-semibold">{title}</p>
                    <Badge variant="neutral">Not included in Core 1.0</Badge>
                </div>
                <div className="text-sm text-muted-foreground">{children}</div>
            </div>
        </div>
    );
}
