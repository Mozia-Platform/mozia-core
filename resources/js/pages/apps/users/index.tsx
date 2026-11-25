import { Head } from '@inertiajs/react';
import { CheckCircle2, LogOut, Users } from 'lucide-react';
import { useState } from 'react';
import AlertError from '@/components/alert-error';
import AppLayout from '@/layouts/app-layout';
import { ApiError, appUsersApi } from '@/services/api';
import type { AppUser, BreadcrumbItem, MoziaApp } from '@/types';
import { Alert, AlertTitle } from '@/ui/alert';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/ui/dialog';
import { EmptyState } from '@/ui/empty-state';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    appUsers: { data: AppUser[] };
    can: { revokeSessions: boolean };
};

function userLabel(user: AppUser): string {
    return user.name || user.email;
}

function signedOutMessage(user: AppUser, count: number): string {
    if (count === 0) {
        return `${userLabel(user)} had no sessions to end.`;
    }

    return `Signed ${userLabel(user)} out of ${count === 1 ? '1 session' : `${count} sessions`}.`;
}

export default function AppUsersPage({ app, appUsers, can }: Props) {
    const appData = app.data;
    const users = appUsers.data ?? [];
    const canRevokeSessions = can.revokeSessions;

    const [signOutTarget, setSignOutTarget] = useState<AppUser | null>(null);
    const [result, setResult] = useState<string | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'App Users', href: `/apps/${appData.id}/users` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - App users`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="App users"
                    description={`People who sign in to ${appData.name} through the SDKs or the REST API.`}
                />

                <div aria-live="polite">
                    {result && (
                        <Alert role="status">
                            <CheckCircle2 aria-hidden />
                            <AlertTitle className="line-clamp-none">
                                {result}
                            </AlertTitle>
                        </Alert>
                    )}
                </div>

                {users.length === 0 ? (
                    <EmptyState
                        icon={Users}
                        title="No app users yet"
                        description="App users appear here once they sign up from your app through an SDK or the REST API auth endpoints."
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/60">
                                    <th className="h-11 px-4 text-left font-semibold">
                                        ID
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Name
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Email
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Verified
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Registered
                                    </th>
                                    {canRevokeSessions && (
                                        <th className="px-4 py-3 text-right font-medium">
                                            <span className="sr-only">
                                                Actions
                                            </span>
                                        </th>
                                    )}
                                </tr>
                            </thead>
                            <tbody>
                                {users.map((user) => (
                                    <tr
                                        key={user.id}
                                        className="border-b transition-colors last:border-b-0 hover:bg-accent/70"
                                    >
                                        <td className="px-4 py-3 font-mono text-xs text-muted-foreground">
                                            {user.id}
                                        </td>
                                        <td className="px-4 py-3 font-medium">
                                            {user.name}
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {user.email}
                                        </td>
                                        <td className="px-4 py-3">
                                            {user.email_verified_at ? (
                                                <Badge variant="success">
                                                    <span
                                                        aria-hidden
                                                        className="size-1.5 rounded-full bg-current"
                                                    />
                                                    Verified
                                                </Badge>
                                            ) : (
                                                <Badge variant="neutral">
                                                    <span
                                                        aria-hidden
                                                        className="size-1.5 rounded-full bg-current"
                                                    />
                                                    Not verified
                                                </Badge>
                                            )}
                                        </td>
                                        <td className="px-4 py-3 text-xs text-muted-foreground">
                                            {new Date(
                                                user.created_at,
                                            ).toLocaleDateString()}
                                        </td>
                                        {canRevokeSessions && (
                                            <td className="px-4 py-3 text-right whitespace-nowrap">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    aria-label={`Sign ${userLabel(user)} out everywhere`}
                                                    onClick={() => {
                                                        setResult(null);
                                                        setSignOutTarget(user);
                                                    }}
                                                >
                                                    <LogOut
                                                        className="size-4"
                                                        aria-hidden
                                                    />
                                                    Sign out everywhere
                                                </Button>
                                            </td>
                                        )}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>

            {signOutTarget && (
                <SignOutEverywhereDialog
                    appId={appData.id}
                    appName={appData.name}
                    user={signOutTarget}
                    onClose={() => setSignOutTarget(null)}
                    onSignedOut={(count) => {
                        setResult(signedOutMessage(signOutTarget, count));
                        setSignOutTarget(null);
                    }}
                />
            )}
        </AppLayout>
    );
}

function SignOutEverywhereDialog({
    appId,
    appName,
    user,
    onClose,
    onSignedOut,
}: {
    appId: number;
    appName: string;
    user: AppUser;
    onClose: () => void;
    onSignedOut: (count: number) => void;
}) {
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function handleConfirm() {
        setSubmitting(true);
        setError(null);

        try {
            const res = await appUsersApi.revokeSessions(appId, user.id);
            onSignedOut(res.data.revoked_sessions);
        } catch (err) {
            setError(
                err instanceof ApiError
                    ? err.message || `Request failed (${err.status}).`
                    : "Couldn't reach the server. Check your connection and try again.",
            );
            setSubmitting(false);
        }
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !submitting) onClose();
            }}
        >
            <DialogContent>
                <DialogHeader>
                    <DialogTitle className="break-words">
                        Sign {userLabel(user)} out everywhere?
                    </DialogTitle>
                    <DialogDescription>
                        Ends every session this user has on {appName}, on all
                        devices.
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-4">
                    <p className="text-sm">
                        Their session tokens stop working immediately and their
                        realtime connections stop receiving events. Their
                        account is not disabled: they can sign in again with
                        their password.
                    </p>
                    {error && (
                        <AlertError
                            title="The user wasn't signed out."
                            errors={[error]}
                        />
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={submitting}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={submitting}
                            onClick={handleConfirm}
                        >
                            {submitting
                                ? 'Signing out…'
                                : 'Sign out everywhere'}
                        </Button>
                    </DialogFooter>
                </div>
            </DialogContent>
        </Dialog>
    );
}
