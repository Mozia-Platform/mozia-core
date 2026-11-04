import { Head, router, useForm } from '@inertiajs/react';
import {
    Check,
    ClipboardCopy,
    Eye,
    EyeOff,
    Key,
    Monitor,
    RefreshCw,
    Settings,
    Shield,
    Smartphone,
    Trash2,
    XCircle,
} from 'lucide-react';
import { type FormEvent, useState } from 'react';
import AppLayout from '@/layouts/app-layout';
import type {
    AppKey,
    AppSession,
    BreadcrumbItem,
    Installation,
    MoziaApp,
} from '@/types';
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
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/ui/dialog';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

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

export default function AppSettings({
    app,
    keys,
    sessions,
    installations,
}: {
    app: { data: MoziaApp };
    keys: { data: AppKey[] };
    sessions: { data: AppSession[] };
    installations: { data: Installation[] };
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
        { key: 'general', label: 'General Settings', icon: Settings },
        { key: 'keys', label: 'Security & Keys', icon: Key },
        { key: 'sessions', label: 'Sessions & Installations', icon: Monitor },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} – Settings`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <div>
                    <h1 className="text-2xl font-bold">App Settings</h1>
                    <p className="text-muted-foreground">
                        Manage settings for {appData.name}
                    </p>
                </div>

                {/* Tab Navigation */}
                <div className="flex gap-1 rounded-lg border bg-muted/50 p-1">
                    {tabs.map((tab) => (
                        <button
                            key={tab.key}
                            onClick={() => setActiveTab(tab.key)}
                            className={`flex items-center gap-2 rounded-md px-4 py-2 text-sm font-medium transition-colors ${
                                activeTab === tab.key
                                    ? 'bg-background text-foreground shadow-sm'
                                    : 'text-muted-foreground hover:text-foreground'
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
                {activeTab === 'keys' && (
                    <KeysTab app={appData} keys={keys.data} />
                )}
                {activeTab === 'sessions' && (
                    <SessionsTab
                        app={appData}
                        sessions={sessions.data}
                        installations={installations.data}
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
                <CardTitle>General Information</CardTitle>
                <CardDescription>
                    Update your application name and description.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={handleSubmit} className="max-w-lg space-y-4">
                    <div className="space-y-2">
                        <Label htmlFor="app-name">App Name</Label>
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
                            Save Changes
                        </Button>
                        {saved && (
                            <span className="flex items-center gap-1 text-sm text-green-600 dark:text-green-400">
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

function KeysTab({ app, keys }: { app: MoziaApp; keys: AppKey[] }) {
    const [revealedKeys, setRevealedKeys] = useState<Set<number>>(new Set());
    const [copiedKey, setCopiedKey] = useState<number | null>(null);

    function handleReveal(key: AppKey) {
        if (revealedKeys.has(key.id)) {
            setRevealedKeys((prev) => {
                const next = new Set(prev);
                next.delete(key.id);

                return next;
            });

            return;
        }

        // Fetch the full key value via API
        fetch(`/api/apps/${app.id}/keys/${key.id}/show`, {
            method: 'POST',
            headers: apiHeaders(),
            credentials: 'same-origin',
        })
            .then((res) => res.json())
            .then((json) => {
                // Update the key value in the local state
                key.key_value = json.data.key_value;
                setRevealedKeys((prev) => new Set(prev).add(key.id));
            })
            .catch(console.error);
    }

    function handleCopy(key: AppKey) {
        const value = revealedKeys.has(key.id) ? key.key_value : key.key_value;
        navigator.clipboard.writeText(value).then(() => {
            setCopiedKey(key.id);
            setTimeout(() => setCopiedKey(null), 2000);
        });
    }

    function handleRevoke(key: AppKey) {
        if (
            !confirm(
                `Revoke this ${key.key_type_label}? This action cannot be undone.`,
            )
        ) {
            return;
        }

        fetch(`/api/apps/${app.id}/keys/${key.id}/revoke`, {
            method: 'POST',
            headers: apiHeaders(),
            credentials: 'same-origin',
        })
            .then(() => router.reload())
            .catch(console.error);
    }

    function handleRegenerate(key: AppKey) {
        if (
            !confirm(
                `Regenerate this ${key.key_type_label}? The old key will be revoked immediately.`,
            )
        ) {
            return;
        }

        fetch(`/api/apps/${app.id}/keys/${key.id}/regenerate`, {
            method: 'POST',
            headers: apiHeaders(),
            credentials: 'same-origin',
        })
            .then(() => router.reload())
            .catch(console.error);
    }

    return (
        <div className="space-y-4">
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Shield className="size-5" />
                        Application Keys
                    </CardTitle>
                    <CardDescription>
                        These keys are used by SDKs and APIs to authenticate
                        with your app. Keep secret keys safe!
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    <div className="space-y-3">
                        {keys.map((key) => (
                            <div
                                key={key.id}
                                className={`flex items-center justify-between rounded-lg border p-4 ${
                                    key.is_revoked
                                        ? 'bg-muted/50 opacity-50'
                                        : ''
                                }`}
                            >
                                <div className="min-w-0 flex-1">
                                    <div className="flex items-center gap-2">
                                        <span className="text-sm font-medium">
                                            {key.key_type_label}
                                        </span>
                                        {key.is_secret && (
                                            <Badge
                                                variant="destructive"
                                                className="text-[10px]"
                                            >
                                                SECRET
                                            </Badge>
                                        )}
                                        {key.is_master && (
                                            <Badge className="text-[10px]">
                                                MASTER
                                            </Badge>
                                        )}
                                        {key.is_revoked && (
                                            <Badge
                                                variant="outline"
                                                className="text-[10px]"
                                            >
                                                REVOKED
                                            </Badge>
                                        )}
                                        {key.is_expired && (
                                            <Badge
                                                variant="outline"
                                                className="text-[10px] text-orange-500"
                                            >
                                                EXPIRED
                                            </Badge>
                                        )}
                                    </div>
                                    <p className="mt-0.5 text-xs text-muted-foreground">
                                        {key.key_type_description}
                                    </p>
                                    <code className="mt-1 block max-w-md truncate font-mono text-xs text-muted-foreground">
                                        {revealedKeys.has(key.id)
                                            ? key.key_value
                                            : key.key_value}
                                    </code>
                                </div>
                                <div className="ml-4 flex items-center gap-1">
                                    {key.is_secret && !key.is_revoked && (
                                        <Button
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => handleReveal(key)}
                                            title={
                                                revealedKeys.has(key.id)
                                                    ? 'Hide'
                                                    : 'Reveal'
                                            }
                                        >
                                            {revealedKeys.has(key.id) ? (
                                                <EyeOff className="size-4" />
                                            ) : (
                                                <Eye className="size-4" />
                                            )}
                                        </Button>
                                    )}
                                    <Button
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => handleCopy(key)}
                                        title="Copy"
                                    >
                                        {copiedKey === key.id ? (
                                            <Check className="size-4 text-green-500" />
                                        ) : (
                                            <ClipboardCopy className="size-4" />
                                        )}
                                    </Button>
                                    {!key.is_revoked && (
                                        <>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    handleRegenerate(key)
                                                }
                                                title="Regenerate"
                                            >
                                                <RefreshCw className="size-4" />
                                            </Button>
                                            <Button
                                                variant="ghost"
                                                size="sm"
                                                onClick={() =>
                                                    handleRevoke(key)
                                                }
                                                title="Revoke"
                                                className="text-destructive hover:text-destructive"
                                            >
                                                <XCircle className="size-4" />
                                            </Button>
                                        </>
                                    )}
                                </div>
                            </div>
                        ))}
                    </div>
                </CardContent>
            </Card>

            <GenerateKeyDialog appId={app.id} />
        </div>
    );
}

function GenerateKeyDialog({ appId }: { appId: number }) {
    const [open, setOpen] = useState(false);
    const { data, setData, processing } = useForm({
        key_type: 'client_key',
        expires_at: '',
    });

    const keyTypes = [
        { value: 'application_id', label: 'Application ID' },
        { value: 'client_key', label: 'Client Key' },
        { value: 'javascript_key', label: 'JavaScript Key' },
        { value: 'dotnet_key', label: '.NET Key' },
        { value: 'rest_api_key', label: 'REST API Key' },
        { value: 'webhook_key', label: 'Webhook Key' },
        { value: 'file_key', label: 'File Key' },
        { value: 'master_key', label: 'Master Key' },
    ];

    function handleSubmit(e: FormEvent) {
        e.preventDefault();

        const payload: Record<string, unknown> = {
            key_type: data.key_type,
        };

        if (data.expires_at) {
            payload.expires_at = data.expires_at;
        }

        fetch(`/api/apps/${appId}/keys`, {
            method: 'POST',
            headers: apiHeaders(),
            credentials: 'same-origin',
            body: JSON.stringify(payload),
        })
            .then((res) => {
                if (!res.ok) throw new Error('Failed');

                return res.json();
            })
            .then(() => {
                setOpen(false);
                router.reload();
            })
            .catch(console.error);
    }

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <Button>
                    <Key className="size-4" />
                    Generate New Key
                </Button>
            </DialogTrigger>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Generate App Key</DialogTitle>
                    <DialogDescription>
                        Create a new key for your application.
                    </DialogDescription>
                </DialogHeader>
                <form onSubmit={handleSubmit} className="space-y-4">
                    <div className="space-y-2">
                        <Label>Key Type</Label>
                        <select
                            value={data.key_type}
                            onChange={(e) =>
                                setData('key_type', e.target.value)
                            }
                            className="flex h-9 w-full rounded-md border border-input bg-transparent px-3 py-1 text-sm shadow-sm"
                        >
                            {keyTypes.map((kt) => (
                                <option key={kt.value} value={kt.value}>
                                    {kt.label}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="space-y-2">
                        <Label>Expiration (optional)</Label>
                        <Input
                            type="datetime-local"
                            value={data.expires_at}
                            onChange={(e) =>
                                setData('expires_at', e.target.value)
                            }
                        />
                    </div>
                    <Button
                        type="submit"
                        disabled={processing}
                        className="w-full"
                    >
                        Generate Key
                    </Button>
                </form>
            </DialogContent>
        </Dialog>
    );
}

/* ─── Sessions & Installations Tab ───────────────────── */

function SessionsTab({
    app,
    sessions,
    installations,
}: {
    app: MoziaApp;
    sessions: AppSession[];
    installations: Installation[];
}) {
    function handleRevokeSession(session: AppSession) {
        if (!confirm('Revoke this session? The user will be logged out.')) {
            return;
        }

        fetch(`/api/apps/${app.id}/sessions/${session.id}/revoke`, {
            method: 'POST',
            headers: apiHeaders(),
            credentials: 'same-origin',
        })
            .then(() => router.reload())
            .catch(console.error);
    }

    function handleDeleteInstallation(installation: Installation) {
        if (
            !confirm(
                'Remove this installation? Push notifications will stop for this device.',
            )
        ) {
            return;
        }

        fetch(`/api/apps/${app.id}/installations/${installation.id}`, {
            method: 'DELETE',
            headers: apiHeaders(),
            credentials: 'same-origin',
        })
            .then(() => router.reload())
            .catch(console.error);
    }

    return (
        <div className="space-y-6">
            {/* Sessions */}
            <Card>
                <CardHeader>
                    <CardTitle className="flex items-center gap-2">
                        <Monitor className="size-5" />
                        Active Sessions
                    </CardTitle>
                    <CardDescription>
                        {sessions.length} active session
                        {sessions.length !== 1 ? 's' : ''}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {sessions.length === 0 ? (
                        <p className="py-4 text-center text-sm text-muted-foreground">
                            No active sessions.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {sessions.map((session) => (
                                <div
                                    key={session.id}
                                    className="flex items-center justify-between rounded-lg border p-4"
                                >
                                    <div className="flex items-center gap-4">
                                        <div className="flex size-10 items-center justify-center rounded-lg bg-muted">
                                            <Monitor className="size-5 text-muted-foreground" />
                                        </div>
                                        <div>
                                            <p className="text-sm font-medium">
                                                {session.user?.name ??
                                                    `User #${session.user_id}`}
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
                                    <div className="flex items-center gap-2">
                                        {session.is_active ? (
                                            <Badge
                                                variant="outline"
                                                className="border-green-200 text-green-600 dark:border-green-800 dark:text-green-400"
                                            >
                                                Active
                                            </Badge>
                                        ) : (
                                            <Badge variant="outline">
                                                Expired
                                            </Badge>
                                        )}
                                        <Button
                                            variant="destructive"
                                            size="sm"
                                            onClick={() =>
                                                handleRevokeSession(session)
                                            }
                                        >
                                            Revoke
                                        </Button>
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
                        SDK Installations
                    </CardTitle>
                    <CardDescription>
                        {installations.length} registered device
                        {installations.length !== 1 ? 's' : ''}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {installations.length === 0 ? (
                        <p className="py-4 text-center text-sm text-muted-foreground">
                            No installations registered yet.
                        </p>
                    ) : (
                        <div className="space-y-3">
                            {installations.map((installation) => (
                                <div
                                    key={installation.id}
                                    className="flex items-center justify-between rounded-lg border p-4"
                                >
                                    <div className="flex items-center gap-4">
                                        <div className="flex size-10 items-center justify-center rounded-lg bg-muted">
                                            <Smartphone className="size-5 text-muted-foreground" />
                                        </div>
                                        <div>
                                            <p className="flex items-center gap-2 text-sm font-medium">
                                                <Badge variant="secondary">
                                                    {installation.device_type.toUpperCase()}
                                                </Badge>
                                                {installation.user?.name &&
                                                    `· ${installation.user.name}`}
                                            </p>
                                            <code className="block max-w-xs truncate font-mono text-xs text-muted-foreground">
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
                                    <Button
                                        variant="destructive"
                                        size="sm"
                                        onClick={() =>
                                            handleDeleteInstallation(
                                                installation,
                                            )
                                        }
                                    >
                                        <Trash2 className="size-3.5" />
                                    </Button>
                                </div>
                            ))}
                        </div>
                    )}
                </CardContent>
            </Card>
        </div>
    );
}
