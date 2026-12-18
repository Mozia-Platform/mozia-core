import { Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, functionsRuntimeApi } from '@/services/api';
import type { MoziaFunction } from '@/types';
import { Button } from '@/ui/button';
import { Checkbox } from '@/ui/checkbox';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { Modal } from '@/ui/modal';
import { INVOKE_AUTH_MODES, invokeAuthLabel } from './functionStatus';

type Props = {
    appId: number;
    open: boolean;
    onClose: () => void;
    /** Present when editing config; absent when creating. */
    func?: MoziaFunction | null;
    onSaved: () => void;
};

export function FunctionForm({ appId, open, onClose, func, onSaved }: Props) {
    const editing = Boolean(func);

    const [name, setName] = useState(func?.name ?? '');
    const [description, setDescription] = useState(func?.description ?? '');
    const [timeoutMs, setTimeoutMs] = useState<string>(
        func?.timeout_ms != null ? String(func.timeout_ms) : '',
    );
    const [memoryMb, setMemoryMb] = useState<string>(
        func?.memory_mb != null ? String(func.memory_mb) : '',
    );
    const [maxConcurrency, setMaxConcurrency] = useState<string>(
        func?.max_concurrency != null ? String(func.max_concurrency) : '',
    );
    const [allowNet, setAllowNet] = useState(func?.allow_net ?? false);
    const [invokeAuth, setInvokeAuth] = useState<string[]>(
        func?.invoke_auth?.length ? func.invoke_auth : ['server'],
    );
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [saving, setSaving] = useState(false);

    function fieldError(field: string): string | null {
        return errors[field]?.[0] ?? null;
    }

    function toggleAuth(mode: string, on: boolean) {
        setInvokeAuth((prev) =>
            on ? [...new Set([...prev, mode])] : prev.filter((m) => m !== mode),
        );
    }

    async function submit(e: React.FormEvent) {
        e.preventDefault();
        setErrors({});

        const config = {
            description: description.trim() || null,
            timeout_ms: timeoutMs.trim() === '' ? undefined : Number(timeoutMs),
            memory_mb: memoryMb.trim() === '' ? undefined : Number(memoryMb),
            max_concurrency:
                maxConcurrency.trim() === ''
                    ? undefined
                    : Number(maxConcurrency),
            invoke_auth: invokeAuth,
            allow_net: allowNet,
        };

        setSaving(true);
        try {
            if (editing && func) {
                // The name is immutable; it is never sent on update.
                await functionsRuntimeApi.update(appId, func.id, config);
                toast.success('Function updated.');
            } else {
                await functionsRuntimeApi.create(appId, {
                    ...config,
                    name: name.trim(),
                });
                toast.success('Function created. Deploy a revision to run it.');
            }
            onSaved();
            onClose();
        } catch (err) {
            if (err instanceof ApiError && err.errors) {
                setErrors(err.errors);
            } else if (err instanceof ApiError) {
                toast.error(err.message);
            } else {
                toast.error('Could not save the function.');
            }
        } finally {
            setSaving(false);
        }
    }

    return (
        <Modal
            open={open}
            onOpenChange={(next) => {
                if (!next) {
                    onClose();
                }
            }}
            title={editing ? 'Edit function' : 'New function'}
            description="Functions run your JavaScript out-of-process in an isolated sandbox. Set the runtime limits and who may invoke it; deploy the code as a revision afterwards."
        >
            <form onSubmit={submit} className="flex flex-col gap-4">
                <div className="space-y-2">
                    <Label htmlFor="fn-name">Name</Label>
                    {editing ? (
                        <Input id="fn-name" value={name} disabled readOnly />
                    ) : (
                        <Input
                            id="fn-name"
                            value={name}
                            onChange={(e) => setName(e.target.value)}
                            placeholder="resize-avatar"
                            autoComplete="off"
                            spellCheck={false}
                        />
                    )}
                    <p className="text-xs text-muted-foreground">
                        {editing
                            ? 'The name cannot be changed. Delete and recreate the function to rename it.'
                            : 'Letters, numbers, hyphen and underscore. Unique within the app.'}
                    </p>
                    {fieldError('name') && (
                        <p className="text-sm text-destructive">
                            {fieldError('name')}
                        </p>
                    )}
                </div>

                <div className="space-y-2">
                    <Label htmlFor="fn-description">
                        Description (optional)
                    </Label>
                    <Input
                        id="fn-description"
                        value={description}
                        onChange={(e) => setDescription(e.target.value)}
                        placeholder="Resize an uploaded avatar"
                        maxLength={500}
                    />
                    {fieldError('description') && (
                        <p className="text-sm text-destructive">
                            {fieldError('description')}
                        </p>
                    )}
                </div>

                <div className="grid gap-4 sm:grid-cols-3">
                    <div className="space-y-2">
                        <Label htmlFor="fn-timeout">Timeout (ms)</Label>
                        <Input
                            id="fn-timeout"
                            type="number"
                            value={timeoutMs}
                            onChange={(e) => setTimeoutMs(e.target.value)}
                            placeholder="5000"
                            min={100}
                        />
                        {fieldError('timeout_ms') && (
                            <p className="text-sm text-destructive">
                                {fieldError('timeout_ms')}
                            </p>
                        )}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="fn-memory">Memory (MB)</Label>
                        <Input
                            id="fn-memory"
                            type="number"
                            value={memoryMb}
                            onChange={(e) => setMemoryMb(e.target.value)}
                            placeholder="128"
                            min={16}
                        />
                        {fieldError('memory_mb') && (
                            <p className="text-sm text-destructive">
                                {fieldError('memory_mb')}
                            </p>
                        )}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="fn-concurrency">Concurrency</Label>
                        <Input
                            id="fn-concurrency"
                            type="number"
                            value={maxConcurrency}
                            onChange={(e) => setMaxConcurrency(e.target.value)}
                            placeholder="5"
                            min={1}
                        />
                        {fieldError('max_concurrency') && (
                            <p className="text-sm text-destructive">
                                {fieldError('max_concurrency')}
                            </p>
                        )}
                    </div>
                </div>

                <div className="space-y-2">
                    <Label>Who may invoke</Label>
                    <div className="flex flex-col gap-2">
                        {INVOKE_AUTH_MODES.map((mode) => (
                            <label
                                key={mode}
                                htmlFor={`fn-auth-${mode}`}
                                className="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    id={`fn-auth-${mode}`}
                                    checked={invokeAuth.includes(mode)}
                                    onCheckedChange={(c) =>
                                        toggleAuth(mode, c === true)
                                    }
                                />
                                <span>{invokeAuthLabel(mode)}</span>
                            </label>
                        ))}
                    </div>
                    <p className="text-xs text-muted-foreground">
                        App-user invocation is only ever allowed for an
                        authenticated app user, never the public.
                    </p>
                    {fieldError('invoke_auth') && (
                        <p className="text-sm text-destructive">
                            {fieldError('invoke_auth')}
                        </p>
                    )}
                </div>

                <div className="space-y-2">
                    <label
                        htmlFor="fn-allow-net"
                        className="flex items-start gap-2 text-sm"
                    >
                        <Checkbox
                            id="fn-allow-net"
                            checked={allowNet}
                            onCheckedChange={(c) => setAllowNet(c === true)}
                        />
                        <span>
                            Allow scoped Core API access
                            <span className="block text-xs text-muted-foreground">
                                When enabled, the sandbox receives a
                                short-lived, function-scoped token and egress is
                                allowlisted to the Core API host only.
                                Everything else stays default-deny.
                            </span>
                        </span>
                    </label>
                    {fieldError('allow_net') && (
                        <p className="text-sm text-destructive">
                            {fieldError('allow_net')}
                        </p>
                    )}
                </div>

                <div className="flex justify-end gap-2 pt-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={onClose}
                        disabled={saving}
                    >
                        Cancel
                    </Button>
                    <Button type="submit" disabled={saving}>
                        {saving && <Loader2 className="size-4 animate-spin" />}
                        {editing ? 'Save changes' : 'Create function'}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}
