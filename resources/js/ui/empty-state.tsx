import type { LucideIcon } from 'lucide-react';

type EmptyStateProps = {
    icon?: LucideIcon;
    title: string;
    description?: string;
    action?: React.ReactNode;
};

export function EmptyState({
    icon: Icon,
    title,
    description,
    action,
}: EmptyStateProps) {
    return (
        <div className="flex flex-1 flex-col items-center justify-center rounded-lg border border-dashed p-12">
            {Icon && <Icon className="mb-4 size-12 text-muted-foreground" />}
            <h3 className="text-lg font-semibold">{title}</h3>
            {description && (
                <p className="mb-4 text-muted-foreground">{description}</p>
            )}
            {action}
        </div>
    );
}
