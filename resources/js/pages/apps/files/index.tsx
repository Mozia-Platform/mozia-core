import { Head, router } from '@inertiajs/react';
import { Download, FileText, Trash2 } from 'lucide-react';
import { FileUpload } from '@/components/mozia/file-upload';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem, MoziaApp, MoziaFile } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';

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
        if (!confirm('Are you sure you want to delete this file?')) {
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
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <div className="flex items-center justify-between">
                    <div>
                        <h1 className="text-2xl font-bold">Files</h1>
                        <p className="text-muted-foreground">
                            Manage files for {appData.name}
                        </p>
                    </div>
                </div>

                <FileUpload
                    appId={appData.id}
                    onSuccess={() => router.reload()}
                />

                {files.data.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center rounded-lg border border-dashed p-12">
                        <FileText className="mb-4 size-12 text-muted-foreground" />
                        <h3 className="text-lg font-semibold">No files yet</h3>
                        <p className="text-muted-foreground">
                            Upload your first file using the form above.
                        </p>
                    </div>
                ) : (
                    <div className="overflow-x-auto rounded-lg border">
                        <table className="w-full text-sm">
                            <thead>
                                <tr className="border-b bg-muted/50">
                                    <th className="px-4 py-3 text-left font-medium">
                                        Filename
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Type
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Size
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Uploaded By
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Date
                                    </th>
                                    <th className="px-4 py-3 text-left font-medium">
                                        Actions
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {files.data.map((file) => (
                                    <tr
                                        key={file.id}
                                        className="border-b transition-colors hover:bg-muted/25"
                                    >
                                        <td className="px-4 py-3 font-medium">
                                            {file.filename}
                                        </td>
                                        <td className="px-4 py-3">
                                            <Badge variant="outline">
                                                {file.mime_type}
                                            </Badge>
                                        </td>
                                        <td className="px-4 py-3">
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
                                        <td className="flex gap-1 px-4 py-3">
                                            <a
                                                href={`/api/apps/${appData.id}/files/${file.id}`}
                                                download
                                            >
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                >
                                                    <Download className="size-4" />
                                                </Button>
                                            </a>
                                            <Button
                                                variant="ghost"
                                                size="icon"
                                                onClick={() =>
                                                    handleDelete(file.id)
                                                }
                                            >
                                                <Trash2 className="size-4 text-destructive" />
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
