import { cn } from '@/lib/utils';
import { AlertCircle, CheckCircle2, RotateCcw, Send } from 'lucide-react';
import { getStandardizedStatus, isFinalizedOrArchived, STATUS_STYLE_CONFIG, StandardizedStatus } from '@/lib/status-helper';

export type DocumentStatus = 
    | StandardizedStatus 
    | 'pending_registration' 
    | 'submitted' 
    | 'registered' 
    | 'accepted' 
    | 'dept_accepted' 
    | 'endorsed' 
    | 'mayor_accepted' 
    | 'reviewed' 
    | 'approved' 
    | 'released' 
    | 'completed' 
    | 'escalated' 
    | 'rejected' 
    | 'archived' 
    | 'routed'
    | string;

type SeverityPillProps = {
    status: DocumentStatus;
    className?: string;
    useStandardized?: boolean;
};

export function SeverityPill({ status, className, useStandardized = true }: SeverityPillProps) {
    const stdStatus = getStandardizedStatus(status);
    const config = STATUS_STYLE_CONFIG[stdStatus];

    return (
        <span
            className={cn(
                'inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-[12px] font-medium tracking-normal border transition-all duration-200 shadow-2xs',
                config.bg,
                config.text,
                config.border,
                className
            )}
        >
            <span className={cn('h-1.5 w-1.5 rounded-full', config.dot)} />
            {config.label}
        </span>
    );
}

const MARKER = 'mt-1 flex w-fit items-center gap-1 whitespace-nowrap rounded-full border border-amber-200 bg-amber-50 px-1.5 py-px text-[11px] font-medium text-amber-800';

/**
 * Under the status in document lists (DocumentListQuery::withReturnInfo): who returned it while it is back with its
 * uploader, "Resent" once the correction reached the next person, otherwise how many times it was returned.
 */
export function ReturnMarker({ doc }: { doc: any }) {
    const status = String(doc?.status || '').toLowerCase();
    const count = Number(doc?.return_count) || 0;

    if (status === 'returned') {
        return doc?.returned_by
            ? <span className="mt-1 block whitespace-nowrap text-[11px] font-medium text-red-600">by {doc.returned_by}</span>
            : null;
    }
    if (doc?.resent) {
        return (
            <span className={MARKER} title={count > 1 ? `Returned ${count}×` : undefined}>
                <Send className="h-3 w-3" />
                Resent
            </span>
        );
    }
    if (count > 0 && !isFinalizedOrArchived(doc?.status)) {
        return (
            <span className={MARKER}>
                <RotateCcw className="h-3 w-3" />
                Returned {count}×
            </span>
        );
    }

    return null;
}

export function UrgentBadge() {
    return (
        <span className="inline-flex items-center gap-1 rounded-full border border-red-200 bg-red-50 px-2.5 py-0.5 text-[12px] font-semibold text-red-700 shadow-2xs">
            <AlertCircle className="h-3 w-3 text-red-600" />
            URGENT
        </span>
    );
}

export function SpClearedBadge() {
    return (
        <span className="inline-flex items-center gap-1 rounded-full border border-[var(--tng-purple-200)] bg-[var(--tng-purple-50)] px-2.5 py-0.5 text-[12px] font-medium text-[var(--tng-purple-700)] shadow-2xs">
            <CheckCircle2 className="h-3 w-3" />
            SP Cleared
        </span>
    );
}
