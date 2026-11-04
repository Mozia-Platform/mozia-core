import { Head, Link, router } from '@inertiajs/react';
import { Pencil, Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import AppLayout from '@/layouts/app-layout';
import { collectionsApi } from '@/services/api';
import type { BreadcrumbItem, Collection, MoziaApp } from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
import { Checkbox } from '@/ui/checkbox';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';

type SchemaField = {
    name: string;
    type: string;
    required: boolean;
    indexed: boolean;
    target_collection?: string | null;
    mode?: 'one' | 'many' | null;
    on_delete?: 'restrict' | 'nullify' | 'cascade' | null;
};

export default function CollectionShow({
    app,
    collection,
    relationTargetCollections,
}: {
    app: { data: MoziaApp };
    collection: { data: Collection };
    relationTargetCollections: string[];
}) {
    const appData = app.data;
    const collectionData = collection.data;
    const [isEditing, setIsEditing] = useState(false);
    const [saving, setSaving] = useState(false);
    const [fields, setFields] = useState<SchemaField[]>(
        (collectionData.schema?.fields ?? []).map((f) => ({
            name: f.name,
            type: f.type,
            required: f.required ?? false,
            indexed: f.indexed ?? false,
            target_collection: f.target_collection ?? null,
            mode: f.mode ?? null,
            on_delete: f.on_delete ?? null,
        })),
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Collections',
            href: `/apps/${appData.id}/collections`,
        },
        {
            title: collectionData.name,
            href: `/apps/${appData.id}/collections/${collectionData.id}`,
        },
    ];

    function addField() {
        setFields((prev) => [
            ...prev,
            { name: '', type: 'string', required: false, indexed: false },
        ]);
    }

    function removeField(index: number) {
        setFields((prev) => prev.filter((_, i) => i !== index));
    }

    function updateField(
        index: number,
        key: keyof SchemaField,
        value: string | boolean,
    ) {
        setFields((prev) =>
            prev.map((f, i) => (i === index ? { ...f, [key]: value } : f)),
        );
    }

    async function handleSaveSchema(e: FormEvent) {
        e.preventDefault();
        setSaving(true);
        try {
            await collectionsApi.update(appData.id, collectionData.id, {
                schema: {
                    fields: fields
                        .map((field) => normalizeSchemaField(field))
                        .filter((field) => field.name.trim()),
                },
            });
            setIsEditing(false);
            router.reload();
        } catch (err) {
            console.error(err);
        } finally {
            setSaving(false);
        }
    }

    const FIELD_TYPES = [
        'string',
        'text',
        'number',
        'integer',
        'boolean',
        'array',
        'object',
        'date',
        'relation',
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${collectionData.name} - ${appData.name}`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-6">
                <SectionHeader
                    title={collectionData.name}
                    description={`${collectionData.records_count ?? 0} records`}
                    actions={
                        <Link
                            href={`/apps/${appData.id}/collections/${collectionData.id}/records`}
                        >
                            <Button>View Records</Button>
                        </Link>
                    }
                />

                <Card>
                    <CardHeader>
                        <div className="flex items-center justify-between">
                            <CardTitle>Schema</CardTitle>
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() => setIsEditing(true)}
                            >
                                <Pencil className="size-4" />
                                Edit Schema
                            </Button>
                        </div>
                    </CardHeader>
                    <CardContent>
                        {collectionData.schema?.fields &&
                        collectionData.schema.fields.length > 0 ? (
                            <div className="overflow-x-auto rounded-lg border">
                                <table className="w-full text-sm">
                                    <thead>
                                        <tr className="border-b bg-muted/50">
                                            <th className="px-4 py-2 text-left font-medium">
                                                Field
                                            </th>
                                            <th className="px-4 py-2 text-left font-medium">
                                                Type
                                            </th>
                                            <th className="px-4 py-2 text-left font-medium">
                                                Relation
                                            </th>
                                            <th className="px-4 py-2 text-left font-medium">
                                                Required
                                            </th>
                                            <th className="px-4 py-2 text-left font-medium">
                                                Indexed
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {collectionData.schema.fields.map(
                                            (field) => (
                                                <tr
                                                    key={field.name}
                                                    className="border-b"
                                                >
                                                    <td className="px-4 py-2 font-mono">
                                                        {field.name}
                                                    </td>
                                                    <td className="px-4 py-2">
                                                        <Badge variant="outline">
                                                            {field.type}
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-2">
                                                        {field.type ===
                                                        'relation' ? (
                                                            <div className="flex flex-wrap gap-2">
                                                                <Badge variant="secondary">
                                                                    {field.mode ===
                                                                    'many'
                                                                        ? 'many'
                                                                        : 'one'}
                                                                </Badge>
                                                                <Badge variant="outline">
                                                                    {
                                                                        field.target_collection
                                                                    }
                                                                </Badge>
                                                            </div>
                                                        ) : (
                                                            <span className="text-xs text-muted-foreground">
                                                                -
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-2">
                                                        <Badge
                                                            variant={
                                                                field.required
                                                                    ? 'default'
                                                                    : 'secondary'
                                                            }
                                                        >
                                                            {field.required
                                                                ? 'Yes'
                                                                : 'No'}
                                                        </Badge>
                                                    </td>
                                                    <td className="px-4 py-2">
                                                        <Badge
                                                            variant={
                                                                field.indexed
                                                                    ? 'default'
                                                                    : 'secondary'
                                                            }
                                                        >
                                                            {field.indexed
                                                                ? 'Yes'
                                                                : 'No'}
                                                        </Badge>
                                                    </td>
                                                </tr>
                                            ),
                                        )}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <p className="text-muted-foreground">
                                No schema defined. Records accept any JSON data.
                            </p>
                        )}
                    </CardContent>
                </Card>

                {/* Schema Editor Modal */}
                <Modal
                    open={isEditing}
                    onOpenChange={setIsEditing}
                    title="Edit Schema"
                    description="Define fields, types, and indexes for this collection."
                    className="max-w-2xl"
                >
                    <form onSubmit={handleSaveSchema} className="space-y-4">
                        <div className="max-h-[400px] space-y-3 overflow-y-auto">
                            {fields.map((field, i) => (
                                <div
                                    key={i}
                                    className="flex items-end gap-2 rounded-lg border p-3"
                                >
                                    <div className="flex-1 space-y-1">
                                        <Label className="text-xs">Name</Label>
                                        <Input
                                            value={field.name}
                                            onChange={(e) =>
                                                updateField(
                                                    i,
                                                    'name',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="fieldName"
                                            className="font-mono"
                                        />
                                    </div>
                                    <div className="w-28 space-y-1">
                                        <Label className="text-xs">Type</Label>
                                        <select
                                            value={field.type}
                                            onChange={(e) =>
                                                updateField(
                                                    i,
                                                    'type',
                                                    e.target.value,
                                                )
                                            }
                                            className="w-full rounded-md border border-input bg-background px-2 py-2 text-sm"
                                        >
                                            {FIELD_TYPES.map((t) => (
                                                <option key={t} value={t}>
                                                    {t}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    {field.type === 'relation' && (
                                        <>
                                            <div className="space-y-2">
                                                <div className="space-y-1">
                                                    <Label className="text-xs">
                                                        Target Collection
                                                    </Label>
                                                    <select
                                                        value={
                                                            field.target_collection ??
                                                            ''
                                                        }
                                                        onChange={(e) =>
                                                            updateField(
                                                                i,
                                                                'target_collection',
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-md border border-input bg-background px-2 py-2 text-sm"
                                                    >
                                                        <option value="">
                                                            Select a collection
                                                        </option>
                                                        {relationTargetCollections.map(
                                                            (
                                                                collectionName,
                                                            ) => (
                                                                <option
                                                                    key={
                                                                        collectionName
                                                                    }
                                                                    value={
                                                                        collectionName
                                                                    }
                                                                >
                                                                    {
                                                                        collectionName
                                                                    }
                                                                </option>
                                                            ),
                                                        )}
                                                    </select>
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    Choose which existing
                                                    collection this relation
                                                    points to.
                                                </p>
                                            </div>
                                            <div className="w-28 space-y-2">
                                                <div className="space-y-1">
                                                    <Label className="text-xs">
                                                        Mode
                                                    </Label>
                                                    <select
                                                        value={
                                                            field.mode ?? 'one'
                                                        }
                                                        onChange={(e) =>
                                                            updateField(
                                                                i,
                                                                'mode',
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-md border border-input bg-background px-2 py-2 text-sm"
                                                    >
                                                        <option value="one">
                                                            one
                                                        </option>
                                                        <option value="many">
                                                            many
                                                        </option>
                                                    </select>
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    Store one related record ID
                                                    or an array of related IDs.
                                                </p>
                                            </div>
                                            <div className="w-28 space-y-2">
                                                <div className="space-y-1">
                                                    <Label className="text-xs">
                                                        On Delete
                                                    </Label>
                                                    <select
                                                        value={
                                                            field.on_delete ??
                                                            'restrict'
                                                        }
                                                        onChange={(e) =>
                                                            updateField(
                                                                i,
                                                                'on_delete',
                                                                e.target.value,
                                                            )
                                                        }
                                                        className="w-full rounded-md border border-input bg-background px-2 py-2 text-sm"
                                                    >
                                                        <option value="restrict">
                                                            restrict
                                                        </option>
                                                        <option value="nullify">
                                                            nullify
                                                        </option>
                                                        <option value="cascade">
                                                            cascade
                                                        </option>
                                                    </select>
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    Predefine how this relation
                                                    should behave when the
                                                    target record is deleted.
                                                </p>
                                            </div>
                                        </>
                                    )}
                                    <div className="flex items-center gap-3 pb-1">
                                        <label className="flex items-center gap-1.5 text-xs">
                                            <Checkbox
                                                checked={field.required}
                                                onCheckedChange={(checked) =>
                                                    updateField(
                                                        i,
                                                        'required',
                                                        !!checked,
                                                    )
                                                }
                                            />
                                            Req
                                        </label>
                                        <label className="flex items-center gap-1.5 text-xs">
                                            <Checkbox
                                                checked={field.indexed}
                                                onCheckedChange={(checked) =>
                                                    updateField(
                                                        i,
                                                        'indexed',
                                                        !!checked,
                                                    )
                                                }
                                            />
                                            Idx
                                        </label>
                                    </div>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="icon"
                                        onClick={() => removeField(i)}
                                    >
                                        <Trash2 className="size-4 text-destructive" />
                                    </Button>
                                </div>
                            ))}
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={addField}
                        >
                            <Plus className="size-4" />
                            Add Field
                        </Button>
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setIsEditing(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={saving}>
                                {saving ? 'Saving…' : 'Save Schema'}
                            </Button>
                        </div>
                    </form>
                </Modal>
            </div>
        </AppLayout>
    );
}

function normalizeSchemaField(field: SchemaField): SchemaField {
    const normalized: SchemaField = {
        ...field,
        name: field.name.trim(),
        target_collection: field.target_collection?.trim() || null,
    };

    if (field.type === 'relation') {
        normalized.mode = field.mode ?? 'one';
        normalized.on_delete = field.on_delete ?? 'restrict';
    }

    return normalized;
}
