import { KeyRound, Loader2, Trash2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, functionsRuntimeApi } from '@/services/api';
import type { MoziaFunction } from '@/types';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type Props = {
    appId: number;
    func: MoziaFunction;
};

function err(e: unknown, fallback: string): string {
    return e instanceof ApiError ? e.message : fallback;
}

/**
 * Secrets are WRITE-ONLY: the API never returns a secret value after it is set, so there is nothing to
 * list or reveal here. You set a value by name (encrypted, injected only into the sandbox) or delete it
 * by name. The value field is cleared the moment it is sent.
 */
export function SecretsPanel({ appId, func }: Props) {
    const [name, setName] = useState('');
    const [value, setValue] = useState('');
    const [saving, setSaving] = useState(false);

    const [deleteName, setDeleteName] = useState('');
    const [deleting, setDeleting] = useState(false);

    async function setSecret() {
        if (name.trim() === '' || value === '') {
            toast.error('Enter both a secret name and a value.');
            return;
        }
        setSaving(true);
        try {
            const res = await functionsRuntimeApi.setSecret(
                appId,
                func.id,
                name.trim(),
                value,
            );
            toast.success(
                `Secret "${res.data.name}" saved (version ${res.data.secret_version}).`,
            );
            setName('');
            setValue('');
        } catch (e) {
            toast.error(err(e, 'Could not save the secret.'));
        } finally {
            setSaving(false);
        }
    }

    async function removeSecret() {
        if (deleteName.trim() === '') {
            toast.error('Enter the secret name to delete.');
            return;
        }
        setDeleting(true);
        try {
            await functionsRuntimeApi.deleteSecret(
                appId,
                func.id,
                deleteName.trim(),
            );
            toast.success(`Secret "${deleteName.trim()}" deleted.`);
            setDeleteName('');
        } catch (e) {
            toast.error(err(e, 'Could not delete the secret.'));
        } finally {
            setDeleting(false);
        }
    }

    return (
        <section className="space-y-3">
            <div className="flex items-center gap-2">
                <KeyRound className="size-4 text-muted-foreground" />
                <h4 className="text-sm font-semibold">Secrets</h4>
            </div>
            <p className="text-xs text-muted-foreground">
                Secrets are write-only. Their values are encrypted, injected
                into the sandbox at run time, and never shown again — set a new
                value to rotate.
            </p>

            <div className="grid gap-3 sm:grid-cols-[1fr_1fr_auto] sm:items-end">
                <div className="space-y-2">
                    <Label htmlFor={`fn-secret-name-${func.id}`}>Name</Label>
                    <Input
                        id={`fn-secret-name-${func.id}`}
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder="STRIPE_KEY"
                        spellCheck={false}
                        autoComplete="off"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor={`fn-secret-value-${func.id}`}>Value</Label>
                    <Input
                        id={`fn-secret-value-${func.id}`}
                        type="password"
                        value={value}
                        onChange={(e) => setValue(e.target.value)}
                        placeholder="sk_live_…"
                        autoComplete="off"
                    />
                </div>
                <Button onClick={setSecret} disabled={saving} size="sm">
                    {saving && <Loader2 className="size-4 animate-spin" />}
                    Set secret
                </Button>
            </div>

            <div className="grid gap-3 sm:grid-cols-[1fr_auto] sm:items-end">
                <div className="space-y-2">
                    <Label htmlFor={`fn-secret-del-${func.id}`}>
                        Delete by name
                    </Label>
                    <Input
                        id={`fn-secret-del-${func.id}`}
                        value={deleteName}
                        onChange={(e) => setDeleteName(e.target.value)}
                        placeholder="STRIPE_KEY"
                        spellCheck={false}
                        autoComplete="off"
                    />
                </div>
                <Button
                    variant="outline"
                    onClick={removeSecret}
                    disabled={deleting}
                    size="sm"
                >
                    {deleting ? (
                        <Loader2 className="size-4 animate-spin" />
                    ) : (
                        <Trash2 className="size-4 text-destructive" />
                    )}
                    Delete
                </Button>
            </div>
        </section>
    );
}
