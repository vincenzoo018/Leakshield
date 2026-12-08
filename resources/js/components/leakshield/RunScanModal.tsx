import { router } from '@inertiajs/react';
import { Loader2, ScanSearch } from 'lucide-react';
import { useState } from 'react';
import { BaseModal } from '@/components/trackngo/BaseModal';
import { buttonStyles } from '@/components/trackngo/cart/CartUi';
import { formatDateTime } from '@/lib/cart';
import type { FolderRow } from '@/lib/leakshield';
import { FOLDER_KIND } from '@/lib/leakshield';
import { cn } from '@/lib/utils';
import { FolderKindBadge, MaskedNotice } from './ui';

/** Security Analyst: choose approved folders and run an on-demand scan */
export function RunScanModal({ folders, open, onClose }: { folders: FolderRow[]; open: boolean; onClose: () => void }) {
    const usable = folders.filter((f) => f.is_active && f.exists);
    const [selected, setSelected] = useState<number[]>(() => usable.map((f) => f.id));
    const [running, setRunning] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const toggle = (id: number) => setSelected((s) => (s.includes(id) ? s.filter((x) => x !== id) : [...s, id]));

    const run = () => {
        setRunning(true);
        setError(null);
        router.post('/leakshield/scans', { folder_ids: selected }, {
            onError: (errors) => setError(Object.values(errors)[0] ?? 'The scan could not start.'),
            onFinish: () => setRunning(false),
            onSuccess: () => onClose(),
        });
    };

    return (
        <BaseModal
            isOpen={open}
            onClose={() => !running && onClose()}
            title="Run a scan"
            description="Scans only administrator-approved folders. Files are read, never moved, changed or deleted."
            icon={<ScanSearch className="h-5 w-5" />}
            maxWidth="max-w-xl"
            footer={
                <>
                    <button type="button" onClick={onClose} disabled={running} className={buttonStyles.secondary}>
                        Cancel
                    </button>
                    <button type="button" onClick={run} disabled={running || selected.length === 0} className={buttonStyles.primary}>
                        {running ? <Loader2 className="h-4 w-4 animate-spin" /> : <ScanSearch className="h-4 w-4" />}
                        {running ? 'Scanning with Presidio…' : `Scan ${selected.length} folder${selected.length === 1 ? '' : 's'}`}
                    </button>
                </>
            }
        >
            {usable.length === 0 ? (
                <p className="text-sm text-slate-600">No active approved folder exists on the server yet. Ask the Administrator to approve one under LeakShield → Approved Folders.</p>
            ) : (
                <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                    {usable.map((folder) => (
                        <li key={folder.id}>
                            <label className={cn('flex cursor-pointer items-start gap-3 px-3 py-2.5', selected.includes(folder.id) && 'bg-blue-50/40')}>
                                <input type="checkbox" className="mt-1 h-4 w-4 rounded border-slate-300" checked={selected.includes(folder.id)} onChange={() => toggle(folder.id)} disabled={running} />
                                <span className="min-w-0 flex-1">
                                    <span className="flex flex-wrap items-center gap-2 text-[13px] font-medium text-slate-800">
                                        {folder.name}
                                        <FolderKindBadge kind={folder.kind} />
                                    </span>
                                    <span className="block truncate font-mono text-[11px] text-slate-500" title={folder.path}>
                                        {folder.path}
                                    </span>
                                    <span className="block text-[11px] text-slate-500">
                                        {folder.allowed_extensions.map((e) => e.toUpperCase()).join(', ')} · last scanned {folder.last_scanned_at ? formatDateTime(folder.last_scanned_at) : 'never'}
                                        {folder.kind !== 'internal' && ` · ${FOLDER_KIND[folder.kind].hint.split(':')[0]}`}
                                    </span>
                                </span>
                            </label>
                        </li>
                    ))}
                </ul>
            )}
            {error && <p className="text-sm text-rose-600">{error}</p>}
            <MaskedNotice>Every finding is masked before it is saved; only file names, paths, SHA-256 fingerprints, counts and times are logged.</MaskedNotice>
        </BaseModal>
    );
}
