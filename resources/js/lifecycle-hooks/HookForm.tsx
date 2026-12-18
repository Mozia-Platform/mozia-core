import { Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, lifecycleHooksApi } from '@/services/api';
import type { LifecycleHook, LifecycleHookCollectionOption } from '@/types';
import { Button } from '@/ui/button';
import { Checkbox } from '@/ui/checkbox';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { Modal } from '@/ui/modal';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/ui/select';
import { eventLabel, isBeforeEvent } from './hookStatus';

type Props = {
    appId: number;
    open: boolean;
    onClose: () => void;
    /** Present when editing; absent when creating. */
    hook?: LifecycleHook | null;
    collections: LifecycleHookCollectionOption[];
    events: string[];
    /** Called after a successful create with the one-time secret, so the parent can reveal it. */
    onCreated: (secret: string, secretVersion: number) => void;
    onSaved: () => void;
};

const NO_COLLECTION = '__all__';

export function HookForm({
    appId,
    open,
    onClose,
    hook,
    collections,
    events,
    onCreated,
    onSaved,
}: Props) {
    const editing = Boolean(hook);

    const [event, setEvent] = useState<string>(hook?.event ?? events[0]);
    const [url, setUrl] = useState(hook?.url ?? '');
    const [priority, setPriority] = useState<string>(
        hook ? String(hook.priority) : '0',
    );
    const [timeoutMs, setTimeoutMs] = useState<string>(
        hook?.timeout_ms != null ? String(hook.timeout_ms) : '',
    );
    const [transformAllowed, setTransformAllowed] = useState(
        hook?.transform_allowed ?? false,
    );
    const [description, setDescription] = useState(hook?.description ?? '');
    const [collectionId, setCollectionId] = useState<string>(
        hook?.collection_id != null
            ? String(hook.collection_id)
            : NO_COLLECTION,
    );
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [saving, setSaving] = useState(false);

    // transform_allowed is a before-only capability; the server rejects it on an after event.
    const beforeEvent = isBeforeEvent(event);

    function fieldError(field: string): string | null {
        return errors[field]?.[0] ?? null;
    }

    async function submit(e: React.FormEvent) {
        e.preventDefault();
        setErrors({});

        const base = {
            url: url.trim(),
            collection_id:
                collectionId === NO_COLLECTION ? null : Number(collectionId),
            priority: Number(priority) || 0,
            timeout_ms: timeoutMs.trim() === '' ? null : Number(timeoutMs),
            transform_allowed: beforeEvent ? transformAllowed : false,
            description: description.trim() || null,
        };

        setSaving(true);
        try {
            if (editing && hook) {
                // The event is immutable; it is never sent on update.
                await lifecycleHooksApi.update(appId, hook.id, base);
                toast.success('Lifecycle hook updated.');
                onSaved();
            } else {
                const res = await lifecycleHooksApi.create(appId, {
                    ...base,
                    event,
                });
                toast.success('Lifecycle hook created.');
                onCreated(res.data.secret, res.data.hook.secret_version);
            }
            onClose();
        } catch (err) {
            if (err instanceof ApiError && err.errors) {
                setErrors(err.errors);
            } else if (err instanceof ApiError) {
                toast.error(err.message);
            } else {
                toast.error('Could not save the lifecycle hook.');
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
            title={editing ? 'Edit lifecycle hook' : 'New lifecycle hook'}
            description="Mozia signs every request with your secret and POSTs the lifecycle envelope to this URL. A before hook can allow, reject or transform the write; an after hook is notified post-commit."
        >
            <form onSubmit={submit} className="flex flex-col gap-4">
                <div className="space-y-2">
                    <Label htmlFor="lh-event">Event</Label>
                    {editing ? (
                        <Input
                            id="lh-event"
                            value={eventLabel(event)}
                            disabled
                            readOnly
                        />
                    ) : (
                        <Select value={event} onValueChange={setEvent}>
                            <SelectTrigger id="lh-event">
                                <SelectValue />
                            </SelectTrigger>
                            <SelectContent>
                                {events.map((type) => (
                                    <SelectItem key={type} value={type}>
                                        <span className="flex items-center gap-2">
                                            {eventLabel(type)}
                                            <code className="font-mono text-xs text-muted-foreground">
                                                {type}
                                            </code>
                                        </span>
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    )}
                    {editing && (
                        <p className="text-xs text-muted-foreground">
                            The event cannot be changed. Delete and recreate the
                            hook to target a different event.
                        </p>
                    )}
                    {fieldError('event') && (
                        <p className="text-sm text-destructive">
                            {fieldError('event')}
                        </p>
                    )}
                </div>

                <div className="space-y-2">
                    <Label htmlFor="lh-url">Endpoint URL</Label>
                    <Input
                        id="lh-url"
                        value={url}
                        onChange={(e) => setUrl(e.target.value)}
                        placeholder="https://example.com/hooks/mozia"
                        inputMode="url"
                        autoComplete="off"
                    />
                    <p className="text-xs text-muted-foreground">
                        Must be HTTPS and reach a public host. Private, loopback
                        and metadata addresses are rejected.
                    </p>
                    {fieldError('url') && (
                        <p className="text-sm text-destructive">
                            {fieldError('url')}
                        </p>
                    )}
                </div>

                <div className="space-y-2">
                    <Label htmlFor="lh-collection">Collection scope</Label>
                    <Select
                        value={collectionId}
                        onValueChange={setCollectionId}
                    >
                        <SelectTrigger id="lh-collection">
                            <SelectValue />
                        </SelectTrigger>
                        <SelectContent>
                            <SelectItem value={NO_COLLECTION}>
                                All collections
                            </SelectItem>
                            {collections.map((c) => (
                                <SelectItem key={c.id} value={String(c.id)}>
                                    {c.name}
                                </SelectItem>
                            ))}
                        </SelectContent>
                    </Select>
                    <p className="text-xs text-muted-foreground">
                        Limit the hook to a single collection, or leave as all
                        collections.
                    </p>
                    {fieldError('collection_id') && (
                        <p className="text-sm text-destructive">
                            {fieldError('collection_id')}
                        </p>
                    )}
                </div>

                <div className="grid gap-4 sm:grid-cols-2">
                    <div className="space-y-2">
                        <Label htmlFor="lh-priority">Priority</Label>
                        <Input
                            id="lh-priority"
                            type="number"
                            value={priority}
                            onChange={(e) => setPriority(e.target.value)}
                            min={-32768}
                            max={32767}
                        />
                        <p className="text-xs text-muted-foreground">
                            Lower runs first within an event.
                        </p>
                        {fieldError('priority') && (
                            <p className="text-sm text-destructive">
                                {fieldError('priority')}
                            </p>
                        )}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="lh-timeout">Timeout (ms)</Label>
                        <Input
                            id="lh-timeout"
                            type="number"
                            value={timeoutMs}
                            onChange={(e) => setTimeoutMs(e.target.value)}
                            placeholder="Deployment default"
                            min={1}
                            max={120000}
                        />
                        <p className="text-xs text-muted-foreground">
                            Leave blank to use the deployment default.
                        </p>
                        {fieldError('timeout_ms') && (
                            <p className="text-sm text-destructive">
                                {fieldError('timeout_ms')}
                            </p>
                        )}
                    </div>
                </div>

                {beforeEvent && (
                    <div className="space-y-2">
                        <label
                            htmlFor="lh-transform"
                            className="flex items-start gap-2 text-sm"
                        >
                            <Checkbox
                                id="lh-transform"
                                checked={transformAllowed}
                                onCheckedChange={(c) =>
                                    setTransformAllowed(c === true)
                                }
                            />
                            <span>
                                Allow this before hook to rewrite the write
                                payload
                                <span className="block text-xs text-muted-foreground">
                                    When enabled, a returned{' '}
                                    <code className="font-mono">data</code>{' '}
                                    object replaces the write payload (then
                                    re-validated). Only available on before
                                    events.
                                </span>
                            </span>
                        </label>
                        {fieldError('transform_allowed') && (
                            <p className="text-sm text-destructive">
                                {fieldError('transform_allowed')}
                            </p>
                        )}
                    </div>
                )}

                <div className="space-y-2">
                    <Label htmlFor="lh-description">
                        Description (optional)
                    </Label>
                    <Input
                        id="lh-description"
                        value={description}
                        onChange={(e) => setDescription(e.target.value)}
                        placeholder="Validate orders before create"
                        maxLength={255}
                    />
                    {fieldError('description') && (
                        <p className="text-sm text-destructive">
                            {fieldError('description')}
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
                        {editing ? 'Save changes' : 'Create hook'}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}
