import { Link } from '@inertiajs/react';
import AppLogoIcon from '@/components/app-logo-icon';
import { home } from '@/routes';
import type { AuthLayoutProps } from '@/types';

export default function AuthSimpleLayout({
    children,
    title,
    description,
}: AuthLayoutProps) {
    return (
        <div className="flex min-h-svh flex-col items-center justify-center bg-background px-4 py-10 sm:px-6">
            <div className="w-full max-w-[25rem]">
                <div className="mb-8 flex flex-col items-center gap-5 text-center">
                    <Link
                        href={home()}
                        className="flex items-center gap-2.5 rounded-lg"
                    >
                        <AppLogoIcon className="size-10 rounded-lg" alt="" />
                        <span className="text-xl font-bold tracking-tight">
                            Mozia
                        </span>
                        <span className="sr-only">Mozia Core home</span>
                    </Link>

                    <div className="space-y-1.5">
                        <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                            {title}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            {description}
                        </p>
                    </div>
                </div>
                <div className="rounded-2xl border bg-card p-6 sm:p-8">
                    {children}
                </div>
            </div>
        </div>
    );
}
