import { Activity, Bell, FileBarChart2, FolderLock, LayoutDashboard, ListChecks, Mail, ScanSearch, Settings2, ShieldCheck, UsersRound } from 'lucide-react';
import type { LucideIcon } from 'lucide-react';
import type { NavItem } from '@/types';

/**
 * LeakShield (Data Leak Prevention Monitor) sections. `permission` is the LeakShield permission needed to open the
 * section (config/leakshield.php); the server checks it again on every request.
 */
export type LeakShieldSection = { title: string; href: string; icon: LucideIcon; permission: string };

export const LEAKSHIELD_SECTIONS: LeakShieldSection[] = [
    { title: 'Overview', href: '/leakshield', icon: LayoutDashboard, permission: 'view' },
    { title: 'Scans', href: '/leakshield/scans', icon: ScanSearch, permission: 'view' },
    { title: 'Alerts', href: '/leakshield/alerts', icon: Bell, permission: 'view' },
    { title: 'Detection Rules', href: '/leakshield/rules', icon: ListChecks, permission: 'view' },
    { title: 'Policies', href: '/leakshield/policies', icon: ShieldCheck, permission: 'view' },
    { title: 'Reports', href: '/leakshield/reports', icon: FileBarChart2, permission: 'view' },
    { title: 'Users', href: '/leakshield/users', icon: UsersRound, permission: 'users.manage' },
    { title: 'Approved Folders', href: '/leakshield/folders', icon: FolderLock, permission: 'folders.manage' },
    { title: 'Alert Recipients', href: '/leakshield/recipients', icon: Mail, permission: 'recipients.manage' },
    { title: 'Audit Log', href: '/leakshield/audit-log', icon: Activity, permission: 'audit.view' },
    { title: 'Settings', href: '/leakshield/settings', icon: Settings2, permission: 'settings.manage' },
];

const pick = (permissions: string[]): NavItem[] =>
    LEAKSHIELD_SECTIONS.filter((s) => permissions.includes(s.permission)).map(({ title, href, icon }) => ({
        title: title === 'Overview' ? 'Dashboard' : title,
        href,
        icon,
    }));

// The Data Protection Officer and the Security Analyst work only in LeakShield: their whole menu is LeakShield
export const dpoNav: NavItem[] = pick(['view', 'audit.view']);
export const analystNav: NavItem[] = pick(['view']);
