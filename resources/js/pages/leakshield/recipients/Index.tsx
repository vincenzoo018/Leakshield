import { Head, router, useForm } from '@inertiajs/react';
import { Loader2, Mail, Pencil, Plus, Trash2 } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { Field, SeverityBadge, Toggle, fieldStyles } from '@/components/leakshield/ui';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { EmptyState, Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ConfirmActionModal } from '@/components/trackngo/ConfirmActionModal';
import type { Option, Severity } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Recipient = { id: number; name: string; email: string; min_severity: Severity; is_active: boolean; created_by: string | null };

type Props = {
    recipients: Recipient[];
    severities: Option[];
    staff: { name: string; email: string; role: string }[];
    emailStatus: { leakshield_enabled: boolean; trackngo_enabled: boolean; configured: boolean };
};

export default function LeakShieldRecipients({ recipients, severities, staff, emailStatus }: Props) {
    const [editing, setEditing] = useState<Recipient | 'new' | null>(null);
    const [removing, setRemoving] = useState<Recipient | null>(null);
    const sending = emailStatus.leakshield_enabled && emailStatus.trackngo_enabled && emailStatus.configured;

    return (
        <LeakShieldLayout
            title="Alert Recipients"
            description="After each scan, every recipient gets one email listing the new alerts at or above their minimum severity: policy, file name, folder and number of matches. Values are never emailed."
            actions={
                <button type="button" onClick={() => setEditing('new')} className={buttonStyles.primary}>
                    <Plus className="h-4 w-4" />
                    Add recipient
                </button>
            }
        >
            <Head title="Alert Recipients" />

            <div className={cn('rounded-xl border px-4 py-3 text-xs', sending ? 'border-emerald-200 bg-emerald-50 text-emerald-900' : 'border-amber-200 bg-amber-50 text-amber-900')}>
                {sending ? (
                    'Alert emails are on and go out through TrackNGo’s email queue (Admin → Email Dashboard shows every one).'
                ) : (
                    <>
                        Alert emails are recorded but not sent:{' '}
                        {!emailStatus.leakshield_enabled && 'they are turned off in LeakShield settings. '}
                        {!emailStatus.trackngo_enabled && 'TrackNGo email is off (TRACKNGO_EMAIL_ENABLED=false). '}
                        {!emailStatus.configured && 'SMTP is not set up. '}
                        The dashboard bell still notifies the DPO and the analysts.
                    </>
                )}
            </div>

            <Panel title={`${recipients.length} recipient${recipients.length === 1 ? '' : 's'}`}>
                {recipients.length === 0 ? (
                    <EmptyState icon={Mail} title="No recipients" message="Add the Data Protection Officer and the IT security desk." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>Recipient</th>
                                    <th className={tableStyles.th}>Receives</th>
                                    <th className={tableStyles.th}>Active</th>
                                    <th className={tableStyles.th} />
                                </tr>
                            </thead>
                            <tbody>
                                {recipients.map((r) => (
                                    <tr key={r.id} className={cn(tableStyles.row, !r.is_active && 'opacity-60')}>
                                        <td className={tableStyles.td}>
                                            <p className="font-medium text-slate-900">{r.name}</p>
                                            <p className="text-xs text-slate-500">{r.email}</p>
                                        </td>
                                        <td className={tableStyles.td}>
                                            <span className="inline-flex items-center gap-1.5 text-xs text-slate-600">
                                                <SeverityBadge severity={r.min_severity} /> {r.min_severity === 'high' ? 'only' : 'and above'}
                                            </span>
                                        </td>
                                        <td className={tableStyles.td}>
                                            <Toggle checked={r.is_active} label={`Email ${r.name}`} onChange={(v) => router.put(`/leakshield/recipients/${r.id}`, { ...r, is_active: v }, { preserveScroll: true })} />
                                        </td>
                                        <td className={`${tableStyles.td} text-right whitespace-nowrap`}>
                                            <button type="button" onClick={() => setEditing(r)} className={buttonStyles.ghost}>
                                                <Pencil className="h-3.5 w-3.5" /> Edit
                                            </button>
                                            <button type="button" onClick={() => setRemoving(r)} className={`${buttonStyles.ghost} text-rose-600`} aria-label={`Remove ${r.name}`}>
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>

            {editing && <RecipientModal recipient={editing === 'new' ? null : editing} severities={severities} staff={staff} onClose={() => setEditing(null)} />}
            <ConfirmActionModal
                isOpen={!!removing}
                onClose={() => setRemoving(null)}
                onConfirm={() => removing && router.delete(`/leakshield/recipients/${removing.id}`, { preserveScroll: true, onFinish: () => setRemoving(null) })}
                title="Remove recipient"
                message={`${removing?.name} will no longer receive LeakShield alert emails.`}
                confirmText="Remove"
                isDestructive
            />
        </LeakShieldLayout>
    );
}

function RecipientModal({ recipient, severities, staff, onClose }: { recipient: Recipient | null; severities: Option[]; staff: Props['staff']; onClose: () => void }) {
    const form = useForm({
        name: recipient?.name ?? '',
        email: recipient?.email ?? '',
        min_severity: (recipient?.min_severity ?? 'high') as Severity,
        is_active: recipient?.is_active ?? true,
    });
    const submit = () => {
        const options = { preserveScroll: true, onSuccess: onClose };

        if (recipient) {
            form.put(`/leakshield/recipients/${recipient.id}`, options);
        } else {
            form.post('/leakshield/recipients', options);
        }
    };

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={recipient ? 'Edit recipient' : 'Add recipient'}
            icon={<Mail className="h-5 w-5" />}
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={submit} disabled={form.processing} className={buttonStyles.primary}>
                        {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                        Save
                    </button>
                </>
            }
        >
            {!recipient && staff.length > 0 && (
                <Field label="Quick pick">
                    <select
                        className={fieldStyles.input}
                        value=""
                        onChange={(e) => {
                            const s = staff.find((x) => x.email === e.target.value);

                            if (s) {
                                form.setData((d) => ({ ...d, name: s.name, email: s.email }));
                            }
                        }}
                    >
                        <option value="">Choose a LeakShield account…</option>
                        {staff.map((s) => (
                            <option key={s.email} value={s.email}>
                                {s.name} ({s.role})
                            </option>
                        ))}
                    </select>
                </Field>
            )}
            <Field label="Name" required error={form.errors.name}>
                <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={100} className={fieldStyles.input} />
            </Field>
            <Field label="Email" required error={form.errors.email}>
                <input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} maxLength={100} className={fieldStyles.input} />
            </Field>
            <Field label="Email alerts of" required error={form.errors.min_severity}>
                <select value={form.data.min_severity} onChange={(e) => form.setData('min_severity', e.target.value as Severity)} className={fieldStyles.input}>
                    {severities.map((s) => (
                        <option key={s.value} value={s.value}>
                            {s.value === 'high' ? 'High only' : `${s.label} and above`}
                        </option>
                    ))}
                </select>
            </Field>
            <label className="flex items-center gap-2 text-[13px] text-slate-700">
                <Toggle checked={form.data.is_active} onChange={(v) => form.setData('is_active', v)} label="Active" /> Active
            </label>
        </BaseModal>
    );
}
