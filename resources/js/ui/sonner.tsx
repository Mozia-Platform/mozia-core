import { Toaster as SonnerToaster } from 'sonner';
import { useAppearance } from '@/hooks/use-appearance';

export function Toaster() {
    const { appearance } = useAppearance();

    return (
        <SonnerToaster
            theme={appearance === 'dark' ? 'dark' : 'light'}
            position="bottom-right"
            richColors
            closeButton
            toastOptions={{
                duration: 4000,
                classNames: {
                    toast: 'font-sans',
                },
            }}
        />
    );
}
