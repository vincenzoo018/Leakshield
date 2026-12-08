import { Head, Link, router, useForm } from '@inertiajs/react';
import { CheckCircle2, KeyRound, Loader2, Power, UserPlus, UsersRound } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { Field, fieldStyles } from '@/components/leakshield/ui';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { EmptyState, Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { formatDateTime } from '@/lib/cart';
import type { Option } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Person = {
    id: number;
    name: string;
    email: string;
    role: string | null;
    department: string | null;
    is_active: boolean;
    demo_password: boolean;
    manageable: boolean;
    last_activity: string | null;
};

type Props = {
    users: Person[];
    roles: Option[];
    departments: Option[];
    permissions: Record<string, string[]>;
};

const ROLE_STYLE: Record<string, string> = {
    Admin: 'bg-purple-50 text-purple-700 ring-purple-600/20',
    'Data Protection Officer': 'bg-cyan-50 text-cyan-800 ring-cyan-600/20',
    'Security Analyst': 'bg-indigo-50 text-indigo-700 ring-indigo-600/20',
};

const DUTIES: Record<string, string> = {
    Admin: 'Approved folders, users and roles, alert recipients, settings, audit log',
    'Data Protection Officer': 'Detection rules and policy thresholds (define + approve), resolves alerts, compliance reports, audit log',
    'Security Analyst': 'Runs scans, investigates alerts (Valid / False positive), scan history, masked reports',
};

export default function LeakShieldUsers({ users, roles, departments }: Props) {
    const [creating, setCreating] = useState(false);
    const [resetting, setResetting] = useState<Person | null>(null);

    return (
        <LeakShieldLayout
            title="Users and roles"
            description="LeakShield's accounts are TrackNGo accounts (the same sign-in). Create Data Protection Officer and Security Analyst accounts here, switch their role, reset passwords and deactivate them. Administrator accounts are managed in TrackNGo's User Accounts."
            actions={
                <>
                    <Link href="/admin/users" className={buttonStyles.secondary}>
                        All TrackNGo accounts
                    </Link>
                    <button type="button" onClick={() => setCreating(true)} className={buttonStyles.primary}>
                        <UserPlus className="h-4 w-4" />
                        New LeakShield account
                    </button>
                </>
            }
        >
            <Head title="LeakShield users" />

            <div className="grid gap-3 md:grid-cols-3">
                {Object.entries(DUTIES).map(([role, duty]) => (
                    <div key={role} className="rounded-xl border border-slate-200 bg-white px-4 py-3 shadow-xs">
                        <span className={cn('inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset', ROLE_STYLE[role])}>{role === 'Admin' ? 'Administrator' : role}</span>
                        <p className="mt-1.5 text-xs text-slate-600">{duty}</p>
                        <p className="mt-1 text-[11px] text-slate-500">{users.filter((u) => u.role === role && u.is_active).length} active</p>
                    </div>
                ))}
            </div>

            <Panel title={`${users.length} account${users.length === 1 ? '' : 's'} with LeakShield access`}>
                {users.length === 0 ? (
                    <EmptyState icon={UsersRound} title="No accounts" message="Create the Data Protection Officer and Security Analyst accounts." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>Account</th>
                                    <th className={tableStyles.th}>Role</th>
                                    <th className={tableStyles.th}>Office</th>
                                    <th className={tableStyles.th}>Last LeakShield activity</th>
                                    <th className={tableStyles.th}>Status</th>
                                    <th className={tableStyles.th} />
                                </tr>
                            </thead>
                            <tbody>
                                {users.map((u) => (
                                    <tr key={u.id} className={cn(tableStyles.row, !u.is_active && 'opacity-60')}>
                                        <td className={tableStyles.td}>
                                            <p className="font-medium text-slate-900">{u.name}</p>
                                            <p className="text-xs text-slate-500">{u.email}</p>
                                            {u.demo_password && (
                                                <p className="mt-0.5 text-[11px] font-medium text-amber-700">Still on the demo password (listed on the login page)</p>
                                            )}
                                        </td>
                                        <td className={tableStyles.td}>
                                            {u.manageable ? (
                                                <select
                                                    value={roles.find((r) => r.label === u.role)?.value ?? ''}
                                                    onChange={(e) => router.put(`/leakshield/users/${u.id}/role`, { role_id: Number(e.target.value) }, { preserveScroll: true })}
                                                    className={`${fieldStyles.input} h-8 w-52`}
                                                    aria-label={`Role of ${u.name}`}
                                                >
                                                    {roles.map((r) => (
                                                        <option key={r.value} value={r.value}>
                                                            {r.label}
                                                        </option>
                                                    ))}
                                                </select>
                                            ) : (
                                                <span className={cn('inline-flex rounded-full px-2 py-0.5 text-xs font-semibold ring-1 ring-inset', ROLE_STYLE[u.role ?? ''])}>Administrator</span>
                                            )}
                                        </td>
                                        <td className={`${tableStyles.td} max-w-[220px]`}>
                                            <span className="text-xs">{u.department ?? '—'}</span>
                                        </td>
                                        <td className={`${tableStyles.td} whitespace-nowrap`}>{u.last_activity ? formatDateTime(u.last_activity) : 'None yet'}</td>
                                        <td className={tableStyles.td}>
                                            {u.is_active ? (
                                                <span className="inline-flex items-center gap-1 text-xs text-emerald-700">
                                                    <CheckCircle2 className="h-3.5 w-3.5" /> Active
                                                </span>
                                            ) : (
                                                <span className="text-xs text-slate-500">Deactivated</span>
                                            )}
                                        </td>
                                        <td className={`${tableStyles.td} text-right whitespace-nowrap`}>
                                            {u.manageable ? (
                                                <>
                                                    <button type="button" onClick={() => setResetting(u)} className={buttonStyles.ghost}>
                                                        <KeyRound className="h-3.5 w-3.5" /> Password
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => router.post(`/leakshield/users/${u.id}/toggle`, {}, { preserveScroll: true })}
                                                        className={cn(buttonStyles.ghost, u.is_active ? 'text-rose-600' : 'text-emerald-700')}
                                                    >
                                                        <Power className="h-3.5 w-3.5" /> {u.is_active ? 'Deactivate' : 'Activate'}
                                                    </button>
                                                </>
                                            ) : (
                                                <Link href="/admin/users" className={buttonStyles.ghost}>
                                                    Manage in User Accounts
                                                </Link>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </Panel>

            {creating && <CreateModal roles={roles} departments={departments} onClose={() => setCreating(false)} />}
            {resetting && <PasswordModal person={resetting} onClose={() => setResetting(null)} />}
        </LeakShieldLayout>
    );
}

function CreateModal({ roles, departments, onClose }: { roles: Option[]; departments: Option[]; onClose: () => void }) {
    const form = useForm({
        first_name: '',
        last_name: '',
        email: '',
        mobile_number: '',
        department_id: '',
        role_id: roles[roles.length - 1]?.value ?? '',
        password: '',
        password_confirmation: '',
    });

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title="New LeakShield account"
            description="The person signs in to TrackNGo with this email and lands on LeakShield. They never receive documents."
            icon={<UserPlus className="h-5 w-5" />}
            maxWidth="max-w-xl"
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" disabled={form.processing} onClick={() => form.post('/leakshield/users', { preserveScroll: true, onSuccess: onClose })} className={buttonStyles.primary}>
                        {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                        Create account
                    </button>
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="First name" required error={form.errors.first_name}>
                    <input value={form.data.first_name} onChange={(e) => form.setData('first_name', e.target.value)} className={fieldStyles.input} />
                </Field>
                <Field label="Last name" required error={form.errors.last_name}>
                    <input value={form.data.last_name} onChange={(e) => form.setData('last_name', e.target.value)} className={fieldStyles.input} />
                </Field>
                <Field label="Email (sign-in)" required error={form.errors.email}>
                    <input type="email" value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} className={fieldStyles.input} />
                </Field>
                <Field label="Mobile number" required error={form.errors.mobile_number}>
                    <input value={form.data.mobile_number} onChange={(e) => form.setData('mobile_number', e.target.value)} className={fieldStyles.input} placeholder="09XXXXXXXXX" />
                </Field>
                <Field label="Role" required error={form.errors.role_id}>
                    <select value={form.data.role_id} onChange={(e) => form.setData('role_id', e.target.value)} className={fieldStyles.input}>
                        {roles.map((r) => (
                            <option key={r.value} value={r.value}>
                                {r.label}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Office" required error={form.errors.department_id}>
                    <select value={form.data.department_id} onChange={(e) => form.setData('department_id', e.target.value)} className={fieldStyles.input}>
                        <option value="">Choose…</option>
                        {departments.map((d) => (
                            <option key={d.value} value={d.value}>
                                {d.label}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Password" required error={form.errors.password}>
                    <input type="password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className={fieldStyles.input} autoComplete="new-password" />
                </Field>
                <Field label="Confirm password" required>
                    <input type="password" value={form.data.password_confirmation} onChange={(e) => form.setData('password_confirmation', e.target.value)} className={fieldStyles.input} autoComplete="new-password" />
                </Field>
            </div>
        </BaseModal>
    );
}

function PasswordModal({ person, onClose }: { person: Person; onClose: () => void }) {
    const form = useForm({ password: '', password_confirmation: '' });

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={`New password for ${person.name}`}
            description="Give it to them in person; they can change it under My Profile."
            icon={<KeyRound className="h-5 w-5" />}
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" disabled={form.processing} onClick={() => form.put(`/leakshield/users/${person.id}/password`, { preserveScroll: true, onSuccess: onClose })} className={buttonStyles.primary}>
                        {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                        Set password
                    </button>
                </>
            }
        >
            <Field label="New password" required error={form.errors.password}>
                <input type="password" value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} className={fieldStyles.input} autoComplete="new-password" />
            </Field>
            <Field label="Confirm password" required>
                <input type="password" value={form.data.password_confirmation} onChange={(e) => form.setData('password_confirmation', e.target.value)} className={fieldStyles.input} autoComplete="new-password" />
            </Field>
        </BaseModal>
    );
}
