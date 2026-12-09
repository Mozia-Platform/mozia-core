import { Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { ApiError, webhooksApi } from '@/services/api';
import type { WebhookCollectionOption, WebhookSubscription } from '@/types';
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

type Props = {
    appId: number;
    open: boolean;
    onClose: () => void;
    /** Present when editing; absent when creating. */
    subscription?: WebhookSubscription | null;
    collections: WebhookCollectionOption[];
    eventTypes: string[];
    /** Called after a successful create with the one-time secret, so the parent can reveal it. */
    onCreated: (secret: string, secretVersion: number) => void;
    onSaved: () => void;
};

const NO_COLLECTION = '__all__';

/** Humanize an event type string, e.g. "record.created" → "Record created". */
function eventLabel(type: string): string {
    const pretty = type.replace(/\./g, ' ').replace(/_/g, ' ');
    return pretty.charAt(0).toUpperCase() + pretty.slice(1);
}

export function SubscriptionForm({
    appId,
    open,
    onClose,
    subscription,
    collections,
    eventTypes,
    onCreated,
    onSaved,
}: Props) {
    const editing = Boolean(subscription);

    const [name, setName] = useState(subscription?.name ?? '');
    const [url, setUrl] = useState(subscription?.url ?? '');
    const [events, setEvents] = useState<string[]>(subscription?.events ?? []);
    const [collectionId, setCollectionId] = useState<string>(
        subscription?.collection_id != null
            ? String(subscription.collection_id)
            : NO_COLLECTION,
    );
    const [errors, setErrors] = useState<Record<string, string[]>>({});
    const [saving, setSaving] = useState(false);

    function toggleEvent(type: string, checked: boolean) {
        setEvents((prev) =>
            checked ? [...prev, type] : prev.filter((e) => e !== type),
        );
    }

    function fieldError(field: string): string | null {
        return errors[field]?.[0] ?? null;
    }

    async function submit(e: React.FormEvent) {
        e.preventDefault();
        setErrors({});

        const payload = {
            name: name.trim() || null,
            url: url.trim(),
            events,
            collection_id:
                collectionId === NO_COLLECTION ? null : Number(collectionId),
        };

        setSaving(true);
        try {
            if (editing && subscription) {
                await webhooksApi.update(appId, subscription.id, payload);
                toast.success('Webhook updated.');
                onSaved();
            } else {
                const res = await webhooksApi.create(appId, payload);
                toast.success('Webhook created.');
                onCreated(
                    res.data.signing_secret,
                    res.data.subscription.secret_version,
                );
            }
            onClose();
        } catch (err) {
            if (err instanceof ApiError && err.errors) {
                setErrors(err.errors);
            } else if (err instanceof ApiError) {
                toast.error(err.message);
            } else {
                toast.error('Could not save the webhook.');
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
            title={editing ? 'Edit webhook' : 'New webhook'}
            description="Mozia signs every delivery with your secret and POSTs the event envelope to this URL."
        >
            <form onSubmit={submit} className="flex flex-col gap-4">
                <div className="space-y-2">
                    <Label htmlFor="wh-name">Name (optional)</Label>
                    <Input
                        id="wh-name"
                        value={name}
                        onChange={(e) => setName(e.target.value)}
                        placeholder="Orders sync"
                        maxLength={255}
                    />
                    {fieldError('name') && (
                        <p className="text-sm text-destructive">
                            {fieldError('name')}
                        </p>
                    )}
                </div>

                <div className="space-y-2">
                    <Label htmlFor="wh-url">Endpoint URL</Label>
                    <Input
                        id="wh-url"
                        value={url}
                        onChange={(e) => setUrl(e.target.value)}
                        placeholder="https://example.com/webhooks/mozia"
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

                <fieldset className="space-y-2">
                    <legend className="text-sm font-semibold">Events</legend>
                    <div className="grid gap-2 rounded-lg border p-3 sm:grid-cols-2">
                        {eventTypes.map((type) => {
                            const id = `wh-event-${type}`;
                            return (
                                <label
                                    key={type}
                                    htmlFor={id}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <Checkbox
                                        id={id}
                                        checked={events.includes(type)}
                                        onCheckedChange={(c) =>
                                            toggleEvent(type, c === true)
                                        }
                                    />
                                    <span>{eventLabel(type)}</span>
                                    <code className="font-mono text-xs text-muted-foreground">
                                        {type}
                                    </code>
                                </label>
                            );
                        })}
                    </div>
                    {fieldError('events') && (
                        <p className="text-sm text-destructive">
                            {fieldError('events')}
                        </p>
                    )}
                </fieldset>

                <div className="space-y-2">
                    <Label htmlFor="wh-collection">Collection scope</Label>
                    <Select
                        value={collectionId}
                        onValueChange={setCollectionId}
                    >
                        <SelectTrigger id="wh-collection">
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
                        Limit record events to a single collection, or leave as
                        all collections.
                    </p>
                    {fieldError('collection_id') && (
                        <p className="text-sm text-destructive">
                            {fieldError('collection_id')}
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
                        {saving && (
                            <Loader2 className="size-4 animate-spin" />
                        )}
                        {editing ? 'Save changes' : 'Create webhook'}
                    </Button>
                </div>
            </form>
        </Modal>
    );
}
