import { Head, Link, router } from '@inertiajs/react';
import { Check, Pencil, Plus, ShieldCheck, Trash2 } from 'lucide-react';
import { type FormEvent, type ReactNode, useState } from 'react';
import { FieldIndexNotice } from '@/components/mozia/field-index-notice';
import AppLayout from '@/layouts/app-layout';
import { ApiError, collectionsApi } from '@/services/api';
import type {
    AccessPolicy,
    BreadcrumbItem,
    Collection,
    CollectionField,
    MoziaApp,
} from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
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
    on_delete?: string | null;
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
    const [schemaError, setSchemaError] = useState<string | null>(null);
    const [fields, setFields] = useState<SchemaField[]>(
        (collectionData.schema?.fields ?? []).map((f) => ({
            name: f.name,
            type: f.type,
            required: f.required ?? false,
            indexed: f.indexed ?? false,
            target_collection: f.target_collection ?? null,
            mode: f.mode ?? null,
            on_delete: storedDeleteRule(f),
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

    function removeDeleteRule(index: number) {
        setFields((prev) =>
            prev.map((f, i) => (i === index ? { ...f, on_delete: null } : f)),
        );
    }

    async function handleSaveSchema(e: FormEvent) {
        e.preventDefault();
        setSaving(true);
        setSchemaError(null);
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
            // Surface the failure inline instead of only logging it: a save that
            // silently did nothing is the usability gap this closes.
            if (err instanceof ApiError) {
                const fieldError = err.errors
                    ? Object.entries(err.errors).find(([k]) =>
                          k.startsWith('schema'),
                      )
                    : undefined;
                setSchemaError(
                    fieldError?.[1]?.[0] ??
                        err.message ??
                        'Could not save the schema.',
                );
            } else {
                setSchemaError('Could not save the schema.');
            }
        } finally {
            setSaving(false);
        }
    }

    // ---- Access policy (Core 1.7.0+, BETA) --------------------------------------------
    // The policy references the SAVED schema, so its field pickers are derived from the
    // stored fields (not the in-progress editor state).
    const savedFields = collectionData.schema?.fields ?? [];
    const parentFieldOptions = savedFields.filter(
        (f) =>
            f.type === 'relation' &&
            (f.mode ?? 'one') === 'one' &&
            !!f.required &&
            f.target_collection !== 'app_users',
    );
    const authorFieldOptions = savedFields.filter(
        (f) => f.type === 'relation' && f.target_collection === 'app_users',
    );

    const existingPolicy = collectionData.access_policy ?? null;
    const [policyOpen, setPolicyOpen] = useState(false);
    const [policySaving, setPolicySaving] = useState(false);
    const [policyError, setPolicyError] = useState<string | null>(null);
    const [inherits, setInherits] = useState<boolean>(!!existingPolicy?.parent);
    const [parentField, setParentField] = useState<string>(
        existingPolicy?.parent?.field ?? '',
    );
    const [createChild, setCreateChild] = useState<'read' | 'write' | 'acl'>(
        existingPolicy?.parent?.create_child ?? 'read',
    );
    const [childReadAcl, setChildReadAcl] = useState<'reject' | 'narrow'>(
        existingPolicy?.parent?.child_read_acl ?? 'reject',
    );
    const [authorExpose, setAuthorExpose] = useState<boolean>(
        existingPolicy?.author?.expose ?? false,
    );
    const [authorField, setAuthorField] = useState<string>(
        existingPolicy?.author?.field ?? '',
    );

    async function handleSavePolicy(e: FormEvent) {
        e.preventDefault();
        setPolicyError(null);

        let access_policy: AccessPolicy | null = null;
        if (inherits) {
            if (!parentField) {
                setPolicyError(
                    'Choose the relation field that points at the parent collection.',
                );
                return;
            }
            const author =
                authorExpose || authorField
                    ? {
                          expose: authorExpose,
                          ...(authorField ? { field: authorField } : {}),
                      }
                    : undefined;
            access_policy = {
                version: 1,
                parent: {
                    field: parentField,
                    create_child: createChild,
                    child_read_acl: childReadAcl,
                },
                ...(author ? { author } : {}),
            };
        }

        setPolicySaving(true);
        try {
            await collectionsApi.update(appData.id, collectionData.id, {
                access_policy,
            });
            setPolicyOpen(false);
            router.reload();
        } catch (err) {
            if (err instanceof ApiError) {
                setPolicyError(
                    err.errors?.access_policy?.[0] ??
                        err.message ??
                        'Could not save the access policy.',
                );
            } else {
                setPolicyError('Could not save the access policy.');
            }
        } finally {
            setPolicySaving(false);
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
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title={collectionData.name}
                    description={`${collectionData.records_count ?? 0} ${(collectionData.records_count ?? 0) === 1 ? 'record' : 'records'}`}
                    actions={
                        <Button asChild>
                            <Link
                                href={`/apps/${appData.id}/collections/${collectionData.id}/records`}
                            >
                                View records
                            </Link>
                        </Button>
                    }
                />

                <section aria-labelledby="schema-heading" className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2
                                id="schema-heading"
                                className="text-base font-bold tracking-[-0.01em]"
                            >
                                Schema
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Fields every record in this collection is
                                checked against.
                            </p>
                        </div>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => setIsEditing(true)}
                        >
                            <Pencil className="size-4" />
                            Edit schema
                        </Button>
                    </div>
                    <LegacyDeleteRules
                        fields={collectionData.schema?.fields ?? []}
                    />
                    <FieldIndexNotice />
                    {collectionData.schema?.fields &&
                    collectionData.schema.fields.length > 0 ? (
                        <div className="overflow-x-auto rounded-xl border bg-card">
                            <table className="w-full text-sm">
                                <thead>
                                    <tr className="border-b bg-muted/60">
                                        <th className="h-11 px-4 text-left font-semibold">
                                            Field
                                        </th>
                                        <th className="h-11 px-4 text-left font-semibold">
                                            Type
                                        </th>
                                        <th className="h-11 px-4 text-left font-semibold">
                                            Relation
                                        </th>
                                        <th className="h-11 px-4 text-left font-semibold">
                                            Required
                                        </th>
                                        <th className="h-11 px-4 text-left font-semibold">
                                            Indexed
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {collectionData.schema.fields.map(
                                        (field) => (
                                            <tr
                                                key={field.name}
                                                className="border-b last:border-b-0"
                                            >
                                                <td className="h-11 px-4 font-mono text-[0.8125rem]">
                                                    {field.name}
                                                </td>
                                                <td className="h-11 px-4">
                                                    <Badge
                                                        variant="neutral"
                                                        className="font-mono font-medium"
                                                    >
                                                        {field.type}
                                                    </Badge>
                                                </td>
                                                <td className="h-11 px-4">
                                                    {field.type ===
                                                    'relation' ? (
                                                        <div className="flex flex-wrap gap-2">
                                                            <Badge variant="info">
                                                                {field.mode ===
                                                                'many'
                                                                    ? 'many'
                                                                    : 'one'}
                                                            </Badge>
                                                            <Badge
                                                                variant="neutral"
                                                                className="font-mono font-medium"
                                                            >
                                                                {
                                                                    field.target_collection
                                                                }
                                                            </Badge>
                                                        </div>
                                                    ) : (
                                                        <span className="text-muted-foreground">
                                                            <span aria-hidden>
                                                                —
                                                            </span>
                                                            <span className="sr-only">
                                                                None
                                                            </span>
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="h-11 px-4">
                                                    <YesNo
                                                        value={!!field.required}
                                                    />
                                                </td>
                                                <td className="h-11 px-4">
                                                    <YesNo
                                                        value={!!field.indexed}
                                                    />
                                                </td>
                                            </tr>
                                        ),
                                    )}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="rounded-xl border border-dashed bg-card px-6 py-8 text-center">
                            <p className="font-semibold">No schema yet</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                Records accept any JSON data. Add fields with
                                Edit schema to validate them.
                            </p>
                        </div>
                    )}
                </section>

                <section aria-labelledby="policy-heading" className="space-y-3">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <h2
                                id="policy-heading"
                                className="flex items-center gap-2 text-base font-bold tracking-[-0.01em]"
                            >
                                <ShieldCheck
                                    className="size-4 text-link"
                                    aria-hidden
                                />
                                Access policy
                                <Badge variant="info">Beta</Badge>
                            </h2>
                            <p className="text-sm text-muted-foreground">
                                Derive a record's read access from a parent
                                record, and let Core assign the author — instead
                                of a client-set ACL.
                            </p>
                        </div>
                        <Button
                            variant="outline"
                            size="sm"
                            onClick={() => {
                                setPolicyError(null);
                                setPolicyOpen(true);
                            }}
                        >
                            <Pencil className="size-4" />
                            Edit policy
                        </Button>
                    </div>
                    {existingPolicy?.parent ? (
                        <div className="overflow-x-auto rounded-xl border bg-card">
                            <table className="w-full text-sm">
                                <tbody>
                                    <PolicyRow label="Inherits read from">
                                        <Badge
                                            variant="neutral"
                                            className="font-mono font-medium"
                                        >
                                            {existingPolicy.parent.field}
                                        </Badge>
                                    </PolicyRow>
                                    <PolicyRow label="Create child requires">
                                        {existingPolicy.parent.create_child ??
                                            'read'}{' '}
                                        on the parent
                                    </PolicyRow>
                                    <PolicyRow label="Client read ACL">
                                        {existingPolicy.parent.child_read_acl ??
                                            'reject'}
                                    </PolicyRow>
                                    <PolicyRow label="Author">
                                        {existingPolicy.author?.expose
                                            ? `exposed${existingPolicy.author.field ? ` (${existingPolicy.author.field})` : ''}`
                                            : 'not exposed'}
                                    </PolicyRow>
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <div className="rounded-xl border border-dashed bg-card px-6 py-8 text-center">
                            <p className="font-semibold">No access policy</p>
                            <p className="mt-1 text-sm text-muted-foreground">
                                This collection uses each record's own ACL. Add
                                a policy to inherit read access from a parent
                                collection.
                            </p>
                        </div>
                    )}
                </section>

                {/* Access policy editor */}
                <Modal
                    open={policyOpen}
                    onOpenChange={setPolicyOpen}
                    title="Edit access policy"
                    description="Inherit read access from a parent record, and let Core assign the author. BETA."
                    className="max-w-2xl"
                >
                    <form onSubmit={handleSavePolicy} className="space-y-4">
                        <div className="rounded-lg border border-link/30 bg-link/5 p-3 text-sm">
                            <p className="font-semibold">
                                This changes who can read records
                            </p>
                            <p className="mt-1 text-muted-foreground">
                                With a policy, a record's read access is derived
                                from its parent, evaluated on every read — so a
                                membership change on a parent immediately widens
                                or revokes read access to{' '}
                                <strong>all existing</strong> records here, not
                                just new ones. How the record's own{' '}
                                <code>acl.read</code> is treated depends on the
                                client-read-ACL setting below:{' '}
                                <strong>reject</strong> inherits read from the
                                parent only (a client-sent read ACL is refused),
                                and <strong>narrow</strong> lets the record's
                                own read ACL further restrict the inherited
                                readers — never widen them. Exposing the author
                                makes the server-assigned author visible to
                                those readers. Clearing the policy returns every
                                record to its own ACL.
                            </p>
                        </div>
                        {parentFieldOptions.length === 0 ? (
                            <div className="rounded-lg border border-dashed bg-muted/40 p-3 text-sm text-muted-foreground">
                                This collection has no <strong>required</strong>{' '}
                                relation field with mode <code>one</code>{' '}
                                pointing at another collection. Add one in the
                                schema first, then set the parent here.
                            </div>
                        ) : null}
                        <label className="flex items-start gap-2 text-sm">
                            <Checkbox
                                checked={inherits}
                                onCheckedChange={(checked) =>
                                    setInherits(!!checked)
                                }
                                disabled={parentFieldOptions.length === 0}
                            />
                            <span>
                                Inherit read access from a parent record
                                <span className="block text-xs text-muted-foreground">
                                    Readers of a record are exactly the readers
                                    of its parent, evaluated at query time.
                                </span>
                            </span>
                        </label>

                        {inherits ? (
                            <div className="space-y-4 rounded-lg border p-3">
                                <div className="space-y-1">
                                    <Label className="text-xs">
                                        Parent relation field
                                    </Label>
                                    <select
                                        value={parentField}
                                        onChange={(e) =>
                                            setParentField(e.target.value)
                                        }
                                        className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
                                    >
                                        <option value="">Select a field</option>
                                        {parentFieldOptions.map((f) => (
                                            <option key={f.name} value={f.name}>
                                                {f.name} → {f.target_collection}
                                            </option>
                                        ))}
                                    </select>
                                    <p className="text-xs text-muted-foreground">
                                        A required relation (mode one) on this
                                        collection. Its target must not itself
                                        inherit.
                                    </p>
                                </div>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-1">
                                        <Label className="text-xs">
                                            Create child requires
                                        </Label>
                                        <select
                                            value={createChild}
                                            onChange={(e) =>
                                                setCreateChild(
                                                    e.target
                                                        .value as typeof createChild,
                                                )
                                            }
                                            className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
                                        >
                                            <option value="read">
                                                read on the parent
                                            </option>
                                            <option value="write">
                                                write on the parent
                                            </option>
                                            <option value="acl">
                                                acl on the parent
                                            </option>
                                        </select>
                                    </div>
                                    <div className="space-y-1">
                                        <Label className="text-xs">
                                            Client-sent read ACL
                                        </Label>
                                        <select
                                            value={childReadAcl}
                                            onChange={(e) =>
                                                setChildReadAcl(
                                                    e.target
                                                        .value as typeof childReadAcl,
                                                )
                                            }
                                            className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
                                        >
                                            <option value="reject">
                                                reject (recommended)
                                            </option>
                                            <option value="narrow">
                                                narrow the inherited ACL
                                            </option>
                                        </select>
                                    </div>
                                </div>
                                <div className="space-y-2 border-t pt-3">
                                    <label className="flex items-start gap-2 text-sm">
                                        <Checkbox
                                            checked={authorExpose}
                                            onCheckedChange={(checked) =>
                                                setAuthorExpose(!!checked)
                                            }
                                        />
                                        <span>
                                            Expose a server-assigned author
                                            <span className="block text-xs text-muted-foreground">
                                                Core sets the author on create
                                                and returns it to readers; a
                                                client-set value is refused.
                                            </span>
                                        </span>
                                    </label>
                                    <div className="space-y-1">
                                        <Label className="text-xs">
                                            Author field (relation to app_users)
                                        </Label>
                                        <select
                                            value={authorField}
                                            onChange={(e) =>
                                                setAuthorField(e.target.value)
                                            }
                                            className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
                                            disabled={
                                                authorFieldOptions.length === 0
                                            }
                                        >
                                            <option value="">
                                                {authorFieldOptions.length === 0
                                                    ? 'No app_users relation field'
                                                    : 'None'}
                                            </option>
                                            {authorFieldOptions.map((f) => (
                                                <option
                                                    key={f.name}
                                                    value={f.name}
                                                >
                                                    {f.name}
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                </div>
                            </div>
                        ) : null}

                        {policyError ? (
                            <p
                                role="alert"
                                className="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                            >
                                {policyError}
                            </p>
                        ) : null}

                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setPolicyOpen(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={policySaving}>
                                {policySaving ? 'Saving…' : 'Save policy'}
                            </Button>
                        </div>
                    </form>
                </Modal>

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
                                            className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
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
                                                        className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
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
                                                        className="w-full rounded-md border border-input bg-card px-2 py-2 text-sm"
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
                                            {field.on_delete ? (
                                                <LegacyDeleteRuleField
                                                    rule={field.on_delete}
                                                    index={i}
                                                    onRemove={removeDeleteRule}
                                                />
                                            ) : null}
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
                                        aria-label="Remove field"
                                        title="Remove field"
                                    >
                                        <Trash2 className="size-4 text-destructive" />
                                    </Button>
                                </div>
                            ))}
                        </div>
                        <FieldIndexNotice />
                        <Button
                            type="button"
                            variant="outline"
                            onClick={addField}
                        >
                            <Plus className="size-4" />
                            Add field
                        </Button>
                        {schemaError ? (
                            <p
                                role="alert"
                                className="rounded-md border border-destructive/40 bg-destructive/5 px-3 py-2 text-sm text-destructive"
                            >
                                {schemaError}
                            </p>
                        ) : null}
                        <div className="flex justify-end gap-2">
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={() => setIsEditing(false)}
                            >
                                Cancel
                            </Button>
                            <Button type="submit" disabled={saving}>
                                {saving ? 'Saving…' : 'Save schema'}
                            </Button>
                        </div>
                    </form>
                </Modal>
            </div>
        </AppLayout>
    );
}

function PolicyRow({
    label,
    children,
}: {
    label: string;
    children: ReactNode;
}) {
    return (
        <tr className="border-b last:border-b-0">
            <th className="h-11 w-56 px-4 text-left font-semibold">{label}</th>
            <td className="h-11 px-4">{children}</td>
        </tr>
    );
}

function YesNo({ value }: { value: boolean }) {
    return value ? (
        <span className="inline-flex items-center gap-1.5 font-semibold">
            <Check className="size-4 text-link" aria-hidden />
            Yes
        </span>
    ) : (
        <span className="text-muted-foreground">No</span>
    );
}

/**
 * The delete rule a relation field stored before Core 1.1.2, if any. Core
 * 1.1.2 accepts no new rule; a stored one is enforced as restrict until it is
 * removed.
 */
function storedDeleteRule(field: CollectionField): string | null {
    if (field.type !== 'relation' || !field.on_delete) {
        return null;
    }

    return field.on_delete;
}

function hasStoredDeleteRule(field: CollectionField): boolean {
    return storedDeleteRule(field) !== null;
}

function LegacyDeleteRules({ fields }: { fields: CollectionField[] }) {
    const rules = fields.filter(hasStoredDeleteRule);

    if (rules.length === 0) {
        return null;
    }

    return (
        <div className="space-y-2 rounded-xl border bg-card p-4">
            <p className="text-sm font-semibold">Legacy delete rules</p>
            <p className="text-sm text-muted-foreground">
                Saved before Core 1.1.2. Each rule is enforced as restrict,
                whatever its value: a record that live records still reference
                through the field cannot be deleted, and nullify and cascade are
                never performed. To keep the protection, leave the rule as it
                is. To remove it, edit the schema and choose Remove rule; to
                rename the field or change its type or target, remove the rule
                first.
            </p>
            <div className="flex flex-wrap gap-2">
                {rules.map((field) => (
                    <Badge
                        key={field.name}
                        variant="warning"
                        className="font-mono font-medium"
                    >
                        {field.name}: {field.on_delete}
                    </Badge>
                ))}
            </div>
        </div>
    );
}

function LegacyDeleteRuleField({
    rule,
    index,
    onRemove,
}: {
    rule: string;
    index: number;
    onRemove: (index: number) => void;
}) {
    return (
        <div className="w-28 space-y-2">
            <div className="space-y-1">
                <Label className="text-xs">Delete rule</Label>
                <Badge variant="warning" className="font-mono font-medium">
                    {rule}
                </Badge>
            </div>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => onRemove(index)}
            >
                Remove rule
            </Button>
            <p className="text-xs text-muted-foreground">
                Enforced as restrict.
            </p>
        </div>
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
    }

    return normalized;
}
