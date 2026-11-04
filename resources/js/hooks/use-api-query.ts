import {
    useQuery,
    useMutation,
    useQueryClient,
    type UseQueryOptions,
} from '@tanstack/react-query';
import { toast } from 'sonner';

/**
 * Typed wrapper around useQuery for API calls.
 * Automatically handles error toasting and provides consistent options.
 *
 * @param key - React Query cache key
 * @param fetcher - Async function that returns data
 * @param options - Additional React Query options
 */
export function useApiQuery<T>(
    key: unknown[],
    fetcher: () => Promise<T>,
    options?: Omit<UseQueryOptions<T, Error>, 'queryKey' | 'queryFn'>,
) {
    return useQuery<T, Error>({
        queryKey: key,
        queryFn: fetcher,
        ...options,
    });
}

/**
 * Typed wrapper around useMutation with toast notifications.
 * Shows success/error toasts automatically.
 *
 * @param mutationFn - Async mutation function
 * @param options - Config with successMessage, invalidateKeys, and standard mutation options
 */
export function useApiMutation<TData, TVariables>(
    mutationFn: (variables: TVariables) => Promise<TData>,
    options?: {
        successMessage?: string;
        invalidateKeys?: unknown[][];
        onSuccess?: (data: TData, variables: TVariables) => void;
        onError?: (error: Error, variables: TVariables) => void;
    },
) {
    const queryClient = useQueryClient();

    return useMutation({
        mutationFn,
        onSuccess: (data, variables) => {
            if (options?.successMessage) {
                toast.success(options.successMessage);
            }

            if (options?.invalidateKeys) {
                for (const key of options.invalidateKeys) {
                    queryClient.invalidateQueries({ queryKey: key });
                }
            }

            options?.onSuccess?.(data, variables);
        },
        onError: (error: Error, variables) => {
            toast.error(error.message || 'Something went wrong');
            options?.onError?.(error, variables);
        },
    });
}
