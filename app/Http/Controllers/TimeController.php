<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SortsIndexTables;
use App\Models\Expense;
use App\Models\Matter;
use App\Models\TimeEntry;
use App\Models\TimeSession;
use App\Models\User;
use App\Services\Billing\InvoiceWorkflow;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class TimeController extends Controller
{
    use SortsIndexTables;

    public function index(Request $request): Response
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('view_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );

        $user = $request->user();
        $firmId = $user->firm_id;
        $canManageAll = $user->isFirmAdmin();

        $query = TimeEntry::where('firm_id', $firmId)
            ->with(['matter', 'user']);

        $sortBy = $request->input('sort_by');
        $sortDir = $this->normalizeSortDir($request->input('sort_dir'));

        // Time entries are most useful newest-first: default the date column
        // to descending when no direction is explicitly given, so the list
        // is always in date order (newest date first, then newest entry)
        // without the user having to click the header.
        if ($sortBy === 'date' && ! $request->filled('sort_dir')) {
            $sortDir = 'desc';
        }

        $sortApplied = $this->applyTableSort($query, [
            'date' => ['expr' => 'time_entries.date'],
            'matter' => ['expr' => '(SELECT name FROM matters WHERE matters.id = time_entries.matter_id)'],
            'user' => ['expr' => '(SELECT full_name FROM users WHERE users.id = time_entries.user_id)'],
            'activity' => ['expr' => 'time_entries.activity_type'],
            'description' => ['expr' => 'time_entries.description'],
            'duration' => ['expr' => 'time_entries.duration_minutes'],
            'rate' => ['expr' => 'time_entries.rate'],
            'amount' => ['expr' => 'time_entries.amount'],
            'billable' => ['expr' => 'time_entries.billable'],
            'billed' => ['expr' => 'time_entries.billed'],
        ], $sortBy, $sortDir);
        if (! $sortApplied) {
            $sortBy = null;
            $query->orderBy('date', 'desc');
        }
        $query->orderBy('created_at', 'desc');

        if (! $canManageAll) {
            // Staff see their own entries plus entries on assigned matters.
            $query->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhereHas('matter', function ($qq) use ($user) {
                        if ($user->canViewFinances()) {
                            return;
                        }
                        $qq->where('responsible_user_id', $user->id)
                            ->orWhereHas('assignees', fn ($team) => $team->where('users.id', $user->id));
                    });
            });
        }

        if ($request->filled('matter_id')) {
            $query->where('matter_id', $request->matter_id);
        }
        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }
        if ($request->filled('date_from')) {
            $query->where('date', '>=', $request->date_from);
        }
        if ($request->filled('date_to')) {
            $query->where('date', '<=', $request->date_to);
        }
        if ($request->filled('billable')) {
            $query->where('billable', $request->billable === '1');
        }
        if ($request->filled('billed')) {
            $query->where('billed', $request->billed === '1');
        }
        if ($request->filled('activity_type')) {
            $query->where('activity_type', $request->activity_type);
        }
        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('description', 'like', "%{$search}%")
                    ->orWhereHas('matter', fn ($mq) => $mq->where('name', 'like', "%{$search}%"));
            });
        }

        $entries = $query->paginate(25)->withQueryString();
        $entries->getCollection()->each(function ($entry) {
            $entry->matter?->setAppends([]);
        });

        $statsBase = TimeEntry::where('firm_id', $firmId);
        if (! $canManageAll) {
            $statsBase->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                    ->orWhereHas('matter', function ($qq) use ($user) {
                        if ($user->canViewFinances()) {
                            return;
                        }
                        $qq->where('responsible_user_id', $user->id)
                            ->orWhereHas('assignees', fn ($team) => $team->where('users.id', $user->id));
                    });
            });
        }

        $todayMinutes = (int) (clone $statsBase)->whereDate('date', today())->sum('duration_minutes');
        $weekMinutes = (int) (clone $statsBase)->whereBetween('date', [now()->startOfWeek(), now()->endOfWeek()])->sum('duration_minutes');
        $unbilledMinutes = (int) (clone $statsBase)->where('billable', true)->where('billed', false)->sum('duration_minutes');

        $stats = [
            'hours_today' => (float) round($todayMinutes / 60, 2),
            'hours_week' => (float) round($weekMinutes / 60, 2),
            'unbilled_hours' => (float) round($unbilledMinutes / 60, 2),
            'unbilled_amount' => (float) (clone $statsBase)->where('billable', true)->where('billed', false)->sum('amount'),
            'today_minutes' => $todayMinutes,
            'week_minutes' => $weekMinutes,
            'unbilled_minutes' => $unbilledMinutes,
            'entries_today' => (int) (clone $statsBase)->whereDate('date', today())->count(),
        ];

        $timerKey = 'active_timer_'.$user->id;
        $activeTimer = session($timerKey);

        // Backfill: timers started before DB persistence existed live only in
        // the PHP session — persist them now so firm-wide views include them.
        if ($activeTimer && ! TimeSession::where('user_id', $user->id)->exists()) {
            $backfillMatter = Matter::where('id', $activeTimer['matter_id'] ?? null)
                ->where('firm_id', $firmId)
                ->first();

            if ($backfillMatter) {
                TimeSession::create([
                    'firm_id' => $firmId,
                    'user_id' => $user->id,
                    'matter_id' => $backfillMatter->id,
                    'matter_name' => $backfillMatter->name,
                    'matter_number' => $backfillMatter->matter_number,
                    'activity_type' => $activeTimer['activity_type'] ?? 'other',
                    'description' => $activeTimer['description'] ?? null,
                    'rate' => (float) ($activeTimer['rate'] ?? $user->rate_per_hour ?? $user->firm->default_hourly_rate ?? 0),
                    'started_at' => Carbon::parse($activeTimer['started_at']),
                    'paused_at' => ! empty($activeTimer['paused_at']) ? Carbon::parse($activeTimer['paused_at']) : null,
                    'total_paused_seconds' => (int) ($activeTimer['total_paused_seconds'] ?? 0),
                    'status' => ! empty($activeTimer['paused_at']) ? 'paused' : 'active',
                ]);
            }
        }

        // Reverse backfill: session lost (cookie cleared, device switch,
        // server restart) but DB row still exists → restore session so the
        // checkout button is correctly active and elapsed keeps counting.
        if (! $activeTimer) {
            $dbSession = TimeSession::where('user_id', $user->id)->first();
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

        return Inertia::render('Time/Index', [
            'entries' => $entries,
            'stats' => $stats,
            'users' => User::where('firm_id', $firmId)->where('is_active', true)->get(['id', 'full_name', 'rate_per_hour']),
            'matters' => Matter::where('firm_id', $firmId)->visibleTo($user)->whereNotIn('status', ['closed', 'archived'])->orderBy('name')->get(['id', 'name', 'matter_number', 'custom_fields', 'fee_arrangement'])->each(fn ($m) => $m->setAppends([])),
            'filters' => [...$request->only('matter_id', 'user_id', 'billable', 'billed', 'date_from', 'date_to', 'activity_type', 'search'), 'sort_by' => $sortBy, 'sort_dir' => $sortBy ? $sortDir : null],
            'activeTimer' => $activeTimer,
            'defaultRate' => (float) ($user->rate_per_hour ?? $user->firm->default_hourly_rate ?? 0),
            'firmVatRate' => (float) ($user->firm->vat_rate ?? 0),
            'isAdmin' => $canManageAll,
        ]);
    }

    public function store(Request $request): SymfonyResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );

        $user = $request->user();

        $validated = $request->validate([
            'matter_id' => ['required', 'uuid', Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $user->firm_id))],
            'date' => ['required', 'date'],
            'duration_minutes' => ['required', 'integer', 'min:1'],
            'rate' => ['nullable', 'numeric', 'min:0'],
            'billable' => ['boolean'],
            'activity_type' => ['nullable', 'in:advising,drafting,research,court_attendance,travel,telephone,correspondence,meeting,other'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        // Staff may only bill time to matters they can see — and never to
        // a closed archive.
        $matter = Matter::where('id', $validated['matter_id'])->where('firm_id', $user->firm_id)->visibleTo($user)->firstOrFail();
        $matter->ensureMutableBy($user);

        $matterRate = is_array($matter->custom_fields) ? ($matter->custom_fields['hourly_rate'] ?? null) : null;
        $rate = $validated['rate'] ?? ($matterRate !== null && $matterRate !== '' ? (float) $matterRate : ($user->rate_per_hour ?? $user->firm->default_hourly_rate ?? 0));
        $amount = round(((float) $rate) * ($validated['duration_minutes'] / 60), 2);

        $entry = TimeEntry::create([
            'firm_id' => $user->firm_id,
            'matter_id' => $matter->id,
            'user_id' => $user->id,
            'invoice_id' => null,
            'date' => $validated['date'],
            'duration_minutes' => (int) $validated['duration_minutes'],
            'rate' => (float) $rate,
            'amount' => $amount,
            'billable' => (bool) ($validated['billable'] ?? true),
            'billed' => false,
            'activity_type' => $validated['activity_type'] ?? 'other',
            'description' => $validated['description'] ?? null,
            'is_locked' => false,
        ]);

        activity()->causedBy($user)->performedOn($entry)->log('time_logged');

        if ($request->expectsJson()) {
            return response()->json(['entry' => $entry->load(['matter', 'user'])]);
        }

        return back()->with('success', 'Time entry logged.');
    }

    public function update(Request $request, TimeEntry $entry): SymfonyResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('edit_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );

        if ($entry->firm_id !== $request->user()->firm_id) {
            abort(404);
        }
        abort_unless($request->user()->isFirmAdmin() || $entry->user_id === $request->user()->id, 403);

        // Closed matters are frozen archive even for the entry owner: an
        // entry logged before the file closed cannot be rewritten after.
        // Null-safe: if the matter itself is gone there is nothing to protect.
        $entry->matter?->ensureMutableBy($request->user());

        if ($entry->is_locked || $entry->billed || $entry->invoice_id) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Entry is locked or already billed.'], 422);
            }

            return back()->with('error', 'This entry is locked or already on an invoice.');
        }

        $validated = $request->validate([
            'date' => ['sometimes', 'required', 'date'],
            'duration_minutes' => ['sometimes', 'required', 'integer', 'min:1'],
            'rate' => ['nullable', 'numeric', 'min:0'],
            'billable' => ['boolean'],
            'activity_type' => ['nullable', 'in:advising,drafting,research,court_attendance,travel,telephone,correspondence,meeting,other'],
            'description' => ['nullable', 'string', 'max:1000'],
        ]);

        $rate = array_key_exists('rate', $validated) ? ($validated['rate'] ?? $entry->rate) : $entry->rate;
        $dur = $validated['duration_minutes'] ?? $entry->duration_minutes;
        $validated['amount'] = round(((float) $rate) * ($dur / 60), 2);
        $validated['rate'] = (float) $rate;

        $entry->update($validated);
        activity()->causedBy($request->user())->performedOn($entry)->log('updated');

        if ($request->expectsJson()) {
            return response()->json(['entry' => $entry->fresh(['matter', 'user'])]);
        }

        return back()->with('success', 'Time entry updated.');
    }

    public function destroy(Request $request, TimeEntry $entry): SymfonyResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('delete_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );

        if ($entry->firm_id !== $request->user()->firm_id) {
            abort(404);
        }
        abort_unless($request->user()->isFirmAdmin() || $entry->user_id === $request->user()->id, 403);

        // Same freeze as update: owners cannot delete entries off closed files.
        $entry->matter?->ensureMutableBy($request->user());

        if ($entry->is_locked || $entry->billed || $entry->invoice_id) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Entry is locked or billed.'], 422);
            }

            return back()->with('error', 'This entry cannot be deleted.');
        }

        activity()->causedBy($request->user())->performedOn($entry)->log('deleted');
        $entry->delete();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Deleted.']);
        }

        return back()->with('success', 'Time entry deleted.');
    }

    public function checkIn(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $user = $request->user();
        $key = 'active_timer_'.$user->id;

        // Authoritative check: either PHP session OR durable DB row means "already checked in"
        if (session($key) || TimeSession::where('user_id', $user->id)->exists()) {
            // If DB exists but session was lost, restore session so client can checkout
            if (! session($key)) {
                $this->restoreSessionFromDb($user);
            }
            // Name the matter holding the timer: the client shows "already
            // tracking on X" with a link instead of a dead button. Without
            // this the check-in form fails silently on other matter pages.
            $active = TimeSession::where('user_id', $user->id)->first();

            return response()->json([
                'error' => 'Already checked in. Check out first.',
                'active_timer' => $active ? [
                    'matter_id' => $active->matter_id,
                    'matter_name' => $active->matter_name,
                    'matter_number' => $active->matter_number,
                ] : null,
            ], 409);
        }

        $validated = $request->validate([
            'matter_id' => ['required', 'uuid', Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $request->user()->firm_id))],
            'activity_type' => ['nullable', 'in:advising,drafting,research,court_attendance,travel,telephone,correspondence,meeting,other'],
            'description' => ['nullable', 'string', 'max:500'],
            'rate' => ['nullable', 'numeric', 'min:0', 'max:100000'],
        ]);

        // Staff may only start timers on matters they can see — and never
        // on a closed archive.
        $matter = Matter::where('id', $validated['matter_id'])
            ->where('firm_id', $user->firm_id)
            ->visibleTo($user)
            ->firstOrFail();
        $matter->ensureMutableBy($user);

        $session = [
            'matter_id' => $matter->id,
            'matter_name' => $matter->name,
            'matter_number' => $matter->matter_number,
            'started_at' => now()->toIso8601String(),
            'activity_type' => $validated['activity_type'] ?? 'other',
            'description' => $validated['description'] ?? '',
            'paused_at' => null,
            'total_paused_seconds' => 0,
        ];

        $matterRate = is_array($matter->custom_fields) ? ($matter->custom_fields['hourly_rate'] ?? null) : null;
        $defaultRate = ($matterRate !== null && $matterRate !== '') ? (float) $matterRate : (float) ($user->rate_per_hour ?? $user->firm->default_hourly_rate ?? 0);
        // A rate typed into the tracker wins; the client used to send one
        // that validation silently dropped, so custom rates never applied.
        $session['rate'] = isset($validated['rate']) ? (float) $validated['rate'] : $defaultRate;

        session([$key => $session]);

        // Persist for firm-wide visibility (Active Sessions view)
        TimeSession::updateOrCreate(
            ['user_id' => $user->id],
            [
                'firm_id' => $user->firm_id,
                'matter_id' => $matter->id,
                'matter_name' => $matter->name,
                'matter_number' => $matter->matter_number,
                'activity_type' => $session['activity_type'],
                'description' => $session['description'],
                'rate' => $session['rate'],
                'started_at' => now(),
                'paused_at' => null,
                'total_paused_seconds' => 0,
                'status' => 'active',
            ]
        );

        activity()->causedBy($user)->log('checked_in_to_matter:'.$matter->name);

        return response()->json(['session' => $session]);
    }

    public function checkOut(Request $request): SymfonyResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $user = $request->user();
        $key = 'active_timer_'.$user->id;
        $sess = session($key);

        // Session affinity fix: if PHP session is gone but DB row remains
        // (cookie cleared, device switch, server restart, forgotten overnight),
        // hydrate the session from the DB so checkout still works.
        if (! $sess) {
            $sess = $this->restoreSessionFromDb($user);
        }

        if (! $sess) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'No active session.'], 404);
            }

            return back()->with('error', 'No active check-in session.');
        }

        $validated = $request->validate([
            'description' => ['nullable', 'string', 'max:1000'],
            'activity_type' => ['nullable', 'in:advising,drafting,research,court_attendance,travel,telephone,correspondence,meeting,other'],
            'billable' => ['boolean'],
            'rate' => ['nullable', 'numeric', 'min:0'],
        ]);

        $startedAt = Carbon::parse($sess['started_at']);
        $durationMinutes = (int) max(1, $startedAt->diffInMinutes(now()) - (($sess['total_paused_seconds'] ?? 0) / 60));

        // If currently paused, also subtract the current pause duration
        if (! empty($sess['paused_at'])) {
            $currentPause = Carbon::parse($sess['paused_at'])->diffInSeconds(now());
            $durationMinutes = (int) max(1, $startedAt->diffInMinutes(now()) - (($sess['total_paused_seconds'] + $currentPause) / 60));
        }

        $matter = Matter::where('id', $sess['matter_id'])
            ->where('firm_id', $user->firm_id)
            ->firstOrFail();
        $matter->ensureMutableBy($user);

        $matterRateField = is_array($matter->custom_fields) ? ($matter->custom_fields['hourly_rate'] ?? null) : null;
        $matterRate = ($matterRateField !== null && $matterRateField !== '') ? (float) $matterRateField : null;
        $fallbackRate = $matterRate ?? (float) ($user->rate_per_hour ?? $user->firm->default_hourly_rate ?? 0);
        // Explicit checkout rate wins, then the rate captured at check-in,
        // then the defaults — so a rate typed at Start never silently
        // reverts when the checkout form leaves it empty.
        $rate = array_key_exists('rate', $validated) && $validated['rate'] !== null ? (float) $validated['rate'] : (float) ($sess['rate'] ?? $fallbackRate);
        $amount = round(((float) $rate) * ($durationMinutes / 60), 2);

        $entry = TimeEntry::create([
            'firm_id' => $user->firm_id,
            'matter_id' => $matter->id,
            'user_id' => $user->id,
            'invoice_id' => null,
            'date' => today()->toDateString(),
            'duration_minutes' => $durationMinutes,
            'rate' => (float) $rate,
            'amount' => $amount,
            'billable' => (bool) ($validated['billable'] ?? true),
            'billed' => false,
            'activity_type' => $validated['activity_type'] ?? $sess['activity_type'] ?? 'other',
            'description' => $validated['description'] ?? $sess['description'] ?? null,
            'is_locked' => false,
        ]);

        session()->forget($key);
        TimeSession::where('user_id', $user->id)->delete();

        activity()->causedBy($user)->performedOn($entry)->log('checked_out');

        $h = intdiv($durationMinutes, 60);
        $m = $durationMinutes % 60;
        $timeStr = $h > 0 ? "{$h}h {$m}m" : "{$m}m";

        if ($request->expectsJson()) {
            return response()->json(['entry' => $entry->load(['matter', 'user']), 'duration_minutes' => $durationMinutes]);
        }

        return back()->with('success', "Checked out. {$timeStr} logged to {$matter->name}.");
    }

    public function discardSession(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $key = 'active_timer_'.$request->user()->id;
        $sess = session($key) ?? $this->restoreSessionFromDb($request->user());
        $dbExists = TimeSession::where('user_id', $request->user()->id)->exists();

        if ($sess || $dbExists) {
            activity()->causedBy($request->user())->log('session_discarded:'.($sess['matter_name'] ?? $sess['matter_number'] ?? 'unknown'));
            session()->forget($key);
            TimeSession::where('user_id', $request->user()->id)->delete();
        }

        return response()->json(['discarded' => true]);
    }

    public function pauseSession(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $key = 'active_timer_'.$request->user()->id;
        $sess = session($key);

        if (! $sess) {
            $sess = $this->restoreSessionFromDb($request->user());
        }

        if (! $sess) {
            return response()->json(['error' => 'No active session.'], 404);
        }

        if (! empty($sess['paused_at'])) {
            return response()->json(['error' => 'Session is already paused.'], 409);
        }

        $sess['paused_at'] = now()->toIso8601String();
        session([$key => $sess]);

        TimeSession::where('user_id', $request->user()->id)->update([
            'status' => 'paused',
            'paused_at' => now(),
        ]);

        return response()->json(['session' => $sess]);
    }

    public function resumeSession(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $key = 'active_timer_'.$request->user()->id;
        $sess = session($key);

        if (! $sess) {
            $sess = $this->restoreSessionFromDb($request->user());
        }

        if (! $sess) {
            return response()->json(['error' => 'No active session.'], 404);
        }

        if (empty($sess['paused_at'])) {
            return response()->json(['error' => 'Session is not paused.'], 409);
        }

        $pausedAt = Carbon::parse($sess['paused_at']);
        $pausedSeconds = (int) $pausedAt->diffInSeconds(now());
        $sess['total_paused_seconds'] = ($sess['total_paused_seconds'] ?? 0) + $pausedSeconds;
        $sess['paused_at'] = null;
        session([$key => $sess]);

        TimeSession::where('user_id', $request->user()->id)->update([
            'status' => 'active',
            'total_paused_seconds' => \DB::raw('total_paused_seconds + '.$pausedSeconds),
            'paused_at' => null,
        ]);

        return response()->json(['session' => $sess]);
    }

    public function startTimer(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $validated = $request->validate([
            'matter_id' => ['required', 'uuid', Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $request->user()->firm_id))],
        ]);

        $matter = Matter::where('id', $validated['matter_id'])
            ->where('firm_id', $request->user()->firm_id)
            ->visibleTo($request->user())
            ->firstOrFail();
        $matter->ensureMutableBy($request->user());

        $timer = [
            'matter_id' => $matter->id,
            'matter_name' => $matter->name,
            'matter_number' => $matter->matter_number,
            'started_at' => now()->toIso8601String(),
            'activity_type' => 'other',
            'description' => '',
        ];

        session(['active_timer_'.$request->user()->id => $timer]);

        TimeSession::updateOrCreate(
            ['user_id' => $request->user()->id],
            [
                'firm_id' => $request->user()->firm_id,
                'matter_id' => $matter->id,
                'matter_name' => $matter->name,
                'matter_number' => $matter->matter_number,
                'activity_type' => 'other',
                'description' => null,
                'rate' => (float) ($request->user()->rate_per_hour ?? $matter->firm->default_hourly_rate ?? 0),
                'started_at' => now(),
                'paused_at' => null,
                'total_paused_seconds' => 0,
                'status' => 'active',
            ]
        );

        return response()->json(['timer' => $timer, 'session' => $timer]);
    }

    public function stopTimer(Request $request): JsonResponse
    {
        abort_unless($request->user()->is_active, 403);
        abort_unless(
            $request->user()->isFirmAdmin()
                || $request->user()->hasPermissionTo('create_time_entries')
                || $request->user()->hasPermissionTo('manage_time_entries'),
            403
        );
        $key = 'active_timer_'.$request->user()->id;
        $timer = session($key);

        if (! $timer) {
            $timer = $this->restoreSessionFromDb($request->user());
        }

        if (! $timer) {
            return response()->json(['error' => 'No active timer.'], 404);
        }

        $startedAt = Carbon::parse($timer['started_at']);
        $durationMinutes = (int) max(1, $startedAt->diffInMinutes(now()));

        session()->forget($key);
        TimeSession::where('user_id', $request->user()->id)->delete();

        return response()->json([
            'matter_id' => $timer['matter_id'],
            'matter_name' => $timer['matter_name'],
            'started_at' => $timer['started_at'],
            'duration_minutes' => $durationMinutes,
        ]);
    }

    /**
     * Firm-wide view of live check-in sessions: who is working on which matter.
     */
    public function sessions(Request $request): Response
    {
        abort_unless($request->user()->is_active && $request->user()->isFirmAdmin(), 403);

        $firmId = $request->user()->firm_id;

        $sessions = TimeSession::where('firm_id', $firmId)
            ->with(['user:id,full_name,rate_per_hour', 'matter:id,name,matter_number,status,custom_fields'])
            ->orderBy('started_at')
            ->get()
            ->map(fn (TimeSession $s) => [
                'id' => $s->id,
                'status' => $s->status,
                'started_at' => $s->started_at->toIso8601String(),
                'paused_at' => $s->paused_at?->toIso8601String(),
                'total_paused_seconds' => $s->total_paused_seconds,
                'elapsed_minutes' => $s->elapsed_minutes,
                'activity_type' => $s->activity_type,
                'description' => $s->description,
                'rate' => (float) $s->rate,
                'live_amount' => round(((float) $s->rate) * ($s->elapsed_minutes / 60), 2),
                'user' => $s->user ? ['id' => $s->user->id, 'full_name' => $s->user->full_name] : null,
                'matter' => $s->matter ? [
                    'id' => $s->matter->id,
                    'name' => $s->matter->name,
                    'matter_number' => $s->matter->matter_number,
                    'status' => $s->matter->status,
                ] : null,
            ]);

        $stats = [
            'active_count' => $sessions->where('status', 'active')->count(),
            'paused_count' => $sessions->where('status', 'paused')->count(),
            'live_minutes' => $sessions->sum('elapsed_minutes'),
            'live_amount' => round($sessions->sum('live_amount'), 2),
            'tracked_employees' => User::where('firm_id', $firmId)->where('is_active', true)->count(),
        ];

        return Inertia::render('Time/Sessions', [
            'sessions' => $sessions->values()->toArray(),
            'stats' => $stats,
        ]);
    }

    public function createInvoice(Request $request): SymfonyResponse
    {
        abort_unless($request->user()->canManageFinances(), 403);

        $user = $request->user();
        $firmId = $user->firm_id;

        $validated = $request->validate([
            'entry_ids' => ['required', 'array', 'min:1'],
            'entry_ids.*' => ['uuid'],
            'expense_ids' => ['nullable', 'array'],
            'expense_ids.*' => ['uuid'],
            'due_date' => ['required', 'date'],
            'notes' => ['nullable', 'string'],
        ]);

        $entries = TimeEntry::whereIn('id', $validated['entry_ids'])
            ->where('firm_id', $firmId)
            ->where('billed', false)
            ->whereNull('invoice_id')
            ->whereHas('matter', fn ($q) => $q->visibleTo($user))
            ->with(['user'])
            ->get();

        // Every requested entry must be found, unbilled, in this firm and on
        // a matter this user can see. Otherwise a crafted request could bill
        // a subset while appearing to succeed.
        if ($entries->count() !== count($validated['entry_ids'])) {
            return back()->with('error', 'Some selected time entries are invalid, already billed, or on a matter you cannot access.');
        }

        $matterIds = $entries->pluck('matter_id')->unique();
        if ($matterIds->count() > 1) {
            return back()->with('error', 'All entries must belong to the same matter to create one invoice.');
        }

        $matter = Matter::where('id', $matterIds->first())
            ->where('firm_id', $firmId)
            ->visibleTo($user)
            ->first();

        abort_unless($matter, 403);

        // Closed files are read-only for everyone except firm admins.
        $matter->ensureMutableBy($user);

        $expenses = collect();
        if (! empty($validated['expense_ids'])) {
            $expenses = Expense::whereIn('id', $validated['expense_ids'])
                ->where('firm_id', $firmId)
                ->where('matter_id', $matter->id)
                ->where('billed', false)
                ->whereNull('invoice_id')
                ->get();

            if ($expenses->count() !== count($validated['expense_ids'])) {
                return back()->with('error', 'Some selected expenses are invalid, already billed, or belong to another matter.');
            }
        }

        $invoice = app(InvoiceWorkflow::class)->draftFromSelection(
            $matter,
            $user,
            $entries,
            $expenses,
            $validated['due_date'],
            $validated['notes'] ?? null,
        );

        return redirect()->route('billing.show', $invoice)
            ->with('success', 'Draft invoice prepared. Time is marked as billed when the invoice is approved. Nothing has been sent.');
    }

    /**
     * Restore an active timer from the durable DB row when the ephemeral
     * PHP session has been lost (cookie cleared, device switch, server
     * restart, session expiry). This is the root fix for "checkout button
     * inactive while timer keeps counting" on production.
     *
     * @return array|null Restored session array or null if no DB row
     */
    private function restoreSessionFromDb(User $user): ?array
    {
        $db = TimeSession::where('user_id', $user->id)->first();
        if (! $db) {
            return null;
        }

        $key = 'active_timer_'.$user->id;
        $sess = [
            'matter_id' => $db->matter_id,
            'matter_name' => $db->matter_name,
            'matter_number' => $db->matter_number,
            'started_at' => $db->started_at->toIso8601String(),
            'activity_type' => $db->activity_type,
            'description' => $db->description ?? '',
            'paused_at' => $db->paused_at?->toIso8601String(),
            'total_paused_seconds' => (int) $db->total_paused_seconds,
            'rate' => (float) $db->rate,
        ];
        session([$key => $sess]);

        return $sess;
    }
}
