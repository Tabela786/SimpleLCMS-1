<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\FileCare\HolidayCoverList;
use App\Support\UkDate;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

class HolidayCoverController extends Controller
{
    public function __construct(private HolidayCoverList $cover) {}

    public function index(Request $request): InertiaResponse
    {
        [$feeEarner, $from, $to] = $this->resolve($request);

        return Inertia::render('FileCare/HolidayCover', [
            'feeEarner' => ['id' => $feeEarner->id, 'full_name' => $feeEarner->full_name],
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'items' => $this->cover->items($feeEarner, $from, $to),
            'colleagues' => $this->colleagues($request->user()),
            'feeEarners' => $this->canViewOthers($request->user()) ? $this->colleagues($request->user()) : [],
            'canGrantAccess' => $this->cover->canGrantFileAccess($request->user()),
        ]);
    }

    public function print(Request $request): Response
    {
        [$feeEarner, $from, $to] = $this->resolve($request);

        return response()->view('file-care.cover-list', $this->viewData($request, $feeEarner, $from, $to, false));
    }

    public function pdf(Request $request): Response
    {
        [$feeEarner, $from, $to] = $this->resolve($request);
        $data = $this->viewData($request, $feeEarner, $from, $to, true);

        activity()
            ->causedBy($request->user())
            ->withProperties(['fee_earner_id' => $feeEarner->id, 'from' => $from->toDateString(), 'to' => $to->toDateString()])
            ->log('holiday_cover_downloaded');

        $pdf = Pdf::loadView('file-care.cover-list', $data)->setPaper('a4');

        return $pdf->download('holiday-cover-'.$from->format('d.m.Y').'-to-'.$to->format('d.m.Y').'.pdf');
    }

    public function assign(Request $request): RedirectResponse
    {
        [$feeEarner, $from, $to] = $this->resolve($request);
        $validated = $request->validate([
            'item_type' => ['required', 'in:task,calendar_event'],
            'item_id' => ['required', 'uuid'],
            'cover_user_id' => ['nullable', 'uuid'],
        ]);

        $this->cover->assign(
            $request->user(),
            $feeEarner,
            $from,
            $to,
            $validated['item_type'],
            $validated['item_id'],
            $validated['cover_user_id'] ?? null,
        );

        return redirect()
            ->route('holiday-cover.index', $request->only(['user_id', 'from', 'to']))
            ->with('success', $this->savedMessage($request->user(), $validated['cover_user_id'] ?? null));
    }

    public function assignAll(Request $request): RedirectResponse
    {
        [$feeEarner, $from, $to] = $this->resolve($request);
        $validated = $request->validate([
            'cover_user_id' => ['nullable', 'uuid'],
        ]);

        $count = $this->cover->assignAll(
            $request->user(),
            $feeEarner,
            $from,
            $to,
            $validated['cover_user_id'] ?? null,
        );

        $message = $count === 0
            ? 'Nothing in these dates to assign.'
            : $this->savedMessage($request->user(), $validated['cover_user_id'] ?? null);

        return redirect()
            ->route('holiday-cover.index', $request->only(['user_id', 'from', 'to']))
            ->with('success', $message);
    }

    /**
     * @return array{0: User, 1: Carbon, 2: Carbon}
     */
    private function resolve(Request $request): array
    {
        $user = $request->user();
        abort_unless($user->is_active, 403);
        abort_unless(
            $user->isFirmAdmin()
            || $user->hasPermissionTo('view_matters')
            || $user->hasPermissionTo('view_all_matters')
            || $user->hasPermissionTo('view_tasks')
            || $user->hasPermissionTo('view_calendar'),
            403
        );

        $validated = $request->validate([
            'user_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $from = Carbon::parse($validated['from'] ?? now()->toDateString())->startOfDay();
        $to = Carbon::parse($validated['to'] ?? now()->addDays(14)->toDateString())->endOfDay();
        if ($to->lt($from)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        if ($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) > 366) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'to' => 'Choose a period of a year or less.',
            ]);
        }

        $feeEarner = $user;
        if (! empty($validated['user_id']) && $validated['user_id'] !== $user->id) {
            abort_unless($this->canViewOthers($user), 403, 'You can only open your own holiday cover list.');
            $feeEarner = User::where('firm_id', $user->firm_id)->where('is_active', true)->findOrFail($validated['user_id']);
        }

        return [$feeEarner, $from, $to];
    }

    private function canViewOthers(User $user): bool
    {
        return $user->isFirmAdmin()
            || $user->hasPermissionTo('view_all_matters')
            || $user->hasPermissionTo('manage_assignments');
    }

    /**
     * @return \Illuminate\Support\Collection<int, array{id: string, full_name: string}>
     */
    private function colleagues(User $user)
    {
        return User::where('firm_id', $user->firm_id)
            ->where('is_active', true)
            ->orderBy('full_name')
            ->get(['id', 'full_name'])
            ->map(fn (User $colleague) => ['id' => $colleague->id, 'full_name' => $colleague->full_name])
            ->values();
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(Request $request, User $feeEarner, Carbon $from, Carbon $to, bool $forPdf): array
    {
        return [
            'forPdf' => $forPdf,
            'firmName' => $request->user()->firm?->name,
            'feeEarner' => $feeEarner->full_name,
            'fromLabel' => UkDate::format($from),
            'toLabel' => UkDate::format($to),
            'items' => $this->cover->items($feeEarner, $from, $to),
            'pdfUrl' => route('holiday-cover.pdf', [
                'user_id' => $feeEarner->id,
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ]),
        ];
    }

    private function savedMessage(User $actor, ?string $coverUserId): string
    {
        if ($coverUserId === null || $coverUserId === '') {
            return 'Cover name removed from the list. Their access to the file is unchanged.';
        }
        if ($this->cover->canGrantFileAccess($actor)) {
            return 'Cover saved, and they can now open the file.';
        }

        return 'Cover saved on the list. This does not change who can open the file — a manager can grant that.';
    }
}
