import { Head, router } from '@inertiajs/react';
import { Download, FileText, Trash2 } from 'lucide-react';
import { FileUpload } from '@/components/mozia/file-upload';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp, MoziaFile } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { EmptyState } from '@/ui/empty-state';
import { SectionHeader } from '@/ui/section-header';

export default function FilesIndex({
    app,
    files,
}: {
    app: { data: MoziaApp };
    files: { data: MoziaFile[] };
}) {
    const appData = app.data;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Files', href: `/apps/${appData.id}/files` },
    ];

    function formatSize(bytes: number): string {
        if (bytes < 1024) {
            return `${bytes} B`;
        }

        if (bytes < 1048576) {
            return `${(bytes / 1024).toFixed(1)} KB`;
        }

        return `${(bytes / 1048576).toFixed(1)} MB`;
    }

    function handleDelete(fileId: number) {
        if (!confirm('Delete this file? This cannot be undone.')) {
            return;
        }

        fetch(`/api/apps/${appData.id}/files/${fileId}`, {
            method: 'DELETE',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            credentials: 'same-origin',
        })
            .then(() => router.reload())
            .catch(console.error);
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Files`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title="Files"
                    description={`Files stored for ${appData.name}.`}
                />

                <FileUpload
                    appId={appData.id}
                    onSuccess={() => router.reload()}
                />

                {files.data.length === 0 ? (
                    <EmptyState
                        icon={FileText}
                        title="No files yet"
                        description="Upload a file above, or from your app through an SDK."
                    />
                ) : (
                    <div className="overflow-x-auto rounded-xl border bg-card">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/60">
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Filename
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Type
                                    </th>
                                    <th className="h-11 px-4 text-right font-semibold">
                                        Size
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Uploaded by
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        Date
                                    </th>
                                    <th className="h-11 px-4 text-left font-semibold">
                                        <span className="sr-only">Actions</span>
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {files.data.map((file) => (
                                    <tr
                                        key={file.id}
                                        className="border-b transition-colors last:border-b-0 hover:bg-accent/70"
                                    >
                                        <td className="px-4 py-3 font-medium">
                                            {file.filename}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge
                                                variant="neutral"
                                                className="font-mono font-medium"
                                            >
                                                {file.mime_type}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3 text-right whitespace-nowrap">
                                            {formatSize(file.size)}
                                        </td>
                                        <td className="px-4 py-3">
                                            {file.user?.name || '—'}
                                        </td>
                                        <td className="px-4 py-3 text-xs text-muted-foreground">
                                            {new Date(
                                                file.created_at,
                                            ).toLocaleDateString()}
                                        </td>
                                        <td className="flex justify-end gap-1 px-2 py-1.5">
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                asChild
                                            >
                                                <a
                                                    href={`/api/apps/${appData.id}/files/${file.id}`}
                                                    download
                                                    aria-label={`Download ${file.filename}`}
                                                    title="Download"
                                                >
                                                    <Download className="size-4" />
                                                </a>
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                                                aria-label={`Delete ${file.filename}`}
                                                title="Delete file"
                                                onClick={() =>
                                                    handleDelete(file.id)
                                                }
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

function getCsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}
