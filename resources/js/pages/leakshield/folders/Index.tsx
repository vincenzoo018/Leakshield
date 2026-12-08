import { Head, router, useForm } from '@inertiajs/react';
import { AlertTriangle, FolderLock, Loader2, Pencil, Plus, Sparkles, Trash2 } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { Field, FolderKindBadge, MaskedNotice, Toggle, fieldStyles } from '@/components/leakshield/ui';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { EmptyState, Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { ConfirmActionModal } from '@/components/trackngo/ConfirmActionModal';
import { formatDateTime } from '@/lib/cart';
import type { FolderKind, FolderRow, Option } from '@/lib/leakshield';
import { FOLDER_KIND } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type Props = {
    folders: FolderRow[];
    roots: string[];
    sampleRoot: string;
    kinds: Option[];
    schedules: Option[];
    extensions: string[];
    defaults: string[];
    maxFileMb: number;
};

export default function LeakShieldFolders({ folders, roots, sampleRoot, kinds, schedules, extensions, defaults, maxFileMb }: Props) {
    const [editing, setEditing] = useState<FolderRow | 'new' | null>(null);
    const [removing, setRemoving] = useState<FolderRow | null>(null);
    const [generating, setGenerating] = useState(false);

    const samples = (force: boolean) => {
        setGenerating(true);
        router.post('/leakshield/folders/samples', { force }, { preserveScroll: true, onFinish: () => setGenerating(false) });
    };

    return (
        <LeakShieldLayout
            title="Approved Folders"
            description="LeakShield scans only these folders and only the file types allowed for each. Shared and outgoing folders are exfiltration indicators: personal data placed there raises its own alert."
            actions={
                <>
                    <button type="button" onClick={() => samples(false)} disabled={generating} className={buttonStyles.secondary} title={`Writes synthetic (Faker) files under ${sampleRoot}`}>
                        {generating ? <Loader2 className="h-4 w-4 animate-spin" /> : <Sparkles className="h-4 w-4" />}
                        Synthetic test files
                    </button>
                    <button type="button" onClick={() => setEditing('new')} className={buttonStyles.primary}>
                        <Plus className="h-4 w-4" />
                        Approve a folder
                    </button>
                </>
            }
        >
            <Head title="Approved Folders" />

            <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900">
                <p className="flex items-center gap-1.5 font-semibold">
                    <AlertTriangle className="h-3.5 w-3.5" /> Synthetic data only
                </p>
                <p className="mt-1">
                    Scan only administrator-approved test folders filled with synthetic data (the “Synthetic test files” button writes Faker-generated files into the demo folders). Never point LeakShield at
                    real personal records. Folders must sit inside an approved root:
                </p>
                <ul className="mt-1 list-inside list-disc font-mono">
                    {roots.map((r) => (
                        <li key={r}>{r}</li>
                    ))}
                </ul>
                <p className="mt-1">
                    Files are only read: LeakShield never moves, changes or deletes them. Removing or restricting a file stays with the DPO and the IT staff.{' '}
                    <button type="button" className="underline" onClick={() => samples(true)} disabled={generating}>
                        Regenerate the synthetic files
                    </button>
                </p>
            </div>

            <Panel title={`${folders.length} approved folder${folders.length === 1 ? '' : 's'}`}>
                {folders.length === 0 ? (
                    <EmptyState icon={FolderLock} title="No approved folders" message="Approve a folder, or create the demo folders with “Synthetic test files”." />
                ) : (
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>Folder</th>
                                    <th className={tableStyles.th}>Kind</th>
                                    <th className={tableStyles.th}>File types</th>
                                    <th className={tableStyles.th}>Schedule</th>
                                    <th className={tableStyles.th}>Last scanned</th>
                                    <th className={tableStyles.th}>Active</th>
                                    <th className={tableStyles.th} />
                                </tr>
                            </thead>
                            <tbody>
                                {folders.map((f) => (
                                    <tr key={f.id} className={cn(tableStyles.row, !f.is_active && 'opacity-60')}>
                                        <td className={`${tableStyles.td} max-w-[340px]`}>
                                            <p className="font-medium text-slate-900">{f.name}</p>
                                            <p className="truncate font-mono text-[11px] text-slate-500" title={f.path}>
                                                {f.path}
                                            </p>
                                            {!f.exists && <p className="text-xs text-rose-600">Folder not found on the server</p>}
                                            {f.description && <p className="text-xs text-slate-500">{f.description}</p>}
                                        </td>
                                        <td className={tableStyles.td}>
                                            <FolderKindBadge kind={f.kind} />
                                        </td>
                                        <td className={tableStyles.td}>
                                            <span className="text-xs">{f.allowed_extensions.map((e) => e.toUpperCase()).join(', ')}</span>
                                            <p className="text-[11px] text-slate-500">{f.recursive ? 'with subfolders' : 'top level only'}</p>
                                        </td>
                                        <td className={`${tableStyles.td} whitespace-nowrap`}>
                                            {schedules.find((s) => s.value === f.schedule)?.label}
                                            {f.next_scan_at && (
                                                <p className="text-[11px] text-slate-500" title="The scheduler checks every 15 minutes (php artisan schedule:work)">
                                                    Next: {new Date(f.next_scan_at) <= new Date() ? 'at the next scheduler run' : formatDateTime(f.next_scan_at)}
                                                </p>
                                            )}
                                        </td>
                                        <td className={`${tableStyles.td} whitespace-nowrap`}>{f.last_scanned_at ? formatDateTime(f.last_scanned_at) : 'Never'}</td>
                                        <td className={tableStyles.td}>
                                            <Toggle
                                                checked={f.is_active}
                                                label={`Scan ${f.name}`}
                                                onChange={(v) => router.put(`/leakshield/folders/${f.id}`, { ...f, is_active: v }, { preserveScroll: true })}
                                            />
                                        </td>
                                        <td className={`${tableStyles.td} text-right whitespace-nowrap`}>
                                            <button type="button" onClick={() => setEditing(f)} className={buttonStyles.ghost}>
                                                <Pencil className="h-3.5 w-3.5" /> Edit
                                            </button>
                                            <button type="button" onClick={() => setRemoving(f)} className={`${buttonStyles.ghost} text-rose-600`} aria-label={`Remove ${f.name}`}>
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

            <MaskedNotice>
                Files larger than {maxFileMb} MB are skipped. Scheduled folders are scanned by the scheduler (<code>php artisan schedule:work</code>) when their schedule is due.
            </MaskedNotice>

            {editing && (
                <FolderModal folder={editing === 'new' ? null : editing} roots={roots} kinds={kinds} schedules={schedules} extensions={extensions} defaults={defaults} onClose={() => setEditing(null)} />
            )}
            <ConfirmActionModal
                isOpen={!!removing}
                onClose={() => setRemoving(null)}
                onConfirm={() => removing && router.delete(`/leakshield/folders/${removing.id}`, { preserveScroll: true, onFinish: () => setRemoving(null) })}
                title="Remove approved folder"
                message={`Stop scanning "${removing?.name}"? Its files are not touched, and its scan history and alerts are kept.`}
                confirmText="Remove"
                isDestructive
            />
        </LeakShieldLayout>
    );
}

function FolderModal({ folder, roots, kinds, schedules, extensions, defaults, onClose }: { folder: FolderRow | null; roots: string[]; kinds: Option[]; schedules: Option[]; extensions: string[]; defaults: string[]; onClose: () => void }) {
    const form = useForm({
        name: folder?.name ?? '',
        path: folder?.path ?? '',
        kind: (folder?.kind ?? 'internal') as FolderKind,
        allowed_extensions: folder?.allowed_extensions ?? defaults,
        recursive: folder?.recursive ?? true,
        schedule: folder?.schedule ?? 'manual',
        is_active: folder?.is_active ?? true,
        description: folder?.description ?? '',
    });

    const submit = () => {
        const options = { preserveScroll: true, onSuccess: onClose };

        if (folder) {
            form.put(`/leakshield/folders/${folder.id}`, options);
        } else {
            form.post('/leakshield/folders', options);
        }
    };

    return (
        <BaseModal
            isOpen
            onClose={onClose}
            title={folder ? 'Edit approved folder' : 'Approve a folder'}
            icon={<FolderLock className="h-5 w-5" />}
            maxWidth="max-w-2xl"
            footer={
                <>
                    <button type="button" onClick={onClose} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={submit} disabled={form.processing} className={buttonStyles.primary}>
                        {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                        {folder ? 'Save folder' : 'Approve folder'}
                    </button>
                </>
            }
        >
            <div className="grid gap-4 sm:grid-cols-2">
                <Field label="Name" required error={form.errors.name}>
                    <input value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} maxLength={100} className={fieldStyles.input} placeholder="e.g. Receiving Office intake" />
                </Field>
                <Field label="Kind" required error={form.errors.kind} hint={FOLDER_KIND[form.data.kind].hint}>
                    <select value={form.data.kind} onChange={(e) => form.setData('kind', e.target.value as FolderKind)} className={fieldStyles.input}>
                        {kinds.map((k) => (
                            <option key={k.value} value={k.value}>
                                {k.label}
                            </option>
                        ))}
                    </select>
                </Field>
                <Field label="Path on the server" required error={form.errors.path} hint={`Inside ${roots[0] ?? 'an approved root'}; a relative path starts there.`} className="sm:col-span-2">
                    <input value={form.data.path} onChange={(e) => form.setData('path', e.target.value)} maxLength={500} className={`${fieldStyles.input} font-mono`} placeholder="approved/intake" />
                </Field>
                <Field label="Allowed file types" required error={form.errors.allowed_extensions} className="sm:col-span-2">
                    <div className="flex flex-wrap gap-1.5">
                        {extensions.map((ext) => {
                            const on = form.data.allowed_extensions.includes(ext);

                            return (
                                <button
                                    key={ext}
                                    type="button"
                                    onClick={() => form.setData('allowed_extensions', on ? form.data.allowed_extensions.filter((e) => e !== ext) : [...form.data.allowed_extensions, ext])}
                                    className={cn('rounded-md border px-2 py-1 font-mono text-xs', on ? 'border-[#0066cc] bg-blue-50 text-[#0066cc]' : 'border-slate-200 text-slate-600')}
                                    aria-pressed={on}
                                >
                                    .{ext}
                                </button>
                            );
                        })}
                    </div>
                </Field>
                <Field label="Scheduled scan" error={form.errors.schedule}>
                    <select value={form.data.schedule} onChange={(e) => form.setData('schedule', e.target.value as FolderRow['schedule'])} className={fieldStyles.input}>
                        {schedules.map((s) => (
                            <option key={s.value} value={s.value}>
                                {s.label}
                            </option>
                        ))}
                    </select>
                </Field>
                <div className="space-y-2 pt-5">
                    <label className="flex items-center gap-2 text-[13px] text-slate-700">
                        <Toggle checked={form.data.recursive} onChange={(v) => form.setData('recursive', v)} label="Include subfolders" /> Include subfolders
                    </label>
                    <label className="flex items-center gap-2 text-[13px] text-slate-700">
                        <Toggle checked={form.data.is_active} onChange={(v) => form.setData('is_active', v)} label="Active" /> Active
                    </label>
                </div>
                <Field label="Description" error={form.errors.description} className="sm:col-span-2">
                    <input value={form.data.description} onChange={(e) => form.setData('description', e.target.value)} maxLength={255} className={fieldStyles.input} />
                </Field>
            </div>
        </BaseModal>
    );
}
