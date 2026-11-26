import { useForm } from '@inertiajs/react';
import { Upload } from 'lucide-react';
import { type FormEvent, useRef } from 'react';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';

export function FileUpload({
    appId,
    onSuccess,
}: {
    appId: number;
    onSuccess?: () => void;
}) {
    const fileInputRef = useRef<HTMLInputElement>(null);
    const { data, setData, processing, errors, reset } = useForm<{
        file: File | null;
    }>({
        file: null,
    });

    function handleSubmit(e: FormEvent) {
        e.preventDefault();

        if (!data.file) {
            return;
        }

        const formData = new FormData();
        formData.append('file', data.file);

        // Use fetch for file uploads
        fetch(`/api/apps/${appId}/files`, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': getCsrfToken(),
            },
            credentials: 'same-origin',
            body: formData,
        })
            .then((res) => res.json())
            .then(() => {
                reset();
                if (fileInputRef.current) {
                    fileInputRef.current.value = '';
                }
                onSuccess?.();
            })
            .catch(console.error);
    }

    return (
        <form
            onSubmit={handleSubmit}
            className="flex flex-wrap items-center gap-3 rounded-xl border bg-card p-4"
        >
            <label htmlFor="file-upload-input" className="sr-only">
                File to upload
            </label>
            <Input
                id="file-upload-input"
                ref={fileInputRef}
                type="file"
                onChange={(e) => setData('file', e.target.files?.[0] ?? null)}
                className="max-w-xs"
            />
            <Button type="submit" disabled={processing || !data.file}>
                <Upload className="size-4" />
                Upload
            </Button>
            {errors.file && (
                <span
                    role="alert"
                    className="text-sm font-medium text-destructive"
                >
                    {errors.file}
                </span>
            )}
        </form>
    );
}

function getCsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}
