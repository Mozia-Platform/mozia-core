import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Check, Copy, Loader2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { toast } from 'sonner';
import AppLayout from '@/layouts/app-layout';
import { appKeysApi, appsApi, collectionsApi } from '@/services/api';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type Template = {
    id: string;
    name: string;
    description: string;
    collections: string[];
};

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Apps', href: '/apps' },
    { title: 'Create App', href: '/apps/create' },
];

export default function AppsCreate({ templates }: { templates: Template[] }) {
    const [step, setStep] = useState<'form' | 'creating' | 'success'>('form');
    const [name, setName] = useState('');
    const [description, setDescription] = useState('');
    const [templateId, setTemplateId] = useState<string>('blank');
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<{
        app: MoziaApp;
        rawKey: string;
        collections: string[];
    } | null>(null);
    const [copied, setCopied] = useState(false);

    const selectedTemplate =
        templates.find((t) => t.id === templateId) ?? templates[0];
    const collections = selectedTemplate.collections ?? [];

    async function handleSubmit(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setStep('creating');

        try {
            const appRes = await appsApi.create({ name, description });
            const app = (appRes as { data: MoziaApp }).data;

            for (const collName of collections) {
                await collectionsApi.create(app.id, { name: collName });
            }

            const keyRes = await appKeysApi.create(app.id, {
                key_type: 'rest_api_key',
            });
            const keyData = keyRes.data;

            setResult({
                app,
                rawKey: keyData.raw_key,
                collections,
            });
            setStep('success');
        } catch (err) {
            setError(
                err instanceof Error ? err.message : 'Something went wrong',
            );
            setStep('form');
        }
    }

    function copySnippet() {
        if (!result) return;
        const serverUrl =
            typeof window !== 'undefined'
                ? window.location.origin
                : 'https://your-server.com';
        const snippet = `import { Mozia } from '@mozia/js';

const mozia = new Mozia({
  serverURL: '${serverUrl}',
  appKey: '${result.rawKey}',
});

// Query records
const { data } = await mozia.records.query(${result.app.id}, collectionId, { limit: 10 });
`;
        void navigator.clipboard.writeText(snippet);
        setCopied(true);
        toast.success('Copied to clipboard');
        setTimeout(() => setCopied(false), 2000);
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Create App" />
            <div className="mx-auto flex max-w-2xl flex-col gap-6 p-6">
                {step === 'form' && (
                    <>
                        <div className="flex items-center gap-4">
                            <Button variant="ghost" size="icon" asChild>
                                <Link href="/apps">
                                    <ArrowLeft className="size-4" />
                                </Link>
                            </Button>
                            <div>
                                <h1 className="text-2xl font-bold">
                                    Create New App
                                </h1>
                                <p className="text-muted-foreground">
                                    Choose a template and configure your app
                                </p>
                            </div>
                        </div>

                        <form onSubmit={handleSubmit} className="space-y-6">
                            <Card>
                                <CardHeader>
                                    <CardTitle>App details</CardTitle>
                                    <CardDescription>
                                        Name and describe your application
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="space-y-4">
                                    <div className="space-y-2">
                                        <Label htmlFor="name">App Name</Label>
                                        <Input
                                            id="name"
                                            value={name}
                                            onChange={(e) =>
                                                setName(e.target.value)
                                            }
                                            placeholder="My Awesome App"
                                            required
                                        />
                                    </div>
                                    <div className="space-y-2">
                                        <Label htmlFor="description">
                                            Description (optional)
                                        </Label>
                                        <Input
                                            id="description"
                                            value={description}
                                            onChange={(e) =>
                                                setDescription(e.target.value)
                                            }
                                            placeholder="A brief description..."
                                        />
                                    </div>
                                </CardContent>
                            </Card>

                            <Card>
                                <CardHeader>
                                    <CardTitle>Template</CardTitle>
                                    <CardDescription>
                                        Start with a pre-configured schema or
                                        blank
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <div className="grid gap-3 sm:grid-cols-2">
                                        {templates.map((t) => (
                                            <button
                                                key={t.id}
                                                type="button"
                                                onClick={() =>
                                                    setTemplateId(t.id)
                                                }
                                                className={`flex flex-col items-start rounded-lg border p-4 text-left transition-colors ${
                                                    templateId === t.id
                                                        ? 'border-primary bg-primary/5'
                                                        : 'border-border hover:bg-muted/50'
                                                }`}
                                            >
                                                <span className="font-medium">
                                                    {t.name}
                                                </span>
                                                <span className="text-sm text-muted-foreground">
                                                    {t.description}
                                                </span>
                                                {t.collections.length > 0 && (
                                                    <span className="mt-1 text-xs text-muted-foreground">
                                                        Collections:{' '}
                                                        {t.collections.join(
                                                            ', ',
                                                        )}
                                                    </span>
                                                )}
                                            </button>
                                        ))}
                                    </div>
                                </CardContent>
                            </Card>

                            {error && (
                                <p className="text-sm text-destructive">
                                    {error}
                                </p>
                            )}

                            <div className="flex gap-3">
                                <Button type="submit" disabled={!name.trim()}>
                                    Create App
                                </Button>
                                <Button variant="outline" asChild>
                                    <Link href="/apps">Cancel</Link>
                                </Button>
                            </div>
                        </form>
                    </>
                )}

                {step === 'creating' && (
                    <Card>
                        <CardContent className="flex flex-col items-center justify-center py-12">
                            <Loader2 className="size-12 animate-spin text-primary" />
                            <p className="mt-4 text-muted-foreground">
                                Creating app, collections, and API key…
                            </p>
                        </CardContent>
                    </Card>
                )}

                {step === 'success' && result && (
                    <>
                        <div className="flex items-center gap-4">
                            <div className="flex size-12 items-center justify-center rounded-full bg-green-500/20">
                                <Check className="size-6 text-green-600 dark:text-green-400" />
                            </div>
                            <div>
                                <h1 className="text-2xl font-bold">
                                    App created successfully
                                </h1>
                                <p className="text-muted-foreground">
                                    {result.app.name} is ready. Copy your API
                                    key and SDK snippet below.
                                </p>
                            </div>
                        </div>

                        <Card>
                            <CardHeader>
                                <CardTitle>API Key</CardTitle>
                                <CardDescription>
                                    Store this securely. It will not be shown
                                    again.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className="flex items-center gap-2">
                                    <code className="flex-1 truncate rounded bg-muted px-3 py-2 font-mono text-sm">
                                        {result.rawKey}
                                    </code>
                                    <Button
                                        variant="outline"
                                        size="icon"
                                        onClick={() => {
                                            void navigator.clipboard.writeText(
                                                result.rawKey,
                                            );
                                            toast.success('Copied');
                                        }}
                                    >
                                        <Copy className="size-4" />
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>

                        <Card>
                            <CardHeader>
                                <CardTitle>SDK snippet</CardTitle>
                                <CardDescription>
                                    Add this to your project to get started
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <pre className="relative overflow-x-auto rounded-lg bg-muted p-4 font-mono text-sm">
                                    <code>{`import { Mozia } from '@mozia/js';

const mozia = new Mozia({
  serverURL: '${typeof window !== 'undefined' ? window.location.origin : 'https://your-server.com'}',
  appKey: '${result.rawKey}',
});

// Query records
const { data } = await mozia.records.query(${result.app.id}, collectionId, { limit: 10 });`}</code>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        className="absolute top-2 right-2"
                                        onClick={copySnippet}
                                    >
                                        {copied ? (
                                            <Check className="size-4" />
                                        ) : (
                                            <Copy className="size-4" />
                                        )}
                                    </Button>
                                </pre>
                            </CardContent>
                        </Card>

                        <div className="flex gap-3">
                            <Button asChild>
                                <Link href={`/apps/${result.app.id}`}>
                                    Open App
                                </Link>
                            </Button>
                            <Button variant="outline" asChild>
                                <Link href="/apps">Back to Apps</Link>
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
