import { Head, router } from '@inertiajs/react';
import { Loader2, Plus, Webhook } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import AppLayout from '@/layouts/app-layout';
import { ApiError, webhooksApi } from '@/services/api';
import type {
    BreadcrumbItem,
    MoziaApp,
    WebhookCan,
    WebhookCollectionOption,
    WebhookSubscription,
} from '@/types';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';
import { SecretModal } from '@/webhooks/SecretModal';
import { SubscriptionCard } from '@/webhooks/SubscriptionCard';
import { SubscriptionForm } from '@/webhooks/SubscriptionForm';

type Props = {
    app: { data: MoziaApp };
    subscriptions: WebhookSubscription[];
    collections: WebhookCollectionOption[];
    eventTypes: string[];
    webhooksAvailable: boolean;
    can: WebhookCan;
};

export default function WebhooksPage({
    app,
    subscriptions,
    collections,
    eventTypes,
    webhooksAvailable,
    can,
}: Props) {
    const appData = app.data;

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<WebhookSubscription | null>(null);
    const [secret, setSecret] = useState<string | null>(null);
    const [secretVersion, setSecretVersion] = useState<number | undefined>();
    const [deleting, setDeleting] = useState<WebhookSubscription | null>(null);
    const [deleteBusy, setDeleteBusy] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Webhooks', href: `/apps/${appData.id}/webhooks` },
    ];

    function refresh() {
        router.reload({ only: ['subscriptions'] });
    }

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(sub: WebhookSubscription) {
        setEditing(sub);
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
            await webhooksApi.remove(appData.id, deleting.id);
            toast.success('Webhook deleted.');
            setDeleting(null);
            refresh();
        } catch (e) {
            toast.error(
                e instanceof ApiError
                    ? e.message
                    : 'Could not delete the webhook.',
            );
        } finally {
            setDeleteBusy(false);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Webhooks`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <SectionHeader
                        title="Webhooks"
                        description="Receive signed HTTP callbacks when records change. Every delivery is HMAC-signed with your secret."
                    />
                    {can.manage && (
                        <Button onClick={openCreate}>
                            <Plus className="size-4" />
                            New webhook
                        </Button>
                    )}
                </div>

                {!webhooksAvailable && (
                    <div className="rounded-lg border border-warning/40 bg-warning-soft/40 p-4 text-sm text-muted-foreground">
                        Webhooks are turned off for this deployment. Existing
                        subscriptions are shown but no deliveries are
                        dispatched.
                    </div>
                )}

                {subscriptions.length === 0 ? (
                    <EmptyState
                        icon={Webhook}
                        title="No webhooks yet"
                        description={
                            can.manage
                                ? 'Create a webhook to be notified at your own HTTPS endpoint when records are created, updated or deleted. You verify each delivery with the signing secret shown once at creation.'
                                : 'No webhook subscriptions have been configured for this app.'
                        }
                        action={
                            can.manage ? (
                                <Button onClick={openCreate}>
                                    <Plus className="size-4" />
                                    New webhook
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="flex flex-col gap-3">
                        {subscriptions.map((sub) => (
                            <SubscriptionCard
                                key={sub.id}
                                appId={appData.id}
                                subscription={sub}
                                canManage={can.manage}
                                onEdit={() => openEdit(sub)}
                                onChanged={refresh}
                                onRotated={revealSecret}
                                onDelete={() => setDeleting(sub)}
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
                    <code className="font-mono">Mozia-Webhook-Signature</code>{' '}
                    header. Reject requests whose{' '}
                    <code className="font-mono">Mozia-Webhook-Timestamp</code>{' '}
                    is outside your replay window, and de-duplicate on{' '}
                    <code className="font-mono">Mozia-Webhook-Event-Id</code>.
                </p>
            </div>

            {can.manage && formOpen && (
                <SubscriptionForm
                    appId={appData.id}
                    open={formOpen}
                    onClose={() => setFormOpen(false)}
                    subscription={editing}
                    collections={collections}
                    eventTypes={eventTypes}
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
                title="Delete webhook?"
                description="Deliveries will stop immediately. This cannot be undone."
            >
                <div className="flex flex-col gap-4">
                    <p className="text-sm text-muted-foreground">
                        {deleting?.name || deleting?.url}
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
