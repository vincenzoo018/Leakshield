import { Link, router, usePage } from '@inertiajs/react';
import {
    LogOut,
    Menu,
    X,
    Search,
    ChevronDown,
} from 'lucide-react';
import { type ReactNode, useState, useEffect, useRef } from 'react';
import { startLiveUpdates } from '@/hooks/use-live-updates';
import { csrfHeaders } from '@/lib/csrf';
import { cn } from '@/lib/utils';
import { ToastContainer, type ToastItem } from '@/components/trackngo/ToastNotification';
import { NotificationDropdown } from '@/components/trackngo/NotificationDropdown';
import { SectionJumpButton, WideTableScroller } from '@/components/trackngo/PageScrollHelpers';
import { adminNav } from '@/config/nav/admin.nav';
import { receivingNav } from '@/config/nav/receiving.nav';
import { departmentHeadNav } from '@/config/nav/departmentHead.nav';
import { mayorNav } from '@/config/nav/mayor.nav';
import { cartNav } from '@/config/nav/cart.nav';
import { hrNav } from '@/config/nav/hr.nav';
import { analystNav, dpoNav } from '@/config/nav/leakshield.nav';
import type { NavItem } from '@/types';
import type { UserRole } from '@/types/trackngo';
import { ROLE_LABELS } from '@/types/trackngo';

// ── Role → Nav mapping ─────────────────────────────────────────────
const NAV_MAP: Record<string, NavItem[]> = {
    admin: adminNav,
    receiving: receivingNav,
    department_head: departmentHeadNav,
    mayor: mayorNav,
    cart: cartNav,
    hr: hrNav,
    // LeakShield (Data Leak Prevention Monitor) roles
    dpo: dpoNav,
    analyst: analystNav,
};

// ── Role avatar colors ──────────────────────────────────────────────
const ROLE_COLORS: Record<string, string> = {
    admin: 'bg-purple-600',
    receiving: 'bg-blue-600',
    department_head: 'bg-emerald-600',
    mayor: 'bg-amber-600',
    cart: 'bg-rose-600',
    hr: 'bg-teal-600',
    dpo: 'bg-cyan-700',
    analyst: 'bg-indigo-600',
};

const ROLE_INITIALS: Record<string, string> = {
    admin: 'A',
    receiving: 'R',
    department_head: 'DH',
    mayor: 'M',
    cart: 'C',
    hr: 'HR',
    dpo: 'DPO',
    analyst: 'SA',
};

type TrackngoLayoutProps = {
    children: ReactNode;
    breadcrumbs?: { title: string; href: string }[];
    role?: string;
};

export default function TrackngoLayout({ children, breadcrumbs, role }: TrackngoLayoutProps) {
    const { url, props } = usePage<{
        auth: { user: { name: string; email: string; role: UserRole } };
    }>();

    // Infer role from URL for frontend mocking
    const urlSegment = url.split('/')[1] || 'receiving';
    const mappedSegment = urlSegment === 'department-head' ? 'department_head' : urlSegment;
    const isValidRole = ['admin', 'receiving', 'department_head', 'mayor', 'cart', 'hr', 'dpo', 'analyst'].includes(mappedSegment);
    const inferredRole = isValidRole ? (mappedSegment as UserRole) : 'receiving';

    // Pages pass either the role key (department_head) or its URL slug (department-head, from User::roleSlug)
    const userRole = ((role?.replace(/-/g, '_') as UserRole | undefined) ?? props.auth?.user?.role ?? inferredRole);
    
    // Mock user names based on inferred role
    const mockNames: Record<string, string> = {
        admin: 'System Admin',
        receiving: 'Receiving Clerk',
        department_head: 'Engr. John Doe',
        mayor: 'Hon. Mayor',
        cart: 'CART Officer',
        hr: 'HR Manager',
        dpo: 'Data Protection Officer',
        analyst: 'Security Analyst',
    };
    const userName = props.auth?.user?.name ?? mockNames[userRole] ?? 'User';
    
    // Never fall back to another role's menu: its links lead to pages this account is sent away from
    const navItems = NAV_MAP[userRole] ?? NAV_MAP[props.auth?.user?.role] ?? receivingNav;
    const roleLabel = ROLE_LABELS[userRole] ?? 'User';

    const [sidebarOpen, setSidebarOpen] = useState(true);
    const [mobileOpen, setMobileOpen] = useState(false);
    const [searchQuery, setSearchQuery] = useState('');
    const [profileDropdownOpen, setProfileDropdownOpen] = useState(false);

    // ── Real-Time Notifications State ────────────────────────────────
    const pageProps = props as any;
    const initialNotifications = pageProps.notifications || {
        counts: { total: 0, received: 0, warning: 0, overdue: 0, escalated: 0 },
        items: [],
        banner: null,
    };
    const [notificationData, setNotificationData] = useState(initialNotifications);

    // ── Session-Scoped Toast State (Trigger ONLY once upon login, NEVER on module navigation or reload) ────
    const [activeToasts, setActiveToasts] = useState<ToastItem[]>([]);
    const userId = (props.auth?.user as any)?.id || 'guest';
    const sessionToken = (props.auth as any)?.session_token || String(userId);
    const sessionShownKey = `tng_toasts_shown_${sessionToken}`;

    useEffect(() => {
        if (pageProps.notifications) {
            setNotificationData(pageProps.notifications);
        }
    }, [pageProps.notifications]);

    // Evaluate toasts strictly once upon initial login; NEVER on module navigation or page refresh
    useEffect(() => {
        try {
            const isJustLoggedIn =
                Boolean((props.auth as any)?.just_logged_in) ||
                sessionStorage.getItem('tng_just_logged_in') === 'true';

            const alreadyShownForSession = sessionStorage.getItem(sessionShownKey) === 'true';

            // If not a fresh login, or if this login session has already displayed its toasts: DO NOT TRIGGER
            if (!isJustLoggedIn || alreadyShownForSession) {
                return;
            }

            if (!notificationData.items || notificationData.items.length === 0) return;

            // Immediately mark this session as completed and remove transient login flag
            sessionStorage.removeItem('tng_just_logged_in');
            sessionStorage.setItem(sessionShownKey, 'true');

            // Display top priority notifications upon login (up to 2 items)
            const toShow = notificationData.items.slice(0, 2);
            setActiveToasts(toShow);

            // Automatically record toast display in Audit Trail
            toShow.forEach((item: any) => {
                try {
                    fetch('/api/notifications/log-toast', {
                        method: 'POST',
                        headers: {
                            'Content-Type': 'application/json',
                            ...csrfHeaders(),
                        },
                        body: JSON.stringify({
                            id: item.id,
                            message: item.toast_message || item.title,
                            reference_number: item.reference_number,
                            severity: item.severity,
                        }),
                    }).catch(() => {});
                } catch (e) {}
            });
        } catch (e) {
            console.error('Session storage error in toast notifications', e);
        }
    }, [props.auth, notificationData.items, sessionShownKey]);

    const handleDismissToast = (id: string) => {
        setActiveToasts((prev) => prev.filter((t) => t.id !== id));
    };

    // Keep track of known notification IDs to detect newly arrived documents in real-time
    const knownNotificationIdsRef = useRef<Set<string>>(new Set());
    // The scrolling page: settles on its sections, and wide tables get scroll helpers (PageScrollHelpers)
    const pageRef = useRef<HTMLElement>(null);

    // Notifications follow the shared live-update check (tng:changed:*), plus a slow refresh for deadline notices
    useEffect(() => {
        let mounted = true;
        if (initialNotifications?.items) {
            initialNotifications.items.forEach((it: any) => knownNotificationIdsRef.current.add(String(it.id)));
        }

        const fetchNotifications = async () => {
            try {
                const res = await fetch('/api/notifications');
                if (res.ok && mounted) {
                    const data = await res.json();
                    
                    // Detect newly arrived notifications
                    const newItems: any[] = [];
                    if (data.items && Array.isArray(data.items)) {
                        data.items.forEach((it: any) => {
                            const strId = String(it.id);
                            if (!knownNotificationIdsRef.current.has(strId)) {
                                knownNotificationIdsRef.current.add(strId);
                                if (!it.is_read) {
                                    newItems.push(it);
                                }
                            }
                        });
                    }

                    if (newItems.length > 0) {
                        // Trigger immediate real-time incoming toast
                        setActiveToasts((prev) => [...newItems.slice(0, 2), ...prev.slice(0, 2)]);
                        
                        // Dispatch global event so active document tables reload immediately
                        window.dispatchEvent(new CustomEvent('tng:document-received', { detail: newItems[0] }));
                    }

                    setNotificationData(data);
                }
            } catch (e) {
                // Ignore silent background network errors
            }
        };

        startLiveUpdates();
        window.addEventListener('tng:changed:notifications', fetchNotifications);
        window.addEventListener('tng:changed:documents', fetchNotifications);
        // Deadline notices change with the clock, not with the data
        const interval = setInterval(fetchNotifications, 5 * 60 * 1000);
        return () => {
            mounted = false;
            window.removeEventListener('tng:changed:notifications', fetchNotifications);
            window.removeEventListener('tng:changed:documents', fetchNotifications);
            clearInterval(interval);
        };
    }, []);

    const handleMarkAllRead = async () => {
        try {
            await fetch('/api/notifications/mark-all-read', {
                method: 'POST',
                headers: {
                    ...csrfHeaders(),
                },
            });
            setNotificationData((prev: any) => ({
                ...prev,
                // CART and LeakShield counts are unread alerts, so they all clear; other roles keep their live deadline counts
                counts: typeof prev.counts.active_escalations === 'number' || prev.labels
                    ? { ...prev.counts, total: 0, received: 0, warning: 0, overdue: 0, escalated: 0 }
                    : { ...prev.counts, received: 0, total: prev.counts.warning + prev.counts.overdue + prev.counts.escalated },
                items: prev.items.map((it: any) => ({ ...it, is_read: true })),
            }));
        } catch (e) {}
    };

    const handleItemClick = async (id: string) => {
        try {
            await fetch(`/api/notifications/${id}/read`, {
                method: 'POST',
                headers: {
                    ...csrfHeaders(),
                },
            });
        } catch (e) {}
    };

    // Determine badge count & styling for sidebar navigation items
    const getNavItemBadge = (title: string) => {
        const lowerTitle = title.toLowerCase();
        const counts = notificationData.counts || { total: 0, received: 0, warning: 0, overdue: 0, escalated: 0 };

        // CART: documents with an open overdue notice (sent with CART's notification counts)
        if (lowerTitle.includes('overdue') && typeof counts.active_escalations === 'number') {
            return counts.active_escalations > 0
                ? { text: `${counts.active_escalations}`, color: 'bg-rose-600 text-white', label: `Open overdue notices: ${counts.active_escalations}` }
                : null;
        }
        // Administrator's LeakShield entry: open data-leak alerts
        if (lowerTitle === 'leakshield dlp') {
            const open = Number(pageProps.leakshield?.open_alerts ?? 0);

            return open > 0 ? { text: `${open}`, color: 'bg-rose-600 text-white', label: `Open LeakShield alerts: ${open}` } : null;
        }
        if (lowerTitle === 'alerts') {
            return counts.total > 0
                ? { text: `${counts.total}`, color: 'bg-[var(--tng-blue-600)] text-white', label: `Unread alerts: ${counts.total}` }
                : null;
        }
        if (lowerTitle.includes('overdue') && (counts.overdue > 0 || counts.escalated > 0)) {
            return {
                text: `${counts.overdue + counts.escalated}`,
                color: 'bg-rose-600 text-white',
                label: `Overdue: ${counts.overdue + counts.escalated}`,
            };
        }
        if (lowerTitle === 'documents' || lowerTitle === 'my documents' || lowerTitle === 'all documents') {
            if (counts.received > 0) {
                return {
                    text: `${counts.received}`,
                    color: 'bg-[var(--tng-blue-600)] text-white',
                    label: `Received: ${counts.received}`,
                };
            } else if (counts.total > 0) {
                return {
                    text: `${counts.total}`,
                    color: (counts.overdue > 0 || counts.escalated > 0) ? 'bg-rose-600 text-white' : 'bg-slate-500 text-white',
                    label: `Active alerts: ${counts.total}`,
                };
            }
        }
        if (lowerTitle.includes('endorsement') && counts.received > 0) {
            return {
                text: `${counts.received}`,
                color: 'bg-[var(--tng-blue-600)] text-white',
                label: `Received Endorsements: ${counts.received}`,
            };
        }
        if (lowerTitle.includes('approval') && (counts.warning > 0 || counts.overdue > 0)) {
            return {
                text: `${counts.warning + counts.overdue}`,
                color: counts.overdue > 0 ? 'bg-rose-600 text-white' : 'bg-amber-500 text-white',
                label: `Approaching SLA: ${counts.warning + counts.overdue}`,
            };
        }
        return null;
    };

    // Close mobile sidebar on route change
    useEffect(() => {
        setMobileOpen(false);
    }, [url]);

    // A document's ARTA Timeline / Location Map (/receiving/documents/{id}/arta-timeline) belongs to that menu item, not My Documents
    const lookupSection = url.split('?')[0].match(/\/documents\/\d+\/(arta-timeline|location-map)$/)?.[1];

    const isActive = (href: string) => {
        if (lookupSection) {
            return href.endsWith(`/${lookupSection}`);
        }
        if (href === `/${userRole}` || href === '/admin' || href === '/receiving' || href === '/mayor' || href === '/cart' || href === '/department-head' || href === '/hr') {
            return url === href;
        }
        // LeakShield: the Administrator has one "LeakShield DLP" entry for the whole module; the DPO and analysts
        // have one entry per section, where "Dashboard" (/leakshield) is active only on itself
        if (href === '/leakshield') {
            return userRole === 'admin' ? url.startsWith('/leakshield') : url.split('?')[0] === '/leakshield';
        }
        // A scanned file's findings belong to Scans
        if (href === '/leakshield/scans' && url.startsWith('/leakshield/files/')) {
            return true;
        }
        return url.startsWith(href);
    };

    return (
        <div className="flex h-screen overflow-hidden bg-[var(--tng-slate-50)]">
            {/* ── Mobile Overlay ─────────────────────────────────── */}
            {mobileOpen && (
                <div
                    className="fixed inset-0 z-40 bg-black/40 backdrop-blur-sm lg:hidden"
                    onClick={() => setMobileOpen(false)}
                />
            )}

            {/* ── Sidebar ────────────────────────────────────────── */}
            <aside
                className={cn(
                    'fixed inset-y-0 left-0 z-50 flex flex-col border-r border-[var(--tng-slate-200)] bg-white transition-all duration-300 ease-in-out lg:relative lg:z-0',
                    sidebarOpen ? 'w-64' : 'w-[70px]',
                    mobileOpen ? 'translate-x-0' : '-translate-x-full lg:translate-x-0',
                )}
            >
                {/* Sidebar Header Image (200px x 60px, centered horizontally, 10px padding above & below) */}
                <div className="flex items-center justify-center border-b border-[var(--tng-slate-200)] py-[10px] px-2">
                    {sidebarOpen ? (
                        <div className="flex h-[60px] w-[200px] items-center justify-center">
                            <img
                                src="/image/sidebar-banner-transparent.png"
                                alt="TrackNGo Mati"
                                className="h-[60px] w-[200px] object-contain"
                            />
                        </div>
                    ) : (
                        <div className="flex h-[40px] w-[40px] items-center justify-center overflow-hidden">
                            <img
                                src="/image/sidebar-banner-transparent.png"
                                alt="TrackNGo"
                                className="h-[40px] w-auto max-w-none -translate-x-[6px] object-contain"
                            />
                        </div>
                    )}
                </div>

                {/* Sidebar Role Label */}
                {sidebarOpen && (
                    <div className="px-4 pt-3 pb-1 flex items-center justify-between">
                        <p className="text-[10px] font-semibold uppercase tracking-widest text-[var(--tng-slate-400)]">
                            {roleLabel}
                        </p>
                        <span className={cn(
                            'inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold text-white shadow-2xs',
                            ROLE_COLORS[userRole] ?? 'bg-blue-600'
                        )}>
                            {ROLE_INITIALS[userRole] ?? 'U'}
                        </span>
                    </div>
                )}

                {/* Navigation Items */}
                <nav className="tng-scrollbar flex-1 space-y-1 overflow-y-auto px-3 py-2">
                    {navItems.map((item) => {
                        const Icon = item.icon;
                        const active = isActive(typeof item.href === 'string' ? item.href : item.href.url);
                        const badge = getNavItemBadge(item.title);

                        return (
                            <Link
                                key={item.title}
                                href={item.href}
                                className={cn(
                                    'group flex items-center gap-2.5 rounded-lg px-3 py-2 text-xs sm:text-[13px] font-medium transition-all duration-200 relative',
                                    active
                                        ? 'bg-[var(--tng-blue-600)] text-white shadow-md shadow-blue-600/25 font-semibold'
                                        : 'text-[var(--tng-slate-600)] hover:bg-[var(--tng-blue-50)] hover:text-[var(--tng-blue-700)]',
                                    !sidebarOpen && 'justify-center px-0',
                                )}
                            >
                                <div className="relative">
                                    {Icon && (
                                        <Icon
                                            className={cn(
                                                'h-4 w-4 shrink-0 transition-colors',
                                                active
                                                    ? 'text-white'
                                                    : 'text-[var(--tng-slate-400)] group-hover:text-[var(--tng-blue-600)]',
                                            )}
                                        />
                                    )}
                                    {!sidebarOpen && badge && (
                                        <span className="absolute -top-1 -right-1 h-2 w-2 rounded-full bg-rose-500 ring-2 ring-white" />
                                    )}
                                </div>
                                {sidebarOpen && (
                                    <div className="flex flex-1 items-center justify-between gap-1 overflow-hidden">
                                        <span className="truncate">{item.title}</span>
                                        {badge && (
                                            <span 
                                                className={cn('inline-flex items-center px-1.5 py-0.5 rounded-full text-[10px] font-bold shadow-2xs leading-none shrink-0', badge.color)}
                                                title={badge.label}
                                            >
                                                {badge.text}
                                            </span>
                                        )}
                                    </div>
                                )}
                            </Link>
                        );
                    })}
                </nav>

                {/* Sign Out */}
                <div className="border-t border-[var(--tng-slate-200)] p-3">
                    <Link
                        href="/logout"
                        method="post"
                        as="button"
                        onClick={() => {
                            try { sessionStorage.clear(); } catch(e){}
                        }}
                        className={cn(
                            'flex w-full items-center gap-2.5 rounded-lg px-3 py-2 text-xs sm:text-[13px] font-medium text-red-500 transition-colors hover:bg-red-50',
                            !sidebarOpen && 'justify-center px-0',
                        )}
                    >
                        <LogOut className="h-4 w-4 shrink-0" />
                        {sidebarOpen && <span>Sign Out</span>}
                    </Link>
                </div>
            </aside>

            {/* ── Main Content ────────────────────────────────────── */}
            <div className="flex flex-1 flex-col overflow-hidden">
                {/* Top Bar */}
                <header className="flex h-16 items-center justify-between border-b border-[var(--tng-slate-200)] bg-white px-4 lg:px-6">
                    <div className="flex items-center gap-3">
                        {/* Mobile Menu Toggle */}
                        <button
                            onClick={() => setMobileOpen(!mobileOpen)}
                            className="rounded-lg p-2 text-[var(--tng-slate-500)] hover:bg-[var(--tng-slate-100)] lg:hidden"
                        >
                            {mobileOpen ? <X className="h-5 w-5" /> : <Menu className="h-5 w-5" />}
                        </button>

                        {/* Desktop Sidebar Toggle */}
                        <button
                            onClick={() => setSidebarOpen(!sidebarOpen)}
                            className="hidden rounded-lg p-2 text-[var(--tng-slate-500)] hover:bg-[var(--tng-slate-100)] lg:block"
                        >
                            <Menu className="h-5 w-5" />
                        </button>

                        {/* Search Bar */}
                        <div className="relative hidden md:block">
                            <Search className="absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-[var(--tng-slate-400)]" />
                            <input
                                type="text"
                                placeholder={userRole === 'dpo' || userRole === 'analyst' ? 'Search alerts by file name, path or policy...' : 'Search by tracking number or keyword...'}
                                value={searchQuery}
                                onChange={(e) => setSearchQuery(e.target.value)}
                                onKeyDown={(e) => {
                                    // CART: the header search opens Search Documents
                                    if (e.key === 'Enter' && userRole === 'cart' && searchQuery.trim()) {
                                        router.get('/cart/search', { q: searchQuery.trim() });
                                    }
                                    // LeakShield roles: the header search looks through every alert
                                    if (e.key === 'Enter' && (userRole === 'dpo' || userRole === 'analyst') && searchQuery.trim()) {
                                        router.get('/leakshield/alerts', { status: 'all', search: searchQuery.trim() });
                                    }
                                }}
                                className="h-9 w-72 rounded-lg border border-[var(--tng-slate-200)] bg-[var(--tng-slate-50)] pl-9 pr-4 text-sm text-[var(--tng-slate-700)] placeholder:text-[var(--tng-slate-400)] focus:border-[var(--tng-blue-500)] focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20 lg:w-80"
                            />
                        </div>
                    </div>

                    <div className="flex items-center gap-2">
                        {/* Real-Time Notification Bell & Dropdown */}
                        <NotificationDropdown
                            counts={notificationData.counts}
                            items={notificationData.items}
                            labels={notificationData.labels}
                            onMarkAllRead={handleMarkAllRead}
                            onItemClick={handleItemClick}
                        />

                        {/* User Menu */}
                        <div className="relative">
                            <button
                                onClick={() => setProfileDropdownOpen(!profileDropdownOpen)}
                                className="flex items-center gap-2 rounded-lg px-2 py-1.5 transition-colors hover:bg-[var(--tng-slate-100)] focus:outline-none focus:ring-2 focus:ring-[var(--tng-blue-500)]/20"
                            >
                                <div className={cn(
                                    'flex h-8 w-8 items-center justify-center rounded-full text-xs font-bold text-white',
                                    ROLE_COLORS[userRole] ?? 'bg-blue-600',
                                )}>
                                    {userName.charAt(0).toUpperCase()}
                                </div>
                                <div className="hidden text-left md:block">
                                    <p className="text-sm font-medium text-[var(--tng-slate-800)]">{userName}</p>
                                    <p className="text-xs text-[var(--tng-slate-500)]">{roleLabel}</p>
                                </div>
                                <ChevronDown className={cn(
                                    "hidden h-4 w-4 text-[var(--tng-slate-400)] md:block transition-transform duration-200",
                                    profileDropdownOpen ? "rotate-180" : ""
                                )} />
                            </button>

                            {/* Dropdown Menu */}
                            {profileDropdownOpen && (
                                <>
                                    <div 
                                        className="fixed inset-0 z-40" 
                                        onClick={() => setProfileDropdownOpen(false)} 
                                    />
                                    <div className="absolute right-0 top-full mt-2 w-56 z-50 rounded-xl border border-[var(--tng-slate-200)] bg-white shadow-xl py-2 animate-in fade-in slide-in-from-top-2 duration-200">
                                        <div className="px-4 py-3 border-b border-[var(--tng-slate-100)] mb-1">
                                            <p className="text-[18px] font-bold text-[var(--tng-slate-900)] truncate">
                                                {userName}
                                            </p>
                                            <p className="text-xs text-[var(--tng-slate-500)] truncate">
                                                {props.auth?.user?.email ?? 'user@example.com'}
                                            </p>
                                        </div>
                                        <Link
                                            href="/profile"
                                            onClick={() => setProfileDropdownOpen(false)}
                                            className="flex items-center gap-3 px-4 py-2 text-sm text-[var(--tng-slate-700)] hover:bg-[var(--tng-slate-50)] hover:text-[var(--tng-blue-700)] transition-colors"
                                        >
                                            My Profile
                                        </Link>
                                        <Link
                                            href="/logout"
                                            method="post"
                                            as="button"
                                            onClick={() => {
                                                setProfileDropdownOpen(false);
                                                try { sessionStorage.clear(); } catch(e){}
                                            }}
                                            className="w-full flex items-center gap-3 px-4 py-2 text-sm text-red-600 hover:bg-red-50 transition-colors text-left"
                                        >
                                            Sign Out
                                        </Link>
                                    </div>
                                </>
                            )}
                        </div>
                    </div>
                </header>
 


                {/* Breadcrumbs */}
                {breadcrumbs && breadcrumbs.length > 0 && (
                    <div className="border-b border-[var(--tng-slate-200)] bg-white px-4 py-2.5 lg:px-6">
                        <nav className="flex items-center gap-1.5 text-sm">
                            {breadcrumbs.map((crumb, idx) => (
                                <span key={crumb.href} className="flex items-center gap-1.5">
                                    {idx > 0 && <span className="text-[var(--tng-slate-400)]">›</span>}
                                    {idx < breadcrumbs.length - 1 ? (
                                        <Link
                                            href={crumb.href}
                                            className="text-[var(--tng-blue-600)] hover:underline"
                                        >
                                            {crumb.title}
                                        </Link>
                                    ) : (
                                        <span className="text-[var(--tng-slate-600)]">{crumb.title}</span>
                                    )}
                                </span>
                            ))}
                        </nav>
                    </div>
                )}

                {/* Page Content */}
                <main ref={pageRef} className="tng-scrollbar tng-snap-main flex-1 overflow-y-auto p-4 lg:p-6 w-full">
                    <div className="tng-fade-in w-full">
                        {/* Part 1 starts at the very top */}
                        <div className="tng-snap-top" aria-hidden="true" />
                        {/* Serving as Officer-in-Charge today (LGC Sec. 46): documents for the absent official come here */}
                        {(((props.auth?.user as any)?.acting_as ?? []) as any[]).map((a: any) => (
                            <p key={`${a.official}-${a.order}`} className="mb-4 rounded-lg border border-violet-200 bg-violet-50 px-4 py-2.5 text-[13px] text-violet-900">
                                You are <span className="font-semibold">{a.title}</span> for {a.official} until{' '}
                                {new Date(`${a.until}T12:00:00+08:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric', timeZone: 'Asia/Manila' })}{' '}
                                (Designation Order No. {a.order}). Documents meant for them come to you.
                            </p>
                        ))}
                        {children}
                    </div>
                </main>
                <WideTableScroller scrollRef={pageRef} />
                <SectionJumpButton scrollRef={pageRef} />
                {/* Small, dismissible popup toast at top-right corner (#0066cc) */}
                <ToastContainer toasts={activeToasts} onDismiss={handleDismissToast} />
            </div>
        </div>
    );
}
