import { Check, Copy, EyeOff } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import type { AlertStatus, EntityCount, FolderKind, Severity } from '@/lib/leakshield';
import { ALERT_STATUS, FOLDER_KIND, SEVERITY, shortHash } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

const pill = 'inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset';

/** Severity always shows an icon and its name, never color alone */
export function SeverityBadge({ severity, className }: { severity: Severity; className?: string }) {
    const config = SEVERITY[severity] ?? SEVERITY.low;
    const Icon = config.icon;

    return (
        <span className={cn(pill, config.badge, className)}>
            <Icon className="h-3.5 w-3.5" aria-hidden />
            {config.label}
        </span>
    );
}

export function AlertStatusBadge({ status }: { status: AlertStatus }) {
    const config = ALERT_STATUS[status] ?? ALERT_STATUS.open;
    const Icon = config.icon;

    return (
        <span className={cn(pill, config.badge)} title={config.hint}>
            <Icon className="h-3.5 w-3.5" aria-hidden />
            {config.label}
        </span>
    );
}

export function FolderKindBadge({ kind }: { kind: FolderKind | null | undefined }) {
    if (!kind) {
        return null;
    }

    const config = FOLDER_KIND[kind];

    return (
        <span className={cn(pill, config.badge)} title={config.hint}>
            {config.label}
        </span>
    );
}

export function ScanStatusBadge({ status }: { status: string }) {
    const style: Record<string, string> = {
        completed: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        running: 'bg-blue-50 text-[#0066cc] ring-blue-600/20',
        failed: 'bg-rose-50 text-rose-700 ring-rose-600/20',
        scanned: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20',
        skipped: 'bg-slate-100 text-slate-600 ring-slate-500/20',
    };

    return <span className={cn(pill, style[status] ?? style.skipped)}>{status.charAt(0).toUpperCase() + status.slice(1)}</span>;
}

/** Counts per detected data type, e.g. "Philippine mobile number ×60" (counts only, never values) */
export function EntityChips({ counts, max = 6, className }: { counts: EntityCount[]; max?: number; className?: string }) {
    if (!counts.length) {
        return <span className="text-xs text-slate-400">No sensitive data</span>;
    }

    const shown = counts.slice(0, max);

    return (
        <div className={cn('flex flex-wrap gap-1', className)}>
            {shown.map((c) => (
                <span key={c.type} title={c.type} className="inline-flex items-center gap-1 rounded-md bg-slate-100 px-1.5 py-0.5 text-[11px] text-slate-700">
                    {c.label}
                    <span className="font-semibold tabular-nums text-slate-900">×{c.count.toLocaleString('en-US')}</span>
                </span>
            ))}
            {counts.length > max && <span className="px-1 text-[11px] text-slate-500">+{counts.length - max} more</span>}
        </div>
    );
}

/** A SHA-256 fingerprint: short form, full value on hover, copy button */
export function HashText({ hash, className }: { hash: string | null | undefined; className?: string }) {
    const [copied, setCopied] = useState(false);

    if (!hash) {
        return <span className="text-slate-400">—</span>;
    }

    return (
        <span className={cn('inline-flex items-center gap-1 font-mono text-xs text-slate-600', className)} title={`SHA-256 ${hash}`}>
            {shortHash(hash)}
            <button
                type="button"
                onClick={() => {
                    navigator.clipboard?.writeText(hash).then(() => {
                        setCopied(true);
                        setTimeout(() => setCopied(false), 1500);
                    });
                }}
                className="rounded p-0.5 text-slate-400 hover:bg-slate-100 hover:text-slate-700"
                aria-label="Copy SHA-256"
            >
                {copied ? <Check className="h-3 w-3" /> : <Copy className="h-3 w-3" />}
            </button>
        </span>
    );
}

/** Stat tile: label, value, optional hint and icon */
export function StatTile({ label, value, hint, icon: Icon, tone = 'default' }: { label: string; value: ReactNode; hint?: ReactNode; icon?: LucideIcon; tone?: 'default' | 'danger' | 'primary' }) {
    return (
        <div className={cn('rounded-xl border bg-white px-4 py-3.5 shadow-xs', tone === 'danger' ? 'border-rose-200' : tone === 'primary' ? 'border-blue-200' : 'border-slate-200')}>
            <div className="flex items-center justify-between gap-2">
                <p className="text-xs font-medium text-slate-500">{label}</p>
                {Icon && <Icon className={cn('h-4 w-4', tone === 'danger' ? 'text-rose-500' : tone === 'primary' ? 'text-[#0066cc]' : 'text-slate-400')} aria-hidden />}
            </div>
            <p className="mt-1 text-[26px] leading-tight font-semibold text-slate-900">{value}</p>
            {hint && <p className="mt-0.5 text-xs text-slate-500">{hint}</p>}
        </div>
    );
}

/** The reminder shown wherever findings appear */
export function MaskedNotice({ children }: { children?: ReactNode }) {
    return (
        <p className="flex items-start gap-2 rounded-lg border border-teal-200 bg-teal-50 px-3 py-2 text-xs text-teal-900">
            <EyeOff className="mt-0.5 h-3.5 w-3.5 shrink-0" aria-hidden />
            <span>{children ?? 'Values are masked by the Presidio Anonymizer before they are stored. LeakShield never keeps or shows the original data.'}</span>
        </p>
    );
}

/** A labelled value in a details list */
export function Detail({ label, children, className }: { label: string; children: ReactNode; className?: string }) {
    return (
        <div className={cn('min-w-0', className)}>
            <dt className="text-xs font-medium text-slate-500">{label}</dt>
            <dd className="mt-0.5 text-[13px] break-words text-slate-800">{children}</dd>
        </div>
    );
}

export const fieldStyles = {
    label: 'mb-1 block text-xs font-semibold text-slate-700',
    input: 'h-9 w-full rounded-lg border border-slate-200 bg-white px-3 text-[13px] text-slate-800 shadow-2xs focus:border-[var(--tng-blue-500)] focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/15',
    textarea: 'w-full rounded-lg border border-slate-200 bg-white px-3 py-2 text-[13px] text-slate-800 shadow-2xs focus:border-[var(--tng-blue-500)] focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/15',
    error: 'mt-1 text-xs text-rose-600',
    hint: 'mt-1 text-xs text-slate-500',
};

export function Field({ label, error, hint, required, children, className }: { label: string; error?: string; hint?: ReactNode; required?: boolean; children: ReactNode; className?: string }) {
    return (
        <div className={className}>
            <label className={fieldStyles.label}>
                {label}
                {required && <span className="text-rose-600"> *</span>}
            </label>
            {children}
            {error ? <p className={fieldStyles.error}>{error}</p> : hint ? <p className={fieldStyles.hint}>{hint}</p> : null}
        </div>
    );
}

/** On / off switch */
export function Toggle({ checked, onChange, label, disabled }: { checked: boolean; onChange: (value: boolean) => void; label: string; disabled?: boolean }) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            disabled={disabled}
            onClick={() => onChange(!checked)}
            className={cn(
                'relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors disabled:cursor-not-allowed disabled:opacity-50',
                checked ? 'bg-[#0066cc]' : 'bg-slate-300',
            )}
        >
            <span className={cn('inline-block h-4 w-4 rounded-full bg-white shadow transition-transform', checked ? 'translate-x-4' : 'translate-x-0.5')} />
        </button>
    );
}
