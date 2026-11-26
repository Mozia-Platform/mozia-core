import {
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    Check,
    ChevronDown,
    Globe,
    Lock,
    Pencil,
    Trash2,
    X,
} from 'lucide-react';
import { type FormEvent, useCallback, useState } from 'react';
import { toast } from 'sonner';
import type { Collection, CollectionField, MoziaRecord } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuTrigger,
} from '@/ui/dropdown-menu';
import { Input } from '@/ui/input';

type RecordTableProps = {
    records: MoziaRecord[];
    collection?: { data: Collection } | null;
    appId: number;
    collectionId: number;
    sortField?: string | null;
    sortOrder?: 'asc' | 'desc';
    onSort?: (field: string, order: 'asc' | 'desc') => void;
    onRecordClick?: (record: MoziaRecord) => void;
    onRecordUpdated?: (record: MoziaRecord) => void;
    onRecordDeleted?: (recordId: number) => void;
};

export function RecordTable({
    records,
    collection,
    appId,
    collectionId,
    sortField = null,
    sortOrder = 'desc',
    onSort,
    onRecordClick,
    onRecordUpdated,
    onRecordDeleted,
}: RecordTableProps) {
    const [editingCell, setEditingCell] = useState<{
        recordId: number;
        field: string;
    } | null>(null);
    const [editValue, setEditValue] = useState('');
    const [saving, setSaving] = useState(false);
    const [visibleColumns, setVisibleColumns] = useState<Set<string>>(() => {
        const keys = new Set(records.flatMap((r) => Object.keys(r.data)));
        return keys.size > 0 ? keys : new Set();
    });

    const collectionData = collection?.data;
    const schemaFields = collectionData?.schema?.fields ?? [];
    const schemaMap = new Map(
        schemaFields.map((f: CollectionField) => [f.name, f]),
    );

    const allKeys = Array.from(
        new Set(records.flatMap((r) => Object.keys(r.data))),
    ).sort();
    const displayKeys =
        visibleColumns.size > 0
            ? allKeys.filter((k) => visibleColumns.has(k))
            : allKeys;

    const toggleColumn = useCallback(
        (key: string) => {
            setVisibleColumns((prev) => {
                const next = new Set(prev);
                if (next.has(key)) {
                    next.delete(key);
                } else {
                    next.add(key);
                }
                return next.size > 0 ? next : new Set(allKeys);
            });
        },
        [allKeys],
    );

    const handleStartEdit = useCallback(
        (record: MoziaRecord, field: string) => {
            const val = record.data[field];
            setEditingCell({ recordId: record.id, field });
            setEditValue(
                typeof val === 'object'
                    ? JSON.stringify(val)
                    : String(val ?? ''),
            );
        },
        [],
    );

    const handleSaveEdit = useCallback(
        async (e: FormEvent) => {
            e.preventDefault();
            if (!editingCell || !onRecordUpdated) return;
            setSaving(true);
            try {
                const { recordsApi } = await import('@/services/api');
                const res = await recordsApi.patch(
                    appId,
                    collectionId,
                    editingCell.recordId,
                    {
                        [editingCell.field]: parseValue(editValue),
                    },
                );
                const updated = (res as { data: MoziaRecord }).data;
                onRecordUpdated(updated);
                setEditingCell(null);
                toast.success('Record updated');
            } catch {
                /* toast from API */
            } finally {
                setSaving(false);
            }
        },
        [editingCell, editValue, appId, collectionId, onRecordUpdated],
    );

    const handleCancelEdit = useCallback(() => {
        setEditingCell(null);
    }, []);

    const handleDelete = useCallback(
        async (record: MoziaRecord) => {
            if (!onRecordDeleted || !confirm(`Delete record #${record.id}?`))
                return;
            try {
                const { recordsApi } = await import('@/services/api');
                await recordsApi.delete(appId, collectionId, record.id);
                onRecordDeleted(record.id);
                toast.success('Record deleted');
            } catch {
                /* toast from API */
            }
        },
        [appId, collectionId, onRecordDeleted],
    );

    const handleSort = useCallback(
        (field: string) => {
            if (!onSort) return;
            const nextOrder =
                sortField === field && sortOrder === 'desc' ? 'asc' : 'desc';
            onSort(field, nextOrder);
        },
        [onSort, sortField, sortOrder],
    );

    if (records.length === 0) {
        return (
            <div className="rounded-xl border border-dashed bg-card px-6 py-10 text-center">
                <p className="font-semibold">No records yet</p>
                <p className="mt-1 text-sm text-muted-foreground">
                    Add the first record with Add record, or create records
                    through the API or an SDK.
                </p>
            </div>
        );
    }

    return (
        <div className="space-y-3">
            <div className="flex items-center justify-between">
                <DropdownMenu>
                    <DropdownMenuTrigger asChild>
                        <Button variant="outline" size="sm">
                            Columns
                            <ChevronDown className="ml-1 size-4" />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" className="max-h-64">
                        {allKeys.map((key) => (
                            <DropdownMenuCheckboxItem
                                key={key}
                                checked={
                                    visibleColumns.size === 0 ||
                                    visibleColumns.has(key)
                                }
                                onCheckedChange={() => toggleColumn(key)}
                            >
                                {key}
                                {schemaMap.has(key) && (
                                    <span className="ml-1 text-xs text-muted-foreground">
                                        ({schemaMap.get(key)!.type})
                                    </span>
                                )}
                            </DropdownMenuCheckboxItem>
                        ))}
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>

            <div className="overflow-x-auto rounded-xl border bg-card">
                <table className="w-full text-sm">
                    <thead className="text-ink-2">
                        <tr className="border-b bg-muted/60">
                            <th className="h-11 px-4 text-right font-semibold">
                                ID
                            </th>
                            {displayKeys.map((key) => (
                                <th
                                    key={key}
                                    className={`h-11 px-4 font-semibold ${
                                        schemaMap.get(key)?.type === 'number'
                                            ? 'text-right'
                                            : 'text-left'
                                    }`}
                                    aria-sort={
                                        sortField === key
                                            ? sortOrder === 'desc'
                                                ? 'descending'
                                                : 'ascending'
                                            : undefined
                                    }
                                >
                                    <button
                                        type="button"
                                        onClick={() =>
                                            onSort ? handleSort(key) : undefined
                                        }
                                        className={`inline-flex items-center gap-1.5 rounded-sm whitespace-nowrap ${
                                            onSort
                                                ? 'cursor-pointer hover:text-foreground'
                                                : ''
                                        }`}
                                    >
                                        {key}
                                        {schemaMap.has(key) && (
                                            <span className="font-mono text-xs font-normal text-muted-foreground">
                                                {schemaMap.get(key)!.type}
                                            </span>
                                        )}
                                        {onSort && (
                                            <span className="text-muted-foreground">
                                                {sortField === key ? (
                                                    sortOrder === 'desc' ? (
                                                        <ArrowDown className="size-3.5" />
                                                    ) : (
                                                        <ArrowUp className="size-3.5" />
                                                    )
                                                ) : (
                                                    <ArrowUpDown className="size-3.5" />
                                                )}
                                            </span>
                                        )}
                                    </button>
                                </th>
                            ))}
                            <th className="h-11 px-4 text-left font-semibold">
                                ACL
                            </th>
                            <th className="h-11 px-4 text-left font-semibold">
                                Created
                            </th>
                            {onRecordDeleted && (
                                <th className="h-11 w-12 px-4">
                                    <span className="sr-only">Actions</span>
                                </th>
                            )}
                        </tr>
                    </thead>
                    <tbody>
                        {records.map((record) => (
                            <tr
                                key={record.id}
                                className={`border-b transition-colors last:border-b-0 hover:bg-accent/70 ${
                                    onRecordClick ? 'cursor-pointer' : ''
                                }`}
                                onClick={() =>
                                    editingCell
                                        ? undefined
                                        : onRecordClick?.(record)
                                }
                            >
                                <td className="h-11 px-4 text-right font-mono text-xs text-muted-foreground">
                                    {record.id}
                                </td>
                                {displayKeys.map((key) => (
                                    <td
                                        key={key}
                                        className={`h-11 max-w-[240px] px-4 py-1.5 ${
                                            schemaMap.get(key)?.type ===
                                            'number'
                                                ? 'text-right'
                                                : ''
                                        }`}
                                    >
                                        {editingCell?.recordId === record.id &&
                                        editingCell?.field === key ? (
                                            <form
                                                onSubmit={handleSaveEdit}
                                                className="flex items-center gap-1"
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                            >
                                                <Input
                                                    value={editValue}
                                                    onChange={(e) =>
                                                        setEditValue(
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="h-8 font-mono text-xs"
                                                    autoFocus
                                                    disabled={saving}
                                                />
                                                <Button
                                                    type="submit"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-8"
                                                    disabled={saving}
                                                >
                                                    <Check className="size-4 text-success" />
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="icon"
                                                    variant="ghost"
                                                    className="size-8"
                                                    onClick={handleCancelEdit}
                                                >
                                                    <X className="size-4" />
                                                </Button>
                                            </form>
                                        ) : (
                                            <div
                                                className={`group flex items-center gap-1 ${
                                                    schemaMap.get(key)?.type ===
                                                    'number'
                                                        ? 'justify-end'
                                                        : ''
                                                }`}
                                                onClick={(e) =>
                                                    e.stopPropagation()
                                                }
                                            >
                                                <span className="truncate">
                                                    {renderCellValue(
                                                        record.data[key],
                                                    )}
                                                </span>
                                                {onRecordUpdated && (
                                                    <button
                                                        type="button"
                                                        onClick={() =>
                                                            handleStartEdit(
                                                                record,
                                                                key,
                                                            )
                                                        }
                                                        className="rounded-sm text-muted-foreground opacity-0 transition-opacity group-hover:opacity-100 hover:text-foreground focus-visible:opacity-100"
                                                        title="Edit"
                                                        aria-label={`Edit ${key} of record ${record.id}`}
                                                    >
                                                        <Pencil className="size-3.5" />
                                                    </button>
                                                )}
                                            </div>
                                        )}
                                    </td>
                                ))}
                                <td className="h-11 px-4">
                                    {record.acl ? (
                                        <Badge variant="warning">
                                            <Lock aria-hidden />
                                            Restricted
                                        </Badge>
                                    ) : (
                                        <Badge variant="neutral">
                                            <Globe aria-hidden />
                                            Public
                                        </Badge>
                                    )}
                                </td>
                                <td className="h-11 px-4 text-xs whitespace-nowrap text-muted-foreground">
                                    {new Date(
                                        record.created_at,
                                    ).toLocaleDateString()}
                                </td>
                                {onRecordDeleted && (
                                    <td className="h-11 px-2">
                                        <Button
                                            variant="ghost"
                                            size="icon"
                                            className="size-8 text-destructive hover:bg-destructive/10 hover:text-destructive"
                                            title="Delete record"
                                            aria-label={`Delete record ${record.id}`}
                                            onClick={(e) => {
                                                e.stopPropagation();
                                                handleDelete(record);
                                            }}
                                        >
                                            <Trash2 className="size-4" />
                                        </Button>
                                    </td>
                                )}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </div>
    );
}

function renderCellValue(value: unknown): string {
    if (value === null || value === undefined) {
        return '—';
    }
    if (typeof value === 'object') {
        return JSON.stringify(value);
    }
    return String(value);
}

function parseValue(str: string): unknown {
    const trimmed = str.trim();
    if (trimmed === '') return null;
    if (trimmed === 'true') return true;
    if (trimmed === 'false') return false;
    if (trimmed === 'null') return null;
    const num = Number(trimmed);
    if (!Number.isNaN(num)) return num;
    try {
        return JSON.parse(trimmed);
    } catch {
        return str;
    }
}
