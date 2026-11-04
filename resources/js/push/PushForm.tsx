import { Send } from 'lucide-react';
import { useState } from 'react';
import { pushApi } from '@/services/api';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type PushFormProps = {
    appId: number;
};

export function PushForm({ appId }: PushFormProps) {
    const [title, setTitle] = useState('');
    const [body, setBody] = useState('');
    const [userIds, setUserIds] = useState('');
    const [dataJson, setDataJson] = useState('');
    const [sending, setSending] = useState(false);
    const [result, setResult] = useState<string | null>(null);

    async function handleSend(e: React.FormEvent) {
        e.preventDefault();
        setSending(true);
        setResult(null);

        try {
            const payload: Record<string, unknown> = {
                title,
                body,
            };

            if (userIds.trim()) {
                payload.user_ids = userIds
                    .split(',')
                    .map((id) => Number(id.trim()))
                    .filter(Boolean);
            }

            if (dataJson.trim()) {
                payload.data = JSON.parse(dataJson);
            }

            const res = await pushApi.send(
                appId,
                payload as Parameters<typeof pushApi.send>[1],
            );
            setResult(res.data.message);
            setTitle('');
            setBody('');
        } catch (err) {
            setResult(err instanceof Error ? err.message : 'Failed to send');
        } finally {
            setSending(false);
        }
    }

    return (
        <form onSubmit={handleSend} className="space-y-4">
            <div className="grid grid-cols-2 gap-4">
                <div className="space-y-2">
                    <Label htmlFor="push-title">Title</Label>
                    <Input
                        id="push-title"
                        value={title}
                        onChange={(e) => setTitle(e.target.value)}
                        placeholder="Notification title"
                        required
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="push-user-ids">
                        User IDs (comma-separated, optional)
                    </Label>
                    <Input
                        id="push-user-ids"
                        value={userIds}
                        onChange={(e) => setUserIds(e.target.value)}
                        placeholder="1, 2, 3"
                    />
                </div>
            </div>
            <div className="space-y-2">
                <Label htmlFor="push-body">Body</Label>
                <textarea
                    id="push-body"
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                    placeholder="Notification body text"
                    className="min-h-[60px] w-full rounded-md border border-input bg-background p-3 text-sm"
                    required
                />
            </div>
            <div className="space-y-2">
                <Label htmlFor="push-data">Custom Data (JSON, optional)</Label>
                <textarea
                    id="push-data"
                    value={dataJson}
                    onChange={(e) => setDataJson(e.target.value)}
                    placeholder='{"action": "open_chat", "chat_id": 42}'
                    className="min-h-[60px] w-full rounded-md border border-input bg-background p-3 font-mono text-sm"
                />
            </div>
            <div className="flex items-center gap-3">
                <Button type="submit" disabled={sending}>
                    <Send className="size-4" />
                    {sending ? 'Sending…' : 'Send Push'}
                </Button>
                {result && (
                    <span className="text-sm text-muted-foreground">
                        {result}
                    </span>
                )}
            </div>
        </form>
    );
}
