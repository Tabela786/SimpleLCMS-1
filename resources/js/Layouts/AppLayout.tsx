import { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import {
    LayoutDashboard, Briefcase, Users, FileText, Clock, PoundSterling,
    Calendar, CheckSquare, LogOut, Menu, Search, Radio, ChevronDown, UserRound, X,
    Building2, Shield, ShieldCheck, ShieldAlert, Activity, BarChart2, Landmark, CreditCard, Database, ScrollText, Scale, Settings, Mail,
    Upload, BookOpen, ClipboardList,
} from 'lucide-react';
import { Avatar, AvatarFallback, AvatarImage } from '@/components/ui/avatar';
import { Button } from '@/components/ui/button';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { Separator } from '@/components/ui/separator';
import BrandLogo from '@/components/BrandLogo';
import { GlobalSearch } from '@/components/GlobalSearch';
import { NotificationBell } from '@/components/NotificationBell';
import { TimerPill } from '@/components/TimerPill';
import { cn, hasPermission, hasAnyPermission, initials, ROLE_LABELS, shortName } from '@/lib/utils';
import { applyTheme } from '@/lib/theme';
import type { PageProps } from '@/types';

interface NavItem {
    label: string;
    href: string;
    icon: React.ComponentType<{ className?: string }>;
    routeName: string;
    adminOnly?: boolean;
    /** Visible when the user holds any of these roles (default: everyone). */
    roles?: string[];
    /** Visible when the user holds any of these permissions (role-carried or direct). Unset = everyone. */
    permission?: string | string[];
    /** Visible with financial access (firm admins always pass). */
    requiresFinances?: boolean;
    /**
     * A dropdown heading with no page of its own. Shown only when at least
     * one child is visible. The row toggles the group; it does not navigate.
     */
    groupOnly?: boolean;
    /** Monthly report: firm admins and the people named as partners or the COFA. */
    requiresReport?: boolean;
    /** Paid SRA Audit Ready add-on. Hidden unless Super Admin has switched it on. */
    requiresSraAuditReady?: boolean;
    /**
     * Also shown to someone who holds this permission, even without
     * financial access. Used for the client-account approval list.
     */
    altPermission?: string;
    children?: NavItem[];
}

const navItems: NavItem[] = [
    // Dashboard stays visible to every active user: it is the landing page
    // and every card on it is assignment-scoped with money hidden behind
    // financial access. Everything else requires its module permission, so
    // custom roles (e.g. contacts-only) see exactly their modules.
    { label: 'Dashboard',  href: '/dashboard',   icon: LayoutDashboard, routeName: 'dashboard' },
    { label: 'Matters',    href: '/matters',      icon: Briefcase,       routeName: 'matters.index',    permission: ['view_matters', 'view_all_matters'],
        children: [
            { label: 'Conflict checks', href: '/conflict-checks', icon: ShieldCheck, routeName: 'conflict-checks.index', permission: ['view_matters', 'view_all_matters', 'view_contacts'] },
        ] },
    { label: 'Contacts',   href: '/contacts',     icon: Users,           routeName: 'contacts.index',   permission: 'view_contacts' },
    { label: 'Documents',  href: '/documents',    icon: FileText,        routeName: 'documents.index',  permission: 'view_documents' },
    { label: 'Time',         href: '/time',         icon: Clock,       routeName: 'time.index',         permission: 'view_time_entries',
        children: [
            { label: 'Active', href: '/time/sessions', icon: Radio, routeName: 'time.sessions', adminOnly: true },
        ] },
    // Secondary money pages sit under one heading so the menu is not a long
    // flat list. Billing itself stays in the group, so nothing is removed.
    { label: 'Finance', href: '/billing', icon: PoundSterling, routeName: 'finance.group', groupOnly: true,
        children: [
            { label: 'Billing',            href: '/billing',                icon: PoundSterling, routeName: 'billing.index',               requiresFinances: true },
            { label: 'Month-end',          href: '/billing/month-end',      icon: Calendar,      routeName: 'billing.month-end',           requiresFinances: true },
            { label: 'Chasers',            href: '/billing/chasers',        icon: Mail,          routeName: 'billing.chasers',             requiresFinances: true },
            { label: 'Transactions',       href: '/transactions',           icon: CreditCard,    routeName: 'transactions.index',          requiresFinances: true },
            { label: 'Accounts',           href: '/accounts',               icon: Landmark,      routeName: 'accounts.index',              requiresFinances: true },
            { label: 'Client Cash Sheet',  href: '/ledger/cash-sheet',      icon: ScrollText,    routeName: 'ledger.cash-sheet',           requiresFinances: true },
            { label: 'Reconciliation',     href: '/ledger/reconciliations', icon: Scale,         routeName: 'ledger.reconciliations.index', requiresFinances: true },
            { label: 'Awaiting approval',  href: '/ledger/awaiting-approval', icon: ShieldCheck, routeName: 'ledger.awaiting-approval',    requiresFinances: true },
        ] },
    { label: 'Diary', href: '/calendar', icon: Calendar, routeName: 'diary.group', groupOnly: true,
        children: [
            { label: 'Calendar', href: '/calendar', icon: Calendar,    routeName: 'calendar.index', permission: 'view_calendar' },
            { label: 'Tasks',    href: '/tasks',    icon: CheckSquare, routeName: 'tasks.index',    permission: 'view_tasks' },
        ] },
    { label: 'File care', href: '/file-care', icon: ClipboardList, routeName: 'file-care.group', groupOnly: true,
        children: [
            { label: 'Holiday cover', href: '/holiday-cover', icon: Calendar, routeName: 'holiday-cover.index', permission: ['view_matters', 'view_all_matters', 'view_tasks', 'view_calendar'] },
            { label: 'File reviews', href: '/file-reviews', icon: ShieldCheck, routeName: 'file-reviews.index', permission: 'manage_supervision' },
        ] },
    { label: 'Insights', href: '/reports', icon: BarChart2, routeName: 'insights.group', groupOnly: true,
        children: [
            { label: 'Activities', href: '/activities', icon: Activity,  routeName: 'activities.index', adminOnly: true },
            { label: 'Reports',    href: '/reports',    icon: BarChart2, routeName: 'reports.index',    permission: 'view_reports' },
        ] },
    { label: 'Compliance', href: '/compliance', icon: ShieldAlert, routeName: 'compliance.group', groupOnly: true,
        children: [
            { label: 'Health check', href: '/compliance', icon: ClipboardList, routeName: 'compliance.index',
                permission: ['view_matters', 'view_tasks', 'view_calendar', 'view_finances'] },
            { label: 'Monthly report', href: '/compliance/report', icon: BarChart2, routeName: 'compliance.report',
                requiresReport: true },
            { label: 'SRA Audit Ready', href: '/compliance/sra-audit-ready', icon: ShieldCheck, routeName: 'compliance.sra-audit-ready',
                requiresSraAuditReady: true },
            { label: 'Registers', href: '/compliance/registers', icon: ClipboardList, routeName: 'compliance.registers',
                requiresSraAuditReady: true },
        ] },
];

// All settings live in one place: the Admin section's Settings submenu.
const adminItems: NavItem[] = [
    { label: 'Settings',   href: '/settings',     icon: Settings,        routeName: 'settings.index',
        children: [
            { label: 'General',    href: '/settings',                   icon: UserRound,  routeName: 'settings.general' },
            { label: 'Users',      href: '/settings?section=users',     icon: Users,      routeName: 'settings.users', permission: ['view_users', 'manage_users'] },
            { label: 'Roles',      href: '/settings?section=roles',     icon: Shield,      routeName: 'settings.roles', adminOnly: true },
            { label: 'Firm Setup', href: '/settings?section=company',   icon: Building2,  routeName: 'settings.company', adminOnly: true },
            { label: 'Letter templates', href: '/settings?section=letters', icon: FileText, routeName: 'settings.letters', adminOnly: true },
            { label: 'Import data', href: '/settings/import', icon: Upload, routeName: 'settings.import', adminOnly: true, permission: 'manage_data_import' },
            { label: 'API guide', href: '/settings/import/guide', icon: BookOpen, routeName: 'settings.import.guide', adminOnly: true, permission: 'manage_data_import' },
            { label: 'Health check', href: '/settings?section=health', icon: ShieldAlert, routeName: 'settings.health', adminOnly: true },
        ] },
];

const superAdminNavItems: NavItem[] = [
    { label: 'Dashboard',    href: '/superadmin/dashboard', icon: LayoutDashboard, routeName: 'superadmin.dashboard' },
    { label: 'Manage Firms', href: '/superadmin/firms',     icon: Building2,       routeName: 'superadmin.firms.index' },
    { label: 'Manage Users', href: '/superadmin/users',     icon: Shield,          routeName: 'superadmin.users.index' },
    { label: 'System Backup', href: '/superadmin/backups',  icon: Database,        routeName: 'superadmin.backups.index' },
];

interface AppLayoutProps {
    children: React.ReactNode;
    title?: string;
}

interface Breadcrumb {
    label: string;
    href?: string;
}

const TOP_LEVEL_PATHS = new Set([
    '/dashboard',
    '/matters',
    '/conflict-checks',
    '/contacts',
    '/contacts/missing-surnames',
    '/documents',
    '/time',
    '/time/sessions',
    '/billing',
    '/billing/month-end',
    '/billing/chasers',
    '/transactions',
    '/accounts',
    '/ledger/cash-sheet',
    '/ledger/reconciliations',
    '/ledger/awaiting-approval',
    '/calendar',
    '/tasks',
    '/holiday-cover',
    '/file-reviews',
    '/activities',
    '/reports',
    '/compliance',
    '/compliance/report',
    '/compliance/sra-audit-ready',
    '/compliance/registers',
    '/settings',
    '/settings/import',
    '/settings/import/guide',
    '/profile',
    '/notifications',
    '/two-factor/setup',
    '/superadmin/dashboard',
    '/superadmin/firms',
    '/superadmin/users',
    '/superadmin/backups',
    '/admin/firm-setup',
    '/admin/roles',
    '/admin/users',
]);

function breadcrumbsFor(url: string, title?: string): Breadcrumb[] | null {
    const path = url.split('?')[0].replace(/\/$/, '') || '/';
    if (TOP_LEVEL_PATHS.has(path) || path === '/') return null;

    const current = title?.trim() || 'Details';
    if (path.startsWith('/matters/')) return [{ label: 'Matters', href: '/matters' }, { label: current }];
    if (path.startsWith('/contacts/')) return [{ label: 'Contacts', href: '/contacts' }, { label: current }];
    if (path.startsWith('/billing/')) return [{ label: 'Billing', href: '/billing' }, { label: current }];
    if (path.startsWith('/conflict-checks/')) return [{ label: 'Conflict checks', href: '/conflict-checks' }, { label: current }];
    if (path.startsWith('/ledger/matters/')) return [{ label: 'Matters', href: '/matters' }, { label: current }];
    if (path.startsWith('/ledger/reconciliations/')) return [{ label: 'Reconciliation', href: '/ledger/reconciliations' }, { label: current }];
    if (path.startsWith('/superadmin/firms/')) return [{ label: 'Manage Firms', href: '/superadmin/firms' }, { label: current }];
    if (path.startsWith('/settings/')) return [{ label: 'Settings', href: '/settings' }, { label: current }];

    return [{ label: current }];
}

function londonParts(date: Date, weekday: 'long' | 'short') {
    const parts = new Intl.DateTimeFormat('en-GB', {
        timeZone: 'Europe/London',
        weekday,
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hourCycle: 'h23',
    }).formatToParts(date);
    const value = (type: Intl.DateTimeFormatPartTypes) => parts.find((part) => part.type === type)?.value ?? '';
    return {
        weekday: value('weekday'),
        date: `${value('day')}.${value('month')}.${value('year')}`,
        time: `${value('hour')}:${value('minute')}:${value('second')}`,
    };
}

function UkHeaderClock() {
    const [now, setNow] = useState(() => new Date());

    useEffect(() => {
        const id = window.setInterval(() => setNow(new Date()), 1000);
        return () => window.clearInterval(id);
    }, []);

    const full = londonParts(now, 'long');
    const compact = londonParts(now, 'short');

    return (
        <time
            dateTime={now.toISOString()}
            className="hidden items-center gap-1.5 rounded-full border border-[#BFE3E0] bg-[#E6F4F3] px-2.5 py-1 text-sm tabular-nums text-[#0F2A30] md:inline-flex"
            title="UK time"
        >
            <Clock className="h-3.5 w-3.5 shrink-0 text-[#007A78]" aria-hidden />
            <span className="font-semibold tracking-tight lg:hidden">{compact.weekday} {compact.date}</span>
            <span className="hidden font-semibold tracking-tight lg:inline">{full.weekday}, {full.date}</span>
            <span className="font-bold tracking-tight text-[#005F5E] lg:hidden">{compact.time}</span>
            <span className="hidden font-bold tracking-tight text-[#005F5E] lg:inline">{full.time}</span>
        </time>
    );
}

export default function AppLayout({ children, title }: AppLayoutProps) {
    const { auth, flash, theme } = usePage<PageProps>().props;
    const pageUrl = usePage().url;
    const crumbs = breadcrumbsFor(pageUrl, title);
    const [sidebarOpen, setSidebarOpen] = useState(false);
    const [openMenus, setOpenMenus] = useState<Record<string, boolean>>({});
    const [searchOpen, setSearchOpen] = useState(false);
    const [userMenuOpen, setUserMenuOpen] = useState(false);
    const { url } = usePage();
    const user = auth.user!;

    // Visits don't reload the document, so re-apply the stored theme here —
    // this layout re-renders on every navigation.
    useEffect(() => {
        applyTheme(theme);
    }, [theme, url]);

    // Cmd+K on Mac, Ctrl+K elsewhere -- the standard shortcut for "open
    // search" (Linear, GitHub, Notion, Stripe all use it), available from
    // anywhere in the app, not just when the button itself is focused.
    useEffect(() => {
        const handleKeyDown = (e: KeyboardEvent) => {
            if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setSearchOpen((prev) => !prev);
            }
        };
        window.addEventListener('keydown', handleKeyDown);
        return () => window.removeEventListener('keydown', handleKeyDown);
    }, []);

    const isSuperAdmin = user.roles?.includes('super_admin') ?? false;
    const isFirmAdmin = user.roles?.includes('firm_admin') ?? false;

    // Backend 403s are the real boundary; this only hides what the user
    // could never open. Modules need their view permission (custom roles
    // see exactly their modules), money pages need the financial flag.
    const canSee = (item: NavItem): boolean => {
        if (item.adminOnly && !isFirmAdmin && !isSuperAdmin) return false;
        if (item.roles && !item.roles.some((r) => user.roles?.includes(r))) return false;
        if (item.permission) {
            const needed = Array.isArray(item.permission) ? item.permission : [item.permission];
            if (!hasAnyPermission(user.permissions, needed)) return false;
        }
        if (item.requiresFinances && !isFirmAdmin && !hasPermission(user.permissions, 'view_finances')) {
            if (!(item.altPermission && hasPermission(user.permissions, item.altPermission))) return false;
        }
        if (item.requiresReport && !user.can_view_health_report) return false;
        if (item.requiresSraAuditReady && !user.can_view_sra_audit_ready) return false;
        return true;
    };

    // Longest href match wins so /time/sessions doesn't also highlight /time.
    const visibleChildren = (item: NavItem): NavItem[] =>
        (item.children ?? []).filter(canSee);

    // Group headings are not pages, so they must not win the active-link match.
    const allNavItems = [
        ...navItems.flatMap((i) => (i.groupOnly ? visibleChildren(i) : [i, ...visibleChildren(i)])),
        ...adminItems.flatMap((i) => [i, ...visibleChildren(i)]),
    ];
    const bestMatch = allNavItems
        .filter((i) => url === i.href || url.startsWith(i.href + '/'))
        .sort((a, b) => b.href.length - a.href.length)[0];
    const isActive = (item: NavItem) => bestMatch?.href === item.href || (url === item.href);

    const visibleNavItems = navItems.filter((item) =>
        item.groupOnly ? visibleChildren(item).length > 0 : canSee(item),
    );

    const handleLogout = () => {
        router.post('/logout');
    };

    const SidebarContent = () => (
        <div className="flex h-full flex-col">
            {/* Logo */}
            <div className="flex h-20 items-center px-6">
                <Link href={isSuperAdmin ? '/superadmin/dashboard' : '/dashboard'} className="flex min-w-0 flex-1 items-center" onClick={() => setSidebarOpen(false)}>
                    <BrandLogo variant="dark" compact />
                </Link>
                {/* Close button — mobile drawer only */}
                <button
                    type="button"
                    aria-label="Close menu"
                    onClick={() => setSidebarOpen(false)}
                    className="ml-2 shrink-0 rounded-lg p-2 text-white/80 transition-colors hover:bg-white/10 hover:text-white lg:hidden"
                >
                    <X className="h-5 w-5" />
                </button>
            </div>

             <Separator className="bg-white/15" />

            {/* Nav */}
             <nav className="sidebar-scrollbar flex-1 space-y-0.5 overflow-y-auto px-3 py-4">
                {(isSuperAdmin ? superAdminNavItems : visibleNavItems).map((item) => {
                    const children = isSuperAdmin ? [] : visibleChildren(item);
                    const hasChildren = children.length > 0;
                    const groupOnly = Boolean(item.groupOnly) && hasChildren;
                    // Auto-open while the section is active; manual toggles override.
                    const sectionActive = (!groupOnly && isActive(item)) || children.some((c) => isActive(c));
                    const open = hasChildren && (openMenus[item.routeName] ?? sectionActive);
                    const rowClass = cn(
                        'group flex w-full items-center gap-3 rounded-xl px-3 py-2.5 text-left text-sm font-medium transition-colors',
                        hasChildren && 'pr-12',
                        sectionActive && (groupOnly || isActive(item))
                            ? 'bg-slate-800 text-white shadow-sm'
                            : 'text-white hover:bg-white/10 hover:text-white',
                    );
                    return (
                        <div key={item.routeName}>
                            <div className="relative">
                                {groupOnly ? (
                                    <button
                                        type="button"
                                        aria-expanded={open}
                                        onClick={() => setOpenMenus((m) => ({ ...m, [item.routeName]: !open }))}
                                        className={rowClass}
                                    >
                                        <item.icon className={cn(
                                            'h-4 w-4 shrink-0 transition-colors',
                                            sectionActive ? 'text-white' : 'text-white/80 group-hover:text-white',
                                        )} />
                                        {item.label}
                                    </button>
                                ) : (
                                    <Link
                                        href={item.href}
                                        onClick={() => {
                                            setSidebarOpen(false);
                                            if (hasChildren) setOpenMenus((m) => ({ ...m, [item.routeName]: true }));
                                        }}
                                        className={cn(
                                            rowClass,
                                            isActive(item)
                                                ? 'bg-slate-800 text-white shadow-sm'
                                                : 'text-white hover:bg-white/10 hover:text-white',
                                        )}
                                    >
                                        <item.icon className={cn(
                                            'h-4 w-4 shrink-0 transition-colors',
                                            isActive(item) ? 'text-white' : 'text-white/80 group-hover:text-white'
                                        )} />
                                        {item.label}
                                        {isActive(item) && !hasChildren && <span className="ml-auto h-1.5 w-1.5 rounded-full bg-white" />}
                                    </Link>
                                )}
                                {hasChildren && (
                                    <button
                                        type="button"
                                        aria-label={open ? `Collapse ${item.label}` : `Expand ${item.label}`}
                                        onClick={() => setOpenMenus((m) => ({ ...m, [item.routeName]: !open }))}
                                        className="absolute right-2 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-white/70 transition-colors hover:bg-white/10 hover:text-white"
                                    >
                                        <ChevronDown className={cn('h-4 w-4 transition-transform duration-200', !open && '-rotate-90')} />
                                    </button>
                                )}
                            </div>
                            {hasChildren && (
                                <div
                                    className={cn(
                                        'grid transition-all duration-300 ease-in-out',
                                        open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0',
                                    )}
                                >
                                    <div className="overflow-hidden">
                                        <div className="ml-3 mt-0.5 space-y-0.5">
                                            {children.map((child) => (
                                                <Link
                                                    key={child.routeName}
                                                    href={child.href}
                                                    onClick={() => setSidebarOpen(false)}
                                                    className={cn(
                                                        'group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                                                        isActive(child)
                                                            ? 'bg-slate-800 text-white shadow-sm'
                                                            : 'text-white/80 hover:bg-white/10 hover:text-white',
                                                    )}
                                                >
                                                    <child.icon className={cn(
                                                        'h-4 w-4 shrink-0 transition-colors',
                                                        isActive(child) ? 'text-white' : 'text-white/50 group-hover:text-white',
                                                    )} />
                                                    {child.label}
                                                    {isActive(child) && <span className="ml-auto h-1.5 w-1.5 rounded-full bg-white" />}
                                                </Link>
                                            ))}
                                        </div>
                                    </div>
                                </div>
                            )}
                        </div>
                    );
                })}

                {!isSuperAdmin && isFirmAdmin && (
                    <>
                        <div className="pt-5 pb-2">
                             <p className="px-3 text-xs font-semibold text-white/70 uppercase tracking-[0.15em]">Admin</p>
                        </div>
                        {adminItems.map((item) => {
                            const children = visibleChildren(item);
                            // Child hrefs carry ?section= deep links: match the path
                            // plus the section param (read from the live URL so it
                            // works whether or not Inertia's url includes query).
                            const childActive = (c: NavItem) => {
                                if (isActive(c)) return true;
                                const [cPath, cQuery] = c.href.split('?');
                                if (typeof window === 'undefined' || window.location.pathname !== cPath) return false;
                                const want = cQuery ? new URLSearchParams(cQuery).get('section') : null;
                                const got = new URLSearchParams(window.location.search).get('section');
                                if (want) return got === want;
                                return got === null || ['profile', 'appearance', 'security'].includes(got);
                            };
                            const sectionActive = isActive(item) || children.some(childActive);
                            const open = openMenus[item.routeName] ?? sectionActive;
                            return (
                                <div key={item.routeName}>
                                    <div className="relative">
                                        <Link
                                            href={item.href}
                                            onClick={() => { setSidebarOpen(false); setOpenMenus((m) => ({ ...m, [item.routeName]: true })); }}
                                            className={cn(
                                                'group flex items-center gap-3 rounded-xl px-3 py-2.5 pr-12 text-sm font-medium transition-colors',
                                                sectionActive
                                                    ? 'bg-slate-800 text-white shadow-sm'
                                                    : 'text-white hover:bg-white/10 hover:text-white',
                                            )}
                                        >
                                            <item.icon className={cn(
                                                'h-4 w-4 shrink-0 transition-colors',
                                                sectionActive ? 'text-white' : 'text-white/80 group-hover:text-white'
                                            )} />
                                            {item.label}
                                        </Link>
                                        <button
                                            type="button"
                                            aria-label={open ? 'Collapse' : 'Expand'}
                                            onClick={() => setOpenMenus((m) => ({ ...m, [item.routeName]: !open }))}
                                            className="absolute right-2 top-1/2 -translate-y-1/2 rounded-lg p-1.5 text-white/70 transition-colors hover:bg-white/10 hover:text-white"
                                        >
                                            <ChevronDown className={cn('h-4 w-4 transition-transform duration-200', !open && '-rotate-90')} />
                                        </button>
                                    </div>
                                    <div className={cn(
                                        'grid transition-all duration-300 ease-in-out',
                                        open ? 'grid-rows-[1fr] opacity-100' : 'grid-rows-[0fr] opacity-0',
                                    )}>
                                        <div className="overflow-hidden">
                                            <div className="ml-3 mt-0.5 space-y-0.5">
                                                {children.map((child) => (
                                                    <Link
                                                        key={child.routeName}
                                                        href={child.href}
                                                        onClick={() => setSidebarOpen(false)}
                                                        className={cn(
                                                            'group flex items-center gap-3 rounded-xl px-3 py-2.5 text-sm font-medium transition-colors',
                                                            childActive(child)
                                                                ? 'bg-slate-800 text-white shadow-sm'
                                                                : 'text-white/80 hover:bg-white/10 hover:text-white',
                                                        )}
                                                    >
                                                        <child.icon className={cn(
                                                            'h-4 w-4 shrink-0 transition-colors',
                                                            childActive(child) ? 'text-white' : 'text-white/50 group-hover:text-white',
                                                        )} />
                                                        {child.label}
                                                        {childActive(child) && <span className="ml-auto h-1.5 w-1.5 rounded-full bg-white" />}
                                                    </Link>
                                                ))}
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            );
                        })}
                    </>
                )}
            </nav>

        </div>
    );

    return (
        <div className="flex h-screen h-[100dvh] overflow-hidden bg-background">
            {/* Desktop sidebar - ink surface with a warm accent at the base */}
            <aside className="hidden shrink-0 overflow-hidden lg:flex lg:w-60 lg:flex-col" style={{background: '#142D3A', borderRight: '1px solid #2A4356'}}>
                <SidebarContent />
            </aside>

            {/* Mobile sidebar overlay */}
            {sidebarOpen && (
                <div className="fixed inset-0 z-50 lg:hidden">
                    <div className="fixed inset-0 bg-foreground/20 backdrop-blur-[2px]" onClick={() => setSidebarOpen(false)} />
                    <aside className="fixed inset-y-0 left-0 flex w-60 flex-col overflow-hidden shadow-2xl" style={{background: '#142D3A', borderRight: '1px solid #2A4356'}}>
                        <SidebarContent />
                    </aside>
                </div>
            )}

            {/* Main content */}
            <div className="flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden">
                {/* Topbar */}
                <header className="flex h-[68px] sm:h-[72px] items-center justify-between border-b border-border/70 bg-card px-3 sm:px-5 lg:px-10 shrink-0">
                    <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-4">
                        <Button variant="ghost" size="icon" className="lg:hidden h-10 w-10 shrink-0" onClick={() => setSidebarOpen(true)}
                        >
                            <Menu className="h-6 w-6" />
                        </Button>
                        {!isSuperAdmin && user.firm && (
                            <div className="flex min-w-0 items-center gap-2">
                                {user.firm.logo_url && (
                                    <img
                                        src={user.firm.logo_url}
                                        alt=""
                                        className="h-9 w-auto max-w-[200px] shrink-0 object-contain sm:h-10 lg:h-11"
                                    />
                                )}
                                <span
                                    className="truncate text-base font-semibold leading-tight tracking-[0.01em] text-foreground sm:text-[19px] lg:text-[21px]"
                                    style={{ fontFamily: "'Playfair Display', Georgia, 'Times New Roman', serif" }}
                                    title={user.firm.name}
                                >
                                    {user.firm.name}
                                </span>
                            </div>
                        )}
                        {crumbs && crumbs.length > 0 && (
                            <>
                                {!isSuperAdmin && user.firm && (
                                    <span className="hidden h-4 w-px shrink-0 bg-border sm:block" aria-hidden />
                                )}
                                <nav aria-label="Breadcrumb" className="flex min-w-0 items-center gap-1.5 text-sm text-muted-foreground">
                                    {crumbs.map((crumb, index) => (
                                        <span key={`${crumb.label}-${index}`} className="flex min-w-0 items-center gap-1.5">
                                            {index > 0 && <span aria-hidden className="text-muted-foreground/70">›</span>}
                                            {crumb.href ? (
                                                <Link href={crumb.href} className="truncate hover:text-foreground">{crumb.label}</Link>
                                            ) : (
                                                <span className="truncate text-foreground/80" title={crumb.label}>{crumb.label}</span>
                                            )}
                                        </span>
                                    ))}
                                </nav>
                            </>
                        )}
                    </div>

                    <div className="flex shrink-0 items-center gap-2 sm:gap-3">
                        <UkHeaderClock />
                        <TimerPill />
                        {/* Search icon for small screens (full button needs the room) */}
                        <Button
                            variant="outline"
                            size="icon"
                            className="h-9 w-9 md:hidden"
                            aria-label="Search"
                            onClick={() => setSearchOpen(true)}
                        >
                            <Search className="h-4 w-4" />
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            pill
                            className="hidden gap-2 md:inline-flex"
                            onClick={() => setSearchOpen(true)}
                        >
                            <Search className="h-4 w-4" />
                            Search
                        </Button>
                        <NotificationBell />
                        <Popover open={userMenuOpen} onOpenChange={setUserMenuOpen}>
                            <PopoverTrigger asChild>
                                <button
                                    type="button"
                                    aria-label="Account menu"
                                    aria-expanded={userMenuOpen}
                                    className="flex items-center gap-2 rounded-md border border-border/60 bg-background px-2.5 py-2 text-sm transition-colors hover:border-border hover:bg-muted/50"
                                >
                                    <Avatar className="h-9 w-9">
                                        <AvatarImage src={user.avatar_url ?? undefined} />
                                        <AvatarFallback className="bg-brand-500 text-brand-950 text-sm font-bold">
                                            {initials(user.full_name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <span className="hidden sm:block font-medium text-base text-foreground max-w-40 truncate">{shortName(user.full_name) || user.full_name}</span>
                                    <ChevronDown className={cn('hidden h-4 w-4 text-muted-foreground transition-transform duration-200 sm:block', userMenuOpen && 'rotate-180')} />
                                </button>
                            </PopoverTrigger>
                            <PopoverContent align="end" className="w-64 p-1.5">
                                <div className="flex items-center gap-3 rounded-lg bg-muted/50 px-3 py-2.5">
                                    <Avatar className="h-10 w-10 shrink-0">
                                        <AvatarImage src={user.avatar_url ?? undefined} />
                                        <AvatarFallback className="bg-brand-500 text-brand-950 text-sm font-bold">
                                            {initials(user.full_name)}
                                        </AvatarFallback>
                                    </Avatar>
                                    <div className="min-w-0">
                                        <p className="truncate text-sm font-semibold text-foreground">{shortName(user.full_name) || user.full_name}</p>
                                        <p className="truncate text-xs text-muted-foreground">{user.email}</p>
                                        {(user.firm?.name || user.roles?.[0]) && (
                                            <p className="mt-0.5 truncate text-xs text-muted-foreground/70">
                                                {[user.firm?.name, user.roles?.[0] ? (ROLE_LABELS[user.roles[0]] ?? user.roles[0]) : null].filter(Boolean).join(' · ')}
                                            </p>
                                        )}
                                    </div>
                                </div>
                                <div className="mt-1.5 space-y-0.5">
                                    <Link
                                        href="/profile"
                                        onClick={() => setUserMenuOpen(false)}
                                        className="flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left text-sm text-foreground transition-colors hover:bg-muted"
                                    >
                                        <UserRound className="h-4 w-4 shrink-0 text-muted-foreground" />
                                        Profile
                                    </Link>

                                    <Link
                                        href="/two-factor/setup"
                                        onClick={() => setUserMenuOpen(false)}
                                        className="flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left text-sm text-foreground transition-colors hover:bg-muted"
                                    >
                                        <ShieldCheck className="h-4 w-4 shrink-0 text-muted-foreground" />
                                        Two-step login
                                    </Link>
                                    <button
                                        type="button"
                                        onClick={() => { setUserMenuOpen(false); handleLogout(); }}
                                        className="flex w-full items-center gap-2.5 rounded-md px-2.5 py-2 text-left text-sm text-destructive transition-colors hover:bg-destructive/10"
                                    >
                                        <LogOut className="h-4 w-4 shrink-0" />
                                        Sign out
                                    </button>
                                </div>
                            </PopoverContent>
                        </Popover>
                    </div>
                </header>

                {/* Flash messages */}
                {(flash.success || flash.error || flash.warning) && (
                    <div className="px-4 pt-4 lg:px-6 space-y-2">
                        {flash.success && (
                            <div className="flash-success">
                                {flash.success}
                            </div>
                        )}
                        {flash.error && (
                            <div className="flash-error">
                                {flash.error}
                            </div>
                        )}
                        {flash.warning && (
                            <div className="flash-warning">
                                {flash.warning}
                            </div>
                        )}
                    </div>
                )}

                {/* Page content */}
                <main className="min-h-0 min-w-0 flex-1 overflow-x-hidden overflow-y-auto overscroll-contain bg-background px-3 py-3 sm:px-5 sm:py-4 lg:px-10 lg:py-6 [scrollbar-gutter:stable]">
                    <div className="w-full min-w-0">
                        {children}
                    </div>
                </main>
            </div>

            <GlobalSearch open={searchOpen} onOpenChange={setSearchOpen} />
        </div>
    );
}
