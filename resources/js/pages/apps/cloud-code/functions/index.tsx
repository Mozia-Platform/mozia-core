import { Head, router } from '@inertiajs/react';
import { Cloud, Plus } from 'lucide-react';
import { useState } from 'react';
import { FunctionEditor } from '@/cloud/FunctionEditor';
import FeatureUnavailable from '@/components/feature-unavailable';
import { usePlatformFeatures } from '@/hooks/use-platform-features';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, CloudFunction, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';

type Props = {
    app: { data: MoziaApp };
    functions: CloudFunction[];
};

export default function CloudFunctionsPage({ app, functions }: Props) {
    const appData = app.data;
    const features = usePlatformFeatures();
    const [isEditorOpen, setIsEditorOpen] = useState(false);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Cloud functions',
            href: `/apps/${appData.id}/cloud-code/functions`,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Cloud functions`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Cloud functions"
                    description="Server-side logic executed on demand"
                    actions={
                        features.cloudCode ? (
                            <Button onClick={() => setIsEditorOpen(true)}>
                                <Plus className="size-4" />
                                New function
                            </Button>
                        ) : undefined
                    }
                />

                {!features.cloudCode && (
                    <FeatureUnavailable title="Cloud Code is not available">
                        Mozia Core 1.0 cannot run cloud functions. Existing
                        functions are kept and listed here; new ones cannot be
                        created or invoked (503 CLOUD_CODE_DISABLED).
                    </FeatureUnavailable>
                )}

                {functions.length === 0 ? (
                    <EmptyState
                        icon={Cloud}
                        title="No cloud functions"
                        description={
                            features.cloudCode
                                ? 'Create your first cloud function to run server-side logic.'
                                : 'This server does not run Cloud Code, so there is nothing to create here.'
                        }
                        action={
                            features.cloudCode ? (
                                <Button onClick={() => setIsEditorOpen(true)}>
                                    <Plus className="size-4" />
                                    Create function
                                </Button>
                            ) : undefined
                        }
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/50">
                                    <th className="px-4 py-3 text-left font-medium">
                                        Name
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Runtime
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Status
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Timeout
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Memory
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Updated
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {functions.map((fn) => (
                                    <tr
                                        key={fn.id}
                                        className="border-b transition-colors hover:bg-accent/70"
                                    >
                                        <td className="px-4 py-3 font-mono font-medium">
                                            {fn.name}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge variant="outline">
                                                {fn.runtime}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge
                                                variant={
                                                    fn.active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {fn.active
                                                    ? 'Active'
                                                    : 'Inactive'}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {fn.timeout}s
                                        </td>
                                        <td className="px-4 py-3 text-muted-foreground">
                                            {fn.memory_limit}MB
                                        </td>
                                        <td className="px-4 py-3 text-xs text-muted-foreground">
                                            {new Date(
                                                fn.updated_at,
                                            ).toLocaleDateString()}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}

                <Modal
                    open={isEditorOpen}
                    onOpenChange={setIsEditorOpen}
                    title="Create Cloud Function"
                    description="Write PHP code that executes on the server."
                    className="max-w-2xl"
                >
                    <FunctionEditor
                        appId={appData.id}
                        onSaved={() => {
                            setIsEditorOpen(false);
                            router.reload();
                        }}
                    />
                </Modal>
            </div>
        </AppLayout>
    );
}
