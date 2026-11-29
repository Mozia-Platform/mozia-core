import { Head, router, useForm } from '@inertiajs/react';
import {
    Check,
    ChevronRight,
    Clock,
    Key,
    Monitor,
    RefreshCw,
    Settings,
    Shield,
    ShieldAlert,
    Smartphone,
    Trash2,
    XCircle,
} from 'lucide-react';
import { type FormEvent, type ReactNode, useRef, useState } from 'react';
import AlertError from '@/components/alert-error';
import {
    KeyKindBadge,
    keyDisplayName,
    OneTimeKeyPanel,
} from '@/components/mozia/one-time-key-panel';
import AppLayout from '@/layouts/app-layout';
import {
    ApiError,
    appKeysApi,
    appSessionsApi,
    installationsApi,
} from '@/services/api';
import type {
    AppKey,
    AppSession,
    BreadcrumbItem,
    Installation,
    MoziaApp,
} from '@/types';
import { Alert, AlertDescription, AlertTitle } from '@/ui/alert';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import {
    Collapsible,
    CollapsibleContent,
    CollapsibleTrigger,
} from '@/ui/collapsible';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/ui/dialog';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import {
    Select,
    SelectContent,
    SelectGroup,
    SelectItem,
    SelectLabel,
    SelectSeparator,
    SelectTrigger,
    SelectValue,
} from '@/ui/select';

function getCsrfToken(): string {
    const match = document.cookie.match(/XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : '';
}

function apiHeaders(): Record<string, string> {
    return {
        'Content-Type': 'application/json',
        Accept: 'application/json',
        'X-XSRF-TOKEN': getCsrfToken(),
    };
}

type Tab = 'general' | 'keys' | 'sessions';

/** What the signed-in member may do here; each flag mirrors the API's own gate. */
type SettingsCan = {
    manageKeys: boolean;
    /** Owner, system Admin role or super admin: a master key needs more than keys.manage. */
    manageMasterKeys: boolean;
    viewSessions: boolean;
    revokeSessions: boolean;
    viewInstallations: boolean;
    deleteInstallations: boolean;
};

export default function AppSettings({
    app,
    keys,
    sessions,
    installations,
    can,
}: {
    app: { data: MoziaApp };
    keys: { data: AppKey[] };
    sessions: { data: AppSession[] };
    installations: { data: Installation[] };
    can: SettingsCan;
}) {
    const appData = app.data;
    const [activeTab, setActiveTab] = useState<Tab>('general');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        { title: 'Settings', href: `/apps/${appData.id}/settings` },
    ];

    const tabs: { key: Tab; label: string; icon: typeof Settings }[] = [
        { key: 'general', label: 'General', icon: Settings },
        { key: 'keys', label: 'Security & Keys', icon: Key },
        { key: 'sessions', label: 'Sessions and installations', icon: Monitor },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Settings`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div>
                    <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                        Settings
                    </h1>
                    <p className="mt-1 text-muted-foreground">
                        Name, keys and sessions for {appData.name}.
                    </p>
                </div>

                {/* Tab Navigation */}
                <div
                    role="tablist"
                    aria-label="Settings sections"
                    className="flex max-w-full gap-1 overflow-x-auto rounded-lg border bg-muted p-1 sm:w-fit"
                >
                    {tabs.map((tab) => (
                        <button
                            key={tab.key}
                            type="button"
                            role="tab"
                            aria-selected={activeTab === tab.key}
                            onClick={() => setActiveTab(tab.key)}
                            className={`flex shrink-0 items-center gap-2 rounded-md px-3.5 py-2 text-sm font-semibold whitespace-nowrap transition-colors duration-150 ease-out max-sm:min-h-11 ${
                                activeTab === tab.key
                                    ? 'bg-card text-foreground shadow-xs ring-1 ring-border'
                                    : 'text-muted-foreground hover:bg-card/60 hover:text-foreground'
                            }`}
                        >
                            <tab.icon className="size-4" />
                            {tab.label}
                        </button>
                    ))}
                </div>

                {/* Tab Content */}
                {activeTab === 'general' && (
                    <GeneralSettingsTab app={appData} />
                )}
                {/* Kept mounted while hidden: a one-time key panel lives in
                    this tab's state and must survive switching tabs. */}
                <div hidden={activeTab !== 'keys'}>
                    <KeysTab
                        app={appData}
                        keys={keys.data}
                        canManage={can.manageKeys}
                        canManageMaster={can.manageMasterKeys}
                    />
                </div>
                {activeTab === 'sessions' && (
                    <SessionsTab
                        app={appData}
                        sessions={sessions.data}
                        installations={installations.data}
                        can={can}
                    />
                )}
            </div>
        </AppLayout>
    );
}

/* ─── General Settings Tab ───────────────────────────── */

function GeneralSettingsTab({ app }: { app: MoziaApp }) {
    const { data, setData, processing } = useForm({
        name: app.name,
        description: app.description ?? '',
    });
    const [saved, setSaved] = useState(false);

    function handleSubmit(e: FormEvent) {
        e.preventDefault();
        setSaved(false);

        fetch(`/api/apps/${app.id}`, {
            method: 'PUT',
            headers: apiHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify(data),
        })
            .then((res) => {
                if (!res.ok) throw new Error('Failed');

                return res.json();
            })
            .then(() => {
                setSaved(true);
                setTimeout(() => setSaved(false), 3000);
            })
            .catch(console.error);
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle>General</CardTitle>
                <CardDescription>
                    Update your application name and description.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={handleSubmit} className="max-w-lg space-y-4">
                    <div className="space-y-2">
                        <Label htmlFor="app-name">Name</Label>
                        <Input
                            id="app-name"
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            required
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="app-slug">Slug</Label>
                        <Input
                            id="app-slug"
                            value={app.slug}
                            disabled
                            className="font-mono text-muted-foreground"
                        />
                        <p className="text-xs text-muted-foreground">
                            Auto-generated from the app name.
                        </p>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="app-description">Description</Label>
                        <Input
                            id="app-description"
                            value={data.description}
                            onChange={(e) =>
                                setData('description', e.target.value)
                            }
                            placeholder="A short description of your app"
                        />
                    </div>
                    <div className="flex items-center gap-3">
                        <Button type="submit" disabled={processing}>
                            Save changes
                        </Button>
                        {saved && (
                            <span
                                role="status"
                                className="flex items-center gap-1 text-sm font-semibold text-success"
                            >
                                <Check className="size-4" /> Saved
                            </span>
                        )}
                    </div>
                </form>
            </CardContent>
        </Card>
    );
}

/* ─── Security & Keys Tab ───────────────────────────── */

type KeyTypeOption = {
    value: string;
    label: string;
    defaultName: string;
    hint: string;
};

const PUBLIC_KEY_TYPES: KeyTypeOption[] = [
    {
        value: 'client_key',
        label: 'Client Key',
        defaultName: 'Client key',
        hint: 'For client apps, such as the JavaScript and React Native SDKs.',
    },
    {
        value: 'javascript_key',
        label: 'JavaScript Key',
        defaultName: 'Browser key',
        hint: 'For browser apps using the JavaScript SDK.',
    },
    {
        value: 'dotnet_key',
        label: '.NET Key',
        defaultName: '.NET key',
        hint: 'For .NET client apps. Same access as a client key.',
    },
];

const SERVER_KEY_TYPES: KeyTypeOption[] = [
    {
        value: 'rest_api_key',
        label: 'REST API Key',
        defaultName: 'Server key',
        hint: 'For your backend calling the REST API directly.',
    },
    {
        value: 'file_key',
        label: 'File Key',
        defaultName: 'File key',
        hint: 'For backend file uploads and downloads.',
    },
    {
        value: 'webhook_key',
        label: 'Webhook Key',
        defaultName: 'Webhook key',
        hint: 'For verifying webhook signatures on your server.',
    },
    {
        value: 'master_key',
        label: 'Master Key',
        defaultName: 'Master key',
        hint: 'Full access, bypasses access rules.',
    },
];

const ALL_KEY_TYPES = [...PUBLIC_KEY_TYPES, ...SERVER_KEY_TYPES];

const NAME_MAX_LENGTH = 100;

/** "Server key", or "Server key 2", "Server key 3"… when the name is taken. */
function nextDefaultName(base: string, keys: AppKey[]): string {
    const taken = new Set(
        keys.map((k) => (k.name ?? '').trim().toLowerCase()).filter(Boolean),
    );

    if (!taken.has(base.toLowerCase())) {
        return base;
    }

    let n = 2;

    while (taken.has(`${base} ${n}`.toLowerCase())) {
        n++;
    }

    return `${base} ${n}`;
}

function formatDate(iso: string | null): string {
    if (!iso) {
        return '—';
    }

    const date = new Date(iso);

    return Number.isNaN(date.getTime())
        ? '—'
        : date.toLocaleDateString(undefined, {
              year: 'numeric',
              month: 'short',
              day: 'numeric',
          });
}

function formatDateTime(iso: string): string {
    const date = new Date(iso);

    return Number.isNaN(date.getTime())
        ? '—'
        : date.toLocaleString(undefined, {
              year: 'numeric',
              month: 'short',
              day: 'numeric',
              hour: '2-digit',
              minute: '2-digit',
          });
}

type RequestFailure = {
    message: string | null;
    fields: Record<string, string>;
    status: number | null;
};

/**
 * Normalises a failed key request for inline display. Only server messages
 * and validation errors are shown; they never contain key values.
 */
function describeFailure(err: unknown, knownFields: string[]): RequestFailure {
    if (err instanceof ApiError) {
        const fields: Record<string, string> = {};
        const unmatched: string[] = [];

        for (const [field, messages] of Object.entries(err.errors ?? {})) {
            const first = messages?.[0];

            if (!first) {
                continue;
            }

            if (knownFields.includes(field)) {
                fields[field] = first;
            } else {
                unmatched.push(first);
            }
        }

        const hasFields = Object.keys(fields).length > 0;
        const message =
            unmatched.length > 0
                ? unmatched.join(' ')
                : hasFields
                  ? null
                  : err.message || `Request failed (${err.status}).`;

        return { message, fields, status: err.status };
    }

    return {
        message:
            "Couldn't reach the server. Check your connection and try again.",
        fields: {},
        status: null,
    };
}

function reloadKeys() {
    router.reload({ only: ['keys'] });
}

function KeysTab({
    app,
    keys,
    canManage,
    canManageMaster,
}: {
    app: MoziaApp;
    keys: AppKey[];
    canManage: boolean;
    canManageMaster: boolean;
}) {
    const [issued, setIssued] = useState<{
        key: AppKey;
        rawKey: string;
    } | null>(null);
    const [generateOpen, setGenerateOpen] = useState(false);
    const [rotateTarget, setRotateTarget] = useState<AppKey | null>(null);
    const [revokeTarget, setRevokeTarget] = useState<AppKey | null>(null);
    const [showInactive, setShowInactive] = useState(false);

    // Where focus goes back to when a dialog closes, unless a one-time panel
    // just opened and takes focus itself.
    const returnFocusRef = useRef<HTMLElement | null>(null);
    const panelOpeningRef = useRef(false);
    const headingRef = useRef<HTMLHeadingElement>(null);

    if (!canManage) {
        return <KeysTabNoAccess app={app} />;
    }

    const active = keys.filter((k) => k.status === 'active');
    const publicKeys = active.filter((k) => !k.is_secret || k.is_identifier);
    const serverKeys = active.filter((k) => k.is_secret && !k.is_identifier);
    const inactive = keys.filter((k) => k.status !== 'active');

    const busy = issued !== null;

    function rememberTrigger(event: { currentTarget: HTMLElement }) {
        returnFocusRef.current = event.currentTarget;
    }

    function handleCloseAutoFocus(event: Event) {
        event.preventDefault();

        if (panelOpeningRef.current) {
            panelOpeningRef.current = false;

            return;
        }

        const target = returnFocusRef.current;

        if (target && target.isConnected) {
            target.focus();
        } else {
            headingRef.current?.focus();
        }
    }

    function showIssued(key: AppKey, rawKey: string) {
        panelOpeningRef.current = true;
        setIssued({ key, rawKey });
        // Partial reload: the new row appears while the panel keeps the value.
        reloadKeys();
    }

    function dismissIssued() {
        setIssued(null);
        reloadKeys();
    }

    function actionsFor(key: AppKey) {
        // The API refuses rotate and revoke on a master key without manageMasterKeys.
        if (key.is_identifier || (key.is_master && !canManageMaster)) {
            return null;
        }

        const name = keyDisplayName(key);

        return (
            <>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    disabled={busy}
                    aria-label={`Rotate ${name}`}
                    onClick={(e) => {
                        rememberTrigger(e);
                        setRotateTarget(key);
                    }}
                >
                    <RefreshCw className="size-4" aria-hidden />
                    Rotate
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    aria-label={`Revoke ${name}`}
                    className="text-destructive hover:bg-destructive/10 hover:text-destructive"
                    onClick={(e) => {
                        rememberTrigger(e);
                        setRevokeTarget(key);
                    }}
                >
                    <XCircle className="size-4" aria-hidden />
                    Revoke
                </Button>
            </>
        );
    }

    return (
        <div className="space-y-4">
            <Card>
                <CardHeader className="gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div className="space-y-1.5">
                        <CardTitle>
                            <h2
                                ref={headingRef}
                                tabIndex={-1}
                                className="flex items-center gap-2 outline-none"
                            >
                                <Shield className="size-5" aria-hidden />
                                Application keys
                            </h2>
                        </CardTitle>
                        <CardDescription>
                            SDKs and API clients use these keys to reach this
                            app. Public keys can ship in browser and mobile
                            apps. Server keys are secrets for your backend only.
                            Key values are shown once, when a key is created or
                            rotated.
                        </CardDescription>
                    </div>
                    <div className="flex flex-col items-start gap-1 sm:items-end">
                        <Button
                            type="button"
                            disabled={busy}
                            onClick={(e) => {
                                rememberTrigger(e);
                                setGenerateOpen(true);
                            }}
                        >
                            <Key className="size-4" aria-hidden />
                            Generate key
                        </Button>
                        {busy && (
                            <p className="text-xs text-muted-foreground">
                                Store the key shown below first.
                            </p>
                        )}
                    </div>
                </CardHeader>
                <CardContent className="space-y-8">
                    {issued && (
                        <OneTimeKeyPanel
                            appKey={issued.key}
                            rawKey={issued.rawKey}
                            onDismiss={dismissIssued}
                            autoFocus
                        />
                    )}

                    <KeyGroup
                        title="Public keys and identifiers"
                        description="Safe to ship in browser and mobile apps. Access rules still decide what each request may do."
                    >
                        <AppIdBox appId={app.id} />
                        <KeyList
                            keys={publicKeys}
                            empty="No active public keys. Generate one for your browser or mobile app."
                            actionsFor={actionsFor}
                        />
                    </KeyGroup>

                    <KeyGroup
                        title="Server keys (secret)"
                        description="Keep these on your server. Never put them in a browser or mobile app."
                    >
                        <KeyList
                            keys={serverKeys}
                            empty="No active server keys."
                            actionsFor={actionsFor}
                        />
                    </KeyGroup>

                    {inactive.length > 0 && (
                        <Collapsible
                            open={showInactive}
                            onOpenChange={setShowInactive}
                            className="space-y-3"
                        >
                            <CollapsibleTrigger asChild>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    className="-ml-3 gap-2"
                                >
                                    <ChevronRight
                                        className={`size-4 transition-transform ${
                                            showInactive ? 'rotate-90' : ''
                                        }`}
                                        aria-hidden
                                    />
                                    Revoked and expired ({inactive.length})
                                </Button>
                            </CollapsibleTrigger>
                            <CollapsibleContent>
                                <p className="mb-3 text-sm text-muted-foreground">
                                    These keys no longer work. They are kept for
                                    reference and can&apos;t be changed.
                                </p>
                                <KeyList
                                    keys={inactive}
                                    empty=""
                                    actionsFor={() => null}
                                />
                            </CollapsibleContent>
                        </Collapsible>
                    )}
                </CardContent>
            </Card>

            {generateOpen && (
                <GenerateKeyDialog
                    appId={app.id}
                    keys={keys}
                    allowMaster={canManageMaster}
                    onClose={() => setGenerateOpen(false)}
                    onCloseAutoFocus={handleCloseAutoFocus}
                    onIssued={(key, rawKey) => {
                        setGenerateOpen(false);
                        showIssued(key, rawKey);
                    }}
                />
            )}

            {rotateTarget && (
                <RotateKeyDialog
                    appId={app.id}
                    appKey={rotateTarget}
                    onClose={() => setRotateTarget(null)}
                    onCloseAutoFocus={handleCloseAutoFocus}
                    onIssued={(key, rawKey) => {
                        setRotateTarget(null);
                        showIssued(key, rawKey);
                    }}
                />
            )}

            {revokeTarget && (
                <RevokeKeyDialog
                    appId={app.id}
                    appKey={revokeTarget}
                    onClose={() => setRevokeTarget(null)}
                    onCloseAutoFocus={handleCloseAutoFocus}
                    onRevoked={() => {
                        setRevokeTarget(null);
                        reloadKeys();
                    }}
                />
            )}
        </div>
    );
}

/** The numeric App ID: an identifier, not a credential, so every member sees it. */
function AppIdBox({ appId }: { appId: number }) {
    return (
        <div className="rounded-xl border bg-muted/60 p-4 text-sm">
            <div className="flex flex-wrap items-center gap-x-2 gap-y-1">
                <span className="font-semibold">App ID</span>
                <code className="font-mono">{appId}</code>
                <Badge variant="neutral">Identifier</Badge>
            </div>
            <p className="mt-1 text-xs text-muted-foreground">
                Pass this number as <code>appId</code> to the SDKs, for example{' '}
                <code className="font-mono break-all">
                    mozia.auth.login({appId}, …)
                </code>
                .
            </p>
        </div>
    );
}

/**
 * Security & Keys for a member without keys.manage. The server sends no key data
 * to them and refuses every key action, so nothing here offers one.
 */
function KeysTabNoAccess({ app }: { app: MoziaApp }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle>
                    <h2 className="flex items-center gap-2">
                        <Shield className="size-5" aria-hidden />
                        Application keys
                    </h2>
                </CardTitle>
                <CardDescription>
                    Public keys identify your app in browsers and mobile apps.
                    Server keys are secrets for your backend only.
                </CardDescription>
            </CardHeader>
            <CardContent className="space-y-4">
                <Alert role="status">
                    <ShieldAlert aria-hidden />
                    <AlertTitle className="line-clamp-none">
                        You don&apos;t have permission to view or manage this
                        app&apos;s keys.
                    </AlertTitle>
                    <AlertDescription>
                        <p>
                            Ask an app owner or admin for the keys you need, or
                            for a role that includes key management.
                        </p>
                    </AlertDescription>
                </Alert>
                <AppIdBox appId={app.id} />
            </CardContent>
        </Card>
    );
}

function KeyGroup({
    title,
    description,
    children,
}: {
    title: string;
    description: string;
    children: ReactNode;
}) {
    return (
        <section className="space-y-3">
            <div>
                <h3 className="font-semibold">{title}</h3>
                <p className="text-sm text-muted-foreground">{description}</p>
            </div>
            {children}
        </section>
    );
}

function KeyList({
    keys,
    empty,
    actionsFor,
}: {
    keys: AppKey[];
    empty: string;
    actionsFor: (key: AppKey) => ReactNode;
}) {
    if (keys.length === 0) {
        return empty ? (
            <p className="rounded-xl border border-dashed p-4 text-sm text-muted-foreground">
                {empty}
            </p>
        ) : null;
    }

    return (
        <ul className="space-y-3">
            {keys.map((key) => (
                <KeyRow key={key.id} appKey={key} actions={actionsFor(key)} />
            ))}
        </ul>
    );
}

function KeyStatusBadge({ appKey }: { appKey: AppKey }) {
    if (appKey.status === 'revoked') {
        return (
            <Badge variant="neutral">
                <XCircle aria-hidden />
                Revoked
            </Badge>
        );
    }

    if (appKey.status === 'expired') {
        return (
            <Badge variant="neutral">
                <Clock aria-hidden />
                Expired
            </Badge>
        );
    }

    return (
        <Badge variant="success">
            <span aria-hidden className="size-1.5 rounded-full bg-current" />
            Active
        </Badge>
    );
}

function KeyRow({ appKey, actions }: { appKey: AppKey; actions: ReactNode }) {
    const inactive = appKey.status !== 'active';
    const unnamed = !appKey.name?.trim();

    return (
        <li
            className={`rounded-xl border p-4 ${
                inactive ? 'bg-muted/60' : 'bg-card'
            }`}
        >
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 flex-1 space-y-2">
                    <div className="flex flex-wrap items-center gap-2">
                        <span
                            className={`text-sm font-semibold break-words ${
                                unnamed ? 'text-muted-foreground' : ''
                            } ${inactive ? 'line-through decoration-muted-foreground/60' : ''}`}
                        >
                            {keyDisplayName(appKey)}
                        </span>
                        <KeyKindBadge appKey={appKey} />
                        {appKey.is_master && (
                            <Badge variant="neutral">Master</Badge>
                        )}
                        <KeyStatusBadge appKey={appKey} />
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {appKey.key_type_label} · Key #{appKey.id}
                        {appKey.is_identifier &&
                            ' · Identifier, not a credential'}
                    </p>
                    {appKey.is_master && (
                        <p className="text-xs font-semibold text-warning">
                            Full access, bypasses access rules. Use only on a
                            trusted server.
                        </p>
                    )}
                    <dl className="grid grid-cols-[auto_1fr] gap-x-3 gap-y-1 text-xs sm:grid-cols-[repeat(4,minmax(0,auto))] sm:gap-x-8">
                        <KeyMeta label="Fingerprint">
                            <span className="font-mono break-all">
                                {appKey.key_hint ?? '—'}
                            </span>
                        </KeyMeta>
                        <KeyMeta label="Created">
                            {formatDate(appKey.created_at)}
                        </KeyMeta>
                        <KeyMeta label="Last used">
                            {appKey.last_used_at
                                ? formatDateTime(appKey.last_used_at)
                                : 'Never'}
                        </KeyMeta>
                        {appKey.status === 'revoked' ? (
                            <KeyMeta label="Revoked">
                                {formatDate(appKey.revoked_at)}
                            </KeyMeta>
                        ) : (
                            <KeyMeta
                                label={
                                    appKey.status === 'expired'
                                        ? 'Expired'
                                        : 'Expires'
                                }
                            >
                                {appKey.expires_at
                                    ? formatDate(appKey.expires_at)
                                    : 'Never'}
                            </KeyMeta>
                        )}
                    </dl>
                    {!appKey.hash_only && !appKey.is_identifier && (
                        <p className="text-xs text-muted-foreground">
                            Legacy key: created before one-time display.
                            {!inactive &&
                                ' Rotate it to replace it with a key whose value is never stored.'}
                        </p>
                    )}
                </div>
                {actions && (
                    <div className="flex shrink-0 flex-wrap gap-2">
                        {actions}
                    </div>
                )}
            </div>
        </li>
    );
}

function KeyMeta({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="contents sm:block">
            <dt className="text-muted-foreground">{label}</dt>
            <dd className="min-w-0">{children}</dd>
        </div>
    );
}

type KeyDialogProps = {
    appId: number;
    onClose: () => void;
    onCloseAutoFocus: (event: Event) => void;
};

function GenerateKeyDialog({
    appId,
    keys,
    allowMaster,
    onClose,
    onCloseAutoFocus,
    onIssued,
}: KeyDialogProps & {
    keys: AppKey[];
    allowMaster: boolean;
    onIssued: (key: AppKey, rawKey: string) => void;
}) {
    // Only offer the master key to those the API lets create one.
    const serverKeyTypes = allowMaster
        ? SERVER_KEY_TYPES
        : SERVER_KEY_TYPES.filter((t) => t.value !== 'master_key');
    const initialType = PUBLIC_KEY_TYPES[0];
    const [keyType, setKeyType] = useState(initialType.value);
    const [name, setName] = useState(() =>
        nextDefaultName(initialType.defaultName, keys),
    );
    const [nameEdited, setNameEdited] = useState(false);
    const [expiresAt, setExpiresAt] = useState('');
    const [submitting, setSubmitting] = useState(false);
    const [failure, setFailure] = useState<RequestFailure | null>(null);

    const selected =
        ALL_KEY_TYPES.find((t) => t.value === keyType) ?? initialType;
    const isServer = serverKeyTypes.some((t) => t.value === keyType);

    function handleTypeChange(value: string) {
        setKeyType(value);

        const option = ALL_KEY_TYPES.find((t) => t.value === value);

        if (option && !nameEdited) {
            setName(nextDefaultName(option.defaultName, keys));
        }
    }

    async function handleSubmit(e: FormEvent) {
        e.preventDefault();

        const trimmed = name.trim();

        if (!trimmed) {
            setFailure({
                message: null,
                fields: { name: 'Give the key a name.' },
                status: null,
            });

            return;
        }

        const payload: { key_type: string; name: string; expires_at?: string } =
            { key_type: keyType, name: trimmed };

        if (expiresAt) {
            const date = new Date(expiresAt);

            if (Number.isNaN(date.getTime())) {
                setFailure({
                    message: null,
                    fields: { expires_at: 'Enter a valid date and time.' },
                    status: null,
                });

                return;
            }

            payload.expires_at = date.toISOString();
        }

        setSubmitting(true);
        setFailure(null);

        try {
            const res = await appKeysApi.create(appId, payload);
            onIssued(res.data.key, res.data.raw_key);
        } catch (err) {
            setFailure(
                describeFailure(err, ['key_type', 'name', 'expires_at']),
            );
            setSubmitting(false);
        }
    }

    const nameError = failure?.fields.name;
    const typeError = failure?.fields.key_type;
    const expiryError = failure?.fields.expires_at;

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !submitting) onClose();
            }}
        >
            <DialogContent onCloseAutoFocus={onCloseAutoFocus}>
                <DialogHeader>
                    <DialogTitle>Generate a key</DialogTitle>
                    <DialogDescription>
                        Public keys (Client, JavaScript, .NET) are for browser
                        and mobile apps. Every other type is a secret server
                        key. The value is shown once, right after it is created.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={handleSubmit} className="space-y-4" noValidate>
                    <div className="space-y-2">
                        <Label htmlFor="generate-key-type">Key type</Label>
                        <Select
                            value={keyType}
                            onValueChange={handleTypeChange}
                        >
                            <SelectTrigger
                                id="generate-key-type"
                                aria-invalid={typeError ? true : undefined}
                                aria-describedby="generate-key-type-hint"
                            >
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectGroup>
                                    <SelectLabel>
                                        Public — browser and mobile apps
                                    </SelectLabel>
                                    {PUBLIC_KEY_TYPES.map((t) => (
                                        <SelectItem
                                            key={t.value}
                                            value={t.value}
                                        >
                                            {t.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                                <SelectSeparator />
                                <SelectGroup>
                                    <SelectLabel>
                                        Server — secret, backend only
                                    </SelectLabel>
                                    {serverKeyTypes.map((t) => (
                                        <SelectItem
                                            key={t.value}
                                            value={t.value}
                                        >
                                            {t.label}
                                        </SelectItem>
                                    ))}
                                </SelectGroup>
                            </SelectContent>
                        </Select>
                        <p
                            id="generate-key-type-hint"
                            className="text-xs text-muted-foreground"
                        >
                            {isServer ? 'Secret. ' : 'Public. '}
                            {selected.hint}
                        </p>
                        {typeError && (
                            <p className="text-sm font-medium text-destructive">
                                {typeError}
                            </p>
                        )}
                        {keyType === 'master_key' && (
                            <div
                                role="note"
                                className="flex gap-2 rounded-lg bg-warning-soft p-3 text-sm"
                            >
                                <ShieldAlert
                                    className="mt-0.5 size-4 shrink-0 text-warning"
                                    aria-hidden
                                />
                                <p>
                                    <span className="font-semibold text-warning">
                                        A master key bypasses all access rules.
                                    </span>{' '}
                                    Anyone holding it can read, change and
                                    delete every record and file in this app.
                                    Prefer a REST API key unless you need
                                    unrestricted admin access on a trusted
                                    server.
                                </p>
                            </div>
                        )}
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="generate-key-name">Name</Label>
                        <Input
                            id="generate-key-name"
                            value={name}
                            maxLength={NAME_MAX_LENGTH}
                            required
                            autoComplete="off"
                            aria-invalid={nameError ? true : undefined}
                            aria-describedby="generate-key-name-hint"
                            onChange={(e) => {
                                setName(e.target.value);
                                setNameEdited(true);
                            }}
                        />
                        <p
                            id="generate-key-name-hint"
                            className="text-xs text-muted-foreground"
                        >
                            Helps you tell keys of the same type apart, e.g.
                            &ldquo;Production API&rdquo;.
                        </p>
                        {nameError && (
                            <p className="text-sm font-medium text-destructive">
                                {nameError}
                            </p>
                        )}
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="generate-key-expiry">
                            Expires{' '}
                            <span className="font-normal text-muted-foreground">
                                (optional)
                            </span>
                        </Label>
                        <Input
                            id="generate-key-expiry"
                            type="datetime-local"
                            value={expiresAt}
                            aria-invalid={expiryError ? true : undefined}
                            onChange={(e) => setExpiresAt(e.target.value)}
                        />
                        {expiryError && (
                            <p className="text-sm font-medium text-destructive">
                                {expiryError}
                            </p>
                        )}
                    </div>
                    {failure?.message && (
                        <AlertError
                            title="The key wasn't created."
                            errors={[failure.message]}
                        />
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={submitting}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            disabled={submitting || !name.trim()}
                        >
                            {submitting ? 'Generating…' : 'Generate key'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

function RotateKeyDialog({
    appId,
    appKey,
    onClose,
    onCloseAutoFocus,
    onIssued,
}: KeyDialogProps & {
    appKey: AppKey;
    onIssued: (key: AppKey, rawKey: string) => void;
}) {
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const name = keyDisplayName(appKey);

    async function handleRotate() {
        setSubmitting(true);
        setError(null);

        try {
            const res = await appKeysApi.regenerate(appId, appKey.id);
            onIssued(res.data.key, res.data.raw_key);
        } catch (err) {
            const failure = describeFailure(err, []);

            if (failure.status === 409) {
                setError(
                    'This key has already been revoked, so it can’t be rotated. The list has been refreshed.',
                );
                reloadKeys();
            } else if (failure.status === 422) {
                setError(failure.message ?? 'This key can’t be rotated.');
            } else {
                setError(failure.message);
            }

            setSubmitting(false);
        }
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !submitting) onClose();
            }}
        >
            <DialogContent onCloseAutoFocus={onCloseAutoFocus}>
                <DialogHeader>
                    <DialogTitle className="break-words">
                        Rotate {name}?
                    </DialogTitle>
                    <DialogDescription>
                        A new {appKey.key_type_label} replaces this one and
                        keeps its name.
                    </DialogDescription>
                </DialogHeader>
                <div className="space-y-3 text-sm">
                    <p>
                        The current key
                        {appKey.key_hint && (
                            <>
                                {' '}
                                (
                                <code className="font-mono break-all">
                                    {appKey.key_hint}
                                </code>
                                )
                            </>
                        )}{' '}
                        stops working immediately. Apps and servers still using
                        it will get authentication errors until you deploy the
                        new value.
                    </p>
                    <p className="text-muted-foreground">
                        The new value is shown once, right after rotating.
                    </p>
                    {error && (
                        <AlertError
                            title="The key wasn't rotated."
                            errors={[error]}
                        />
                    )}
                </div>
                <DialogFooter>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={submitting}
                        onClick={onClose}
                    >
                        Cancel
                    </Button>
                    <Button
                        type="button"
                        disabled={submitting}
                        onClick={() => void handleRotate()}
                    >
                        {submitting ? 'Rotating…' : 'Rotate key'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function RevokeKeyDialog({
    appId,
    appKey,
    onClose,
    onCloseAutoFocus,
    onRevoked,
}: KeyDialogProps & {
    appKey: AppKey;
    onRevoked: () => void;
}) {
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [confirmation, setConfirmation] = useState('');
    const name = keyDisplayName(appKey);
    const expected = appKey.name?.trim() ? appKey.name.trim() : 'revoke';
    const needsTyping = appKey.is_secret;
    const confirmed = !needsTyping || confirmation.trim() === expected;

    async function handleRevoke(e: FormEvent) {
        e.preventDefault();

        if (!confirmed) {
            return;
        }

        setSubmitting(true);
        setError(null);

        try {
            await appKeysApi.revoke(appId, appKey.id);
            onRevoked();
        } catch (err) {
            const failure = describeFailure(err, []);
            setError(
                failure.status === 422 && !failure.message
                    ? 'This key can’t be revoked.'
                    : failure.message,
            );
            setSubmitting(false);
        }
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !submitting) onClose();
            }}
        >
            <DialogContent onCloseAutoFocus={onCloseAutoFocus}>
                <DialogHeader>
                    <DialogTitle className="break-words">
                        Revoke {name}?
                    </DialogTitle>
                    <DialogDescription>
                        This can&apos;t be undone.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={handleRevoke} className="space-y-4">
                    <p className="text-sm">
                        The key
                        {appKey.key_hint && (
                            <>
                                {' '}
                                (
                                <code className="font-mono break-all">
                                    {appKey.key_hint}
                                </code>
                                )
                            </>
                        )}{' '}
                        stops working immediately. Anything still using it will
                        get authentication errors.
                    </p>
                    {needsTyping && (
                        <div className="space-y-2">
                            <Label htmlFor="revoke-key-confirm">
                                Type{' '}
                                <span className="font-mono font-semibold break-all">
                                    {expected}
                                </span>{' '}
                                to confirm
                            </Label>
                            <Input
                                id="revoke-key-confirm"
                                value={confirmation}
                                autoComplete="off"
                                spellCheck={false}
                                onChange={(e) =>
                                    setConfirmation(e.target.value)
                                }
                            />
                        </div>
                    )}
                    {error && (
                        <AlertError
                            title="The key wasn't revoked."
                            errors={[error]}
                        />
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={submitting}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={submitting || !confirmed}
                        >
                            {submitting ? 'Revoking…' : 'Revoke key'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/* ─── Sessions & Installations Tab ───────────────────── */

type SessionsTabCan = Pick<
    SettingsCan,
    | 'viewSessions'
    | 'revokeSessions'
    | 'viewInstallations'
    | 'deleteInstallations'
>;

type PendingRemoval =
    | { kind: 'session'; session: AppSession }
    | { kind: 'installation'; installation: Installation };

function SessionsTab({
    app,
    sessions,
    installations,
    can,
}: {
    app: MoziaApp;
    sessions: AppSession[];
    installations: Installation[];
    can: SessionsTabCan;
}) {
    const [pending, setPending] = useState<PendingRemoval | null>(null);
    const returnFocusRef = useRef<HTMLElement | null>(null);

    function handleCloseAutoFocus(event: Event) {
        event.preventDefault();

        const target = returnFocusRef.current;

        if (target && target.isConnected) {
            target.focus();
        }
    }

    function handleRemoved() {
        const kind = pending?.kind;
        setPending(null);
        router.reload({
            only: [kind === 'installation' ? 'installations' : 'sessions'],
        });
    }

    return (
        <div className="space-y-6">
            {/* Sessions */}
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Monitor className="size-5" />
                        Active sessions
                    </CardTitle>
                    {can.viewSessions && (
                        <CardDescription>
                            {sessions.length} active session
                            {sessions.length !== 1 ? 's' : ''}
                        </CardDescription>
                    )}
                </CardHeader>
                <CardContent>
                    {!can.viewSessions ? (
                        <SectionNoAccess
                            title="You don't have permission to view this app's sessions."
                            description="Ask an app owner or admin for a role that includes viewing sessions."
                        />
                    ) : sessions.length === 0 ? (
                        <p className="py-4 text-center text-sm text-muted-foreground">
                            No active sessions.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {sessions.map((session) => (
                                <div
                                    key={session.id}
                                    className="flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="flex min-w-0 items-center gap-4">
                                        <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
                                            <Monitor className="size-5 text-muted-foreground" />
                                        </div>
                                        <div className="min-w-0 [overflow-wrap:anywhere]">
                                            <p className="text-sm font-medium">
                                                {sessionUserName(session)}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                {session.device_info
                                                    ?.device_name ??
                                                    'Unknown device'}
                                                {session.device_info?.os &&
                                                    ` · ${session.device_info.os}`}
                                                {session.ip_address &&
                                                    ` · ${session.ip_address}`}
                                            </p>
                                            <p className="text-xs text-muted-foreground">
                                                Last active:{' '}
                                                {session.last_active_at
                                                    ? new Date(
                                                          session.last_active_at,
                                                      ).toLocaleString()
                                                    : 'Unknown'}
                                            </p>
                                        </div>
                                    </div>
                                    <div className="flex shrink-0 flex-wrap items-center gap-2 pl-14 sm:pl-0">
                                        {session.is_active ? (
                                            <Badge
                                                variant="outline"
                                                className="border-transparent bg-success-soft text-success"
                                            >
                                                <span
                                                    aria-hidden
                                                    className="size-1.5 rounded-full bg-current"
                                                />
                                                Active
                                            </Badge>
                                        ) : (
                                            <Badge variant="neutral">
                                                Expired
                                            </Badge>
                                        )}
                                        {can.revokeSessions && (
                                            <Button
                                                variant="destructive"
                                                size="sm"
                                                aria-label={`Revoke session for ${sessionUserName(session)}`}
                                                onClick={(e) => {
                                                    returnFocusRef.current =
                                                        e.currentTarget;
                                                    setPending({
                                                        kind: 'session',
                                                        session,
                                                    });
                                                }}
                                            >
                                                Revoke session
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            {/* Installations */}
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Smartphone className="size-5" />
                        SDK installations
                    </CardTitle>
                    {can.viewInstallations && (
                        <CardDescription>
                            {installations.length} registered device
                            {installations.length !== 1 ? 's' : ''}
                        </CardDescription>
                    )}
                </CardHeader>
                <CardContent>
                    {!can.viewInstallations ? (
                        <SectionNoAccess
                            title="You don't have permission to view this app's installations."
                            description="Ask an app owner or admin for a role that includes viewing SDK installations."
                        />
                    ) : installations.length === 0 ? (
                        <p className="py-4 text-center text-sm text-muted-foreground">
                            No installations registered yet.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {installations.map((installation) => (
                                <div
                                    key={installation.id}
                                    className="flex flex-col gap-3 rounded-lg border p-4 sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="flex min-w-0 items-center gap-4">
                                        <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-muted">
                                            <Smartphone className="size-5 text-muted-foreground" />
                                        </div>
                                        <div className="min-w-0 [overflow-wrap:anywhere]">
                                            <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                                <Badge variant="secondary">
                                                    {installation.device_type.toUpperCase()}
                                                </Badge>
                                                {installationUserSuffix(
                                                    installation,
                                                )}
                                            </p>
                                            <code className="block max-w-full truncate font-mono text-xs text-muted-foreground sm:max-w-xs">
                                                {installation.device_token}
                                            </code>
                                            <p className="text-xs text-muted-foreground">
                                                {installation.app_version &&
                                                    `v${installation.app_version}`}
                                                {installation.locale &&
                                                    ` · ${installation.locale}`}
                                                {installation.push_type &&
                                                    ` · ${installation.push_type.toUpperCase()}`}
                                            </p>
                                        </div>
                                    </div>
                                    {can.deleteInstallations && (
                                        <Button
                                            variant="destructive"
                                            size="sm"
                                            className="ml-14 self-start sm:ml-0 sm:self-auto"
                                            aria-label={`Remove device (${installation.device_type})`}
                                            onClick={(e) => {
                                                returnFocusRef.current =
                                                    e.currentTarget;
                                                setPending({
                                                    kind: 'installation',
                                                    installation,
                                                });
                                            }}
                                        >
                                            <Trash2
                                                className="size-3.5"
                                                aria-hidden
                                            />
                                            Remove device
                                        </Button>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>

            {pending?.kind === 'session' && (
                <ConfirmRemovalDialog
                    title="Revoke this session?"
                    description={`${sessionUserName(pending.session)} will be signed out on this device.`}
                    confirmLabel="Revoke session"
                    pendingLabel="Revoking…"
                    failureTitle="The session wasn't revoked."
                    onConfirm={() =>
                        appSessionsApi.revoke(app.id, pending.session.id)
                    }
                    onClose={() => setPending(null)}
                    onCloseAutoFocus={handleCloseAutoFocus}
                    onDone={handleRemoved}
                />
            )}
            {pending?.kind === 'installation' && (
                <ConfirmRemovalDialog
                    title="Remove this installation?"
                    description="Push notifications will stop for this device."
                    confirmLabel="Remove installation"
                    pendingLabel="Removing…"
                    failureTitle="The installation wasn't removed."
                    onConfirm={() =>
                        installationsApi.remove(app.id, pending.installation.id)
                    }
                    onClose={() => setPending(null)}
                    onCloseAutoFocus={handleCloseAutoFocus}
                    onDone={handleRemoved}
                />
            )}
        </div>
    );
}

function sessionUserName(session: AppSession): string {
    return session.app_user?.name ?? `User #${session.app_user_id}`;
}

// An installation may belong to no app user (registered before sign-in, or its user
// was deleted: the foreign key nulls on delete), so it names one only when it can.
function installationUserSuffix(installation: Installation): string | null {
    if (installation.app_user?.name) {
        return `· ${installation.app_user.name}`;
    }

    return installation.app_user_id
        ? `· User #${installation.app_user_id}`
        : null;
}

function SectionNoAccess({
    title,
    description,
}: {
    title: string;
    description: string;
}) {
    return (
        <Alert role="status">
            <ShieldAlert aria-hidden />
            <AlertTitle className="line-clamp-none">{title}</AlertTitle>
            <AlertDescription>
                <p>{description}</p>
            </AlertDescription>
        </Alert>
    );
}

function ConfirmRemovalDialog({
    title,
    description,
    confirmLabel,
    pendingLabel,
    failureTitle,
    onConfirm,
    onClose,
    onCloseAutoFocus,
    onDone,
}: {
    title: string;
    description: string;
    confirmLabel: string;
    pendingLabel: string;
    failureTitle: string;
    onConfirm: () => Promise<unknown>;
    onClose: () => void;
    onCloseAutoFocus: (event: Event) => void;
    onDone: () => void;
}) {
    const [submitting, setSubmitting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function handleConfirm(e: FormEvent) {
        e.preventDefault();
        setSubmitting(true);
        setError(null);

        try {
            await onConfirm();
            onDone();
        } catch (err) {
            const failure = describeFailure(err, []);
            setError(
                failure.status === 403
                    ? 'You don’t have permission to do this.'
                    : (failure.message ?? 'The request failed.'),
            );
            setSubmitting(false);
        }
    }

    return (
        <Dialog
            open
            onOpenChange={(open) => {
                if (!open && !submitting) onClose();
            }}
        >
            <DialogContent onCloseAutoFocus={onCloseAutoFocus}>
                <DialogHeader>
                    <DialogTitle className="break-words">{title}</DialogTitle>
                    <DialogDescription>{description}</DialogDescription>
                </DialogHeader>
                <form onSubmit={handleConfirm} className="space-y-4">
                    {error && (
                        <AlertError title={failureTitle} errors={[error]} />
                    )}
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            disabled={submitting}
                            onClick={onClose}
                        >
                            Cancel
                        </Button>
                        <Button
                            type="submit"
                            variant="destructive"
                            disabled={submitting}
                        >
                            {submitting ? pendingLabel : confirmLabel}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
