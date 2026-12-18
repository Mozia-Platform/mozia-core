import { Loader2, Play, Upload } from 'lucide-react';
import { useCallback, useEffect, useState } from 'react';
import { toast } from 'sonner';
import { ApiError, functionsRuntimeApi } from '@/services/api';
import type {
    FunctionInvocation,
    FunctionRevision,
    MoziaFunction,
} from '@/types';
import { Badge } from '@/ui/badge';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';
import { statusLabel, statusVariant } from './functionStatus';
import { InvocationRow } from './InvocationRow';
import { SecretsPanel } from './SecretsPanel';

type Props = {
    appId: number;
    func: MoziaFunction;
    canManage: boolean;
    canInvoke: boolean;
    /** Refresh the parent list after a change that alters function metadata (activate on deploy). */
    onChanged: () => void;
};

function err(e: unknown, fallback: string): string {
    return e instanceof ApiError ? e.message : fallback;
}

function when(value: string | null | undefined): string {
    return value ? new Date(value).toLocaleString() : '—';
}

export function FunctionDetail({
    appId,
    func,
    canManage,
    canInvoke,
    onChanged,
}: Props) {
    const [revisions, setRevisions] = useState<FunctionRevision[] | null>(null);
    const [invocations, setInvocations] = useState<FunctionInvocation[] | null>(
        null,
    );

    // Deploy form
    const [source, setSource] = useState('');
    const [entrypoint, setEntrypoint] = useState('main.js');
    const [deploying, setDeploying] = useState(false);

    // Invoke form
    const [inputJson, setInputJson] = useState('{}');
    const [invoking, setInvoking] = useState(false);
    const [lastInvocation, setLastInvocation] =
        useState<FunctionInvocation | null>(null);

    const [activating, setActivating] = useState<number | null>(null);

    const loadRevisions = useCallback(async () => {
        try {
            const res = await functionsRuntimeApi.revisions(appId, func.id);
            setRevisions(res.data);
        } catch {
            setRevisions([]);
        }
    }, [appId, func.id]);

    const loadInvocations = useCallback(async () => {
        try {
            const res = await functionsRuntimeApi.invocations(appId, func.id);
            setInvocations(res.data);
        } catch {
            setInvocations([]);
        }
    }, [appId, func.id]);

    useEffect(() => {
        void loadRevisions();
        void loadInvocations();
    }, [loadRevisions, loadInvocations]);

    async function deploy() {
        if (source.trim() === '') {
            toast.error('Paste the function source before deploying.');
            return;
        }
        setDeploying(true);
        try {
            const res = await functionsRuntimeApi.deployRevision(
                appId,
                func.id,
                { source, entrypoint: entrypoint.trim() || 'main.js' },
            );
            toast.success(
                `Revision ${res.data.revision} deployed (${res.data.digest.slice(0, 12)}…).`,
            );
            setSource('');
            await loadRevisions();
        } catch (e) {
            toast.error(err(e, 'Could not deploy the revision.'));
        } finally {
            setDeploying(false);
        }
    }

    async function activate(revisionId: number) {
        setActivating(revisionId);
        try {
            await functionsRuntimeApi.activate(appId, func.id, revisionId);
            toast.success('Revision activated.');
            onChanged();
        } catch (e) {
            toast.error(err(e, 'Could not activate the revision.'));
        } finally {
            setActivating(null);
        }
    }

    async function invoke() {
        let input: unknown;
        try {
            input = inputJson.trim() === '' ? null : JSON.parse(inputJson);
        } catch {
            toast.error('Input must be valid JSON.');
            return;
        }
        setInvoking(true);
        setLastInvocation(null);
        try {
            const res = await functionsRuntimeApi.invoke(appId, func.id, {
                input,
                mode: 'sync',
            });
            setLastInvocation(res.data);
            if (res.data.status === 'succeeded') {
                toast.success('Function invoked.');
            } else {
                toast.error(`Invocation ${statusLabel(res.data.status)}.`);
            }
            await loadInvocations();
        } catch (e) {
            toast.error(err(e, 'Could not invoke the function.'));
        } finally {
            setInvoking(false);
        }
    }

    return (
        <div className="flex flex-col gap-6 p-4">
            {/* Config summary */}
            <div className="flex flex-wrap gap-x-6 gap-y-1 text-sm text-muted-foreground">
                <span>Timeout {func.timeout_ms} ms</span>
                <span>Memory {func.memory_mb} MB</span>
                <span>Concurrency {func.max_concurrency}</span>
                <span>Net {func.allow_net ? 'allowed' : 'denied'}</span>
                <span>
                    Invoke:{' '}
                    {func.invoke_auth.length
                        ? func.invoke_auth.join(', ')
                        : 'none'}
                </span>
            </div>

            {/* Deploy */}
            {canManage && (
                <section className="space-y-2">
                    <h4 className="text-sm font-semibold">Deploy a revision</h4>
                    <div className="space-y-2">
                        <Label htmlFor={`fn-entry-${func.id}`}>
                            Entrypoint
                        </Label>
                        <Input
                            id={`fn-entry-${func.id}`}
                            value={entrypoint}
                            onChange={(e) => setEntrypoint(e.target.value)}
                            className="max-w-xs"
                            spellCheck={false}
                        />
                    </div>
                    <textarea
                        value={source}
                        onChange={(e) => setSource(e.target.value)}
                        placeholder={
                            'export default async function (input, ctx) {\n  return { ok: true };\n}'
                        }
                        spellCheck={false}
                        rows={8}
                        className="w-full rounded-md border border-input bg-background p-3 font-mono text-xs"
                    />
                    <div className="flex justify-end">
                        <Button onClick={deploy} disabled={deploying} size="sm">
                            {deploying ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Upload className="size-4" />
                            )}
                            Deploy revision
                        </Button>
                    </div>
                </section>
            )}

            {/* Revisions */}
            <section className="space-y-2">
                <h4 className="text-sm font-semibold">Revisions</h4>
                {revisions === null ? (
                    <p className="flex items-center gap-2 text-sm text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" />
                        Loading revisions…
                    </p>
                ) : revisions.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No revisions deployed yet.
                    </p>
                ) : (
                    <div className="divide-y rounded-lg border">
                        {revisions.map((r) => {
                            const active = r.id === func.active_revision_id;
                            return (
                                <div
                                    key={r.id}
                                    className="flex flex-wrap items-center gap-x-4 gap-y-1 px-3 py-2 text-sm"
                                >
                                    <span className="font-semibold">
                                        rev {r.revision}
                                    </span>
                                    <span className="font-mono text-xs text-muted-foreground">
                                        {r.digest.slice(0, 16)}…
                                    </span>
                                    <span className="text-muted-foreground">
                                        {r.entrypoint}
                                    </span>
                                    <span className="text-muted-foreground">
                                        {r.size_bytes} B
                                    </span>
                                    {active && (
                                        <Badge variant="success">Active</Badge>
                                    )}
                                    <span className="ml-auto text-xs text-muted-foreground">
                                        {when(r.created_at)}
                                    </span>
                                    {canManage && !active && (
                                        <Button
                                            variant="outline"
                                            size="sm"
                                            onClick={() => activate(r.id)}
                                            disabled={activating !== null}
                                        >
                                            {activating === r.id && (
                                                <Loader2 className="size-4 animate-spin" />
                                            )}
                                            Activate
                                        </Button>
                                    )}
                                </div>
                            );
                        })}
                    </div>
                )}
            </section>

            {/* Secrets */}
            {canManage && <SecretsPanel appId={appId} func={func} />}

            {/* Invoke */}
            {canInvoke && (
                <section className="space-y-2">
                    <h4 className="text-sm font-semibold">Invoke (sync)</h4>
                    <Label htmlFor={`fn-input-${func.id}`}>Input (JSON)</Label>
                    <textarea
                        id={`fn-input-${func.id}`}
                        value={inputJson}
                        onChange={(e) => setInputJson(e.target.value)}
                        spellCheck={false}
                        rows={4}
                        className="w-full rounded-md border border-input bg-background p-3 font-mono text-xs"
                    />
                    <div className="flex justify-end">
                        <Button
                            onClick={invoke}
                            disabled={invoking || !func.active}
                            size="sm"
                        >
                            {invoking ? (
                                <Loader2 className="size-4 animate-spin" />
                            ) : (
                                <Play className="size-4" />
                            )}
                            Invoke
                        </Button>
                    </div>
                    {!func.active && (
                        <p className="text-xs text-muted-foreground">
                            Activate a revision before invoking.
                        </p>
                    )}
                    {lastInvocation && (
                        <div className="rounded-lg border bg-muted/30 p-3">
                            <div className="mb-2 flex items-center gap-2">
                                <Badge
                                    variant={statusVariant(
                                        lastInvocation.status,
                                    )}
                                >
                                    {statusLabel(lastInvocation.status)}
                                </Badge>
                                {lastInvocation.duration_ms != null && (
                                    <span className="text-xs text-muted-foreground">
                                        {lastInvocation.duration_ms} ms
                                    </span>
                                )}
                            </div>
                            {lastInvocation.error_message && (
                                <p className="mb-2 text-sm text-destructive">
                                    {lastInvocation.error_message}
                                </p>
                            )}
                            {lastInvocation.result !== undefined &&
                                lastInvocation.result !== null && (
                                    <div className="mb-2">
                                        <p className="text-xs font-semibold">
                                            Result
                                        </p>
                                        <pre className="overflow-x-auto rounded bg-background p-2 font-mono text-xs">
                                            {JSON.stringify(
                                                lastInvocation.result,
                                                null,
                                                2,
                                            )}
                                        </pre>
                                    </div>
                                )}
                            {lastInvocation.logs && (
                                <div>
                                    <p className="text-xs font-semibold">
                                        Logs
                                    </p>
                                    <pre className="overflow-x-auto rounded bg-background p-2 font-mono text-xs whitespace-pre-wrap">
                                        {lastInvocation.logs}
                                    </pre>
                                </div>
                            )}
                        </div>
                    )}
                </section>
            )}

            {/* Recent invocations */}
            <section className="space-y-2">
                <h4 className="text-sm font-semibold">Recent invocations</h4>
                {invocations === null ? (
                    <p className="flex items-center gap-2 text-sm text-muted-foreground">
                        <Loader2 className="size-4 animate-spin" />
                        Loading invocations…
                    </p>
                ) : invocations.length === 0 ? (
                    <p className="text-sm text-muted-foreground">
                        No invocations recorded yet.
                    </p>
                ) : (
                    <div className="divide-y rounded-lg border">
                        {invocations.map((inv) => (
                            <InvocationRow
                                key={inv.id}
                                appId={appId}
                                functionId={func.id}
                                invocation={inv}
                            />
                        ))}
                    </div>
                )}
            </section>
        </div>
    );
}
