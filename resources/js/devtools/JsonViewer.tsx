import { JsonView, allExpanded } from 'react-json-view-lite';
import 'react-json-view-lite/dist/index.css';
import { useAppearance } from '@/hooks/use-appearance';

type JsonViewerProps = {
    /** The data to render as a JSON tree. */
    data: unknown;
    /** When true, all nodes start collapsed. Defaults to expanded. */
    collapsed?: boolean;
};

/**
 * Reusable JSON data viewer with syntax highlighting and collapsible nodes.
 * Wraps react-json-view-lite with consistent styling for the Mozia dashboard.
 */
export function JsonViewer({ data, collapsed }: JsonViewerProps) {
    const { resolvedAppearance } = useAppearance();

    return (
        <div
            className={
                resolvedAppearance === 'dark'
                    ? 'mozia-json-view overflow-auto rounded-xl border border-white/10 bg-[linear-gradient(180deg,rgba(15,23,42,0.9),rgba(2,6,23,0.94))] p-3 text-sm shadow-[inset_0_1px_0_rgba(255,255,255,0.04)]'
                    : 'mozia-json-view overflow-auto rounded-xl border border-slate-200/80 bg-[linear-gradient(180deg,rgba(255,255,255,0.96),rgba(248,250,252,0.98))] p-3 text-sm shadow-[inset_0_1px_0_rgba(255,255,255,0.75)]'
            }
        >
            <JsonView
                data={data as object}
                shouldExpandNode={collapsed ? () => false : allExpanded}
                style={{
                    container:
                        'mozia-json-view__container font-mono text-xs leading-relaxed bg-transparent!',
                    basicChildStyle: 'mozia-json-view__child',
                    childFieldsContainer: 'mozia-json-view__children',
                    label: 'mozia-json-view__label',
                    clickableLabel:
                        'mozia-json-view__label mozia-json-view__label--clickable',
                    nullValue: 'mozia-json-view__null',
                    undefinedValue: 'mozia-json-view__undefined',
                    stringValue: 'mozia-json-view__string',
                    booleanValue: 'mozia-json-view__boolean',
                    numberValue: 'mozia-json-view__number',
                    otherValue: 'mozia-json-view__other',
                    punctuation: 'mozia-json-view__punctuation',
                    collapseIcon:
                        'mozia-json-view__icon mozia-json-view__icon--collapse',
                    expandIcon:
                        'mozia-json-view__icon mozia-json-view__icon--expand',
                    collapsedContent: 'mozia-json-view__collapsed',
                }}
            />
        </div>
    );
}
