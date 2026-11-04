import { Play, Save } from 'lucide-react';
import { useState } from 'react';
import { CodeEditor } from '@/devtools/CodeEditor';
import { functionsApi } from '@/services/api';
import { Button } from '@/ui/button';
import { Input } from '@/ui/input';
import { Label } from '@/ui/label';

type FunctionEditorProps = {
    appId: number;
    onSaved?: () => void;
};

const defaultCode = `// Cloud function receives $params and $context
// Return a value to send as the response

return [
    'message' => 'Hello, ' . ($params['name'] ?? 'World'),
    'timestamp' => date('c'),
];`;

export function FunctionEditor({ appId, onSaved }: FunctionEditorProps) {
    const [name, setName] = useState('');
    const [code, setCode] = useState(defaultCode);
    const [saving, setSaving] = useState(false);
    const [testResult, setTestResult] = useState<unknown>(null);
    const [testing, setTesting] = useState(false);
    const [error, setError] = useState<string | null>(null);

    async function handleSave() {
        if (!name.trim()) return;
        setSaving(true);
        setError(null);
        try {
            await functionsApi.create(appId, { name, code });
            onSaved?.();
            setName('');
            setCode(defaultCode);
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Save failed');
        } finally {
            setSaving(false);
        }
    }

    async function handleTest() {
        if (!name.trim()) return;
        setTesting(true);
        setTestResult(null);
        setError(null);
        try {
            const res = await functionsApi.invoke(appId, name, {
                name: 'Test',
            });
            setTestResult(res.data.result);
        } catch (err) {
            setError(err instanceof Error ? err.message : 'Test failed');
        } finally {
            setTesting(false);
        }
    }

    return (
        <div className="space-y-4">
            <div className="space-y-2">
                <Label htmlFor="fn-name">Function Name</Label>
                <Input
                    id="fn-name"
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="myFunction"
                />
            </div>
            <div className="space-y-2">
                <Label>Code</Label>
                <CodeEditor
                    value={code}
                    onChange={setCode}
                    language="php"
                    height="300px"
                />
            </div>
            <div className="flex items-center gap-2">
                <Button onClick={handleSave} disabled={saving || !name.trim()}>
                    <Save className="size-4" />
                    {saving ? 'Saving…' : 'Save Function'}
                </Button>
                <Button
                    variant="outline"
                    onClick={handleTest}
                    disabled={testing || !name.trim()}
                >
                    <Play className="size-4" />
                    {testing ? 'Running…' : 'Test'}
                </Button>
            </div>
            {error && (
                <div className="rounded-lg border border-destructive/50 bg-destructive/10 p-3 text-sm text-destructive">
                    {error}
                </div>
            )}
            {testResult !== null && (
                <div className="rounded-lg border bg-muted/30 p-3">
                    <p className="mb-1 text-xs font-medium text-muted-foreground">
                        Result:
                    </p>
                    <pre className="font-mono text-xs">
                        {JSON.stringify(testResult, null, 2)}
                    </pre>
                </div>
            )}
        </div>
    );
}
