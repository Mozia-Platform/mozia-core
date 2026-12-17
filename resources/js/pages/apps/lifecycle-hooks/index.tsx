import { Head, router } from '@inertiajs/react';
import { Loader2, Plus, Webhook } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AppLayout from '@/layouts/app-layout';
import { HookCard } from '@/lifecycle-hooks/HookCard';
import { HookForm } from '@/lifecycle-hooks/HookForm';
import { SecretModal } from '@/lifecycle-hooks/SecretModal';
import { ApiError, lifecycleHooksApi } from '@/services/api';
import type {
    BreadcrumbItem,
    LifecycleHook,
    LifecycleHookCan,
    MoziaApp,
    WebhookCollectionOption,
} from '@/types';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    hooks: LifecycleHook[];
    collections: WebhookCollectionOption[];
    events: string[];
    lifecycleHooksAvailable: boolean;
    can: LifecycleHookCan;
};

export default function LifecycleHooksPage({
    app,
    hooks,
    collections,
    events,
    lifecycleHooksAvailable,
    can,
}: Props) {
    const appData = app.data;

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<LifecycleHook | null>(null);
    const [secret, setSecret] = useState<string | null>(null);
    const [secretVersion, setSecretVersion] = useState<number | undefined>();
    const [deleting, setDeleting] = useState<LifecycleHook | null>(null);
    const [deleteBusy, setDeleteBusy] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Lifecycle hooks',
            href: `/apps/${appData.id}/lifecycle-hooks`,
        },
    ];

    function refresh() {
        router.reload({ only: ['hooks'] });
    }

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(hook: LifecycleHook) {
        setEditing(hook);
        setFormOpen(true);
    }

    function revealSecret(value: string, version: number) {
        setSecret(value);
        setSecretVersion(version);
    }

    async function confirmDelete() {
        if (!deleting) {
            return;
        }
        setDeleteBusy(true);
        try {
            await lifecycleHooksApi.remove(appData.id, deleting.id);
            toast.success('Lifecycle hook deleted.');
            setDeleting(null);
            refresh();
        } catch (e) {
            toast.error(
                e instanceof ApiError
                    ? e.message
                    : 'Could not delete the lifecycle hook.',
            );
        } finally {
            setDeleteBusy(false);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Lifecycle hooks`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <SectionHeader
                        title="Lifecycle hooks"
                        description="Run signed HTTP hooks on record lifecycle events. Before events may transform or reject a write; after events observe it. Every request is HMAC-signed with your secret."
                    />
                    {can.manage && (
                        <Button onClick={openCreate}>
                            <Plus className="size-4" />
                            New hook
                        </Button>
                    )}
                </div>

                {!lifecycleHooksAvailable && (
                    <div className="rounded-lg border border-warning/40 bg-warning-soft/40 p-4 text-sm text-muted-foreground">
                        Lifecycle hooks are turned off for this deployment.
                        Existing hooks are shown but none are invoked.
                    </div>
                )}

                {hooks.length === 0 ? (
                    <EmptyState
                        icon={Webhook}
                        title="No lifecycle hooks yet"
                        description={
                            can.manage
                                ? 'Create a hook to call your own HTTPS endpoint when records are created, updated or deleted. A before hook can transform or reject the write; an after hook runs once it commits. You verify each request with the signing secret shown once at creation.'
                                : 'No lifecycle hooks have been configured for this app.'
                        }
                        action={
                            can.manage ? (
                                <Button onClick={openCreate}>
                                    <Plus className="size-4" />
                                    New hook
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="flex flex-col gap-3">
                        {hooks.map((hook) => (
                            <HookCard
                                key={hook.id}
                                appId={appData.id}
                                hook={hook}
                                canManage={can.manage}
                                onEdit={() => openEdit(hook)}
                                onChanged={refresh}
                                onRotated={revealSecret}
                                onDelete={() => setDeleting(hook)}
                            />
                        ))}
                    </div>
                )}

                <p className="text-xs text-muted-foreground">
                    Verify each request by recomputing{' '}
                    <code className="font-mono">
                        HMAC-SHA256(timestamp + "." + body)
                    </code>{' '}
                    and comparing it to the{' '}
                    <code className="font-mono">Mozia-Hook-Signature</code>{' '}
                    header. Reject requests whose{' '}
                    <code className="font-mono">Mozia-Hook-Timestamp</code> is
                    outside your replay window, and de-duplicate on{' '}
                    <code className="font-mono">Mozia-Hook-Id</code>.
                </p>
            </div>

            {can.manage && formOpen && (
                <HookForm
                    appId={appData.id}
                    open={formOpen}
                    onClose={() => setFormOpen(false)}
                    hook={editing}
                    collections={collections}
                    events={events}
                    onCreated={revealSecret}
                    onSaved={refresh}
                />
            )}

            <SecretModal
                open={secret !== null}
                onClose={() => {
                    setSecret(null);
                    setSecretVersion(undefined);
                    refresh();
                }}
                secret={secret}
                secretVersion={secretVersion}
            />

            <Modal
                open={deleting !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setDeleting(null);
                    }
                }}
                title="Delete lifecycle hook?"
                description="The hook stops running immediately. This cannot be undone."
            >
                <div className="flex flex-col gap-4">
                    <p className="text-sm text-muted-foreground">
                        {deleting?.description || deleting?.url}
                    </p>
                    <div className="flex justify-end gap-2">
                        <Button
                            variant="outline"
                            onClick={() => setDeleting(null)}
                            disabled={deleteBusy}
                        >
                            Cancel
                        </Button>
                        <Button
                            variant="destructive"
                            onClick={confirmDelete}
                            disabled={deleteBusy}
                        >
                            {deleteBusy && (
                                <Loader2 className="size-4 animate-spin" />
                            )}
                            Delete
                        </Button>
                    </div>
                </div>
            </Modal>
        </AppLayout>
    );
}
