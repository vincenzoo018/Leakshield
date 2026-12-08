import { Head, router, useForm } from '@inertiajs/react';
import { CheckCircle2, Database, Download, FileSpreadsheet, HardDriveDownload, HeartPulse, Loader2, Server, XCircle } from 'lucide-react';
import { useState } from 'react';
import LeakShieldLayout from '@/components/leakshield/LeakShieldLayout';
import { Detail, Field, Toggle, fieldStyles } from '@/components/leakshield/ui';
import { Panel, buttonStyles, tableStyles } from '@/components/trackngo/cart/CartUi';
import { formatDateTime } from '@/lib/cart';
import { csrfHeaders } from '@/lib/csrf';
import { formatBytes } from '@/lib/leakshield';

type SavedFile = { name: string; size: number; created_at: string };

type Health = {
    ok: boolean;
    error?: string;
    engine?: Record<string, string | null>;
    entities?: string[];
    load_seconds?: number;
    checked_at?: string;
};

type Props = {
    settings: {
        email_alerts_enabled: boolean;
        scheduled_scans_enabled: boolean;
        retention_days: number;
        backups_enabled: boolean;
        backups_keep: number;
        scheduled_reports_enabled: boolean;
    };
    database: {
        connection: string;
        driver: string;
        description: string;
        uses_sqlite_file: boolean;
        size_bytes: number | null;
        tables: Record<string, number>;
        backups: SavedFile[];
    };
    exports: SavedFile[];
    engine: {
        python: string;
        script: string;
        spacy_model: string;
        timeout: number;
        last_engine: Record<string, string | null> | null;
        last_scan: string | null;
        health: Health | null;
    };
    limits: { max_file_mb: number; max_files_per_scan: number; max_chars_per_file: number; max_findings_per_file: number };
    roots: string[];
    email: { enabled: boolean; configured: boolean };
    permissions: Record<string, string[]>;
};

const PERMISSION_LABELS: Record<string, string> = {
    view: 'Dashboard, scans, alerts and masked findings',
    scan: 'Run scans on approved folders',
    'alerts.review': 'Investigate alerts (Valid / False positive)',
    'alerts.resolve': 'Resolve alerts',
    'rules.manage': 'Define and approve detection rules and policies',
    'folders.manage': 'Approve folders and file types',
    'recipients.manage': 'Manage alert recipients',
    'settings.manage': 'LeakShield settings',
    'audit.view': 'View the audit log',
    'reports.export': 'Export masked reports (CSV / PDF)',
    'users.manage': 'Manage user accounts and roles',
};

const ROLES = ['Admin', 'Data Protection Officer', 'Security Analyst'];

export default function LeakShieldSettings({ settings, engine, limits, roots, email, permissions, database, exports }: Props) {
    const form = useForm(settings);
    const [health, setHealth] = useState<Health | null>(engine.health);
    const [checking, setChecking] = useState(false);
    const [working, setWorking] = useState<'backup' | 'export' | null>(null);

    const runAction = (kind: 'backup' | 'export') => {
        setWorking(kind);
        router.post(kind === 'backup' ? '/leakshield/settings/backup' : '/leakshield/settings/export-reports', {}, { preserveScroll: true, onFinish: () => setWorking(null) });
    };

    const check = async () => {
        setChecking(true);

        try {
            const res = await fetch('/leakshield/settings/health', { method: 'POST', headers: { Accept: 'application/json', ...csrfHeaders() } });
            setHealth(await res.json());
        } catch {
            setHealth({ ok: false, error: 'The check could not reach the server.' });
        } finally {
            setChecking(false);
        }
    };

    const info = health?.engine ?? engine.last_engine ?? {};

    return (
        <LeakShieldLayout title="Settings" description="LeakShield's detection engine, alerting and retention. Detection rules and policies are set by the Data Protection Officer.">
            <Head title="LeakShield settings" />

            <div className="grid gap-5 lg:grid-cols-2">
                <Panel
                    title="Detection engine"
                    description="Microsoft Presidio (Analyzer + Anonymizer) with spaCy, run from leakshield/ in Python"
                    aside={
                        <button type="button" onClick={check} disabled={checking} className={buttonStyles.secondary}>
                            {checking ? <Loader2 className="h-4 w-4 animate-spin" /> : <HeartPulse className="h-4 w-4" />}
                            Check engine
                        </button>
                    }
                >
                    <div className="space-y-4 px-4 py-4 sm:px-5">
                        {health && (
                            <div className={`flex items-start gap-2 rounded-lg px-3 py-2 text-[13px] ${health.ok ? 'bg-emerald-50 text-emerald-800' : 'bg-rose-50 text-rose-800'}`}>
                                {health.ok ? <CheckCircle2 className="mt-0.5 h-4 w-4 shrink-0" /> : <XCircle className="mt-0.5 h-4 w-4 shrink-0" />}
                                <div>
                                    <p className="font-medium">{health.ok ? `Engine ready (loaded in ${health.load_seconds ?? '?'} s)` : 'Engine not available'}</p>
                                    {health.error && <p className="text-xs">{health.error}</p>}
                                    {health.checked_at && <p className="text-xs opacity-80">Checked {formatDateTime(health.checked_at)}</p>}
                                </div>
                            </div>
                        )}
                        <dl className="grid grid-cols-2 gap-3">
                            <Detail label="presidio-analyzer">{info.presidio_analyzer ?? '—'}</Detail>
                            <Detail label="presidio-anonymizer">{info.presidio_anonymizer ?? '—'}</Detail>
                            <Detail label="spaCy model">
                                {engine.spacy_model}
                                {info.model_version ? ` ${info.model_version}` : ''}
                            </Detail>
                            <Detail label="spaCy / Python">
                                {info.spacy ?? '—'} / {info.python ?? '—'}
                            </Detail>
                            <Detail label="Python" className="col-span-2">
                                <span className="font-mono text-xs">{engine.python}</span>
                            </Detail>
                            <Detail label="Scan time limit">{engine.timeout} s</Detail>
                            <Detail label="Last completed scan">{engine.last_scan ? formatDateTime(engine.last_scan) : 'None yet'}</Detail>
                        </dl>
                        {health?.entities && (
                            <p className="text-xs text-slate-500">
                                <span className="font-medium text-slate-700">{health.entities.length} entity types available:</span> {health.entities.join(', ')}
                            </p>
                        )}
                        <p className="text-xs text-slate-500">
                            Set <code>LEAKSHIELD_PYTHON</code>, <code>LEAKSHIELD_SPACY_MODEL</code> and <code>LEAKSHIELD_SCAN_TIMEOUT</code> in <code>.env</code>. Install with{' '}
                            <code>pip install -r leakshield/requirements.txt</code> and <code>python -m spacy download {engine.spacy_model}</code>.
                        </p>
                    </div>
                </Panel>

                <Panel title="Alerting and retention">
                    <form
                        className="space-y-4 px-4 py-4 sm:px-5"
                        onSubmit={(e) => {
                            e.preventDefault();
                            form.put('/leakshield/settings', { preserveScroll: true });
                        }}
                    >
                        <label className="flex items-start justify-between gap-3">
                            <span>
                                <span className="block text-[13px] font-medium text-slate-800">Email alerts</span>
                                <span className="block text-xs text-slate-500">
                                    One email per recipient after each scan with new alerts.{' '}
                                    {!email.enabled && 'TrackNGo email is off (TRACKNGO_EMAIL_ENABLED), so emails are only recorded.'}
                                    {email.enabled && !email.configured && 'SMTP is not set up yet.'}
                                </span>
                            </span>
                            <Toggle checked={form.data.email_alerts_enabled} onChange={(v) => form.setData('email_alerts_enabled', v)} label="Email alerts" />
                        </label>
                        <label className="flex items-start justify-between gap-3">
                            <span>
                                <span className="block text-[13px] font-medium text-slate-800">Scheduled scans</span>
                                <span className="block text-xs text-slate-500">Folders with an hourly, daily or weekly schedule are scanned by the scheduler when due.</span>
                            </span>
                            <Toggle checked={form.data.scheduled_scans_enabled} onChange={(v) => form.setData('scheduled_scans_enabled', v)} label="Scheduled scans" />
                        </label>
                        <Field label="Keep scan history for (days)" error={form.errors.retention_days} hint="Older scans and their masked findings are pruned by the scheduler. Alerts and the audit log are kept.">
                            <input type="number" min={7} max={3650} value={form.data.retention_days} onChange={(e) => form.setData('retention_days', Number(e.target.value))} className={fieldStyles.input} />
                        </Field>
                        <label className="flex items-start justify-between gap-3">
                            <span>
                                <span className="block text-[13px] font-medium text-slate-800">Daily backups</span>
                                <span className="block text-xs text-slate-500">A copy of LeakShield’s tables every night at 1:00 AM (the server is a single point of failure).</span>
                            </span>
                            <Toggle checked={form.data.backups_enabled} onChange={(v) => form.setData('backups_enabled', v)} label="Daily backups" />
                        </label>
                        <Field label="Backups to keep" error={form.errors.backups_keep} hint="Older backups are removed automatically.">
                            <input type="number" min={1} max={365} value={form.data.backups_keep} onChange={(e) => form.setData('backups_keep', Number(e.target.value))} className={fieldStyles.input} />
                        </Field>
                        <label className="flex items-start justify-between gap-3">
                            <span>
                                <span className="block text-[13px] font-medium text-slate-800">Weekly report exports</span>
                                <span className="block text-xs text-slate-500">Every Monday 6:00 AM, masked CSV reports of the past week are saved on the server.</span>
                            </span>
                            <Toggle checked={form.data.scheduled_reports_enabled} onChange={(v) => form.setData('scheduled_reports_enabled', v)} label="Weekly report exports" />
                        </label>
                        <button type="submit" disabled={form.processing || !form.isDirty} className={buttonStyles.primary}>
                            {form.processing && <Loader2 className="h-4 w-4 animate-spin" />}
                            Save settings
                        </button>
                    </form>
                </Panel>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
                <Panel
                    title="Metadata database"
                    description="Scan history, masked findings, alerts, rules, recipients, settings and the audit log"
                    aside={<Database className="h-4 w-4 text-slate-400" />}
                >
                    <div className="space-y-3 px-4 py-4 sm:px-5">
                        <div className="rounded-lg bg-emerald-50 px-3 py-2 text-[13px] text-emerald-900">
                            <p className="font-medium">{database.uses_sqlite_file ? 'Stored in a separate SQLite file' : 'Stored in TrackNGo’s database'}</p>
                            <p className="mt-0.5 font-mono text-xs break-all">{database.description} · leakshield_* tables</p>
                            <p className="mt-1 text-xs">
                                {database.uses_sqlite_file
                                    ? `Open it with DB Browser for SQLite to verify that only metadata is kept.${database.size_bytes !== null ? ` Size: ${formatBytes(database.size_bytes)}.` : ''}`
                                    : 'Open the leakshield_* tables with HeidiSQL or phpMyAdmin (Laragon) to verify that only metadata is kept: names, paths, SHA-256, counts and masked values.'}
                            </p>
                        </div>
                        <table className={tableStyles.table}>
                            <tbody>
                                {Object.entries(database.tables).map(([table, rows]) => (
                                    <tr key={table} className={tableStyles.row}>
                                        <td className={`${tableStyles.td} py-1.5 font-mono text-xs`}>{table}</td>
                                        <td className={`${tableStyles.td} py-1.5 text-right text-xs tabular-nums`}>{rows.toLocaleString('en-US')} rows</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>

                <Panel
                    title="Backups and saved reports"
                    description="Mitigation for the single server: copies of the metadata database and masked weekly reports"
                    aside={
                        <span className="flex gap-1.5">
                            <button type="button" onClick={() => runAction('backup')} disabled={working !== null} className={buttonStyles.secondary}>
                                {working === 'backup' ? <Loader2 className="h-4 w-4 animate-spin" /> : <HardDriveDownload className="h-4 w-4" />}
                                Back up now
                            </button>
                            <button type="button" onClick={() => runAction('export')} disabled={working !== null} className={buttonStyles.secondary}>
                                {working === 'export' ? <Loader2 className="h-4 w-4 animate-spin" /> : <FileSpreadsheet className="h-4 w-4" />}
                                Export now
                            </button>
                        </span>
                    }
                >
                    <div className="space-y-4 px-4 py-4 sm:px-5">
                        <SavedList
                            title={database.uses_sqlite_file ? 'Backups (SQLite copies, metadata only)' : 'Backups (JSON copies of the leakshield_* tables, metadata only)'}
                            files={database.backups}
                            href={(n) => `/leakshield/settings/backups/${n}`}
                            empty="No backup yet."
                        />
                        <SavedList title="Saved masked reports" files={exports} href={(n) => `/leakshield/reports/archive/${n}`} empty="No saved report yet." downloadable={false} />
                        <p className="text-xs text-slate-500">Copy backups to another machine or drive regularly; a backup on the same server does not survive a disk failure.</p>
                    </div>
                </Panel>
            </div>

            <div className="grid gap-5 lg:grid-cols-2">
                <Panel title="Limits" description="Set in .env (LEAKSHIELD_*)">
                    <dl className="grid grid-cols-2 gap-3 px-4 py-4 sm:px-5">
                        <Detail label="Largest file">{limits.max_file_mb} MB</Detail>
                        <Detail label="Files per scan">{limits.max_files_per_scan.toLocaleString('en-US')}</Detail>
                        <Detail label="Characters read per file">{limits.max_chars_per_file.toLocaleString('en-US')}</Detail>
                        <Detail label="Masked examples kept per file">{limits.max_findings_per_file.toLocaleString('en-US')}</Detail>
                        <Detail label="Approved roots" className="col-span-2">
                            {roots.map((r) => (
                                <span key={r} className="block font-mono text-xs">
                                    {r}
                                </span>
                            ))}
                        </Detail>
                    </dl>
                </Panel>

                <Panel title="Role-based access" description="config/leakshield.php; checked on every request">
                    <div className="overflow-x-auto">
                        <table className={tableStyles.table}>
                            <thead className={tableStyles.head}>
                                <tr>
                                    <th className={tableStyles.th}>Permission</th>
                                    {ROLES.map((r) => (
                                        <th key={r} className={`${tableStyles.th} text-center`}>
                                            {r === 'Data Protection Officer' ? 'DPO' : r === 'Security Analyst' ? 'Analyst' : 'Admin'}
                                        </th>
                                    ))}
                                </tr>
                            </thead>
                            <tbody>
                                {Object.entries(permissions).map(([key, roles]) => (
                                    <tr key={key} className={tableStyles.row}>
                                        <td className={`${tableStyles.td} text-xs`}>{PERMISSION_LABELS[key] ?? key}</td>
                                        {ROLES.map((r) => (
                                            <td key={r} className={`${tableStyles.td} text-center`}>
                                                {roles.includes(r) ? <CheckCircle2 className="mx-auto h-4 w-4 text-emerald-600" aria-label="Allowed" /> : <span className="text-slate-300" aria-label="Not allowed">—</span>}
                                            </td>
                                        ))}
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </Panel>
            </div>

            <p className="flex items-center gap-2 text-xs text-slate-500">
                <Server className="h-3.5 w-3.5" /> LeakShield runs on the TrackNGo server inside the office network; the only outgoing connection it uses is email for alerts.
            </p>
        </LeakShieldLayout>
    );
}

function SavedList({ title, files, href, empty, downloadable = true }: { title: string; files: SavedFile[]; href: (name: string) => string; empty: string; downloadable?: boolean }) {
    return (
        <div>
            <p className="mb-1 text-xs font-semibold text-slate-700">{title}</p>
            {files.length === 0 ? (
                <p className="text-xs text-slate-500">{empty}</p>
            ) : (
                <ul className="divide-y divide-slate-100 rounded-lg border border-slate-200">
                    {files.slice(0, 6).map((f) => (
                        <li key={f.name} className="flex items-center justify-between gap-2 px-3 py-1.5 text-xs">
                            <span className="min-w-0 truncate font-mono text-slate-700" title={f.name}>
                                {f.name}
                            </span>
                            <span className="flex shrink-0 items-center gap-2 text-slate-500">
                                {formatBytes(f.size)} · {formatDateTime(f.created_at)}
                                {downloadable && (
                                    <a href={href(f.name)} className="rounded p-0.5 text-[#0066cc] hover:bg-blue-50" aria-label={`Download ${f.name}`}>
                                        <Download className="h-3.5 w-3.5" />
                                    </a>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            {!downloadable && files.length > 0 && <p className="mt-1 text-[11px] text-slate-500">The DPO and the Security Analyst download these from Reports.</p>}
        </div>
    );
}
