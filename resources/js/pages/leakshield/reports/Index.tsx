import { Head, router } from '@inertiajs/react';
import { FileDown, FileSpreadsheet, Loader2 } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';
import { BarList } from '@/components/leakshield/charts';
import LeakShieldLayout, { LeakShieldMark, useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { AlertStatusBadge, EntityChips, MaskedNotice, SeverityBadge } from '@/components/leakshield/ui';
import { DateRangeFilter, FilterBar, Panel, SelectFilter, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import TabNavigation from '@/components/trackngo/TabNavigation';
import { formatDateTime } from '@/lib/cart';
import { csrfHeaders } from '@/lib/csrf';
import type { AlertRow, Option, ScanFileRow } from '@/lib/leakshield';
import { formatBytes, shortHash } from '@/lib/leakshield';

type Group = { label: string; key: string; count: number };

type Filters = {
    kind: 'alerts' | 'files';
    from: string;
    to: string;
    severity: string | null;
    status: string | null;
    policy: number | null;
    folder: number | null;
    extension: string | null;
    period: 'day' | 'week' | 'month';
};

type Props = {
    report: {
        kind: 'alerts' | 'files';
        total: number;
        matches: number;
        flagged?: number;
        groups: Record<string, Group[]>;
        rows: (AlertRow | ScanFileRow)[];
    };
    filters: Filters;
    options: Record<'kinds' | 'periods' | 'severities' | 'statuses' | 'policies' | 'folders' | 'extensions', Option[]>;
    archive: { name: string; size: number; created_at: string }[];
};

const GROUP_TITLES: Record<string, string> = {
    severity: 'By severity',
    policy: 'By policy (rule type)',
    file_type: 'By file type',
    period: 'By time period',
    status: 'By status',
    folder: 'By folder',
    data_type: 'By detected data type (findings)',
};

export default function LeakShieldReports({ report, filters, options, archive = [] }: Props) {
    const can = useLeakShieldCan();
    const [pdfBusy, setPdfBusy] = useState(false);

    const query = (f: Filters) => Object.fromEntries(Object.entries(f).filter(([, v]) => v !== null && v !== ''));
    const apply = (changes: Partial<Filters>) => router.get('/leakshield/reports', query({ ...filters, ...changes }), { preserveState: true, preserveScroll: true, replace: true });

    const csvUrl = `/leakshield/reports/export?${new URLSearchParams(query(filters) as Record<string, string>).toString()}`;

    const exportPdf = async () => {
        const element = document.getElementById('leakshield-report-document');

        if (!element) {
            return;
        }

        setPdfBusy(true);

        try {
            // The export is recorded in the audit log before the file is drawn
            await fetch('/leakshield/reports/pdf-exported', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...csrfHeaders() },
                body: JSON.stringify({ ...query(filters), rows: report.total }),
            });
            const module = await import('html2pdf.js');
            const html2pdf = (module as { default?: unknown }).default ?? module;
            await (html2pdf as any)()
                .set({
                    margin: [10, 10, 12, 10],
                    filename: `LeakShield_${report.kind}_report_${filters.from}_to_${filters.to}.pdf`,
                    image: { type: 'jpeg', quality: 0.98 },
                    html2canvas: { scale: 2, useCORS: true, logging: false },
                    jsPDF: { unit: 'mm', format: 'a4', orientation: 'landscape' },
                    pagebreak: { mode: ['css', 'legacy'] },
                })
                .from(element)
                .save();
            toast.success('Masked PDF report downloaded.');
        } catch {
            toast.error('The PDF could not be generated here; opening the print dialog instead.');
            window.print();
        } finally {
            setPdfBusy(false);
        }
    };

    const groups = Object.entries(report.groups).filter(([, items]) => items.length > 0);

    return (
        <LeakShieldLayout
            title="Reports"
            description="Masked reports of policy-match alerts and scan results, grouped by severity, rule type, file type and time period. Exports contain counts, metadata and masked examples only."
            actions={
                can['reports.export'] && (
                    <>
                        <a href={csvUrl} className={buttonStyles.secondary}>
                            <FileSpreadsheet className="h-4 w-4" />
                            Export CSV
                        </a>
                        <button type="button" onClick={exportPdf} disabled={pdfBusy} className={buttonStyles.primary}>
                            {pdfBusy ? <Loader2 className="h-4 w-4 animate-spin" /> : <FileDown className="h-4 w-4" />}
                            Export PDF
                        </button>
                    </>
                )
            }
        >
            <Head title="LeakShield reports" />

            <TabNavigation
                tabs={options.kinds.map((k) => ({ id: k.value, label: k.label }))}
                activeTab={filters.kind}
                onChange={(id) => apply({ kind: id as Filters['kind'] })}
                ariaLabel="Report"
            />

            <FilterBar activeCount={[filters.severity, filters.status, filters.policy, filters.folder, filters.extension].filter(Boolean).length}>
                <DateRangeFilter from={filters.from} to={filters.to} onChange={(from, to) => apply({ from, to })} label={filters.kind === 'alerts' ? 'First seen' : 'Scanned'} />
                <SelectFilter label="Group periods by day" value={filters.period === 'day' ? '' : filters.period} onChange={(v) => apply({ period: (v || 'day') as Filters['period'] })} options={options.periods.filter((p) => p.value !== 'day').map((p) => ({ ...p, label: `Group by ${p.label.toLowerCase()}` }))} />
                {filters.kind === 'alerts' && (
                    <>
                        <SelectFilter label="All severities" value={filters.severity ?? ''} onChange={(v) => apply({ severity: v || null })} options={options.severities} />
                        <SelectFilter label="All statuses" value={filters.status ?? ''} onChange={(v) => apply({ status: v || null })} options={options.statuses} />
                        <SelectFilter label="All policies" value={filters.policy ? String(filters.policy) : ''} onChange={(v) => apply({ policy: v ? Number(v) : null })} options={options.policies} />
                    </>
                )}
                <SelectFilter label="All folders" value={filters.folder ? String(filters.folder) : ''} onChange={(v) => apply({ folder: v ? Number(v) : null })} options={options.folders} />
                <SelectFilter label="All file types" value={filters.extension ?? ''} onChange={(v) => apply({ extension: v || null })} options={options.extensions} />
            </FilterBar>

            <div id="leakshield-report-document" className="space-y-5 bg-[var(--tng-slate-50)]">
                <div className="flex items-center gap-3 rounded-xl border border-slate-200 bg-white px-4 py-3">
                    <LeakShieldMark className="h-10 w-9" />
                    <div className="min-w-0 flex-1">
                        <p className="text-[15px] font-bold text-slate-900">
                            LeakShield {filters.kind === 'alerts' ? 'policy-match alerts' : 'scan results'} report
                        </p>
                        <p className="text-xs text-slate-500">
                            City Government of Mati · TrackNGo · {filters.from} to {filters.to} · generated {formatDateTime(new Date().toISOString())}
                        </p>
                    </div>
                    <div className="text-right text-xs text-slate-600">
                        <p>
                            <span className="text-lg font-semibold text-slate-900">{report.total.toLocaleString('en-US')}</span> {filters.kind === 'alerts' ? 'alerts' : 'files'}
                        </p>
                        <p>
                            {report.matches.toLocaleString('en-US')} {filters.kind === 'alerts' ? 'matches' : 'findings'}
                            {report.flagged !== undefined && ` · ${report.flagged} flagged`}
                        </p>
                    </div>
                </div>

                {groups.length > 0 && (
                    <div className="grid gap-5 md:grid-cols-2 xl:grid-cols-3">
                        {groups.map(([key, items]) => (
                            <Panel key={key} title={GROUP_TITLES[key] ?? key} className="break-inside-avoid">
                                <div className="px-4 py-4 sm:px-5">
                                    <BarList caption={GROUP_TITLES[key] ?? key} items={items.slice(0, 10).map((g) => ({ key: g.key, label: g.label, value: g.count }))} />
                                </div>
                            </Panel>
                        ))}
                    </div>
                )}

                <Panel title={filters.kind === 'alerts' ? 'Alerts' : 'Scanned files'} description={report.rows.length >= 2000 ? 'The first 2,000 rows; narrow the filters for the rest.' : undefined}>
                    <div className="overflow-x-auto">
                        {filters.kind === 'alerts' ? <AlertTable rows={report.rows as AlertRow[]} /> : <FileTable rows={report.rows as ScanFileRow[]} />}
                    </div>
                </Panel>

                <MaskedNotice>This report holds counts, file metadata, SHA-256 fingerprints and masked examples only. It is suitable for compliance reporting to the National Privacy Commission (RA 10173).</MaskedNotice>
            </div>

            {can['reports.export'] && (
                <Panel title="Saved weekly reports" description="Masked CSV exports the scheduler saves on the server every Monday (alerts and scan results of the past week)">
                    {archive.length === 0 ? (
                        <p className="px-4 py-4 text-xs text-slate-500 sm:px-5">None saved yet. They appear after the first Monday the scheduler runs, or when the Administrator exports from Settings.</p>
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {archive.slice(0, 12).map((f) => (
                                <li key={f.name} className="flex items-center justify-between gap-3 px-4 py-2 sm:px-5">
                                    <span className="min-w-0 truncate font-mono text-xs text-slate-700">{f.name}</span>
                                    <span className="flex shrink-0 items-center gap-3 text-xs text-slate-500">
                                        {formatDateTime(f.created_at)}
                                        <a href={`/leakshield/reports/archive/${f.name}`} className={buttonStyles.ghost}>
                                            <FileSpreadsheet className="h-3.5 w-3.5" /> Download
                                        </a>
                                    </span>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            )}
        </LeakShieldLayout>
    );
}

function AlertTable({ rows }: { rows: AlertRow[] }) {
    if (!rows.length) {
        return <p className="px-5 py-8 text-center text-sm text-slate-500">No alerts in this period.</p>;
    }

    return (
        <table className={tableStyles.table}>
            <thead className={tableStyles.head}>
                <tr>
                    <th className={tableStyles.th}>Alert</th>
                    <th className={tableStyles.th}>Severity</th>
                    <th className={tableStyles.th}>Policy</th>
                    <th className={tableStyles.th}>File</th>
                    <th className={`${tableStyles.th} text-right`}>Matches</th>
                    <th className={tableStyles.th}>Detected (counts)</th>
                    <th className={tableStyles.th}>Masked examples</th>
                    <th className={tableStyles.th}>Status</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((a) => (
                    <tr key={a.id} className={`${tableStyles.row} break-inside-avoid`}>
                        <td className={`${tableStyles.td} whitespace-nowrap`}>
                            #{a.id}
                            <p className="text-xs text-slate-500">{formatDateTime(a.first_seen_at)}</p>
                        </td>
                        <td className={tableStyles.td}>
                            <SeverityBadge severity={a.severity} />
                        </td>
                        <td className={`${tableStyles.td} max-w-[200px]`}>{a.policy_name}</td>
                        <td className={`${tableStyles.td} max-w-[220px]`}>
                            <p className="truncate">{a.file_name}</p>
                            <p className="text-[11px] text-slate-500">
                                {a.folder?.name ?? '—'} · {a.extension.toUpperCase()} · {shortHash(a.sha256)}
                            </p>
                        </td>
                        <td className={`${tableStyles.td} text-right tabular-nums`}>{a.match_count.toLocaleString('en-US')}</td>
                        <td className={`${tableStyles.td} min-w-[180px]`}>
                            <EntityChips counts={a.entity_counts} max={3} />
                        </td>
                        <td className={`${tableStyles.td} font-mono text-xs`}>{a.masked_examples?.join(', ') || '—'}</td>
                        <td className={tableStyles.td}>
                            <AlertStatusBadge status={a.status} />
                        </td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}

function FileTable({ rows }: { rows: ScanFileRow[] }) {
    if (!rows.length) {
        return <p className="px-5 py-8 text-center text-sm text-slate-500">No files scanned in this period.</p>;
    }

    return (
        <table className={tableStyles.table}>
            <thead className={tableStyles.head}>
                <tr>
                    <th className={tableStyles.th}>Scanned</th>
                    <th className={tableStyles.th}>File</th>
                    <th className={tableStyles.th}>Folder</th>
                    <th className={`${tableStyles.th} text-right`}>Findings</th>
                    <th className={tableStyles.th}>Detected (counts)</th>
                    <th className={tableStyles.th}>Flagged</th>
                </tr>
            </thead>
            <tbody>
                {rows.map((f) => (
                    <tr key={f.id} className={`${tableStyles.row} break-inside-avoid`}>
                        <td className={`${tableStyles.td} whitespace-nowrap`}>
                            {formatDateTime(f.scanned_at)}
                            <p className="text-xs text-slate-500">Scan #{f.scan_id}</p>
                        </td>
                        <td className={`${tableStyles.td} max-w-[240px]`}>
                            <p className="truncate">{f.file_name}</p>
                            <p className="text-[11px] text-slate-500">
                                {f.extension.toUpperCase()} · {formatBytes(f.size_bytes)} · {shortHash(f.sha256)}
                            </p>
                        </td>
                        <td className={tableStyles.td}>{f.folder?.name ?? '—'}</td>
                        <td className={`${tableStyles.td} text-right tabular-nums`}>{f.findings_total.toLocaleString('en-US')}</td>
                        <td className={`${tableStyles.td} min-w-[180px]`}>
                            <EntityChips counts={f.entity_counts} max={3} />
                        </td>
                        <td className={tableStyles.td}>{f.is_flagged ? <span className="text-xs font-medium text-rose-700">Yes</span> : <span className="text-xs text-slate-500">No</span>}</td>
                    </tr>
                ))}
            </tbody>
        </table>
    );
}
