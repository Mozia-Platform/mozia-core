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
        <div className="flex items-center justify-between">
            <div>
                <h1 className="text-2xl font-bold">{title}</h1>
                {description && (
                    <p className="text-muted-foreground">{description}</p>
                )}
            </div>
            {actions && (
                <div className="flex items-center gap-2">{actions}</div>
            )}
        </div>
    );
}
