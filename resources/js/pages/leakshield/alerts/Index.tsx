import { Head, Link, router } from '@inertiajs/react';
import { BellOff } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { AlertStatusBadge, EntityChips, FolderKindBadge, SeverityBadge } from '@/components/leakshield/ui';
import { EmptyState, FilterBar, Panel, SearchInput, SelectFilter, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ServerPagination } from '@/components/trackngo/cart/ServerPagination';
import TabNavigation from '@/components/trackngo/TabNavigation';
import type { Pagination } from '@/lib/cart';
import { formatDateTime, timeAgo } from '@/lib/cart';
import type { AlertRow, Option } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Filters = { status: string; severity: string | null; policy: number | null; search: string };

type Props = {
    alerts: AlertRow[];
    pagination: Pagination;
    filters: Filters;
    tally: Record<string, number>;
    policies: Option[];
};

export default function LeakShieldAlerts({ alerts, pagination, filters, tally, policies }: Props) {
    const [search, setSearch] = useState(filters.search);
    const first = useRef(true);

    const apply = (changes: Partial<Filters>) => {
        const next = { ...filters, search, ...changes };
        router.get('/leakshield/alerts', Object.fromEntries(Object.entries(next).filter(([, v]) => v !== null && v !== '')), { preserveState: true, preserveScroll: true, replace: true });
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
            title="Alerts"
            description="Raised when a scanned file matches a data protection policy. Investigate each one and mark it Valid or False positive; the Data Protection Officer resolves confirmed exposures."
        >
            <Head title="LeakShield alerts" />

            <TabNavigation
                tabs={[
                    { id: 'open', label: 'Open', count: tally.open },
                    { id: 'valid', label: 'Valid', count: tally.valid },
                    { id: 'false_positive', label: 'False positive', count: tally.false_positive },
                    { id: 'resolved', label: 'Resolved', count: tally.resolved },
                    { id: 'all', label: 'All', count: tally.all },
                ]}
                activeTab={filters.status}
                onChange={(id) => apply({ status: id })}
                ariaLabel="Alert status"
            />

            <FilterBar activeCount={[filters.severity, filters.policy].filter(Boolean).length} search={<SearchInput value={search} onChange={setSearch} placeholder="File name, path or policy…" />}>
                <SelectFilter
                    label="All severities"
                    value={filters.severity ?? ''}
                    onChange={(v) => apply({ severity: v || null })}
                    options={[
                        { value: 'high', label: 'High' },
                        { value: 'medium', label: 'Medium' },
                        { value: 'low', label: 'Low' },
                    ]}
                />
                <SelectFilter label="All policies" value={filters.policy ? String(filters.policy) : ''} onChange={(v) => apply({ policy: v ? Number(v) : null })} options={policies} />
            </FilterBar>

            <Panel title={`${pagination.total} alert${pagination.total === 1 ? '' : 's'}`} description="Most severe first">
                {alerts.length === 0 ? (
                    <EmptyState icon={BellOff} title="No alerts" message="Nothing matches these filters." />
                ) : (
                    <>
                        <div className="overflow-x-auto">
                            <table className={tableStyles.table}>
                                <thead className={tableStyles.head}>
                                    <tr>
                                        <th className={tableStyles.th}>Severity</th>
                                        <th className={tableStyles.th}>Policy</th>
                                        <th className={tableStyles.th}>File</th>
                                        <th className={`${tableStyles.th} text-right`}>Matches</th>
                                        <th className={tableStyles.th}>Detected</th>
                                        <th className={tableStyles.th}>Last seen</th>
                                        <th className={tableStyles.th}>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {alerts.map((a) => (
                                        <tr key={a.id} className={cn(tableStyles.row, 'cursor-pointer', a.status === 'open' && 'bg-blue-50/30')} onClick={() => router.visit(`/leakshield/alerts/${a.id}`)}>
                                            <td className={tableStyles.td}>
                                                <SeverityBadge severity={a.severity} />
                                            </td>
                                            <td className={`${tableStyles.td} max-w-[240px]`}>
                                                <Link href={`/leakshield/alerts/${a.id}`} className="font-medium text-[#0066cc] hover:underline" onClick={(e) => e.stopPropagation()}>
                                                    {a.policy_name}
                                                </Link>
                                                <p className="truncate text-xs text-slate-500" title={a.reason}>
                                                    {a.reason}
                                                </p>
                                            </td>
                                            <td className={`${tableStyles.td} max-w-[260px]`}>
                                                <p className="truncate font-medium text-slate-800" title={a.file_path}>
                                                    {a.file_name}
                                                </p>
                                                <p className="flex items-center gap-1.5 text-xs text-slate-500">
                                                    <span className="truncate">{a.folder?.name ?? 'Removed folder'}</span>
                                                    <FolderKindBadge kind={a.folder_kind} />
                                                </p>
                                            </td>
                                            <td className={`${tableStyles.td} text-right tabular-nums`}>{a.match_count.toLocaleString('en-US')}</td>
                                            <td className={`${tableStyles.td} min-w-[200px]`}>
                                                <EntityChips counts={a.entity_counts} max={3} />
                                            </td>
                                            <td className={`${tableStyles.td} whitespace-nowrap`} title={formatDateTime(a.last_seen_at)}>
                                                {timeAgo(a.last_seen_at)}
                                            </td>
                                            <td className={tableStyles.td}>
                                                <AlertStatusBadge status={a.status} />
                                                {a.reviewer && <p className="mt-0.5 text-xs whitespace-nowrap text-slate-500">by {a.reviewer}</p>}
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                        <ServerPagination pagination={pagination} itemLabel="alerts" />
                    </>
                )}
            </Panel>
        </LeakShieldLayout>
    );
}
