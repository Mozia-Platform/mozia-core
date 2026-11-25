type SectionHeaderProps = {
    title: string;
    description?: string;
    actions?: React.ReactNode;
};

export function SectionHeader({
    title,
    description,
    actions,
}: SectionHeaderProps) {
    return (
        <div className="flex flex-wrap items-end justify-between gap-4">
            <div className="min-w-0">
                <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                    {title}
                </h1>
                {description && (
                    <p className="mt-1 text-muted-foreground">{description}</p>
                )}
            </div>
            {actions && (
                <div className="flex flex-wrap items-center gap-2">
                    {actions}
                </div>
            )}
        </div>
    );
}
