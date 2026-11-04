import { AlertCircle, RefreshCw } from 'lucide-react';
import { Button } from '@/ui/button';

type ErrorStateProps = {
    title?: string;
    message?: string;
    onRetry?: () => void;
};

/**
 * Full-section error state with optional retry action.
 * Renders a centered error message with a retry button.
 */
export function ErrorState({
    title = 'Something went wrong',
    message = 'An unexpected error occurred. Please try again.',
    onRetry,
}: ErrorStateProps) {
    return (
        <div className="flex flex-1 flex-col items-center justify-center rounded-lg border border-destructive/20 bg-destructive/5 p-12">
            <AlertCircle className="mb-4 size-12 text-destructive" />
            <h3 className="text-lg font-semibold">{title}</h3>
            <p className="mb-4 text-muted-foreground">{message}</p>
            {onRetry && (
                <Button variant="outline" onClick={onRetry}>
                    <RefreshCw className="size-4" />
                    Try Again
                </Button>
            )}
        </div>
    );
}
