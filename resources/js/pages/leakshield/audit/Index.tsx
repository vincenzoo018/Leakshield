import { Head, Link, router } from '@inertiajs/react';
import { Activity } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { HashText, MaskedNotice } from '@/components/leakshield/ui';
import { DateRangeFilter, EmptyState, FilterBar, Panel, SearchInput, SelectFilter, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ServerPagination } from '@/components/trackngo/cart/ServerPagination';
import type { Pagination } from '@/lib/cart';
import { formatDateTime } from '@/lib/cart';
import type { AuditRow, Option } from '@/lib/leakshield';

type Filters = { event: string | null; search: string; from: string; to: string };

type Props = { logs: AuditRow[]; pagination: Pagination; filters: Filters; events: Option[] };

export default function LeakShieldAudit({ logs, pagination, filters, events }: Props) {
    const [search, setSearch] = useState(filters.search);
    const first = useRef(true);
    const showIp = logs.some((l) => l.ip_address);

    const apply = (changes: Partial<Filters>) => {
        const next = { ...filters, search, ...changes };
        router.get('/leakshield/audit-log', Object.fromEntries(Object.entries(next).filter(([, v]) => v)), { preserveState: true, preserveScroll: true, replace: true });
    };

    useEffect(() => {
        if (first.current) {
            first.current = false;

            return;
        }

        const timer = setTimeout(() => apply({ search }), 350);

        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    return (
        <LeakShieldLayout
            title="Audit Log"
            description="Metadata only: file name, path, SHA-256, rule, number of findings and time, plus who did what. Detected values are never written here. Entries cannot be changed or deleted."
        >
            <Head title="LeakShield audit log" />

            <FilterBar activeCount={[filters.event, filters.from, filters.to].filter(Boolean).length} search={<SearchInput value={search} onChange={setSearch} placeholder="File, path, SHA-256, rule or person…" />}>
                <SelectFilter label="All events" value={filters.event ?? ''} onChange={(v) => apply({ event: v || null })} options={events} />
                <DateRangeFilter from={filters.from} to={filters.to} onChange={(from, to) => apply({ from, to })} label="Date" />
            </FilterBar>

            <Panel title={`${pagination.total.toLocaleString('en-US')} entr${pagination.total === 1 ? 'y' : 'ies'}`}>
                {logs.length === 0 ? (
                    <EmptyState icon={Activity} title="No entries" message="Nothing matches these filters." />
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className={tableStyles.table}>
                                <thead className={tableStyles.head}>
                                    <tr>
                                        <th className={tableStyles.th}>Time</th>
                                        <th className={tableStyles.th}>Event</th>
                                        <th className={tableStyles.th}>File</th>
                                        <th className={tableStyles.th}>SHA-256</th>
                                        <th className={tableStyles.th}>Rule</th>
                                        <th className={`${tableStyles.th} text-right`}>Count</th>
                                        <th className={tableStyles.th}>By</th>
                                        {showIp && <th className={tableStyles.th}>IP</th>}
                                    </tr>
                                </thead>
                                <tbody>
                                    {logs.map((l) => (
                                        <tr key={l.id} className={tableStyles.row}>
                                            <td className={`${tableStyles.td} whitespace-nowrap`}>{formatDateTime(l.created_at)}</td>
                                            <td className={`${tableStyles.td} max-w-[320px]`}>
                                                <p className="font-medium text-slate-900">{l.event_label}</p>
                                                <p className="text-xs text-slate-500">{l.description}</p>
                                                <p className="flex gap-2 text-xs">
                                                    {l.scan_id && (
                                                        <Link href={`/leakshield/scans/${l.scan_id}`} className="text-[#0066cc] hover:underline">
                                                            Scan #{l.scan_id}
                                                        </Link>
                                                    )}
                                                    {l.alert_id && (
                                                        <Link href={`/leakshield/alerts/${l.alert_id}`} className="text-[#0066cc] hover:underline">
                                                            Alert #{l.alert_id}
                                                        </Link>
                                                    )}
                                                </p>
                                            </td>
                                            <td className={`${tableStyles.td} max-w-[240px]`}>
                                                {l.file_name || l.file_path ? (
                                                    <>
                                                        <p className="truncate">{l.file_name ?? '—'}</p>
                                                        <p className="truncate font-mono text-[11px] text-slate-500" title={l.file_path ?? ''}>
                                                            {l.file_path}
                                                        </p>
                                                    </>
                                                ) : (
                                                    <span className="text-slate-400">—</span>
                                                )}
                                            </td>
                                            <td className={tableStyles.td}>
                                                <HashText hash={l.sha256} />
                                            </td>
                                            <td className={`${tableStyles.td} max-w-[200px]`}>{l.rule ? <span className="text-xs">{l.rule}</span> : <span className="text-slate-400">—</span>}</td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>{l.finding_count ?? '—'}</td>
                                            <td className={`${tableStyles.td} whitespace-nowrap`}>
                                                <p>{l.user_name ?? 'System'}</p>
                                                {l.user_role && <p className="text-xs text-slate-500">{l.user_role}</p>}
                                            </td>
                                            {showIp && <td className={`${tableStyles.td} font-mono text-xs`}>{l.ip_address ?? '—'}</td>}
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <ServerPagination pagination={pagination} itemLabel="entries" />
                    </>
                )}
            </Panel>

            <MaskedNotice>The audit log identifies files by name, path and SHA-256 fingerprint, so an investigation never needs a copy of the personal data.</MaskedNotice>
        </LeakShieldLayout>
    );
}
