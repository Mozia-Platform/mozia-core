import { useState } from 'react';
import type { QueryParams } from '@/types';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type QueryBuilderProps = {
    onExecute: (params: QueryParams) => void;
    loading?: boolean;
};

export function QueryBuilder({ onExecute, loading }: QueryBuilderProps) {
    const [where, setWhere] = useState('');
    const [order, setOrder] = useState('-createdAt');
    const [limit, setLimit] = useState('20');
    const [cursor, setCursor] = useState('');

    function handleSubmit(e: React.FormEvent) {
        e.preventDefault();

        const params: QueryParams = {};

        if (where.trim()) {
            try {
                params.where = JSON.parse(where);
            } catch {
                alert('Invalid JSON in where clause');
                return;
            }
        }

        if (order.trim()) params.order = order;
        if (limit) params.limit = Number(limit);
        if (cursor.trim()) {
            params.cursor = cursor;
            params.cursorDirection = 'after';
        }

        onExecute(params);
    }

    return (
        <form onSubmit={handleSubmit} className="space-y-4">
            <div className="space-y-2">
                <Label htmlFor="where">Where (JSON)</Label>
                <textarea
                    id="where"
                    value={where}
                    onChange={(e) => setWhere(e.target.value)}
                    placeholder='{"category": "books", "price": {"$gt": 100}}'
                    className="min-h-[80px] w-full rounded-md border border-input bg-background p-3 font-mono text-sm"
                />
            </div>
            <div className="grid grid-cols-3 gap-3">
                <div className="space-y-2">
                    <Label htmlFor="order">Order</Label>
                    <Input
                        id="order"
                        value={order}
                        onChange={(e) => setOrder(e.target.value)}
                        placeholder="-createdAt"
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="limit">Limit</Label>
                    <Input
                        id="limit"
                        type="number"
                        value={limit}
                        onChange={(e) => setLimit(e.target.value)}
                        min={1}
                        max={1000}
                    />
                </div>
                <div className="space-y-2">
                    <Label htmlFor="cursor">Cursor</Label>
                    <Input
                        id="cursor"
                        value={cursor}
                        onChange={(e) => setCursor(e.target.value)}
                        placeholder="abc123..."
                    />
                </div>
            </div>
            <Button type="submit" disabled={loading}>
                {loading ? 'Querying…' : 'Execute Query'}
            </Button>
        </form>
    );
}
