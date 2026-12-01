import { router } from '@inertiajs/react';
import { CheckCircle2, Loader2, ShieldCheck, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, pushProvidersApi } from '@/services/api';
import type { PushProviderConfig } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardHeader,
    CardTitle,
} from '@/ui/card';
import { EmptyState } from '@/ui/empty-state';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/ui/select';

type Props = {
    appId: number;
    providers: PushProviderConfig[];
    canManage: boolean;
};

function refresh() {
    router.reload({ only: ['providers', 'stats'] });
}

function errorList(err: unknown): string[] {
    if (err instanceof ApiError) {
        if (err.errors) {
            return Object.values(err.errors).flat();
        }
        return [err.message];
    }
    return [err instanceof Error ? err.message : 'Request failed'];
}

export function ProvidersTab({ appId, providers, canManage }: Props) {
    if (!canManage) {
        return (
            <EmptyState
                icon={ShieldCheck}
                title="Provider configuration is restricted"
                description="You need the app update permission to manage push provider credentials."
            />
        );
    }

    return (
        <div className="flex flex-col gap-6">
            <ConfiguredList appId={appId} providers={providers} />
            <div className="grid gap-6 lg:grid-cols-2">
                <FcmForm appId={appId} />
                <ApnsForm appId={appId} />
            </div>
        </div>
    );
}

function ConfiguredList({
    appId,
    providers,
}: {
    appId: number;
    providers: PushProviderConfig[];
}) {
    const [busyId, setBusyId] = useState<number | null>(null);

    if (providers.length === 0) {
        return (
            <Card>
                <CardHeader>
                    <CardTitle className="text-base">
                        Configured providers
                    </CardTitle>
                    <CardDescription>
                        No providers configured yet. Add Firebase (FCM) or Apple
                        (APNs) credentials below. Credentials are stored
                        encrypted and are never shown again.
                    </CardDescription>
                </CardHeader>
            </Card>
        );
    }

    async function toggle(config: PushProviderConfig) {
        setBusyId(config.id);
        try {
            await pushProvidersApi.setEnabled(
                appId,
                config.id,
                !config.enabled,
            );
            toast.success(
                config.enabled ? 'Provider disabled' : 'Provider enabled',
            );
            refresh();
        } catch (err) {
            toast.error(errorList(err)[0]);
        } finally {
            setBusyId(null);
        }
    }

    async function validate(config: PushProviderConfig) {
        setBusyId(config.id);
        try {
            const res = await pushProvidersApi.validate(appId, config.id);
            if (res.data.validated) {
                toast.success('Credentials look valid.');
            } else {
                toast.error(
                    'Validation failed — check the stored credentials.',
                );
            }
            refresh();
        } catch (err) {
            toast.error(errorList(err)[0]);
        } finally {
            setBusyId(null);
        }
    }

    async function remove(config: PushProviderConfig) {
        setBusyId(config.id);
        try {
            await pushProvidersApi.remove(appId, config.id);
            toast.success('Provider removed');
            refresh();
        } catch (err) {
            toast.error(errorList(err)[0]);
        } finally {
            setBusyId(null);
        }
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">
                    Configured providers
                </CardTitle>
                <CardDescription>
                    Credentials are write-only. Validation checks shape and
                    signing only — it does not send a notification.
                </CardDescription>
            </CardHeader>
            <CardContent className="flex flex-col gap-3">
                {providers.map((config) => (
                    <div
                        key={config.id}
                        className="flex flex-col gap-3 rounded-lg border bg-card p-4 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div className="flex flex-col gap-1">
                            <div className="flex items-center gap-2">
                                <span className="font-semibold uppercase">
                                    {config.provider}
                                </span>
                                <Badge variant="outline">
                                    {config.environment}
                                </Badge>
                                {config.enabled ? (
                                    <Badge variant="success">Enabled</Badge>
                                ) : (
                                    <Badge variant="neutral">Disabled</Badge>
                                )}
                                {config.validated_at ? (
                                    <Badge variant="info">Validated</Badge>
                                ) : (
                                    <Badge variant="warning">
                                        Not validated
                                    </Badge>
                                )}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                v{config.version} ·{' '}
                                {Object.entries(config.metadata)
                                    .map(([k, v]) => `${k}: ${v}`)
                                    .join(' · ') || 'no metadata'}
                            </p>
                        </div>
                        <div className="flex shrink-0 flex-wrap gap-2">
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={busyId === config.id}
                                onClick={() => validate(config)}
                            >
                                {busyId === config.id ? (
                                    <Loader2 className="size-4 animate-spin" />
                                ) : (
                                    <CheckCircle2 className="size-4" />
                                )}
                                Validate
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
                                disabled={busyId === config.id}
                                onClick={() => toggle(config)}
                            >
                                {config.enabled ? 'Disable' : 'Enable'}
                            </Button>
                            <Button
                                variant="destructive"
                                size="sm"
                                disabled={busyId === config.id}
                                onClick={() => remove(config)}
                            >
                                <Trash2 className="size-4" />
                                Remove
                            </Button>
                        </div>
                    </div>
                ))}
            </CardContent>
        </Card>
    );
}

function CredentialNotice() {
    return (
        <p className="rounded-md bg-muted px-3 py-2 text-xs text-muted-foreground">
            Secrets are sent once, stored encrypted, and never returned. Saving
            again rotates the credential. Leave this page without saving and
            nothing is sent.
        </p>
    );
}

function FcmForm({ appId }: { appId: number }) {
    const [projectId, setProjectId] = useState('');
    const [clientEmail, setClientEmail] = useState('');
    const [privateKey, setPrivateKey] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);

    async function save(e: React.FormEvent) {
        e.preventDefault();
        setSaving(true);
        setErrors([]);
        try {
            await pushProvidersApi.save(appId, {
                provider: 'fcm',
                environment: 'production',
                metadata: { project_id: projectId },
                credentials: {
                    client_email: clientEmail,
                    private_key: privateKey,
                },
            });
            toast.success('Firebase credentials saved.');
            setProjectId('');
            setClientEmail('');
            setPrivateKey('');
            refresh();
        } catch (err) {
            setErrors(errorList(err));
        } finally {
            setSaving(false);
        }
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">
                    Firebase (FCM HTTP v1)
                </CardTitle>
                <CardDescription>
                    Paste the service-account fields from your Firebase project.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={save} className="flex flex-col gap-4">
                    {errors.length > 0 && (
                        <ul className="list-inside list-disc rounded-md bg-destructive/10 p-3 text-sm text-destructive">
                            {errors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    )}
                    <div className="space-y-2">
                        <Label htmlFor="fcm-project">Project ID</Label>
                        <Input
                            id="fcm-project"
                            value={projectId}
                            onChange={(e) => setProjectId(e.target.value)}
                            placeholder="my-app-12345"
                            required
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="fcm-email">
                            Service account client email
                        </Label>
                        <Input
                            id="fcm-email"
                            value={clientEmail}
                            onChange={(e) => setClientEmail(e.target.value)}
                            placeholder="firebase-adminsdk@my-app.iam.gserviceaccount.com"
                            autoComplete="off"
                            required
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="fcm-key">Private key</Label>
                        <textarea
                            id="fcm-key"
                            value={privateKey}
                            onChange={(e) => setPrivateKey(e.target.value)}
                            placeholder="-----BEGIN PRIVATE KEY-----"
                            autoComplete="off"
                            spellCheck={false}
                            className="min-h-[96px] w-full rounded-md border border-input bg-background p-3 font-mono text-xs"
                            required
                        />
                    </div>
                    <CredentialNotice />
                    <Button type="submit" disabled={saving} className="w-fit">
                        {saving && <Loader2 className="size-4 animate-spin" />}
                        Save Firebase credentials
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}

function ApnsForm({ appId }: { appId: number }) {
    const [teamId, setTeamId] = useState('');
    const [keyId, setKeyId] = useState('');
    const [bundleId, setBundleId] = useState('');
    const [environment, setEnvironment] = useState<'sandbox' | 'production'>(
        'production',
    );
    const [p8Key, setP8Key] = useState('');
    const [saving, setSaving] = useState(false);
    const [errors, setErrors] = useState<string[]>([]);

    async function save(e: React.FormEvent) {
        e.preventDefault();
        setSaving(true);
        setErrors([]);
        try {
            await pushProvidersApi.save(appId, {
                provider: 'apns',
                environment,
                metadata: {
                    team_id: teamId,
                    key_id: keyId,
                    bundle_id: bundleId,
                },
                credentials: { p8_key: p8Key },
            });
            toast.success('Apple credentials saved.');
            setTeamId('');
            setKeyId('');
            setBundleId('');
            setP8Key('');
            refresh();
        } catch (err) {
            setErrors(errorList(err));
        } finally {
            setSaving(false);
        }
    }

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">Apple (APNs)</CardTitle>
                <CardDescription>
                    Token-based auth. Use your APNs signing key (.p8) with its
                    key and team IDs.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={save} className="flex flex-col gap-4">
                    {errors.length > 0 && (
                        <ul className="list-inside list-disc rounded-md bg-destructive/10 p-3 text-sm text-destructive">
                            {errors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    )}
                    <div className="grid grid-cols-2 gap-3">
                        <div className="space-y-2">
                            <Label htmlFor="apns-team">Team ID</Label>
                            <Input
                                id="apns-team"
                                value={teamId}
                                onChange={(e) => setTeamId(e.target.value)}
                                placeholder="A1B2C3D4E5"
                                required
                            />
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="apns-key-id">Key ID</Label>
                            <Input
                                id="apns-key-id"
                                value={keyId}
                                onChange={(e) => setKeyId(e.target.value)}
                                placeholder="ABC123DEFG"
                                required
                            />
                        </div>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="apns-bundle">
                            Application topic (bundle ID)
                        </Label>
                        <Input
                            id="apns-bundle"
                            value={bundleId}
                            onChange={(e) => setBundleId(e.target.value)}
                            placeholder="com.example.app"
                            required
                        />
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="apns-env">Environment</Label>
                        <Select
                            value={environment}
                            onValueChange={(v) =>
                                setEnvironment(v as 'sandbox' | 'production')
                            }
                        >
                            <SelectTrigger id="apns-env">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="production">
                                    Production
                                </SelectItem>
                                <SelectItem value="sandbox">Sandbox</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>
                    <div className="space-y-2">
                        <Label htmlFor="apns-p8">Signing key (.p8)</Label>
                        <textarea
                            id="apns-p8"
                            value={p8Key}
                            onChange={(e) => setP8Key(e.target.value)}
                            placeholder="-----BEGIN PRIVATE KEY-----"
                            autoComplete="off"
                            spellCheck={false}
                            className="min-h-[96px] w-full rounded-md border border-input bg-background p-3 font-mono text-xs"
                            required
                        />
                    </div>
                    <CredentialNotice />
                    <Button type="submit" disabled={saving} className="w-fit">
                        {saving && <Loader2 className="size-4 animate-spin" />}
                        Save Apple credentials
                    </Button>
                </form>
            </CardContent>
        </Card>
    );
}
