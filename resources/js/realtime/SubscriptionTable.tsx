import { X } from 'lucide-react';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';

type Subscription = {
    id: string;
    collection: string;
    channel: string;
};

type SubscriptionTableProps = {
    subscriptions: Subscription[];
    onUnsubscribe: (sub: Subscription) => void;
};

export function SubscriptionTable({
    subscriptions,
    onUnsubscribe,
}: SubscriptionTableProps) {
    if (subscriptions.length === 0) {
        return (
            <div className="rounded-lg border border-dashed p-6 text-center">
                <p className="text-sm text-muted-foreground">
                    No active subscriptions.
                </p>
            </div>
        );
    }

    return (
        <div className="overflow-x-auto rounded-xl border bg-card">
            <table className="w-full text-sm">
                <thead>
                    <tr className="border-b bg-muted/50">
                        <th className="px-4 py-3 text-left font-medium">
                            Subscription ID
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Collection
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Channel
                        </th>
                        <th className="px-4 py-3 text-left font-medium">
                            Actions
                        </th>
                    </tr>
                </thead>
                <tbody>
                    {subscriptions.map((sub) => (
                        <tr key={sub.id} className="border-b">
                            <td className="px-4 py-3 font-mono text-xs">
                                {sub.id}
                            </td>
                            <td className="px-4 py-3">
                                <Badge variant="outline">
                                    {sub.collection}
                                </Badge>
                            </td>
                            <td className="px-4 py-3 font-mono text-xs text-muted-foreground">
                                {sub.channel}
                            </td>
                            <td className="px-4 py-3">
                                <Button
                                    variant="ghost"
                                    size="icon"
                                    onClick={() => onUnsubscribe(sub)}
                                >
                                    <X className="size-4 text-destructive" />
                                </Button>
                            </td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );
}
