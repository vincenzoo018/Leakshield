import { Head, Link, useForm } from '@inertiajs/react';
import { History, Loader2, Sparkles } from 'lucide-react';
import type { FormEvent } from 'react';
import LeakShieldLayout, { useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { AlertStatusBadge, Detail, EntityChips, Field, FolderKindBadge, HashText, MaskedNotice, SeverityBadge, fieldStyles } from '@/components/leakshield/ui';
import { EmptyState, Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { formatDateTime } from '@/lib/cart';
import type { AlertRow, AlertStatus, AuditRow, MaskedFinding, Option, PolicyRow, ScanFileRow } from '@/lib/leakshield';
import { ALERT_STATUS, METHOD_LABEL } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Props = {
    alert: AlertRow;
    policy: PolicyRow | null;
    file: ScanFileRow | null;
    findings: MaskedFinding[];
    findings_shown: number;
    history: AuditRow[];
    related: AlertRow[];
    statuses: Option[];
    maxNote: number;
};

export default function LeakShieldAlertShow({ alert, policy, file, findings, history, related, statuses, maxNote }: Props) {
    const can = useLeakShieldCan();
    const form = useForm<{ status: AlertStatus; note: string }>({ status: alert.status, note: '' });

    // Analysts move alerts between Open, Valid and False positive; only the DPO resolves (or reopens a resolved one)
    const allowed = (status: string) => can['alerts.resolve'] || (status !== 'resolved' && alert.status !== 'resolved');
    const canReview = can['alerts.review'] && (alert.status !== 'resolved' || can['alerts.resolve']);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(`/leakshield/alerts/${alert.id}/review`, { preserveScroll: true, onSuccess: () => form.setData('note', '') });
    };

    return (
        <LeakShieldLayout
            title={`Alert #${alert.id}: ${alert.policy_name}`}
            description={alert.reason}
            actions={
                <Link href="/leakshield/alerts" className={buttonStyles.secondary}>
                    All alerts
                </Link>
            }
        >
            <Head title={`Alert #${alert.id}`} />

            <div className="grid gap-5 xl:grid-cols-3">
                <div className="space-y-5 xl:col-span-2">
                    <Panel
                        title="What was found"
                        aside={
                            <span className="flex items-center gap-1.5">
                                <SeverityBadge severity={alert.severity} />
                                <AlertStatusBadge status={alert.status} />
                            </span>
                        }
                    >
                        <dl className="grid grid-cols-2 gap-4 px-4 py-4 sm:px-5 md:grid-cols-3">
                            <Detail label="File" className="col-span-2 md:col-span-3">
                                <span className="font-medium">{alert.file_name}</span>
                                <span className="block font-mono text-xs text-slate-500">{alert.file_path}</span>
                            </Detail>
                            <Detail label="Folder">
                                <span className="inline-flex flex-wrap items-center gap-1.5">
                                    {alert.folder?.name ?? 'Removed folder'} <FolderKindBadge kind={alert.folder_kind} />
                                </span>
                            </Detail>
                            <Detail label="SHA-256">
                                <HashText hash={alert.sha256} />
                            </Detail>
                            <Detail label="Matches">{alert.match_count.toLocaleString('en-US')}</Detail>
                            <Detail label="First seen">{formatDateTime(alert.first_seen_at)}</Detail>
                            <Detail label="Last seen">
                                {formatDateTime(alert.last_seen_at)}
                                {alert.last_scan_id && (
                                    <Link href={`/leakshield/scans/${alert.last_scan_id}`} className="ml-1 text-xs text-[#0066cc] hover:underline">
                                        scan #{alert.last_scan_id}
                                    </Link>
                                )}
                            </Detail>
                            <Detail label="Emailed">{alert.emailed_at ? formatDateTime(alert.emailed_at) : 'No'}</Detail>
                            <Detail label="Detected data types (counts)" className="col-span-2 md:col-span-3">
                                <EntityChips counts={alert.entity_counts} max={12} />
                            </Detail>
                        </dl>
                    </Panel>

                    <MaskedNotice />

                    <Panel
                        title="Masked findings"
                        description={
                            file && file.findings_total > findings.length
                                ? `Showing ${findings.length} masked examples of the policy's data types; counts above are exact.`
                                : 'The policy’s data types in this file.'
                        }
                        aside={
                            alert.scan_file_id && (
                                <Link href={`/leakshield/files/${alert.scan_file_id}`} className={buttonStyles.ghost}>
                                    All findings in the file
                                </Link>
                            )
                        }
                    >
                        {findings.length === 0 ? (
                            <EmptyState icon={Sparkles} title="No masked examples kept" message="Counts are kept for every scan; masked examples come from the latest scan of the file." />
                        ) : (
                            <div className="max-h-[420px] overflow-auto">
                                <table className={tableStyles.table}>
                                    <thead className={`${tableStyles.head} sticky top-0`}>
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
                                                <td className={tableStyles.td}>{f.label}</td>
                                                <td className={`${tableStyles.td} font-mono text-slate-900`}>{f.masked_value}</td>
                                                <td className={`${tableStyles.td} whitespace-nowrap text-slate-600`}>{f.location}</td>
                                                <td className={`${tableStyles.td} text-right tabular-nums`}>{Math.round(f.score * 100)}%</td>
                                                <td className={`${tableStyles.td} whitespace-nowrap`}>
                                                    {METHOD_LABEL[f.method] ?? f.method}
                                                    {f.context_boosted && <span className="ml-1 text-[11px] text-teal-700">+ context</span>}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        )}
                    </Panel>

                    {related.length > 0 && (
                        <Panel title="Other alerts for this file">
                            <ul className="divide-y divide-slate-100">
                                {related.map((r) => (
                                    <li key={r.id}>
                                        <Link href={`/leakshield/alerts/${r.id}`} className="flex flex-wrap items-center gap-x-3 gap-y-1 px-4 py-2.5 hover:bg-slate-50 sm:px-5">
                                            <SeverityBadge severity={r.severity} />
                                            <span className="text-[13px] font-medium text-slate-900">
                                                #{r.id} {r.policy_name}
                                            </span>
                                            <span className="ml-auto">
                                                <AlertStatusBadge status={r.status} />
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </Panel>
                    )}
                </div>

                <div className="space-y-5">
                    <Panel title="Review" description={ALERT_STATUS[alert.status].hint}>
                        <div className="px-4 py-4 sm:px-5">
                            {alert.reviewer && (
                                <p className="mb-3 rounded-lg bg-slate-50 px-3 py-2 text-xs text-slate-600">
                                    Last reviewed by <span className="font-medium text-slate-800">{alert.reviewer}</span> on {formatDateTime(alert.reviewed_at)}
                                    {alert.review_note && <span className="mt-1 block text-slate-700">“{alert.review_note}”</span>}
                                </p>
                            )}
                            {canReview ? (
                                <form onSubmit={submit} className="space-y-3">
                                    <Field label="Status" required error={form.errors.status}>
                                        <div className="grid grid-cols-2 gap-1.5">
                                            {statuses.map((s) => (
                                                <label
                                                    key={s.value}
                                                    className={cn(
                                                        'flex cursor-pointer items-center gap-2 rounded-lg border px-2.5 py-2 text-[13px]',
                                                        form.data.status === s.value ? 'border-[#0066cc] bg-blue-50 font-medium text-[#0066cc]' : 'border-slate-200 text-slate-700',
                                                        !allowed(s.value) && 'cursor-not-allowed opacity-40',
                                                    )}
                                                >
                                                    <input
                                                        type="radio"
                                                        name="status"
                                                        value={s.value}
                                                        className="sr-only"
                                                        disabled={!allowed(s.value)}
                                                        checked={form.data.status === s.value}
                                                        onChange={() => form.setData('status', s.value as AlertStatus)}
                                                    />
                                                    {s.label}
                                                </label>
                                            ))}
                                        </div>
                                    </Field>
                                    <Field
                                        label="Note"
                                        required={form.data.status === 'false_positive'}
                                        error={form.errors.note}
                                        hint={`${form.data.note.length}/${maxNote}. Describe the finding by type and count only; never paste the data itself.`}
                                    >
                                        <textarea
                                            rows={4}
                                            maxLength={maxNote}
                                            value={form.data.note}
                                            onChange={(e) => form.setData('note', e.target.value)}
                                            className={fieldStyles.textarea}
                                            placeholder={form.data.status === 'false_positive' ? 'Why is this not sensitive data?' : 'What was checked, what should happen to the file'}
                                        />
                                    </Field>
                                    <button type="submit" disabled={form.processing || (form.data.status === alert.status && !form.data.note.trim())} className={`${buttonStyles.primary} w-full`}>
                                        {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                                        Save review
                                    </button>
                                    {!can['alerts.resolve'] && <p className="text-xs text-slate-500">Only the Data Protection Officer can mark an alert Resolved.</p>}
                                </form>
                            ) : (
                                <p className="text-sm text-slate-600">
                                    {can['alerts.review'] ? 'This alert is resolved; only the Data Protection Officer can reopen it.' : 'Your role can view alerts; the Security Analyst and the Data Protection Officer review them.'}
                                </p>
                            )}
                        </div>
                    </Panel>

                    {policy && (
                        <Panel title="Policy">
                            <div className="space-y-2 px-4 py-4 text-[13px] sm:px-5">
                                <p className="font-medium text-slate-900">{policy.name}</p>
                                {policy.description && <p className="text-slate-600">{policy.description}</p>}
                                <p className="text-slate-700">{policy.condition}</p>
                                <p className="text-xs text-slate-500">Data types: {policy.entity_labels.join(', ')}</p>
                                <Link href="/leakshield/policies" className="text-xs text-[#0066cc] hover:underline">
                                    All policies
                                </Link>
                            </div>
                        </Panel>
                    )}

                    <Panel title="History" description="From the audit log">
                        {history.length === 0 ? (
                            <EmptyState icon={History} title="No history" />
                        ) : (
                            <ol className="space-y-3 px-4 py-4 sm:px-5">
                                {history.map((h) => (
                                    <li key={h.id} className="border-l-2 border-slate-200 pl-3">
                                        <p className="text-xs font-semibold text-slate-800">{h.event_label}</p>
                                        <p className="text-xs text-slate-600">{h.description}</p>
                                        <p className="text-[11px] text-slate-500">
                                            {h.user_name ?? 'System'}
                                            {h.user_role ? ` · ${h.user_role}` : ''} · {formatDateTime(h.created_at)}
                                        </p>
                                    </li>
                                ))}
                            </ol>
                        )}
                    </Panel>
                </div>
            </div>
        </LeakShieldLayout>
    );
}
