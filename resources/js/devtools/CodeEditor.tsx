import Editor, { type OnMount } from '@monaco-editor/react';
import { useRef } from 'react';
import { useAppearance } from '@/hooks/use-appearance';

type CodeEditorProps = {
    /** Current editor content. */
    value: string;
    /** Called when the content changes. */
    onChange: (value: string) => void;
    /** Monaco language ID (e.g. 'php', 'javascript', 'json'). Defaults to 'php'. */
    language?: string;
    /** CSS height for the editor container. Defaults to '300px'. */
    height?: string;
    /** When true, the editor is read-only. Defaults to false. */
    readOnly?: boolean;
};

/**
 * Reusable Monaco code editor component with dark theme.
 * Configured with sensible defaults for the Mozia dashboard
 * (no minimap, word wrap, auto-layout).
 */
export function CodeEditor({
    value,
    onChange,
    language = 'php',
    height = '300px',
    readOnly = false,
}: CodeEditorProps) {
    const editorRef = useRef<Parameters<OnMount>[0] | null>(null);
    const { resolvedAppearance } = useAppearance();

    const handleMount: OnMount = (editor) => {
        editorRef.current = editor;
    };

    return (
        <div className="overflow-hidden rounded-xl border border-border bg-card">
            <Editor
                height={height}
                language={language}
                value={value}
                onChange={(v) => onChange(v ?? '')}
                onMount={handleMount}
                theme={resolvedAppearance === 'dark' ? 'vs-dark' : 'vs'}
                options={{
                    minimap: { enabled: false },
                    fontSize: 13,
                    lineNumbers: 'on',
                    scrollBeyondLastLine: false,
                    readOnly,
                    wordWrap: 'on',
                    automaticLayout: true,
                    tabSize: 4,
                    padding: { top: 12 },
                }}
            />
        </div>
    );
}
