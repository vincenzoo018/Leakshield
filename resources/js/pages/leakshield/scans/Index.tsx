import { Head, Link, router } from '@inertiajs/react';
import { ScanSearch } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout, { useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { RunScanModal } from '@/components/leakshield/RunScanModal';
import { ScanStatusBadge } from '@/components/leakshield/ui';
import { EmptyState, FilterBar, Panel, SelectFilter, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ServerPagination } from '@/components/trackngo/cart/ServerPagination';
import type { Pagination } from '@/lib/cart';
import { formatDateTime } from '@/lib/cart';
import type { FolderRow, ScanRow } from '@/lib/leakshield';

type Props = {
    scans: ScanRow[];
    pagination: Pagination;
    filters: { status: string | null; trigger: string | null };
    folders: FolderRow[];
};

export default function LeakShieldScans({ scans, pagination, filters, folders }: Props) {
    const can = useLeakShieldCan();
    const [scanOpen, setScanOpen] = useState(false);

    const apply = (changes: Partial<Props['filters']>) => {
        const next = { ...filters, ...changes };
        router.get('/leakshield/scans', Object.fromEntries(Object.entries(next).filter(([, v]) => v)), { preserveState: true, preserveScroll: true, replace: true });
    };

    return (
        <LeakShieldLayout
            title="Scans"
            description="On-demand scans (Security Analyst) and scheduled scans of the approved folders. Open a scan to see each file's counts and masked findings."
            actions={
                can.scan && (
                    <button type="button" onClick={() => setScanOpen(true)} className={buttonStyles.primary}>
                        <ScanSearch className="h-4 w-4" />
                        Run scan
                    </button>
                )
            }
        >
            <Head title="LeakShield scans" />

            <FilterBar activeCount={[filters.status, filters.trigger].filter(Boolean).length}>
                <SelectFilter
                    label="All statuses"
                    value={filters.status ?? ''}
                    onChange={(v) => apply({ status: v || null })}
                    options={[
                        { value: 'completed', label: 'Completed' },
                        { value: 'failed', label: 'Failed' },
                        { value: 'running', label: 'Running' },
                    ]}
                />
                <SelectFilter
                    label="On demand and scheduled"
                    value={filters.trigger ?? ''}
                    onChange={(v) => apply({ trigger: v || null })}
                    options={[
                        { value: 'on_demand', label: 'On demand' },
                        { value: 'scheduled', label: 'Scheduled' },
                    ]}
                />
            </FilterBar>

            <Panel title={`${pagination.total} scan${pagination.total === 1 ? '' : 's'}`}>
                {scans.length === 0 ? (
                    <EmptyState icon={ScanSearch} title="No scans" message={can.scan ? 'Run a scan of the approved folders.' : 'Nothing matches these filters.'} />
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className={tableStyles.table}>
                                <thead className={tableStyles.head}>
                                    <tr>
                                        <th className={tableStyles.th}>Scan</th>
                                        <th className={tableStyles.th}>Folders</th>
                                        <th className={tableStyles.th}>Started</th>
                                        <th className={`${tableStyles.th} text-right`}>Files</th>
                                        <th className={`${tableStyles.th} text-right`}>Flagged</th>
                                        <th className={`${tableStyles.th} text-right`}>Findings</th>
                                        <th className={`${tableStyles.th} text-right`}>New alerts</th>
                                        <th className={tableStyles.th}>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {scans.map((s) => (
                                        <tr key={s.id} className={tableStyles.row}>
                                            <td className={tableStyles.td}>
                                                <Link href={`/leakshield/scans/${s.id}`} className="font-medium whitespace-nowrap text-[#0066cc] hover:underline">
                                                    #{s.id}
                                                </Link>
                                                <p className="text-xs whitespace-nowrap text-slate-500">
                                                    {s.trigger_label} · {s.started_by}
                                                </p>
                                            </td>
                                            <td className={`${tableStyles.td} max-w-[260px]`}>
                                                <p className="truncate" title={s.folders.map((f) => f.name).join(', ')}>
                                                    {s.folders.map((f) => f.name).join(', ') || '—'}
                                                </p>
                                            </td>
                                            <td className={`${tableStyles.td} whitespace-nowrap`}>
                                                {formatDateTime(s.started_at)}
                                                {s.duration !== null && <p className="text-xs text-slate-500">{s.duration}s</p>}
                                            </td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>
                                                {s.files_scanned}
                                                {(s.files_failed > 0 || s.files_skipped > 0) && (
                                                    <p className="text-xs text-amber-700">{s.files_failed + s.files_skipped} not read</p>
                                                )}
                                            </td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>{s.files_flagged}</td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>{s.findings_total.toLocaleString('en-US')}</td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>{s.alerts_raised}</td>
                                            <td className={tableStyles.td}>
                                                <ScanStatusBadge status={s.status} />
                                                {s.error && (
                                                    <p className="mt-1 max-w-[220px] text-xs text-rose-600" title={s.error}>
                                                        {s.error.length > 80 ? `${s.error.slice(0, 80)}…` : s.error}
                                                    </p>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <ServerPagination pagination={pagination} itemLabel="scans" />
                    </>
                )}
            </Panel>

            {can.scan && <RunScanModal folders={folders} open={scanOpen} onClose={() => setScanOpen(false)} />}
        </LeakShieldLayout>
    );
}
