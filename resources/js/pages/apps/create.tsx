import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Check, Copy, Loader2, Lock } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { toast } from 'sonner';
import AppLayout from '@/layouts/app-layout';
import { appKeysApi, appsApi, collectionsApi } from '@/services/api';
import type { BreadcrumbItem, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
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
    { title: 'Create app', href: '/apps/create' },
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

    // The browser SDK takes a public key. The key returned on creation is a
    // server key, so it is never written into this client snippet.
    function sdkSnippet(appId: number) {
        const serverUrl =
            typeof window !== 'undefined'
                ? window.location.origin
                : 'https://your-server.com';

        return `import { Mozia } from '@mozia/js';

const mozia = new Mozia({
  serverURL: '${serverUrl}',
  appKey: 'YOUR_PUBLIC_CLIENT_KEY',
});

// Query records
const { data } = await mozia.records.query(${appId}, collectionId, { limit: 10 });`;
    }

    function copySnippet() {
        if (!result) return;
        void navigator.clipboard.writeText(sdkSnippet(result.app.id) + '\n');
        setCopied(true);
        toast.success('Copied to clipboard');
        setTimeout(() => setCopied(false), 2000);
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Create app" />
            <div className="mx-auto flex w-full max-w-2xl flex-col gap-6 p-4 sm:p-6 lg:p-8">
                {step === 'form' && (
                    <>
                        <div className="flex items-start gap-3">
                            <Button variant="ghost" size="icon" asChild>
                                <Link href="/apps" aria-label="Back to apps">
                                    <ArrowLeft className="size-4" />
                                </Link>
                            </Button>
                            <div>
                                <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                                    Create app
                                </h1>
                                <p className="mt-1 text-muted-foreground">
                                    Name your app and choose where its schema
                                    starts.
                                </p>
                            </div>
                        </div>

                        <form onSubmit={handleSubmit} className="space-y-6">
                            <Card>
                                <CardHeader>
                                    <CardTitle>App details</CardTitle>
                                    <CardDescription>
                                        You can change both later in Settings.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent className="space-y-5">
                                    <div className="space-y-2">
                                        <Label htmlFor="name">App name</Label>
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
                                            Description{' '}
                                            <span className="font-normal text-muted-foreground">
                                                (optional)
                                            </span>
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
                                    <CardTitle id="template-label">
                                        Template
                                    </CardTitle>
                                    <CardDescription>
                                        Start blank or with ready-made
                                        collections.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <div
                                        role="group"
                                        aria-labelledby="template-label"
                                        className="grid gap-3 sm:grid-cols-2"
                                    >
                                        {templates.map((t) => {
                                            const selected =
                                                templateId === t.id;

                                            return (
                                                <button
                                                    key={t.id}
                                                    type="button"
                                                    aria-pressed={selected}
                                                    onClick={() =>
                                                        setTemplateId(t.id)
                                                    }
                                                    className={`relative flex flex-col items-start gap-1 rounded-xl border p-4 text-left transition-colors duration-150 ease-out ${
                                                        selected
                                                            ? 'border-primary bg-accent ring-1 ring-primary'
                                                            : 'border-border bg-card hover:border-input hover:bg-accent/60'
                                                    }`}
                                                >
                                                    {selected && (
                                                        <Check
                                                            className="absolute top-3 right-3 size-4 text-link"
                                                            aria-hidden
                                                        />
                                                    )}
                                                    <span className="pr-6 font-semibold">
                                                        {t.name}
                                                    </span>
                                                    <span className="text-sm text-muted-foreground">
                                                        {t.description}
                                                    </span>
                                                    {t.collections.length >
                                                        0 && (
                                                        <span className="mt-1 font-mono text-xs text-muted-foreground">
                                                            {t.collections.join(
                                                                ', ',
                                                            )}
                                                        </span>
                                                    )}
                                                </button>
                                            );
                                        })}
                                    </div>
                                </CardContent>
                            </Card>

                            {error && (
                                <p
                                    role="alert"
                                    className="text-sm font-medium text-destructive"
                                >
                                    {error}
                                </p>
                            )}

                            <div className="flex flex-wrap gap-3">
                                <Button
                                    type="submit"
                                    size="lg"
                                    disabled={!name.trim()}
                                >
                                    Create app
                                </Button>
                                <Button variant="outline" size="lg" asChild>
                                    <Link href="/apps">Cancel</Link>
                                </Button>
                            </div>
                        </form>
                    </>
                )}

                {step === 'creating' && (
                    <div
                        role="status"
                        className="flex flex-col items-center justify-center rounded-xl border bg-card py-14"
                    >
                        <Loader2 className="size-10 animate-spin text-link" />
                        <p className="mt-4 text-muted-foreground">
                            Creating the app, its collections and a server key…
                        </p>
                    </div>
                )}

                {step === 'success' && result && (
                    <>
                        <div className="flex items-start gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-full bg-success-soft">
                                <Check className="size-5 text-success" />
                            </div>
                            <div>
                                <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                                    App created
                                </h1>
                                <p className="mt-1 text-muted-foreground">
                                    {result.app.name} is ready. Save the server
                                    key below before you leave this page.
                                </p>
                            </div>
                        </div>

                        <Card>
                            <CardHeader>
                                <CardTitle className="flex flex-wrap items-center gap-2">
                                    Server key
                                    <Badge variant="warning">
                                        <Lock aria-hidden />
                                        Secret
                                    </Badge>
                                </CardTitle>
                                <CardDescription>
                                    A REST API key for your servers. It is shown
                                    once: store it securely. Never put it in a
                                    browser or mobile app.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className="flex items-center gap-2">
                                    <code className="min-w-0 flex-1 overflow-x-auto rounded-md border bg-muted px-3 py-2 font-mono text-sm whitespace-nowrap">
                                        {result.rawKey}
                                    </code>
                                    <Button
                                        variant="outline"
                                        size="icon"
                                        aria-label="Copy server key"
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
                                    Browser and mobile apps use a public key:
                                    create a Client key or JavaScript key in
                                    Settings → Security &amp; Keys and put it in
                                    place of{' '}
                                    <code className="font-mono text-[0.8125rem] text-foreground">
                                        YOUR_PUBLIC_CLIENT_KEY
                                    </code>
                                    . The server key above must never ship in a
                                    client.
                                </CardDescription>
                            </CardHeader>
                            <CardContent>
                                <div className="relative">
                                    <pre className="overflow-x-auto rounded-xl bg-code p-4 pr-14 font-mono text-[0.8125rem] leading-relaxed text-code-foreground">
                                        <code>{sdkSnippet(result.app.id)}</code>
                                    </pre>
                                    <Button
                                        variant="ghost"
                                        size="icon"
                                        aria-label="Copy SDK snippet"
                                        className="absolute top-2 right-2 text-code-foreground hover:bg-white/10 hover:text-code-foreground"
                                        onClick={copySnippet}
                                    >
                                        {copied ? (
                                            <Check className="size-4" />
                                        ) : (
                                            <Copy className="size-4" />
                                        )}
                                    </Button>
                                </div>
                            </CardContent>
                        </Card>

                        <div className="flex flex-wrap gap-3">
                            <Button asChild size="lg">
                                <Link href={`/apps/${result.app.id}`}>
                                    Open app
                                </Link>
                            </Button>
                            <Button variant="outline" size="lg" asChild>
                                <Link href={`/apps/${result.app.id}/settings`}>
                                    Open settings
                                </Link>
                            </Button>
                            <Button variant="ghost" size="lg" asChild>
                                <Link href="/apps">Back to apps</Link>
                            </Button>
                        </div>
                    </>
                )}
            </div>
        </AppLayout>
    );
}
