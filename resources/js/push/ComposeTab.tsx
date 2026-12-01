import { router } from '@inertiajs/react';
import { Loader2, Send, TriangleAlert } from 'lucide-react';
import { useRef, useState } from 'react';
import { toast } from 'sonner';
import { ApiError, pushApi } from '@/services/api';
import type { PushPayload } from '@/types';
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
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/ui/dialog';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/ui/select';

type TargetMode = 'all' | 'installation' | 'app_user' | 'channel';

type Props = {
    appId: number;
    onSent: () => void;
};

const TIMEZONE =
    Intl.DateTimeFormat().resolvedOptions().timeZone ?? 'local time';

function parseIdList(raw: string): number[] {
    return raw
        .split(',')
        .map((s) => Number(s.trim()))
        .filter((n) => Number.isInteger(n) && n > 0);
}

export function ComposeTab({ appId, onSent }: Props) {
    const [title, setTitle] = useState('');
    const [body, setBody] = useState('');
    const [dataJson, setDataJson] = useState('');
    const [mode, setMode] = useState<TargetMode>('installation');
    const [targetRaw, setTargetRaw] = useState('');
    const [scheduleEnabled, setScheduleEnabled] = useState(false);
    const [scheduledLocal, setScheduledLocal] = useState('');
    const [errors, setErrors] = useState<string[]>([]);
    const [confirmOpen, setConfirmOpen] = useState(false);
    const [sending, setSending] = useState(false);
    // One idempotency key per composed message: a double-click or a retried request collapses to a
    // single send. Regenerated only after a successful send.
    const idempotencyKey = useRef<string>(crypto.randomUUID());

    function buildPayload(): PushPayload | null {
        const errs: string[] = [];
        if (!title.trim()) errs.push('Title is required.');
        if (!body.trim()) errs.push('Body is required.');

        let data: Record<string, unknown> | undefined;
        if (dataJson.trim()) {
            try {
                data = JSON.parse(dataJson);
            } catch {
                errs.push('Custom data must be valid JSON.');
            }
        }

        const payload: PushPayload = {
            title: title.trim(),
            body: body.trim(),
            idempotency_key: idempotencyKey.current,
        };
        if (data) payload.data = data;

        if (mode === 'installation') {
            const ids = parseIdList(targetRaw);
            if (ids.length === 0)
                errs.push('Enter at least one installation ID.');
            payload.installation_ids = ids;
        } else if (mode === 'app_user') {
            const ids = parseIdList(targetRaw);
            if (ids.length === 0) errs.push('Enter at least one user ID.');
            payload.app_user_ids = ids;
        } else if (mode === 'channel') {
            const channels = targetRaw
                .split(',')
                .map((s) => s.trim())
                .filter(Boolean);
            if (channels.length === 0) errs.push('Enter at least one channel.');
            payload.channels = channels;
        } else if (mode === 'all') {
            // Explicit broadcast (B2.1): the server no longer treats missing targeting as "everyone".
            payload.broadcast = true;
        }

        if (scheduleEnabled) {
            if (!scheduledLocal) {
                errs.push('Pick a date and time, or turn off scheduling.');
            } else {
                const when = new Date(scheduledLocal);
                if (Number.isNaN(when.getTime())) {
                    errs.push('Scheduled time is invalid.');
                } else if (when.getTime() <= Date.now()) {
                    errs.push('Scheduled time must be in the future.');
                } else {
                    // Local wall time → absolute ISO instant (timezone-aware).
                    payload.scheduled_at = when.toISOString();
                }
            }
        }

        if (errs.length > 0) {
            setErrors(errs);
            return null;
        }
        setErrors([]);
        return payload;
    }

    function review(e: React.FormEvent) {
        e.preventDefault();
        if (buildPayload()) {
            setConfirmOpen(true);
        }
    }

    async function confirmSend() {
        const payload = buildPayload();
        if (!payload) {
            setConfirmOpen(false);
            return;
        }
        setSending(true);
        try {
            const res = await pushApi.send(appId, payload);
            const scheduled = res.data.status === 'scheduled';
            setConfirmOpen(false);
            // Reset the form and rotate the idempotency key for the next message.
            setTitle('');
            setBody('');
            setDataJson('');
            setTargetRaw('');
            setScheduleEnabled(false);
            setScheduledLocal('');
            idempotencyKey.current = crypto.randomUUID();
            setErrors([]);
            onSent();
            toast.success(
                scheduled
                    ? `Scheduled for ${res.data.deliveries} device(s).`
                    : `Queued for ${res.data.deliveries} device(s).`,
            );
            router.reload({ only: ['notifications', 'stats'] });
        } catch (err) {
            setConfirmOpen(false);
            if (err instanceof ApiError) {
                if (err.status === 409) {
                    setErrors([
                        'This message was already sent (idempotency key reused). Edit the message to send a new one.',
                    ]);
                } else if (err.status === 501) {
                    setErrors([
                        'No enabled push provider is configured for these devices. Configure a provider first.',
                    ]);
                } else if (err.errors) {
                    setErrors(Object.values(err.errors).flat());
                } else {
                    setErrors([err.message]);
                }
            } else {
                setErrors([
                    err instanceof Error ? err.message : 'Failed to send.',
                ]);
            }
        } finally {
            setSending(false);
        }
    }

    const targetSummary =
        mode === 'all'
            ? 'every registered device in this app'
            : mode === 'installation'
              ? `installation(s): ${targetRaw || '—'}`
              : mode === 'app_user'
                ? `app user(s): ${targetRaw || '—'}`
                : `channel(s): ${targetRaw || '—'}`;

    return (
        <Card>
            <CardHeader>
                <CardTitle className="text-base">
                    Compose a notification
                </CardTitle>
                <CardDescription>
                    Provider acceptance is not device delivery. A send is queued
                    and delivered by your worker; status appears in History.
                </CardDescription>
            </CardHeader>
            <CardContent>
                <form onSubmit={review} className="flex flex-col gap-4">
                    {errors.length > 0 && (
                        <ul className="list-inside list-disc rounded-md bg-destructive/10 p-3 text-sm text-destructive">
                            {errors.map((msg, i) => (
                                <li key={i}>{msg}</li>
                            ))}
                        </ul>
                    )}

                    <div className="space-y-2">
                        <Label htmlFor="compose-title">Title</Label>
                        <Input
                            id="compose-title"
                            value={title}
                            onChange={(e) => setTitle(e.target.value)}
                            maxLength={255}
                            required
                        />
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="compose-body">Body</Label>
                        <textarea
                            id="compose-body"
                            value={body}
                            onChange={(e) => setBody(e.target.value)}
                            maxLength={4096}
                            className="min-h-[72px] w-full rounded-md border border-input bg-background p-3 text-sm"
                            required
                        />
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="compose-mode">Target</Label>
                            <Select
                                value={mode}
                                onValueChange={(v) => {
                                    setMode(v as TargetMode);
                                    setTargetRaw('');
                                }}
                            >
                                <SelectTrigger id="compose-mode">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="installation">
                                        Specific installations
                                    </SelectItem>
                                    <SelectItem value="app_user">
                                        App users
                                    </SelectItem>
                                    <SelectItem value="channel">
                                        Channels (device types)
                                    </SelectItem>
                                    <SelectItem value="all">
                                        All devices
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        {mode !== 'all' && (
                            <div className="space-y-2">
                                <Label htmlFor="compose-target">
                                    {mode === 'channel'
                                        ? 'Channels (comma-separated)'
                                        : 'IDs (comma-separated)'}
                                </Label>
                                <Input
                                    id="compose-target"
                                    value={targetRaw}
                                    onChange={(e) =>
                                        setTargetRaw(e.target.value)
                                    }
                                    placeholder={
                                        mode === 'channel'
                                            ? 'ios, android'
                                            : '1, 2, 3'
                                    }
                                />
                            </div>
                        )}
                    </div>

                    <div className="space-y-2">
                        <Label htmlFor="compose-data">
                            Custom data (JSON, optional)
                        </Label>
                        <textarea
                            id="compose-data"
                            value={dataJson}
                            onChange={(e) => setDataJson(e.target.value)}
                            placeholder='{"screen": "orders", "id": 42}'
                            spellCheck={false}
                            className="min-h-[60px] w-full rounded-md border border-input bg-background p-3 font-mono text-xs"
                        />
                    </div>

                    <div className="flex flex-col gap-2 rounded-lg border p-3">
                        <label className="flex items-center gap-2 text-sm font-medium">
                            <input
                                type="checkbox"
                                checked={scheduleEnabled}
                                onChange={(e) =>
                                    setScheduleEnabled(e.target.checked)
                                }
                                className="size-4"
                            />
                            Schedule for later
                        </label>
                        {scheduleEnabled && (
                            <div className="space-y-2">
                                <Input
                                    type="datetime-local"
                                    value={scheduledLocal}
                                    onChange={(e) =>
                                        setScheduledLocal(e.target.value)
                                    }
                                    aria-label="Scheduled date and time"
                                />
                                <p className="text-xs text-muted-foreground">
                                    Interpreted in your timezone ({TIMEZONE}).
                                </p>
                            </div>
                        )}
                    </div>

                    <Button type="submit" className="w-fit" disabled={sending}>
                        <Send className="size-4" />
                        Review and send
                    </Button>
                </form>
            </CardContent>

            <Dialog open={confirmOpen} onOpenChange={setConfirmOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Confirm send</DialogTitle>
                        <DialogDescription>
                            This will {scheduleEnabled ? 'schedule' : 'queue'} a
                            notification to {targetSummary}.
                        </DialogDescription>
                    </DialogHeader>
                    {mode === 'all' && (
                        <div className="flex items-start gap-2 rounded-md bg-warning-soft/60 p-3 text-sm text-warning">
                            <TriangleAlert className="mt-0.5 size-4 shrink-0" />
                            This is a broadcast to every device in the app and
                            cannot be undone once providers accept it.
                        </div>
                    )}
                    <DialogFooter>
                        <Button
                            variant="outline"
                            onClick={() => setConfirmOpen(false)}
                            disabled={sending}
                        >
                            Cancel
                        </Button>
                        <Button onClick={confirmSend} disabled={sending}>
                            {sending && (
                                <Loader2 className="size-4 animate-spin" />
                            )}
                            {scheduleEnabled ? 'Schedule' : 'Send now'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}
