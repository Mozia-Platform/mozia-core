import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, Check, Loader2, TriangleAlert } from 'lucide-react';
import { type FormEvent, useId, useRef, useState } from 'react';
import {
    CopyButton,
    OneTimeKeyPanel,
} from '@/components/mozia/one-time-key-panel';
import AppLayout from '@/layouts/app-layout';
import { appsApi, collectionsApi } from '@/services/api';
import type { AppKey, BreadcrumbItem, Collection, MoziaApp } from '@/types';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import { Checkbox } from '@/ui/checkbox';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type Template = {
    id: string;
    name: string;
    description: string;
    collections: string[];
};

/** A freshly issued key; `rawKey` is null once the user confirmed storing it. */
type IssuedKeyState = {
    key: AppKey;
    rawKey: string | null;
};

type CreateResult = {
    app: MoziaApp;
    clientKey: IssuedKeyState | null;
    serverKey: IssuedKeyState | null;
    collections: Collection[];
    collectionError: string | null;
};

const CLIENT_KEY_PLACEHOLDER = 'YOUR_CLIENT_KEY';

/**
 * A runnable @mozia/js 0.3.0 example. Only the public client key may appear
 * here; server, REST and master keys never belong in client code.
 */
function buildSnippet(
    appId: number,
    clientKey: string,
    collection: Collection | null,
): string {
    const serverUrl =
        typeof window !== 'undefined'
            ? window.location.origin
            : 'https://your-server.com';
    // Comments sit on their own line so every line fits the code block at
    // desktop and tablet widths; narrower screens scroll inside the block.
    const collectionLines = collection
        ? `// The "${collection.name}" collection.\nconst COLLECTION_ID = ${collection.id};`
        : "// Your collection's id, from the Collections page.\nconst COLLECTION_ID = 1;";

    return `import { Mozia } from '@mozia/js';

// Public client key: safe to ship in browser and mobile apps.
const mozia = new Mozia({
  serverURL: '${serverUrl}',
  appKey: '${clientKey}',
});

const APP_ID = ${appId};
${collectionLines}

const { data } = await mozia.auth.login(APP_ID, {
  email: 'user@example.com',
  password: 'their-password',
});
const client = mozia.withSession(data.session_token);

const { data: records } = await client.records.query(
  APP_ID,
  COLLECTION_ID,
  { limit: 10 },
);
`;
}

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
    const [withServerKey, setWithServerKey] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [result, setResult] = useState<CreateResult | null>(null);
    const snippetRef = useRef<HTMLElement>(null);
    const snippetLabelId = useId();

    const selectedTemplate =
        templates.find((t) => t.id === templateId) ?? templates[0];
    const collections = selectedTemplate.collections ?? [];

    async function handleSubmit(e: FormEvent) {
        e.preventDefault();
        setError(null);
        setStep('creating');

        let created: CreateResult;

        try {
            const appRes = await appsApi.create({
                name,
                description,
                with_server_key: withServerKey,
            });
            const { initial_keys: initialKeys = [], ...app } = appRes.data;
            const client = initialKeys.find((k) => !k.key.is_secret);
            const server = initialKeys.find((k) => k.key.is_secret);

            created = {
                app,
                clientKey: client
                    ? { key: client.key, rawKey: client.raw_key }
                    : null,
                serverKey: server
                    ? { key: server.key, rawKey: server.raw_key }
                    : null,
                collections: [],
                collectionError: null,
            };
        } catch (err) {
            setError(
                err instanceof Error ? err.message : 'Something went wrong',
            );
            setStep('form');

            return;
        }

        // The app and its keys exist now, and the key values are only in this
        // response. A failing template collection must not send the user back
        // to the form (and lose the keys), so it is reported on the success
        // screen instead.
        try {
            for (const collName of collections) {
                const collRes = await collectionsApi.create(created.app.id, {
                    name: collName,
                });
                created.collections.push(collRes.data);
            }
        } catch (err) {
            created.collectionError =
                err instanceof Error ? err.message : 'Something went wrong';
        }

        setResult(created);
        setStep('success');
    }

    function dismissKey(which: 'clientKey' | 'serverKey') {
        setResult((prev) => {
            const entry = prev?.[which];

            return prev && entry
                ? { ...prev, [which]: { ...entry, rawKey: null } }
                : prev;
        });
    }

    function selectSnippet() {
        const node = snippetRef.current;
        const selection = window.getSelection();

        if (!node || !selection) {
            return;
        }

        const range = document.createRange();
        range.selectNodeContents(node);
        selection.removeAllRanges();
        selection.addRange(range);
    }

    const snippet = result
        ? buildSnippet(
              result.app.id,
              result.clientKey?.rawKey ?? CLIENT_KEY_PLACEHOLDER,
              result.collections[0] ?? null,
          )
        : '';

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
                                    <CardTitle>Keys</CardTitle>
                                    <CardDescription>
                                        Every app gets a public client key for
                                        browser and mobile apps.
                                    </CardDescription>
                                </CardHeader>
                                <CardContent>
                                    <div className="flex items-start gap-3">
                                        <Checkbox
                                            id="with-server-key"
                                            checked={withServerKey}
                                            onCheckedChange={(checked) =>
                                                setWithServerKey(
                                                    checked === true,
                                                )
                                            }
                                            aria-describedby="with-server-key-hint"
                                            className="mt-0.5"
                                        />
                                        <div className="space-y-1">
                                            <Label htmlFor="with-server-key">
                                                Also create a server key
                                                (secret, for your backend only)
                                            </Label>
                                            <p
                                                id="with-server-key-hint"
                                                className="text-sm text-muted-foreground"
                                            >
                                                You can create server keys later
                                                in Settings → Security &amp;
                                                Keys.
                                            </p>
                                        </div>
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
                            Creating the app, its keys and collections…
                        </p>
                    </div>
                )}

                {step === 'success' && result && (
                    <>
                        <div className="flex items-start gap-4">
                            <div className="flex size-11 shrink-0 items-center justify-center rounded-full bg-success-soft">
                                <Check
                                    className="size-5 text-success"
                                    aria-hidden
                                />
                            </div>
                            <div className="min-w-0">
                                <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                                    App created
                                </h1>
                                <p className="mt-1 break-words text-muted-foreground">
                                    {result.app.name} is ready. Store its keys
                                    below: each value is shown only once.
                                </p>
                            </div>
                        </div>

                        {result.collectionError && (
                            <div
                                role="alert"
                                className="flex gap-2 rounded-xl bg-warning-soft p-4 text-sm"
                            >
                                <TriangleAlert
                                    className="mt-0.5 size-4 shrink-0 text-warning"
                                    aria-hidden
                                />
                                <p>
                                    Some template collections couldn&apos;t be
                                    created ({result.collectionError}). Your app
                                    and keys are fine; add the missing
                                    collections from the Collections page.
                                </p>
                            </div>
                        )}

                        {result.clientKey &&
                            (result.clientKey.rawKey ? (
                                <OneTimeKeyPanel
                                    appKey={result.clientKey.key}
                                    rawKey={result.clientKey.rawKey}
                                    title="Default client key"
                                    onDismiss={() => dismissKey('clientKey')}
                                />
                            ) : (
                                <StoredKeyNote label="Default client key" />
                            ))}

                        {result.serverKey &&
                            (result.serverKey.rawKey ? (
                                <OneTimeKeyPanel
                                    appKey={result.serverKey.key}
                                    rawKey={result.serverKey.rawKey}
                                    title="Server key"
                                    onDismiss={() => dismissKey('serverKey')}
                                />
                            ) : (
                                <StoredKeyNote label="Server key" />
                            ))}

                        <Card className="min-w-0">
                            <CardHeader>
                                <CardTitle id={snippetLabelId}>
                                    SDK example
                                </CardTitle>
                                <CardDescription>
                                    Sign a user in and query records with{' '}
                                    <code className="font-mono text-[0.8125rem] text-foreground">
                                        @mozia/js
                                    </code>
                                    . It uses the public client key only: never
                                    put a server key in client code.
                                </CardDescription>
                            </CardHeader>
                            <CardContent className="min-w-0 space-y-3">
                                <pre
                                    aria-labelledby={snippetLabelId}
                                    tabIndex={0}
                                    className="max-w-full overflow-x-auto rounded-xl bg-code p-4 font-mono text-[0.8125rem] leading-relaxed text-code-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-offset-2 focus-visible:ring-offset-background focus-visible:outline-none"
                                >
                                    <code ref={snippetRef}>{snippet}</code>
                                </pre>
                                {!result.clientKey?.rawKey && (
                                    <p className="text-xs text-muted-foreground">
                                        Replace{' '}
                                        <code className="font-mono text-foreground">
                                            {CLIENT_KEY_PLACEHOLDER}
                                        </code>{' '}
                                        with the client key you stored.
                                    </p>
                                )}
                                <CopyButton
                                    value={snippet}
                                    label="Copy example"
                                    onFailure={selectSnippet}
                                />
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

function StoredKeyNote({ label }: { label: string }) {
    return (
        <p className="flex items-center gap-2 rounded-xl border bg-card p-4 text-sm text-muted-foreground">
            <Check className="size-4 shrink-0 text-success" aria-hidden />
            {label} stored. Its value is no longer shown; rotate it in Settings
            if you lose it.
        </p>
    );
}
