import { useMemo } from 'react';

import { useAppearance } from '@/hooks/use-appearance';

type ChartThemeOptions = {
    readonly accent: 'blue' | 'emerald';
};

type ChartTheme = {
    readonly chartShellClassName: string;
    readonly chartTooltipStyle: {
        readonly backgroundColor: string;
        readonly border: string;
        readonly borderRadius: string;
        readonly color: string;
        readonly boxShadow: string;
    };
    readonly chartGridStroke: string;
    readonly chartLabelColor: string;
    readonly chartCursorFill: string;
    readonly chartCursorStroke: string;
    readonly chartSeriesStroke: string;
    readonly chartSeriesFill: string;
};

export function useChartTheme(options: ChartThemeOptions): ChartTheme {
    const { resolvedAppearance } = useAppearance();

    return useMemo(() => {
        const isDark = resolvedAppearance === 'dark';

        if (options.accent === 'emerald') {
            return {
                chartShellClassName: isDark
                    ? 'rounded-2xl border border-white/10 bg-[radial-gradient(circle_at_top,_rgba(34,197,94,0.12),_transparent_42%),linear-gradient(180deg,rgba(15,23,42,0.9),rgba(2,6,23,0.94))] p-4 shadow-[inset_0_1px_0_rgba(255,255,255,0.04)]'
                    : 'rounded-2xl border border-emerald-100/80 bg-[radial-gradient(circle_at_top,_rgba(16,185,129,0.10),_transparent_42%),linear-gradient(180deg,rgba(255,255,255,0.96),rgba(248,250,252,0.98))] p-4 shadow-[inset_0_1px_0_rgba(255,255,255,0.8)]',
                chartTooltipStyle: {
                    backgroundColor: isDark
                        ? 'rgba(15, 23, 42, 0.96)'
                        : 'rgba(255, 255, 255, 0.97)',
                    border: `1px solid ${isDark ? 'rgba(148, 163, 184, 0.22)' : 'rgba(148, 163, 184, 0.3)'}`,
                    borderRadius: 'var(--radius)',
                    color: 'hsl(var(--foreground))',
                    boxShadow: isDark
                        ? '0 18px 45px rgba(2, 6, 23, 0.45)'
                        : '0 18px 45px rgba(15, 23, 42, 0.08)',
                },
                chartGridStroke: isDark
                    ? 'rgba(148, 163, 184, 0.22)'
                    : 'rgba(148, 163, 184, 0.32)',
                chartLabelColor: isDark
                    ? 'rgba(226, 232, 240, 0.82)'
                    : 'rgba(71, 85, 105, 0.9)',
                chartCursorFill: isDark
                    ? 'rgba(52, 211, 153, 0.14)'
                    : 'rgba(5, 150, 105, 0.08)',
                chartCursorStroke: isDark
                    ? 'rgba(52, 211, 153, 0.42)'
                    : 'rgba(5, 150, 105, 0.24)',
                chartSeriesStroke: isDark ? '#34d399' : '#059669',
                chartSeriesFill: isDark
                    ? 'rgba(52, 211, 153, 0.24)'
                    : 'rgba(5, 150, 105, 0.16)',
            };
        }

        return {
            chartShellClassName: isDark
                ? 'rounded-2xl border border-white/10 bg-[radial-gradient(circle_at_top,_rgba(96,165,250,0.14),_transparent_45%),linear-gradient(180deg,rgba(15,23,42,0.9),rgba(2,6,23,0.94))] p-4 shadow-[inset_0_1px_0_rgba(255,255,255,0.04)]'
                : 'rounded-2xl border border-slate-200/80 bg-[radial-gradient(circle_at_top,_rgba(59,130,246,0.10),_transparent_45%),linear-gradient(180deg,rgba(255,255,255,0.95),rgba(248,250,252,0.98))] p-4 shadow-[inset_0_1px_0_rgba(255,255,255,0.75)]',
            chartTooltipStyle: {
                backgroundColor: isDark
                    ? 'rgba(15, 23, 42, 0.96)'
                    : 'rgba(255, 255, 255, 0.97)',
                border: `1px solid ${isDark ? 'rgba(148, 163, 184, 0.22)' : 'rgba(148, 163, 184, 0.3)'}`,
                borderRadius: 'var(--radius)',
                color: 'hsl(var(--foreground))',
                boxShadow: isDark
                    ? '0 18px 45px rgba(2, 6, 23, 0.45)'
                    : '0 18px 45px rgba(15, 23, 42, 0.08)',
            },
            chartGridStroke: isDark
                ? 'rgba(148, 163, 184, 0.22)'
                : 'rgba(148, 163, 184, 0.32)',
            chartLabelColor: isDark
                ? 'rgba(226, 232, 240, 0.82)'
                : 'rgba(71, 85, 105, 0.9)',
            chartCursorFill: isDark
                ? 'rgba(96, 165, 250, 0.16)'
                : 'rgba(59, 130, 246, 0.08)',
            chartCursorStroke: isDark
                ? 'rgba(96, 165, 250, 0.42)'
                : 'rgba(37, 99, 235, 0.22)',
            chartSeriesStroke: isDark ? '#60a5fa' : '#2563eb',
            chartSeriesFill: isDark ? '#60a5fa' : '#2563eb',
        };
    }, [options.accent, resolvedAppearance]);
}
