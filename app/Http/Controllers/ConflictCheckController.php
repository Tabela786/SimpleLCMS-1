<?php

namespace App\Http\Controllers;

use App\Models\ConflictCheck;
use App\Models\Contact;
use App\Models\Matter;
use App\Models\User;
use App\Services\ConflictSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ConflictCheckController extends Controller
{
    public function __construct(private ConflictSearch $search) {}

    public function index(Request $request): Response
    {
        $this->ensureCanSearch($request->user());

        $firmId = $request->user()->firm_id;
        $with = ['performer:id,full_name', 'reviewer:id,full_name', 'matter:id,matter_number,name'];

        $awaiting = ConflictCheck::where('firm_id', $firmId)
            ->where('result', ConflictCheck::RESULT_FOUND)
            ->with($with)
            ->orderByDesc('performed_at')
            ->limit(50)
            ->get()
            ->map(fn (ConflictCheck $check) => $check->present());

        $recent = ConflictCheck::where('firm_id', $firmId)
            ->with($with)
            ->orderByDesc('performed_at')
            ->limit(30)
            ->get()
            ->map(fn (ConflictCheck $check) => $check->present());

        return Inertia::render('ConflictChecks/Index', [
            'awaiting' => $awaiting,
            'recent' => $recent,
            'canClearConflicts' => $request->user()->hasPermissionTo('conflicts.clear'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->ensureCanSearch($request->user());

        $validated = $this->validatedSubjects($request);
        $check = $this->record($request->user(), $validated['subjects'], $validated['contact_id'] ?? null, $validated['matter_id'] ?? null);

        if ($request->expectsJson()) {
            return response()->json(['conflict_check' => $check->present()]);
        }

        return back()->with('success', $check->result === ConflictCheck::RESULT_CLEAR
            ? 'Conflict check clear. Nothing in this firm\'s records matched.'
            : 'Conflict check recorded. A possible conflict needs a partner to review it.');
    }

    /**
     * Search this firm before a matter exists. The result is kept so it can
     * be saved onto the matter when the file is opened. It does not block
     * the person from opening the file later.
     */
    public function precheck(Request $request): JsonResponse
    {
        $this->ensureCanSearch($request->user());

        $validated = $this->validatedSubjects($request);
        $check = $this->record($request->user(), $validated['subjects'], $validated['contact_id'] ?? null, null);

        if (filled($request->input('notes'))) {
            $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);
            $check->update(['notes' => $request->input('notes')]);
        }

        return response()->json([
            'conflict_check' => $check->fresh(['performer:id,full_name', 'reviewer:id,full_name', 'matter:id,matter_number,name'])->present(),
            'summary' => $check->result === ConflictCheck::RESULT_CLEAR
                ? 'No conflicts found'
                : 'Possible matches found',
        ]);
    }

    public function show(Request $request, ConflictCheck $conflictCheck): Response
    {
        $this->ensureCanSearch($request->user());
        abort_unless($conflictCheck->firm_id === $request->user()->firm_id, 404);

        $conflictCheck->load(['performer:id,full_name', 'reviewer:id,full_name', 'matter:id,matter_number,name', 'contact:id,name']);

        return Inertia::render('ConflictChecks/Show', [
            'check' => $conflictCheck->present(),
            'canClearConflicts' => $request->user()->hasPermissionTo('conflicts.clear'),
        ]);
    }

    public function review(Request $request, ConflictCheck $conflictCheck): JsonResponse|RedirectResponse
    {
        $user = $request->user();
        abort_unless($user->hasPermissionTo('conflicts.clear'), 403);
        abort_unless($conflictCheck->firm_id === $user->firm_id, 404);

        if ($conflictCheck->result !== ConflictCheck::RESULT_FOUND) {
            throw ValidationException::withMessages([
                'decision' => 'Only a possible conflict that is waiting for review can be decided.',
            ]);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in([ConflictCheck::RESULT_CLEARED, ConflictCheck::RESULT_CONFIRMED])],
            'reason' => ['required', 'string', 'min:10', 'max:2000'],
        ]);

        $conflictCheck->update([
            'result' => $validated['decision'],
            'review_reason' => $validated['reason'],
            'reviewed_by_id' => $user->id,
            'reviewed_at' => now(),
        ]);

        if ($validated['decision'] === ConflictCheck::RESULT_CLEARED && $conflictCheck->contact_id) {
            Contact::where('firm_id', $user->firm_id)
                ->where('id', $conflictCheck->contact_id)
                ->update(['conflict_check_cleared_at' => now()]);
        }

        activity()
            ->causedBy($user)
            ->performedOn($conflictCheck)
            ->withProperties([
                'decision' => $validated['decision'],
                'reason' => $validated['reason'],
            ])
            ->log('conflict_check_reviewed');

        $conflictCheck->load(['performer:id,full_name', 'reviewer:id,full_name', 'matter:id,matter_number,name']);

        if ($request->expectsJson()) {
            return response()->json(['conflict_check' => $conflictCheck->present()]);
        }

        $message = $validated['decision'] === ConflictCheck::RESULT_CLEARED
            ? 'Conflict reviewed and cleared. The reason has been kept on the file.'
            : 'Conflict confirmed. The firm must not act.';

        return back()->with('success', $message);
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     */
    public function record(User $user, array $subjects, ?string $contactId, ?string $matterId): ConflictCheck
    {
        $matches = $this->search->search($user->firm_id, $subjects);
        $names = collect($subjects)->pluck('name')->filter()->implode('; ');

        $check = ConflictCheck::create([
            'firm_id' => $user->firm_id,
            'matter_id' => $matterId,
            'contact_id' => $contactId,
            'performed_by_id' => $user->id,
            'search_term' => mb_substr($names !== '' ? $names : 'Conflict search', 0, 250),
            'search_terms' => [
                'subjects' => $subjects,
                'contact_ids' => collect($subjects)->pluck('contact_id')->filter()->values()->all(),
            ],
            'matches' => $matches,
            'result' => $matches === [] ? ConflictCheck::RESULT_CLEAR : ConflictCheck::RESULT_FOUND,
            'performed_at' => now(),
        ]);

        activity()
            ->causedBy($user)
            ->performedOn($check)
            ->withProperties([
                'result' => $check->result,
                'search_term' => $check->search_term,
                'match_count' => count($matches),
            ])
            ->log('conflict_check_run');

        $check->load(['performer:id,full_name', 'reviewer:id,full_name', 'matter:id,matter_number,name']);

        return $check;
    }

    /**
     * A pre-matter check is optional. When one is supplied it must belong
     * to this firm, cover the people on the file, and not already sit on
     * another matter. A possible match can be kept with a note. A confirmed
     * conflict still stops the file from being opened.
     *
     * @param  list<string>  $names
     */
    public function assertOpeningCheck(User $user, ?string $checkId, array $names): ?ConflictCheck
    {
        $check = $this->findOwn($user, $checkId);
        if ($checkId !== null && $checkId !== '' && $check === null) {
            throw ValidationException::withMessages([
                'conflict_check_id' => 'That conflict check could not be found for this firm.',
            ]);
        }
        if ($check === null) {
            return null;
        }

        if ($check->result === ConflictCheck::RESULT_CONFIRMED) {
            throw ValidationException::withMessages([
                'conflict_check_id' => 'This matter cannot be opened. This check confirmed a conflict. The firm must not act.',
            ]);
        }

        if ($check->matter_id !== null) {
            throw ValidationException::withMessages([
                'conflict_check_id' => 'This conflict check has already been used for another matter. Run a new check.',
            ]);
        }

        if (! $check->coversNames($names)) {
            throw ValidationException::withMessages([
                'conflict_check_id' => 'The conflict check does not cover everyone on this matter. Run it again.',
            ]);
        }

        return $check;
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedSubjects(Request $request): array
    {
        $firmId = $request->user()->firm_id;

        return $request->validate([
            'contact_id' => ['nullable', 'uuid', Rule::exists('contacts', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'matter_id' => ['nullable', 'uuid', Rule::exists('matters', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'subjects' => ['required', 'array', 'min:1', 'max:20'],
            'subjects.*.name' => ['required', 'string', 'max:255'],
            'subjects.*.role' => ['nullable', 'string', 'max:50'],
            'subjects.*.type' => ['nullable', 'in:individual,company'],
            'subjects.*.email' => ['nullable', 'string', 'max:255'],
            'subjects.*.phone' => ['nullable', 'string', 'max:50'],
            'subjects.*.date_of_birth' => ['nullable', 'string', 'max:20'],
            'subjects.*.postcode' => ['nullable', 'string', 'max:20'],
            'subjects.*.company_number' => ['nullable', 'string', 'max:30'],
            'subjects.*.contact_id' => ['nullable', 'uuid', Rule::exists('contacts', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
        ]);
    }

    public function assertPartyCheck(User $user, Matter $matter, ?string $checkId, string $name): ConflictCheck
    {
        $check = $this->findOwn($user, $checkId);
        if ($check === null) {
            throw ValidationException::withMessages([
                'conflict_recheck' => 'Run a conflict check for this party before adding them. A new party on an open matter has to be checked against the firm\'s records.',
            ]);
        }

        if ($check->matter_id !== null && $check->matter_id !== $matter->id) {
            throw ValidationException::withMessages([
                'conflict_recheck' => 'That conflict check belongs to a different matter. Run a new check for this party.',
            ]);
        }

        $this->assertDecisionAllowsActing($check, 'conflict_recheck', 'This party cannot be added.');

        if (! $check->coversNames([$name])) {
            throw ValidationException::withMessages([
                'conflict_recheck' => 'The conflict check does not cover this party. Run it again with their name.',
            ]);
        }

        return $check;
    }

    private function assertDecisionAllowsActing(ConflictCheck $check, string $key, string $prefix): void
    {
        if ($check->result === ConflictCheck::RESULT_CONFIRMED) {
            throw ValidationException::withMessages([
                $key => $prefix.' This check confirmed a conflict. The firm must not act.',
            ]);
        }

        if ($check->result === ConflictCheck::RESULT_FOUND) {
            throw ValidationException::withMessages([
                $key => $prefix.' A possible conflict must be reviewed and cleared, with a written reason, before anyone can proceed.',
            ]);
        }

        if (! $check->allowsOpening()) {
            throw ValidationException::withMessages([
                $key => $prefix.' The conflict check is not clear.',
            ]);
        }
    }

    private function findOwn(User $user, ?string $checkId): ?ConflictCheck
    {
        if ($checkId === null || $checkId === '') {
            return null;
        }

        return ConflictCheck::where('firm_id', $user->firm_id)->where('id', $checkId)->first();
    }

    private function ensureCanSearch(User $user): void
    {
        abort_unless($user->is_active && (
            $user->hasPermissionTo('view_contacts')
            || $user->hasPermissionTo('view_matters')
            || $user->hasPermissionTo('create_matters')
            || $user->hasPermissionTo('conflicts.clear')
        ), 403);
    }
}
