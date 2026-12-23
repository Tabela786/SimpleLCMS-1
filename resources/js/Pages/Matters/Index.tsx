import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState, useEffect, useMemo, useRef } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { CollapsiblePanel } from '@/components/CollapsiblePanel';
import { Card, CardContent } from '@/components/ui/card';
import { DynamicTable, type DynamicColumn } from '@/components/table/DynamicTable';
import type { TablePreferences } from '@/lib/tablePreferences';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog';
import { getDateUrgency } from '@/components/ui/urgency-dot';
import { daysUntilDate, formatDate, formatHearingRange, isOverdueDate, splitDateTime, MATTER_STATUS_LABELS, MATTER_PRIORITY_LABELS, MATTER_PRIORITY_STYLES, PRACTICE_AREA_LABELS, ROLE_LABELS, shortName } from '@/lib/utils';
import { hasPermission, hasAnyPermission } from '@/lib/utils';
import { UserAvatar } from '@/components/ui/user-avatar';
import { Plus, Search, X, Calendar, Clock, ListTodo, Briefcase, Flag, Trash2, Check } from 'lucide-react';
import type { Matter, PaginatedData, PageProps } from '@/types';
import NextStepPicker from '@/components/matters/NextStepPicker';

interface Props {
    matters: PaginatedData<Matter>;
    filters: { search?: string; status?: string; practice_area?: string; category?: string; per_page?: number | string; sort_by?: string | null; sort_dir?: 'asc' | 'desc' | null; date_from?: string; date_to?: string };
    counts: { all: number; open: number; closed: number };
    buckets: { opened: number; in_progress: number; on_hold: number; closed: number };
    tablePreferences?: TablePreferences | null;
    users: { id: string; full_name: string; role: string }[];
    assignedMatterIds: string[];
}

const PER_PAGE_OPTIONS = [10, 20, 25, 50, 100];

// Tabs mirror the state buckets exactly, so a tab count always matches the
// list it shows. Legacy '?category=open' (everything not closed) normalises
// to 'all' below -- the backend still honours it for old bookmarks.
type MatterCategory = 'all' | 'opened' | 'in_progress' | 'on_hold' | 'closed';

const CATEGORY_TABS: { value: MatterCategory; label: string }[] = [
    { value: 'all', label: 'All' },
    { value: 'opened', label: 'Opened' },
    { value: 'in_progress', label: 'In Progress' },
    { value: 'on_hold', label: 'On Hold' },
    { value: 'closed', label: 'Closed' },
];

function useDebounce(value: string, delay: number) {
    const [debounced, setDebounced] = useState(value);
    useEffect(() => {
        const t = setTimeout(() => setDebounced(value), delay);
        return () => clearTimeout(t);
    }, [value, delay]);
    return debounced;
}

const statusVariant: Record<string, any> = {
    open: 'success', in_progress: 'info', in_review: 'warning',
    actively_progressing: 'info', reviewing: 'warning', being_worked: 'info',
    pending_court_date: 'warning', awaiting_client: 'info',
    awaiting_opponent: 'info', awaiting_response: 'info', awaiting_third_party: 'info',
    awaiting_respondent_solicitors: 'info', awaiting_claimant_solicitors: 'info',
    on_hold: 'secondary', closed: 'default', archived: 'secondary',
};

const FEE_ARRANGEMENT_LABELS: Record<string, string> = {
    hourly_rate: 'Hourly Rate',
    fixed_fee: 'Fixed Fee',
    contingency: 'Contingency',
    retainer: 'Retainer',
};

const statusBadgeStyles: Record<string, string> = {
    open: 'bg-emerald-50 text-emerald-700 border-emerald-200',
    in_progress: 'bg-sky-50 text-sky-700 border-sky-200',
    actively_progressing: 'bg-sky-50 text-sky-700 border-sky-200',
    being_worked: 'bg-sky-50 text-sky-700 border-sky-200',
    in_review: 'bg-amber-50 text-amber-800 border-amber-200',
    reviewing: 'bg-amber-50 text-amber-800 border-amber-200',
    pending_court_date: 'bg-amber-50 text-amber-800 border-amber-200',
    awaiting_client: 'bg-violet-50 text-violet-700 border-violet-200',
    awaiting_opponent: 'bg-violet-50 text-violet-700 border-violet-200',
    awaiting_response: 'bg-violet-50 text-violet-700 border-violet-200',
    awaiting_third_party: 'bg-violet-50 text-violet-700 border-violet-200',
    awaiting_respondent_solicitors: 'bg-violet-50 text-violet-700 border-violet-200',
    awaiting_claimant_solicitors: 'bg-violet-50 text-violet-700 border-violet-200',
    on_hold: 'bg-zinc-100 text-zinc-600 border-zinc-200',
    closed: 'bg-zinc-100 text-zinc-700 border-zinc-200',
    archived: 'bg-zinc-100 text-zinc-600 border-zinc-200',
};

export default function MattersIndex({ matters, filters, counts, buckets, tablePreferences, users, assignedMatterIds }: Props) {
    const { auth } = usePage<PageProps>().props;
    const isFirmAdmin = auth.user?.roles?.includes('firm_admin') || auth.user?.roles?.includes('super_admin') || false;
    // Backend MatterPolicy::create mirrors this exactly (create_matters).
    const canCreateMatter = hasPermission(auth.user?.permissions, 'create_matters');
    const can = (perms: string[]) => hasAnyPermission(auth.user?.permissions, perms);
    // Inline editors mirror the dedicated endpoints exactly: assignment
    // rights for responsible (firm admin or manage_assignments, on matters
    // the user can already update), matter-edit rights for status.
    const canManageAssignment = isFirmAdmin || can(['manage_assignments']);
    const canEditMatter = isFirmAdmin || can(['edit_matters', 'manage_matters']);
    // The all-matters override: sees every file assigned or not (backend
    // MatterPolicy + scopeVisibleTo mirror this; the closed freeze still
    // applies, so open-state is always required below).
    const seesAllMatters = isFirmAdmin || can(['view_all_matters']);
    const isOpenMatter = (m: Matter) => m.status !== 'closed' && m.status !== 'archived';
    const isAssigned = (m: Matter) => isFirmAdmin || seesAllMatters || (assignedMatterIds ?? []).includes(m.id);
    const canAssignRow = (m: Matter) => canManageAssignment && (isFirmAdmin || (isOpenMatter(m) && isAssigned(m)));
    const canStatusRow = (m: Matter) => (canEditMatter || can(['edit_all_matters'])) && (isFirmAdmin || (isOpenMatter(m) && isAssigned(m)));
    const [search, setSearch]   = useState(filters.search ?? '');
    const [status, setStatus]   = useState(filters.status ?? '_all');
    const [area, setArea]       = useState(filters.practice_area ?? '_all');
    const [priority, setPriority] = useState((filters as any).priority ?? '_all');
    const [dateFrom, setDateFrom] = useState(filters.date_from ?? '');
    const [dateTo, setDateTo] = useState(filters.date_to ?? '');
    const [category, setCategory] = useState<MatterCategory>(
        ['opened', 'in_progress', 'on_hold', 'closed'].includes(filters.category ?? '')
            ? (filters.category as MatterCategory)
            : 'all',
    );
    const tabCount = (tab: MatterCategory): number => {
        switch (tab) {
            case 'all': return counts?.all ?? 0;
            case 'opened': return buckets?.opened ?? 0;
            case 'in_progress': return buckets?.in_progress ?? 0;
            case 'on_hold': return buckets?.on_hold ?? 0;
            case 'closed': return buckets?.closed ?? 0;
        }
    };
    const [perPage, setPerPage] = useState(() => {
        const n = Number(filters.per_page ?? matters.per_page ?? 20);
        return PER_PAGE_OPTIONS.includes(n) ? n : 20;
    });
    const debouncedSearch       = useDebounce(search, 300);
    const isFirstRun            = useRef(true);
    // Server-side column sort, mirrored in the URL so it survives reloads
    // and shares. Click cycles: none -> ascending -> descending -> none.
    const [sortBy, setSortBy] = useState<string | null>(filters.sort_by ?? null);
    const [sortDir, setSortDir] = useState<'asc' | 'desc'>(filters.sort_dir === 'desc' ? 'desc' : 'asc');
    const cycleSort = (key: string) => {
        if (sortBy !== key) {
            setSortBy(key);
            setSortDir('asc');
        } else if (sortDir === 'asc') {
            setSortDir('desc');
        } else {
            setSortBy(null);
            setSortDir('asc');
        }
    };
    const [editingHearing, setEditingHearing] = useState<Matter | null>(null);
    // Inline editors: responsible + status, straight from the index table.
    const [editingResponsible, setEditingResponsible] = useState<Matter | null>(null);
    const [responsibleUserId, setResponsibleUserId] = useState('');
    const [responsibleSearch, setResponsibleSearch] = useState('');
    const [responsibleSaving, setResponsibleSaving] = useState(false);
    const [responsibleError, setResponsibleError] = useState<string | null>(null);
    const [editingStatus, setEditingStatus] = useState<Matter | null>(null);
    const [editingNextStep, setEditingNextStep] = useState<Matter | null>(null);
    const [statusValue, setStatusValue] = useState('');
    const [statusSaving, setStatusSaving] = useState(false);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [closeBill, setCloseBill] = useState(false);
    const [closeDocs, setCloseDocs] = useState(false);
    const [closeRetention, setCloseRetention] = useState('');

    const openResponsibleModal = (matter: Matter) => {
        setEditingResponsible(matter);
        setResponsibleUserId(matter.responsible_user_id ?? '');
        setResponsibleSearch('');
        setResponsibleError(null);
    };
    const openStatusModal = (matter: Matter) => {
        setEditingStatus(matter);
        setStatusValue(matter.status);
        setStatusError(null);
        setCloseBill(false);
        setCloseDocs(false);
        setCloseRetention('');
    };
    const filteredUsers = users.filter((u) =>
        u.full_name.toLowerCase().includes(responsibleSearch.trim().toLowerCase())
    );
    function saveResponsible() {
        if (!editingResponsible || !responsibleUserId) return;
        setResponsibleSaving(true);
        setResponsibleError(null);
        router.put(`/matters/${editingResponsible.id}/responsible`, {
            responsible_user_id: responsibleUserId,
        }, {
            preserveScroll: true,
            onSuccess: () => { setEditingResponsible(null); router.reload({ only: ['matters'] }); },
            onError: (errors) => setResponsibleError(Object.values(errors).flat().join(' ') || 'Could not save.'),
            onFinish: () => setResponsibleSaving(false),
        });
    }
    function saveStatus() {
        if (!editingStatus || !statusValue) return;
        const becomingClosed = (statusValue === 'closed' || statusValue === 'archived')
            && editingStatus.status !== 'closed' && editingStatus.status !== 'archived';
        setStatusSaving(true);
        setStatusError(null);
        router.put(`/matters/${editingStatus.id}/status`, {
            status: statusValue,
            ...(becomingClosed ? {
                final_bill_settled: closeBill,
                documents_filed: closeDocs,
                retention_until: closeRetention,
            } : {}),
        }, {
            preserveScroll: true,
            onSuccess: () => { setEditingStatus(null); router.reload({ only: ['matters'] }); },
            onError: (errors) => setStatusError(Object.values(errors).flat().join(' ') || 'Could not save.'),
            onFinish: () => setStatusSaving(false),
        });
    }
    // Closed matters are read-only for lawyers; firm admins keep full control.
    const hearingLocked = !!editingHearing && (editingHearing.status === 'closed' || editingHearing.status === 'archived') && !isFirmAdmin;
    const [hearingDate, setHearingDate] = useState('');
    const [hearingTime, setHearingTime] = useState('');
    const [hearingEndDate, setHearingEndDate] = useState('');
    const [hearingEndTime, setHearingEndTime] = useState('');
    const [hearingSaving, setHearingSaving] = useState(false);
    const [hearingList, setHearingList] = useState<{ id: string; title: string; start_at: string; end_at: string | null }[]>([]);
    const [hearingLoading, setHearingLoading] = useState(false);

    // A matter can hold several upcoming hearings: the dialog lists them
    // all (with per-item delete) and the form below always ADDS a new one.
    function openHearingManager(matter: Matter) {
        setEditingHearing(matter);
        setHearingDate('');
        setHearingTime('');
        setHearingEndDate('');
        setHearingEndTime('');
        setHearingList([]);
        setHearingLoading(true);
        fetch(`/matters/${matter.id}/hearing-dates`, { headers: { Accept: 'application/json' } })
            .then((res) => res.json())
            .then((data) => setHearingList(data.hearings ?? []))
            .catch(() => setHearingList([]))
            .finally(() => setHearingLoading(false));
    }

    function refreshHearingList(matter: Matter) {
        fetch(`/matters/${matter.id}/hearing-dates`, { headers: { Accept: 'application/json' } })
            .then((res) => res.json())
            .then((data) => setHearingList(data.hearings ?? []))
            .catch(() => {});
    }
    const [editingDeadline, setEditingDeadline] = useState<Matter | null>(null);
    const [deadlineDate, setDeadlineDate] = useState('');
    const [deadlineSaving, setDeadlineSaving] = useState(false);
    const [viewingTasks, setViewingTasks] = useState<Matter | null>(null);

    const columns: DynamicColumn<Matter>[] = useMemo(() => [
        {
            id: 'matter', sortable: true, header: 'Matter', defaultWidth: 280, minWidth: 200, maxWidth: 420, hideable: false,
            cell: (matter) => (
                <>
                    <p className="text-sm font-semibold leading-snug text-foreground transition-colors [display:-webkit-box] [-webkit-box-orient:vertical] [-webkit-line-clamp:2] overflow-hidden break-words group-hover:text-primary" title={matter.name}>{matter.name}</p>
                    <p className="mt-0.5 text-xs leading-snug tabular-nums tracking-wide text-muted-foreground">{matter.matter_number}</p>
                </>
            ),
        },
        {
            id: 'practice_area', sortable: true, header: 'Practice Area', defaultWidth: 130, minWidth: 100, maxWidth: 220,
            cell: (matter) => <span className="whitespace-nowrap text-sm text-muted-foreground">{PRACTICE_AREA_LABELS[matter.practice_area]}</span>,
        },
        {
            id: 'clients', header: 'Clients / Contact', defaultWidth: 170, minWidth: 130, maxWidth: 280,
            cell: (matter) => (
                <p className="text-sm leading-snug text-muted-foreground [display:-webkit-box] [-webkit-box-orient:vertical] [-webkit-line-clamp:2] overflow-hidden break-words" title={matter.client_names ?? undefined}>{matter.client_names ?? '—'}</p>
            ),
        },
        {
            id: 'responsible', sortable: true, header: 'Responsible', defaultWidth: 160, minWidth: 120, maxWidth: 260,
            cell: (matter) => {
                const inner = matter.responsible_user?.full_name ? (
                    <span className="inline-flex items-center gap-2">
                        <UserAvatar user={matter.responsible_user} />
                        <span className="whitespace-nowrap text-sm text-muted-foreground">{shortName(matter.responsible_user.full_name)}</span>
                    </span>
                ) : (
                    <span className="text-sm text-muted-foreground">—</span>
                );
                return canAssignRow(matter) ? (
                    <button
                        type="button"
                        title="Click to change the responsible user"
                        onClick={(e) => { e.stopPropagation(); openResponsibleModal(matter); }}
                        className="inline-flex cursor-pointer items-center gap-1.5 rounded-md px-1 py-0.5 transition-colors hover:bg-primary/5 hover:underline hover:decoration-dotted hover:underline-offset-4"
                    >
                        {inner}
                    </button>
                ) : inner;
            },
        },
        {
            id: 'status', sortable: true, header: 'Status', defaultWidth: 190, minWidth: 140, maxWidth: 300,
            cell: (matter) => {
                const badge = (
                    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded border px-2.5 py-1 text-xs font-medium leading-none ${statusBadgeStyles[matter.status] ?? 'bg-muted text-muted-foreground border-border'}`}>
                        <span className="h-1.5 w-1.5 shrink-0 rounded-full bg-current" aria-hidden />
                        {MATTER_STATUS_LABELS[matter.status] ?? matter.status.replace(/_/g, ' ')}
                    </span>
                );
                return canStatusRow(matter) ? (
                    <button
                        type="button"
                        title="Click to change the status"
                        onClick={(e) => { e.stopPropagation(); openStatusModal(matter); }}
                        className="cursor-pointer rounded-md px-1 py-0.5 transition-all hover:bg-primary/5 hover:ring-1 hover:ring-primary/20"
                    >
                        {badge}
                    </button>
                ) : badge;
            },
        },
        {
            id: 'priority', sortable: true, header: 'Priority', defaultWidth: 120, minWidth: 100, maxWidth: 180,
            cell: (matter) => (
                <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded border px-2.5 py-1 text-xs font-medium leading-none ${MATTER_PRIORITY_STYLES[(matter as any).priority ?? 'medium'] ?? 'bg-muted text-muted-foreground border-border'}`}>
                    <Flag className="h-3 w-3 shrink-0" />
                    {MATTER_PRIORITY_LABELS[(matter as any).priority ?? 'medium']}
                </span>
            ),
        },
        {
            id: 'next_step', header: 'Next Step', defaultWidth: 240, minWidth: 180, maxWidth: 360,
            cell: (matter) => (
                <div className="min-w-0">
                    {canStatusRow(matter) ? (
                        <button
                            type="button"
                            title={matter.next_step ? 'Click to change the next step' : 'Set next step'}
                            onClick={(e) => { e.stopPropagation(); setEditingNextStep(matter); }}
                            className="cursor-pointer rounded-md px-1 py-0.5 text-left transition-all hover:bg-primary/5 hover:ring-1 hover:ring-primary/20"
                        >
                            {matter.next_step ? (
                                <p
                                    className="text-sm leading-snug text-foreground [display:-webkit-box] [-webkit-box-orient:vertical] [-webkit-line-clamp:2] overflow-hidden break-words"
                                    title={matter.next_step}
                                >
                                    {matter.next_step}
                                </p>
                            ) : (
                                <span className="text-sm tabular-nums text-muted-foreground/40">—</span>
                            )}
                            {matter.next_step_due && (
                                <p className="mt-0.5 text-xs tabular-nums text-muted-foreground">Due {formatDate(matter.next_step_due)}</p>
                            )}
                        </button>
                    ) : matter.next_step ? (
                        <p
                            className="text-sm leading-snug text-foreground [display:-webkit-box] [-webkit-box-orient:vertical] [-webkit-line-clamp:2] overflow-hidden break-words"
                            title={matter.next_step}
                        >
                            {matter.next_step}
                        </p>
                    ) : (
                        <span className="text-sm tabular-nums text-muted-foreground/40">—</span>
                    )}
                    {matter.tasks && matter.tasks.length > 0 && (
                        <button
                            className="mt-0.5 inline-flex items-center gap-1 rounded border border-border bg-muted/40 px-2 py-0.5 text-xs font-medium leading-none text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            title={`View all ${matter.tasks.length} tasks`}
                            onClick={(e) => {
                                e.stopPropagation();
                                setViewingTasks(matter);
                            }}
                        >
                            <ListTodo className="h-3 w-3 shrink-0" />
                            {matter.tasks.length} open
                        </button>
                    )}
                </div>
            ),
        },
        {
            id: 'deadline', sortable: true, header: 'Deadline', defaultWidth: 170, minWidth: 140, maxWidth: 240,
            cell: (matter) => {
                const urgency = getDateUrgency(matter.next_deadline);
                const days = daysUntilDate(matter.next_deadline);
                // A deadline earlier today has already passed — it is missed,
                // not merely "today". Date-only deadlines stay "today" all day.
                const isPastTime = days === 0 && isOverdueDate(matter.next_deadline);
                const isDanger = urgency === 'urgent' || isPastTime;
                const isSoon = !isPastTime && urgency === 'soon';
                const [, deadlineTime] = splitDateTime(matter.next_deadline);
                if (!matter.next_deadline) {
                    return (
                        <button
                            className="inline-flex items-center gap-1.5 rounded border border-border bg-muted/30 px-2.5 py-1 text-xs font-medium text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                            onClick={(e) => {
                                e.stopPropagation();
                                setEditingDeadline(matter);
                                setDeadlineDate('');
                            }}
                            title="Set deadline"
                        >
                            <Calendar className="h-3 w-3 shrink-0" />
                            —
                        </button>
                    );
                }
                let meta = '';
                if (days !== null) {
                    if (days < 0) meta = `Overdue · ${Math.abs(days)}d`;
                    else if (days === 0) meta = isPastTime ? 'Overdue' : 'Today';
                    else if (days === 1) meta = 'Tomorrow';
                    else if (days <= 7) meta = `In ${days}d`;
                    else meta = `In ${days}d`;
                }
                const boxStyles = isDanger
                    ? 'border-red-200 bg-red-50 text-red-600'
                    : isSoon
                        ? 'border-amber-200 bg-amber-50 text-amber-600'
                        : 'border-zinc-200 bg-zinc-50 text-zinc-500';
                const badgeStyles = isDanger
                    ? 'bg-red-50 text-red-700 border-red-200'
                    : isSoon
                        ? 'bg-amber-50 text-amber-700 border-amber-200'
                        : 'bg-zinc-50 text-zinc-600 border-zinc-200';
                return (
                    <button
                        className="group flex items-center gap-2.5 text-left"
                        title={matter.next_deadline ? `${formatDate(matter.next_deadline)}${deadlineTime ? ` · ${deadlineTime}` : ''}${meta ? ` · ${meta}` : ''} — click to edit` : undefined}
                        onClick={(e) => {
                            e.stopPropagation();
                            setEditingDeadline(matter);
                            const [d] = splitDateTime(matter.next_deadline);
                            setDeadlineDate(d);
                        }}
                    >
                        <span className={`flex h-7 w-7 shrink-0 items-center justify-center rounded border ${boxStyles}`}>
                            <Calendar className="h-3.5 w-3.5 shrink-0" />
                        </span>
                        <span className="flex min-w-0 flex-col">
                            <span className="whitespace-nowrap text-sm font-medium tabular-nums leading-none tracking-tight text-foreground">
                                {formatDate(matter.next_deadline)}
                                {deadlineTime && <span className="ml-1.5 font-normal text-muted-foreground">{deadlineTime}</span>}
                            </span>
                            {meta && (
                                <span className={`mt-0.5 inline-flex w-fit whitespace-nowrap rounded border px-1.5 py-0.5 text-xs font-medium leading-none ${badgeStyles}`}>
                                    <span className={`mr-1 inline-block h-1.5 w-1.5 self-center rounded-full ${isDanger ? 'bg-red-500' : isSoon ? 'bg-amber-500' : 'bg-zinc-400'}`} aria-hidden />
                                    {meta}
                                </span>
                            )}
                        </span>
                    </button>
                );
            },
        },
        {
            id: 'hearing_date', sortable: true, header: 'Hearing Date', defaultWidth: 170, minWidth: 140, maxWidth: 240,
            cell: (matter) => {
                const [, time] = splitDateTime(matter.hearing_date);
                const extraCount = Math.max(0, ((matter as any).calendar_events?.length ?? 0) - 1);
                const nextEnd = (matter as any).calendar_events?.[0]?.end_at ?? (matter as any).hearing_end ?? null;
                const range = formatHearingRange(matter.hearing_date, nextEnd);
                const fullTitle = range.multiDay
                    ? `${range.full} · ${range.courtDays} court days — click to manage`
                    : `${matter.hearing_date ? `${formatDate(matter.hearing_date)}${time ? ` · ${time}` : ''}` : ''}${extraCount > 0 ? ` (+${extraCount} more)` : ''} — click to manage`;
                return (
                    <button
                        className="inline-flex items-center gap-1.5 whitespace-nowrap text-sm text-muted-foreground transition-colors hover:text-primary"
                        title={matter.hearing_date ? fullTitle : 'Set hearing date and time'}
                        onClick={(e) => {
                            e.stopPropagation();
                            openHearingManager(matter);
                        }}
                    >
                        <Calendar className="h-3.5 w-3.5 shrink-0" />
                        {matter.hearing_date ? (
                            <span className="font-medium tabular-nums text-foreground">
                                {range.multiDay ? range.compact : formatDate(matter.hearing_date)}
                                {range.multiDay
                                    ? <span className="ml-1.5 font-normal text-muted-foreground">· {range.courtDays}d</span>
                                    : time && <span className="ml-1.5 font-normal text-muted-foreground">{time}</span>}
                                {extraCount > 0 && (
                                    <span className="ml-1.5 rounded-full bg-primary/10 px-1.5 py-0.5 text-[11px] font-semibold text-primary">+{extraCount}</span>
                                )}
                            </span>
                        ) : 'Set date'}
                    </button>
                );
            },
        },
        {
            id: 'open_tasks', sortable: true, header: 'Open Tasks', defaultWidth: 110, minWidth: 90, maxWidth: 160, defaultVisible: false,
            cell: (matter) => matter.tasks && matter.tasks.length > 0 ? (
                <button
                    className="inline-flex items-center gap-1.5 whitespace-nowrap rounded border border-primary/15 bg-primary/5 px-2.5 py-1 text-xs font-semibold text-primary transition-colors hover:bg-primary/10"
                    title={`View all ${matter.tasks.length} tasks`}
                    onClick={(e) => {
                        e.stopPropagation();
                        setViewingTasks(matter);
                    }}
                >
                    <ListTodo className="h-3 w-3 shrink-0" />
                    {matter.tasks.length}
                </button>
            ) : (
                <span className="text-sm text-muted-foreground/50">—</span>
            ),
        },
        {
            id: 'fee_type', sortable: true, header: 'Fee Type', defaultWidth: 125, minWidth: 100, maxWidth: 180, defaultVisible: false,
            cell: (matter) => (
                <span className="inline-flex items-center whitespace-nowrap rounded border border-border bg-muted/40 px-2.5 py-1 text-xs font-medium text-muted-foreground">
                    {FEE_ARRANGEMENT_LABELS[(matter as any).fee_arrangement] ?? (matter as any).fee_arrangement?.replace(/_/g, ' ') ?? '—'}
                </span>
            ),
        },
        {
            id: 'court', sortable: true, header: 'Court', defaultWidth: 150, minWidth: 110, maxWidth: 260, defaultVisible: false,
            cell: (matter) => (
                <p className="truncate text-sm text-muted-foreground" title={(matter as any).court ?? undefined}>{(matter as any).court ?? '—'}</p>
            ),
        },
        {
            id: 'court_ref', sortable: true, header: 'Court Ref', defaultWidth: 140, minWidth: 110, maxWidth: 220, defaultVisible: false,
            cell: (matter) => (
                <p className="truncate text-xs tabular-nums tracking-wide text-muted-foreground" title={(matter as any).court_reference ?? undefined}>{(matter as any).court_reference ?? '—'}</p>
            ),
        },
        {
            id: 'originator', sortable: true, header: 'Originated By', defaultWidth: 160, minWidth: 120, maxWidth: 240, defaultVisible: false,
            cell: (matter) => (matter as any).originating_user?.full_name ? (
                <span className="inline-flex items-center gap-2">
                    <UserAvatar user={(matter as any).originating_user} fallbackClassName="bg-muted text-muted-foreground" />
                    <span className="whitespace-nowrap text-sm text-muted-foreground">{(matter as any).originating_user.full_name}</span>
                </span>
            ) : (
                <span className="text-sm text-muted-foreground">—</span>
            ),
        },
        {
            id: 'description', sortable: true, header: 'Description', defaultWidth: 220, minWidth: 160, maxWidth: 360, defaultVisible: false,
            cell: (matter) => matter.description ? (
                <p className="text-sm leading-snug text-muted-foreground [display:-webkit-box] [-webkit-box-orient:vertical] [-webkit-line-clamp:2] overflow-hidden break-words" title={matter.description}>{matter.description}</p>
            ) : (
                <span className="text-sm italic text-muted-foreground/50">No description</span>
            ),
        },
        {
            id: 'opened_at', sortable: true, header: 'Opened', defaultWidth: 120, minWidth: 100, maxWidth: 180, defaultVisible: false,
            cell: (matter) => (
                <span className="whitespace-nowrap text-sm tabular-nums text-muted-foreground">{matter.opened_at ? formatDate(matter.opened_at) : '—'}</span>
            ),
        },
        {
            id: 'closed_at', sortable: true, header: 'Closed', defaultWidth: 120, minWidth: 100, maxWidth: 180, defaultVisible: false,
            cell: (matter) => (
                <span className="whitespace-nowrap text-sm tabular-nums text-muted-foreground">{matter.closed_at ? formatDate(matter.closed_at) : '—'}</span>
            ),
        },
    ], []);

    useEffect(() => {
        if (isFirstRun.current) { isFirstRun.current = false; return; }
        router.get('/matters', {
            sort_by:       sortBy || undefined,
            sort_dir:      sortBy ? sortDir : undefined,
            search:        debouncedSearch || undefined,
            status:        status === '_all' ? undefined : status,
            practice_area: area === '_all' ? undefined : area,
            priority:      priority === '_all' ? undefined : priority,
            date_from:     dateFrom || undefined,
            date_to:       dateTo || undefined,
            category:      category === 'all' ? undefined : category,
            // No `page` here on purpose, so changing rows-per-page (or any
            // filter) restarts at page 1 instead of landing on an empty page.
            per_page:      perPage === 20 ? undefined : perPage,
        }, { preserveState: true, replace: true });
    }, [debouncedSearch, status, area, priority, dateFrom, dateTo, category, perPage, sortBy, sortDir]);

    const hasFilters = search || status !== '_all' || area !== '_all' || priority !== '_all' || dateFrom || dateTo || category !== 'all';

    function clearAll() {
        setSearch(''); setStatus('_all'); setArea('_all'); setPriority('_all'); setDateFrom(''); setDateTo(''); setCategory('all');
    }

    // Statuses belong to a category -- switching tabs resets the status
    // filter so a stale "Closed" status can't empty out the Opened tab.
    function switchCategory(next: MatterCategory) {
        setCategory(next);
        setStatus('_all');
    }

    return (
        <AppLayout title="Matters">
            <Head title="Matters" />

            <div className="flex flex-col gap-3 mb-4">
                <div className="flex items-center justify-between">
                    <h1 className="text-2xl font-extrabold tracking-tight">Matters</h1>
                    {canCreateMatter && (
                        <Button asChild className="gap-2">
                            <Link href="/matters/create"><Plus className="h-4 w-4" />New Matter</Link>
                        </Button>
                    )}
                </div>
                <CollapsiblePanel className="mb-0">
                <div className="grid grid-cols-2 gap-3 xl:grid-cols-4">
                    {[
                        { label: 'Opened', value: buckets?.opened ?? 0, href: '/matters?category=opened', strip: 'bg-emerald-500' },
                        { label: 'In Progress', value: buckets?.in_progress ?? 0, href: '/matters?category=in_progress', strip: 'bg-sky-500' },
                        { label: 'On Hold', value: buckets?.on_hold ?? 0, href: '/matters?category=on_hold', strip: 'bg-amber-500' },
                        { label: 'Closed', value: buckets?.closed ?? 0, href: '/matters?category=closed', strip: 'bg-zinc-400' },
                    ].map((b) => (
                        <Link key={b.label} href={b.href} className="group relative overflow-hidden rounded-xl border border-border/40 bg-white transition-all duration-300 hover:shadow-[0_8px_30px_-8px_rgba(0,0,0,0.08)]">
                            <div className={`absolute left-0 top-0 h-full w-1 ${b.strip} rounded-l-xl`} />
                            <div className="px-4 py-3.5">
                                <p className="text-[10px] font-semibold uppercase tracking-[0.07em] text-foreground/70">{b.label}</p>
                                <p className="mt-1 text-xl font-bold leading-none tracking-[-0.03em] tabular-nums text-foreground">{b.value}</p>
                            </div>
                        </Link>
                    ))}
                </div>
                </CollapsiblePanel>
                <div className="flex items-center gap-1 self-start rounded-lg border border-border/60 bg-muted/40 p-1" role="tablist" aria-label="Matter categories">
                    {CATEGORY_TABS.map((tab) => {
                        const active = category === tab.value;
                        return (
                            <button
                                key={tab.value}
                                role="tab"
                                aria-selected={active}
                                onClick={() => switchCategory(tab.value)}
                                className={`inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-sm font-medium transition-colors ${
                                    active
                                        ? 'bg-card text-foreground shadow-sm'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                {tab.label}
                                <span className={`min-w-5 rounded px-1 text-center text-xs font-semibold tabular-nums ${
                                    active ? 'bg-primary/10 text-primary' : 'bg-muted text-muted-foreground'
                                }`}>
                                    {tabCount(tab.value)}
                                </span>
                            </button>
                        );
                    })}
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <div className="relative flex-1 min-w-[200px]">
                        <Search className="absolute left-2.5 top-1/2 -translate-y-1/2 h-3.5 w-3.5 text-muted-foreground/60" />
                        <Input
                            className="pl-8 h-9 text-sm"
                            placeholder="Search by name, number, client…"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                        {search && (
                            <button onClick={() => setSearch('')} className="absolute right-2.5 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground">
                                <X className="h-3.5 w-3.5" />
                            </button>
                        )}
                    </div>
                    <Select value={status} onValueChange={setStatus}>
                        <SelectTrigger className="h-9 w-40 text-sm"><SelectValue placeholder="Status" /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="_all">All statuses</SelectItem>
                            {Object.entries(MATTER_STATUS_LABELS).map(([k, v]) => <SelectItem key={k} value={k}>{v}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    <Select value={area} onValueChange={setArea}>
                        <SelectTrigger className="h-9 w-44 text-sm"><SelectValue placeholder="Practice area" /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="_all">All areas</SelectItem>
                            {Object.entries(PRACTICE_AREA_LABELS).map(([k, v]) => <SelectItem key={k} value={k}>{v}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    <Select value={priority} onValueChange={setPriority}>
                        <SelectTrigger className="h-9 w-32 text-sm"><SelectValue placeholder="Priority" /></SelectTrigger>
                        <SelectContent>
                            <SelectItem value="_all">All priorities</SelectItem>
                            {Object.entries(MATTER_PRIORITY_LABELS).map(([k, v]) => <SelectItem key={k} value={k}>{v}</SelectItem>)}
                        </SelectContent>
                    </Select>
                    <div className="flex h-9 items-center gap-1.5">
                        <Label htmlFor="matter-date-from" className="text-xs font-medium text-muted-foreground uppercase tracking-wide">From</Label>
                        <Input id="matter-date-from" type="date" className="h-9 w-[148px] text-sm" value={dateFrom} onChange={(e) => setDateFrom(e.target.value)} />
                    </div>
                    <div className="flex h-9 items-center gap-1.5">
                        <Label htmlFor="matter-date-to" className="text-xs font-medium text-muted-foreground uppercase tracking-wide">To</Label>
                        <Input id="matter-date-to" type="date" className="h-9 w-[148px] text-sm" value={dateTo} onChange={(e) => setDateTo(e.target.value)} />
                    </div>
                    {hasFilters && (
                        <button onClick={clearAll} className="flex items-center gap-1 text-xs text-muted-foreground hover:text-destructive transition-colors">
                            <X className="h-3 w-3" />Clear
                        </button>
                    )}
                </div>
            </div>

            <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                <CardContent className="p-0">
                    {matters.data.length === 0 ? (
                        <div className="py-16 text-center">
                            <div className="mx-auto mb-4 flex h-14 w-14 items-center justify-center rounded-full bg-muted">
                                <Briefcase className="h-7 w-7 text-muted-foreground" />
                            </div>
                            <p className="text-foreground font-medium mb-1">No matters found</p>
                            <p className="text-muted-foreground text-sm mb-4">
                                {hasFilters ? 'Try adjusting your search or filters' : 'Get started by creating your first matter'}
                            </p>
                            {canCreateMatter && (
                                <Button asChild>
                                    <Link href="/matters/create"><Plus className="h-4 w-4 mr-2" />New Matter</Link>
                                </Button>
                            )}
                        </div>
                    ) : (
                        <DynamicTable
                            tableKey="matters.index"
                            columns={columns}
                            data={matters.data}
                            initialPreferences={tablePreferences}
                            getRowId={(matter) => matter.id}
                            compact
                            onRowClick={(matter) => router.visit(`/matters/${matter.id}`)}
                            sortKey={sortBy}
                            sortDir={sortDir}
                            onSort={cycleSort}
                        />
                    )}

                    {/* Pagination */}
                    {matters.total > 0 && (
                        <div className="flex flex-wrap items-center justify-between gap-3 px-4 py-3 border-t">
                            <div className="flex flex-wrap items-center gap-x-3 gap-y-2">
                                <p className="text-sm text-muted-foreground">
                                    Showing {matters.from}–{matters.to} of {matters.total}
                                </p>
                                <span className="hidden h-4 w-px bg-border sm:block" aria-hidden />
                                <label className="flex items-center gap-2 text-sm text-muted-foreground">
                                    Rows per page
                                    <Select value={String(perPage)} onValueChange={(v) => setPerPage(Number(v))}>
                                        <SelectTrigger className="h-8 w-[76px] text-sm"><SelectValue /></SelectTrigger>
                                        <SelectContent>
                                            {PER_PAGE_OPTIONS.map((n) => (
                                                <SelectItem key={n} value={String(n)}>{n}</SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                </label>
                            </div>
                            {matters.last_page > 1 && (
                                <div className="flex gap-1">
                                    {matters.links.map((link, i) => (
                                        <Button key={i} variant={link.active ? 'default' : 'outline'} size="sm" disabled={!link.url} onClick={() => link.url && router.visit(link.url)}
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    ))}
                                </div>
                            )}
                        </div>
                    )}
                </CardContent>
            </Card>
            <Dialog open={!!editingNextStep} onOpenChange={(open) => { if (!open) setEditingNextStep(null); }}>
                <DialogContent className="max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Next Step</DialogTitle>
                        <DialogDescription>
                            {editingNextStep?.matter_number} — {editingNextStep?.name}
                        </DialogDescription>
                    </DialogHeader>
                    {editingNextStep && (
                        <NextStepPicker
                            matterId={editingNextStep.id}
                            nextStep={editingNextStep.next_step}
                            nextStepDue={editingNextStep.next_step_due}
                            canEdit={canStatusRow(editingNextStep)}
                            compact
                            onSaved={() => { setEditingNextStep(null); router.reload({ only: ['matters'] }); }}
                        />
                    )}
                </DialogContent>
            </Dialog>

            {/* Deadline Dialog */}
            <Dialog open={!!editingDeadline} onOpenChange={(open) => { if (!open) setEditingDeadline(null); }}>
                <DialogContent className="max-w-sm">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Clock className="h-5 w-5 text-warning" />
                            Deadline
                        </DialogTitle>
                        <DialogDescription>
                            {editingDeadline?.name}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3 py-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="deadline_date">Date</Label>
                            <Input
                                id="deadline_date"
                                type="date"
                                value={deadlineDate}
                                onChange={(e) => setDeadlineDate(e.target.value)}
                            />
                        </div>
                        <p className="text-xs text-muted-foreground">
                            This date belongs to the matter. It does not change any task.
                        </p>
                    </div>
                    <DialogFooter className="gap-2">
                        {editingDeadline?.next_deadline && (
                            <Button variant="outline" className="text-destructive hover:text-destructive" disabled={deadlineSaving} onClick={() => {
                                    setDeadlineSaving(true);
                                    router.put(`/matters/${editingDeadline.id}/deadline`, {
                                        deadline: null,
                                    }, {
                                        preserveScroll: true,
                                        preserveState: true,
                                        onFinish: () => { setDeadlineSaving(false); setEditingDeadline(null); },
                                    });
                                }}
                            >
                                Clear Deadline
                            </Button>
                        )}
                        <Button variant="outline" onClick={() => setEditingDeadline(null)} disabled={deadlineSaving}>
                            Cancel
                        </Button>
                        <Button disabled={!deadlineDate || deadlineSaving} onClick={() => {
                                if (!editingDeadline) return;
                                setDeadlineSaving(true);
                                router.put(`/matters/${editingDeadline.id}/deadline`, {
                                    deadline: deadlineDate,
                                }, {
                                    preserveScroll: true,
                                    preserveState: true,
                                    onFinish: () => { setDeadlineSaving(false); setEditingDeadline(null); },
                                });
                            }}
                        >
                            {deadlineSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Hearing Date Dialog */}
            <Dialog open={!!editingHearing} onOpenChange={(open) => { if (!open) setEditingHearing(null); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Calendar className="h-5 w-5 text-primary" />
                            Hearing Dates
                        </DialogTitle>
                        <DialogDescription>
                            {editingHearing?.name} — a matter can hold several upcoming hearings.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2">
                        {hearingLoading ? (
                            <p className="py-4 text-center text-sm text-muted-foreground">Loading hearings…</p>
                        ) : hearingList.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-border bg-muted/30 px-3 py-4 text-center text-sm text-muted-foreground">
                                No upcoming hearings. Add the first one below.
                            </p>
                        ) : (
                            hearingList.map((h) => {
                                const [d, t] = splitDateTime(h.start_at);
                                const [ed, et] = h.end_at ? splitDateTime(h.end_at) : ['', ''];
                                const sameDay = ed !== '' && ed === d;
                                const range = formatHearingRange(h.start_at, h.end_at);
                                return (
                                    <div key={h.id} className="flex items-center gap-3 rounded-lg border border-border/60 px-3 py-2" title={range.multiDay ? range.full : undefined}>
                                        <Calendar className="h-4 w-4 shrink-0 text-primary" />
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-medium tabular-nums text-foreground">
                                                {range.multiDay ? (
                                                    <>{range.compact}<span className="font-normal text-muted-foreground"> · {range.courtDays} court day{(range.courtDays ?? 0) === 1 ? '' : 's'}</span></>
                                                ) : (
                                                    <>{formatDate(d)}{t && <span className="font-normal"> {t}</span>}
                                                    {ed !== '' && (
                                                        <span className="font-normal text-muted-foreground">
                                                            {' → '}{sameDay ? (et || '') : `${formatDate(ed)}${et ? ` ${et}` : ''}`}
                                                        </span>
                                                    )}</>
                                                )}
                                            </p>
                                        </div>
                                        <Button
                                            variant="ghost" size="sm"
                                            className="h-7 w-7 p-0 text-muted-foreground hover:text-destructive"
                                            title="Remove this hearing"
                                            disabled={hearingSaving || hearingLocked}
                                            onClick={() => {
                                                if (!editingHearing) return;
                                                setHearingSaving(true);
                                                router.delete(`/matters/${editingHearing.id}/hearing-dates/${h.id}`, {
                                                    preserveScroll: true,
                                                    preserveState: true,
                                                    onFinish: () => {
                                                        setHearingSaving(false);
                                                        refreshHearingList(editingHearing);
                                                    },
                                                });
                                            }}
                                        >
                                            <Trash2 className="h-3.5 w-3.5" />
                                        </Button>
                                    </div>
                                );
                            })
                        )}
                    </div>
                    <div className="space-y-3 border-t border-border/60 pt-4">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="hearing_date">Start date</Label>
                                <Input
                                    id="hearing_date"
                                    type="date"
                                    value={hearingDate}
                                    onChange={(e) => setHearingDate(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="hearing_time">Start time</Label>
                                <Input
                                    id="hearing_time"
                                    type="time"
                                    value={hearingTime}
                                    onChange={(e) => setHearingTime(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="hearing_end_date">End date</Label>
                                <Input
                                    id="hearing_end_date"
                                    type="date"
                                    min={hearingDate || undefined}
                                    value={hearingEndDate}
                                    onChange={(e) => setHearingEndDate(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="hearing_end_time">End time</Label>
                                <Input
                                    id="hearing_end_time"
                                    type="time"
                                    value={hearingEndTime}
                                    onChange={(e) => setHearingEndTime(e.target.value)}
                                />
                            </div>
                        </div>
                        <p className="text-xs text-muted-foreground">
                            Start time defaults to 10:00 when left empty. Leave the end empty for a one-hour hearing.
                        </p>
                        {(() => {
                            if (!hearingDate || !hearingEndDate) return null;
                            const range = formatHearingRange(
                                `${hearingDate} ${hearingTime || '10:00'}:00`,
                                `${hearingEndDate} ${hearingEndTime || hearingTime || '10:00'}:00`,
                            );
                            if (!range.multiDay) return null;
                            return (
                                <p className="rounded-lg bg-primary/5 border border-primary/20 px-3 py-2 text-xs font-medium text-foreground tabular-nums">
                                    {range.full} · {range.courtDays} court day{(range.courtDays ?? 0) === 1 ? '' : 's'} (weekends excluded)
                                </p>
                            );
                        })()}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setEditingHearing(null)} disabled={hearingSaving}>
                            Done
                        </Button>
                        {!hearingLocked && (
                        <Button disabled={!hearingDate || hearingSaving} onClick={() => {
                                if (!editingHearing) return;
                                setHearingSaving(true);
                                router.post(`/matters/${editingHearing.id}/hearing-dates`, {
                                    hearing_date: hearingDate,
                                    hearing_time: hearingTime || undefined,
                                    hearing_end_date: hearingEndDate || undefined,
                                    hearing_end_time: hearingEndTime || undefined,
                                }, {
                                    preserveScroll: true,
                                    preserveState: true,
                                    onFinish: () => {
                                        setHearingSaving(false);
                                        setHearingDate('');
                                        setHearingTime('');
                                        setHearingEndDate('');
                                        setHearingEndTime('');
                                        refreshHearingList(editingHearing);
                                    },
                                });
                            }}
                        >
                            {hearingSaving ? 'Adding…' : 'Add Hearing'}
                        </Button>
                        )}
                        {hearingLocked && (
                            <p className="text-xs text-amber-700">This matter is closed — read-only.</p>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Responsible User Dialog */}
            <Dialog open={!!editingResponsible} onOpenChange={(open) => { if (!open) setEditingResponsible(null); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <UserAvatar user={{ full_name: editingResponsible?.responsible_user?.full_name ?? '?' } as any} className="h-5 w-5" />
                            Responsible User
                        </DialogTitle>
                        <DialogDescription>
                            {editingResponsible?.matter_number} — {editingResponsible?.name}. The responsible user is
                            always assigned and can see the whole file.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2">
                        <div className="relative">
                            <Search className="absolute left-2.5 top-1/2 h-3.5 w-3.5 -translate-y-1/2 text-muted-foreground/60" />
                            <Input
                                value={responsibleSearch}
                                onChange={(e) => setResponsibleSearch(e.target.value)}
                                placeholder="Search team members…"
                                className="pl-8"
                            />
                        </div>
                        <div className="max-h-64 space-y-1 overflow-y-auto py-1">
                            {filteredUsers.length === 0 ? (
                                <p className="px-3 py-4 text-center text-sm text-muted-foreground">No team members match.</p>
                            ) : (
                                filteredUsers.map((u) => {
                                    const selected = u.id === responsibleUserId;
                                    return (
                                        <button
                                            key={u.id}
                                            type="button"
                                            onClick={() => setResponsibleUserId(u.id)}
                                            className={`flex w-full items-center gap-2.5 rounded-lg border px-3 py-2 text-left transition-colors ${selected ? 'border-primary bg-primary/5' : 'border-border/60 hover:bg-muted/40'}`}
                                        >
                                            <UserAvatar user={u} className="h-7 w-7" fallbackClassName="text-[10px]" />
                                            <span className="min-w-0 flex-1">
                                                <span className="block truncate text-sm font-medium text-foreground">{u.full_name}</span>
                                                <span className="block text-xs capitalize text-muted-foreground">{ROLE_LABELS[u.role] ?? u.role}</span>
                                            </span>
                                            {selected && <Check className="h-4 w-4 shrink-0 text-primary" />}
                                        </button>
                                    );
                                })
                            )}
                        </div>
                        {responsibleError && <p className="text-xs text-destructive">{responsibleError}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setEditingResponsible(null)} disabled={responsibleSaving}>
                            Cancel
                        </Button>
                        <Button disabled={!responsibleUserId || responsibleSaving} onClick={saveResponsible}>
                            {responsibleSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Status Dialog */}
            <Dialog open={!!editingStatus} onOpenChange={(open) => { if (!open) setEditingStatus(null); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Status</DialogTitle>
                        <DialogDescription>
                            {editingStatus?.matter_number} — {editingStatus?.name}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2">
                        <Select value={statusValue} onValueChange={setStatusValue}>
                            <SelectTrigger className="h-11">
                                <SelectValue placeholder="Select status…" />
                            </SelectTrigger>
                            <SelectContent>
                                {Object.keys(MATTER_STATUS_LABELS).map((st) => (
                                    <SelectItem key={st} value={st}>{MATTER_STATUS_LABELS[st]}</SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                        {(statusValue === 'closed' || statusValue === 'archived') && editingStatus && editingStatus.status !== 'closed' && editingStatus.status !== 'archived' && (
                            <div className="space-y-3 pt-1">
                                <p className="text-xs text-amber-700">The file will not close while client money is still held. Tick both boxes. Leave the date blank to use the firm’s retention period (usually 6 years).</p>
                                <label className="flex items-start gap-2 text-sm">
                                    <input type="checkbox" className="mt-0.5 h-4 w-4" checked={closeBill} onChange={(e) => setCloseBill(e.target.checked)} />
                                    <span>Final bill has been issued and paid, or written off</span>
                                </label>
                                <label className="flex items-start gap-2 text-sm">
                                    <input type="checkbox" className="mt-0.5 h-4 w-4" checked={closeDocs} onChange={(e) => setCloseDocs(e.target.checked)} />
                                    <span>Documents have been filed</span>
                                </label>
                                <div className="space-y-1">
                                    <Label htmlFor="index_retention">Destruction date</Label>
                                    <Input id="index_retention" type="date" value={closeRetention} onChange={(e) => setCloseRetention(e.target.value)} />
                                </div>
                            </div>
                        )}
                        {(statusValue === 'closed' || statusValue === 'archived') && editingStatus && (editingStatus.status === 'closed' || editingStatus.status === 'archived') && (
                            <p className="text-xs text-amber-700">Closing makes the file read-only for lawyers. Only a firm admin can reopen it.</p>
                        )}
                        {statusError && <p className="text-xs text-destructive">{statusError}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setEditingStatus(null)} disabled={statusSaving}>
                            Cancel
                        </Button>
                        <Button
                            disabled={!statusValue || statusSaving || ((statusValue === 'closed' || statusValue === 'archived') && !!editingStatus && editingStatus.status !== 'closed' && editingStatus.status !== 'archived' && (!closeBill || !closeDocs))}
                            onClick={saveStatus}
                        >
                            {statusSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Upcoming Tasks Dialog */}
            <Dialog open={!!viewingTasks} onOpenChange={(open) => { if (!open) setViewingTasks(null); }}>
                <DialogContent className="max-w-md max-h-[75vh] overflow-y-auto">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <ListTodo className="h-5 w-5 text-primary" />
                            Upcoming Tasks
                        </DialogTitle>
                        <DialogDescription>{viewingTasks?.name}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2">
                        {viewingTasks?.tasks && viewingTasks.tasks.length > 0 ? (
                            viewingTasks.tasks.map((task) => (
                                <div key={task.id} className="flex items-start gap-3 rounded-lg border border-border/60 p-3">
                                    <div className="mt-0.5">
                                        {task.status === 'in_progress' ? (
                                            <div className="h-2.5 w-2.5 rounded-full bg-primary animate-pulse" />
                                        ) : (
                                            <div className="h-2.5 w-2.5 rounded-full bg-muted-foreground/40" />
                                        )}
                                    </div>
                                    <div className="flex-1 min-w-0">
                                        <p className="text-sm font-medium leading-snug">{task.title}</p>
                                        <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 mt-1">
                                            {task.due_date && (
                                                <span className="text-xs text-muted-foreground flex items-center gap-1">
                                                    <Clock className="h-3 w-3" />
                                                    {formatDate(task.due_date)}
                                                </span>
                                            )}
                                            <Badge
                                                variant={
                                                    task.priority === 'high' ? 'destructive' :
                                                    task.priority === 'low' ? 'secondary' : 'outline'
                                                }
                                                className="text-sm capitalize"
                                            >
                                                {task.priority}
                                            </Badge>
                                            {task.assignee && (
                                                <span className="inline-flex items-center gap-1 text-xs text-muted-foreground">
                                                    <UserAvatar user={task.assignee} className="h-4 w-4" fallbackClassName="text-[8px]" />
                                                    {task.assignee.full_name}
                                                </span>
                                            )}
                                        </div>
                                    </div>
                                </div>
                            ))
                        ) : (
                            <p className="text-sm text-muted-foreground text-center py-4">No upcoming tasks.</p>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
