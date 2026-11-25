import { Head, router } from '@inertiajs/react';
import { Plus, Webhook } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { HookTable } from '@/cloud/HookTable';
import FeatureUnavailable from '@/components/feature-unavailable';
import { usePlatformFeatures } from '@/hooks/use-platform-features';
import AppLayout from '@/layouts/app-layout';
import { hooksApi } from '@/services/api';
import type { BreadcrumbItem, CloudHook, Collection, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { Label } from '@/ui/label';
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    hooks: CloudHook[];
    collections: { id: number; name: string }[];
    functions: { name: string }[];
};

const HOOK_EVENTS = ['beforeSave', 'afterSave', 'beforeDelete', 'afterDelete'];

export default function CloudHooksPage({
    app,
    hooks,
    collections,
    functions,
}: Props) {
    const appData = app.data;
    const features = usePlatformFeatures();
    const [isOpen, setIsOpen] = useState(false);
    const [collectionId, setCollectionId] = useState('');
    const [eventType, setEventType] = useState('');
    const [fnName, setFnName] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Cloud hooks',
            href: `/apps/${appData.id}/cloud-code/hooks`,
        },
    ];

    async function handleCreate(e: FormEvent) {
        e.preventDefault();
        setSaving(true);
        setError(null);
        try {
            await hooksApi.create(appData.id, {
                collection_id: Number(collectionId),
                event_type: eventType as CloudHook['event_type'],
                function_name: fnName,
            });
            setIsOpen(false);
            router.reload();
        } catch (err) {
            setError(
                err instanceof Error ? err.message : 'Failed to create hook',
            );
        } finally {
            setSaving(false);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Cloud hooks`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Cloud hooks"
                    description="Trigger functions on record lifecycle events"
                    actions={
                        features.cloudCode ? (
                            <Button onClick={() => setIsOpen(true)}>
                                <Plus className="size-4" />
                                Add hook
                            </Button>
                        ) : undefined
                    }
                />

                {!features.cloudCode && (
                    <FeatureUnavailable title="Cloud Code is not available">
                        <p>
                            Mozia Core 1.0 cannot run hooks, so new hooks cannot
                            be added or activated. An active hook makes its
                            collection refuse writes (503 CLOUD_CODE_DISABLED)
                            rather than skip its logic. Once that logic is no
                            longer needed, an operator can review and deactivate
                            such hooks with{' '}
                            <code>php artisan mozia:cloud-code-hooks</code>.
                        </p>
                    </FeatureUnavailable>
                )}

                {hooks.length === 0 ? (
                    <EmptyState
                        icon={Webhook}
                        title="No hooks configured"
                        description={
                            features.cloudCode
                                ? 'Add hooks to trigger cloud functions on collection events.'
                                : 'This server does not run Cloud Code, so hooks cannot be added here.'
                        }
                        action={
                            features.cloudCode ? (
                                <Button onClick={() => setIsOpen(true)}>
                                    <Plus className="size-4" />
                                    Add hook
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <HookTable
                        hooks={hooks}
                        collections={collections as unknown as Collection[]}
                    />
                )}

                <Modal
                    open={isOpen}
                    onOpenChange={setIsOpen}
                    title="Add cloud hook"
                    description="Link a cloud function to a collection event."
                >
                    <form onSubmit={handleCreate} className="space-y-4">
                        <div className="space-y-2">
                            <Label>Collection</Label>
                            <select
                                value={collectionId}
                                onChange={(e) =>
                                    setCollectionId(e.target.value)
                                }
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                required
                            >
                                <option value="">Select collection…</option>
                                {collections.map((c) => (
                                    <option key={c.id} value={c.id}>
                                        {c.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-2">
                            <Label>Event Type</Label>
                            <select
                                value={eventType}
                                onChange={(e) => setEventType(e.target.value)}
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                required
                            >
                                <option value="">Select event…</option>
                                {HOOK_EVENTS.map((ev) => (
                                    <option key={ev} value={ev}>
                                        {ev}
                                    </option>
                                ))}
                            </select>
                        </div>
                        <div className="space-y-2">
                            <Label>Function</Label>
                            <select
                                value={fnName}
                                onChange={(e) => setFnName(e.target.value)}
                                className="w-full rounded-md border border-input bg-background px-3 py-2 text-sm"
                                required
                            >
                                <option value="">Select function…</option>
                                {functions.map((f) => (
                                    <option key={f.name} value={f.name}>
                                        {f.name}
                                    </option>
                                ))}
                            </select>
                        </div>
                        {error && (
                            <p className="text-sm text-destructive">{error}</p>
                        )}
                        <Button
                            type="submit"
                            disabled={saving}
                            className="w-full"
                        >
                            {saving ? 'Creating…' : 'Create Hook'}
                        </Button>
                    </form>
                </Modal>
            </div>
        </AppLayout>
    );
}
