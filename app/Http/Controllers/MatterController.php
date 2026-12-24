<?php

namespace App\Http\Controllers;

use App\Http\Requests\Matter\StoreMatterRequest;
use App\Http\Requests\Matter\UpdateMatterRequest;
use App\Models\CalendarEvent;
use App\Models\ConflictCheck;
use App\Models\Firm;
use App\Models\Contact;
use App\Models\Matter;
use App\Models\MatterOtherParty;
use App\Models\TablePreference;
use App\Models\TimeSession;
use App\Models\User;
use App\Services\Accounting\LedgerService;
use App\Services\FileCare\HandoverNoteBuilder;
use App\Services\FileCare\MatterClosureService;
use App\Services\MatterLetterService;
use App\Services\MatterSinceLastLook;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class MatterController extends Controller
{
    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Matter::class);

        $query = Matter::where('firm_id', $request->user()->firm_id)
            ->visibleTo($request->user())
            ->with(['responsibleUser', 'originatingUser:id,full_name,avatar_url', 'contacts', 'nextHearing', 'tasks' => fn ($q) => $q->whereIn('status', ['todo', 'in_progress'])->whereNull('completed_at')->orderBy('due_date')->with('assignee'), 'calendarEvents' => fn ($q) => $q->where('is_court_date', true)->where('start_at', '>=', now())->orderBy('start_at')]);

        // Column sorting is strictly allowlisted below: the key selects the
        // expression, the direction is validated to asc/desc, and everything
        // else is bound -- no raw user input ever reaches the SQL.
        $sortBy = $request->input('sort_by');
        $sortDir = strtolower((string) $request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';
        $sortApplied = $this->applyTableSort($query, $sortBy, $sortDir);

        if (! $sortApplied) {
            $sortBy = null;
            // Default sort is the matter's own deadline: most overdue first,
            // then the nearest upcoming date. Matters with no deadline sink
            // to the bottom. Task due dates are not used.
            $query->orderByRaw("COALESCE(matters.deadline, CAST('9999-12-31' AS DATE)) ASC");
        }
        $query->orderBy('matters.created_at', 'desc');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('practice_area')) {
            $query->where('practice_area', $request->practice_area);
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->priority);
        }

        // Opened-at date range: matters opened between date_from and date_to
        // (inclusive). Compare date-only so "10 Aug 2026" matches anything
        // opened on that day regardless of the stored time.
        if ($request->filled('date_from')) {
            $query->whereDate('opened_at', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->whereDate('opened_at', '<=', $request->date_to);
        }

        if ($request->filled('search')) {
            $query->where(function ($q) use ($request) {
                $q->where('name', 'like', "%{$request->search}%")
                    ->orWhere('matter_number', 'like', "%{$request->search}%");
            });
        }

        // Categories mirror the state buckets exactly, so a card count always
        // matches the list its link opens. 'open' is the legacy catch-all
        // (everything not closed) kept working for old bookmarks.
        $category = $request->input('category', 'all');
        if (! in_array($category, ['all', 'open', 'opened', 'in_progress', 'on_hold', 'closed'], true)) {
            $category = 'all';
        }

        // Tab counts respect every other filter, just not the category itself.
        // State buckets power the KPI cards; all inherit the visibility scope.
        $counts = [
            'all' => (clone $query)->count(),
            'open' => (clone $query)->open()->count(),
            'closed' => (clone $query)->closed()->count(),
        ];
        $buckets = [
            'opened' => (clone $query)->whereIn('status', Matter::OPENED_STATUSES)->count(),
            'in_progress' => (clone $query)->whereIn('status', Matter::PROGRESS_STATUSES)->count(),
            'on_hold' => (clone $query)->where('status', 'on_hold')->count(),
            'closed' => (clone $query)->closed()->count(),
        ];

        if ($category === 'open') {
            $query->open();
        } elseif ($category === 'opened') {
            $query->whereIn('status', Matter::OPENED_STATUSES);
        } elseif ($category === 'in_progress') {
            $query->whereIn('status', Matter::PROGRESS_STATUSES);
        } elseif ($category === 'on_hold') {
            $query->where('status', 'on_hold');
        } elseif ($category === 'closed') {
            $query->closed();
        }

        // Rows-per-page selector in the table footer; allowlisted so a
        // crafted value can't force a full-table scan into one page.
        $perPage = (int) $request->input('per_page', 20);
        if (! in_array($perPage, [10, 20, 25, 50, 100], true)) {
            $perPage = 20;
        }

        $matters = $query->paginate($perPage)->withQueryString();

        $tablePreferences = TablePreference::where('user_id', $request->user()->id)
            ->where('table_key', 'matters.index')
            ->value('preferences');

        // Inline editors (responsible + status) need the firm directory and
        // the assignment set; both are names/ids only, and every mutation
        // re-checks server-side. Admins act on any row by role.
        $firmId = $request->user()->firm_id;
        $assignedMatterIds = $request->user()->isFirmAdmin() ? [] : Matter::where('firm_id', $firmId)
            ->where(function ($q) use ($request) {
                $q->whereHas('assignees', fn ($qq) => $qq->where('users.id', $request->user()->id))
                    ->orWhere('responsible_user_id', $request->user()->id);
            })
            ->pluck('id')
            ->map(fn ($id) => (string) $id)
            ->all();

        return Inertia::render('Matters/Index', [
            'matters' => $matters,
            'filters' => [...$request->only('status', 'practice_area', 'priority', 'search', 'date_from', 'date_to'), 'category' => $category, 'per_page' => $perPage, 'sort_by' => $sortBy, 'sort_dir' => $sortBy ? $sortDir : null],
            'counts' => $counts,
            'buckets' => $buckets,
            'tablePreferences' => $tablePreferences,
            'users' => User::where('firm_id', $firmId)
                ->where('is_active', true)
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'role']),
            'assignedMatterIds' => $assignedMatterIds,
        ]);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Matter::class);

        $firmId = $request->user()->firm_id;

        $prefillContactId = null;
        if ($request->filled('contact_id')) {
            $prefillContactId = Contact::where('firm_id', $firmId)
                ->where('id', $request->input('contact_id'))
                ->value('id');
        }

        return Inertia::render('Matters/Create', [
            // Every active firm user: assignment is controlled separately
            // (firm-admin-only changes, self-only creation), so custom roles
            // must appear here or they can never be staffed on matters.
            'users' => User::where('firm_id', $firmId)
                ->where('is_active', true)
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'role']),
            'contacts' => Contact::where('firm_id', $firmId)
                ->orderBy('name')
                ->get(['id', 'name', 'type', 'email', 'phone', 'company_number', 'dob', 'address']),
            'prefill_contact_id' => $prefillContactId,
            'viewFinancial' => $request->user()->canAccessFinancials(),
            'canClearConflicts' => $request->user()->hasPermissionTo('conflicts.clear'),
            'starterPacks' => \App\Support\StarterPacks::PACKS,
        ]);
    }

    public function store(StoreMatterRequest $request): RedirectResponse
    {
        $this->authorize('create', Matter::class);

        // Opening a matter with a team grants file access, so creators
        // without assignment rights may only staff themselves; a firm admin
        // (or manage_assignments holder) assigns the team, or reassigns
        // afterwards. Fail before any write happens.
        if (! ($request->user()->isFirmAdmin() || $request->user()->hasPermissionTo('manage_assignments'))) {
            $validated = $request->validated();
            $others = array_values(array_unique(array_filter(array_merge(
                [(string) ($validated['responsible_user_id'] ?? '')],
                array_map(strval(...), (array) ($validated['assignee_ids'] ?? []))
            ), fn ($id) => $id !== '' && $id !== (string) $request->user()->id)));
            abort_if($others !== [], 403, 'Only a firm admin can assign other users when opening a matter.');
        }

        $parties = $request->validate([
            'other_parties' => ['nullable', 'array', 'max:20'],
            'other_parties.*.name' => ['required', 'string', 'max:255'],
            'other_parties.*.type' => ['required', Rule::in(MatterOtherParty::TYPES)],
            'other_parties.*.role' => ['required', Rule::in(MatterOtherParty::ROLES)],
            'other_parties.*.company_number' => ['nullable', 'string', 'max:30'],
            'other_parties.*.email' => ['nullable', 'email', 'max:255'],
            'other_parties.*.phone' => ['nullable', 'string', 'max:50'],
            'other_parties.*.postcode' => ['nullable', 'string', 'max:20'],
            'other_parties.*.date_of_birth' => ['nullable', 'date'],
            'other_parties.*.notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $inlineClient = $this->inlineClientFromRequest($request);
        if ($inlineClient) {
            $this->authorize('create', Contact::class);
            $contact = Contact::create([
                ...$inlineClient,
                'firm_id' => $request->user()->firm_id,
            ]);
            activity()->causedBy($request->user())->performedOn($contact)->log('created');
            $request->merge(['contact_ids' => [$contact->id]]);
        }

        $contactNames = Contact::where('firm_id', $request->user()->firm_id)
            ->whereIn('id', $request->input('contact_ids', []))
            ->pluck('name')
            ->all();
        $partyNames = collect($parties['other_parties'] ?? [])->pluck('name')->filter()->all();

        $check = app(ConflictCheckController::class)->assertOpeningCheck(
            $request->user(),
            $request->input('conflict_check_id'),
            [...$contactNames, ...$partyNames],
        );
        $conflictNote = trim((string) $request->input('conflict_note', ''));

        $firm = $request->user()->firm;
        $number = $firm->nextInvoiceNumber();

        $matter = DB::transaction(function () use ($request, $parties, $check, $conflictNote) {
            $matterFields = $request->safe()->except(['contact_ids', 'new_client', 'starter_pack', 'other_parties', 'conflict_check_id']);
            $matter = Matter::create([
                ...$matterFields,
                'firm_id' => $request->user()->firm_id,
                'matter_number' => app(\App\Services\MatterReferenceGenerator::class)->next(
                    $request->user()->firm_id,
                    $request->contact_ids[0] ?? null,
                    $request->responsible_user_id
                ),
                'opened_at' => now(),
            ]);

            // The responsible user is always assigned: a matter must never be
            // invisible to the person running it.
            $assigneeIds = array_values(array_unique(array_filter(array_merge(
                $request->validated()['assignee_ids'] ?? [],
                [$matter->responsible_user_id]
            ))));
            if ($assigneeIds !== []) {
                $matter->assignees()->sync($assigneeIds);
            }

            if ($request->filled('contact_ids')) {
                foreach ($request->contact_ids as $contactId) {
                    $matter->contacts()->attach($contactId, ['role' => 'client']);
                }
            }

            foreach ($parties['other_parties'] ?? [] as $party) {
                $matter->otherParties()->create([
                    'firm_id' => $matter->firm_id,
                    'name' => $party['name'],
                    'type' => $party['type'],
                    'role' => $party['role'],
                    'company_number' => $party['company_number'] ?? null,
                    'email' => $party['email'] ?? null,
                    'phone' => $party['phone'] ?? null,
                    'postcode' => $party['postcode'] ?? null,
                    'date_of_birth' => $party['date_of_birth'] ?? null,
                    'notes' => $party['notes'] ?? null,
                    'added_by_id' => $request->user()->id,
                ]);
            }

            if ($check) {
                $check->update([
                    'matter_id' => $matter->id,
                    'contact_id' => $check->contact_id ?: ($request->contact_ids[0] ?? null),
                    'notes' => $conflictNote !== '' ? $conflictNote : $check->notes,
                ]);
            }

            activity()->causedBy($request->user())->performedOn($matter)->log('created');

            // Opening a matter with a team grants file access to each assignee:
            // attributable in the audit trail from day one.
            $this->logAssigneeChanges($request->user(), $matter, null, [], false);

            app(MatterLetterService::class)->prepareForNewMatter($matter, $request->user());

            if (filled($request->input('starter_pack'))) {
                app(\App\Services\StarterPackService::class)->apply($matter, $request->user(), (string) $request->input('starter_pack'));
            }

            return $matter;
        });

        $message = 'Matter created successfully. The client care letter and letter of authority are ready to review. Nothing has been emailed.';
        if ($check) {
            $message = 'Matter created successfully. The conflict check has been saved on the file, and the client care letter and letter of authority are ready to review. Nothing has been emailed.';
        }
        if ($check && $check->result === \App\Models\ConflictCheck::RESULT_FOUND) {
            $message = 'Matter created. A possible conflict was found and is flagged on the file for a partner to review.';
        }

        return redirect()->route('matters.show', $matter)->with('success', $message);
    }

    public function show(Matter $matter, Request $request): Response
    {
        $this->authorize('view', $matter);

        // GDPR trail: read access to a closed file by anyone except the firm
        // admin is an auditable event.
        if ($matter->isClosed() && ! $request->user()->isFirmAdmin()) {
            activity()->causedBy($request->user())->performedOn($matter)->log('viewed_closed_matter');
        }

        $letterService = app(MatterLetterService::class);
        $letterService->prepareDueChasersFor($matter);

        $viewFinancial = $request->user()->canSeeMatterMoney($matter);

        $matter->load([
            'responsibleUser', 'originatingUser', 'contacts', 'nextHearing',
            'notes' => fn ($q) => $q->latest()->take(10),
            'notes.user',
            'tasks' => fn ($q) => $q->where('status', '!=', 'done')->orderBy('due_date'),
            'timeEntries' => fn ($q) => $q->latest()->take(10),
            'timeEntries.user',
            // Every document on this matter, newest first. Soft-deleted
            // rows stay out of this list. The Documents tab badge is the
            // length of this collection, so it is the true total.
            'documents' => fn ($q) => $q->where('firm_id', $matter->firm_id)->latest(),
            'documents.uploadedBy',
        ]);

        // Drives the "View all N hearings" link: how many upcoming court
        // dates exist beyond the headline next hearing shown in the sidebar.
        $matter->loadCount(['calendarEvents as upcoming_hearings_count' => fn ($q) => $q
            ->where('is_court_date', true)
            ->where('start_at', '>=', now())]);

        // Financial relations (invoices, expenses, trust entries) are only
        // loaded for roles that can view financials (firm_admin, accounts).
        if ($viewFinancial) {
            $matter->load([
                'invoices' => fn ($q) => $q->latest()->take(5)->withSum('payments as amount_paid', 'amount'),
                // Not take(10): the expenses tab shows a count and a Total
                // computed from this collection, so a slice made both wrong.
                'expenses' => fn ($q) => $q->latest(),
                'expenses.user',
                'trustEntries' => fn ($q) => $q->latest()->take(10),
            ]);
        } elseif ($matter->relationLoaded('timeEntries')) {
            // Time can be recorded without opening the firm's finances.
            // Rates and amounts stay off matters this person is not working on.
            $matter->timeEntries->each(function ($entry) {
                $entry->setAttribute('amount', null);
                $entry->setAttribute('rate', null);
            });
        }

        $timerKey = 'active_timer_'.$request->user()->id;
        $activeTimer = session($timerKey);
        if (! $activeTimer) {
            $dbSession = TimeSession::where('user_id', $request->user()->id)->first();
            if ($dbSession) {
                $activeTimer = [
                    'matter_id' => $dbSession->matter_id,
                    'matter_name' => $dbSession->matter_name,
                    'matter_number' => $dbSession->matter_number,
                    'started_at' => $dbSession->started_at->toIso8601String(),
                    'activity_type' => $dbSession->activity_type,
                    'description' => $dbSession->description ?? '',
                    'paused_at' => $dbSession->paused_at?->toIso8601String(),
                    'total_paused_seconds' => (int) $dbSession->total_paused_seconds,
                    'rate' => (float) $dbSession->rate,
                ];
                session([$timerKey => $activeTimer]);
            }
        }

        // SRA matter summary badge (client CR / office DR), for roles that can
        // view the ledger. Two aggregate sums — no postings payload here.
        $ledgerBalances = null;
        if ($viewFinancial) {
            $svc = new LedgerService($matter->firm_id, $request->user()->id);
            $ledgerBalances = [
                'client' => $svc->clientBalance($matter->id),
                'office' => $svc->officeBalance($matter->id),
            ];
        }

        // Removed documents stay on file. Only a firm admin of this firm
        // may see them, and only for this matter.
        $deletedDocuments = $request->user()->isFirmAdmin()
            ? $matter->documents()
                ->onlyTrashed()
                ->where('firm_id', $matter->firm_id)
                ->with('uploadedBy:id,full_name')
                ->latest()
                ->get()
            : collect();

        $conflictChecks = $matter->conflictChecks()
            ->with(['performer:id,full_name', 'reviewer:id,full_name'])
            ->orderByDesc('performed_at')
            ->get()
            ->map(fn (ConflictCheck $check) => $check->present());

        $balance = app(MatterClosureService::class)->blockingBalance($matter);
        $closure = $matter->isClosed()
            ? $matter->closures()->with('closedBy:id,full_name')->latest('closed_at')->first()
            : null;

        return Inertia::render('Matters/Show', [
            'matter' => $matter,
            'deletedDocuments' => $deletedDocuments,
            'letters' => $letterService->present($matter, $request->user()),
            'users' => User::where('firm_id', $matter->firm_id)
                ->where('is_active', true)
                ->get(['id', 'full_name']),
            'viewFinancial' => $viewFinancial,
            'canRaiseDraftInvoice' => $request->user()->canRaiseDraftInvoice($matter),
            'activeTimer' => $activeTimer,
            'ledgerBalances' => $ledgerBalances,
            'conflictChecks' => $conflictChecks,
            'otherParties' => $matter->otherParties()->orderBy('name')->get(),
            'canClearConflicts' => $request->user()->hasPermissionTo('conflicts.clear'),
            'handovers' => $matter->handovers()
                ->with(['fromUser:id,full_name', 'toUser:id,full_name'])
                ->latest()
                ->limit(10)
                ->get(),
            'fileReviews' => $matter->fileReviews()
                ->with(['reviewer:id,full_name', 'actions'])
                ->latest('reviewed_on')
                ->limit(20)
                ->get(),
            'closure' => $closure,
            'closureDefaults' => [
                'retention_until' => $matter->firm->defaultRetentionDate(),
                'retention_years' => $matter->firm->retentionYears(),
                'client_money_nil' => bccomp($balance, '0.00', 2) === 0,
                'client_money_balance' => $viewFinancial ? $balance : null,
            ],
            'canSupervise' => $request->user()->isFirmAdmin() || $request->user()->hasPermissionTo('manage_supervision'),
            'sinceLastLook' => app(MatterSinceLastLook::class)->forVisit($matter, $request->user()),
            'closureReadiness' => app(\App\Services\FileCare\FileClosureReadiness::class)->forMatter($matter, $request->user()),
            'sraReadiness' => app(\App\Services\SraMatterReadiness::class)->forMatter($matter),
            'sraStageGuidance' => app(\App\Services\SraAuditReady\SraAuditReadyAccess::class)->canSeeStageGuidance($request->user())
                ? app(\App\Services\SraAuditReady\SraAuditReadyStageGuidance::class)->forMatter($matter)
                : null,
            'clientUpdate' => $this->clientUpdatePayload($matter),
            'matterEmails' => $matter->emails()->orderByDesc('sent_or_received_at')->limit(100)->get()->map->present()->values(),
            'microsoftConnected' => \App\Models\UserEmailConnection::query()->where('user_id', $request->user()->id)->where('provider', 'microsoft')->exists(),
            'clientEmail' => $matter->emailableClientContact()?->invoiceEmail(),
            'clientAml' => $this->clientAmlPayload($matter),
            'starterPacks' => \App\Support\StarterPacks::PACKS,
            'suggestedStarterPack' => \App\Support\StarterPacks::forPracticeArea($matter->practice_area),
        ]);
    }

    public function edit(Matter $matter, Request $request): Response
    {
        $this->authorize('update', $matter);

        $firmId = $request->user()->firm_id;

        $matter->load(['contacts', 'assignees:id,full_name']);

        return Inertia::render('Matters/Edit', [
            'matter' => $matter,
            // Every active firm user: assignment is controlled separately
            // (firm-admin-only changes, self-only creation), so custom roles
            // must appear here or they can never be staffed on matters.
            'users' => User::where('firm_id', $firmId)
                ->where('is_active', true)
                ->orderBy('full_name')
                ->get(['id', 'full_name', 'role']),
            'contacts' => Contact::where('firm_id', $firmId)
                ->orderBy('name')
                ->get(['id', 'name', 'type', 'email']),
            'viewFinancial' => $request->user()->canAccessFinancials(),
        ]);
    }

    public function update(UpdateMatterRequest $request, Matter $matter): RedirectResponse
    {
        $this->authorize('update', $matter);
        $matter->ensureMutableBy($request->user());

        $validated = $request->validated();

        // Snapshot assignment before any write: needed for the grant gate
        // below and for the audit entry afterwards.
        $previousResponsible = (string) $matter->responsible_user_id;
        $previousAssignees = $matter->assignees()->pluck('users.id')->map(fn ($id) => (string) $id)->all();

        $this->ensureAssignmentUnchanged($request->user(), $matter, $validated, $previousAssignees);

        $incomingStatus = array_key_exists('status', $validated) ? (string) $validated['status'] : (string) $matter->status;
        $becomingClosed = in_array($incomingStatus, Matter::CLOSED_STATUSES, true) && ! $matter->isClosed();
        $checklist = $becomingClosed
            ? app(MatterClosureService::class)->validate($request, $matter, $request->user())
            : null;

        $matter->fill($validated);

        // Keep closed_at in step with the Open/Closed buckets: stamp it the
        // moment a matter is finished, clear it if the matter is reopened.
        if ($matter->isDirty('status')) {
            $matter->closed_at = $matter->isClosed() ? ($matter->closed_at ?? now()) : null;
        }
        $this->saveMatter($matter, $becomingClosed, $checklist, $request->user());

        // Full-sync semantics from the edit form; the responsible user can
        // never be removed (they would lose the matter entirely). Skips the
        // write when the effective set is unchanged so identical resubmits
        // stay silent in the audit trail. (Effective = pivot plus the
        // responsible user, who is always assigned via the model fallback.)
        if (array_key_exists('assignee_ids', $validated)) {
            $ids = array_values(array_unique(array_filter(array_merge(
                (array) ($validated['assignee_ids'] ?? []),
                [$matter->responsible_user_id]
            ))));
            $effectivePivot = array_values(array_unique(array_filter(array_merge(
                $previousAssignees,
                [$previousResponsible]
            ))));
            sort($ids);
            sort($effectivePivot);
            if ($ids !== $effectivePivot) {
                $matter->assignees()->sync($ids);
            }
        }

        $this->logAssigneeChanges($request->user(), $matter, $previousResponsible, $previousAssignees);

        activity()->causedBy($request->user())->performedOn($matter)->log('updated');

        app(HandoverNoteBuilder::class)->prepare(
            $matter,
            $previousResponsible,
            (string) $matter->responsible_user_id,
            $request->user()
        );

        // Always land on the matter itself: back() from the edit form just
        // redisplays the edit form (its own referer), stranding the user.
        return redirect()->route('matters.show', $matter)->with('success', 'Matter updated successfully.');
    }

    /**
     * Assignment is access: adding someone to a matter (or moving the
     * responsible role) grants them the whole client file, so only firm
     * admins may change it. The edit form always resubmits the full set,
     * so an identical resubmit is a no-op and stays allowed for lawyers —
     * only an actual grant, revoke, or reassignment is refused, before any
     * write happens.
     */
    private function ensureAssignmentUnchanged(User $user, Matter $matter, array $validated, array $previousAssignees): void
    {
        // Assignment is delegable: firm admins and holders of
        // manage_assignments may grant file access; the grant is logged.
        if ($user->isFirmAdmin() || $user->hasPermissionTo('manage_assignments')) {
            return;
        }

        if (array_key_exists('responsible_user_id', $validated)
            && (string) $validated['responsible_user_id'] !== (string) $matter->responsible_user_id) {
            abort(403, 'Only a firm admin can reassign a matter.');
        }

        if (array_key_exists('assignee_ids', $validated)) {
            $effectiveResponsible = (string) ($validated['responsible_user_id'] ?? $matter->responsible_user_id);
            $requested = array_values(array_unique(array_filter(array_merge(
                array_map(strval(...), (array) ($validated['assignee_ids'] ?? [])),
                [$effectiveResponsible]
            ))));
            sort($requested);
            // The responsible user is always assigned, even when the pivot
            // hasn't caught up (factory/legacy rows): compare effective sets
            // so identical resubmits never read as a grant.
            $current = array_values(array_unique(array_filter(array_merge(
                $previousAssignees,
                [(string) $matter->responsible_user_id]
            ))));
            sort($current);
            abort_unless($requested === $current, 403, 'Only a firm admin can change who can access a matter.');
        }
    }

    /**
     * GDPR accountability: every grant/revoke of file access is attributable
     * (who, whom, which file). Skips silently when nothing changed so routine
     * edits don't spam the trail.
     */
    private function logAssigneeChanges(User $user, Matter $matter, ?string $previousResponsible, array $previousAssignees, bool $trackResponsible = true): void
    {
        $current = $matter->assignees()->pluck('users.id')->map(fn ($id) => (string) $id)->all();
        $added = array_values(array_diff($current, $previousAssignees));
        $removed = array_values(array_diff($previousAssignees, $current));
        $responsibleChanged = $trackResponsible
            && $previousResponsible !== null
            && $previousResponsible !== (string) $matter->responsible_user_id;

        if ($added === [] && $removed === [] && ! $responsibleChanged) {
            return;
        }

        $names = User::where('firm_id', $matter->firm_id)
            ->whereIn('id', array_merge($added, $removed))
            ->pluck('full_name', 'id')
            ->all();
        $label = fn ($id) => ['id' => $id, 'name' => $names[$id] ?? null];

        activity()->causedBy($user)->performedOn($matter)->withProperties(array_filter([
            'added' => array_map($label, $added),
            'removed' => array_map($label, $removed),
            'responsible_from' => $responsibleChanged ? $previousResponsible : null,
            'responsible_to' => $responsibleChanged ? (string) $matter->responsible_user_id : null,
        ]))->log('assignees_updated');
    }

    public function destroy(Matter $matter, Request $request): RedirectResponse
    {
        $this->authorize('delete', $matter);
        $matter->ensureMutableBy($request->user());

        $matter->delete();

        activity()->causedBy($request->user())->performedOn($matter)->log('deleted');

        return redirect()->route('matters.index')->with('success', 'Matter deleted.');
    }

    public function updateHearingDate(Matter $matter, Request $request): RedirectResponse
    {
        $this->authorize('update', $matter);

        $validated = $request->validate([
            'hearing_date' => ['nullable', 'date'],
            'hearing_time' => ['nullable', 'date_format:H:i'],
            'hearing_end_date' => ['nullable', 'date'],
            'hearing_end_time' => ['nullable', 'date_format:H:i'],
        ]);

        $date = $validated['hearing_date'] ?? null;

        $existing = CalendarEvent::where('matter_id', $matter->id)
            ->where('is_court_date', true)
            ->where('start_at', '>=', now())
            ->orderBy('start_at')
            ->first();

        if ($date) {
            [$start, $end] = $this->resolveHearingRange($validated);

            if ($existing) {
                $existing->update(['start_at' => $start, 'end_at' => $end]);
            } else {
                CalendarEvent::create([
                    'firm_id' => $matter->firm_id,
                    'matter_id' => $matter->id,
                    'created_by_id' => $request->user()->id,
                    'title' => 'Court Hearing — '.$matter->name,
                    'type' => 'court_date',
                    'start_at' => $start,
                    'end_at' => $end,
                    'is_court_date' => true,
                ]);
            }
        } elseif ($existing) {
            $existing->delete();
        }

        return back()->with('success', 'Hearing date updated.');
    }

    /**
     * Upcoming court hearings for the date manager (JSON). The matter
     * payload only carries the single next hearing_date, so the dialog
     * fetches the full list here.
     */
    public function hearingDates(Matter $matter, Request $request)
    {
        $this->authorize('view', $matter);

        return response()->json([
            'hearings' => CalendarEvent::where('matter_id', $matter->id)
                ->where('firm_id', $request->user()->firm_id)
                ->where('is_court_date', true)
                ->where('start_at', '>=', now())
                ->orderBy('start_at')
                ->get(['id', 'title', 'start_at', 'end_at']),
        ]);
    }

    /**
     * Resolve a hearing start/end range from date (+optional time) inputs.
     * End defaults to one hour after start; an end before the start is a
     * validation error, not a silent swap.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveHearingRange(array $validated): array
    {
        $time = $validated['hearing_time'] ?? null;
        if ($time === null && preg_match('/(\d{1,2}):(\d{2})/', (string) $validated['hearing_date'], $m)) {
            $time = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }
        $time ??= '10:00';

        $start = Carbon::parse(substr((string) $validated['hearing_date'], 0, 10).' '.$time);

        $end = (clone $start)->addHour();
        if (! empty($validated['hearing_end_date'])) {
            $endTime = $validated['hearing_end_time'] ?? null;
            if ($endTime === null && preg_match('/(\d{1,2}):(\d{2})/', (string) $validated['hearing_end_date'], $m)) {
                $endTime = sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
            }
            $end = Carbon::parse(substr((string) $validated['hearing_end_date'], 0, 10).' '.($endTime ?? $time));
        }

        if ($end->lt($start)) {
            throw ValidationException::withMessages([
                'hearing_end_date' => 'The hearing end must be after the start.',
            ]);
        }

        return [$start, $end];
    }

    /**
     * Add another hearing date. Unlike updateHearingDate (which edits the
     * single next hearing), this always creates a new court event so matters
     * can hold several upcoming hearings.
     */
    public function storeHearingDate(Matter $matter, Request $request): RedirectResponse
    {
        $this->authorize('update', $matter);

        $validated = $request->validate([
            'hearing_date' => ['required', 'date'],
            'hearing_time' => ['nullable', 'date_format:H:i'],
            'hearing_end_date' => ['nullable', 'date'],
            'hearing_end_time' => ['nullable', 'date_format:H:i'],
        ]);

        [$start, $end] = $this->resolveHearingRange($validated);

        CalendarEvent::create([
            'firm_id' => $matter->firm_id,
            'matter_id' => $matter->id,
            'created_by_id' => $request->user()->id,
            'title' => 'Court Hearing — '.$matter->name,
            'type' => 'court_date',
            'start_at' => $start,
            'end_at' => $end,
            'is_court_date' => true,
        ]);

        return back()->with('success', 'Hearing date added.');
    }

    /**
     * Remove one hearing from the list. Scoped to the matter (and firm via
     * policy) so one matter's dates can't delete another's.
     */
    public function destroyHearingDate(Matter $matter, Request $request, string $event): RedirectResponse
    {
        $this->authorize('update', $matter);

        $hearing = CalendarEvent::where('id', $event)
            ->where('matter_id', $matter->id)
            ->where('firm_id', $request->user()->firm_id)
            ->where('is_court_date', true)
            ->firstOrFail();

        $hearing->delete();

        return back()->with('success', 'Hearing date removed.');
    }

    public function updateNextStep(Matter $matter, Request $request): RedirectResponse
    {
        $this->authorize('update', $matter);
        $matter->ensureMutableBy($request->user());

        $validated = $request->validate([
            'next_step' => ['nullable', 'string', 'max:255'],
            'next_step_due' => ['nullable', 'date'],
        ]);

        $step = trim((string) ($validated['next_step'] ?? ''));
        $matter->next_step = $step !== '' ? $step : null;
        $matter->next_step_due = filled($validated['next_step_due'] ?? null)
            ? substr((string) $validated['next_step_due'], 0, 10)
            : null;
        $matter->save();

        activity()->causedBy($request->user())->performedOn($matter)->log('updated');

        return back()->with('success', 'Next step updated.');
    }

    public function updateDeadline(Matter $matter, Request $request): RedirectResponse
    {
        $this->authorize('update', $matter);

        $validated = $request->validate([
            'deadline' => ['nullable', 'date'],
            // The existing screen still sends a time. The matter deadline
            // is a date only, so the time is accepted and not stored, and
            // no task is created or changed.
            'deadline_time' => ['nullable', 'date_format:H:i'],
        ]);

        $date = $validated['deadline'] ?? null;
        $matter->deadline = $date ? substr((string) $date, 0, 10) : null;
        $matter->save();

        return back()->with('success', 'Deadline updated.');
    }

    /**
     * Inline responsible change from the matters index. Same assignment rule
     * as the full update (diff-aware: admins and manage_assignments holders
     * only), plus the update policy (assigned, open, matter-edit right).
     * Returns back() so the index stays put; the row refreshes client-side.
     */
    public function updateResponsible(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorize('update', $matter);

        $validated = $request->validate([
            'responsible_user_id' => ['required', 'uuid', Rule::exists('users', 'id')->where(fn ($q) => $q->where('firm_id', $request->user()->firm_id))],
        ]);

        $previousAssignees = $matter->assignees()->pluck('users.id')->map(fn ($id) => (string) $id)->all();
        $this->ensureAssignmentUnchanged($request->user(), $matter, $validated, $previousAssignees);

        $previousResponsible = (string) $matter->responsible_user_id;
        $matter->responsible_user_id = $validated['responsible_user_id'];
        $matter->save();

        // The person running the file must never lose it from their list.
        $matter->assignees()->syncWithoutDetaching([$matter->responsible_user_id]);

        $this->logAssigneeChanges($request->user(), $matter, $previousResponsible, $previousAssignees);

        app(HandoverNoteBuilder::class)->prepare(
            $matter,
            $previousResponsible,
            (string) $matter->responsible_user_id,
            $request->user()
        );

        return back()->with('success', 'Responsible user updated.');
    }

    /**
     * Inline status change from the matters index. Same rule as the full
     * update (assigned, open, matter-edit right; admins unrestricted), with
     * closed_at kept in step. Returns back() so the index stays put.
     */
    public function updateStatus(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorize('update', $matter);
        $matter->ensureMutableBy($request->user());

        $validated = $request->validate([
            'status' => ['required', Rule::in(Matter::ALL_STATUSES)],
        ]);

        $becomingClosed = in_array($validated['status'], Matter::CLOSED_STATUSES, true) && ! $matter->isClosed();
        $checklist = $becomingClosed
            ? app(MatterClosureService::class)->validate($request, $matter, $request->user())
            : null;

        $matter->status = $validated['status'];
        if ($matter->isDirty('status')) {
            $matter->closed_at = $matter->isClosed() ? ($matter->closed_at ?? now()) : null;
        }
        $this->saveMatter($matter, $becomingClosed, $checklist, $request->user());

        activity()->causedBy($request->user())->performedOn($matter)->log('updated');

        return back()->with('success', $becomingClosed
            ? 'File closed. The closure checklist has been recorded.'
            : 'Matter status updated.');
    }

    /**
     * Server-side column sorting for the matters table. The key is strictly
     * allowlisted to a fixed expression map and the direction is validated
     * by the caller -- no user input reaches the SQL except through those
     * two gates. Unknown keys return false so the caller falls back to the
     * default deadline-urgency order. Empty values always sink, whichever
     * way the column points.
     */
    private function applyTableSort(Builder $query, mixed $sortBy, string $sortDir): bool
    {
        // Never-null columns sort directly. Nullable ones first order by
        // emptiness (IS NULL yields false/true on both PostgreSQL and MySQL,
        // so empties sink whichever way the column points) and then by value.
        //
        // MySQL's native ENUM orders by declaration index rather than
        // alphabetically, so `status` would come back open → on_hold →
        // closed (its definition order) while PostgreSQL -- which stores
        // enum() as a plain varchar -- gives closed → on_hold → open. Cast
        // to CHAR so both drivers compare the text. All four columns here
        // are text, so the cast is a no-op for the one that is not an ENUM.
        $direct = [
            'matter' => 'matters.name',
            'practice_area' => 'matters.practice_area',
            'status' => 'matters.status',
            'fee_type' => 'matters.fee_arrangement',
        ];
        if (is_string($sortBy) && isset($direct[$sortBy])) {
            $column = $direct[$sortBy];

            if ($query->getConnection()->getDriverName() === 'mysql') {
                $query->orderByRaw("CAST({$column} AS CHAR) {$sortDir}");
            } else {
                $query->orderBy($column, $sortDir);
            }

            return true;
        }

        $nullableDirect = [
            'court' => 'matters.court',
            'court_ref' => 'matters.court_reference',
            'description' => 'matters.description',
            'opened_at' => 'matters.opened_at',
            'closed_at' => 'matters.closed_at',
        ];
        if (is_string($sortBy) && isset($nullableDirect[$sortBy])) {
            $col = $nullableDirect[$sortBy];
            $query->orderByRaw("({$col}) IS NULL ASC")->orderBy($col, $sortDir);

            return true;
        }

        // User names live on the related row: subselect keeps the query flat
        // (no join to collide with the eager loads), empties sink either way.
        $userName = [
            'responsible' => 'matters.responsible_user_id',
            'originator' => 'matters.originating_user_id',
        ];
        if (is_string($sortBy) && isset($userName[$sortBy])) {
            $sub = "(SELECT full_name FROM users WHERE users.id = {$userName[$sortBy]})";
            $query->orderByRaw("({$sub}) IS NULL ASC")
                ->orderBy(
                    DB::raw($sub),
                    $sortDir
                );

            return true;
        }

        switch ($sortBy) {
            // Severity order, not alphabetical: high always outranks low.
            case 'priority':
                $query->orderByRaw(
                    "CASE matters.priority WHEN 'high' THEN 0 WHEN 'medium' THEN 1 WHEN 'low' THEN 2 ELSE 3 END {$sortDir}"
                );

                return true;
                // The matter's own deadline, pointed either way. Matters
                // without one always sink. Task due dates are not used.
            case 'deadline':
                $fallback = $sortDir === 'desc' ? '1000-01-01' : '9999-12-31';
                $query->orderByRaw(
                    "COALESCE(matters.deadline, CAST(? AS DATE)) {$sortDir}",
                    [$fallback]
                );

                return true;
                // Earliest upcoming court date; matters without one always sink.
            case 'hearing_date':
                $fallback = $sortDir === 'desc' ? '1000-01-01 00:00:00' : '9999-12-31 23:59:59';
                $query->orderByRaw(
                    "COALESCE((SELECT MIN(start_at) FROM calendar_events WHERE calendar_events.matter_id = matters.id AND calendar_events.deleted_at IS NULL AND is_court_date = ? AND start_at >= ?), ?) {$sortDir}",
                    [true, now()->toDateTimeString(), $fallback]
                );

                return true;
            case 'open_tasks':
                $query->withCount(['tasks as open_tasks_count' => fn ($q) => $q
                    ->whereIn('status', ['todo', 'in_progress'])
                    ->whereNull('completed_at')]);
                $query->orderBy('open_tasks_count', $sortDir);

                return true;
                // Dashboard "Recent matters" view: mirrors the dashboard widget
                // (latest created first). Newest always on top.
            case 'recent':
                $query->orderBy('matters.created_at', 'desc');

                return true;
            default:
                return false;
        }
    }

    /**
     * Closing a file re-checks client money under a row lock, then writes
     * the checklist. Any other save stays a plain write.
     *
     * @param  array<string, mixed>|null  $checklist
     */
    private function saveMatter(Matter $matter, bool $becomingClosed, ?array $checklist, User $actor): void
    {
        if (! $becomingClosed) {
            $matter->save();

            return;
        }

        DB::transaction(function () use ($matter, $checklist, $actor) {
            Matter::query()->whereKey($matter->getKey())->lockForUpdate()->first();
            app(MatterClosureService::class)->assertNil($matter, $actor);
            $matter->save();
            app(MatterClosureService::class)->record($matter, $actor, $checklist ?? []);
        });
    }

    public function applyStarterPack(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorize('update', $matter);
        $matter->ensureMutableBy($request->user());
        $validated = $request->validate([
            'starter_pack' => ['required', \Illuminate\Validation\Rule::in(array_keys(\App\Support\StarterPacks::PACKS))],
        ]);
        app(\App\Services\StarterPackService::class)->apply($matter, $request->user(), $validated['starter_pack']);

        return back()->with('success', 'Starter pack added. The tasks and key dates are on the file for you to review.');
    }

    public function recordAml(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorize('update', $matter);
        $matter->ensureMutableBy($request->user());
        $validated = $request->validate([
            'id_verification_status' => ['required', 'in:verified,checked,clear'],
            'id_verification_notes' => ['nullable', 'string', 'max:500'],
        ]);

        $client = $matter->primaryClientContact();
        abort_unless($client, 422, 'This matter has no client to record an ID / AML check against.');

        $client->forceFill([
            'id_verification_status' => $validated['id_verification_status'],
            'id_verification_checked_at' => now(),
            'id_verification_notes' => $validated['id_verification_notes'] ?? null,
        ])->save();

        activity()
            ->causedBy($request->user())
            ->performedOn($matter)
            ->withProperties([
                'contact_id' => $client->id,
                'status' => $validated['id_verification_status'],
            ])
            ->log('aml_check_recorded');

        return back()->with('success', 'ID / AML check recorded. Nothing was emailed.');
    }

    public function prepareClosingLetter(Request $request, Matter $matter): RedirectResponse
    {
        $this->authorize('view', $matter);
        abort_unless(app(MatterLetterService::class)->userCanAct($request->user(), $matter) || $request->user()->isFirmAdmin(), 403);
        app(MatterLetterService::class)->prepareClosingLetter($matter, $request->user());

        return back()->with('success', 'Draft closing letter prepared. Review it before anything is sent. Nothing has been emailed.');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function inlineClientFromRequest(Request $request): ?array
    {
        if ($request->filled('contact_ids')) {
            return null;
        }

        $client = $request->input('new_client');
        if (! is_array($client) || ! filled($client['name'] ?? null)) {
            return null;
        }

        $type = ($client['type'] ?? 'individual') === 'company' ? 'company' : 'individual';
        if ($type === 'individual' && ! filled($client['last_name'] ?? null)) {
            throw ValidationException::withMessages([
                'new_client.last_name' => 'Please enter the last name.',
            ]);
        }

        return [
            'type' => $type,
            'prefix' => $client['prefix'] ?? null,
            'first_name' => $client['first_name'] ?? null,
            'middle_name' => $client['middle_name'] ?? null,
            'last_name' => $client['last_name'] ?? null,
            'name' => $client['name'],
            'email' => $client['email'] ?? null,
            'phone' => $client['phone'] ?? null,
            'company_number' => $client['company_number'] ?? null,
            'address' => $client['address'] ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function clientUpdatePayload(Matter $matter): array
    {
        $matter->loadMissing(['contacts', 'firm']);
        $client = $matter->primaryClientContact();
        $email = $client?->invoiceEmail();
        $reference = $client?->reference ?: '';
        $subject = trim(($reference !== '' ? $reference.' — ' : '').$matter->matter_number.' — update on your matter');
        $body = "Dear ".($client?->full_name ?: 'Client').",\n\n"
            ."I am writing to update you on ".$matter->name." (".$matter->matter_number.").\n\n"
            ."Kind regards";

        return [
            'last_update_on' => $matter->last_client_update_at
                ? \App\Services\Compliance\UkDate::format($matter->last_client_update_at)
                : null,
            'last_update_note' => $matter->last_client_update_note,
            'interval_days' => $matter->firm?->clientUpdateIntervalDays() ?? 28,
            'mailto' => $email
                ? 'mailto:'.$email.'?subject='.rawurlencode($subject).'&body='.rawurlencode($body)
                : null,
            'client_email' => $email,
            'client_reference' => $reference !== '' ? $reference : null,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function clientAmlPayload(Matter $matter): ?array
    {
        $client = $matter->clientContacts()->first();
        if (! $client) {
            return null;
        }

        $record = \App\Models\AmlVerification::where('firm_id', $matter->firm_id)
            ->where('contact_id', $client->id)
            ->with('verifier:id,full_name')
            ->latest()
            ->first();

        return [
            'contact_id' => $client->id,
            'contact_name' => $client->full_name ?: $client->name,
            'summary' => $record?->summaryLabel() ?? 'Not yet verified',
            'effective_status' => $record?->effectiveStatus() ?? 'unverified',
            'expiring_soon' => $record?->expiringSoon() ?? false,
            'href' => '/contacts/'.$client->id.'#aml',
        ];
    }

}
