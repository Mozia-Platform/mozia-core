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
        <div className="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed bg-card px-6 py-12 text-center">
            {Icon && <Icon className="mb-4 size-10 text-muted-foreground" />}
            <h3 className="text-lg font-bold">{title}</h3>
            {description && (
                <p className="mt-1 mb-5 max-w-md text-muted-foreground">
                    {description}
                </p>
            )}
            {action}
        </div>
    );
}
