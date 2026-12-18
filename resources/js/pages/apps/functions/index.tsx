import { Head, router } from '@inertiajs/react';
import { FunctionSquare, Loader2, Plus } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { FunctionCard } from '@/functions/FunctionCard';
import { FunctionForm } from '@/functions/FunctionForm';
import AppLayout from '@/layouts/app-layout';
import { ApiError, functionsRuntimeApi } from '@/services/api';
import type {
    BreadcrumbItem,
    FunctionCan,
    MoziaApp,
    MoziaFunction,
} from '@/types';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    functions: MoziaFunction[];
    functionsAvailable: boolean;
    can: FunctionCan;
};

export default function FunctionsPage({
    app,
    functions,
    functionsAvailable,
    can,
}: Props) {
    const appData = app.data;

    const [formOpen, setFormOpen] = useState(false);
    const [editing, setEditing] = useState<MoziaFunction | null>(null);
    const [deleting, setDeleting] = useState<MoziaFunction | null>(null);
    const [deleteBusy, setDeleteBusy] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Functions', href: `/apps/${appData.id}/functions` },
    ];

    function refresh() {
        router.reload({ only: ['functions'] });
    }

    function openCreate() {
        setEditing(null);
        setFormOpen(true);
    }

    function openEdit(func: MoziaFunction) {
        setEditing(func);
        setFormOpen(true);
    }

    async function confirmDelete() {
        if (!deleting) {
            return;
        }
        setDeleteBusy(true);
        try {
            await functionsRuntimeApi.remove(appData.id, deleting.id);
            toast.success('Function deleted.');
            setDeleting(null);
            refresh();
        } catch (e) {
            toast.error(
                e instanceof ApiError
                    ? e.message
                    : 'Could not delete the function.',
            );
        } finally {
            setDeleteBusy(false);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Functions`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <SectionHeader
                        title="Functions"
                        description="Run your JavaScript out-of-process in an isolated sandbox. Deploy immutable revisions, inject write-only secrets, and invoke on demand. The runtime refuses to execute unless a healthy, hostile-code-safe isolation provider is configured."
                    />
                    {can.manage && (
                        <Button onClick={openCreate}>
                            <Plus className="size-4" />
                            New function
                        </Button>
                    )}
                </div>

                {!functionsAvailable && (
                    <div className="rounded-lg border border-warning/40 bg-warning-soft/40 p-4 text-sm text-muted-foreground">
                        The Functions Runtime is turned off for this deployment.
                        Existing functions are shown but none are invoked.
                    </div>
                )}

                {functions.length === 0 ? (
                    <EmptyState
                        icon={FunctionSquare}
                        title="No functions yet"
                        description={
                            can.manage
                                ? 'Create a function to run your own JavaScript in an isolated sandbox. Deploy a revision with the source, then activate and invoke it.'
                                : 'No functions have been configured for this app.'
                        }
                        action={
                            can.manage ? (
                                <Button onClick={openCreate}>
                                    <Plus className="size-4" />
                                    New function
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="flex flex-col gap-3">
                        {functions.map((func) => (
                            <FunctionCard
                                key={func.id}
                                appId={appData.id}
                                func={func}
                                canManage={can.manage}
                                canInvoke={can.invoke}
                                onEdit={() => openEdit(func)}
                                onChanged={refresh}
                                onDelete={() => setDeleting(func)}
                            />
                        ))}
                    </div>
                )}
            </div>

            {can.manage && formOpen && (
                <FunctionForm
                    appId={appData.id}
                    open={formOpen}
                    onClose={() => setFormOpen(false)}
                    func={editing}
                    onSaved={refresh}
                />
            )}

            <Modal
                open={deleting !== null}
                onOpenChange={(next) => {
                    if (!next) {
                        setDeleting(null);
                    }
                }}
                title="Delete function?"
                description="The function and its revisions, secrets and invocation history are removed. This cannot be undone."
            >
                <div className="flex flex-col gap-4">
                    <p className="font-mono text-sm text-muted-foreground">
                        {deleting?.name}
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
