import { useState } from 'react';
import type { ReactNode } from 'react';
import type { Severity } from '@/lib/leakshield';
import { SEVERITY } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

/**
 * LeakShield's two chart forms, drawn in plain HTML:
 *  - AlertTrendChart: alerts raised per day, stacked by severity (status palette, always with icon + label)
 *  - BarList: one-series horizontal bars (magnitude), value at the bar tip
 * Thin marks, 4px rounded data-ends square at the baseline, a 2px surface gap between stacked segments, hairline
 * grid, a hover tooltip on every column / bar, and a screen-reader table.
 */

const SERIES_BLUE = '#257de0';
const GRID = '#e7e7e7';
const BASELINE = '#c2c2c2';

type Day = { date: string; low: number; medium: number; high: number };

/** A clean upper bound for the axis: 1, 2, 5 × 10ⁿ */
function niceMax(value: number): number {
    if (value <= 4) {
        return 4;
    }

    const exp = 10 ** Math.floor(Math.log10(value));
    const f = value / exp;

    return (f <= 1 ? 1 : f <= 2 ? 2 : f <= 5 ? 5 : 10) * exp;
}

const dayLabel = (iso: string) => new Date(`${iso}T12:00:00+08:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', timeZone: 'Asia/Manila' });

// Stacking order from the baseline up: the most serious first, so it is compared on a common base
const STACK: Severity[] = ['high', 'medium', 'low'];

export function AlertTrendChart({ days }: { days: Day[] }) {
    const [hover, setHover] = useState<number | null>(null);
    const totals = days.map((d) => d.high + d.medium + d.low);
    const max = niceMax(Math.max(0, ...totals));
    const ticks = [max, max / 2, 0];
    const sum = totals.reduce((a, b) => a + b, 0);

    return (
        <figure className="m-0">
            {/* Legend: always present for the three series; text in text inks, the swatch carries identity */}
            <div className="mb-3 flex flex-wrap items-center gap-x-4 gap-y-1 text-xs text-slate-600">
                {STACK.map((s) => {
                    const Icon = SEVERITY[s].icon;

                    return (
                        <span key={s} className="inline-flex items-center gap-1.5">
                            <span className="h-2.5 w-2.5 rounded-[3px]" style={{ background: SEVERITY[s].fill }} aria-hidden />
                            <Icon className="h-3 w-3 text-slate-500" aria-hidden />
                            {SEVERITY[s].label}
                        </span>
                    );
                })}
                <span className="ml-auto text-slate-500">{sum.toLocaleString('en-US')} in 14 days</span>
            </div>

            <div className="flex gap-2" role="img" aria-label={`Alerts raised per day over the last 14 days, ${sum} in total, stacked by severity`}>
                {/* y-axis ticks */}
                <div className="relative h-40 w-7 shrink-0 text-right text-[10px] tabular-nums text-slate-500">
                    {ticks.map((t, i) => (
                        <span key={t} className="absolute right-0 -translate-y-1/2" style={{ top: `${(i / (ticks.length - 1)) * 100}%` }}>
                            {t.toLocaleString('en-US')}
                        </span>
                    ))}
                </div>

                <div className="relative min-w-0 flex-1">
                    {/* hairline grid + baseline */}
                    <div className="pointer-events-none absolute inset-x-0 top-0 h-40">
                        {ticks.map((t, i) => (
                            <div key={t} className="absolute inset-x-0 h-px" style={{ top: `${(i / (ticks.length - 1)) * 100}%`, background: i === ticks.length - 1 ? BASELINE : GRID }} />
                        ))}
                    </div>

                    <div className="relative flex h-40 items-end">
                        {days.map((d, i) => {
                            const total = totals[i];

                            return (
                                <div
                                    key={d.date}
                                    className="relative flex h-full flex-1 cursor-default items-end justify-center"
                                    onMouseEnter={() => setHover(i)}
                                    onMouseLeave={() => setHover(null)}
                                    onFocus={() => setHover(i)}
                                    onBlur={() => setHover(null)}
                                    tabIndex={0}
                                    aria-label={`${dayLabel(d.date)}: ${total} alert${total === 1 ? '' : 's'} (High ${d.high}, Medium ${d.medium}, Low ${d.low})`}
                                >
                                    {hover === i && <div className="absolute inset-y-0 left-1/2 w-6 -translate-x-1/2 rounded bg-slate-100" aria-hidden />}
                                    {total > 0 && (
                                        <div className="relative flex w-[min(20px,60%)] flex-col-reverse gap-[2px]" style={{ height: `${(total / max) * 100}%` }}>
                                            {STACK.filter((s) => d[s] > 0).map((s, idx, shown) => (
                                                <div
                                                    key={s}
                                                    className={cn('w-full', idx === shown.length - 1 && 'rounded-t-[4px]')}
                                                    style={{ flexGrow: d[s], flexBasis: 0, minHeight: 2, background: SEVERITY[s].fill }}
                                                />
                                            ))}
                                        </div>
                                    )}
                                    {hover === i && (
                                        <div className="pointer-events-none absolute bottom-full left-1/2 z-10 mb-1 w-36 -translate-x-1/2 rounded-lg border border-slate-200 bg-white p-2 text-xs shadow-lg">
                                            <p className="font-semibold text-slate-900">{dayLabel(d.date)}</p>
                                            {STACK.map((s) => (
                                                <p key={s} className="mt-0.5 flex items-center justify-between gap-2 text-slate-600">
                                                    <span className="inline-flex items-center gap-1.5">
                                                        <span className="h-2 w-2 rounded-[2px]" style={{ background: SEVERITY[s].fill }} />
                                                        {SEVERITY[s].label}
                                                    </span>
                                                    <span className="font-medium tabular-nums text-slate-900">{d[s]}</span>
                                                </p>
                                            ))}
                                        </div>
                                    )}
                                </div>
                            );
                        })}
                    </div>

                    {/* x-axis: first, middle and last day */}
                    <div className="mt-1.5 flex justify-between text-[10px] text-slate-500">
                        <span>{days[0] && dayLabel(days[0].date)}</span>
                        <span>{days[Math.floor(days.length / 2)] && dayLabel(days[Math.floor(days.length / 2)].date)}</span>
                        <span>{days.length > 0 && dayLabel(days[days.length - 1].date)}</span>
                    </div>
                </div>
            </div>

            <table className="sr-only">
                <caption>Alerts per day by severity</caption>
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>High</th>
                        <th>Medium</th>
                        <th>Low</th>
                    </tr>
                </thead>
                <tbody>
                    {days.map((d) => (
                        <tr key={d.date}>
                            <td>{d.date}</td>
                            <td>{d.high}</td>
                            <td>{d.medium}</td>
                            <td>{d.low}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </figure>
    );
}

export type BarItem = { key: string; label: string; value: number; aside?: ReactNode; title?: string };

/** One series of horizontal bars, longest first; the value sits at the bar tip */
export function BarList({ items, caption, emptyText = 'Nothing to show yet.' }: { items: BarItem[]; caption: string; emptyText?: string }) {
    if (!items.length) {
        return <p className="py-6 text-center text-xs text-slate-500">{emptyText}</p>;
    }

    const max = Math.max(...items.map((i) => i.value), 1);

    return (
        <figure className="m-0">
            <ul className="space-y-2.5" aria-label={caption}>
                {items.map((item) => (
                    <li key={item.key} className="group" title={item.title ?? `${item.label}: ${item.value.toLocaleString('en-US')}`}>
                        <div className="mb-1 flex items-center justify-between gap-2">
                            <span className="flex min-w-0 items-center gap-1.5 text-[13px] text-slate-700">
                                <span className="truncate">{item.label}</span>
                                {item.aside}
                            </span>
                        </div>
                        <div className="flex items-center gap-2">
                            <div className="h-2.5 min-w-0 flex-1">
                                <div
                                    className="h-full rounded-r-[4px] transition-opacity group-hover:opacity-80"
                                    style={{ width: `${Math.max(1.5, (item.value / max) * 100)}%`, background: SERIES_BLUE }}
                                />
                            </div>
                            <span className="w-12 shrink-0 text-right text-xs font-semibold tabular-nums text-slate-900">{item.value.toLocaleString('en-US')}</span>
                        </div>
                    </li>
                ))}
            </ul>
            <table className="sr-only">
                <caption>{caption}</caption>
                <tbody>
                    {items.map((item) => (
                        <tr key={item.key}>
                            <th scope="row">{item.label}</th>
                            <td>{item.value}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </figure>
    );
}
