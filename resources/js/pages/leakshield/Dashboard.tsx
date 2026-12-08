import { Head, Link } from '@inertiajs/react';
import { Bell, FileWarning, Files, FolderLock, ScanSearch, ShieldAlert, ShieldCheck } from 'lucide-react';
import { useState } from 'react';
import { AlertTrendChart, BarList } from '@/components/leakshield/charts';
import LeakShieldLayout, { useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { RunScanModal } from '@/components/leakshield/RunScanModal';
import { AlertStatusBadge, FolderKindBadge, ScanStatusBadge, SeverityBadge, StatTile } from '@/components/leakshield/ui';
import { EmptyState, Panel, buttonStyles } from '@/components/trackngo/cart/CartUi';
import { formatDateTime, timeAgo } from '@/lib/cart';
import type { AlertRow, FolderRow, ScanRow, Severity , ALERT_STATUS} from '@/lib/leakshield';
import { SEVERITY, compact } from '@/lib/leakshield';

type Props = {
    stats: {
        totals: {
            scans: number;
            files_scanned: number;
            files_flagged: number;
            findings: number;
            alerts: number;
            open_alerts: number;
            open_high: number;
            folders: number;
            policies: number;
            files_at_risk: number;
        };
        by_severity: { key: Severity; label: string; total: number; open: number }[];
        by_status: { key: keyof typeof ALERT_STATUS; label: string; total: number }[];
        top_policies: { policy: string; severity: Severity; total: number }[];
        detected_types: { type: string; label: string; total: number }[];
        daily: { date: string; low: number; medium: number; high: number }[];
        recent_scans: ScanRow[];
        recent_alerts: AlertRow[];
    };
    folders: FolderRow[];
};

export default function LeakShieldDashboard({ stats, folders }: Props) {
    const can = useLeakShieldCan();
    const [scanOpen, setScanOpen] = useState(false);
    const t = stats.totals;

    return (
        <LeakShieldLayout
            title="LeakShield overview"
            description="Sensitive personal data found in approved folders, the policies it matched and what is waiting for review. Only counts are shown here."
            actions={
                can.scan && (
                    <button type="button" onClick={() => setScanOpen(true)} className={buttonStyles.primary}>
                        <ScanSearch className="h-4 w-4" />
                        Run scan
                    </button>
                )
            }
        >
            <Head title="LeakShield" />

            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatTile label="Open alerts" value={compact(t.open_alerts)} hint={`${t.open_high} High waiting for review`} icon={Bell} tone={t.open_high > 0 ? 'danger' : 'default'} />
                <StatTile label="Files at risk" value={compact(t.files_at_risk)} hint="Latest version matches a policy" icon={FileWarning} tone={t.files_at_risk > 0 ? 'danger' : 'default'} />
                <StatTile label="Files scanned" value={compact(t.files_scanned)} hint={`${compact(t.files_flagged)} flagged in ${compact(t.scans)} scan${t.scans === 1 ? '' : 's'}`} icon={Files} />
                <StatTile label="Coverage" value={`${t.folders} folder${t.folders === 1 ? '' : 's'}`} hint={`${t.policies} polic${t.policies === 1 ? 'y' : 'ies'} enforced`} icon={FolderLock} tone="primary" />
            </div>

            <div className="grid gap-5 xl:grid-cols-3">
                <Panel className="xl:col-span-2" title="Alerts raised, last 14 days" description="By severity. Hover a day for its numbers.">
                    <div className="px-4 py-4 sm:px-5">
                        <AlertTrendChart days={stats.daily} />
                    </div>
                </Panel>

                <Panel title="Alerts by severity and status" description="All alerts raised so far">
                    <div className="space-y-4 px-4 py-4 sm:px-5">
                        <ul className="space-y-2">
                            {stats.by_severity
                                .slice()
                                .sort((a, b) => SEVERITY[b.key].rank - SEVERITY[a.key].rank)
                                .map((s) => (
                                    <li key={s.key} className="flex items-center justify-between gap-2">
                                        <Link href={`/leakshield/alerts?status=all&severity=${s.key}`} className="hover:opacity-80">
                                            <SeverityBadge severity={s.key} />
                                        </Link>
                                        <span className="text-[13px] tabular-nums text-slate-700">
                                            <span className="font-semibold text-slate-900">{s.total}</span> total · {s.open} open
                                        </span>
                                    </li>
                                ))}
                        </ul>
                        <div className="border-t border-slate-100 pt-3">
                            <ul className="grid grid-cols-2 gap-2">
                                {stats.by_status.map((s) => (
                                    <li key={s.key}>
                                        <Link href={`/leakshield/alerts?status=${s.key}`} className="flex items-center justify-between gap-2 rounded-lg border border-slate-200 px-2.5 py-2 hover:bg-slate-50">
                                            <AlertStatusBadge status={s.key} />
                                            <span className="text-sm font-semibold tabular-nums text-slate-900">{s.total}</span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        </div>
                    </div>
                </Panel>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
                <Panel title="Most triggered policies" description="Alerts raised per policy">
                    <div className="px-4 py-4 sm:px-5">
                        <BarList
                            caption="Alerts per policy"
                            emptyText="No policy has been matched yet."
                            items={stats.top_policies.map((p) => ({ key: `${p.policy}-${p.severity}`, label: p.policy, value: p.total, aside: <SeverityBadge severity={p.severity} className="scale-90" /> }))}
                        />
                    </div>
                </Panel>
                <Panel title="Detected data types" description="Findings in the latest version of every scanned file (counts only, never values)">
                    <div className="px-4 py-4 sm:px-5">
                        <BarList
                            caption="Findings per data type"
                            emptyText="Nothing detected yet. Run a scan of the approved folders."
                            items={stats.detected_types.slice(0, 10).map((d) => ({ key: d.type, label: d.label, value: d.total, title: `${d.label} (${d.type}): ${d.total}` }))}
                        />
                    </div>
                </Panel>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
                <Panel title="Needs attention" description="Open and confirmed alerts, most severe first" aside={<Link href="/leakshield/alerts" className={buttonStyles.ghost}>All alerts</Link>}>
                    {stats.recent_alerts.length === 0 ? (
                        <EmptyState icon={ShieldCheck} title="Nothing waiting" message="No open or confirmed alerts." />
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {stats.recent_alerts.map((a) => (
                                <li key={a.id}>
                                    <Link href={`/leakshield/alerts/${a.id}`} className="flex gap-3 px-4 py-3 hover:bg-slate-50 sm:px-5">
                                        <ShieldAlert className="mt-0.5 h-4 w-4 shrink-0 text-slate-400" />
                                        <div className="min-w-0 flex-1">
                                            <div className="flex flex-wrap items-center gap-1.5">
                                                <SeverityBadge severity={a.severity} />
                                                <AlertStatusBadge status={a.status} />
                                                <FolderKindBadge kind={a.folder_kind} />
                                            </div>
                                            <p className="mt-1 truncate text-[13px] font-medium text-slate-900">{a.policy_name}</p>
                                            <p className="truncate text-xs text-slate-500">
                                                {a.file_name} · {a.match_count.toLocaleString('en-US')} matches · {timeAgo(a.last_seen_at)}
                                            </p>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>

                <Panel title="Recent scans" aside={<Link href="/leakshield/scans" className={buttonStyles.ghost}>Scan history</Link>}>
                    {stats.recent_scans.length === 0 ? (
                        <EmptyState icon={ScanSearch} title="No scans yet" message={can.scan ? 'Run the first scan of the approved folders.' : 'The Security Analyst runs scans; scheduled scans run on their own.'} />
                    ) : (
                        <ul className="divide-y divide-slate-100">
                            {stats.recent_scans.map((s) => (
                                <li key={s.id}>
                                    <Link href={`/leakshield/scans/${s.id}`} className="flex items-start justify-between gap-3 px-4 py-3 hover:bg-slate-50 sm:px-5">
                                        <div className="min-w-0">
                                            <p className="text-[13px] font-medium text-slate-900">
                                                Scan #{s.id} · {s.trigger_label}
                                            </p>
                                            <p className="truncate text-xs text-slate-500">
                                                {s.folders.map((f) => f.name).join(', ')} · {s.started_by}
                                            </p>
                                            <p className="mt-0.5 text-xs text-slate-500">
                                                {s.files_scanned} files · {s.files_flagged} flagged · {s.alerts_raised} new alerts
                                            </p>
                                        </div>
                                        <div className="flex shrink-0 flex-col items-end gap-1">
                                            <ScanStatusBadge status={s.status} />
                                            <time className="text-xs text-slate-500" title={formatDateTime(s.started_at)}>
                                                {timeAgo(s.started_at)}
                                            </time>
                                        </div>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </Panel>
            </div>

            {can.scan && <RunScanModal folders={folders} open={scanOpen} onClose={() => setScanOpen(false)} />}
        </LeakShieldLayout>
    );
}
