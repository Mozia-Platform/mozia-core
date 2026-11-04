import { usePage } from '@inertiajs/react';
import type { MoziaApp } from '@/types';

/**
 * Extract the current MoziaApp from Inertia shared page props.
 * Looks for `app.data` in the page props, which is the standard
 * shape returned by app-scoped controllers.
 *
 * @returns The current MoziaApp or null if not on an app-scoped page
 */
export function useApp(): MoziaApp | null {
    const { props } = usePage<{ app?: { data: MoziaApp } }>();
    return props.app?.data ?? null;
}

/**
 * Create a typed app accessor from component props.
 * Useful when the app data is passed directly as a prop rather than
 * via Inertia shared props.
 *
 * @param props - Props containing `app.data`
 * @returns The unwrapped MoziaApp object
 */
export function useAppFromProps(props: { app: { data: MoziaApp } }): MoziaApp {
    return props.app.data;
}
