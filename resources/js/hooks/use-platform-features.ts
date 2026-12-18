import { usePage } from '@inertiajs/react';

/**
 * What this server can serve (REL-06). Shared by HandleInertiaRequests; the server
 * refuses unavailable features on its own, this only keeps the UI honest about them.
 */
export type PlatformFeatures = {
    push: boolean;
    webhooks: boolean;
    lifecycleHooks: boolean;
    functions: boolean;
    cloudCode: boolean;
    devtools: boolean;
};

const NONE: PlatformFeatures = {
    push: false,
    webhooks: false,
    lifecycleHooks: false,
    functions: false,
    cloudCode: false,
    devtools: false,
};

export function usePlatformFeatures(): PlatformFeatures {
    const { features } = usePage<{ features?: PlatformFeatures }>().props;

    return features ?? NONE;
}
