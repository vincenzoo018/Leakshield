import { CheckCircle2, CircleDot, OctagonAlert, ShieldCheck, ShieldX, TriangleAlert, Info } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';

/** Shapes and wording shared by the LeakShield pages (only metadata, counts and masked values ever reach them). */

export type Severity = 'low' | 'medium' | 'high';
export type AlertStatus = 'open' | 'valid' | 'false_positive' | 'resolved';
export type FolderKind = 'internal' | 'shared' | 'outgoing';
export type Option = { value: string; label: string };

export type EntityCount = { type: string; label: string; count: number };

export type LeakShieldCan = Record<
    | 'view'
    | 'scan'
    | 'alerts.review'
    | 'alerts.resolve'
    | 'rules.manage'
    | 'folders.manage'
    | 'recipients.manage'
    | 'settings.manage'
    | 'audit.view'
    | 'reports.export'
    | 'users.manage',
    boolean
>;

export type FolderRef = { id: number; name: string; kind: FolderKind } | null;

export type ScanRow = {
    id: number;
    trigger: 'on_demand' | 'scheduled';
    trigger_label: string;
    status: 'running' | 'completed' | 'failed';
    started_by: string;
    folders: { id: number; name: string; kind: FolderKind }[];
    files_scanned: number;
    files_flagged: number;
    files_failed: number;
    files_skipped: number;
    findings_total: number;
    alerts_raised: number;
    error: string | null;
    engine: Record<string, string | null> | null;
    started_at: string | null;
    finished_at: string | null;
    duration: number | null;
};

export type ScanFileRow = {
    id: number;
    scan_id: number;
    folder: FolderRef;
    file_name: string;
    relative_path: string;
    path: string;
    extension: string;
    size_bytes: number;
    sha256: string | null;
    status: 'scanned' | 'failed' | 'skipped';
    error: string | null;
    records: number;
    findings_total: number;
    entity_counts: EntityCount[];
    truncated: boolean;
    note: string | null;
    is_flagged: boolean;
    alerts?: number;
    scanned_at?: string | null;
};

export type AlertRow = {
    id: number;
    policy_id: number | null;
    policy_name: string;
    severity: Severity;
    status: AlertStatus;
    status_label: string;
    file_name: string;
    file_path: string;
    extension: string;
    sha256: string | null;
    folder: FolderRef;
    folder_kind: FolderKind | null;
    match_count: number;
    entity_counts: EntityCount[];
    reason: string;
    scan_id: number | null;
    last_scan_id: number | null;
    scan_file_id: number | null;
    first_seen_at: string | null;
    last_seen_at: string | null;
    reviewer: string | null;
    reviewed_at: string | null;
    review_note: string | null;
    resolved_at: string | null;
    emailed_at: string | null;
    masked_examples?: string[];
};

export type MaskedFinding = {
    id: number;
    entity_type: string;
    label: string;
    masked_value: string;
    score: number;
    location: string;
    method: 'ner' | 'pattern' | 'checksum';
    context_boosted: boolean;
};

export type FolderRow = {
    id: number;
    name: string;
    path: string;
    kind: FolderKind;
    allowed_extensions: string[];
    recursive: boolean;
    schedule: 'manual' | 'hourly' | 'daily' | 'weekly';
    is_active: boolean;
    description: string | null;
    last_scanned_at: string | null;
    next_scan_at: string | null;
    exists: boolean;
    created_by: string | null;
    files_scanned?: number;
};

export type PolicyRow = {
    id: number;
    name: string;
    description: string | null;
    match_type: 'entity_count' | 'record_count' | 'renamed_copy';
    entity_types: string[];
    entity_labels: string[];
    threshold: number;
    severity: Severity;
    folder_kinds: FolderKind[];
    is_enabled: boolean;
    approval_status: 'draft' | 'approved';
    approved_by: string | null;
    approved_at: string | null;
    condition: string;
    alerts_total: number;
    updated_at: string | null;
};

export type DetectorRow = {
    id: number;
    entity_type: string;
    label: string;
    category: string;
    method: 'ner' | 'pattern' | 'checksum';
    description: string | null;
    min_score: number;
    context_words: string[];
    supports_context: boolean;
    is_enabled: boolean;
    is_custom: boolean;
    pattern: string | null;
    base_score: number | null;
    mask_style: 'last4' | 'full' | null;
    updated_by: string | null;
    updated_at: string | null;
};

export type AuditRow = {
    id: number;
    event: string;
    event_label: string;
    user_name: string | null;
    user_role: string | null;
    scan_id: number | null;
    alert_id: number | null;
    file_name: string | null;
    file_path: string | null;
    sha256: string | null;
    rule: string | null;
    finding_count: number | null;
    description: string;
    ip_address: string | null;
    created_at: string | null;
};

// ── Severity (status palette: never color alone, always icon + label) ─────────────────────────────────────────

export const SEVERITY: Record<Severity, { label: string; icon: LucideIcon; badge: string; fill: string; rank: number }> = {
    high: { label: 'High', icon: OctagonAlert, badge: 'bg-rose-50 text-rose-700 ring-rose-600/20', fill: '#dc3c3d', rank: 3 },
    medium: { label: 'Medium', icon: TriangleAlert, badge: 'bg-orange-50 text-orange-700 ring-orange-600/20', fill: '#f18a59', rank: 2 },
    low: { label: 'Low', icon: Info, badge: 'bg-amber-50 text-amber-800 ring-amber-600/20', fill: '#fbb315', rank: 1 },
};

export const ALERT_STATUS: Record<AlertStatus, { label: string; icon: LucideIcon; badge: string; hint: string }> = {
    open: { label: 'Open', icon: CircleDot, badge: 'bg-blue-50 text-[#0066cc] ring-blue-600/20', hint: 'Waiting for investigation' },
    valid: { label: 'Valid', icon: ShieldCheck, badge: 'bg-violet-50 text-violet-700 ring-violet-600/20', hint: 'Confirmed exposure; the DPO decides what happens to the file' },
    false_positive: { label: 'False positive', icon: ShieldX, badge: 'bg-slate-100 text-slate-600 ring-slate-500/20', hint: 'Not sensitive data after all' },
    resolved: { label: 'Resolved', icon: CheckCircle2, badge: 'bg-emerald-50 text-emerald-700 ring-emerald-600/20', hint: 'Handled by the Data Protection Officer' },
};

export const FOLDER_KIND: Record<FolderKind, { label: string; badge: string; hint: string }> = {
    internal: { label: 'Internal', badge: 'bg-slate-100 text-slate-700 ring-slate-500/20', hint: 'Office working folder' },
    shared: { label: 'Shared', badge: 'bg-amber-50 text-amber-800 ring-amber-600/20', hint: 'Shared across offices: personal data here is an exfiltration indicator' },
    outgoing: { label: 'Outgoing', badge: 'bg-rose-50 text-rose-700 ring-rose-600/20', hint: 'About to leave the office: personal data here is an exfiltration indicator' },
};

export const METHOD_LABEL: Record<string, string> = {
    ner: 'NER (spaCy)',
    pattern: 'Pattern',
    checksum: 'Pattern + Luhn',
};

export const MATCH_TYPE_HINT: Record<string, string> = {
    entity_count: 'Counts every finding of the chosen data types in one file.',
    record_count: 'Counts personal records: rows, lines or paragraphs holding any chosen data type (a row with a mobile and an email is one record).',
    renamed_copy: 'The file has the same SHA-256 fingerprint as a sensitive file first seen at another path.',
};

// ── Formatting ────────────────────────────────────────────────────────────────────────────────────────────────

export function formatBytes(bytes: number): string {
    if (!bytes) {
        return '0 B';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    const i = Math.min(units.length - 1, Math.floor(Math.log(bytes) / Math.log(1024)));

    return `${(bytes / 1024 ** i).toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

/** First 12 characters of a SHA-256 (the full hash is in the title / copy button) */
export function shortHash(hash: string | null | undefined): string {
    return hash ? `${hash.slice(0, 12)}…` : '—';
}

export function compact(n: number): string {
    return n >= 10000 ? new Intl.NumberFormat('en-US', { notation: 'compact', maximumFractionDigits: 1 }).format(n) : n.toLocaleString('en-US');
}

export function plural(n: number, word: string, many?: string): string {
    return `${n.toLocaleString('en-US')} ${n === 1 ? word : (many ?? `${word}s`)}`;
}
