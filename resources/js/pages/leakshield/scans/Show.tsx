import { Head, Link, router } from '@inertiajs/react';
import { FileSearch, FileWarning } from 'lucide-react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { Detail, EntityChips, FolderKindBadge, HashText, MaskedNotice, ScanStatusBadge, SeverityBadge, AlertStatusBadge } from '@/components/leakshield/ui';
import { EmptyState, Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import TabNavigation from '@/components/trackngo/TabNavigation';
import { formatDateTime } from '@/lib/cart';
import type { AlertRow, ScanFileRow, ScanRow } from '@/lib/leakshield';
import { formatBytes } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type View = 'all' | 'flagged' | 'clean' | 'problems';

type Props = {
    scan: ScanRow;
    files: ScanFileRow[];
    view: View;
    tally: Record<View, number>;
    alerts: AlertRow[];
};

export default function LeakShieldScanShow({ scan, files, view, tally, alerts }: Props) {
    const engine = scan.engine ?? {};

    return (
        <LeakShieldLayout
            title={`Scan #${scan.id}`}
            description={`${scan.trigger_label} scan of ${scan.folders.map((f) => f.name).join(', ') || 'no folder'}, started by ${scan.started_by}.`}
            actions={
                <Link href="/leakshield/scans" className={buttonStyles.secondary}>
                    Scan history
                </Link>
            }
        >
            <Head title={`Scan #${scan.id}`} />

            <Panel title="Summary" aside={<ScanStatusBadge status={scan.status} />}>
                <dl className="grid grid-cols-2 gap-4 px-4 py-4 sm:px-5 md:grid-cols-4">
                    <Detail label="Started">{formatDateTime(scan.started_at)}</Detail>
                    <Detail label="Duration">{scan.duration !== null ? `${scan.duration} s` : '—'}</Detail>
                    <Detail label="Files scanned / flagged">
                        {scan.files_scanned} / {scan.files_flagged}
                    </Detail>
                    <Detail label="Findings / new alerts">
                        {scan.findings_total.toLocaleString('en-US')} / {scan.alerts_raised}
                    </Detail>
                    <Detail label="Not read">{scan.files_failed + scan.files_skipped}</Detail>
                    <Detail label="Engine" className="md:col-span-3">
                        {engine.name
                            ? `${engine.name} · presidio-analyzer ${engine.presidio_analyzer ?? '?'} · spaCy ${engine.spacy ?? '?'} (${engine.model ?? '?'}) · Python ${engine.python ?? '?'}`
                            : '—'}
                    </Detail>
                </dl>
                {scan.error && <p className="border-t border-rose-100 bg-rose-50 px-4 py-3 text-sm text-rose-700 sm:px-5">{scan.error}</p>}
                {Array.isArray((scan.engine as Record<string, unknown> | null)?.warnings) && ((scan.engine as Record<string, unknown>).warnings as string[]).length > 0 && (
                    <div className="border-t border-amber-100 bg-amber-50 px-4 py-3 text-xs text-amber-900 sm:px-5">
                        <p className="font-semibold">Custom rules not used in this scan:</p>
                        {((scan.engine as Record<string, unknown>).warnings as string[]).map((w) => (
                            <p key={w}>{w}</p>
                        ))}
                    </div>
                )}
            </Panel>

            {alerts.length > 0 && (
                <Panel title={`Alerts raised by this scan (${alerts.length})`}>
                    <ul className="divide-y divide-slate-100">
                        {alerts.map((a) => (
                            <li key={a.id}>
                                <Link href={`/leakshield/alerts/${a.id}`} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 hover:bg-slate-50 sm:px-5">
                                    <SeverityBadge severity={a.severity} />
                                    <span className="text-[13px] font-medium text-slate-900">{a.policy_name}</span>
                                    <span className="text-xs text-slate-500">{a.file_name}</span>
                                    <span className="ml-auto">
                                        <AlertStatusBadge status={a.status} />
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            <TabNavigation
                tabs={[
                    { id: 'all', label: 'All files', count: tally.all },
                    { id: 'flagged', label: 'Flagged', count: tally.flagged },
                    { id: 'clean', label: 'No policy match', count: tally.clean },
                    { id: 'problems', label: 'Not read', count: tally.problems },
                ]}
                activeTab={view}
                onChange={(id) => router.get(`/leakshield/scans/${scan.id}`, id === 'all' ? {} : { view: id }, { preserveScroll: true, preserveState: true, replace: true })}
                ariaLabel="Files"
            />

            <Panel title="Files" description="Counts per data type only. Open a file for its masked findings.">
                {files.length === 0 ? (
                    <EmptyState icon={FileSearch} title="No files" message="Nothing in this view." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>File</th>
                                    <th className={tableStyles.th}>Folder</th>
                                    <th className={tableStyles.th}>SHA-256</th>
                                    <th className={`${tableStyles.th} text-right`}>Findings</th>
                                    <th className={tableStyles.th}>Detected data types</th>
                                </tr>
                            </thead>
                            <tbody>
                                {files.map((f) => (
                                    <tr key={f.id} className={cn(tableStyles.row, f.is_flagged && 'bg-rose-50/30')}>
                                        <td className={`${tableStyles.td} max-w-[280px]`}>
                                            <div className="flex items-start gap-1.5">
                                                {f.is_flagged && <FileWarning className="mt-0.5 h-3.5 w-3.5 shrink-0 text-rose-500" aria-label="Flagged" />}
                                                <div className="min-w-0">
                                                    {f.status === 'scanned' ? (
                                                        <Link href={`/leakshield/files/${f.id}`} className="block truncate font-medium text-[#0066cc] hover:underline" title={f.relative_path}>
                                                            {f.file_name}
                                                        </Link>
                                                    ) : (
                                                        <span className="block truncate font-medium text-slate-700" title={f.relative_path}>
                                                            {f.file_name}
                                                        </span>
                                                    )}
                                                    <p className="truncate text-xs text-slate-500" title={f.path}>
                                                        {f.relative_path} · {f.extension.toUpperCase()} · {formatBytes(f.size_bytes)}
                                                        {f.status === 'scanned' && ` · ${f.records} records`}
                                                    </p>
                                                    {f.status !== 'scanned' && (
                                                        <p className="text-xs text-amber-700">
                                                            <ScanStatusBadge status={f.status} /> {f.error}
                                                        </p>
                                                    )}
                                                    {f.truncated && <p className="text-xs text-amber-700">Very large file: scanned up to the character limit.</p>}
                                                    {f.note && <p className="text-xs text-amber-700">{f.note}</p>}
                                                </div>
                                            </div>
                                        </td>
                                        <td className={tableStyles.td}>
                                            <p className="whitespace-nowrap">{f.folder?.name ?? '—'}</p>
                                            <FolderKindBadge kind={f.folder?.kind} />
                                        </td>
                                        <td className={tableStyles.td}>
                                            <HashText hash={f.sha256} />
                                        </td>
                                        <td className={`${tableStyles.td} text-right tabular-nums`}>
                                            {f.findings_total.toLocaleString('en-US')}
                                            {!!f.alerts && <p className="text-xs whitespace-nowrap text-rose-600">{f.alerts} alert{f.alerts === 1 ? '' : 's'}</p>}
                                        </td>
                                        <td className={`${tableStyles.td} min-w-[220px]`}>{f.status === 'scanned' ? <EntityChips counts={f.entity_counts} max={4} /> : '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>

            <MaskedNotice />
        </LeakShieldLayout>
    );
}
