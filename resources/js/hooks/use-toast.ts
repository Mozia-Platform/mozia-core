import { toast } from 'sonner';

/**
 * Convenience wrapper around sonner's toast API.
 * Provides typed methods for success, error, loading, and promise-based toasts.
 */
export function useToast() {
    return {
        success: (message: string, description?: string) =>
            toast.success(message, { description }),

        error: (message: string, description?: string) =>
            toast.error(message, { description }),

        info: (message: string, description?: string) =>
            toast.info(message, { description }),

        warning: (message: string, description?: string) =>
            toast.warning(message, { description }),

        loading: (message: string) => toast.loading(message),

        dismiss: (id?: string | number) => toast.dismiss(id),

        /**
         * Wraps an async operation with loading -> success/error toasts.
         */
        promise: <T>(
            promise: Promise<T>,
            messages: {
                loading: string;
                success: string;
                error?: string;
            },
        ) =>
            toast.promise(promise, {
                loading: messages.loading,
                success: messages.success,
                error: (err) =>
                    messages.error ??
                    (err instanceof Error
                        ? err.message
                        : 'Something went wrong'),
            }),
    };
}

export { toast };
