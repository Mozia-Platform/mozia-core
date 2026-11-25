import { Head, router, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { CollectionCard } from '@/components/mozia/collection-card';
import AppLayout from '@/layouts/app-layout';
import { ApiError, collectionsApi } from '@/services/api';
import type {
    BreadcrumbItem,
    Collection,
    CollectionField,
    MoziaApp,
} from '@/types';
import { Button } from '@/ui/button';
import { Checkbox } from '@/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/ui/dialog';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type DraftCollectionField = CollectionField & {
    localId: string;
};

export default function CollectionsIndex({
    app,
    collections,
    relationTargetCollections,
}: {
    app: { data: MoziaApp };
    collections: { data: Collection[] };
    relationTargetCollections: string[];
}) {
    const appData = app.data;
    const [isOpen, setIsOpen] = useState(false);
    const [isCreating, setIsCreating] = useState(false);
    const [schemaError, setSchemaError] = useState<string | null>(null);
    const { data, setData, errors, reset } = useForm<{
        name: string;
        schema: {
            fields: DraftCollectionField[];
        };
    }>({
        name: '',
        schema: {
            fields: [createEmptyField()],
        },
    });
    const fieldTypes = [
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

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Dashboard', href: '/dashboard' },
        { title: 'Apps', href: '/apps' },
        { title: appData.name, href: `/apps/${appData.id}` },
        {
            title: 'Collections',
            href: `/apps/${appData.id}/collections`,
        },
    ];

    function handleOpenChange(nextOpen: boolean) {
        setIsOpen(nextOpen);

        if (!nextOpen) {
            reset();
            setData('schema', { fields: [createEmptyField()] });
            setSchemaError(null);
        }
    }

    function addField() {
        setData('schema', {
            fields: [...data.schema.fields, createEmptyField()],
        });
    }

    function removeField(index: number) {
        const nextFields = data.schema.fields.filter((_, i) => i !== index);

        setData('schema', {
            fields: nextFields.length > 0 ? nextFields : [createEmptyField()],
        });
    }

    function updateField(
        index: number,
        key: keyof CollectionField,
        value: string | boolean,
    ) {
        const nextFields = data.schema.fields.map((field, fieldIndex) =>
            fieldIndex === index ? { ...field, [key]: value } : field,
        );

        setData('schema', { fields: nextFields });
    }

    async function handleCreate(e: FormEvent) {
        e.preventDefault();

        setSchemaError(null);
        setIsCreating(true);

        const schemaFields = data.schema.fields
            .map(({ localId: _localId, ...field }) =>
                normalizeCollectionField(field),
            )
            .filter((field) => field.name.length > 0);

        try {
            await collectionsApi.create(appData.id, {
                name: data.name.trim(),
                schema:
                    schemaFields.length > 0
                        ? { fields: schemaFields }
                        : undefined,
            });

            reset();
            setData('schema', { fields: [createEmptyField()] });
            setIsOpen(false);
            router.reload();
        } catch (error) {
            if (error instanceof ApiError && error.errors) {
                const schemaFieldError = Object.entries(error.errors).find(
                    ([key]) => key.startsWith('schema.fields'),
                );

                if (schemaFieldError) {
                    setSchemaError(
                        schemaFieldError[1][0] ?? 'Schema validation failed.',
                    );
                }
            } else {
                console.error(error);
            }
        } finally {
            setIsCreating(false);
        }
    }

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${appData.name} - Collections`} />
            <div className="flex h-full flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-2xl leading-tight font-bold tracking-[-0.02em]">
                            Collections
                        </h1>
                        <p className="mt-1 text-muted-foreground">
                            Schemas and records for {appData.name}.
                        </p>
                    </div>
                    <Dialog open={isOpen} onOpenChange={handleOpenChange}>
                        <DialogTrigger asChild>
                            <Button>
                                <Plus className="size-4" />
                                Create collection
                            </Button>
                        </DialogTrigger>
                        <DialogContent className="sm:max-w-2xl">
                            <DialogHeader>
                                <DialogTitle>Create collection</DialogTitle>
                                <DialogDescription>
                                    Define a new data collection and its initial
                                    schema for your app.
                                </DialogDescription>
                            </DialogHeader>
                            <form onSubmit={handleCreate} className="space-y-4">
                                <div className="space-y-2">
                                    <Label htmlFor="name">
                                        Collection Name
                                    </Label>
                                    <Input
                                        id="name"
                                        value={data.name}
                                        onChange={(e) =>
                                            setData('name', e.target.value)
                                        }
                                        placeholder="posts"
                                        required
                                    />
                                    {errors.name && (
                                        <p className="text-sm text-destructive">
                                            {errors.name}
                                        </p>
                                    )}
                                </div>
                                <div className="space-y-3">
                                    <div className="flex items-center justify-between">
                                        <div>
                                            <Label>Initial schema</Label>
                                            <p className="text-sm text-muted-foreground">
                                                Add the fields you want this
                                                collection to start with.
                                            </p>
                                        </div>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={addField}
                                        >
                                            <Plus className="size-4" />
                                            Add Field
                                        </Button>
                                    </div>
                                    <div className="max-h-72 space-y-3 overflow-y-auto pr-1">
                                        {data.schema.fields.map(
                                            (field, index) => (
                                                <div
                                                    key={field.localId}
                                                    className="space-y-3 rounded-lg border p-3"
                                                >
                                                    <div className="grid gap-3 md:grid-cols-[minmax(0,1fr)_140px_auto]">
                                                        <div className="space-y-2">
                                                            <Label
                                                                htmlFor={`field-name-${index}`}
                                                            >
                                                                Field Name
                                                            </Label>
                                                            <Input
                                                                id={`field-name-${index}`}
                                                                value={
                                                                    field.name
                                                                }
                                                                onChange={(e) =>
                                                                    updateField(
                                                                        index,
                                                                        'name',
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                placeholder="title"
                                                                className="font-mono"
                                                            />
                                                        </div>
                                                        <div className="space-y-2">
                                                            <Label
                                                                htmlFor={`field-type-${index}`}
                                                            >
                                                                Type
                                                            </Label>
                                                            <select
                                                                id={`field-type-${index}`}
                                                                value={
                                                                    field.type
                                                                }
                                                                onChange={(e) =>
                                                                    updateField(
                                                                        index,
                                                                        'type',
                                                                        e.target
                                                                            .value,
                                                                    )
                                                                }
                                                                className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
                                                            >
                                                                {fieldTypes.map(
                                                                    (type) => (
                                                                        <option
                                                                            key={
                                                                                type
                                                                            }
                                                                            value={
                                                                                type
                                                                            }
                                                                        >
                                                                            {
                                                                                type
                                                                            }
                                                                        </option>
                                                                    ),
                                                                )}
                                                            </select>
                                                        </div>
                                                        <div className="flex items-end justify-end">
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon"
                                                                onClick={() =>
                                                                    removeField(
                                                                        index,
                                                                    )
                                                                }
                                                                aria-label={`Remove field ${index + 1}`}
                                                            >
                                                                <Trash2 className="size-4 text-destructive" />
                                                            </Button>
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center gap-4">
                                                        <label className="flex items-center gap-2 text-sm">
                                                            <Checkbox
                                                                checked={
                                                                    field.required ??
                                                                    false
                                                                }
                                                                onCheckedChange={(
                                                                    checked,
                                                                ) =>
                                                                    updateField(
                                                                        index,
                                                                        'required',
                                                                        !!checked,
                                                                    )
                                                                }
                                                            />
                                                            Required
                                                        </label>
                                                        <label className="flex items-center gap-2 text-sm">
                                                            <Checkbox
                                                                checked={
                                                                    field.indexed ??
                                                                    false
                                                                }
                                                                onCheckedChange={(
                                                                    checked,
                                                                ) =>
                                                                    updateField(
                                                                        index,
                                                                        'indexed',
                                                                        !!checked,
                                                                    )
                                                                }
                                                            />
                                                            Indexed
                                                        </label>
                                                    </div>
                                                    {field.type ===
                                                        'relation' && (
                                                        <div className="space-y-3">
                                                            <div className="grid gap-3 md:grid-cols-3">
                                                                <div className="space-y-2">
                                                                    <Label
                                                                        htmlFor={`field-target-${index}`}
                                                                    >
                                                                        Target
                                                                        Collection
                                                                    </Label>
                                                                    <select
                                                                        id={`field-target-${index}`}
                                                                        value={
                                                                            field.target_collection ??
                                                                            ''
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updateField(
                                                                                index,
                                                                                'target_collection',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
                                                                    >
                                                                        <option value="">
                                                                            Select
                                                                            a
                                                                            collection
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
                                                                <div className="space-y-2">
                                                                    <Label
                                                                        htmlFor={`field-mode-${index}`}
                                                                    >
                                                                        Mode
                                                                    </Label>
                                                                    <select
                                                                        id={`field-mode-${index}`}
                                                                        value={
                                                                            field.mode ??
                                                                            'one'
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updateField(
                                                                                index,
                                                                                'mode',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
                                                                    >
                                                                        <option value="one">
                                                                            one
                                                                        </option>
                                                                        <option value="many">
                                                                            many
                                                                        </option>
                                                                    </select>
                                                                </div>
                                                                <div className="space-y-2">
                                                                    <Label
                                                                        htmlFor={`field-delete-${index}`}
                                                                    >
                                                                        On
                                                                        Delete
                                                                    </Label>
                                                                    <select
                                                                        id={`field-delete-${index}`}
                                                                        value={
                                                                            field.on_delete ??
                                                                            'restrict'
                                                                        }
                                                                        onChange={(
                                                                            e,
                                                                        ) =>
                                                                            updateField(
                                                                                index,
                                                                                'on_delete',
                                                                                e
                                                                                    .target
                                                                                    .value,
                                                                            )
                                                                        }
                                                                        className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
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
                                                            </div>
                                                            <div className="grid gap-2 text-xs text-muted-foreground md:grid-cols-3">
                                                                <p className="font-normal text-muted-foreground">
                                                                    Target
                                                                    collection
                                                                    chooses
                                                                    which
                                                                    existing
                                                                    collection
                                                                    this field
                                                                    can
                                                                    reference.
                                                                </p>
                                                                <p className="font-normal text-muted-foreground">
                                                                    Mode decides
                                                                    whether this
                                                                    field stores
                                                                    one related
                                                                    record ID or
                                                                    many record
                                                                    IDs.
                                                                </p>
                                                                <p className="font-normal text-muted-foreground">
                                                                    On delete is
                                                                    reserved for
                                                                    future
                                                                    relation
                                                                    cleanup
                                                                    rules when a
                                                                    referenced
                                                                    record is
                                                                    removed.
                                                                </p>
                                                            </div>
                                                        </div>
                                                    )}
                                                </div>
                                            ),
                                        )}
                                    </div>
                                    {schemaError && (
                                        <p className="text-sm text-destructive">
                                            {schemaError}
                                        </p>
                                    )}
                                </div>
                                <Button
                                    type="submit"
                                    disabled={isCreating}
                                    className="w-full"
                                >
                                    {isCreating
                                        ? 'Creating Collection…'
                                        : 'Create Collection'}
                                </Button>
                            </form>
                        </DialogContent>
                    </Dialog>
                </div>

                {collections.data.length === 0 ? (
                    <div className="flex flex-1 flex-col items-center justify-center rounded-xl border border-dashed bg-card px-6 py-12 text-center">
                        <h3 className="text-lg font-bold">
                            Create your first collection
                        </h3>
                        <p className="mt-1 mb-5 max-w-md text-muted-foreground">
                            A collection holds records of one kind, such as
                            posts or orders. Give it a schema now or later.
                        </p>
                        <Button onClick={() => setIsOpen(true)}>
                            <Plus className="size-4" />
                            Create collection
                        </Button>
                    </div>
                ) : (
                    <div className="grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                        {collections.data.map((collection) => (
                            <CollectionCard
                                key={collection.id}
                                collection={collection}
                                appId={appData.id}
                            />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}

function createEmptyField(): DraftCollectionField {
    return {
        localId:
            typeof crypto !== 'undefined' && 'randomUUID' in crypto
                ? crypto.randomUUID()
                : `field-${Date.now()}-${Math.random().toString(16).slice(2)}`,
        name: '',
        type: 'string',
        required: false,
        indexed: false,
        target_collection: null,
        mode: null,
        on_delete: null,
    };
}

function normalizeCollectionField(field: CollectionField): CollectionField {
    const normalized: CollectionField = {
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
