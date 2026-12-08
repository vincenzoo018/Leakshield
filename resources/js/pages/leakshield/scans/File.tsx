import { Head, Link, router } from '@inertiajs/react';
import { EyeOff, Sparkles } from 'lucide-react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { AlertStatusBadge, Detail, FolderKindBadge, HashText, MaskedNotice, SeverityBadge } from '@/components/leakshield/ui';
import { EmptyState, Panel, SelectFilter, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ServerPagination } from '@/components/trackngo/cart/ServerPagination';
import type { Pagination } from '@/lib/cart';
import { formatDateTime } from '@/lib/cart';
import type { AlertRow, MaskedFinding, ScanFileRow } from '@/lib/leakshield';
import { METHOD_LABEL, formatBytes } from '@/lib/leakshield';

type Props = {
    file: ScanFileRow;
    findings: MaskedFinding[];
    pagination: Pagination;
    type: string | null;
    stored: number;
    alerts: AlertRow[];
};

export default function LeakShieldFile({ file, findings, pagination, type, stored, alerts }: Props) {
    return (
        <LeakShieldLayout
            title={file.file_name}
            description="Masked findings of this file as scanned. The original values were never stored."
            actions={
                <Link href={`/leakshield/scans/${file.scan_id}`} className={buttonStyles.secondary}>
                    Back to scan #{file.scan_id}
                </Link>
            }
        >
            <Head title={`Findings · ${file.file_name}`} />

            <Panel title="File">
                <dl className="grid grid-cols-2 gap-4 px-4 py-4 sm:px-5 md:grid-cols-4">
                    <Detail label="Path" className="col-span-2">
                        <span className="font-mono text-xs">{file.path}</span>
                    </Detail>
                    <Detail label="Folder">
                        <span className="inline-flex flex-wrap items-center gap-1.5">
                            {file.folder?.name ?? '—'} <FolderKindBadge kind={file.folder?.kind} />
                        </span>
                    </Detail>
                    <Detail label="Scanned">{formatDateTime(file.scanned_at)}</Detail>
                    <Detail label="SHA-256">
                        <HashText hash={file.sha256} />
                    </Detail>
                    <Detail label="Type / size">
                        {file.extension.toUpperCase()} · {formatBytes(file.size_bytes)}
                    </Detail>
                    <Detail label="Records read">{file.records.toLocaleString('en-US')}</Detail>
                    <Detail label="Findings">{file.findings_total.toLocaleString('en-US')}</Detail>
                </dl>
            </Panel>

            {alerts.length > 0 && (
                <Panel title="Alerts for this file">
                    <ul className="divide-y divide-slate-100">
                        {alerts.map((a) => (
                            <li key={a.id}>
                                <Link href={`/leakshield/alerts/${a.id}`} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 hover:bg-slate-50 sm:px-5">
                                    <SeverityBadge severity={a.severity} />
                                    <span className="text-[13px] font-medium text-slate-900">{a.policy_name}</span>
                                    <span className="text-xs text-slate-500">{a.reason}</span>
                                    <span className="ml-auto">
                                        <AlertStatusBadge status={a.status} />
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </Panel>
            )}

            <MaskedNotice />

            <Panel
                title="Masked findings"
                description={stored < file.findings_total ? `The first ${stored.toLocaleString('en-US')} of ${file.findings_total.toLocaleString('en-US')} findings are kept as masked examples; the counts are exact.` : undefined}
                aside={
                    <SelectFilter
                        className="w-60"
                        label="All data types"
                        value={type ?? ''}
                        onChange={(v) => router.get(`/leakshield/files/${file.id}`, v ? { type: v } : {}, { preserveScroll: true, preserveState: true, replace: true })}
                        options={file.entity_counts.map((c) => ({ value: c.type, label: `${c.label} (${c.count})` }))}
                    />
                }
            >
                {findings.length === 0 ? (
                    <EmptyState icon={EyeOff} title="No findings" message="No sensitive data was detected in this file." />
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className={tableStyles.table}>
                                <thead className={tableStyles.head}>
                                    <tr>
                                        <th className={tableStyles.th}>Data type</th>
                                        <th className={tableStyles.th}>Masked value</th>
                                        <th className={tableStyles.th}>Where</th>
                                        <th className={`${tableStyles.th} text-right`}>Confidence</th>
                                        <th className={tableStyles.th}>Detected by</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {findings.map((f) => (
                                        <tr key={f.id} className={tableStyles.row}>
                                            <td className={tableStyles.td}>
                                                <p className="font-medium text-slate-800">{f.label}</p>
                                                <p className="font-mono text-[11px] text-slate-500">{f.entity_type}</p>
                                            </td>
                                            <td className={`${tableStyles.td} font-mono text-[13px] text-slate-900`}>{f.masked_value}</td>
                                            <td className={`${tableStyles.td} whitespace-nowrap text-slate-600`}>{f.location}</td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>{Math.round(f.score * 100)}%</td>
                                            <td className={tableStyles.td}>
                                                <span className="whitespace-nowrap">{METHOD_LABEL[f.method] ?? f.method}</span>
                                                {f.context_boosted && (
                                                    <span className="mt-0.5 flex items-center gap-1 text-[11px] whitespace-nowrap text-teal-700" title="A context word near the value raised the confidence">
                                                        <Sparkles className="h-3 w-3" /> context word
                                                    </span>
                                                )}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <ServerPagination pagination={pagination} itemLabel="findings" />
                    </>
                )}
            </Panel>
        </LeakShieldLayout>
    );
}
