import { Head, router, useForm } from '@inertiajs/react';
import { BadgeCheck, Loader2, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout, { useLeakShieldCan } from '@/components/leakshield/LeakShieldLayout';
import { Field, FolderKindBadge, SeverityBadge, Toggle, fieldStyles } from '@/components/leakshield/ui';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ConfirmActionModal } from '@/components/trackngo/ConfirmActionModal';
import { formatDateTime } from '@/lib/cart';
import type { FolderKind, Option, PolicyRow, Severity } from '@/lib/leakshield';
import { MATCH_TYPE_HINT } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Entity = { value: string; label: string; category: string; enabled: boolean };

type Props = {
    policies: PolicyRow[];
    entities: Entity[];
    matchTypes: Option[];
    severities: Option[];
    kinds: Option[];
};

export default function LeakShieldPolicies({ policies, entities, matchTypes, severities, kinds }: Props) {
    const can = useLeakShieldCan();
    const manage = can['rules.manage'];
    const [editing, setEditing] = useState<PolicyRow | 'new' | null>(null);
    const [deleting, setDeleting] = useState<PolicyRow | null>(null);

    return (
        <LeakShieldLayout
            title="Policies"
            description="When a scanned file meets a policy, an alert of its severity is raised. Only approved and enabled policies are enforced; a changed threshold, severity or scope must be approved again by the Data Protection Officer."
            actions={
                manage && (
                    <button type="button" onClick={() => setEditing('new')} className={buttonStyles.primary}>
                        <Plus className="h-4 w-4" />
                        New policy
                    </button>
                )
            }
        >
            <Head title="Policies" />

            <Panel title={`${policies.length} polic${policies.length === 1 ? 'y' : 'ies'}`} description="Most severe first">
                <div className="overflow-x-auto">
                    <table className={tableStyles.table}>
                        <thead className={tableStyles.head}>
                            <tr>
                                <th className={tableStyles.th}>Policy</th>
                                <th className={tableStyles.th}>Condition</th>
                                <th className={tableStyles.th}>Severity</th>
                                <th className={tableStyles.th}>Approval</th>
                                <th className={`${tableStyles.th} text-right`}>Alerts</th>
                                <th className={tableStyles.th}>Enabled</th>
                                {manage && <th className={tableStyles.th} />}
                            </tr>
                        </thead>
                        <tbody>
                            {policies.map((p) => (
                                <tr key={p.id} className={cn(tableStyles.row, !p.is_enabled && 'opacity-60')}>
                                    <td className={`${tableStyles.td} max-w-[260px]`}>
                                        <p className="font-medium text-slate-900">{p.name}</p>
                                        {p.description && <p className="text-xs text-slate-500">{p.description}</p>}
                                    </td>
                                    <td className={`${tableStyles.td} max-w-[320px]`}>
                                        <p>{p.condition}</p>
                                        <p className="mt-0.5 text-xs text-slate-500" title={p.entity_types.join(', ')}>
                                            {p.entity_labels.length > 4 ? `${p.entity_labels.slice(0, 4).join(', ')} +${p.entity_labels.length - 4} more` : p.entity_labels.join(', ')}
                                        </p>
                                        {p.folder_kinds.length > 0 && (
                                            <p className="mt-1 flex gap-1">
                                                {p.folder_kinds.map((k) => (
                                                    <FolderKindBadge key={k} kind={k} />
                                                ))}
                                            </p>
                                        )}
                                    </td>
                                    <td className={tableStyles.td}>
                                        <SeverityBadge severity={p.severity} />
                                    </td>
                                    <td className={tableStyles.td}>
                                        {p.approval_status === 'approved' ? (
                                            <span className="inline-flex items-center gap-1 text-xs whitespace-nowrap text-emerald-700">
                                                <BadgeCheck className="h-3.5 w-3.5" /> Approved
                                            </span>
                                        ) : (
                                            <span className="rounded-full bg-amber-50 px-2 py-0.5 text-xs font-medium text-amber-800 ring-1 ring-amber-600/20 ring-inset">Draft: not enforced</span>
                                        )}
                                        {p.approved_by && (
                                            <p className="mt-0.5 text-[11px] whitespace-nowrap text-slate-500">
                                                {p.approved_by}
                                                {p.approved_at ? ` · ${formatDateTime(p.approved_at)}` : ''}
                                            </p>
                                        )}
                                    </td>
                                    <td className={`${tableStyles.td} text-right tabular-nums`}>{p.alerts_total}</td>
                                    <td className={tableStyles.td}>
                                        <Toggle checked={p.is_enabled} label={`Enable ${p.name}`} disabled={!manage} onChange={() => router.post(`/leakshield/policies/${p.id}/toggle`, {}, { preserveScroll: true })} />
                                    </td>
                                    {manage && (
                                        <td className={`${tableStyles.td} text-right whitespace-nowrap`}>
                                            {p.approval_status === 'draft' && (
                                                <button type="button" onClick={() => router.post(`/leakshield/policies/${p.id}/approve`, {}, { preserveScroll: true })} className={`${buttonStyles.ghost} text-emerald-700`}>
                                                    <BadgeCheck className="h-3.5 w-3.5" /> Approve
                                                </button>
                                            )}
                                            <button type="button" onClick={() => setEditing(p)} className={buttonStyles.ghost}>
                                                <Pencil className="h-3.5 w-3.5" /> Edit
                                            </button>
                                            {p.approval_status === 'draft' && p.alerts_total === 0 && (
                                                <button type="button" onClick={() => setDeleting(p)} className={`${buttonStyles.ghost} text-rose-600`}>
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </button>
                                            )}
                                        </td>
                                    )}
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </Panel>

            {editing && (
                <PolicyModal policy={editing === 'new' ? null : editing} entities={entities} matchTypes={matchTypes} severities={severities} kinds={kinds} onClose={() => setEditing(null)} />
            )}
            <ConfirmActionModal
                isOpen={!!deleting}
                onClose={() => setDeleting(null)}
                onConfirm={() => deleting && router.delete(`/leakshield/policies/${deleting.id}`, { preserveScroll: true, onFinish: () => setDeleting(null) })}
                title="Delete draft policy"
                message={`Delete the draft policy "${deleting?.name}"? It was never enforced.`}
                confirmText="Delete"
                isDestructive
            />
        </LeakShieldLayout>
    );
}

function PolicyModal({ policy, entities, matchTypes, severities, kinds, onClose }: { policy: PolicyRow | null; entities: Entity[]; matchTypes: Option[]; severities: Option[]; kinds: Option[]; onClose: () => void }) {
    const form = useForm({
        name: policy?.name ?? '',
        description: policy?.description ?? '',
        match_type: (policy?.match_type ?? 'entity_count') as PolicyRow['match_type'],
        entity_types: policy?.entity_types ?? ([] as string[]),
        threshold: policy?.threshold ?? 1,
        severity: (policy?.severity ?? 'medium') as Severity,
        folder_kinds: policy?.folder_kinds ?? ([] as FolderKind[]),
        is_enabled: policy?.is_enabled ?? true,
    });

    const toggleIn = <T,>(list: T[], value: T) => (list.includes(value) ? list.filter((v) => v !== value) : [...list, value]);
    const submit = () => {
        const options = { preserveScroll: true, onSuccess: onClose };

        if (policy) {
            form.put(`/leakshield/policies/${policy.id}`, options);
        } else {
            form.post('/leakshield/policies', options);
        }
    };
    const entityError = form.errors.entity_types ?? Object.entries(form.errors).find(([k]) => k.startsWith('entity_types.'))?.[1];

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={policy ? `Edit policy` : 'New policy'}
            description={policy ? 'Changing the condition, severity or scope makes it a draft again until it is approved.' : 'New policies start as drafts and are enforced once approved.'}
            maxWidth="max-w-2xl"
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={submit} disabled={form.processing} className={buttonStyles.primary}>
                        {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                        Save policy
                    </button>
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Name" required error={form.errors.name} className="sm:col-span-2">
                    <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={100} className={fieldStyles.input} />
                </Field>
                <Field label="Description" error={form.errors.description} className="sm:col-span-2">
                    <input value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} maxLength={255} className={fieldStyles.input} />
                </Field>
                <Field label="Match on" required error={form.errors.match_type} hint={MATCH_TYPE_HINT[form.data.match_type]}>
                    <select value={form.data.match_type} onChange={(e) => form.setData('match_type', e.target.value as PolicyRow['match_type'])} className={fieldStyles.input}>
                        {matchTypes.map((m) => (
                            <option key={m.value} value={m.value}>
                                {m.label}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label={form.data.match_type === 'record_count' ? 'Records (threshold)' : 'Findings (threshold)'} required error={form.errors.threshold} hint="Alert when the file has this many or more.">
                    <input type="number" min={1} max={100000} value={form.data.threshold} onChange={(e) => form.setData('threshold', Number(e.target.value))} className={fieldStyles.input} />
                </Field>
                <Field label="Severity" required error={form.errors.severity}>
                    <div className="flex gap-1.5">
                        {severities.map((s) => (
                            <button
                                key={s.value}
                                type="button"
                                onClick={() => form.setData('severity', s.value as Severity)}
                                className={cn('flex-1 rounded-lg border px-2 py-1.5', form.data.severity === s.value ? 'border-[#0066cc] bg-blue-50' : 'border-slate-200')}
                            >
                                <SeverityBadge severity={s.value as Severity} />
                            </button>
                        ))}
                    </div>
                </Field>
                <Field label="Only in folders of kind" error={form.errors.folder_kinds} hint="None selected: every approved folder.">
                    <div className="flex flex-wrap gap-3 pt-1.5">
                        {kinds.map((k) => (
                            <label key={k.value} className="flex items-center gap-1.5 text-[13px] text-slate-700">
                                <input
                                    type="checkbox"
                                    className="h-4 w-4 rounded border-slate-300"
                                    checked={form.data.folder_kinds.includes(k.value as FolderKind)}
                                    onChange={() => form.setData('folder_kinds', toggleIn(form.data.folder_kinds, k.value as FolderKind))}
                                />
                                {k.label}
                            </label>
                        ))}
                    </div>
                </Field>
                <Field label="Data types" required error={entityError} className="sm:col-span-2">
                    <div className="grid max-h-52 grid-cols-1 gap-1 overflow-y-auto rounded-lg border border-slate-200 p-2 sm:grid-cols-2">
                        {entities.map((e) => (
                            <label key={e.value} className={cn('flex items-center gap-2 rounded px-1.5 py-1 text-[13px] text-slate-700 hover:bg-slate-50', !e.enabled && 'opacity-60')}>
                                <input type="checkbox" className="h-4 w-4 rounded border-slate-300" checked={form.data.entity_types.includes(e.value)} onChange={() => form.setData('entity_types', toggleIn(form.data.entity_types, e.value))} />
                                <span className="min-w-0 flex-1 truncate">{e.label}</span>
                                {!e.enabled && <span className="text-[10px] text-slate-500">rule off</span>}
                            </label>
                        ))}
                    </div>
                </Field>
                <label className="flex items-center gap-2 text-[13px] text-slate-700 sm:col-span-2">
                    <Toggle checked={form.data.is_enabled} onChange={(v) => form.setData('is_enabled', v)} label="Enabled" />
                    Enabled (enforced once approved)
                </label>
            </div>
        </BaseModal>
    );
}
