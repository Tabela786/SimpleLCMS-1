import { Head, Link, router, usePage } from '@inertiajs/react';
import { lazy, Suspense, useEffect, useRef, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { CollapsiblePanel } from '@/components/CollapsiblePanel';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { PageTabs } from '@/components/ui/page-tabs';
import {
    Table, TableHeader, TableHeaderRow, TableBody, TableFooter, TableRow, TableHead, TableCell,
} from '@/components/ui/table';
import { Badge } from '@/components/ui/badge';
import { TaskDueBadge } from '@/components/ui/task-due-badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Textarea } from '@/components/ui/textarea';
import { cn, daysUntilDate, formatCurrency, formatDate, formatDateTime, formatDmy, formatTime, formatHearingRange, hasPermission, hasAnyPermission, isOverdueDate, splitDateTime, sanitizeUploadFilename, MATTER_STATUS_LABELS, MATTER_PRIORITY_LABELS, MATTER_PRIORITY_STYLES, PRACTICE_AREA_LABELS, shortName } from '@/lib/utils';
import { UserAvatar } from '@/components/ui/user-avatar';
import { AccountBadges } from '@/components/AccountBadge';
import {
    ArrowLeft, Clock, Receipt, Wallet, FileText, CheckSquare, Users, Edit, Plus, Download,
    Gavel, Calendar, TrendingUp, AlertTriangle, ChevronRight, ChevronDown, MessageSquare, Timer,
    Paperclip, ExternalLink, PoundSterling, Eye, X, Pencil, Trash2, Upload, Search,
    Landmark, CalendarClock, Flag, Folder, FolderOpen, CircleCheck, RotateCcw, BookOpenText, Lock, Copy, Check, ShieldCheck, Mail,
} from 'lucide-react';
import type { Matter, Expense, Document, TrustEntry, User, PageProps } from '@/types';
import { useUploadQueue } from '@/hooks/useUploadQueue';
import LettersToSend, { type MatterLetterRow } from '@/components/letters/LettersToSend';
import MatterConflicts from '@/components/conflicts/MatterConflicts';
import MatterEmailsPanel, { type MatterEmailRow } from '@/components/matters/MatterEmailsPanel';
import type { ConflictCheckView, OtherPartyView } from '@/types';
import { UploadQueueList } from '@/components/documents/UploadQueueList';
const DocumentPreview = lazy(() => import('@/components/documents/DocumentPreview'));
import MatterFileMenu, { ClosureChecklistFields, UnreadHandoverBanner, type ClosureDefaults, type ClosureRecord, type FileReviewRow, type HandoverNote } from '@/components/matters/MatterFileMenu';
import NextStepPicker from '@/components/matters/NextStepPicker';
import { useUnsavedChanges } from '@/hooks/useUnsavedChanges';
import { namedUploadsFromFiles, type NamedUpload } from '@/lib/documentName';
import { SuggestedDocumentNames } from '@/components/documents/SuggestedDocumentNames';

// Mirrors the enum on expenses.category -- anything else is rejected by the
// database, so the form offers exactly these.
const EXPENSE_CATEGORIES: { value: string; label: string }[] = [
    { value: 'court_fees', label: 'Court fees' },
    { value: 'counsel_fees', label: "Counsel's fees" },
    { value: 'travel', label: 'Travel' },
    { value: 'disbursement', label: 'Disbursement' },
    { value: 'stamp_duty', label: 'Stamp duty' },
    { value: 'search_fees', label: 'Search fees' },
    { value: 'translation', label: 'Translation' },
    { value: 'other', label: 'Other' },
];

const expenseCategoryLabel = (value?: string | null) =>
    EXPENSE_CATEGORIES.find((c) => c.value === value)?.label ?? '—';

// Human labels for task statuses (the stored values are todo/in_progress/…).
const TASK_STATUS_LABELS: Record<string, string> = {
    todo: 'To Do',
    in_progress: 'In Progress',
    review: 'In Review',
    done: 'Done',
};

interface Props {
    matter: Matter & {
        contacts: any[];
        time_entries: any[];
        expenses?: Expense[];
        documents?: Document[];
        trust_entries?: TrustEntry[];
        invoices: any[];
        notes: any[];
        tasks: any[];
        responsible_user?: User;
        unbilled_time_value?: number;
    };
    users: { id: string; full_name: string }[];
    viewFinancial: boolean;
    ledgerBalances?: { client: string; office: string } | null;
    letters?: MatterLetterRow[];
    canRaiseDraftInvoice?: boolean;
    activeTimer: {
        matter_id: string;
        matter_name: string;
        matter_number: string;
        started_at: string;
        activity_type: string;
        description: string;
        rate?: number;
        paused_at?: string | null;
        total_paused_seconds?: number;
    } | null;
    deletedDocuments?: any[];
    conflictChecks?: ConflictCheckView[];
    otherParties?: OtherPartyView[];
    canClearConflicts?: boolean;
    handovers?: HandoverNote[];
    fileReviews?: FileReviewRow[];
    closure?: ClosureRecord | null;
    closureDefaults?: ClosureDefaults;
    canSupervise?: boolean;
    sinceLastLook?: {
        count: number;
        looked_on: string;
        items: { label: string }[];
    } | null;
    closureReadiness?: {
        level: 'green' | 'amber' | 'red';
        label: string;
        items: { key: string; label: string; ok: boolean; level: string; detail: string }[];
    };
    sraReadiness?: {
        missing: { key: string; label: string; fix: string; href: string }[];
        imported: boolean;
        import_source: string | null;
        aml_recorded: boolean;
    };
    sraStageGuidance?: {
        stage: string;
        overall: 'green' | 'amber' | 'red';
        honest_note: string;
        items: { key: string; label: string; status: string; tip: string; citation: string; rule_url: string; extra_url: string | null }[];
    } | null;
    starterPacks?: Record<string, string>;
    suggestedStarterPack?: string | null;
    matterEmails?: MatterEmailRow[];
    microsoftConnected?: boolean;
    clientEmail?: string | null;
    clientAml?: {
        contact_id: string;
        contact_name: string;
        summary: string;
        effective_status: string;
        expiring_soon: boolean;
        href: string;
    } | null;
    clientUpdate?: {
        last_update_on: string | null;
        last_update_note: string | null;
        interval_days: number;
        mailto: string | null;
        client_email: string | null;
        client_reference: string | null;
    } | null;
}

export default function ShowMatter({ matter, users, viewFinancial, activeTimer: serverTimer, ledgerBalances, deletedDocuments = [], letters = [], canRaiseDraftInvoice = false, conflictChecks = [], otherParties = [], canClearConflicts = false, handovers = [], fileReviews = [], closure = null, closureDefaults, canSupervise = false, sinceLastLook = null, closureReadiness, sraReadiness, sraStageGuidance = null, starterPacks = {}, suggestedStarterPack = null, clientUpdate = null, matterEmails = [], microsoftConnected = false, clientEmail = null, clientAml = null }: Props) {
    const { auth } = usePage<PageProps>().props;
    // Page access enforces assignment, the can* flags below mirror the
    // backend gates exactly (module permission + closed-file freeze). Money
    // actions stay behind the financial flag.
    const userRoles = auth.user?.roles ?? [];
    const isFirmAdmin = userRoles.includes('firm_admin') || userRoles.includes('super_admin');
    const canManageFinances = isFirmAdmin || hasPermission(auth.user?.permissions, 'manage_finances');
    // Closed = status is closed/archived (Matter::CLOSED_STATUSES). Everything
    // else counts as open, so finishing a matter is a single status flip.
    const isClosed = matter.status === 'closed' || matter.status === 'archived';
    const overviewLetters = isClosed ? letters : letters.filter((letter) => letter.kind !== 'closing');
    const closingLetter = letters.find((letter) => letter.kind === 'closing') ?? null;
    // Lawyers see closed matters read-only; firm admins keep full control.
    const matterLocked = isClosed && !isFirmAdmin;
    const canRaiseDraft = !matterLocked && (canManageFinances || viewFinancial);
    // Every button below mirrors its backend gate exactly: module permission
    // (role-carried or direct) plus the closed-file freeze. Assignment holds
    // on this page already (unassigned matters 404 server-side).
    const can = (p: string | string[]) => hasAnyPermission(auth.user?.permissions, Array.isArray(p) ? p : [p]);
    const canEditMatter = !matterLocked && can(['edit_matters', 'manage_matters', 'edit_all_matters']);
    const canLogTime = !matterLocked && can(['create_time_entries', 'manage_time_entries']);
    const canAddNote = canEditMatter;
    const canEditDates = canEditMatter;
    const canAddTask = !matterLocked && can(['create_tasks', 'manage_tasks']);
    const canEditTask = !matterLocked && can(['edit_tasks', 'manage_tasks']);
    const canDeleteTask = !matterLocked && can(['delete_tasks', 'manage_tasks']);
    const canUploadDoc = !matterLocked && can(['upload_documents', 'manage_documents']);
    const canDeleteDoc = !matterLocked && can(['delete_documents', 'manage_documents']);
    const canAddExpense = !matterLocked && can(['create_expenses', 'manage_expenses']);
    const canEditExpense = !matterLocked && can(['edit_expenses', 'manage_expenses']);
    const canDeleteExpense = !matterLocked && can(['delete_expenses', 'manage_expenses']);
    // Time rows: backend TimeController requires owner-or-admin plus the
    // module permission, and refuses billed/locked/closed entries.
    const canTouchTimeEntry = (entry: any, perms: string[]) =>
        !matterLocked
        && !entry.billed && !entry.is_locked
        && (entry.user_id === auth.user?.id || isFirmAdmin)
        && can(perms);
    const canEditTimeEntry = (entry: any) => canTouchTimeEntry(entry, ['edit_time_entries', 'manage_time_entries']);
    const canDeleteTimeEntry = (entry: any) => canTouchTimeEntry(entry, ['delete_time_entries', 'manage_time_entries']);
    const [notes, setNotes] = useState<any[]>(matter.notes ?? []);
    const [timeEntries, setTimeEntries] = useState<any[]>(matter.time_entries ?? []);
    const [expenses, setExpenses] = useState<any[]>(matter.expenses ?? []);
    const [tasks, setTasks] = useState<any[]>(matter.tasks ?? []);
    const [documents, setDocuments] = useState<any[]>(matter.documents ?? []);
    const [removedDocuments, setRemovedDocuments] = useState<any[]>(deletedDocuments);
    const [docSearch, setDocSearch] = useState('');
    // Folder tree collapse state (Windows-style explorer). Empty = all expanded.
    const [collapsedFolders, setCollapsedFolders] = useState<string[]>([]);
    const toggleFolder = (path: string) => setCollapsedFolders((prev) => (
        prev.includes(path) ? prev.filter((p) => p !== path) : [...prev, path]
    ));
    const openFolderFromSearch = (path: string) => {
        const parts = path.split('/').filter(Boolean);
        const ancestors = parts.map((_, index) => parts.slice(0, index + 1).join('/'));
        setCollapsedFolders((prev) => prev.filter((folder) => !ancestors.includes(folder)));
        setDocSearch('');
    };
    const [hearingDialogOpen, setHearingDialogOpen] = useState(false);
    const [hearingDate, setHearingDate] = useState('');
    const [hearingTime, setHearingTime] = useState('');
    const [hearingEndDate, setHearingEndDate] = useState('');
    const [hearingEndTime, setHearingEndTime] = useState('');
    const [hearingSaving, setHearingSaving] = useState(false);

    // Opened date dialog state
    const [openedDialogOpen, setOpenedDialogOpen] = useState(false);
    const [openedDate, setOpenedDate] = useState('');
    const [openedSaving, setOpenedSaving] = useState(false);

    // Contacts dialog state
    const [contactsDialogOpen, setContactsDialogOpen] = useState(false);

    function openOpenedDialog() {
        const [d] = splitDateTime(matter.opened_at || '');
        setOpenedDate(d);
        setOpenedDialogOpen(true);
    }

    function saveOpened() {
        if (!openedDate) return;
        setOpenedSaving(true);
        router.put(`/matters/${matter.id}`, { opened_at: openedDate }, {
            preserveScroll: true,
            onFinish: () => { setOpenedSaving(false); setOpenedDialogOpen(false); },
        });
    }

    function openHearingDialog() {
        const [d, t] = splitDateTime((matter as any).hearing_date);
        setHearingDate(d);
        setHearingTime(t);
        setHearingEndDate('');
        setHearingEndTime('');
        setHearingDialogOpen(true);
    }

    function saveHearing() {
        if (!hearingDate) return;
        setHearingSaving(true);
        router.put(`/matters/${matter.id}/hearing-date`, {
            hearing_date: hearingDate,
            hearing_time: hearingTime || undefined,
            hearing_end_date: hearingEndDate || undefined,
            hearing_end_time: hearingEndTime || undefined,
        }, {
            preserveScroll: true,
            onFinish: () => { setHearingSaving(false); setHearingDialogOpen(false); setHearingsCount(null); },
        });
    }

    // ── All-hearings viewer ──
    // The sidebar shows only the next hearing; when more exist, this modal
    // lists every upcoming court date with its range and weekday count.
    const [hearingsModalOpen, setHearingsModalOpen] = useState(false);
    const [hearingsList, setHearingsList] = useState<{ id: string; title: string; start_at: string; end_at: string | null }[]>([]);
    const [hearingsLoading, setHearingsLoading] = useState(false);
    const [hearingsCount, setHearingsCount] = useState<number | null>(null);
    const [hearingDeleting, setHearingDeleting] = useState<string | null>(null);
    const totalHearings = hearingsCount ?? (matter as any).upcoming_hearings_count ?? 0;

    function openHearingsModal() {
        setHearingsModalOpen(true);
        setHearingsLoading(true);
        fetch(`/matters/${matter.id}/hearing-dates`, { headers: { Accept: 'application/json' } })
            .then((res) => res.json())
            .then((data) => {
                const list = data.hearings ?? [];
                setHearingsList(list);
                setHearingsCount(list.length);
            })
            .catch(() => setHearingsList([]))
            .finally(() => setHearingsLoading(false));
    }

    function deleteHearing(id: string) {
        if (!window.confirm('Remove this hearing date?')) return;
        setHearingDeleting(id);
        router.delete(`/matters/${matter.id}/hearing-dates/${id}`, {
            preserveScroll: true,
            onFinish: () => {
                setHearingDeleting(null);
                setHearingsList((prev) => {
                    const next = prev.filter((h) => h.id !== id);
                    setHearingsCount(next.length);
                    return next;
                });
                // The headline hearing may have changed — refresh the matter.
                router.reload({ only: ['matter'] });
            },
        });
    }

    // ── Close / Reopen ──
    const [statusDialog, setStatusDialog] = useState<null | 'close' | 'reopen'>(null);
    const [statusSaving, setStatusSaving] = useState(false);
    const openTasksCount = tasks.filter((t: any) => t.status !== 'done').length;

    const openHandoverRef = useRef<(() => void) | null>(null);
    const checklistDefaults: ClosureDefaults = closureDefaults ?? {
        retention_until: '',
        retention_years: 6,
        client_money_nil: true,
        client_money_balance: null,
    };
    const [closeBill, setCloseBill] = useState(false);
    const [closeDocs, setCloseDocs] = useState(false);
    const [closeRetention, setCloseRetention] = useState(checklistDefaults.retention_until);

    function resetClosureFields() {
        setCloseBill(false);
        setCloseDocs(false);
        setCloseRetention(checklistDefaults.retention_until);
    }

    function submitStatusChange(next: 'closed' | 'open') {
        setStatusSaving(true);
        router.patch(`/matters/${matter.id}`, {
            status: next,
            ...(next === 'closed' ? {
                final_bill_settled: closeBill,
                documents_filed: closeDocs,
                retention_until: closeRetention,
            } : {}),
        }, {
            preserveScroll: true,
            onFinish: () => { setStatusSaving(false); setStatusDialog(null); },
        });
    }

    // ── Live Timer State ──
    const [timerSession, setTimerSession] = useState(serverTimer && serverTimer.matter_id === matter.id ? serverTimer : null);
    const [timerElapsed, setTimerElapsed] = useState(0);
    const [timerPaused, setTimerPaused] = useState(!!(serverTimer && serverTimer.matter_id === matter.id && serverTimer.paused_at));
    const timerIntervalRef = useRef<ReturnType<typeof setInterval> | null>(null);

    // Timer form fields
    const matterHourlyRate = (matter as any).custom_fields?.hourly_rate ?? '';
    const [timerForm, setTimerForm] = useState({
        activity_type: 'other',
        description: '',
        rate: matterHourlyRate ? String(matterHourlyRate) : '',
        billable: true,
    });
    const [timerExpanded, setTimerExpanded] = useState(false);
    const [timerCheckOutOpen, setTimerCheckOutOpen] = useState(false);
    const [timerLoading, setTimerLoading] = useState(false);
    const [timerError, setTimerError] = useState<{ text: string; matterId: string | null } | null>(null);

    // Live editable fields while timer is running
    const [liveActivity, setLiveActivity] = useState(serverTimer?.activity_type ?? 'other');
    const [liveDescription, setLiveDescription] = useState(serverTimer?.description ?? '');

    useEffect(() => {
        if (timerSession) {
            const start = new Date(timerSession.started_at).getTime();
            const tick = () => {
                const rawElapsed = Math.floor((Date.now() - start) / 1000);
                const pausedSecs = timerSession.paused_at
                    ? (timerSession.total_paused_seconds ?? 0) + Math.floor((Date.now() - new Date(timerSession.paused_at).getTime()) / 1000)
                    : (timerSession.total_paused_seconds ?? 0);
                setTimerElapsed(Math.max(0, rawElapsed - pausedSecs));
            };
            tick();
            timerIntervalRef.current = setInterval(tick, 1000);
        } else {
            setTimerElapsed(0);
            setTimerPaused(false);
            if (timerIntervalRef.current) { clearInterval(timerIntervalRef.current); timerIntervalRef.current = null; }
        }
        return () => { if (timerIntervalRef.current) clearInterval(timerIntervalRef.current); };
    }, [timerSession]);

    function formatTimerElapsed(seconds: number): string {
        const h = Math.floor(seconds / 3600);
        const m = Math.floor((seconds % 3600) / 60);
        const s = seconds % 60;
        return `${h}:${String(m).padStart(2, '0')}:${String(s).padStart(2, '0')}`;
    }

    function getTimerToken(): string {
        return (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content ?? '';
    }

    async function timerCheckIn() {
        setTimerLoading(true);
        setTimerError(null);
        const token = getTimerToken();
        const res = await fetch('/time/checkin', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
            body: JSON.stringify({
                matter_id: matter.id,
                activity_type: timerForm.activity_type,
                description: timerForm.description || null,
                rate: timerForm.rate ? parseFloat(timerForm.rate) : undefined,
            }),
        });
        if (res.ok) {
            const payload = await res.json();
            setTimerSession(payload.session);
            setTimerPaused(false);
            setLiveActivity(payload.session.activity_type ?? 'other');
            setLiveDescription(payload.session.description ?? '');
            setTimerExpanded(false);
        } else {
            // Never fail silently: a stale timer on another matter (409) is
            // the usual cause — name it and link straight to it.
            try {
                const payload = await res.json();
                const active = payload.active_timer;
                setTimerError(active && active.matter_id !== matter.id
                    ? { text: `You're already tracking time on ${active.matter_number ?? ''} ${active.matter_name ?? ''}. Check out there first.`.trim(), matterId: active.matter_id }
                    : { text: payload.error || payload.message || 'Could not start tracking. Please try again.', matterId: null });
            } catch {
                setTimerError({ text: 'Could not start tracking. Please try again.', matterId: null });
            }
        }
        setTimerLoading(false);
    }

    async function timerPause() {
        const token = getTimerToken();
        const res = await fetch('/time/pause', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
        });
        if (res.ok) {
            setTimerPaused(true);
            setTimerSession((prev) => prev ? { ...prev, paused_at: new Date().toISOString() } : prev);
        }
    }

    async function timerResume() {
        const token = getTimerToken();
        const res = await fetch('/time/resume', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
        });
        if (res.ok) {
            const payload = await res.json();
            setTimerPaused(false);
            setTimerSession(payload.session);
        }
    }

    async function timerCheckOut() {
        setTimerLoading(true);
        const token = getTimerToken();
        const res = await fetch('/time/checkout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
            body: JSON.stringify({
                billable: timerForm.billable,
                rate: timerForm.rate ? parseFloat(timerForm.rate) : undefined,
                activity_type: liveActivity,
                description: liveDescription || null,
            }),
        });
        if (res.ok) {
            setTimerSession(null);
            setTimerPaused(false);
            setTimerCheckOutOpen(false);
            setTimerForm({ activity_type: 'other', description: '', rate: matterHourlyRate ? String(matterHourlyRate) : '', billable: true });
            try {
                const payload = await res.json();
                if (payload.entry) {
                    setTimeEntries((prev) => [payload.entry, ...prev]);
                }
            } catch {}
        }
        setTimerLoading(false);
    }

    async function timerDiscard() {
        if (!confirm('Discard this timer session? No time entry will be saved.')) return;
        const token = getTimerToken();
        const res = await fetch('/time/discard', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
        });
        if (res.ok) {
            setTimerSession(null);
            setTimerPaused(false);
            setTimerForm({ activity_type: 'other', description: '', rate: matterHourlyRate ? String(matterHourlyRate) : '', billable: true });
        }
    }

    const [noteModalOpen, setNoteModalOpen] = useState(false);
    const [noteSaving, setNoteSaving] = useState(false);
    const [noteError, setNoteError] = useState<string | null>(null);
    const [noteBody, setNoteBody] = useState('');
    const [noteBaseline, setNoteBaseline] = useState('');
    const [editingNote, setEditingNote] = useState<any>(null);

    const [timeModalOpen, setTimeModalOpen] = useState(false);
    const [editingTimeEntry, setEditingTimeEntry] = useState<any>(null);
    const [timeSaving, setTimeSaving] = useState(false);
    const [timeError, setTimeError] = useState<string | null>(null);
    const [timeForm, setTimeForm] = useState({
        date: new Date().toISOString().slice(0, 10),
        duration_minutes: '60',
        rate: '',
        billable: true,
        description: '',
    });
    const [timeDescriptionBaseline, setTimeDescriptionBaseline] = useState('');

    const [expenseModalOpen, setExpenseModalOpen] = useState(false);
    const [expenseSaving, setExpenseSaving] = useState(false);
    const [expenseError, setExpenseError] = useState<string | null>(null);
    const [editingExpense, setEditingExpense] = useState<any>(null);
    const [expenseForm, setExpenseForm] = useState({
        date: new Date().toISOString().slice(0, 10),
        amount: '',
        vat_amount: '',
        vatable: false,
        billable: true,
        vendor: '',
        category: '',
        description: '',
    });

    const [taskModalOpen, setTaskModalOpen] = useState(false);
    const [taskSaving, setTaskSaving] = useState(false);
    const [taskError, setTaskError] = useState<string | null>(null);
    const [editingTask, setEditingTask] = useState<any>(null);
    const [taskForm, setTaskForm] = useState({
        title: '',
        description: '',
        due_date: '',
        priority: 'medium',
        assignee_id: '',
    });
    const [taskBaseline, setTaskBaseline] = useState('');

    // Fee reminder: one-click shortcut on the Billing tab that creates a
    // matter-linked follow-up Task via the existing POST /tasks endpoint
    // (no new tables/queues/schedulers). The task then flows through the
    // existing machinery: dashboard widget, calendar deadline, and the
    // daily TaskDueNotification (due-tomorrow + overdue). Gated by
    // canAddTask, mirroring the backend closed-file freeze exactly, so on
    // a closed matter only a firm admin ever sees the button.
    const defaultFeeReminderDate = () => {
        const d = new Date();
        d.setDate(d.getDate() + 28);
        return d.toISOString().slice(0, 10);
    };
    const [feeReminderOpen, setFeeReminderOpen] = useState(false);
    const [feeReminderDate, setFeeReminderDate] = useState('');
    const [feeReminderSaving, setFeeReminderSaving] = useState(false);
    const [feeReminderError, setFeeReminderError] = useState<string | null>(null);

    const [docModalOpen, setDocModalOpen] = useState(false);
    const [pendingDocs, setPendingDocs] = useState<NamedUpload[]>([]);
    const chosenDocNames = useRef<Map<File, { name: string; useOriginal: boolean; documentType: string }>>(new Map());
    const [docClientVisible, setDocClientVisible] = useState(false);
    const [docFolder, setDocFolder] = useState(matter.name || matter.matter_number);
    // Folders are named for the matter title; the tree matcher below
    // still recognises legacy number-based folders so nothing ever hides.
    const _baseFolder = (matter.name || matter.matter_number).trim();
    // Direct child subfolders of the matter folder (not full paths)
    const docExistingFolders = [...new Set(
        documents
            .map((d: any) => { let f = d.folder; if (f === 'General' || f === 'GENERAL' || f === 'GENERAL CASE DOCUMENTS') f = _baseFolder; return f; })
            .filter((f: string) => f && f.startsWith(_baseFolder + '/'))
            .map((f: string) => f.slice(_baseFolder.length + 1).split('/')[0])
            .filter(Boolean)
    )] as string[];
    const docFileRef = useRef<HTMLInputElement>(null);

    // One request per file, so each gets its own live progress bar and a bad
    // file among several fails on its own rather than blocking the rest.
    const docUploadQueue = useUploadQueue({
        url: '/documents',
        buildFormData: (file) => {
            const fd = new FormData();
            // Third arg overrides the multipart filename: straight quotes in
            // the raw name trip hosting WAF rules (generic "Upload failed").
            fd.append('file', file, sanitizeUploadFilename(file.name));
            fd.append('matter_id', matter.id);
            const baseFolder = (matter.name || matter.matter_number).trim();
            const userFolder = docFolder.trim();

            // docFolder is always a subfolder name or the base folder itself
            // (the UI ensures this by only listing direct children + base)
            let rawFolder: string;
            if (!userFolder || userFolder === baseFolder) {
                rawFolder = baseFolder;
            } else if (userFolder.startsWith(baseFolder + '/')) {
                // User selected an existing full path from the list
                rawFolder = userFolder;
            } else {
                // User typed a new subfolder name → nest it inside the matter
                rawFolder = `${baseFolder}/${userFolder}`;
            }

            fd.append('folder', rawFolder);
            fd.append('is_client_visible', docClientVisible ? '1' : '0');
            const chosen = chosenDocNames.current.get(file);
            if (chosen?.useOriginal) {
                fd.append('use_original', '1');
            } else if (chosen?.name) {
                fd.append('name', chosen.name);
                fd.append('document_type', chosen.documentType);
            }
            return fd;
        },
        // This tab's document list is plain client state, so each file can be
        // appended to it the moment its own upload finishes -- no need to wait
        // for the whole batch or reload anything.
        onItemSuccess: (document) => {
            setDocuments((prev) => [document, ...prev]);
        },
    });

    const noteDirty = noteModalOpen && noteBody !== noteBaseline;
    const timeDirty = timeModalOpen && timeForm.description !== timeDescriptionBaseline;
    const taskDirty = taskModalOpen && JSON.stringify({ ...taskForm, status: editingTask?.status ?? 'todo' }) !== taskBaseline;
    const timerDraftDirty = timerExpanded && timerForm.description.trim() !== '';
    const timerNotesDirty = timerSession !== null && liveDescription !== (timerSession.description ?? '');
    useUnsavedChanges(noteDirty || timeDirty || taskDirty || timerDraftDirty || timerNotesDirty);

    const [viewerDoc, setViewerDoc] = useState<{ id: string; name: string; mime_type?: string } | null>(null);
    const [docDropActive, setDocDropActive] = useState(false);
    const [modalDropActive, setModalDropActive] = useState(false);

    const getTabFromLocation = () => {
        if (typeof window === 'undefined') return 'dashboard';
        return new URL(window.location.href).searchParams.get('tab') ?? 'dashboard';
    };

    const [tab, setTabState] = useState<string>(getTabFromLocation);

    // Deep link from dashboard widgets etc: ?tab=tasks&task=<id> scrolls
    // straight to the task row and flashes it so it can't be missed.
    const highlightTaskId = typeof window !== 'undefined'
        ? new URL(window.location.href).searchParams.get('task')
        : null;

    // Temporary flash: highlights the deep-linked task for a few seconds,
    // then fades so the list returns to normal.
    const [flashTaskId, setFlashTaskId] = useState<string | null>(highlightTaskId);

    useEffect(() => {
        if (tab !== 'tasks' || !highlightTaskId) return;
        setFlashTaskId(highlightTaskId);
        const scroll = setTimeout(() => {
            document.getElementById(`task-row-${highlightTaskId}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }, 120);
        const hide = setTimeout(() => setFlashTaskId(null), 3000);
        return () => { clearTimeout(scroll); clearTimeout(hide); };
    }, [tab, highlightTaskId]);

    useEffect(() => {
        const onPopState = () => setTabState(getTabFromLocation());
        window.addEventListener('popstate', onPopState);
        return () => window.removeEventListener('popstate', onPopState);
    }, []);

    const setTab = (next: string) => {
        setTabState(next);
        const url = new URL(window.location.href);
        url.searchParams.set('tab', next);
        window.history.pushState({}, '', url);
    };

    // ── Header badge actions ──
    // Every mutation below reuses an existing endpoint behind the page's
    // existing flags (canEditMatter / matterLocked mirror MatterPolicy::update
    // + ensureMutableBy exactly: open-state required unless firm admin).
    // Read-only badges only navigate or copy — never mutate.
    const [statusModalOpen, setStatusModalOpen] = useState(false);
    const [statusValue, setStatusValue] = useState<string>(matter.status);
    const [statusModalSaving, setStatusModalSaving] = useState(false);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [priorityOpen, setPriorityOpen] = useState(false);
    const [prioritySaving, setPrioritySaving] = useState(false);
    const [priorityError, setPriorityError] = useState<string | null>(null);
    const priorityRef = useRef<HTMLDivElement>(null);
    const [copiedNumber, setCopiedNumber] = useState(false);
    const copyTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
    // Status pill mirrors the header Close/Reopen buttons exactly: reopening
    // a closed file needs the admin bypass (!matterLocked), otherwise the
    // same matter-edit right as closing.
    const canChangeStatus = isClosed ? !matterLocked : canEditMatter;
    const currentPriority = (matter as any).priority ?? 'medium';

    // Dismiss the priority menu on outside click / Escape.
    useEffect(() => {
        if (!priorityOpen) return;
        const onPointerDown = (e: PointerEvent) => {
            if (priorityRef.current && !priorityRef.current.contains(e.target as Node)) {
                setPriorityOpen(false);
            }
        };
        const onKeyDown = (e: KeyboardEvent) => {
            if (e.key === 'Escape') setPriorityOpen(false);
        };
        document.addEventListener('pointerdown', onPointerDown);
        document.addEventListener('keydown', onKeyDown);
        return () => {
            document.removeEventListener('pointerdown', onPointerDown);
            document.removeEventListener('keydown', onKeyDown);
        };
    }, [priorityOpen]);

    useEffect(() => () => {
        if (copyTimerRef.current) clearTimeout(copyTimerRef.current);
    }, []);

    // Status modal: same pattern as Matters/Index (PUT /matters/{id}/status).
    function openStatusModal() {
        setStatusValue(matter.status);
        setStatusError(null);
        resetClosureFields();
        setStatusModalOpen(true);
    }

    function saveStatus() {
        if (!statusValue) return;
        const becomingClosed = (statusValue === 'closed' || statusValue === 'archived')
            && matter.status !== 'closed' && matter.status !== 'archived';
        setStatusModalSaving(true);
        setStatusError(null);
        router.put(`/matters/${matter.id}/status`, {
            status: statusValue,
            ...(becomingClosed ? {
                final_bill_settled: closeBill,
                documents_filed: closeDocs,
                retention_until: closeRetention,
            } : {}),
        }, {
            preserveScroll: true,
            onSuccess: () => setStatusModalOpen(false),
            onError: (errors) => setStatusError(Object.values(errors).flat().join(' ') || 'Could not save.'),
            onFinish: () => setStatusModalSaving(false),
        });
    }

    // Priority saves through the existing matter update endpoint
    // (PATCH /matters/{id} accepts `priority` per UpdateMatterRequest).
    // Priority-only body: assignment keys absent, so the assignment gate
    // stays untouched and no new write path is introduced.
    function savePriority(next: string) {
        if (next === currentPriority || prioritySaving) {
            setPriorityOpen(false);
            return;
        }
        setPrioritySaving(true);
        setPriorityError(null);
        router.patch(`/matters/${matter.id}`, { priority: next }, {
            preserveScroll: true,
            onSuccess: () => setPriorityOpen(false),
            onError: (errors) => setPriorityError(Object.values(errors).flat().join(' ') || 'Could not save priority.'),
            onFinish: () => setPrioritySaving(false),
        });
    }

    // Balances are computed aggregates — navigation only, never editable.
    // The Account tab exists only for financial viewers; everyone else who
    // can see the pills gets the standalone ledger page (same target as the
    // header Ledger button).
    function goToLedger() {
        if (viewFinancial) {
            setTab('account');
        } else {
            router.visit(`/ledger/matters/${matter.id}`);
        }
    }

    function copyMatterNumber() {
        const text = matter.matter_number;
        const done = () => {
            setCopiedNumber(true);
            if (copyTimerRef.current) clearTimeout(copyTimerRef.current);
            copyTimerRef.current = setTimeout(() => setCopiedNumber(false), 1500);
        };
        if (navigator.clipboard?.writeText) {
            navigator.clipboard.writeText(text).then(done).catch(done);
        } else {
            const ta = document.createElement('textarea');
            ta.value = text;
            document.body.appendChild(ta);
            ta.select();
            try { document.execCommand('copy'); } catch {}
            document.body.removeChild(ta);
            done();
        }
    }

    const sendJson = async (method: string, url: string, body?: Record<string, unknown>) => {
        const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
        const res = await fetch(url, {
            method,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                ...(token ? { 'X-CSRF-TOKEN': token } : {}),
            },
            ...(body ? { body: JSON.stringify(body) } : {}),
        });

        const payload = await res.json().catch(() => null);
        return { ok: res.ok, payload };
    };

    const postJson = (url: string, body: Record<string, unknown>) => sendJson('POST', url, body);
    const putJson = (url: string, body: Record<string, unknown>) => sendJson('PUT', url, body);
    const deleteJson = (url: string) => sendJson('DELETE', url);

    // Reads the first validation message out of a Laravel error payload.
    const firstError = (payload: any): string | null =>
        payload?.errors ? Object.values(payload.errors as Record<string, string[]>)?.[0]?.[0] ?? null : null;

    const openNoteModal = (note: any = null) => {
        // Guard against accidental event objects (onClick passthrough).
        if (note && typeof note.id !== 'string') note = null;
        setNoteError(null);
        setEditingNote(note);
        const body = note?.body ?? '';
        setNoteBody(body);
        setNoteBaseline(body);
        setNoteModalOpen(true);
    };

    // Mirrors MatterNoteController::canModify — author or firm admin only,
    // on top of the matter permission already held by canEditMatter.
    const canModifyNote = (note: any) =>
        canEditMatter && (note?.user_id === auth.user?.id || isFirmAdmin);

    const saveNote = async () => {
        setNoteSaving(true);
        setNoteError(null);
        try {
            const body = { body: noteBody, type: editingNote?.type ?? 'note' };
            const { ok, payload } = editingNote
                ? await putJson(`/matters/${matter.id}/notes/${editingNote.id}`, body)
                : await postJson(`/matters/${matter.id}/notes`, body);
            if (!ok) {
                const validationMsg = payload?.errors
                    ? Object.values(payload.errors as Record<string, string[]>)?.[0]?.[0]
                    : null;
                setNoteError(validationMsg || payload?.message || 'Unable to save the note.');
                return;
            }
            if (editingNote) {
                setNotes((prev) => prev.map((n) => (n.id === editingNote.id ? payload.note : n)));
            } else {
                setNotes((prev) => [payload.note, ...prev]);
            }
            setNoteModalOpen(false);
            setEditingNote(null);
        } catch {
            setNoteError('Unable to save the note.');
        } finally {
            setNoteSaving(false);
        }
    };

    const deleteNote = async (note: any) => {
        if (!window.confirm('Delete this note? This cannot be undone.')) return;

        const { ok, payload } = await deleteJson(`/matters/${matter.id}/notes/${note.id}`);
        if (!ok) {
            window.alert(payload?.message || 'Unable to delete the note.');
            return;
        }
        setNotes((prev) => prev.filter((n) => n.id !== note.id));
    };

    const openTimeModal = (entry: any = null) => {
        // Guard against accidental event objects (onClick passthrough):
        // a time entry always carries a string id.
        if (entry && typeof entry.id !== 'string') entry = null;
        setTimeError(null);
        setEditingTimeEntry(entry);
        const description = entry?.description ?? '';
        setTimeDescriptionBaseline(description);
        setTimeForm({
            date: entry?.date ? String(entry.date).slice(0, 10) : new Date().toISOString().slice(0, 10),
            duration_minutes: entry ? String(entry.duration_minutes ?? '') : '60',
            rate: entry && entry.rate !== null && entry.rate !== undefined ? String(entry.rate) : '',
            billable: entry ? Boolean(entry.billable) : true,
            description,
        });
        setTimeModalOpen(true);
    };

    const saveTime = async () => {
        setTimeSaving(true);
        setTimeError(null);
        try {
            const body = {
                date: timeForm.date,
                duration_minutes: Number(timeForm.duration_minutes),
                rate: timeForm.rate ? Number(timeForm.rate) : null,
                billable: Boolean(timeForm.billable),
                description: timeForm.description || null,
            };
            const { ok, payload } = editingTimeEntry
                ? await putJson(`/time/${editingTimeEntry.id}`, body)
                : await postJson(`/matters/${matter.id}/time-entries`, body);
            if (!ok) {
                const validationMsg = payload?.errors
                    ? Object.values(payload.errors as Record<string, string[]>)?.[0]?.[0]
                    : null;
                setTimeError(validationMsg || payload?.message || payload?.error || 'Unable to save time entry.');
                return;
            }
            if (editingTimeEntry) {
                const updated = payload.entry ?? { ...editingTimeEntry, ...body };
                setTimeEntries((prev) => prev.map((e: any) => (e.id === editingTimeEntry.id ? { ...e, ...updated } : e)));
            } else {
                setTimeEntries((prev) => [payload.time_entry, ...prev]);
            }
            setEditingTimeEntry(null);
            setTimeModalOpen(false);
        } catch {
            setTimeError('Unable to save time entry.');
        } finally {
            setTimeSaving(false);
        }
    };

    const deleteTimeEntry = async (entry: any) => {
        if (!window.confirm('Delete this time entry? This cannot be undone.')) return;

        const { ok, payload } = await deleteJson(`/time/${entry.id}`);
        if (!ok) {
            window.alert(payload?.message || payload?.error || 'Unable to delete time entry.');
            return;
        }
        setTimeEntries((prev) => prev.filter((e: any) => e.id !== entry.id));
    };

    const openExpenseModal = (expense: any = null) => {
        setExpenseError(null);
        setEditingExpense(expense);
        setExpenseForm({
            date: expense?.date ? String(expense.date).slice(0, 10) : new Date().toISOString().slice(0, 10),
            amount: expense ? String(expense.amount ?? '') : '',
            vat_amount: expense && Number(expense.vat_amount) ? String(expense.vat_amount) : '',
            vatable: expense ? Boolean(expense.vatable) : false,
            billable: expense ? Boolean(expense.billable) : true,
            vendor: expense?.vendor ?? '',
            category: expense?.category ?? '',
            description: expense?.description ?? '',
        });
        setExpenseModalOpen(true);
    };

    const saveExpense = async () => {
        setExpenseSaving(true);
        setExpenseError(null);
        try {
            const body = {
                date: expenseForm.date,
                amount: Number(expenseForm.amount),
                vat_amount: expenseForm.vat_amount === '' ? 0 : Number(expenseForm.vat_amount),
                vatable: Boolean(expenseForm.vatable),
                billable: Boolean(expenseForm.billable),
                vendor: expenseForm.vendor || null,
                category: expenseForm.category || null,
                description: expenseForm.description,
            };

            const { ok, payload } = editingExpense
                ? await putJson(`/matters/${matter.id}/expenses/${editingExpense.id}`, body)
                : await postJson(`/matters/${matter.id}/expenses`, body);

            if (!ok) {
                setExpenseError(firstError(payload) || payload?.message || 'Unable to save disbursement.');
                return;
            }

            setExpenses((prev) =>
                editingExpense
                    ? prev.map((e: any) => (e.id === editingExpense.id ? payload.expense : e))
                    : [payload.expense, ...prev],
            );
            setExpenseModalOpen(false);
            setEditingExpense(null);
        } catch {
            setExpenseError('Unable to save disbursement.');
        } finally {
            setExpenseSaving(false);
        }
    };

    const deleteExpense = async (expense: any) => {
        if (!window.confirm('Delete this disbursement? This cannot be undone.')) return;

        const { ok, payload } = await deleteJson(`/matters/${matter.id}/expenses/${expense.id}`);
        if (!ok) {
            window.alert(payload?.message || 'Unable to delete disbursement.');
            return;
        }
        setExpenses((prev) => prev.filter((e: any) => e.id !== expense.id));
    };

    const openTaskModal = () => {
        const next = { title: '', description: '', due_date: '', priority: 'medium', assignee_id: '' };
        setEditingTask(null);
        setTaskError(null);
        setTaskForm(next);
        setTaskBaseline(JSON.stringify({ ...next, status: 'todo' }));
        setTaskModalOpen(true);
    };

    const openEditTask = (task: any) => {
        const next = {
            title: task.title,
            description: task.description ?? '',
            // Deadlines carry a time (default 16:00); the date input only
            // accepts YYYY-MM-DD, so strip it to the day or the field is blank.
            due_date: splitDateTime(task.due_date)[0],
            priority: task.priority,
            assignee_id: task.assignee_id ?? '',
        };
        setEditingTask(task);
        setTaskError(null);
        setTaskForm(next);
        setTaskBaseline(JSON.stringify({ ...next, status: task.status ?? 'todo' }));
        setTaskModalOpen(true);
    };

    const deleteTask = async (task: any) => {
        if (!confirm(`Delete task "${task.title}"?`)) return;
        try {
            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch(`/tasks/${task.id}`, {
                method: 'DELETE',
                headers: { Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
            });
            if (res.ok) {
                setTasks((prev) => prev.filter((t: any) => t.id !== task.id));
            }
        } catch {}
    };

    const deleteDocument = async (doc: any) => {
        if (!window.confirm(`Remove document "${doc.name}" from this matter? It will be kept on record and can be restored by a firm admin.`)) return;
        try {
            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch(`/documents/${doc.id}`, {
                method: 'DELETE',
                headers: { Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
            });
            if (res.ok) {
                setDocuments((prev) => prev.filter((d: any) => d.id !== doc.id));
                if (isFirmAdmin) {
                    setRemovedDocuments((prev) => [doc, ...prev.filter((d: any) => d.id !== doc.id)]);
                }
            } else {
                const payload = await res.json().catch(() => null);
                window.alert(payload?.message || 'Unable to remove document.');
            }
        } catch {
            window.alert('Unable to remove document.');
        }
    };

    const restoreDocument = async (doc: any) => {
        try {
            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch(`/documents/${doc.id}/restore`, {
                method: 'POST',
                headers: { Accept: 'application/json', ...(token ? { 'X-CSRF-TOKEN': token } : {}) },
            });
            if (res.ok) {
                setRemovedDocuments((prev) => prev.filter((d: any) => d.id !== doc.id));
                setDocuments((prev) => [doc, ...prev.filter((d: any) => d.id !== doc.id)]);
            } else {
                const payload = await res.json().catch(() => null);
                window.alert(payload?.message || 'Unable to restore document.');
            }
        } catch {
            window.alert('Unable to restore document.');
        }
    };

    const saveTask = async () => {
        setTaskSaving(true);
        setTaskError(null);
        try {
            const isEdit = !!editingTask;
            const url = isEdit ? `/tasks/${editingTask.id}` : '/tasks';
            const method = isEdit ? 'PUT' : 'POST';

            const body: Record<string, unknown> = {
                title: taskForm.title,
                priority: taskForm.priority,
            };
            if (!isEdit) {
                body.matter_id = matter.id;
                body.status = 'todo';
            } else if (editingTask) {
                body.status = editingTask.status;
            }
            if (taskForm.description) body.description = taskForm.description;
            if (taskForm.due_date) {
                // The input is date-only but the stored value has a time:
                // keep the original instant when the day is unchanged, and
                // carry its time-of-day onto a new day otherwise.
                const originalDue = isEdit ? editingTask?.due_date ?? null : null;
                const originalTime = splitDateTime(originalDue)[1];
                body.due_date = originalDue && splitDateTime(originalDue)[0] === taskForm.due_date
                    ? originalDue
                    : (originalTime ? `${taskForm.due_date} ${originalTime}` : taskForm.due_date);
            }
            if (taskForm.assignee_id) body.assignee_id = taskForm.assignee_id;

            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch(url, {
                method,
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify(body),
            });

            const payload = await res.json().catch(() => null);
            if (!res.ok) {
                const msg = payload?.errors
                    ? Object.values(payload.errors as Record<string, string[]>)?.[0]?.[0]
                    : null;
                setTaskError(msg || payload?.message || 'Unable to save task.');
                return;
            }

            if (isEdit) {
                setTasks((prev) => prev.map((t: any) => t.id === editingTask.id ? payload.task : t));
            } else {
                setTasks((prev) => [payload.task, ...prev]);
            }
            setTaskModalOpen(false);
        } catch {
            setTaskError('Unable to save task.');
        } finally {
            setTaskSaving(false);
        }
    };

    const cycleTaskStatus = async (task: any) => {
        const cycle: Record<string, string> = { todo: 'in_progress', in_progress: 'review', review: 'done', done: 'todo' };
        const next = task._overrideStatus ?? cycle[task.status] ?? 'todo';
        try {
            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch(`/tasks/${task.id}`, {
                method: 'PUT',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify({ status: next }),
            });
            if (res.ok) {
                const data = await res.json();
                setTasks((prev) => prev.map((t) => t.id === task.id ? data.task : t));
            }
        } catch {}
    };

    const openFeeReminder = () => {
        setFeeReminderError(null);
        setFeeReminderDate(defaultFeeReminderDate());
        setFeeReminderOpen(true);
    };

    const saveFeeReminder = async () => {
        if (!feeReminderDate) {
            setFeeReminderError('Pick a reminder date.');
            return;
        }
        setFeeReminderSaving(true);
        setFeeReminderError(null);
        try {
            const billingInvoices = (matter.invoices ?? []).filter((i: any) => i.status !== 'cancelled');
            const outstanding = billingInvoices.reduce(
                (s: number, i: any) => s + Math.max(0, Number(i.total || 0) - Number(i.amount_paid || 0)),
                0,
            );
            const body: Record<string, unknown> = {
                title: `Chase outstanding fees — ${matter.matter_number || matter.name}`,
                description: outstanding > 0
                    ? `Fee reminder for ${matter.name}: ${formatCurrency(outstanding)} outstanding across ${billingInvoices.length} invoice(s). Client has been invoiced — chase payment.`
                    : `Fee reminder for ${matter.name}: check fees are settled.`,
                matter_id: matter.id,
                status: 'todo',
                priority: 'medium',
                due_date: feeReminderDate,
            };
            const assignee = (matter as any).responsible_user_id ?? (matter.responsible_user as any)?.id;
            if (assignee) body.assignee_id = assignee;
            const token = (document.querySelector('meta[name="csrf-token"]') as HTMLMetaElement | null)?.content;
            const res = await fetch('/tasks', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    ...(token ? { 'X-CSRF-TOKEN': token } : {}),
                },
                body: JSON.stringify(body),
            });
            const payload = await res.json().catch(() => null);
            if (!res.ok) {
                const msg = payload?.errors
                    ? Object.values(payload.errors as Record<string, string[]>)?.[0]?.[0]
                    : null;
                setFeeReminderError(msg || payload?.message || 'Unable to set fee reminder.');
                return;
            }
            if (payload?.task) {
                setTasks((prev) => [payload.task, ...prev]);
            }
            setFeeReminderOpen(false);
        } catch {
            setFeeReminderError('Unable to set fee reminder.');
        } finally {
            setFeeReminderSaving(false);
        }
    };

    const openDocModal = (folder?: string) => {
        docUploadQueue.clearAll();
        setPendingDocs([]);
        setDocClientVisible(false);
        setDocFolder(folder ?? matter.name ?? matter.matter_number ?? 'General');
        if (docFileRef.current) docFileRef.current.value = '';
        setDocModalOpen(true);
    };

    const handleDocFilesChosen = (fileList: FileList | null) => {
        if (!fileList || fileList.length === 0) return;
        setPendingDocs((prev) => [...prev, ...namedUploadsFromFiles(fileList, matter.matter_number)]);
        // Otherwise choosing the exact same file(s) again fires no change
        // event, since the input's value has not actually changed.
        if (docFileRef.current) docFileRef.current.value = '';
    };

    const uploadNamedDocuments = () => {
        if (pendingDocs.length === 0) return;
        pendingDocs.forEach((item) => {
            chosenDocNames.current.set(item.file, {
                name: item.name,
                useOriginal: item.useOriginal,
                documentType: item.documentType,
            });
        });
        docUploadQueue.enqueue(pendingDocs.map((item) => item.file));
        setPendingDocs([]);
    };

    const statusVariant: Record<string, 'default' | 'success' | 'warning' | 'destructive' | 'secondary'> = {
        open:                'success',
        in_progress:         'warning',
        in_review:           'warning',
        actively_progressing:'warning',
        reviewing:           'warning',
        being_worked:        'warning',
        pending_court_date:  'warning',
        awaiting_client:     'warning',
        awaiting_opponent:   'secondary',
        awaiting_response:            'warning',
        awaiting_third_party:         'warning',
        awaiting_respondent_solicitors: 'warning',
        awaiting_claimant_solicitors: 'warning',
        on_hold:             'secondary',
        closed:              'default',
        archived:            'secondary',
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

    const statusAccent: Record<string, string> = {
        open:                'bg-emerald-500',
        in_progress:         'bg-sky-500',
        in_review:           'bg-amber-500',
        actively_progressing:'bg-sky-500',
        reviewing:           'bg-amber-500',
        being_worked:        'bg-sky-500',
        pending_court_date:  'bg-amber-500',
        awaiting_client:     'bg-violet-500',
        awaiting_opponent:   'bg-violet-500',
        awaiting_response:            'bg-violet-500',
        awaiting_third_party:         'bg-violet-500',
        awaiting_respondent_solicitors: 'bg-violet-500',
        awaiting_claimant_solicitors: 'bg-violet-500',
        on_hold:             'bg-zinc-400',
        closed:              'bg-zinc-500',
        archived:            'bg-zinc-400',
    };

    const feeSummary = (() => {
        const cf = (matter as any).custom_fields ?? {};
        switch (matter.fee_arrangement) {
            case 'hourly_rate':   return cf.hourly_rate ? `£${cf.hourly_rate}/hr` : null;
            case 'fixed_fee':     return cf.fixed_fee_amount ? `£${cf.fixed_fee_amount}` : null;
            case 'contingency':   return cf.contingency_percentage ? `${cf.contingency_percentage}%` : null;
            case 'retainer':      return cf.retainer_amount ? `£${cf.retainer_amount}` : null;
            default:              return null;
        }
    })();

    const daysUntil = daysUntilDate(matter.next_deadline);
    // Same-day deadline whose time has already passed counts as missed.
    // Date-only deadlines stay "today" all day.
    const deadlinePassed = daysUntil === 0 && isOverdueDate(matter.next_deadline);

    // Cancelled invoices never carry money; written-off still count as invoiced but not outstanding.
    const activeInvoices = (matter.invoices ?? []).filter((i: any) => i.status !== 'cancelled');
    const totalInvoiced  = activeInvoices.reduce((s: number, i: any) => s + Number(i.total || 0), 0);
    const totalPaid      = activeInvoices.reduce((s: number, i: any) => s + Number(i.amount_paid || 0), 0);
    const totalOutstanding = activeInvoices
        .filter((i: any) => !['paid', 'written_off'].includes(i.status))
        .reduce((s: number, i: any) => s + Math.max(0, Number(i.total || 0) - Number(i.amount_paid || 0)), 0);
    const trustBalance   = (matter as any).trust_balance || 0;

    const PRIORITY_COLOURS: Record<string, string> = {
        high:   'bg-destructive/10 text-destructive border-destructive/20',
        medium: 'bg-warning/10 text-warning border-warning/20',
        low:    'bg-muted text-muted-foreground border-border',
    };

    const ACTIVITY_LABELS: Record<string, string> = {
        advising: 'Advising', drafting: 'Drafting', research: 'Research',
        court_attendance: 'Court Attendance', travel: 'Travel', telephone: 'Telephone',
        correspondence: 'Correspondence', meeting: 'Meeting', other: 'Other',
    };

    return (
        <AppLayout title={matter.name}>
            <Head title={matter.name} />

            {/* Navigation — Enterprise */}
            <div className="mb-5 flex items-center justify-between gap-3">
                <Button asChild variant="ghost" size="sm" className="text-muted-foreground hover:text-foreground -ml-2 rounded-xl">
                    <Link href="/matters" className="inline-flex items-center gap-1.5">
                        <ArrowLeft className="h-4 w-4" />
                        Matters
                        <ChevronRight className="h-3 w-3 text-muted-foreground/50" />
                        <span className="font-medium text-foreground truncate max-w-[180px]">{matter.matter_number}</span>
                    </Link>
                </Button>
                <div className="flex items-center gap-2">
                    {canLogTime && (
                        <Button size="sm" variant="outline" type="button" onClick={() => openTimeModal()}>
                            <Timer className="h-4 w-4 mr-1" />
                            Log Time
                        </Button>
                    )}
                    {canRaiseDraft && (
                        <Button size="sm" variant="outline" type="button" onClick={() => {
                            if (confirm('Prepare a draft invoice from the unbilled time and disbursements on this matter? Nothing is numbered or emailed.')) {
                                router.post(`/matters/${matter.id}/invoices/draft`);
                            }
                        }}>
                            <Receipt className="h-4 w-4 mr-1" />
                            Create invoice
                        </Button>
                    )}
                    {ledgerBalances && (
                        <Button asChild size="sm" variant="outline">
                            <Link href={`/ledger/matters/${matter.id}`}>
                                <BookOpenText className="h-4 w-4 mr-1" />
                                Ledger
                            </Link>
                        </Button>
                    )}
                    <Button size="sm" variant="outline" type="button" onClick={() => setContactsDialogOpen(true)}>
                        <Users className="h-4 w-4 mr-1" />
                        Contact{matter.contacts && matter.contacts.length !== 1 ? 's' : ''}
                    </Button>
                    {canEditMatter && (
                    <Button asChild size="sm">
                        <Link href={`/matters/${matter.id}/edit`}>
                            <Edit className="h-4 w-4 mr-1" />
                            Edit Matter
                        </Link>
                    </Button>
                    )}
                    <MatterFileMenu
                        matterId={matter.id}
                        matterNumber={matter.matter_number}
                        isClosed={isClosed}
                        canEdit={canEditMatter}
                        canSupervise={canSupervise}
                        isFirmAdmin={isFirmAdmin}
                        userId={auth.user?.id}
                        handovers={handovers}
                        reviews={fileReviews}
                        closureDefaults={checklistDefaults}
                        onCloseFile={() => { resetClosureFields(); setStatusDialog('close'); }}
                        onReopen={() => setStatusDialog('reopen')}
                        bindOpenHandover={(open) => { openHandoverRef.current = open; }}
                    />
                </div>
            </div>

            {matterLocked && (
                <div className="mb-5 flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-800">
                    <Lock className="h-4 w-4 shrink-0" />
                    <span>This matter is <strong>closed — read-only</strong>. Only a firm admin can make changes.</span>
                </div>
            )}
            <div className="mb-5">
                <NextStepPicker
                    matterId={matter.id}
                    nextStep={matter.next_step}
                    nextStepDue={matter.next_step_due}
                    canEdit={canEditMatter}
                />
            </div>
            <UnreadHandoverBanner handovers={handovers} userId={auth.user?.id} onOpen={() => openHandoverRef.current?.()} />
            {closure && (
                <p className="mb-4 text-sm text-muted-foreground">
                    Closed by {closure.closed_by?.full_name ?? 'a colleague'} on {formatDmy(closure.closed_at)}. Keep until {formatDmy(closure.retention_until)}.
                </p>
            )}

            {/* Close / Reopen confirmation */}
            <Dialog open={statusDialog !== null} onOpenChange={(open) => { if (!open) setStatusDialog(null); }}>
                <DialogContent className={statusDialog === 'close' ? 'max-w-lg' : 'max-w-sm'}>
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            {statusDialog === 'reopen' ? (
                                <><RotateCcw className="h-5 w-5 text-primary" />Reopen this matter?</>
                            ) : (
                                <><CircleCheck className="h-5 w-5 text-emerald-600" />Close this matter?</>
                            )}
                        </DialogTitle>
                        <DialogDescription>
                            {statusDialog === 'reopen'
                                ? 'The matter returns to the Opened tab and back into the Open counts.'
                                : 'Tick the checklist. Client money must already be nil. Time entries, documents, invoices and history are kept.'}
                        </DialogDescription>
                    </DialogHeader>
                    {statusDialog === 'close' && (
                        <ClosureChecklistFields
                            bill={closeBill}
                            docs={closeDocs}
                            retention={closeRetention}
                            clientMoneyNil={checklistDefaults.client_money_nil}
                            clientMoneyBalance={checklistDefaults.client_money_balance}
                            retentionYears={checklistDefaults.retention_years}
                            onBill={setCloseBill}
                            onDocs={setCloseDocs}
                            onRetention={setCloseRetention}
                        />
                    )}
                    {statusDialog === 'close' && (
                        <div className="space-y-2 rounded-lg border border-border/60 bg-muted/20 p-3">
                            <p className="text-sm font-medium text-foreground">Closing letter</p>
                            <p className="text-xs text-muted-foreground">
                                Optional. Prepare a draft, preview or download it, send it, or skip it and close the matter.
                            </p>
                            {!closingLetter && canEditMatter && (
                                <Button size="sm" variant="outline" type="button" onClick={() => router.post(`/matters/${matter.id}/closing-letter`, {}, { preserveScroll: true, preserveState: true })}>
                                    Prepare draft closing letter
                                </Button>
                            )}
                            {closingLetter && (
                                <div className="flex flex-wrap gap-2">
                                    <Button size="sm" variant="outline" type="button" asChild>
                                        <a href={`/matters/${matter.id}/letters/${closingLetter.id}/download`}>Download</a>
                                    </Button>
                                    <Button size="sm" variant="outline" type="button" onClick={() => {
                                        fetch(`/matters/${matter.id}/letters/${closingLetter.id}/preview`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                                            .then(async (res) => {
                                                const body = res.ok ? await res.json() : null;
                                                window.alert(body?.text || 'The closing letter could not be opened.');
                                            })
                                            .catch(() => window.alert('The closing letter could not be opened.'));
                                    }}>
                                        Preview
                                    </Button>
                                    {closingLetter.status === 'draft' && closingLetter.can_act && closingLetter.client_email && (
                                        <Button size="sm" type="button" onClick={() => router.post(`/matters/${matter.id}/letters/${closingLetter.id}/send`, { confirmed: true }, { preserveScroll: true })}>
                                            Send
                                        </Button>
                                    )}
                                    {closingLetter.status === 'draft' && closingLetter.can_act && (
                                        <Button size="sm" variant="outline" type="button" onClick={() => {
                                            if (window.confirm('Discard this closing letter draft?')) {
                                                router.delete(`/matters/${matter.id}/letters/${closingLetter.id}`, { preserveScroll: true, preserveState: true });
                                            }
                                        }}>
                                            Discard draft
                                        </Button>
                                    )}
                                    {closingLetter.status !== 'draft' && (
                                        <p className="text-xs text-muted-foreground">Closing letter {closingLetter.status_label}.</p>
                                    )}
                                </div>
                            )}
                        </div>
                    )}
                    {statusDialog === 'close' && (openTasksCount > 0 || totalOutstanding > 0) && (
                        <div className="space-y-2 rounded-lg border border-amber-200 bg-amber-50 p-3">
                            {openTasksCount > 0 && (
                                <p className="flex items-start gap-2 text-xs font-medium text-amber-800">
                                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    {openTasksCount} open task{openTasksCount === 1 ? '' : 's'} will remain on a closed matter.
                                </p>
                            )}
                            {totalOutstanding > 0 && (
                                <p className="flex items-start gap-2 text-xs font-medium text-amber-800">
                                    <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                    {formatCurrency(totalOutstanding)} still outstanding on this matter.
                                </p>
                            )}
                        </div>
                    )}
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setStatusDialog(null)} disabled={statusSaving}>
                            Cancel
                        </Button>
                        {statusDialog === 'reopen' ? (
                            <Button onClick={() => submitStatusChange('open')} disabled={statusSaving}>
                                {statusSaving ? 'Reopening…' : 'Reopen Matter'}
                            </Button>
                        ) : (
                            <Button
                                onClick={() => submitStatusChange('closed')}
                                disabled={statusSaving || !closeBill || !closeDocs || !checklistDefaults.client_money_nil}
                                className="bg-emerald-600 hover:bg-emerald-700"
                            >
                                {statusSaving ? 'Closing…' : 'Close Matter'}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* Status editor — same pattern as Matters/Index (PUT /matters/{id}/status).
                Opened from the header status pill; the backend authorize +
                ensureMutableBy locks still apply on top of canChangeStatus. */}
            <Dialog open={statusModalOpen} onOpenChange={(open) => { if (!open) setStatusModalOpen(false); }}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle>Status</DialogTitle>
                        <DialogDescription>
                            {matter.matter_number} — {matter.name}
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
                        {(statusValue === 'closed' || statusValue === 'archived') && matter.status !== 'closed' && matter.status !== 'archived' && (
                            <ClosureChecklistFields
                                bill={closeBill}
                                docs={closeDocs}
                                retention={closeRetention}
                                clientMoneyNil={checklistDefaults.client_money_nil}
                                clientMoneyBalance={checklistDefaults.client_money_balance}
                                retentionYears={checklistDefaults.retention_years}
                                onBill={setCloseBill}
                                onDocs={setCloseDocs}
                                onRetention={setCloseRetention}
                            />
                        )}
                        {(statusValue === 'closed' || statusValue === 'archived') && (matter.status === 'closed' || matter.status === 'archived') && (
                            <p className="text-xs text-amber-700">Closing makes the file read-only for lawyers. Only a firm admin can reopen it.</p>
                        )}
                        {statusError && <p className="text-xs text-destructive">{statusError}</p>}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setStatusModalOpen(false)} disabled={statusModalSaving}>
                            Cancel
                        </Button>
                        <Button
                            disabled={!statusValue || statusModalSaving || ((statusValue === 'closed' || statusValue === 'archived') && matter.status !== 'closed' && matter.status !== 'archived' && (!closeBill || !closeDocs || !checklistDefaults.client_money_nil))}
                            onClick={saveStatus}
                        >
                            {statusModalSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {sinceLastLook && sinceLastLook.count > 0 && (
                <details className="mb-4 rounded-[12px] border border-border/60 bg-card">
                    <summary className="cursor-pointer select-none px-4 py-2.5 text-sm font-medium text-foreground">
                        {sinceLastLook.count === 1
                            ? `1 change since you last looked on ${sinceLastLook.looked_on}`
                            : `${sinceLastLook.count} changes since you last looked on ${sinceLastLook.looked_on}`}
                    </summary>
                    <ul className="space-y-1 border-t border-border/60 px-4 py-2">
                        {sinceLastLook.items.map((item, index) => (
                            <li key={`${item.label}-${index}`} className="text-sm text-muted-foreground">{item.label}</li>
                        ))}
                    </ul>
                </details>
            )}

            {/* Matter Header — slim, clean professional (adjustable: rounded 12px, average-shade accent, compact) */}
            <Card className="rounded-[12px] border border-border/60 bg-card shadow-sm overflow-hidden mb-3 hover:shadow-md transition-shadow">
                <div className={cn('h-[3px] w-full', statusAccent[matter.status] ?? 'bg-[#007A78]')} />
                <CardContent className="p-4">
                    {/* Top row: badges — every pill is actionable (buttons keep
                        the exact badge styling; hover/focus is the only
                        affordance). Mutations reuse existing endpoints behind
                        the existing canEditMatter/matterLocked flags. */}
                    <div className="flex flex-wrap items-center gap-1.5">
                        {canChangeStatus ? (
                            <button
                                type="button"
                                onClick={openStatusModal}
                                title="Change status"
                                aria-label={`Change status (currently ${MATTER_STATUS_LABELS[matter.status] ?? matter.status.replace(/_/g, ' ')})`}
                                className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-bold uppercase tracking-wider leading-none shadow-sm cursor-pointer transition-all hover:shadow-md hover:brightness-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40', statusBadgeStyles[matter.status] ?? 'bg-muted text-muted-foreground border-border')}
                            >
                                <span className="h-1.5 w-1.5 rounded-full bg-current shrink-0" aria-hidden />
                                {MATTER_STATUS_LABELS[matter.status] ?? matter.status.replace(/_/g, ' ')}
                            </button>
                        ) : (
                            <span className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-bold uppercase tracking-wider leading-none shadow-sm', statusBadgeStyles[matter.status] ?? 'bg-muted text-muted-foreground border-border')}>
                                <span className="h-1.5 w-1.5 rounded-full bg-current shrink-0" aria-hidden />
                                {MATTER_STATUS_LABELS[matter.status] ?? matter.status.replace(/_/g, ' ')}
                            </span>
                        )}
                        {canEditMatter ? (
                            <div className="relative inline-flex" ref={priorityRef}>
                                <button
                                    type="button"
                                    onClick={() => { setPriorityError(null); setPriorityOpen((v) => !v); }}
                                    title="Change priority"
                                    aria-haspopup="listbox"
                                    aria-expanded={priorityOpen}
                                    aria-label={`Change priority (currently ${MATTER_PRIORITY_LABELS[currentPriority]})`}
                                    className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-semibold leading-none shadow-sm cursor-pointer transition-all hover:shadow-md hover:brightness-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40', MATTER_PRIORITY_STYLES[currentPriority])}
                                >
                                    <Flag className="h-3 w-3 shrink-0" />
                                    {prioritySaving ? 'Saving…' : MATTER_PRIORITY_LABELS[currentPriority]}
                                </button>
                                {priorityOpen && (
                                    <div role="listbox" aria-label="Matter priority" className="absolute left-0 top-full z-50 mt-1 min-w-[140px] rounded-lg border bg-popover p-1 shadow-md">
                                        {(['low', 'medium', 'high'] as const).map((p) => (
                                            <button
                                                key={p}
                                                type="button"
                                                role="option"
                                                aria-selected={p === currentPriority}
                                                disabled={prioritySaving}
                                                onClick={() => savePriority(p)}
                                                className={cn(
                                                    'flex w-full items-center justify-between gap-2 rounded-md px-2.5 py-1.5 text-xs font-medium transition-colors hover:bg-muted focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40 disabled:opacity-50',
                                                    p === currentPriority ? 'text-foreground' : 'text-muted-foreground',
                                                )}
                                            >
                                                <span className="inline-flex items-center gap-1.5">
                                                    <Flag className="h-3 w-3 shrink-0" />
                                                    {MATTER_PRIORITY_LABELS[p]}
                                                </span>
                                                {p === currentPriority && <Check className="h-3 w-3 shrink-0" />}
                                            </button>
                                        ))}
                                        {priorityError && <p className="px-2.5 py-1 text-xs text-destructive">{priorityError}</p>}
                                    </div>
                                )}
                            </div>
                        ) : (
                            <span className={cn('inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-xs font-semibold leading-none shadow-sm', MATTER_PRIORITY_STYLES[currentPriority])}>
                                <Flag className="h-3 w-3 shrink-0" />
                                {MATTER_PRIORITY_LABELS[currentPriority]}
                            </span>
                        )}
                        <button
                            type="button"
                            onClick={copyMatterNumber}
                            title="Click to copy matter number"
                            aria-label={`Copy matter number ${matter.matter_number}`}
                            className="inline-flex items-center gap-1.5 rounded-full border border-border bg-muted/50 px-2.5 py-1 font-mono text-xs font-semibold tabular-nums tracking-wide text-foreground cursor-pointer transition-all hover:bg-muted hover:shadow-md focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40"
                        >
                            {copiedNumber ? <Check className="h-3 w-3 shrink-0 text-emerald-600" /> : <Copy className="h-3 w-3 shrink-0 opacity-50" />}
                            {copiedNumber ? 'Copied' : matter.matter_number}
                        </button>
                        {daysUntil !== null && daysUntil <= 14 && (
                            <button
                                type="button"
                                onClick={() => setTab('tasks')}
                                title="View tasks"
                                aria-label="View tasks"
                                className={cn('inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-semibold leading-none shadow-sm cursor-pointer transition-all hover:shadow-md hover:brightness-[0.98] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary/40', daysUntil < 0 || deadlinePassed ? 'bg-[#ff5757]/10 text-[#ff5757] border-[#ff5757]/20' : daysUntil === 0 ? 'bg-amber-50 text-amber-800 border-amber-200' : 'bg-amber-50 text-amber-700 border-amber-200')}
                            >
                                <AlertTriangle className="h-3 w-3 shrink-0" />
                                {daysUntil < 0 ? `Overdue ${Math.abs(daysUntil)}d` : deadlinePassed ? 'Overdue' : daysUntil === 0 ? 'Due today' : `Due in ${daysUntil}d`}
                            </button>
                        )}
                    </div>

                    {/* Title + fee */}
                    <div className="mt-3 flex flex-col gap-2 lg:flex-row lg:items-start lg:justify-between">
                        <div className="flex-1 min-w-0">
                            <h1 className="text-lg font-bold tracking-tight leading-tight text-foreground">
                                {matter.name}
                            </h1>
                            {matter.description ? (
                                <p className="mt-1 max-w-2xl text-sm leading-relaxed text-muted-foreground line-clamp-2">
                                    {matter.description}
                                </p>
                            ) : (
                                <p className="mt-1 text-xs text-muted-foreground/50 italic">No description</p>
                            )}
                        </div>
                        {viewFinancial && matter.fee_arrangement && (
                            <div className="shrink-0 flex items-center gap-1.5 rounded-full border border-border/60 bg-muted/30 px-2.5 py-1.5 self-start">
                                <span className="flex h-5 w-5 items-center justify-center rounded-full bg-[#007A78] text-white"><PoundSterling className="h-3 w-3" /></span>
                                <span className="text-xs font-semibold text-foreground capitalize">{matter.fee_arrangement.replace(/_/g, ' ')}</span>
                                {feeSummary && <span className="text-xs font-medium text-muted-foreground">· {feeSummary}</span>}
                            </div>
                        )}
                    </div>

                    {/* Court + Hearing + Deadline — slim inline pills */}
                    {(daysUntil !== null && daysUntil <= 7) || (matter as any).hearing_date || matter.court || matter.court_reference ? (
                        <div className="mt-3 flex flex-wrap items-center gap-2">
                            {(matter.court || matter.court_reference) && (
                                <div className="flex items-center gap-2 rounded-full border border-border/60 bg-muted/20 px-3 py-1 text-xs">
                                    <span className="flex h-5 w-5 items-center justify-center rounded-full bg-[#007A78]/10 shrink-0"><Landmark className="h-3 w-3 text-[#007A78]" /></span>
                                    <span className="font-medium text-foreground">{matter.court || '—'}</span>
                                    {matter.court_reference && <span className="text-muted-foreground font-mono text-xs">Ref: {matter.court_reference}</span>}
                                </div>
                            )}
                            {(matter as any).hearing_date && canEditDates && (() => {
                                const range = formatHearingRange((matter as any).hearing_date, (matter as any).hearing_end);
                                return (
                                <button
                                    type="button"
                                    onClick={openHearingDialog}
                                    title={range.multiDay ? range.full : 'Edit hearing date and time'}
                                    className="flex items-center gap-2 rounded-full border border-sky-200 bg-sky-50 px-2.5 py-1 transition-colors hover:bg-sky-100"
                                >
                                    <Gavel className="h-3 w-3 text-sky-700 shrink-0" />
                                    <span className="text-xs font-medium tabular-nums text-sky-800">
                                        Hearing {range.multiDay
                                            ? `${range.compact} · ${range.courtDays} court day${range.courtDays === 1 ? '' : 's'}`
                                            : <>{formatDate((matter as any).hearing_date)}{splitDateTime((matter as any).hearing_date)[1] && ` · ${splitDateTime((matter as any).hearing_date)[1]}`}</>}
                                    </span>
                                </button>
                                );
                            })()}
                            {daysUntil !== null && daysUntil <= 7 && (
                                <div className="flex items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-2.5 py-1">
                                    <CalendarClock className="h-3 w-3 text-amber-600 shrink-0" />
                                    <span className="text-xs font-medium tabular-nums text-amber-800">
                                        Deadline {formatDate(matter.next_deadline)}
                                        {splitDateTime(matter.next_deadline)[1] && ` · ${splitDateTime(matter.next_deadline)[1]}`}
                                    </span>
                                    {daysUntil !== null && <span className="text-xs text-amber-700">{daysUntil < 0 ? `· overdue ${Math.abs(daysUntil)}d` : deadlinePassed ? '· overdue' : daysUntil === 0 ? '· today' : `· in ${daysUntil}d`}</span>}
                                </div>
                            )}
                        </div>
                    ) : null}
                </CardContent>
            </Card>

            <div className="mb-3 overflow-hidden rounded-xl border border-border/60 border-l-4 border-l-[#007A78] bg-white divide-y divide-stone-100">
                {clientUpdate && (
                    <ClientUpdateLine
                        matterId={matter.id}
                        update={clientUpdate}
                        canLog={canEditMatter}
                        embedded
                    />
                )}
                <MatterConflicts
                    matterId={matter.id}
                    checks={conflictChecks}
                    parties={otherParties}
                    canClear={canClearConflicts}
                    canEdit={canEditMatter && !isClosed}
                    embedded
                />
                {sraStageGuidance && (
                    <SraAuditReadyMatterPanel
                        guidance={sraStageGuidance}
                        readiness={sraReadiness}
                        closureReadiness={!isClosed ? closureReadiness : undefined}
                        canRecordAml={Boolean(canEditMatter && sraReadiness && !sraReadiness.aml_recorded)}
                        canPrepareClosingLetter={canEditMatter}
                        matterId={matter.id}
                        embedded
                    />
                )}
                {clientAml && (
                    <a href={clientAml.href} className="flex items-center justify-between gap-3 px-4 py-2.5 text-sm hover:bg-muted/20">
                        <span className="font-medium text-foreground">ID & AML</span>
                        <span className={`rounded-full border px-2 py-0.5 text-xs font-semibold ${
                            clientAml.effective_status === 'verified' && clientAml.expiring_soon
                                ? 'border-amber-200 bg-amber-50 text-amber-900'
                                : clientAml.effective_status === 'verified'
                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
                                    : clientAml.effective_status === 'expired' || clientAml.effective_status === 'failed'
                                        ? 'border-rose-200 bg-rose-50 text-rose-800'
                                        : 'border-amber-200 bg-amber-50 text-amber-900'
                        }`}>{clientAml.summary}</span>
                    </a>
                )}
                {!sraStageGuidance && (
                    <ComplianceChecksPanel
                        matterId={matter.id}
                        showConflict={conflictChecks.length === 0}
                        readiness={sraReadiness}
                        closureReadiness={!isClosed ? closureReadiness : undefined}
                        canEditMatter={canEditMatter}
                        embedded
                    />
                )}
            </div>

            {!isClosed && canEditMatter && !matter.starter_pack && Object.keys(starterPacks).length > 0 && (
                <StarterPackPanel
                    packs={starterPacks}
                    suggested={suggestedStarterPack}
                    matterId={matter.id}
                    hasTasks={tasks.length > 0}
                />
            )}

            <PageTabs
                value={tab}
                onChange={setTab}
                tabs={[
                        { key: 'dashboard', label: 'Overview', icon: FileText, count: null },
                        { key: 'time',      label: 'Time',      icon: Clock, count: timeEntries.length || null },
                        ...(viewFinancial ? [
                            { key: 'expenses',  label: 'Disbursements', icon: Receipt, count: expenses.length || null },
                            { key: 'billing',   label: 'Billing',  icon: PoundSterling, count: matter.invoices?.length || null },
                            { key: 'account',   label: 'Account',  icon: Wallet, count: null },
                        ] : []),
                        { key: 'documents', label: 'Documents', icon: Paperclip, count: documents.length || null },
                        { key: 'emails', label: 'Emails', icon: Mail, count: matterEmails.length || null },
                        { key: 'tasks',     label: 'Tasks',     icon: CheckSquare, count: tasks.filter((t: any) => t.status !== 'done').length || null },
                ]}
            />

            {/* Two-column layout: left = tab content, right = matter details sidebar */}
            <div className="grid grid-cols-1 gap-6 lg:grid-cols-3 items-start mt-3">
                <div className="lg:col-span-2 space-y-6 min-w-0">

            {tab === 'dashboard' && (
                <div className="space-y-6">
                    <div className="space-y-6">
                        <Card className="rounded-2xl border border-border/60 bg-card shadow-sm overflow-hidden">
                            <CardHeader className="flex flex-row items-center justify-between py-4 px-6 border-b border-border/60 bg-muted/[0.12]">
                                <CardTitle className="text-sm font-bold tracking-tight flex items-center gap-2">
                                    <span className="flex h-7 w-7 items-center justify-center rounded-lg bg-foreground text-background"><MessageSquare className="h-3.5 w-3.5" /></span>
                                    Notes & Activity
                                </CardTitle>
                                {canAddNote && (
                                <Button size="sm" type="button" onClick={openNoteModal} variant="contrast">
                                    <Plus className="h-3.5 w-3.5 mr-1" />
                                    Add Note
                                </Button>
                                )}
                            </CardHeader>
                            <CardContent className="p-0">
                                {notes?.length === 0 ? (
                                    <div className="px-6 py-12 text-center">
                                        <div className="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-muted mb-3"><MessageSquare className="h-6 w-6 text-muted-foreground/50" /></div>
                                        <p className="text-sm font-medium text-foreground">No notes yet</p>
                                        <p className="text-xs text-muted-foreground mt-1">Add the first note to start the timeline</p>
                                    </div>
                                ) : (
                                    <div className="divide-y divide-border/40">
                                        {notes.map((note: any) => (
                                            <div key={note.id} className="group px-4 py-2.5 hover:bg-muted/10 transition-colors">
                                                <div className="flex items-center gap-2 mb-1">
                                                    <UserAvatar user={note.user} fallbackClassName="bg-primary text-primary-foreground text-xs font-bold" />
                                                    <span className="text-sm font-semibold text-foreground">{note.user?.full_name ? shortName(note.user.full_name) : 'System'}</span>
                                                    <span className="text-xs text-muted-foreground">
                                                        · {formatDate(note.logged_at ?? note.created_at)} {formatTime(note.logged_at ?? note.created_at)}
                                                    </span>
                                                    <Badge variant="secondary" className="text-xs capitalize ml-auto rounded-full font-medium">
                                                        {note.type?.replace(/_/g, ' ') || 'Note'}
                                                    </Badge>
                                                    {canModifyNote(note) && (
                                                        <div className="flex items-center gap-0.5">
                                                            <Button size="icon" variant="ghost" className="h-7 w-7 rounded-lg" type="button" aria-label="Edit note" onClick={() => openNoteModal(note)}>
                                                                <Edit className="h-3.5 w-3.5" />
                                                            </Button>
                                                            <Button size="icon" variant="ghost" className="h-7 w-7 rounded-lg text-destructive hover:text-destructive" type="button" aria-label="Delete note" onClick={() => deleteNote(note)}>
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </Button>
                                                        </div>
                                                    )}
                                                </div>
                                                <p className="text-sm leading-relaxed text-foreground/80 ml-9 whitespace-pre-wrap">{note.body}</p>
                                            </div>
                                        ))}
                                    </div>
                                )}
                            </CardContent>
                        </Card>

                        {/* Upcoming tasks on overview */}
                        {tasks.filter((t: any) => t.status !== 'done').length > 0 && (
                            <Card className="surface-card">
                                <CardHeader className="flex flex-row items-center justify-between pb-3">
                                    <CardTitle className="text-base tracking-tight flex items-center gap-2">
                                        <CheckSquare className="h-4 w-4" />
                                        Open Tasks
                                    </CardTitle>
                                    <button className="text-xs text-primary hover:underline" onClick={() => setTab('tasks')}>
                                        View all
                                    </button>
                                </CardHeader>
                                <CardContent className="p-0">
                                    <div className="divide-y divide-border/60">
                                        {tasks.filter((t: any) => t.status !== 'done').slice(0, 4).map((task: any) => (
                                            <div key={task.id} className="px-5 py-3 flex items-center gap-3">
                                                <span className={cn('h-2 w-2 rounded-full shrink-0', {
                                                    'bg-destructive': task.priority === 'high',
                                                    'bg-warning': task.priority === 'medium',
                                                    'bg-muted-foreground/40': task.priority === 'low',
                                                })} />
                                                <div className="flex-1 min-w-0">
                                                    <p className="text-sm font-medium truncate">{task.title}</p>
                                                    {task.due_date && (
                                                        <p className="mt-0.5">
                                                            <TaskDueBadge dueDate={task.due_date} done={task.status === 'done'} />
                                                        </p>
                                                    )}
                                                </div>
                                                <button onClick={() => cycleTaskStatus(task)}>
                                                    <Badge variant={task.status === 'in_progress' ? 'warning' : 'secondary'} className="text-xs cursor-pointer hover:opacity-80">
                                                        {TASK_STATUS_LABELS[task.status] ?? task.status}
                                                    </Badge>
                                                </button>
                                            </div>
                                        ))}
                                    </div>
                                </CardContent>
                            </Card>
                        )}
                    </div>
                    {overviewLetters.length > 0 && (
                        <LettersToSend matterId={matter.id} letters={overviewLetters} canRaiseDraftInvoice={canRaiseDraftInvoice && !matterLocked} />
                    )}
                </div>
            )}

            {tab === 'time' && (
                <>
                    {/* ─── Live Timer Module ─── */}
                    <div className={cn(
                        "mb-4 rounded-2xl border shadow-lg overflow-hidden transition-all duration-300",
                        timerSession
                            ? "border-emerald-200/60 dark:border-emerald-800/30 bg-gradient-to-br from-emerald-50/90 via-white to-green-50/40 dark:from-emerald-950/40 dark:via-card dark:to-green-950/20 shadow-emerald-100/50 dark:shadow-emerald-900/20"
                            : "border-border/50 bg-gradient-to-br from-card via-card to-primary/[0.02] shadow-muted/20",
                    )}>
                        {timerSession ? (
                            <div className="relative h-1.5 w-full overflow-hidden">
                                <div className="absolute inset-0 bg-gradient-to-r from-emerald-400 via-teal-400 to-green-500" />
                                <div className="absolute inset-0 bg-[linear-gradient(90deg,transparent_0%,rgba(255,255,255,0.3)_50%,transparent_100%)] animate-shimmer" />
                            </div>
                        ) : (
                            <div className="h-0.5 w-full bg-gradient-to-r from-primary/60 via-primary/30 to-transparent" />
                        )}
                        <div className="p-5 sm:p-6">
                            {timerSession ? (
                                /* ── Running / Paused State ── */
                                <div className="flex flex-col gap-6 lg:flex-row lg:items-start">
                                    {/* Left: Timer display */}
                                    <div className="flex-1 min-w-0">
                                        {/* Status badge */}
                                        <div className="flex items-center gap-3 mb-5">
                                            <div className={cn(
                                                "flex items-center gap-2.5 px-3.5 py-1.5 rounded-full text-xs font-bold uppercase tracking-widest transition-colors",
                                                timerPaused
                                                    ? "bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-400"
                                                    : "bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-400",
                                            )}>
                                                <span className="relative flex h-2 w-2">
                                                    <span className={cn("animate-ping absolute inline-flex h-full w-full rounded-full opacity-75", timerPaused ? "bg-amber-400" : "bg-emerald-400")} />
                                                    <span className={cn("relative inline-flex rounded-full h-2 w-2", timerPaused ? "bg-amber-500" : "bg-emerald-500")} />
                                                </span>
                                                {timerPaused ? 'Paused' : 'Recording'}
                                            </div>
                                            <span className="text-xs text-muted-foreground">
                                                Started {formatTime(timerSession.started_at)}
                                            </span>
                                        </div>

                                        {/* Matter info */}
                                        <div className="mb-5">
                                            <p className="text-lg font-bold truncate text-foreground">{matter.name}</p>
                                            <p className="text-xs text-muted-foreground font-mono mt-0.5">{matter.matter_number}</p>
                                        </div>

                                        {/* Clock display card */}
                                        <div className={cn(
                                            "rounded-xl p-6 mb-5 transition-colors duration-300",
                                            timerPaused
                                                ? "bg-amber-50/70 dark:bg-amber-950/20 border border-amber-200/50 dark:border-amber-800/30"
                                                : "bg-emerald-50/70 dark:bg-emerald-950/20 border border-emerald-200/50 dark:border-emerald-800/30",
                                        )}>
                                            <p className="font-mono text-6xl font-black tabular-nums tracking-tight text-foreground leading-none">
                                                {formatTimerElapsed(timerElapsed)}
                                            </p>
                                        </div>

                                        {/* Running cost + rate */}
                                        <div className="flex flex-wrap items-center gap-3">
                                            {timerForm.rate && (
                                                <div className="inline-flex items-center gap-2 rounded-full px-4 py-2 bg-white dark:bg-black/20 border border-border/50 shadow-sm">
                                                    <div className="p-1 rounded-full bg-emerald-100 dark:bg-emerald-900/50">
                                                        <PoundSterling className="h-3 w-3 text-emerald-600 dark:text-emerald-400" />
                                                    </div>
                                                    <span className="text-sm font-bold text-foreground">
                                                        {formatCurrency((parseFloat(timerForm.rate) || 0) * (timerElapsed / 3600))}
                                                    </span>
                                                </div>
                                            )}
                                            {timerForm.rate && (
                                                <span className="text-xs text-muted-foreground">
                                                    @ £{parseFloat(timerForm.rate).toFixed(2)}/hr
                                                </span>
                                            )}
                                            <span className="text-xs text-muted-foreground">
                                                {timerForm.billable ? 'Billable' : 'Non-billable'}
                                            </span>
                                        </div>
                                    </div>

                                    {/* Right: Fields + actions */}
                                    <div className="flex flex-col gap-3 lg:w-72 w-full">
                                        <div className="space-y-1.5">
                                            <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Activity</Label>
                                            <Select value={liveActivity} onValueChange={setLiveActivity}>
                                                <SelectTrigger className="h-10 bg-background/60 backdrop-blur-sm border-border/60 rounded-lg">
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {Object.entries(ACTIVITY_LABELS).map(([k, v]) => (
                                                        <SelectItem key={k} value={k}>{v}</SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                        </div>
                                        <div className="space-y-1.5">
                                            <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Notes</Label>
                                            <Textarea
                                                rows={2}
                                                className="resize-none text-sm bg-background/60 backdrop-blur-sm border-border/60 rounded-lg"
                                                placeholder="What are you working on?"
                                                value={liveDescription}
                                                onChange={(e) => setLiveDescription(e.target.value)}
                                            />
                                        </div>
                                        <div className="pt-1 space-y-2">
                                            <Button variant="success" size="lg" className="w-full gap-2" onClick={() => setTimerCheckOutOpen(true)}
                                            >
                                                <Clock className="h-4 w-4" />
                                                Stop & Save
                                            </Button>
                                            <div className="flex gap-2">
                                                {timerPaused ? (
                                                    <Button variant="outline" size="sm" className="flex-1 gap-1.5 h-9 border-amber-300 text-amber-700 dark:text-amber-400 hover:bg-amber-50 dark:hover:bg-amber-950/30 rounded-lg font-medium transition-all" onClick={timerResume}>
                                                        <Timer className="h-3.5 w-3.5" /> Resume
                                                    </Button>
                                                ) : (
                                                    <Button variant="outline" size="sm" className="flex-1 gap-1.5 h-9 rounded-lg font-medium transition-all" onClick={timerPause}>
                                                        <Clock className="h-3.5 w-3.5" /> Pause
                                                    </Button>
                                                )}
                                                <Button variant="ghost" size="sm" className="flex-1 gap-1.5" onClick={timerDiscard}>
                                                    <X className="h-3.5 w-3.5" /> Discard
                                                </Button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            ) : (
                                /* ── Idle State: Start Form ── */
                                <div>
                                    <div className="flex items-center justify-between">
                                        <div className="flex items-center gap-4">
                                            <div className="relative">
                                                <div className="p-3 rounded-xl bg-gradient-to-br from-primary/15 to-primary/5 dark:from-primary/20 dark:to-primary/5 ring-1 ring-primary/10">
                                                    <Timer className="h-5 w-5 text-primary" />
                                                </div>
                                            </div>
                                            <div>
                                                <p className="text-base font-bold text-foreground">Time Tracker</p>
                                                <p className="text-xs text-muted-foreground mt-0.5">Track billable time for <span className="font-mono font-medium">{matter.matter_number}</span></p>
                                            </div>
                                        </div>
                                        {!timerExpanded && (
                                            <Button size="sm" className="gap-2" onClick={() => { setTimerError(null); setTimerExpanded(true); }}>
                                                <Timer className="h-4 w-4" /> Start Timer
                                            </Button>
                                        )}
                                    </div>

                                    {timerExpanded && (
                                        <div className="space-y-5 mt-5 pt-5 border-t border-border/40">
                                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                                <div className="space-y-2">
                                                    <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Activity</Label>
                                                    <Select value={timerForm.activity_type} onValueChange={(v) => setTimerForm((p) => ({ ...p, activity_type: v }))}>
                                                        <SelectTrigger className="h-11 rounded-lg border-border/60"><SelectValue /></SelectTrigger>
                                                        <SelectContent>
                                                            {Object.entries(ACTIVITY_LABELS).map(([k, v]) => (
                                                                <SelectItem key={k} value={k}>{v}</SelectItem>
                                                            ))}
                                                        </SelectContent>
                                                    </Select>
                                                </div>
                                                <div className="space-y-2">
                                                    <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Rate (£/hr)</Label>
                                                    <div className="relative">
                                                        <span className="absolute left-3.5 top-1/2 -translate-y-1/2 text-muted-foreground text-sm font-medium">£</span>
                                                        <Input
                                                            type="number" step="0.01" min="0" className="h-11 pl-7 rounded-lg border-border/60"
                                                            value={timerForm.rate}
                                                            onChange={(e) => setTimerForm((p) => ({ ...p, rate: e.target.value }))}
                                                            placeholder="Default rate"
                                                        />
                                                    </div>
                                                </div>
                                            </div>
                                            <div className="space-y-2">
                                                <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Description</Label>
                                                <Textarea
                                                    rows={2}
                                                    className="resize-none rounded-lg border-border/60"
                                                    placeholder="What will you be working on?"
                                                    value={timerForm.description}
                                                    onChange={(e) => setTimerForm((p) => ({ ...p, description: e.target.value }))}
                                                />
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => setTimerForm((p) => ({ ...p, billable: !p.billable }))}
                                                className={cn(
                                                    'w-full flex items-center justify-between px-4 py-3.5 rounded-xl border-2 transition-all duration-200',
                                                    timerForm.billable
                                                        ? 'border-emerald-400/70 bg-gradient-to-r from-emerald-50 to-green-50/50 dark:from-emerald-950/30 dark:to-green-950/20 shadow-sm shadow-emerald-100 dark:shadow-none'
                                                        : 'border-border/60 bg-muted/20 hover:bg-muted/30',
                                                )}
                                            >
                                                <div className="flex items-center gap-3">
                                                    <div className={cn(
                                                        'h-9 w-9 rounded-lg flex items-center justify-center transition-all duration-200',
                                                        timerForm.billable ? 'bg-emerald-500 shadow-sm shadow-emerald-200 dark:shadow-emerald-900/30' : 'bg-muted',
                                                    )}>
                                                        <PoundSterling className={cn('h-4 w-4 transition-colors', timerForm.billable ? 'text-white' : 'text-muted-foreground')} />
                                                    </div>
                                                    <div className="text-left">
                                                        <p className="text-sm font-semibold">{timerForm.billable ? 'Billable to client' : 'Non-billable'}</p>
                                                        <p className="text-xs text-muted-foreground">{timerForm.billable ? 'Will appear on invoice' : 'Internal time only'}</p>
                                                    </div>
                                                </div>
                                                <span className={cn(
                                                    'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full border-2 border-transparent transition-colors duration-200',
                                                    timerForm.billable ? 'bg-emerald-500' : 'bg-muted-foreground/25',
                                                )}>
                                                    <span className={cn(
                                                        'inline-block h-5 w-5 rounded-full bg-white shadow-md ring-1 ring-black/5 transition-transform duration-200',
                                                        timerForm.billable ? 'translate-x-5' : 'translate-x-0',
                                                    )} />
                                                </span>
                                            </button>
                                            <div className="flex gap-2 justify-end pt-1">
                                                <Button variant="outline" size="sm" className="rounded-lg" onClick={() => { setTimerExpanded(false); setTimerError(null); }}>Cancel</Button>
                                                <Button size="sm" className="gap-2" onClick={timerCheckIn} disabled={timerLoading}>
                                                    <Timer className="h-4 w-4" />
                                                    {timerLoading ? 'Starting...' : 'Start Tracking'}
                                                </Button>
                                            </div>
                                            {timerError && (
                                                <p className="text-xs text-destructive tabular-nums">
                                                    {timerError.text}
                                                    {timerError.matterId && (
                                                        <Link href={`/matters/${timerError.matterId}?tab=time`} className="ml-1.5 font-semibold underline underline-offset-2">
                                                            Go to timer
                                                        </Link>
                                                    )}
                                                </p>
                                            )}
                                        </div>
                                    )}
                                </div>
                            )}
                        </div>
                    </div>

                    {/* ─── Timer Checkout Dialog ─── */}
                    <Dialog open={timerCheckOutOpen} onOpenChange={setTimerCheckOutOpen}>
                        <DialogContent className="max-w-sm">
                            <DialogHeader>
                                <DialogTitle className="flex items-center gap-2.5 text-lg">
                                    <div className="p-1.5 rounded-lg bg-success/10">
                                        <CheckSquare className="h-4.5 w-4.5 text-success" />
                                    </div>
                                    Confirm Check-out
                                </DialogTitle>
                                <DialogDescription>Review your time entry details before saving.</DialogDescription>
                            </DialogHeader>
                            <div className="space-y-4 pt-1">
                                {/* Summary card */}
                                <div className="rounded-xl bg-muted/30 border border-border/40 p-4 space-y-3">
                                    <div className="flex justify-between items-center">
                                        <span className="text-xs font-medium text-muted-foreground uppercase tracking-wide">Matter</span>
                                        <span className="font-semibold text-sm truncate max-w-[180px] text-right">{matter.name}</span>
                                    </div>
                                    <div className="h-px bg-border/40" />
                                    <div className="flex justify-between items-center">
                                        <span className="text-xs font-medium text-muted-foreground uppercase tracking-wide">Activity</span>
                                        <span className="text-sm">{ACTIVITY_LABELS[liveActivity] ?? liveActivity}</span>
                                    </div>
                                    <div className="h-px bg-border/40" />
                                    <div className="flex justify-between items-center">
                                        <span className="text-xs font-medium text-muted-foreground uppercase tracking-wide">Duration</span>
                                        <span className="font-mono font-black text-xl tabular-nums">{formatTimerElapsed(timerElapsed)}</span>
                                    </div>
                                </div>
                                {/* Amount highlight */}
                                {timerForm.rate && (
                                    <div className="rounded-xl border-2 border-success/20 bg-gradient-to-r from-success/5 to-success/[0.02] p-4 flex items-center justify-between">
                                        <div>
                                            <span className="text-xs font-medium text-muted-foreground uppercase tracking-wide">Total Amount</span>
                                            <p className="text-xs text-muted-foreground mt-0.5">@ £{parseFloat(timerForm.rate).toFixed(2)}/hr</p>
                                        </div>
                                        <span className="text-2xl font-black text-success tabular-nums">
                                            {formatCurrency((parseFloat(timerForm.rate) || 0) * (timerElapsed / 3600))}
                                        </span>
                                    </div>
                                )}
                                {/* Rate input */}
                                <div className="space-y-2">
                                    <Label className="text-xs font-semibold text-muted-foreground uppercase tracking-widest">Rate (£/hr)</Label>
                                    <Input
                                        type="number" min="0" step="0.01" className="h-10 rounded-lg border-border/60"
                                        value={timerForm.rate}
                                        onChange={(e) => setTimerForm((p) => ({ ...p, rate: e.target.value }))}
                                    />
                                </div>
                                {/* Billable toggle */}
                                <button
                                    type="button"
                                    onClick={() => setTimerForm((p) => ({ ...p, billable: !p.billable }))}
                                    className={cn(
                                        'w-full flex items-center justify-between px-4 py-3.5 rounded-xl border-2 transition-all duration-200',
                                        timerForm.billable
                                            ? 'border-emerald-400/70 bg-gradient-to-r from-emerald-50 to-green-50/50 dark:from-emerald-950/30 dark:to-green-950/20'
                                            : 'border-border/60 bg-muted/20 hover:bg-muted/30',
                                    )}
                                >
                                    <div className="flex items-center gap-3">
                                        <div className={cn(
                                            'h-9 w-9 rounded-lg flex items-center justify-center transition-all duration-200',
                                            timerForm.billable ? 'bg-emerald-500 shadow-sm' : 'bg-muted',
                                        )}>
                                            <PoundSterling className={cn('h-4 w-4 transition-colors', timerForm.billable ? 'text-white' : 'text-muted-foreground')} />
                                        </div>
                                        <div className="text-left">
                                            <p className="text-sm font-semibold">{timerForm.billable ? 'Billable to client' : 'Non-billable'}</p>
                                            <p className="text-xs text-muted-foreground">{timerForm.billable ? 'Will appear on invoice' : 'Internal time only'}</p>
                                        </div>
                                    </div>
                                    <span className={cn(
                                        'relative inline-flex h-6 w-11 shrink-0 items-center rounded-full border-2 border-transparent transition-colors duration-200',
                                        timerForm.billable ? 'bg-emerald-500' : 'bg-muted-foreground/25',
                                    )}>
                                        <span className={cn(
                                            'inline-block h-5 w-5 rounded-full bg-white shadow-md ring-1 ring-black/5 transition-transform duration-200',
                                            timerForm.billable ? 'translate-x-5' : 'translate-x-0',
                                        )} />
                                    </span>
                                </button>
                            </div>
                            <DialogFooter className="gap-2 pt-2">
                                <Button variant="outline" className="rounded-lg" onClick={() => setTimerCheckOutOpen(false)} disabled={timerLoading}>Back</Button>
                                <Button variant="success" className="gap-2" onClick={timerCheckOut} disabled={timerLoading}>
                                    <Clock className="h-4 w-4" />
                                    {timerLoading ? 'Saving...' : 'Check-out & Save'}
                                </Button>
                            </DialogFooter>
                        </DialogContent>
                    </Dialog>

                    <Card className="surface-card">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <div>
                            <CardTitle className="text-base tracking-tight flex items-center gap-2">
                                <Clock className="h-4 w-4" /> Time Entries
                            </CardTitle>
                            {timeEntries.length > 0 && (
                                <p className="text-xs text-muted-foreground mt-0.5">
                                    {timeEntries.length} entries ·&nbsp;
                                    {Math.floor(timeEntries.reduce((s: number, e: any) => s + e.duration_minutes, 0) / 60)}h {timeEntries.reduce((s: number, e: any) => s + e.duration_minutes, 0) % 60}m ·&nbsp;
                                    {formatCurrency(timeEntries.reduce((s: number, e: any) => s + Number(e.amount || 0), 0))}
                                </p>
                            )}
                        </div>
                        {canLogTime && (
                            <Button size="sm" variant="outline" type="button" onClick={() => openTimeModal()}>
                                <Plus className="h-3.5 w-3.5 mr-1" />
                                Log Time
                            </Button>
                        )}
                    </CardHeader>
                    <CardContent className="p-0">
                        {timeEntries?.length ? (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableHeaderRow>
                                            <TableHead>Date</TableHead>
                                            <TableHead>Description</TableHead>
                                            <TableHead className="hidden md:table-cell">Activity</TableHead>
                                            <TableHead className="hidden lg:table-cell">User</TableHead>
                                            <TableHead className="text-center">Billable</TableHead>
                                            <TableHead className="text-right">Duration</TableHead>
                                            <TableHead className="text-right">Amount</TableHead>
                                            <TableHead className="text-right"><span className="sr-only">Actions</span></TableHead>
                                        </TableHeaderRow>
                                    </TableHeader>
                                    <TableBody>
                                        {timeEntries.map((entry: any) => (
                                            <TableRow key={entry.id}>
                                                <TableCell className="text-muted-foreground whitespace-nowrap">{formatDate(entry.date)}</TableCell>
                                                <TableCell className="max-w-xs">
                                                    <p className="truncate">{entry.description || 'Legal services'}</p>
                                                </TableCell>
                                                <TableCell className="text-muted-foreground hidden md:table-cell">
                                                    {ACTIVITY_LABELS[entry.activity_type] ?? entry.activity_type ?? '—'}
                                                </TableCell>
                                                <TableCell className="text-muted-foreground hidden lg:table-cell">
                                                    {entry.user?.full_name ? (
                                                        <span className="inline-flex items-center gap-1.5">
                                                            <UserAvatar user={entry.user} className="h-5 w-5" fallbackClassName="text-[9px]" />
                                                            {shortName(entry.user.full_name)}
                                                        </span>
                                                    ) : '—'}
                                                </TableCell>
                                                <TableCell className="text-center">
                                                    <Badge variant={entry.billable ? 'success' : 'secondary'} className="text-xs">
                                                        {entry.billable ? 'Yes' : 'No'}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell className="text-right font-mono tabular-nums">
                                                    {Math.floor(entry.duration_minutes / 60)}h {String(entry.duration_minutes % 60).padStart(2, '0')}m
                                                </TableCell>
                                                <TableCell className="text-right font-semibold tabular-nums">
                                                    {formatCurrency(Number(entry.amount || 0))}
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap">
                                                    {(canEditTimeEntry(entry) || canDeleteTimeEntry(entry)) ? (
                                                        <div className="flex items-center justify-end gap-1">
                                                            {canEditTimeEntry(entry) && (
                                                            <Button size="icon" variant="ghost" className="h-7 w-7" type="button" aria-label="Edit time entry" onClick={() => openTimeModal(entry)}
                                                            >
                                                                <Edit className="h-3.5 w-3.5" />
                                                            </Button>
                                                            )}
                                                            {canDeleteTimeEntry(entry) && (
                                                            <Button size="icon" variant="ghost" className="h-7 w-7 text-destructive hover:text-destructive" type="button" aria-label="Delete time entry" onClick={() => deleteTimeEntry(entry)}
                                                            >
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </Button>
                                                            )}
                                                        </div>
                                                    ) : entry.billed || entry.is_locked ? (
                                                        <span className="text-xs text-muted-foreground">Locked</span>
                                                    ) : null}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                    <TableFooter>
                                        <TableRow className="font-semibold">
                                            <TableCell colSpan={7} className="text-right text-muted-foreground uppercase tracking-wide">Total</TableCell>
                                            <TableCell className="text-right text-success tabular-nums">
                                                {formatCurrency(timeEntries.reduce((s: number, e: any) => s + Number(e.amount || 0), 0))}
                                            </TableCell>
                                        </TableRow>
                                    </TableFooter>
                                </Table>
                            </div>
                        ) : (
                            <div className="px-6 py-10 text-center text-sm text-muted-foreground">
                                <Clock className="h-8 w-8 mx-auto mb-2 text-muted-foreground/30" />
                                No time entries yet.
                            </div>
                        )}
                    </CardContent>
                </Card>
                </>
            )}

            {tab === 'expenses' && (
                <Card className="surface-card">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <div>
                            <CardTitle className="text-base tracking-tight">Disbursements</CardTitle>
                            {expenses.length > 0 && (
                                <p className="text-xs text-muted-foreground mt-0.5">
                                    {expenses.length} items · {formatCurrency(expenses.reduce((s: number, e: any) => s + Number(e.amount || 0), 0))}
                                </p>
                            )}
                        </div>
                        {canAddExpense && (
                        <Button size="sm" variant="outline" type="button" onClick={() => openExpenseModal()}>
                            <Plus className="h-3.5 w-3.5 mr-1" />
                            Add Disbursement
                        </Button>
                        )}
                    </CardHeader>
                    <CardContent className="p-0">
                        {expenses?.length ? (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableHeaderRow>
                                            <TableHead>Date</TableHead>
                                            <TableHead>Description</TableHead>
                                            <TableHead className="hidden md:table-cell">Supplier</TableHead>
                                            <TableHead className="hidden lg:table-cell">Category</TableHead>
                                            <TableHead className="text-center">Billable</TableHead>
                                            <TableHead className="text-right hidden sm:table-cell">VAT</TableHead>
                                            <TableHead className="text-right">Amount</TableHead>
                                            <TableHead className="text-center">Status</TableHead>
                                            <TableHead className="text-right"><span className="sr-only">Actions</span></TableHead>
                                        </TableHeaderRow>
                                    </TableHeader>
                                    <TableBody>
                                        {expenses.map((exp: any) => (
                                            <TableRow key={exp.id}>
                                                <TableCell className="text-muted-foreground whitespace-nowrap">{formatDate(exp.date)}</TableCell>
                                                <TableCell className="max-w-xs"><p className="truncate">{exp.description}</p></TableCell>
                                                <TableCell className="text-muted-foreground hidden md:table-cell">{exp.vendor || '—'}</TableCell>
                                                <TableCell className="text-muted-foreground hidden lg:table-cell">{expenseCategoryLabel(exp.category)}</TableCell>
                                                <TableCell className="text-center">
                                                    <Badge variant={exp.billable ? 'success' : 'secondary'} className="text-xs">{exp.billable ? 'Yes' : 'No'}</Badge>
                                                </TableCell>
                                                <TableCell className="text-right text-muted-foreground tabular-nums hidden sm:table-cell">
                                                    {exp.vatable ? 'Yes' : 'No'}
                                                </TableCell>
                                                <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(Number(exp.amount || 0))}</TableCell>
                                                <TableCell className="text-center">
                                                    <Badge variant={exp.billed ? 'default' : 'warning'} className="text-xs">{exp.billed ? 'Billed' : exp.invoice_id ? 'On draft' : 'Unbilled'}</Badge>
                                                </TableCell>
                                                <TableCell className="text-right whitespace-nowrap">
                                                    {exp.billed || exp.invoice_id ? (
                                                        <span className="text-xs text-muted-foreground">Locked</span>
                                                    ) : (canEditExpense || canDeleteExpense) ? (
                                                        <div className="flex items-center justify-end gap-1">
                                                            {canEditExpense && (
                                                            <Button size="icon" variant="ghost" className="h-7 w-7" type="button" aria-label="Edit disbursement" onClick={() => openExpenseModal(exp)}
                                                            >
                                                                <Edit className="h-3.5 w-3.5" />
                                                            </Button>
                                                            )}
                                                            {canDeleteExpense && (
                                                            <Button size="icon" variant="ghost" className="h-7 w-7 text-destructive hover:text-destructive" type="button" aria-label="Delete disbursement" onClick={() => deleteExpense(exp)}
                                                            >
                                                                <Trash2 className="h-3.5 w-3.5" />
                                                            </Button>
                                                            )}
                                                        </div>
                                                    ) : null}
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                    <TableFooter>
                                        <TableRow className="font-semibold">
                                            <TableCell colSpan={5} className="text-right text-muted-foreground uppercase tracking-wide">Total</TableCell>
                                            <TableCell className="text-right text-muted-foreground tabular-nums hidden sm:table-cell">
                                                {formatCurrency(expenses.reduce((s: number, e: any) => s + Number(e.vat_amount || 0), 0))}
                                            </TableCell>
                                            <TableCell className="text-right text-success tabular-nums">
                                                {formatCurrency(expenses.reduce((s: number, e: any) => s + Number(e.amount || 0), 0))}
                                            </TableCell>
                                            <TableCell />
                                            <TableCell />
                                        </TableRow>
                                    </TableFooter>
                                </Table>
                            </div>
                        ) : (
                            <div className="px-6 py-10 text-center text-sm text-muted-foreground">
                                <PoundSterling className="h-8 w-8 mx-auto mb-2 text-muted-foreground/30" />
                                No disbursements yet.
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            {tab === 'documents' && (
                <Card
                    className="surface-card relative"
                    onDragEnter={(event) => {
                        if (!canUploadDoc || !event.dataTransfer.types.includes('Files')) return;
                        event.preventDefault();
                        setDocDropActive(true);
                    }}
                    onDragOver={(event) => {
                        if (!canUploadDoc || !event.dataTransfer.types.includes('Files')) return;
                        event.preventDefault();
                        setDocDropActive(true);
                    }}
                    onDragLeave={(event) => {
                        if (event.currentTarget.contains(event.relatedTarget as Node)) return;
                        setDocDropActive(false);
                    }}
                    onDrop={(event) => {
                        event.preventDefault();
                        setDocDropActive(false);
                        if (!canUploadDoc || event.dataTransfer.files.length === 0) return;
                        openDocModal(docFolder || undefined);
                        handleDocFilesChosen(event.dataTransfer.files);
                    }}
                >
                    {docDropActive && (
                        <div className="absolute inset-0 z-20 flex items-center justify-center rounded-2xl border-2 border-dashed border-primary bg-primary/10 text-sm font-semibold text-foreground">
                            Drop files to upload to this matter
                        </div>
                    )}
                    <CardHeader className="flex flex-row items-center justify-between gap-3 pb-3">
                        <CardTitle className="text-base tracking-tight flex items-center gap-2 shrink-0">
                            <FileText className="h-4 w-4" /> Documents
                        </CardTitle>
                        <div className="relative w-full max-w-64">
                            <Search className="absolute left-3 top-1/2 -translate-y-1/2 h-4 w-4 text-muted-foreground" />
                            <Input
                                className="pl-9 h-9 rounded-xl"
                                placeholder="Search documents or folders…"
                                value={docSearch}
                                onChange={(e) => setDocSearch(e.target.value)}
                            />
                        </div>
                        {canUploadDoc && (
                        <Button size="sm" variant="outline" type="button" onClick={() => openDocModal()} className="shrink-0">
                            <Plus className="h-3.5 w-3.5 mr-1" />
                            Upload
                        </Button>
                        )}
                    </CardHeader>
                    <CardContent className="p-0">
                        {documents.length ? (
                            (() => {
                                // ── Folder tree (Windows-style explorer) ──
                                // Forgiving matching (legacy numbers/names/General/whitespace);
                                // orphans surface under "Other files" instead of vanishing.
                                // Search matches the display name, original filename, and version.
                                // A folder-name hit is shown as a folder, not as every file inside it.
                                const docQuery = docSearch.trim().toLowerCase();
                                const matterDocs = documents as any[];
                                const fileMatchesQuery = (d: any) => {
                                    const version = d.version != null ? `v${d.version}` : '';
                                    const haystack = [d.name, d.original_name, version, d.version]
                                        .filter((value) => value !== null && value !== undefined && value !== '')
                                        .join(' ')
                                        .toLowerCase();
                                    return haystack.includes(docQuery);
                                };
                                const allDocs = docQuery ? matterDocs.filter(fileMatchesQuery) : matterDocs;
                                const matchingFolders = docQuery
                                    ? Array.from(new Set(matterDocs.map((d) => (d.folder || '').trim()).filter(Boolean)))
                                        .filter((folder) => folder.toLowerCase().includes(docQuery))
                                        .map((folder) => ({
                                            path: folder,
                                            name: folder.split('/').filter(Boolean).pop() || folder,
                                            count: matterDocs.filter((d) => (d.folder || '').trim() === folder).length,
                                        }))
                                        .sort((a, b) => a.path.localeCompare(b.path))
                                    : [];
                                const normBase = _baseFolder.trim().toLowerCase();
                                const normName = (matter.name || '').trim().toLowerCase();
                                const normFolder = (folder: string | null | undefined): string => {
                                    const v = (folder || '').trim();
                                    const l = v.toLowerCase();
                                    if (!v || l === 'general' || l === 'general case documents') return _baseFolder;
                                    return v;
                                };
                                const withNf = allDocs.map((doc: any) => ({ doc, nf: normFolder(doc.folder) }));
                                const isTopLevel = (nf: string): boolean => {
                                    const l = nf.toLowerCase();
                                    return l === normBase || (!!normName && l === normName);
                                };

                                interface DocFolderNode { name: string; fullPath: string; files: any[]; children: DocFolderNode[]; total: number; }
                                const rootFiles: any[] = [];
                                const rootNodes: DocFolderNode[] = [];
                                withNf.forEach(({ doc, nf }) => {
                                    if (isTopLevel(nf)) { rootFiles.push(doc); return; }
                                    if (!nf.toLowerCase().startsWith(normBase + '/')) return; // orphans, handled below
                                    const segs = nf.slice(normBase.length + 1).split('/').filter(Boolean);
                                    let list = rootNodes;
                                    let prefix = _baseFolder;
                                    let node: DocFolderNode | undefined;
                                    for (const seg of segs) {
                                        prefix = `${prefix}/${seg}`;
                                        let next = list.find((x) => x.name.toLowerCase() === seg.toLowerCase());
                                        if (!next) {
                                            next = { name: seg, fullPath: prefix, files: [], children: [], total: 0 };
                                            list.push(next);
                                        }
                                        node = next;
                                        list = next.children;
                                    }
                                    node!.files.push(doc);
                                });
                                const sumTotals = (n: DocFolderNode): number => {
                                    n.total = n.files.length + n.children.reduce((a, c) => a + sumTotals(c), 0);
                                    return n.total;
                                };
                                rootNodes.forEach(sumTotals);
                                rootNodes.sort((a, b) => a.name.localeCompare(b.name));

                                // Filed nowhere recognizable — always surfaced, never hidden.
                                const orphans = withNf
                                    .filter(({ nf }) => !isTopLevel(nf) && !nf.toLowerCase().startsWith(normBase + '/'))
                                    .map(({ doc }) => doc);

                                const docRow = (doc: any, showFolderTag = false) => (
                                    <div key={doc.id} className="px-5 py-2.5 flex items-center gap-3 hover:bg-muted/20 transition-colors">
                                        <Paperclip className="h-4 w-4 text-muted-foreground shrink-0" />
                                        <div className="flex-1 min-w-0">
                                            <p className="text-sm font-medium truncate">{doc.name}</p>
                                            <p className="text-xs text-muted-foreground">
                                                {doc.uploadedBy?.full_name ? `${shortName(doc.uploadedBy.full_name)} · ` : ''}
                                                {doc.created_at ? formatDateTime(doc.created_at) : ''}
                                                {doc.size ? ` · ${Math.round(doc.size / 1024)} KB` : ''}
                                                {showFolderTag && doc.folder ? ` · ${doc.folder}` : ''}
                                            </p>
                                        </div>
                                        <div className="flex items-center gap-2 shrink-0">
                                            <Badge variant={doc.is_client_visible ? 'success' : 'secondary'} className="text-xs hidden sm:inline-flex">
                                                {doc.is_client_visible ? 'Client' : 'Internal'}
                                            </Badge>
                                            <Button variant="ghost" size="icon" className="h-7 w-7" title="View" onClick={() => setViewerDoc(doc)}>
                                                <Eye className="h-3.5 w-3.5" />
                                            </Button>
                                            <Button variant="ghost" size="icon" className="h-7 w-7" title="Download" asChild>
                                                <a href={`/documents/${doc.id}/download`} download><Download className="h-3.5 w-3.5" /></a>
                                            </Button>
                                            {canDeleteDoc && (
                                                <Button variant="ghost" size="icon" className="h-7 w-7 text-destructive hover:text-destructive" title="Remove" onClick={() => deleteDocument(doc)}>
                                                    <Trash2 className="h-3.5 w-3.5" />
                                                </Button>
                                            )}
                                        </div>
                                    </div>
                                );

                                const renderFolderNode = (node: DocFolderNode) => {
                                    const collapsed = !docQuery && collapsedFolders.includes(node.fullPath);
                                    return (
                                        <div key={node.fullPath}>
                                            <div className="group flex items-center gap-1.5 px-5 py-2 hover:bg-muted/20 transition-colors">
                                                <button
                                                    type="button"
                                                    onClick={() => toggleFolder(node.fullPath)}
                                                    aria-label={collapsed ? `Expand ${node.name}` : `Collapse ${node.name}`}
                                                    aria-expanded={!collapsed}
                                                    className="rounded p-0.5 text-muted-foreground hover:text-foreground"
                                                >
                                                    <ChevronRight className={cn('h-4 w-4 transition-transform', !collapsed && 'rotate-90')} />
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => toggleFolder(node.fullPath)}
                                                    className="flex min-w-0 flex-1 items-center gap-2 text-left"
                                                >
                                                    {collapsed
                                                        ? <Folder className="h-4 w-4 shrink-0 text-[#f59e0b]" />
                                                        : <FolderOpen className="h-4 w-4 shrink-0 text-[#f59e0b]" />}
                                                    <span className="truncate text-sm font-medium">{node.name}</span>
                                                    <span className="text-xs tabular-nums text-muted-foreground">{node.total} file{node.total !== 1 ? 's' : ''}</span>
                                                </button>
                                                <button
                                                    type="button"
                                                    title={`Upload to ${node.name}`}
                                                    onClick={() => canUploadDoc && openDocModal(node.fullPath)}
                                                    disabled={!canUploadDoc}
                                                    className="rounded-md p-1.5 text-muted-foreground opacity-0 transition-opacity hover:bg-muted hover:text-primary focus-visible:opacity-100 group-hover:opacity-100"
                                                >
                                                    <Plus className="h-3.5 w-3.5" />
                                                </button>
                                            </div>
                                            {!collapsed && (
                                                <div className="ml-8 border-l border-border/50">
                                                    {node.children.map((c) => renderFolderNode(c))}
                                                    {node.files.length > 0 && (
                                                        <div className="divide-y divide-border/40">
                                                            {node.files.map((doc: any) => docRow(doc))}
                                                        </div>
                                                    )}
                                                </div>
                                            )}
                                        </div>
                                    );
                                };

                                if (docQuery) {
                                    return (
                                        <div>
                                            {matchingFolders.length > 0 && (
                                                <div className="divide-y divide-border/40">
                                                    {matchingFolders.map((folder) => (
                                                        <button
                                                            key={folder.path}
                                                            type="button"
                                                            onClick={() => openFolderFromSearch(folder.path)}
                                                            className="flex w-full items-center gap-3 px-5 py-2.5 text-left hover:bg-muted/20 transition-colors"
                                                        >
                                                            <Folder className="h-4 w-4 shrink-0 text-[#f59e0b]" />
                                                            <div className="min-w-0 flex-1">
                                                                <p className="truncate text-sm font-medium">{folder.name}</p>
                                                                <p className="truncate text-xs text-muted-foreground">
                                                                    {folder.path !== folder.name ? `${folder.path} · ` : ''}
                                                                    {folder.count} document{folder.count !== 1 ? 's' : ''}
                                                                </p>
                                                            </div>
                                                        </button>
                                                    ))}
                                                </div>
                                            )}
                                            {allDocs.length > 0 && (
                                                <div className="divide-y divide-border/40">
                                                    {allDocs.map((doc: any) => docRow(doc, true))}
                                                </div>
                                            )}
                                            {matchingFolders.length === 0 && allDocs.length === 0 ? (
                                                <div className="p-6 text-center text-sm text-muted-foreground">No documents match your search.</div>
                                            ) : null}
                                        </div>
                                    );
                                }

                                return (
                                    <div>
                                        {rootNodes.map((n) => renderFolderNode(n))}
                                        {rootFiles.length > 0 && (
                                            <div className="divide-y divide-border/40">
                                                {rootFiles.map((doc: any) => docRow(doc))}
                                            </div>
                                        )}
                                        {rootNodes.length === 0 && rootFiles.length === 0 && orphans.length === 0 ? (
                                            <div className="p-6 text-center text-sm text-muted-foreground">No documents yet.</div>
                                        ) : null}
                                        {orphans.length > 0 && (
                                            <div className="border-t border-border/40">
                                                <p className="px-5 pt-4 pb-1 text-xs font-semibold uppercase tracking-wider text-muted-foreground">
                                                    Other files · {orphans.length}
                                                </p>
                                                <div className="divide-y divide-border/40">
                                                    {orphans.map((doc: any) => docRow(doc, true))}
                                                </div>
                                            </div>
                                        )}
                                    </div>
                                );
                            })()
                        ) : (
                            <div className="px-6 py-10 text-center text-sm text-muted-foreground">
                                <FileText className="h-8 w-8 mx-auto mb-2 text-muted-foreground/30" />
                                No documents yet.
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            {tab === 'emails' && (
                <MatterEmailsPanel
                    matterId={matter.id}
                    matterNumber={matter.matter_number}
                    clientEmail={clientEmail}
                    emails={matterEmails}
                    documents={(documents || []).map((document: any) => ({ id: document.id, name: document.name }))}
                    connected={microsoftConnected}
                    canSend={!matterLocked}
                />
            )}

            {tab === 'documents' && isFirmAdmin && removedDocuments.length > 0 && (
                <Card className="surface-card">
                    <CardHeader className="pb-3">
                        <CardTitle className="text-base tracking-tight flex items-center gap-2">
                            <RotateCcw className="h-4 w-4" /> Removed documents
                        </CardTitle>
                    </CardHeader>
                    <CardContent className="p-0">
                        <p className="px-5 pt-4 text-sm text-muted-foreground">
                            These files were taken off the matter. They are kept on record and can be put back.
                        </p>
                        <div className="divide-y divide-border/40">
                            {removedDocuments.map((doc: any) => (
                                <div key={doc.id} className="px-5 py-2.5 flex items-center gap-3">
                                    <Paperclip className="h-4 w-4 text-muted-foreground shrink-0" />
                                    <div className="flex-1 min-w-0">
                                        <p className="text-sm font-medium truncate">{doc.name}</p>
                                        <p className="text-xs text-muted-foreground">
                                            {doc.deleted_at ? `Removed ${formatDate(doc.deleted_at)}` : 'Removed from this matter'}
                                        </p>
                                    </div>
                                    <Button variant="ghost" size="icon" className="h-7 w-7" title="View" onClick={() => setViewerDoc(doc)}>
                                        <Eye className="h-3.5 w-3.5" />
                                    </Button>
                                    <Button variant="outline" size="sm" type="button" onClick={() => restoreDocument(doc)}>
                                        <RotateCcw className="h-3.5 w-3.5 mr-1" />
                                        Restore
                                    </Button>
                                </div>
                            ))}
                        </div>
                    </CardContent>
                </Card>
            )}


            {tab === 'tasks' && (
                <div className="space-y-4">
                    <div className="flex items-center justify-between">
                        <p className="text-sm text-muted-foreground">{tasks.length} total · {tasks.filter((t: any) => t.status !== 'done').length} open</p>
                        {canAddTask && (
                        <Button size="sm" variant="outline" type="button" onClick={openTaskModal}>
                            <Plus className="h-3.5 w-3.5 mr-1" />
                            Add Task
                        </Button>
                        )}
                    </div>
                    {tasks.length === 0 ? (
                        <Card className="surface-card">
                            <CardContent className="py-10 text-center text-sm text-muted-foreground">
                                <CheckSquare className="h-8 w-8 mx-auto mb-2 text-muted-foreground/30" />
                                No tasks yet.
                            </CardContent>
                        </Card>
                    ) : (
                        ['todo', 'in_progress', 'review', 'done'].map((status) => {
                            const group = tasks.filter((t: any) => t.status === status);
                            if (!group.length) return null;
                            return (
                                <Card key={status} className="surface-card">
                                    <CardHeader className="pb-2 pt-4 px-5">
                                        <div className="flex items-center gap-2">
                                            <span className={cn('h-2 w-2 rounded-full', {
                                                'bg-muted-foreground/40': status === 'todo',
                                                'bg-primary': status === 'in_progress',
                                                'bg-warning': status === 'review',
                                                'bg-success': status === 'done',
                                            })} />
                                            <span className="text-sm font-semibold">{TASK_STATUS_LABELS[status]}</span>
                                            <span className="text-xs text-muted-foreground bg-muted px-1.5 py-0.5 rounded-full">{group.length}</span>
                                        </div>
                                    </CardHeader>
                                    <CardContent className="p-0">
                                        <div className="divide-y divide-border/50">
                                            {group.map((task: any) => (
                                                <div
                                                    key={task.id}
                                                    id={`task-row-${task.id}`}
                                                    className={cn(
                                                        'px-5 py-3 flex items-center gap-3 hover:bg-muted/20 transition-all duration-500 scroll-mt-24',
                                                        flashTaskId === task.id && 'rounded-lg ring-2 ring-primary bg-primary/5',
                                                    )}
                                                >
                                                    <span className={cn('h-2 w-2 rounded-full shrink-0', {
                                                        'bg-destructive': task.priority === 'high',
                                                        'bg-warning': task.priority === 'medium',
                                                        'bg-muted-foreground/30': task.priority === 'low',
                                                    })} title={`${task.priority} priority`} />
                                                    <div className="flex-1 min-w-0">
                                                        <p className={cn('text-sm font-medium truncate', status === 'done' && 'line-through text-muted-foreground')}>
                                                            {task.title}
                                                        </p>
                                                        <div className="flex items-center gap-2 text-xs text-muted-foreground mt-0.5">
                                                            {task.due_date && (
                                                                <TaskDueBadge dueDate={task.due_date} done={status === 'done'} />
                                                            )}
                                                            {task.assignee?.full_name && (
                                                                <span className="inline-flex items-center gap-1">
                                                                    <UserAvatar user={task.assignee} className="h-4 w-4" fallbackClassName="text-[8px]" />
                                                                    {shortName(task.assignee.full_name)}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                    <Select
                                                        value={task.status}
                                                        onValueChange={(v) => cycleTaskStatus({ ...task, _overrideStatus: v })}
                                                        disabled={!canEditTask}
                                                    >
                                                        <SelectTrigger className={cn(
                                                            'h-7 w-32 text-xs font-medium border-0 shadow-none shrink-0 focus:ring-1',
                                                            task.status === 'todo'        && 'bg-muted text-muted-foreground',
                                                            task.status === 'in_progress' && 'bg-warning/10 text-warning-foreground',
                                                            task.status === 'review'      && 'bg-primary/10 text-primary',
                                                            task.status === 'done'        && 'bg-success/10 text-success-foreground',
                                                        )}>
                                                            <SelectValue />
                                                        </SelectTrigger>
                                                        <SelectContent>
                                                            <SelectItem value="todo">To Do</SelectItem>
                                                            <SelectItem value="in_progress">In Progress</SelectItem>
                                                            <SelectItem value="review">Review</SelectItem>
                                                            <SelectItem value="done">Done</SelectItem>
                                                        </SelectContent>
                                                    </Select>
                                                    <div className="flex items-center gap-1 shrink-0">
                                                        {canEditTask && (
                                                        <button
                                                            type="button"
                                                            className="flex items-center justify-center h-7 w-7 rounded-md border border-border hover:bg-muted transition-colors"
                                                            title="Edit task"
                                                            onClick={() => openEditTask(task)}
                                                        >
                                                            <Pencil className="h-3.5 w-3.5" />
                                                        </button>
                                                        )}
                                                        {canDeleteTask && (
                                                        <button
                                                            type="button"
                                                            className="flex items-center justify-center h-7 w-7 rounded-md border border-border hover:bg-destructive/10 hover:text-destructive hover:border-destructive/30 transition-colors"
                                                            title="Delete task"
                                                            onClick={() => deleteTask(task)}
                                                        >
                                                            <Trash2 className="h-3.5 w-3.5" />
                                                        </button>
                                                        )}
                                                    </div>
                                                </div>
                                            ))}
                                        </div>
                                    </CardContent>
                                </Card>
                            );
                        })
                    )}
                </div>
            )}

            {tab === 'billing' && (
                <Card className="surface-card">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <div>
                            <CardTitle className="text-base tracking-tight flex items-center gap-2">
                                <Receipt className="h-4 w-4" /> Invoices
                            </CardTitle>
                            {(matter.invoices?.length ?? 0) > 0 && (
                                <p className="text-xs text-muted-foreground mt-0.5">
                                    {matter.invoices.length} invoices · {formatCurrency(totalInvoiced)} total · {formatCurrency(totalOutstanding)} outstanding
                                </p>
                            )}
                        </div>
                        <div className="flex items-center gap-2">
                            {canAddTask && (
                                <Button size="sm" variant="outline" type="button" onClick={openFeeReminder} title="Create a follow-up task to chase outstanding fees">
                                    <CalendarClock className="h-3.5 w-3.5 mr-1" />
                                    Set fee reminder
                                </Button>
                            )}
                            {canRaiseDraft && (
                                <div className="flex items-center gap-2">
                                    <Button size="sm" variant="outline" asChild>
                                        <Link href={`/billing/create?matter_id=${matter.id}`}>Custom</Link>
                                    </Button>
                                    <Button size="sm" type="button" onClick={() => {
                                        if (confirm('Prepare a draft invoice from the unbilled time and disbursements on this matter? Nothing is numbered or emailed.')) {
                                            router.post(`/matters/${matter.id}/invoices/draft`);
                                        }
                                    }}>
                                        <Plus className="h-3.5 w-3.5 mr-1" />
                                        Create invoice
                                    </Button>
                                </div>
                            )}
                        </div>
                    </CardHeader>
                    <CardContent className="p-0">
                        {matter.invoices?.length ? (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableHeaderRow>
                                            <TableHead>Invoice #</TableHead>
                                            <TableHead className="hidden md:table-cell">Date</TableHead>
                                            <TableHead className="hidden lg:table-cell">Due</TableHead>
                                            <TableHead className="text-right">Total</TableHead>
                                            <TableHead className="text-right hidden md:table-cell">Paid</TableHead>
                                            <TableHead>Status</TableHead>
                                            <TableHead className="w-8" />
                                        </TableHeaderRow>
                                    </TableHeader>
                                    <TableBody>
                                        {matter.invoices.map((inv: any) => (
                                            <TableRow key={inv.id}>
                                                <TableCell className="font-medium">{inv.invoice_number || 'Draft'}</TableCell>
                                                <TableCell className="text-muted-foreground hidden md:table-cell">{formatDate(inv.created_at)}</TableCell>
                                                <TableCell className={cn('hidden lg:table-cell', inv.status === 'sent' && isOverdueDate(inv.due_date) ? 'text-destructive font-medium' : 'text-muted-foreground')}>
                                                    {formatDate(inv.due_date)}
                                                </TableCell>
                                                <TableCell className="text-right font-semibold tabular-nums">{formatCurrency(Number(inv.total))}</TableCell>
                                                <TableCell className="text-right text-success tabular-nums hidden md:table-cell">
                                                    {formatCurrency(Number(inv.amount_paid || 0))}
                                                </TableCell>
                                                <TableCell>
                                                    <Badge variant={inv.status === 'paid' ? 'success' : inv.status === 'sent' || inv.status === 'partial' ? 'warning' : 'secondary'} className="text-xs">
                                                        {{ draft: 'Draft', approved: 'Approved', sent: 'Sent', partial: 'Part paid', paid: 'Paid', cancelled: 'Cancelled', written_off: 'Written off', credited: 'Credited' }[inv.status as string] || inv.status}
                                                    </Badge>
                                                </TableCell>
                                                <TableCell>
                                                    <Link href={`/billing/${inv.id}`} className="text-muted-foreground hover:text-primary transition-colors">
                                                        <ExternalLink className="h-3.5 w-3.5" />
                                                    </Link>
                                                </TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        ) : (
                            <div className="px-6 py-10 text-center text-sm text-muted-foreground">
                                <PoundSterling className="h-8 w-8 mx-auto mb-2 text-muted-foreground/30" />
                                No invoices yet.
                                {canRaiseDraft && (
                                <div className="mt-3">
                                    <Button size="sm" type="button" onClick={() => {
                                        if (confirm('Prepare a draft invoice from the unbilled time and disbursements on this matter? Nothing is numbered or emailed.')) {
                                            router.post(`/matters/${matter.id}/invoices/draft`);
                                        }
                                    }}>Create invoice</Button>
                                </div>
                                )}
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}

            <Dialog open={feeReminderOpen} onOpenChange={setFeeReminderOpen}>
                <DialogContent className="sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle className="text-base">Set fee reminder</DialogTitle>
                        <DialogDescription className="text-sm">
                            Creates a follow-up task “Chase outstanding fees” linked to this matter,
                            assigned to {(matter.responsible_user as any)?.full_name ?? 'the responsible user'}.
                            It appears on the dashboard, calendar and Tasks page, with the usual
                            due-tomorrow and overdue notifications — no extra setup.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2">
                        <Label htmlFor="fee-reminder-date" className="text-xs">Remind me on</Label>
                        <Input
                            id="fee-reminder-date"
                            type="date"
                            value={feeReminderDate}
                            min={new Date().toISOString().slice(0, 10)}
                            onChange={(e) => setFeeReminderDate(e.target.value)}
                        />
                        <p className="text-xs text-muted-foreground">Defaults to 28 days from today — adjust as needed.</p>
                        {feeReminderError && <p className="text-xs text-destructive">{feeReminderError}</p>}
                    </div>
                    <DialogFooter>
                        <Button variant="outline" type="button" onClick={() => setFeeReminderOpen(false)} disabled={feeReminderSaving}>
                            Cancel
                        </Button>
                        <Button type="button" onClick={saveFeeReminder} disabled={feeReminderSaving || !feeReminderDate}>
                            {feeReminderSaving ? 'Setting…' : 'Set reminder'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {tab === 'account' && (
                <Card className="surface-card">
                    <CardHeader className="flex flex-row items-center justify-between pb-3">
                        <div>
                            <CardTitle className="text-base tracking-tight flex flex-wrap items-center gap-2">
                                <Wallet className="h-4 w-4" /> Client Account
                                <AccountBadges accounts={['client', 'office']} />
                            </CardTitle>
                            <p className="text-xs text-muted-foreground mt-0.5">
                                Current balance: <span className={cn('font-semibold', trustBalance >= 0 ? 'text-success' : 'text-destructive')}>
                                    {formatCurrency(trustBalance)}
                                </span>
                            </p>
                        </div>
                        <div className="flex items-center gap-2">
                            {ledgerBalances && (
                                <>
                                    <span
                                        title="Client ledger balance"
                                        aria-label={`Client ledger balance ${ledgerBalances.client}`}
                                        className="inline-flex items-center gap-1 rounded-full border border-emerald-200 bg-emerald-50 px-2.5 py-1 text-xs font-semibold tabular-nums text-emerald-700"
                                    >
                                        Client {formatCurrency(parseFloat(ledgerBalances.client))} {parseFloat(ledgerBalances.client) < 0 ? 'DR' : 'CR'}
                                    </span>
                                    <span
                                        title="Office ledger balance"
                                        aria-label={`Office ledger balance ${ledgerBalances.office}`}
                                        className={cn(
                                            'inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-xs font-semibold tabular-nums',
                                            parseFloat(ledgerBalances.office) < 0
                                                ? 'border-emerald-200 bg-emerald-50 text-emerald-700'
                                                : 'border-amber-200 bg-amber-50 text-amber-800',
                                        )}
                                    >
                                        Office {formatCurrency(Math.abs(parseFloat(ledgerBalances.office)))} {parseFloat(ledgerBalances.office) < 0 ? 'CR' : 'DR'}
                                    </span>
                                </>
                            )}
                            <Link href="/accounts" className="text-xs text-primary hover:underline">All accounts</Link>
                        </div>
                    </CardHeader>
                    <CardContent className="p-0">
                        {matter.trust_entries?.length ? (
                            <div className="overflow-x-auto">
                                <Table>
                                    <TableHeader>
                                        <TableHeaderRow>
                                            <TableHead>Date</TableHead>
                                            <TableHead>Type</TableHead>
                                            <TableHead>Description</TableHead>
                                            <TableHead className="text-right">Amount</TableHead>
                                            <TableHead className="text-right">Balance</TableHead>
                                        </TableHeaderRow>
                                    </TableHeader>
                                    <TableBody>
                                        {matter.trust_entries.map((te: any) => (
                                            <TableRow key={te.id}>
                                                <TableCell className="text-muted-foreground whitespace-nowrap">{formatDate(te.date)}</TableCell>
                                                <TableCell>
                                                    <span className={cn('text-xs px-2 py-0.5 rounded-full font-medium',
                                                        te.type === 'receipt' ? 'bg-success/10 text-success' : 'bg-warning/10 text-warning')}>
                                                        {te.type.replace(/_/g, ' ')}
                                                    </span>
                                                </TableCell>
                                                <TableCell className="text-muted-foreground">{te.description || '—'}</TableCell>
                                                <TableCell className={cn('text-right font-semibold tabular-nums', te.type === 'receipt' ? 'text-success' : 'text-warning')}>
                                                    {te.type === 'receipt' ? '+' : '-'}{formatCurrency(Math.abs(te.amount || 0))}
                                                </TableCell>
                                                <TableCell className="text-right tabular-nums">{formatCurrency(te.balance_after || 0)}</TableCell>
                                            </TableRow>
                                        ))}
                                    </TableBody>
                                </Table>
                            </div>
                        ) : (
                            <div className="px-6 py-10 text-center text-sm text-muted-foreground">
                                <Wallet className="h-8 w-8 mx-auto mb-2 text-muted-foreground/30" />
                                No account transactions yet.
                            </div>
                        )}
                    </CardContent>
                </Card>
            )}
                </div>

                {/* Right Details Sidebar — sticky, clean professional */}
                <div className="space-y-4 lg:sticky lg:top-6 self-start">
                    {/* Matter Details */}
                    <Card className="rounded-[12px] border border-border/60 bg-card shadow-sm overflow-hidden">
                        <div className="px-5 py-2.5 border-b border-border/60 bg-muted/[0.12] flex items-center gap-2">
                            <span className="flex h-6 w-6 items-center justify-center rounded-[8px] bg-[#007A78] text-white shrink-0"><FileText className="h-3.5 w-3.5" /></span>
                            <h3 className="text-xs font-bold uppercase tracking-widest text-muted-foreground">Matter Details</h3>
                        </div>
                        <div className="px-5 py-2">
                            <div className="divide-y divide-border/40">
                                {/* Responsible User */}
                                <div className="flex gap-2.5 py-2.5">
                                    {matter.responsible_user ? (
                                        <UserAvatar user={matter.responsible_user} className="h-8 w-8" />
                                    ) : (
                                        <span className="flex h-8 w-8 items-center justify-center rounded-[8px] bg-slate-50 border border-border/60 shrink-0">
                                            <Users className="h-3.5 w-3.5 text-slate-600" />
                                        </span>
                                    )}
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground">Responsible</p>
                                        {matter.responsible_user ? (
                                            <>
                                                <p className="text-sm font-semibold text-foreground truncate">{shortName(matter.responsible_user.full_name)}</p>
                                                <p className="text-xs text-muted-foreground truncate">{matter.responsible_user.email}</p>
                                            </>
                                        ) : (
                                            <p className="text-sm text-muted-foreground italic">Unassigned</p>
                                        )}
                                    </div>
                                </div>

                                {/* Opened */}
                                {matter.opened_at && (
                                    <div className="flex gap-2.5 py-2.5">
                                        <span className="flex h-8 w-8 items-center justify-center rounded-[8px] bg-emerald-50 border border-emerald-100 shrink-0">
                                            <Calendar className="h-3.5 w-3.5 text-emerald-600" />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <div className="flex items-center justify-between gap-2">
                                                <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground">Opened</p>
                                                {canEditDates && (
                                                    <button
                                                        type="button"
                                                        onClick={openOpenedDialog}
                                                        className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                                    >
                                                        <Pencil className="h-3 w-3" />
                                                        Edit
                                                    </button>
                                                )}
                                            </div>
                                            <p className="text-sm font-semibold text-foreground">{formatDate(matter.opened_at)}</p>
                                        </div>
                                    </div>
                                )}

                                {/* Hearing — date + time */}
                                <div className="flex gap-2.5 py-2.5">
                                    <span className="flex h-8 w-8 items-center justify-center rounded-[8px] bg-sky-50 border border-sky-100 shrink-0">
                                        <Gavel className="h-3.5 w-3.5 text-sky-700" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <div className="flex items-center justify-between gap-2">
                                            <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground">Hearing</p>
                                            {canEditDates && (
                                            <button
                                                type="button"
                                                onClick={openHearingDialog}
                                                className="inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                            >
                                                <Pencil className="h-3 w-3" />
                                                {(matter as any).hearing_date ? 'Edit' : 'Add hearing'}
                                            </button>
                                            )}
                                        </div>
                                        {(matter as any).hearing_date ? (() => {
                                            const range = formatHearingRange((matter as any).hearing_date, (matter as any).hearing_end);
                                            if (!range.multiDay) {
                                                return (
                                                    <p className="text-sm font-semibold tabular-nums text-foreground">
                                                        {formatDate((matter as any).hearing_date)}
                                                        {splitDateTime((matter as any).hearing_date)[1] && (
                                                            <span className="ml-1.5 font-normal text-muted-foreground">{splitDateTime((matter as any).hearing_date)[1]}</span>
                                                        )}
                                                    </p>
                                                );
                                            }
                                            return (
                                                <div>
                                                    <p className="text-sm font-semibold tabular-nums text-foreground" title={range.full}>
                                                        {range.compact}
                                                        <span className="ml-1.5 font-medium text-primary">
                                                            · {range.courtDays} court day{(range.courtDays ?? 0) === 1 ? '' : 's'}
                                                        </span>
                                                    </p>
                                                    <p className="text-xs font-normal text-muted-foreground mt-0.5">{range.full}</p>
                                                </div>
                                            );
                                        })() : (
                                            <p className="text-sm italic text-muted-foreground">No hearing set</p>
                                        )}
                                        {totalHearings > 1 && (
                                            <button
                                                type="button"
                                                onClick={openHearingsModal}
                                                className="mt-1.5 inline-flex items-center gap-1 text-xs font-medium text-primary hover:underline"
                                            >
                                                <Calendar className="h-3 w-3" />
                                                View all {totalHearings} hearings
                                            </button>
                                        )}
                                    </div>
                                </div>

                                {/* Priority */}
                                <div className="flex gap-2.5 py-2.5">
                                    <span className="flex h-8 w-8 items-center justify-center rounded-[8px] bg-background border border-border/60 shrink-0">
                                        <Flag className="h-3.5 w-3.5 text-muted-foreground" />
                                    </span>
                                    <div className="min-w-0 flex-1 flex items-center justify-between gap-3">
                                        <div>
                                            <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground">Priority</p>
                                            <p className="text-sm font-semibold text-foreground">{MATTER_PRIORITY_LABELS[(matter as any).priority ?? 'medium']}</p>
                                        </div>
                                        <span className={cn('inline-flex rounded-full px-2.5 py-1 text-xs font-semibold border', MATTER_PRIORITY_STYLES[(matter as any).priority ?? 'medium'])}>{MATTER_PRIORITY_LABELS[(matter as any).priority ?? 'medium']}</span>
                                    </div>
                                </div>

                                {/* Reference */}
                                <div className="flex gap-2.5 py-2.5">
                                    <span className="flex h-8 w-8 items-center justify-center rounded-[8px] bg-slate-50 border border-border/60 shrink-0">
                                        <FileText className="h-3.5 w-3.5 text-slate-600" />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground">Reference</p>
                                        <p className="font-mono text-sm font-bold text-foreground tabular-nums truncate">{matter.matter_number}</p>
                                    </div>
                                </div>

                                {/* Practice Area */}
                                {matter.practice_area && (
                                    <div className="flex gap-2.5 py-2.5">
                                        <span className="flex h-8 w-8 items-center justify-center rounded-[8px] bg-amber-50 border border-amber-100 shrink-0">
                                            <Gavel className="h-3.5 w-3.5 text-amber-600" />
                                        </span>
                                        <div className="min-w-0 flex-1">
                                            <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground">Practice Area</p>
                                            <p className="text-sm font-semibold text-foreground">
                                                {matter.practice_area === 'custom' ? (((matter as any).custom_fields?.custom_practice_area) ?? 'Custom') : (PRACTICE_AREA_LABELS[matter.practice_area] ?? matter.practice_area)}
                                            </p>
                                        </div>
                                    </div>
                                )}
                            </div>
                        </div>
                    </Card>

                    {/* Money totals. The Billing and Account tabs show the same figures in full. */}
                    {viewFinancial && (
                        <CollapsiblePanel className="mb-0">
                        <Card className="rounded-[12px] border border-border/60 bg-card shadow-sm overflow-hidden">
                            <div className="px-5 py-3.5 border-b border-border/60 bg-muted/[0.12] flex items-center gap-2">
                                <span className="flex h-7 w-7 items-center justify-center rounded-[8px] bg-[#007A78] text-white shrink-0"><Wallet className="h-3.5 w-3.5" /></span>
                                <h3 className="text-xs font-bold uppercase tracking-widest text-muted-foreground">Financial</h3>
                            </div>
                            <div className="p-2">
                                {[
                                    { label: 'Unbilled Time', value: formatCurrency(matter.unbilled_time_value || 0), icon: Clock, bg: 'bg-amber-50', border: 'border-amber-100', color: 'text-amber-600' },
                                    { label: 'Total Invoiced', value: formatCurrency(totalInvoiced), icon: Receipt, bg: 'bg-blue-50', border: 'border-blue-100', color: 'text-blue-600' },
                                    { label: 'Total Paid', value: formatCurrency(totalPaid), icon: Wallet, bg: 'bg-emerald-50', border: 'border-emerald-100', color: 'text-emerald-600' },
                                    { label: 'Outstanding', value: formatCurrency(totalOutstanding), icon: TrendingUp, bg: 'bg-orange-50', border: 'border-orange-100', color: 'text-orange-600' },
                                    { label: 'Account Balance', value: formatCurrency(trustBalance), icon: Landmark, bg: 'bg-violet-50', border: 'border-violet-100', color: 'text-violet-600' },
                                ].map((item) => (
                                    <div key={item.label} className="flex items-center justify-between gap-3 px-3 py-3 rounded-[10px] hover:bg-muted/20 transition-colors">
                                        <div className="flex items-center gap-2.5 min-w-0">
                                            <span className={cn('flex h-8 w-8 items-center justify-center rounded-[8px] border shrink-0', item.bg, item.border)}>
                                                <item.icon className={cn('h-3.5 w-3.5', item.color)} />
                                            </span>
                                            <span className="text-sm font-medium text-muted-foreground truncate">{item.label}</span>
                                        </div>
                                        <span className="text-sm font-bold tabular-nums text-foreground shrink-0">{item.value}</span>
                                    </div>
                                ))}
                            </div>
                        </Card>
                        </CollapsiblePanel>
                    )}

                    {/* People */}
                    <Card className="rounded-[12px] border border-border/60 bg-card shadow-sm overflow-hidden">
                        <div className="px-5 py-3.5 border-b border-border/60 bg-muted/[0.12] flex items-center gap-2">
                            <span className="flex h-7 w-7 items-center justify-center rounded-[8px] bg-[#007A78] text-white shrink-0"><Users className="h-3.5 w-3.5" /></span>
                            <h3 className="text-xs font-bold uppercase tracking-widest text-muted-foreground">People</h3>
                        </div>
                        <CardContent className="p-5 space-y-4">
                            {matter.responsible_user && (
                                <div>
                                    <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground mb-2">Responsible User</p>
                                    <div className="flex items-center gap-3">
                                        <UserAvatar user={matter.responsible_user} className="h-9 w-9" fallbackClassName="bg-[#007A78] text-white text-sm font-bold" />
                                        <div className="min-w-0">
                                            <p className="text-sm font-semibold text-foreground truncate">{shortName(matter.responsible_user.full_name)}</p>
                                            <p className="text-xs text-muted-foreground truncate">{matter.responsible_user.email}</p>
                                        </div>
                                    </div>
                                </div>
                            )}
                            {matter.contacts && matter.contacts.length > 0 && (
                                <>
                                    {matter.responsible_user && <Separator className="bg-border/60" />}
                                    <div>
                                        <p className="text-[11px] font-semibold uppercase tracking-widest text-muted-foreground mb-3">Clients &amp; Parties</p>
                                        <div className="space-y-2">
                                            {matter.contacts.map((contact: any) => (
                                                <Link key={contact.id} href={`/contacts/${contact.id}`}
                                                    className="flex items-center gap-3 group p-2 -mx-2 rounded-[10px] hover:bg-muted/40 transition-colors">
                                                    <span className="h-8 w-8 rounded-full bg-muted text-muted-foreground text-xs font-bold flex items-center justify-center shrink-0 group-hover:bg-[#007A78] group-hover:text-white transition-colors">
                                                        {(contact.full_name || contact.name)[0].toUpperCase()}
                                                    </span>
                                                    <div className="min-w-0 flex-1">
                                                        <p className="text-sm font-semibold group-hover:text-[#007A78] transition-colors truncate">{contact.full_name || contact.name}</p>
                                                        <p className="text-xs text-muted-foreground capitalize">
                                                            {contact.reference ? `${contact.reference} · ` : ''}{(contact.pivot?.role || 'client').replace(/_/g, ' ')}
                                                        </p>
                                                    </div>
                                                    <ExternalLink className="h-3.5 w-3.5 text-muted-foreground/30 group-hover:text-[#007A78] transition-colors shrink-0" />
                                                </Link>
                                            ))}
                                        </div>
                                    </div>
                                </>
                            )}
                            {!matter.responsible_user && (!matter.contacts || matter.contacts.length === 0) && (
                                <p className="text-sm text-muted-foreground italic">No people assigned</p>
                            )}
                        </CardContent>
                    </Card>

                    {/* Recent Invoices — in right col for quick access */}
                    <Card className="rounded-[12px] border border-border/60 bg-card shadow-sm overflow-hidden">
                        <div className="px-5 py-3.5 border-b border-border/60 bg-muted/[0.12] flex items-center justify-between">
                            <div className="flex items-center gap-2">
                                <span className="flex h-7 w-7 items-center justify-center rounded-[8px] bg-[#007A78] text-white shrink-0"><Receipt className="h-3.5 w-3.5" /></span>
                                <h3 className="text-xs font-bold uppercase tracking-widest text-muted-foreground">Recent Invoices</h3>
                            </div>
                            {canRaiseDraft && (
                            <button type="button" className="text-xs font-semibold text-[#007A78] hover:underline" onClick={() => {
                                if (confirm('Prepare a draft invoice from the unbilled time and disbursements on this matter? Nothing is numbered or emailed.')) {
                                    router.post(`/matters/${matter.id}/invoices/draft`);
                                }
                            }}>
                                + Create
                            </button>
                            )}
                        </div>
                        <CardContent className="p-0">
                            {!matter.invoices?.length ? (
                                <div className="px-5 py-8 text-center">
                                    <div className="mx-auto flex h-9 w-9 items-center justify-center rounded-full bg-muted mb-2"><PoundSterling className="h-4 w-4 text-muted-foreground/40" /></div>
                                    <p className="text-sm font-medium text-foreground">No invoices yet</p>
                                    <p className="text-xs text-muted-foreground mt-1">Create the first invoice</p>
                                </div>
                            ) : (
                                <div className="divide-y divide-border/40">
                                    {matter.invoices.slice(0, 5).map((inv: any) => (
                                        <Link key={inv.id} href={`/billing/${inv.id}`}
                                            className="px-5 py-2.5 flex items-center justify-between hover:bg-muted/20 transition-colors group">
                                            <div className="min-w-0">
                                                <p className="text-sm font-semibold group-hover:text-[#007A78] transition-colors truncate">{inv.invoice_number}</p>
                                                <p className="text-xs text-muted-foreground mt-0.5">{formatDate(inv.created_at)}</p>
                                            </div>
                                            <div className="text-right shrink-0 ml-3">
                                                <p className="text-sm font-bold tabular-nums">{formatCurrency(Number(inv.total))}</p>
                                                <Badge variant={inv.status === 'paid' ? 'success' : inv.status === 'sent' ? 'warning' : 'secondary'}
                                                    className="text-xs capitalize rounded-full mt-1">{inv.status}</Badge>
                                            </div>
                                        </Link>
                                    ))}
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>

            {/* Modals */}
            <Dialog open={noteModalOpen} onOpenChange={setNoteModalOpen}>
                <DialogContent className="sm:max-w-4xl">
                    <DialogHeader>
                        <DialogTitle>{editingNote ? 'Edit note' : 'Add note'}</DialogTitle>
                        <DialogDescription>
                            {editingNote ? 'Update this note.' : 'Record a note for this matter.'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3">
                        <Label className="text-sm font-medium">Note *</Label>
                        <Textarea
                            value={noteBody}
                            onChange={(e) => setNoteBody(e.target.value)}
                            rows={18}
                            className="min-h-[380px] max-h-[55vh] resize-y overflow-y-auto text-base leading-relaxed"
                            placeholder="Type your note here…"
                        />
                        {noteError && <p className="text-sm text-destructive">{noteError}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => { setNoteModalOpen(false); setEditingNote(null); }} disabled={noteSaving}>Cancel</Button>
                        <Button type="button" onClick={saveNote} disabled={noteSaving || !noteBody.trim()}>
                            {noteSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={timeModalOpen} onOpenChange={setTimeModalOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editingTimeEntry ? 'Edit time entry' : 'Log time'}</DialogTitle>
                        <DialogDescription>{editingTimeEntry ? 'Update this time entry.' : 'Add a time entry to this matter.'}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Date *</Label>
                                <Input type="date" className="h-11" value={timeForm.date} onChange={(e) => setTimeForm((p) => ({ ...p, date: e.target.value }))} />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Minutes *</Label>
                                <Input type="number" className="h-11" value={timeForm.duration_minutes} onChange={(e) => setTimeForm((p) => ({ ...p, duration_minutes: e.target.value }))} />
                            </div>
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Rate (per hour)</Label>
                                <Input type="number" className="h-11" value={timeForm.rate} onChange={(e) => setTimeForm((p) => ({ ...p, rate: e.target.value }))} placeholder="Leave empty to use your default" />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Billable</Label>
                                <Select value={timeForm.billable ? '1' : '0'} onValueChange={(v) => setTimeForm((p) => ({ ...p, billable: v === '1' }))}>
                                    <SelectTrigger className="h-11"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="1">Yes</SelectItem>
                                        <SelectItem value="0">No</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        <div className="space-y-2">
                            <Label className="text-sm font-medium">Description</Label>
                            <Textarea value={timeForm.description} onChange={(e) => setTimeForm((p) => ({ ...p, description: e.target.value }))} rows={3} className="resize-none" />
                        </div>
                        {timeError && <p className="text-sm text-destructive">{timeError}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setTimeModalOpen(false)} disabled={timeSaving}>Cancel</Button>
                        <Button type="button" onClick={saveTime} disabled={timeSaving}> {timeSaving ? 'Saving…' : 'Save'} </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={expenseModalOpen} onOpenChange={setExpenseModalOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editingExpense ? 'Edit disbursement' : 'Add disbursement'}</DialogTitle>
                        <DialogDescription>
                            {editingExpense ? 'Update this disbursement.' : 'Add a disbursement to this matter.'}
                        </DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Date *</Label>
                                <Input type="date" className="h-11" value={expenseForm.date} onChange={(e) => setExpenseForm((p) => ({ ...p, date: e.target.value }))} />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Amount *</Label>
                                <Input type="number" min="0" step="0.01" className="h-11" value={expenseForm.amount} onChange={(e) => setExpenseForm((p) => ({ ...p, amount: e.target.value }))} />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">
                                    VAT <span className="font-normal text-muted-foreground">(optional)</span>
                                </Label>
                                <Input
                                    type="number"
                                    min="0"
                                    step="0.01"
                                    className="h-11"
                                    placeholder="0.00"
                                    value={expenseForm.vat_amount}
                                    onChange={(e) => setExpenseForm((p) => ({ ...p, vat_amount: e.target.value }))}
                                />
                            </div>
                        </div>
                        <label className="flex items-start gap-3 rounded-lg border p-3">
                            <input
                                type="checkbox"
                                className="mt-0.5 h-4 w-4 rounded accent-primary"
                                checked={expenseForm.vatable}
                                onChange={(e) => setExpenseForm((p) => ({ ...p, vatable: e.target.checked }))}
                            />
                            <span>
                                <span className="text-sm font-medium">VAT applies when this is billed</span>
                                <span className="mt-1 block text-xs text-muted-foreground">Tick this for a disbursement that should have VAT added on the invoice. Leave it unticked for court fees and other items with no VAT. The amount above stays as you entered it.</span>
                            </span>
                        </label>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Supplier</Label>
                                <Input className="h-11" value={expenseForm.vendor} onChange={(e) => setExpenseForm((p) => ({ ...p, vendor: e.target.value }))} />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Category</Label>
                                <Select
                                    value={expenseForm.category || 'none'}
                                    onValueChange={(v) => setExpenseForm((p) => ({ ...p, category: v === 'none' ? '' : v }))}
                                >
                                    <SelectTrigger className="h-11"><SelectValue placeholder="Select a category" /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">No category</SelectItem>
                                        {EXPENSE_CATEGORIES.map((c) => (
                                            <SelectItem key={c.value} value={c.value}>{c.label}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Billable</Label>
                                <Select value={expenseForm.billable ? '1' : '0'} onValueChange={(v) => setExpenseForm((p) => ({ ...p, billable: v === '1' }))}>
                                    <SelectTrigger className="h-11"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="1">Yes</SelectItem>
                                        <SelectItem value="0">No</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Description *</Label>
                                <Input className="h-11" value={expenseForm.description} onChange={(e) => setExpenseForm((p) => ({ ...p, description: e.target.value }))} />
                            </div>
                        </div>
                        {expenseError && <p className="text-sm text-destructive">{expenseError}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setExpenseModalOpen(false)} disabled={expenseSaving}>Cancel</Button>
                        <Button type="button" onClick={saveExpense} disabled={expenseSaving || !expenseForm.description.trim() || !expenseForm.amount}> {expenseSaving ? 'Saving…' : 'Save'} </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={taskModalOpen} onOpenChange={setTaskModalOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>{editingTask ? 'Edit Task' : 'Add Task'}</DialogTitle>
                        <DialogDescription>{editingTask ? 'Update the task details.' : 'Create a task for this matter.'}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label className="text-sm font-medium">Title *</Label>
                            <Input className="h-11" value={taskForm.title} onChange={(e) => setTaskForm((p) => ({ ...p, title: e.target.value }))} />
                        </div>
                        <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Due Date</Label>
                                <Input type="date" className="h-11" value={taskForm.due_date} onChange={(e) => setTaskForm((p) => ({ ...p, due_date: e.target.value }))} />
                            </div>
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Priority</Label>
                                <Select value={taskForm.priority} onValueChange={(v) => setTaskForm((p) => ({ ...p, priority: v }))}>
                                    <SelectTrigger className="h-11"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="high">High</SelectItem>
                                        <SelectItem value="medium">Medium</SelectItem>
                                        <SelectItem value="low">Low</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        </div>
                        {editingTask && (
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Status</Label>
                                <Select value={editingTask.status} onValueChange={(v) => setEditingTask((p: any) => ({ ...p, status: v }))}>
                                    <SelectTrigger className="h-11"><SelectValue /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="todo">To Do</SelectItem>
                                        <SelectItem value="in_progress">In Progress</SelectItem>
                                        <SelectItem value="review">Review</SelectItem>
                                        <SelectItem value="done">Done</SelectItem>
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        {users.length > 0 && (
                            <div className="space-y-2">
                                <Label className="text-sm font-medium">Assignee</Label>
                                <Select value={taskForm.assignee_id || '_none'} onValueChange={(v) => setTaskForm((p) => ({ ...p, assignee_id: v === '_none' ? '' : v }))}>
                                    <SelectTrigger className="h-11"><SelectValue placeholder="Unassigned" /></SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="_none">Unassigned</SelectItem>
                                        {users.map((u) => (
                                            <SelectItem key={u.id} value={u.id}>{u.full_name}</SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                            </div>
                        )}
                        <div className="space-y-2">
                            <Label className="text-sm font-medium">Description</Label>
                            <Textarea rows={3} className="resize-none" value={taskForm.description} onChange={(e) => setTaskForm((p) => ({ ...p, description: e.target.value }))} />
                        </div>
                        {taskError && <p className="text-sm text-destructive">{taskError}</p>}
                    </div>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setTaskModalOpen(false)} disabled={taskSaving}>Cancel</Button>
                        <Button type="button" onClick={saveTask} disabled={taskSaving || !taskForm.title.trim()}>
                            {taskSaving ? 'Saving…' : (editingTask ? 'Update Task' : 'Add Task')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={docModalOpen} onOpenChange={setDocModalOpen}>
                <DialogContent className="rounded-2xl p-0 gap-0 overflow-hidden flex flex-col max-h-[85vh] sm:max-w-lg">
                    <DialogHeader className="px-6 pt-6 pb-4 shrink-0">
                        <DialogTitle>Upload documents</DialogTitle>
                        <DialogDescription>Files go into <span className="font-medium text-foreground">{_baseFolder}</span>. Type a name to create a subfolder.</DialogDescription>
                    </DialogHeader>
                    <div className="overflow-y-auto px-6 pb-4 space-y-4 max-h-[60vh]">
                        {/* Styled drop-zone file input */}
                        <div className="space-y-2">
                            <Label className="text-sm font-medium">
                                Files * <span className="text-muted-foreground font-normal">(max 100 MB each)</span>
                            </Label>
                            <label
                                className={`flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed px-4 py-6 text-center transition-all cursor-pointer ${modalDropActive ? 'border-primary bg-primary/10' : 'border-primary/30 bg-primary/[0.03] hover:border-primary/60 hover:bg-primary/[0.06]'}`}
                                onDragEnter={(event) => { event.preventDefault(); setModalDropActive(true); }}
                                onDragOver={(event) => { event.preventDefault(); setModalDropActive(true); }}
                                onDragLeave={(event) => { event.preventDefault(); setModalDropActive(false); }}
                                onDrop={(event) => {
                                    event.preventDefault();
                                    setModalDropActive(false);
                                    handleDocFilesChosen(event.dataTransfer.files);
                                }}
                            >
                                <div className="flex h-10 w-10 items-center justify-center rounded-xl bg-primary/10">
                                    <Upload className="h-5 w-5 text-primary" />
                                </div>
                                <div>
                                    <p className="text-sm font-semibold text-foreground">
                                        {docUploadQueue.total > 0 || pendingDocs.length > 0 ? 'Add more files' : 'Click to browse files'}
                                    </p>
                                    <p className="mt-0.5 text-xs text-muted-foreground">or drag and drop</p>
                                </div>
                                <Input
                                    ref={docFileRef}
                                    type="file"
                                    multiple
                                    onChange={(e) => handleDocFilesChosen(e.target.files)}
                                    className="hidden"
                                />
                            </label>
                        </div>

                        {/* Folder */}
                        <div className="space-y-2">
                            <Label className="text-sm font-medium">Folder</Label>
                            <Input
                                placeholder={`${_baseFolder} (default) or ${_baseFolder}/Subfolder`}
                                value={docFolder}
                                onChange={(e) => setDocFolder(e.target.value)}
                                className="h-10"
                            />
                            {(() => {
                                const raw = docFolder.trim();
                                if (!raw || raw === _baseFolder) return <p className="text-xs text-muted-foreground">Files will save to <span className="font-mono">{_baseFolder}</span>.</p>;
                                const isNested = raw.startsWith(_baseFolder + '/');
                                return isNested
                                    ? <p className="text-xs text-muted-foreground">Will save inside <span className="font-mono">{raw}</span>.</p>
                                    : <p className="text-xs text-primary font-medium">Will be created as: <span className="font-mono">{_baseFolder}/{raw}</span></p>;
                            })()}
                            {docExistingFolders.length > 0 && (
                                <div className="flex flex-wrap gap-1.5 pt-1">
                                    {docExistingFolders.map((f) => (
                                        <button
                                            key={f}
                                            type="button"
                                            onClick={() => setDocFolder(f)}
                                            className={cn(
                                                'px-2.5 py-1 rounded-full border text-xs font-medium transition-colors',
                                                docFolder === f
                                                    ? 'bg-primary text-primary-foreground border-primary'
                                                    : 'bg-muted hover:bg-muted/80 border-border/60',
                                            )}
                                        >
                                            {f}
                                        </button>
                                    ))}
                                </div>
                            )}
                        </div>

                        <label className={cn('flex items-center gap-2', docUploadQueue.total > 0 ? 'cursor-not-allowed opacity-60' : 'cursor-pointer')}>
                            <input
                                type="checkbox"
                                className="h-4 w-4 rounded border-border accent-primary"
                                checked={docClientVisible}
                                disabled={docUploadQueue.total > 0}
                                onChange={(e) => setDocClientVisible(e.target.checked)}
                            />
                            <span className="text-sm font-medium">Visible to client</span>
                        </label>

                        <SuggestedDocumentNames
                            matterNumber={matter.matter_number}
                            items={pendingDocs}
                            onChange={setPendingDocs}
                        />

                        <UploadQueueList
                            items={docUploadQueue.items}
                            overallProgress={docUploadQueue.overallProgress}
                            succeeded={docUploadQueue.succeeded}
                            total={docUploadQueue.total}
                            isUploading={docUploadQueue.isUploading}
                            onRetry={docUploadQueue.retry}
                            onRemove={docUploadQueue.removeItem}
                        />
                    </div>
                    <DialogFooter className="px-6 py-4 border-t bg-muted/20 shrink-0">
                        {pendingDocs.length > 0 && (
                            <Button type="button" onClick={uploadNamedDocuments} disabled={docUploadQueue.isUploading}>
                                Upload {pendingDocs.length === 1 ? '1 file' : `${pendingDocs.length} files`}
                            </Button>
                        )}
                        <Button type="button" variant="outline" onClick={() => setDocModalOpen(false)}>
                            {docUploadQueue.isUploading ? 'Upload in background' : 'Close'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* ── Hearing Date & Time Dialog ── */}
            <Dialog open={hearingDialogOpen} onOpenChange={setHearingDialogOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Gavel className="h-5 w-5 text-primary" />
                            Hearing Date
                        </DialogTitle>
                        <DialogDescription>{matter.name}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3 py-2">
                        <div className="grid grid-cols-2 gap-3">
                            <div className="space-y-1.5">
                                <Label htmlFor="show_hearing_date">Start date</Label>
                                <Input
                                    id="show_hearing_date"
                                    type="date"
                                    value={hearingDate}
                                    onChange={(e) => setHearingDate(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="show_hearing_time">Start time</Label>
                                <Input
                                    id="show_hearing_time"
                                    type="time"
                                    value={hearingTime}
                                    onChange={(e) => setHearingTime(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="show_hearing_end_date">End date</Label>
                                <Input
                                    id="show_hearing_end_date"
                                    type="date"
                                    min={hearingDate || undefined}
                                    value={hearingEndDate}
                                    onChange={(e) => setHearingEndDate(e.target.value)}
                                />
                            </div>
                            <div className="space-y-1.5">
                                <Label htmlFor="show_hearing_end_time">End time</Label>
                                <Input
                                    id="show_hearing_end_time"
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
                        {(matter as any).hearing_date && (
                            <Button
                                variant="outline"
                                className="text-destructive hover:text-destructive"
                                disabled={hearingSaving}
                                onClick={() => {
                                    setHearingSaving(true);
                                    router.put(`/matters/${matter.id}/hearing-date`, { hearing_date: null }, {
                                        preserveScroll: true,
                                        onFinish: () => { setHearingSaving(false); setHearingDialogOpen(false); },
                                    });
                                }}
                            >
                                Clear Date
                            </Button>
                        )}
                        <Button variant="outline" onClick={() => setHearingDialogOpen(false)} disabled={hearingSaving}>
                            Cancel
                        </Button>
                        <Button disabled={!hearingDate || hearingSaving} onClick={saveHearing}>
                            {hearingSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* ── Opened Date Dialog ── */}
            <Dialog open={openedDialogOpen} onOpenChange={setOpenedDialogOpen}>
                <DialogContent className="max-w-sm">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Calendar className="h-5 w-5 text-emerald-600" />
                            Opened Date
                        </DialogTitle>
                        <DialogDescription>{matter.name}</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-3 py-2">
                        <div className="space-y-1.5">
                            <Label htmlFor="show_opened_date">Date opened</Label>
                            <Input
                                id="show_opened_date"
                                type="date"
                                value={openedDate}
                                onChange={(e) => setOpenedDate(e.target.value)}
                            />
                        </div>
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setOpenedDialogOpen(false)} disabled={openedSaving}>
                            Cancel
                        </Button>
                        <Button disabled={!openedDate || openedSaving} onClick={saveOpened}>
                            {openedSaving ? 'Saving…' : 'Save'}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* ── Contacts Dialog ── */}
            <Dialog open={contactsDialogOpen} onOpenChange={setContactsDialogOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Users className="h-5 w-5 text-primary" />
                            Contacts
                        </DialogTitle>
                        <DialogDescription>{matter.name} — {matter.contacts?.length || 0} linked contact{(matter.contacts?.length || 0) !== 1 ? 's' : ''}.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2 max-h-[400px] overflow-y-auto">
                        {matter.contacts && matter.contacts.length > 0 ? (
                            matter.contacts.map((contact: any) => (
                                <Link
                                    key={contact.id}
                                    href={`/contacts/${contact.id}`}
                                    onClick={() => setContactsDialogOpen(false)}
                                    className="flex items-center gap-3 group p-3 rounded-[10px] border border-border/60 hover:border-primary/40 hover:bg-muted/40 transition-colors"
                                >
                                    <span className="h-9 w-9 rounded-full bg-muted text-muted-foreground text-sm font-bold flex items-center justify-center shrink-0 group-hover:bg-primary group-hover:text-white transition-colors">
                                        {(contact.full_name || contact.name)[0].toUpperCase()}
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <p className="text-sm font-semibold group-hover:text-primary transition-colors truncate">{contact.full_name || contact.name}</p>
                                        <p className="text-xs text-muted-foreground truncate">{contact.email || contact.phone || 'No contact details'}</p>
                                    </div>
                                    <span className="text-[10px] font-medium uppercase tracking-wider text-muted-foreground bg-muted rounded-full px-2 py-0.5 shrink-0">
                                        {(contact.pivot?.role || 'client').replace(/_/g, ' ')}
                                    </span>
                                    <ExternalLink className="h-3.5 w-3.5 text-muted-foreground/30 group-hover:text-primary transition-colors shrink-0" />
                                </Link>
                            ))
                        ) : (
                            <p className="py-6 text-center text-sm text-muted-foreground italic">No contacts linked to this matter.</p>
                        )}
                    </div>
                    <DialogFooter className="gap-2 sm:justify-between">
                        <Button asChild variant="outline">
                            <Link href="/contacts" onClick={() => setContactsDialogOpen(false)}>
                                <ExternalLink className="h-4 w-4 mr-1" />
                                View All Contacts
                            </Link>
                        </Button>
                        <Button variant="outline" onClick={() => setContactsDialogOpen(false)}>Close</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {/* ── All hearings viewer ── */}
            <Dialog open={hearingsModalOpen} onOpenChange={setHearingsModalOpen}>
                <DialogContent className="max-w-md">
                    <DialogHeader>
                        <DialogTitle className="flex items-center gap-2">
                            <Gavel className="h-5 w-5 text-primary" />
                            All hearings
                        </DialogTitle>
                        <DialogDescription>{matter.name} — every upcoming court date.</DialogDescription>
                    </DialogHeader>
                    <div className="space-y-2 py-2">
                        {hearingsLoading ? (
                            <p className="py-4 text-center text-sm text-muted-foreground">Loading hearings…</p>
                        ) : hearingsList.length === 0 ? (
                            <p className="rounded-lg border border-dashed border-border bg-muted/30 px-3 py-4 text-center text-sm text-muted-foreground">
                                No upcoming hearings.
                            </p>
                        ) : (
                            hearingsList.map((h) => {
                                const range = formatHearingRange(h.start_at, h.end_at);
                                return (
                                    <div key={h.id} className="flex items-center gap-3 rounded-lg border border-border/60 px-3 py-2" title={range.multiDay ? range.full : undefined}>
                                        <Calendar className="h-4 w-4 shrink-0 text-primary" />
                                        <div className="min-w-0 flex-1">
                                            <p className="text-sm font-medium tabular-nums text-foreground">
                                                {range.multiDay ? (
                                                    <>{range.compact}<span className="font-normal text-muted-foreground"> · {range.courtDays} court day{(range.courtDays ?? 0) === 1 ? '' : 's'}</span></>
                                                ) : (
                                                    <>{formatDate(h.start_at)}{splitDateTime(h.start_at)[1] && <span className="font-normal"> {splitDateTime(h.start_at)[1]}</span>}</>
                                                )}
                                            </p>
                                            {range.multiDay && (
                                                <p className="text-xs text-muted-foreground tabular-nums">{range.full}</p>
                                            )}
                                        </div>
                                        {canEditDates && (
                                            <Button
                                                variant="ghost" size="sm"
                                                className="h-7 w-7 p-0 text-muted-foreground hover:text-destructive shrink-0"
                                                title="Remove this hearing"
                                                disabled={hearingDeleting === h.id}
                                                onClick={() => deleteHearing(h.id)}
                                            >
                                                <Trash2 className="h-3.5 w-3.5" />
                                            </Button>
                                        )}
                                    </div>
                                );
                            })
                        )}
                    </div>
                    <DialogFooter className="gap-2">
                        <Button variant="outline" onClick={() => setHearingsModalOpen(false)}>
                            Close
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {viewerDoc && (
                <Suspense fallback={null}>
                    <DocumentPreview documentId={viewerDoc.id} name={viewerDoc.name} onClose={() => setViewerDoc(null)} />
                </Suspense>
            )}
        </AppLayout>
    );
}

function ClientUpdateLine({
    matterId,
    update,
    canLog,
    embedded = false,
}: {
    matterId: string;
    update: NonNullable<Props['clientUpdate']>;
    canLog: boolean;
    embedded?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const [note, setNote] = useState('');
    const [saving, setSaving] = useState(false);

    return (
        <div className={embedded ? 'px-4 py-2.5 text-sm' : 'mb-5 rounded-xl border border-border/60 bg-card px-4 py-2.5 text-sm'}>
            <div className="flex flex-wrap items-center gap-2">
                <p>
                    Last client update: {update.last_update_on ?? 'Not yet recorded'}
                </p>
                {canLog && (
                    <Button type="button" size="sm" variant="outline" onClick={() => setOpen((value) => !value)}>
                        Log client update
                    </Button>
                )}
                {update.mailto && (
                    <Button asChild size="sm" variant="outline">
                        <a href={update.mailto}>Draft update email</a>
                    </Button>
                )}
            </div>
            {open && canLog && (
                <form
                    className="mt-3 flex flex-col gap-2 sm:flex-row"
                    onSubmit={(event) => {
                        event.preventDefault();
                        setSaving(true);
                        router.post(`/matters/${matterId}/client-update`, { note }, {
                            preserveScroll: true,
                            onFinish: () => setSaving(false),
                            onSuccess: () => {
                                setNote('');
                                setOpen(false);
                            },
                        });
                    }}
                >
                    <Input
                        value={note}
                        onChange={(event) => setNote(event.target.value)}
                        placeholder="Optional short note, for example phone call or meeting"
                        maxLength={500}
                    />
                    <Button type="submit" size="sm" disabled={saving}>{saving ? 'Saving…' : 'Save update'}</Button>
                </form>
            )}
        </div>
    );
}

function StarterPackPanel({
    packs,
    suggested,
    matterId,
    hasTasks,
}: {
    packs: Record<string, string>;
    suggested?: string | null;
    matterId: string;
    hasTasks: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <div className="mb-3 rounded-xl border border-border/60 bg-card px-4 py-2.5 text-sm">
            <div className="flex flex-wrap items-center gap-2">
                <p className="font-medium">Optional starter pack</p>
                <span className="text-xs text-muted-foreground">
                    {hasTasks ? 'This file already has tasks.' : 'Add standard UK tasks and key dates, or skip this.'}
                </span>
                <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={() => setOpen((value) => !value)}>
                    {open ? 'Hide' : 'Show more'}
                </Button>
            </div>
            {open && (
                <div className="mt-3 flex flex-wrap gap-2 border-t border-border/60 pt-3">
                    {Object.entries(packs).map(([key, label]) => (
                        <Button key={key} size="sm" variant={suggested === key ? 'default' : 'outline'} type="button" onClick={() => router.post(`/matters/${matterId}/starter-pack`, { starter_pack: key })}>
                            {label}
                        </Button>
                    ))}
                </div>
            )}
        </div>
    );
}

function ComplianceChecksPanel({
    matterId,
    showConflict,
    readiness,
    closureReadiness,
    canEditMatter,
    embedded = false,
}: {
    matterId: string;
    showConflict: boolean;
    readiness?: Props['sraReadiness'];
    closureReadiness?: Props['closureReadiness'];
    canEditMatter: boolean;
    embedded?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const showOpening = Boolean(readiness && readiness.missing.length > 0);
    const showClosure = Boolean(closureReadiness);
    const itemCount = (showConflict ? 1 : 0) + (showOpening ? 1 : 0) + (showClosure ? 1 : 0);

    if (itemCount === 0) {
        return null;
    }

    return (
        <div className={embedded ? 'px-4 py-2.5 text-sm' : 'mb-5 rounded-xl border border-border/60 bg-card px-4 py-2.5 text-sm'}>
            <div className="flex flex-wrap items-center gap-2">
                <p className="font-medium">Compliance checks</p>
                <span className="rounded-full bg-muted px-2 py-0.5 text-xs font-semibold text-foreground">
                    {itemCount} {itemCount === 1 ? 'item' : 'items'}
                </span>
                <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={() => setOpen((value) => !value)}>
                    {open ? 'Hide' : 'Show more'}
                </Button>
            </div>
            {open && (
                <div className="mt-3 space-y-3 border-t border-border/60 pt-3">
                    {showConflict && (
                        <div className="flex items-center gap-2 rounded-xl border border-amber-200 bg-amber-50 px-4 py-2.5 text-sm text-amber-900">
                            <ShieldCheck className="h-4 w-4 shrink-0" />
                            <span>No conflict check recorded</span>
                        </div>
                    )}
                    {showOpening && readiness && (
                        <div className="rounded-xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900">
                            <p className="font-medium">SRA file-opening items still needed{readiness.imported ? ' on this imported matter' : ''}</p>
                            <ul className="mt-1 list-disc pl-5">
                                {readiness.missing.map((item) => (
                                    <li key={item.key}>{item.label}: {item.fix}</li>
                                ))}
                            </ul>
                            {canEditMatter && !readiness.aml_recorded && (
                                <Button size="sm" className="mt-2" type="button" onClick={() => router.post(`/matters/${matterId}/aml`, { id_verification_status: 'verified' })}>
                                    Record ID / AML check
                                </Button>
                            )}
                        </div>
                    )}
                    {showClosure && closureReadiness && (
                        <div className={`rounded-xl border px-4 py-3 text-sm ${closureReadiness.level === 'red' ? 'border-destructive/40 bg-destructive/5' : closureReadiness.level === 'amber' ? 'border-amber-200 bg-amber-50' : 'border-emerald-200 bg-emerald-50'}`}>
                            <p className="font-medium">File closure readiness: {closureReadiness.label}</p>
                            <ul className="mt-2 space-y-1">
                                {closureReadiness.items.map((item) => (
                                    <li key={item.key} className={item.level === 'red' ? 'text-destructive' : item.level === 'amber' ? 'text-amber-900' : 'text-emerald-800'}>
                                        {item.label}: {item.detail}
                                    </li>
                                ))}
                            </ul>
                            {canEditMatter && (
                                <Button size="sm" variant="outline" className="mt-3" type="button" onClick={() => router.post(`/matters/${matterId}/closing-letter`)}>
                                    Prepare draft closing letter
                                </Button>
                            )}
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}

function SraAuditReadyMatterPanel({
    guidance,
    readiness,
    closureReadiness,
    canRecordAml,
    canPrepareClosingLetter,
    matterId,
    embedded = false,
}: {
    guidance: NonNullable<Props['sraStageGuidance']>;
    readiness?: Props['sraReadiness'];
    closureReadiness?: Props['closureReadiness'];
    canRecordAml: boolean;
    canPrepareClosingLetter: boolean;
    matterId: string;
    embedded?: boolean;
}) {
    const [open, setOpen] = useState(false);
    const reviewCount = guidance.items.filter((item) => item.status !== 'green').length
        + (readiness?.missing.length ?? 0)
        + (closureReadiness && closureReadiness.level !== 'green' ? 1 : 0);
    const summary = reviewCount === 0
        ? 'All clear'
        : `${reviewCount} ${reviewCount === 1 ? 'item' : 'items'} to review`;

    return (
        <div className={embedded ? 'px-4 py-2.5 text-sm' : 'mb-5 rounded-xl border border-border/60 bg-card px-4 py-2.5 text-sm'}>
            <div className="flex flex-wrap items-center gap-2">
                <p className="font-medium">SRA Audit Ready</p>
                <span className={cn(
                    'rounded-full px-2 py-0.5 text-xs font-semibold',
                    reviewCount === 0 ? 'bg-emerald-100 text-emerald-800' : 'bg-muted text-foreground',
                )}>
                    {summary}
                </span>
                <Button type="button" size="sm" variant="outline" className="ml-auto" onClick={() => setOpen((value) => !value)}>
                    {open ? 'Show less' : 'Show more'}
                </Button>
            </div>
            {open && (
                <div className="mt-3 space-y-3 border-t border-border/60 pt-3">
                    <p className="text-xs text-muted-foreground">Stage: {guidance.stage}</p>
                    <ul className="space-y-2">
                        {guidance.items.map((item) => (
                            <li key={item.key}>
                                <span className="font-medium">{item.label}</span>
                                {' · '}
                                <span className="uppercase text-xs">{item.status}</span>
                                <p className="text-muted-foreground">{item.tip}</p>
                                <p className="text-xs text-muted-foreground">
                                    {item.citation}{' '}
                                    <a href={item.rule_url} target="_blank" rel="noreferrer" className="text-primary hover:underline">SRA rule</a>
                                    {item.extra_url && (
                                        <>
                                            {' · '}
                                            <a href={item.extra_url} target="_blank" rel="noreferrer" className="text-primary hover:underline">Related SRA page</a>
                                        </>
                                    )}
                                </p>
                            </li>
                        ))}
                    </ul>
                    {readiness && readiness.missing.length > 0 && (
                        <div>
                            <p className="font-medium">SRA file-opening items still needed{readiness.imported ? ' on this imported matter' : ''}</p>
                            <ul className="mt-1 list-disc pl-5 text-muted-foreground">
                                {readiness.missing.map((item) => (
                                    <li key={item.key}>{item.label}: {item.fix}</li>
                                ))}
                            </ul>
                            {canRecordAml && (
                                <Button size="sm" className="mt-2" type="button" onClick={() => router.post(`/matters/${matterId}/aml`, { id_verification_status: 'verified' })}>
                                    Record ID / AML check
                                </Button>
                            )}
                        </div>
                    )}
                    {closureReadiness && (
                        <div>
                            <p className="font-medium">File closure readiness: {closureReadiness.label}</p>
                            <ul className="mt-1 space-y-1 text-muted-foreground">
                                {closureReadiness.items.map((item) => (
                                    <li key={item.key}>{item.label}: {item.detail}</li>
                                ))}
                            </ul>
                            {canPrepareClosingLetter && (
                                <Button size="sm" variant="outline" className="mt-2" type="button" onClick={() => router.post(`/matters/${matterId}/closing-letter`)}>
                                    Prepare draft closing letter
                                </Button>
                            )}
                        </div>
                    )}
                    <p className="text-xs text-muted-foreground">{guidance.honest_note}</p>
                </div>
            )}
        </div>
    );
}
