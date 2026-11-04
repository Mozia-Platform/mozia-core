import { Label } from '@/ui/label';

type QueryJsonEditorProps = {
    value: string;
    onChange: (value: string) => void;
    label?: string;
    placeholder?: string;
    rows?: number;
};

export function QueryJsonEditor({
    value,
    onChange,
    label = 'Query JSON',
    placeholder = '{"field": "value"}',
    rows = 6,
}: QueryJsonEditorProps) {
    const isValid = (() => {
        if (!value.trim()) return true;
        try {
            JSON.parse(value);
            return true;
        } catch {
            return false;
        }
    })();

    return (
        <div className="space-y-2">
            {label && <Label>{label}</Label>}
            <textarea
                value={value}
                onChange={(e) => onChange(e.target.value)}
                placeholder={placeholder}
                rows={rows}
                className={`w-full rounded-md border border-input bg-background p-3 font-mono text-sm ${
                    !isValid ? 'border-destructive focus:ring-destructive' : ''
                }`}
            />
            {!isValid && (
                <p className="text-xs text-destructive">Invalid JSON</p>
            )}
        </div>
    );
}
