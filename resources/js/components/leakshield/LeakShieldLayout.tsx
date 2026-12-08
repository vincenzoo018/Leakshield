import { Link, router, usePage } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import type { ReactNode } from 'react';
import { FlashMessage } from '@/components/trackngo/FlashMessage';
import { LEAKSHIELD_SECTIONS } from '@/config/nav/leakshield.nav';
import { useLiveUpdates } from '@/hooks/use-live-updates';
import TrackngoLayout from '@/layouts/trackngo/TrackngoLayout';
import type { LeakShieldCan } from '@/lib/leakshield';
import { cn } from '@/lib/utils';

type SharedProps = {
    auth: { user: { role: string } };
    leakshield: { can: LeakShieldCan; open_alerts: number } | null;
};

/**
 * The LeakShield mark (after the project logo): a teal-edged shield holding a document with a masked line
 * (•••• 4521), a magnifier with a lock over it, and a red alert dot.
 */
export function LeakShieldMark({ className }: { className?: string }) {
    return (
        <svg viewBox="0 0 48 56" className={className} aria-hidden>
            <path d="M24 2 4 9v16c0 13.6 8.4 24.7 20 29 11.6-4.3 20-15.4 20-29V9L24 2Z" fill="#0f2f4f" />
            <path d="M24 2 4 9v16c0 13.6 8.4 24.7 20 29 11.6-4.3 20-15.4 20-29V9L24 2Z" fill="none" stroke="#14b8a6" strokeWidth="3" />
            <path d="M15 12h12l5 5v18a2 2 0 0 1-2 2H15a2 2 0 0 1-2-2V14a2 2 0 0 1 2-2Z" fill="#ffffff" />
            <path d="M27 12v5h5" fill="#cbd5e1" />
            <path d="M16.5 18h8M16.5 21.5h11" stroke="#94a3b8" strokeWidth="1.4" strokeLinecap="round" />
            <rect x="16" y="24.5" width="12" height="3.2" rx="0.8" fill="#0f2f4f" />
            <path d="M17.4 26.1h.01M19 26.1h.01M20.6 26.1h.01M22.2 26.1h.01" stroke="#ffffff" strokeWidth="1" strokeLinecap="round" />
            <circle cx="32" cy="35" r="6.2" fill="#0f2f4f" stroke="#14b8a6" strokeWidth="2" />
            <path d="M36.4 39.4 40 43" stroke="#14b8a6" strokeWidth="2.4" strokeLinecap="round" />
            <rect x="29.6" y="34.2" width="4.8" height="3.8" rx="0.7" fill="#ffffff" />
            <path d="M30.7 34.2v-1.2a1.3 1.3 0 0 1 2.6 0v1.2" fill="none" stroke="#ffffff" strokeWidth="1" />
            <circle cx="12" cy="38" r="3.6" fill="#dc3c3d" stroke="#ffffff" strokeWidth="1" />
            <path d="M12 36.3v2M12 39.6h.01" stroke="#ffffff" strokeWidth="1.1" strokeLinecap="round" />
        </svg>
    );
}

/**
 * Reloads the open LeakShield page when something changed elsewhere (a scheduled scan finished, a colleague
 * reviewed an alert). Skipped while one of this page's own requests runs, so a scan in progress is never interrupted.
 */
function useLeakShieldLiveReload(): void {
    const busy = useRef(false);

    useEffect(() => {
        const offStart = router.on('start', () => {
            busy.current = true;
        });
        const offFinish = router.on('finish', () => {
            busy.current = false;
        });

        return () => {
            offStart();
            offFinish();
        };
    }, []);

    useLiveUpdates(['leakshield'], () => {
        if (!busy.current && !document.querySelector('[role="dialog"]')) {
            router.reload();
        }
    });
}

/** Wraps every LeakShield page: TrackNGo's layout, the module header and (for the Administrator) its section tabs */
export default function LeakShieldLayout({
    title,
    description,
    actions,
    children,
}: {
    title: string;
    description?: ReactNode;
    actions?: ReactNode;
    children: ReactNode;
}) {
    const { url, props } = usePage<SharedProps>();
    const can = props.leakshield?.can;
    const role = props.auth?.user?.role;
    const path = url.split('?')[0];
    useLeakShieldLiveReload();

    // The DPO and the Security Analyst have every section in their sidebar; the Administrator has one LeakShield
    // entry, so the sections are tabs here
    const sections = LEAKSHIELD_SECTIONS.filter((s) => can?.[s.permission as keyof LeakShieldCan]);
    const showTabs = role === 'admin';
    const active = (href: string) =>
        href === '/leakshield' ? path === '/leakshield' : path.startsWith(href) || (href === '/leakshield/scans' && path.startsWith('/leakshield/files'));

    return (
        <TrackngoLayout>
            <FlashMessage />
            <div className="mb-4 flex items-center gap-3 rounded-xl border border-slate-200 bg-gradient-to-r from-[#0f2f4f] to-[#134e5e] px-4 py-3 text-white shadow-xs">
                <LeakShieldMark className="h-10 w-9 shrink-0" />
                <div className="min-w-0">
                    <p className="text-[15px] leading-tight font-bold tracking-wide">
                        LEAK<span className="text-teal-300">SHIELD</span>
                    </p>
                    <p className="truncate text-[11px] text-slate-200">Data Leak Prevention Monitor · Microsoft Presidio · masked findings, metadata-only logs</p>
                </div>
                {props.leakshield && props.leakshield.open_alerts > 0 && (
                    <Link href="/leakshield/alerts" className="ml-auto shrink-0 rounded-full bg-white/10 px-3 py-1 text-xs font-medium text-white ring-1 ring-white/20 hover:bg-white/20">
                        {props.leakshield.open_alerts} open alert{props.leakshield.open_alerts === 1 ? '' : 's'}
                    </Link>
                )}
            </div>

            {showTabs && (
                <nav aria-label="LeakShield sections" className="no-scrollbar -mx-1 mb-5 flex gap-1 overflow-x-auto border-b border-slate-200 px-1">
                    {sections.map((section) => {
                        const Icon = section.icon;

                        return (
                            <Link
                                key={section.href}
                                href={section.href}
                                className={cn(
                                    '-mb-px flex shrink-0 items-center gap-1.5 border-b-2 px-3 py-2 text-[13px] whitespace-nowrap transition-colors',
                                    active(section.href)
                                        ? 'border-[var(--tng-blue-600)] font-semibold text-[var(--tng-blue-600)]'
                                        : 'border-transparent font-medium text-slate-500 hover:border-slate-300 hover:text-slate-700',
                                )}
                            >
                                <Icon className="h-3.5 w-3.5" />
                                {section.title}
                            </Link>
                        );
                    })}
                </nav>
            )}

            <div className="mb-5 flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
                <div className="min-w-0">
                    <h1 className="text-[20px] leading-tight font-bold text-slate-900">{title}</h1>
                    {description && <p className="mt-1 max-w-3xl text-sm text-slate-500">{description}</p>}
                </div>
                {actions && <div className="flex shrink-0 flex-wrap items-center gap-2">{actions}</div>}
            </div>

            <div className="space-y-5 pb-10">{children}</div>
        </TrackngoLayout>
    );
}

export function useLeakShieldCan(): LeakShieldCan {
    const { props } = usePage<SharedProps>();

    return (props.leakshield?.can ?? {}) as LeakShieldCan;
}
