import { Tab, TabGroup, TabList, TabPanel, TabPanels } from '@headlessui/react';
import { Head, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight, History, Plus } from 'lucide-react';
import { type FormEvent, useCallback, useState } from 'react';
import { toast } from 'sonner';
import { RecordTable } from '@/components/mozia/record-table';
import { JsonViewer } from '@/devtools/JsonViewer';
import { TimelineViewer } from '@/devtools/TimelineViewer';
import { useQueryBuilder } from '@/hooks/useQueryBuilder';
import AppLayout from '@/layouts/app-layout';
import { QueryBuilder } from '@/query/QueryBuilder';
import { devtoolsApi, recordsApi } from '@/services/api';
import type {
    BreadcrumbItem,
    Collection,
    CollectionField,
    MoziaApp,
    MoziaRecord,
    QueryParams,
    RecordVersion,
} from '@/types';
import { Button } from '@/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/ui/card';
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
import { Modal } from '@/ui/modal';
import { SectionHeader } from '@/ui/section-header';

type RelationFieldOption = {
    id: number;
    label: string;
};

type RelationFieldOptionsMap = Record<
    string,
    {
        target_collection: string;
        mode: 'one' | 'many';
        options: RelationFieldOption[];
    }
>;

export default function RecordsIndex({
    app,
    collection,
    records,
    relationFieldOptions,
}: {
    app: { data: MoziaApp };
    collection: { data: Collection };
    records: {
        data: MoziaRecord[];
        meta?: { next_cursor?: string; prev_cursor?: string };
    };
    relationFieldOptions: RelationFieldOptionsMap;
}) {
    const appData = app.data;
    const collectionData = collection.data;
    const schemaFields = collectionData.schema?.fields ?? [];
    const hasSchema = schemaFields.length > 0;
    const [isOpen, setIsOpen] = useState(false);
    const [jsonData, setJsonData] = useState('{\n  "title": ""\n}');
    const [formValues, setFormValues] = useState<Record<string, unknown>>(() =>
        createInitialRecordValues(schemaFields),
    );
    const [jsonFieldInputs, setJsonFieldInputs] = useState<
        Record<string, string>
    >(() => createInitialJsonFieldInputs(schemaFields));
    const [formError, setFormError] = useState<string | null>(null);
    const [showQueryBuilder, setShowQueryBuilder] = useState(false);
    const [selectedRecord, setSelectedRecord] = useState<MoziaRecord | null>(
        null,
    );
    const [creating, setCreating] = useState(false);
    const [sortField, setSortField] = useState<string | null>(null);
    const [sortOrder, setSortOrder] = useState<'asc' | 'desc'>('desc');
    const [versions, setVersions] = useState<RecordVersion[]>([]);
    const [selectedVersionIdx, setSelectedVersionIdx] = useState(0);
    const [loadingVersions, setLoadingVersions] = useState(false);

    const qb = useQueryBuilder(appData.id, collectionData.id);

    const displayRecords = qb.data ? (qb.data as MoziaRecord[]) : records.data;

    const handleSort = useCallback(
        (field: string, order: 'asc' | 'desc') => {
            setSortField(field);
            setSortOrder(order);
            const orderStr = order === 'desc' ? `-${field}` : field;
            qb.execute({ order: orderStr, limit: 25 });
        },
        [qb],
    );

    const handleRecordUpdated = useCallback(() => {
        router.reload();
    }, []);

    const handleRecordDeleted = useCallback(() => {
        router.reload();
    }, []);

    const loadVersions = useCallback(
        async (recordId: number) => {
            setLoadingVersions(true);
            try {
                const res = await devtoolsApi.recordVersions(
                    appData.id,
                    recordId,
                );
                setVersions(res.data);
                setSelectedVersionIdx(0);
            } catch {
                toast.error('Failed to load version history');
                setVersions([]);
            } finally {
                setLoadingVersions(false);
            }
        },
        [appData.id],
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
            href: `/apps/${appData.id}/collections/${collectionData.id}/records`,
        },
    ];

    function resetCreateForm() {
        setJsonData('{\n  "title": ""\n}');
        setFormValues(createInitialRecordValues(schemaFields));
        setJsonFieldInputs(createInitialJsonFieldInputs(schemaFields));
        setFormError(null);
    }

    function handleOpenChange(nextOpen: boolean) {
        setIsOpen(nextOpen);

        if (!nextOpen) {
            resetCreateForm();
        }
    }

    function updateFormValue(fieldName: string, value: unknown) {
        setFormValues((current) => ({
            ...current,
            [fieldName]: value,
        }));
    }

    function updateJsonFieldInput(fieldName: string, value: string) {
        setJsonFieldInputs((current) => ({
            ...current,
            [fieldName]: value,
        }));
    }

    async function handleCreate(e: FormEvent) {
        e.preventDefault();

        setFormError(null);

        try {
            const parsedData = hasSchema
                ? buildRecordPayload(schemaFields, formValues, jsonFieldInputs)
                : JSON.parse(jsonData);

            setCreating(true);
            await recordsApi.create(appData.id, collectionData.id, parsedData);
            toast.success('Record created successfully');
            setIsOpen(false);
            resetCreateForm();
            router.reload();
        } catch (err) {
            if (err instanceof SyntaxError) {
                const message = 'Invalid JSON in one of the structured fields.';
                setFormError(message);
                toast.error(message);
            } else if (err instanceof Error) {
                setFormError(err.message);
            }
        } finally {
            setCreating(false);
        }
    }

    function handleQuery(params: QueryParams) {
        qb.execute(params);
    }

    const cursorMeta = qb.meta ?? records.meta;
    const nextCursor =
        cursorMeta && typeof cursorMeta === 'object'
            ? (cursorMeta as { next_cursor?: string }).next_cursor
            : null;
    const prevCursor =
        cursorMeta && typeof cursorMeta === 'object'
            ? (cursorMeta as { prev_cursor?: string }).prev_cursor
            : null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`${collectionData.name} Records - ${appData.name}`} />
            <div className="flex h-full min-w-0 flex-1 flex-col gap-6 p-4 sm:p-6 lg:p-8">
                <SectionHeader
                    title={collectionData.name}
                    description={`${displayRecords.length} ${displayRecords.length === 1 ? 'record' : 'records'}`}
                    actions={
                        <div className="flex items-center gap-2">
                            <Button
                                variant="outline"
                                onClick={() =>
                                    setShowQueryBuilder(!showQueryBuilder)
                                }
                            >
                                {showQueryBuilder ? 'Hide filter' : 'Filter'}
                            </Button>
                            <Dialog
                                open={isOpen}
                                onOpenChange={handleOpenChange}
                            >
                                <DialogTrigger asChild>
                                    <Button>
                                        <Plus className="size-4" />
                                        Add record
                                    </Button>
                                </DialogTrigger>
                                <DialogContent className="sm:max-w-2xl">
                                    <DialogHeader>
                                        <DialogTitle>Add record</DialogTitle>
                                        <DialogDescription>
                                            {hasSchema
                                                ? `Fill in the schema fields for ${collectionData.name}.`
                                                : `Add a record to ${collectionData.name} using JSON data.`}
                                        </DialogDescription>
                                    </DialogHeader>
                                    <form
                                        onSubmit={handleCreate}
                                        className="space-y-4"
                                    >
                                        {hasSchema ? (
                                            <div className="max-h-[60vh] space-y-4 overflow-y-auto pr-1">
                                                {schemaFields.map((field) => (
                                                    <div
                                                        key={field.name}
                                                        className="space-y-2"
                                                    >
                                                        <div className="flex items-center justify-between gap-3">
                                                            <Label
                                                                htmlFor={`record-field-${field.name}`}
                                                            >
                                                                {field.name}
                                                            </Label>
                                                            <span className="text-xs text-muted-foreground">
                                                                {field.type}
                                                                {field.required
                                                                    ? ' · required'
                                                                    : ''}
                                                            </span>
                                                        </div>
                                                        {renderFieldInput({
                                                            field,
                                                            value: formValues[
                                                                field.name
                                                            ],
                                                            jsonValue:
                                                                jsonFieldInputs[
                                                                    field.name
                                                                ] ?? '',
                                                            relationOptions:
                                                                relationFieldOptions[
                                                                    field.name
                                                                ]?.options ??
                                                                [],
                                                            onValueChange: (
                                                                value,
                                                            ) =>
                                                                updateFormValue(
                                                                    field.name,
                                                                    value,
                                                                ),
                                                            onJsonValueChange: (
                                                                value,
                                                            ) =>
                                                                updateJsonFieldInput(
                                                                    field.name,
                                                                    value,
                                                                ),
                                                        })}
                                                    </div>
                                                ))}
                                            </div>
                                        ) : (
                                            <div className="space-y-2">
                                                <Label>
                                                    Record Data (JSON)
                                                </Label>
                                                <textarea
                                                    value={jsonData}
                                                    onChange={(e) =>
                                                        setJsonData(
                                                            e.target.value,
                                                        )
                                                    }
                                                    className="min-h-[150px] w-full rounded-md border border-input bg-card p-3 font-mono text-sm"
                                                />
                                            </div>
                                        )}
                                        {formError && (
                                            <p className="text-sm text-destructive">
                                                {formError}
                                            </p>
                                        )}
                                        <Button
                                            type="submit"
                                            className="w-full"
                                            disabled={creating}
                                        >
                                            {creating
                                                ? 'Creating…'
                                                : 'Create record'}
                                        </Button>
                                    </form>
                                </DialogContent>
                            </Dialog>
                        </div>
                    }
                />

                {showQueryBuilder && (
                    <Card>
                        <CardHeader>
                            <CardTitle className="text-base">
                                Query filter
                            </CardTitle>
                        </CardHeader>
                        <CardContent>
                            <QueryBuilder
                                onExecute={handleQuery}
                                loading={qb.loading}
                            />
                        </CardContent>
                    </Card>
                )}

                {qb.error && (
                    <div
                        role="alert"
                        className="rounded-lg border border-destructive/50 bg-destructive/10 p-3 text-sm font-medium text-destructive"
                    >
                        {qb.error}
                    </div>
                )}

                <RecordTable
                    records={displayRecords}
                    collection={collection}
                    appId={appData.id}
                    collectionId={collectionData.id}
                    sortField={sortField}
                    sortOrder={sortOrder}
                    onSort={handleSort}
                    onRecordClick={(r) => {
                        setSelectedRecord(r);
                        void loadVersions(r.id);
                    }}
                    onRecordUpdated={handleRecordUpdated}
                    onRecordDeleted={handleRecordDeleted}
                />

                {/* Cursor Pagination */}
                {(nextCursor || prevCursor) && (
                    <div className="flex items-center justify-center gap-2">
                        {prevCursor && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    qb.execute({
                                        cursor: String(prevCursor),
                                        cursor_direction: 'before',
                                    })
                                }
                            >
                                <ChevronLeft className="size-4" />
                                Previous
                            </Button>
                        )}
                        {nextCursor && (
                            <Button
                                variant="outline"
                                size="sm"
                                onClick={() =>
                                    qb.execute({
                                        cursor: String(nextCursor),
                                        cursor_direction: 'after',
                                    })
                                }
                            >
                                Next
                                <ChevronRight className="size-4" />
                            </Button>
                        )}
                    </div>
                )}

                {/* Record Detail Modal */}
                <Modal
                    open={!!selectedRecord}
                    onOpenChange={() => setSelectedRecord(null)}
                    title={`Record #${selectedRecord?.id}`}
                    description="Full record data and metadata"
                    className="max-w-2xl"
                >
                    {selectedRecord && (
                        <TabGroup className="w-full">
                            <TabList className="mb-4 flex gap-1 rounded-lg border border-border p-1">
                                <Tab className="rounded-md px-3 py-2 text-sm font-medium transition-colors outline-none data-[focus]:ring-2 data-[focus]:ring-ring data-[selected]:bg-primary data-[selected]:text-primary-foreground">
                                    Data
                                </Tab>
                                <Tab className="flex items-center gap-1 rounded-md px-3 py-2 text-sm font-medium transition-colors outline-none data-[focus]:ring-2 data-[focus]:ring-ring data-[selected]:bg-primary data-[selected]:text-primary-foreground">
                                    <History className="size-3.5" />
                                    Version history
                                </Tab>
                            </TabList>
                            <TabPanels>
                                <TabPanel className="space-y-4">
                                    <div>
                                        <p className="mb-1 text-xs font-medium text-muted-foreground">
                                            Data
                                        </p>
                                        <JsonViewer
                                            data={selectedRecord.data}
                                        />
                                    </div>
                                    {selectedRecord.acl && (
                                        <div>
                                            <p className="mb-1 text-xs font-medium text-muted-foreground">
                                                ACL
                                            </p>
                                            <JsonViewer
                                                data={selectedRecord.acl}
                                                collapsed
                                            />
                                        </div>
                                    )}
                                    <div className="flex gap-4 text-xs text-muted-foreground">
                                        <span>
                                            Created:{' '}
                                            {new Date(
                                                selectedRecord.created_at,
                                            ).toLocaleString()}
                                        </span>
                                        <span>
                                            Updated:{' '}
                                            {new Date(
                                                selectedRecord.updated_at,
                                            ).toLocaleString()}
                                        </span>
                                    </div>
                                </TabPanel>
                                <TabPanel>
                                    <TimelineViewer
                                        versions={versions}
                                        selectedIndex={selectedVersionIdx}
                                        onSelect={setSelectedVersionIdx}
                                        loading={loadingVersions}
                                    />
                                </TabPanel>
                            </TabPanels>
                        </TabGroup>
                    )}
                </Modal>
            </div>
        </AppLayout>
    );
}

function createInitialRecordValues(
    fields: CollectionField[],
): Record<string, unknown> {
    return Object.fromEntries(
        fields.map((field) => [
            field.name,
            field.type === 'relation'
                ? field.mode === 'many'
                    ? []
                    : ''
                : field.type === 'boolean'
                  ? ''
                  : '',
        ]),
    );
}

function createInitialJsonFieldInputs(
    fields: CollectionField[],
): Record<string, string> {
    return Object.fromEntries(
        fields
            .filter(
                (field) => field.type === 'array' || field.type === 'object',
            )
            .map((field) => [field.name, field.type === 'array' ? '[]' : '{}']),
    );
}

function buildRecordPayload(
    fields: CollectionField[],
    values: Record<string, unknown>,
    jsonFieldInputs: Record<string, string>,
): Record<string, unknown> {
    const payload: Record<string, unknown> = {};

    for (const field of fields) {
        const value = values[field.name];

        switch (field.type) {
            case 'number':
                if (value !== '' && value !== null && value !== undefined) {
                    payload[field.name] = Number(value);
                }
                break;
            case 'integer':
                if (value !== '' && value !== null && value !== undefined) {
                    payload[field.name] = parseInt(String(value), 10);
                }
                break;
            case 'boolean':
                if (value === 'true') {
                    payload[field.name] = true;
                } else if (value === 'false') {
                    payload[field.name] = false;
                }
                break;
            case 'array':
            case 'object': {
                const rawJson = jsonFieldInputs[field.name]?.trim();
                if (rawJson) {
                    payload[field.name] = JSON.parse(rawJson);
                }
                break;
            }
            case 'relation':
                if (field.mode === 'many') {
                    const relationValues = Array.isArray(value)
                        ? value
                              .map((relationValue) => Number(relationValue))
                              .filter(
                                  (relationValue) =>
                                      Number.isInteger(relationValue) &&
                                      relationValue > 0,
                              )
                        : [];

                    if (relationValues.length > 0) {
                        payload[field.name] = relationValues;
                    }
                } else if (
                    value !== '' &&
                    value !== null &&
                    value !== undefined
                ) {
                    payload[field.name] = Number(value);
                }
                break;
            default:
                if (value !== '' && value !== null && value !== undefined) {
                    payload[field.name] = value;
                }
                break;
        }
    }

    return payload;
}

function renderFieldInput({
    field,
    value,
    jsonValue,
    relationOptions,
    onValueChange,
    onJsonValueChange,
}: {
    field: CollectionField;
    value: unknown;
    jsonValue: string;
    relationOptions: RelationFieldOption[];
    onValueChange: (value: unknown) => void;
    onJsonValueChange: (value: string) => void;
}) {
    if (field.type === 'text') {
        return (
            <textarea
                id={`record-field-${field.name}`}
                value={String(value ?? '')}
                onChange={(e) => onValueChange(e.target.value)}
                className="min-h-[120px] w-full rounded-md border border-input bg-card p-3 text-sm"
                placeholder={field.name}
            />
        );
    }

    if (field.type === 'boolean') {
        return (
            <select
                id={`record-field-${field.name}`}
                value={String(value ?? '')}
                onChange={(e) => onValueChange(e.target.value)}
                className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
            >
                <option value="">Select a value</option>
                <option value="true">true</option>
                <option value="false">false</option>
            </select>
        );
    }

    if (field.type === 'array' || field.type === 'object') {
        return (
            <textarea
                id={`record-field-${field.name}`}
                value={jsonValue}
                onChange={(e) => onJsonValueChange(e.target.value)}
                className="min-h-[120px] w-full rounded-md border border-input bg-card p-3 font-mono text-sm"
                placeholder={field.type === 'array' ? '[]' : '{}'}
            />
        );
    }

    if (field.type === 'relation') {
        if (field.mode === 'many') {
            const selectedValues = Array.isArray(value)
                ? value.map(String)
                : [];

            return (
                <select
                    id={`record-field-${field.name}`}
                    multiple
                    value={selectedValues}
                    onChange={(e) =>
                        onValueChange(
                            Array.from(e.target.selectedOptions, (option) =>
                                Number(option.value),
                            ),
                        )
                    }
                    className="min-h-[140px] w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
                >
                    {relationOptions.map((option) => (
                        <option key={option.id} value={option.id}>
                            {option.label}
                        </option>
                    ))}
                </select>
            );
        }

        return (
            <select
                id={`record-field-${field.name}`}
                value={String(value ?? '')}
                onChange={(e) => onValueChange(e.target.value)}
                className="w-full rounded-md border border-input bg-card px-3 py-2 text-sm"
            >
                <option value="">Select a related record</option>
                {relationOptions.map((option) => (
                    <option key={option.id} value={option.id}>
                        {option.label}
                    </option>
                ))}
            </select>
        );
    }

    return (
        <Input
            id={`record-field-${field.name}`}
            type={
                field.type === 'number' || field.type === 'integer'
                    ? 'number'
                    : field.type === 'date'
                      ? 'datetime-local'
                      : 'text'
            }
            value={String(value ?? '')}
            onChange={(e) => onValueChange(e.target.value)}
            placeholder={field.name}
        />
    );
}
