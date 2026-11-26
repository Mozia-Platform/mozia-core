import { Head, Link, usePage } from '@inertiajs/react';
import { ArrowRight } from 'lucide-react';
import AppLogoIcon from '@/components/app-logo-icon';
import { dashboard, login, register } from '@/routes';
import { Button } from '@/ui/button';

/**
 * The entry screen of a self-hosted Mozia Core server. It says what this server
 * is and offers the way in; it is not a marketing page.
 */
export default function Welcome({
    canRegister = true,
}: {
    canRegister?: boolean;
}) {
    const { auth } = usePage().props;

    return (
        <>
            <Head title="Welcome" />
            <div className="flex min-h-svh flex-col bg-background text-foreground">
                <header className="mx-auto flex w-full max-w-6xl items-center justify-between gap-4 px-4 py-4 sm:px-6 lg:px-8">
                    <div className="flex items-center gap-2.5">
                        <AppLogoIcon className="size-8 rounded-md" alt="" />
                        <span className="text-lg font-bold tracking-tight">
                            Mozia
                        </span>
                    </div>
                    <nav
                        aria-label="Account"
                        className="flex items-center gap-1 sm:gap-2"
                    >
                        {auth.user ? (
                            <Button
                                asChild
                                variant="outline"
                                className="max-sm:h-11"
                            >
                                <Link href={dashboard()}>Open dashboard</Link>
                            </Button>
                        ) : (
                            <>
                                <Button
                                    asChild
                                    variant="ghost"
                                    className="max-sm:h-11"
                                >
                                    <Link href={login()}>Log in</Link>
                                </Button>
                                {canRegister && (
                                    <Button
                                        asChild
                                        variant="outline"
                                        className="max-sm:h-11"
                                    >
                                        <Link href={register()}>Register</Link>
                                    </Button>
                                )}
                            </>
                        )}
                    </nav>
                </header>

                <main className="mx-auto flex w-full max-w-6xl flex-1 items-center px-4 pt-6 pb-16 sm:px-6 lg:px-8">
                    <div className="grid w-full items-center gap-10 md:grid-cols-[minmax(0,1fr)_minmax(0,0.8fr)] md:gap-12">
                        <section>
                            <p className="mb-6 inline-flex w-fit items-center gap-2 rounded-md border bg-card px-2.5 py-1 text-[0.8125rem] font-medium text-muted-foreground">
                                <span
                                    aria-hidden
                                    className="size-1.5 rounded-full bg-primary"
                                />
                                Self-hosted Mozia Core
                            </p>
                            <h1 className="text-[2.5rem] leading-[1.06] font-extrabold tracking-[-0.03em] text-balance sm:text-5xl lg:text-[3.5rem]">
                                Your Backend. Your Database. Your Hosting.
                            </h1>
                            <p className="mt-5 max-w-[52ch] text-lg leading-relaxed text-muted-foreground">
                                This server runs Mozia Core, the open-source
                                backend you host yourself. Sign in to manage its
                                apps, data, users, files and keys.
                            </p>
                            <div className="mt-8 flex flex-wrap items-center gap-3">
                                <Button asChild size="lg" className="h-11">
                                    <Link
                                        href={auth.user ? dashboard() : login()}
                                    >
                                        {auth.user
                                            ? 'Open dashboard'
                                            : 'Log in'}
                                        <ArrowRight />
                                    </Link>
                                </Button>
                            </div>
                        </section>

                        {/* The brand's one graphic device: a single diagonal edge, cut at
                            the angle of the icon's own diagonal (about 33 degrees). */}
                        <div
                            aria-hidden
                            className="relative hidden h-96 overflow-hidden rounded-2xl bg-[#051a47] md:block"
                            style={{
                                clipPath:
                                    'polygon(15.5rem 0, 100% 0, 100% 100%, 0 100%)',
                            }}
                        >
                            <img
                                src="/brand/mozia-icon.svg"
                                alt=""
                                className="absolute right-[12%] bottom-[14%] w-[48%] max-w-[15rem]"
                            />
                        </div>
                    </div>
                </main>

                <footer className="mx-auto w-full max-w-6xl px-4 py-6 text-[0.8125rem] text-muted-foreground sm:px-6 lg:px-8">
                    Mozia Core is open source under the Apache-2.0 licence.
                </footer>
            </div>
        </>
    );
}
