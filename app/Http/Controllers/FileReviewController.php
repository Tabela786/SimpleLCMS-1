<?php

namespace App\Http\Controllers;

use App\Models\FileReview;
use App\Models\FileReviewAction;
use App\Models\Matter;
use App\Models\Task;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class FileReviewController extends Controller
{
    public function index(Request $request): Response
    {
        $this->ensureSupervisor($request->user());
        $firmId = $request->user()->firm_id;

        $reviews = FileReview::query()
            ->where('firm_id', $firmId)
            ->with(['matter:id,matter_number,name', 'reviewer:id,full_name'])
            ->orderByDesc('reviewed_on')
            ->orderByDesc('created_at')
            ->limit(100)
            ->get();

        $neverReviewed = Matter::query()
            ->where('firm_id', $firmId)
            ->open()
            ->whereDoesntHave('fileReviews')
            ->with('responsibleUser:id,full_name')
            ->orderBy('opened_at')
            ->limit(200)
            ->get(['id', 'matter_number', 'name', 'status', 'responsible_user_id', 'opened_at']);

        $matters = Matter::query()
            ->where('firm_id', $firmId)
            ->open()
            ->orderBy('matter_number')
            ->get(['id', 'matter_number', 'name']);

        return Inertia::render('FileCare/Reviews', [
            'reviews' => $reviews,
            'neverReviewed' => $neverReviewed,
            'neverReviewedCount' => Matter::query()->where('firm_id', $firmId)->open()->whereDoesntHave('fileReviews')->count(),
            'matters' => $matters,
        ]);
    }

    public function store(Request $request, Matter $matter): RedirectResponse
    {
        $this->ensureSupervisor($request->user());
        $this->authorize('supervise', $matter);

        $validated = $request->validate([
            'reviewed_on' => ['required', 'date', 'before_or_equal:today'],
            'rating' => ['required', 'in:red,amber,green'],
            'comments' => ['required', 'string', 'max:5000'],
            'actions' => ['nullable', 'array', 'max:20'],
            'actions.*.text' => ['required', 'string', 'max:500'],
            'actions.*.make_task' => ['nullable', 'boolean'],
        ]);

        DB::transaction(function () use ($request, $matter, $validated) {
            $review = FileReview::create([
                'firm_id' => $matter->firm_id,
                'matter_id' => $matter->id,
                'reviewer_id' => $request->user()->id,
                'reviewed_on' => $validated['reviewed_on'],
                'rating' => $validated['rating'],
                'comments' => $validated['comments'],
            ]);

            foreach ($validated['actions'] ?? [] as $action) {
                $text = trim((string) ($action['text'] ?? ''));
                if ($text === '') {
                    continue;
                }
                $taskId = null;
                $makeTask = filter_var($action['make_task'] ?? false, FILTER_VALIDATE_BOOLEAN);
                if ($makeTask) {
                    $task = Task::create([
                        'firm_id' => $matter->firm_id,
                        'matter_id' => $matter->id,
                        'assignee_id' => $matter->responsible_user_id,
                        'created_by_id' => $request->user()->id,
                        'title' => $text,
                        'description' => 'Follow-up from a file review on '.$validated['reviewed_on'].'.',
                        'priority' => 'medium',
                        'status' => 'todo',
                    ]);
                    $taskId = $task->id;
                }

                FileReviewAction::create([
                    'firm_id' => $matter->firm_id,
                    'file_review_id' => $review->id,
                    'description' => $text,
                    'task_id' => $taskId,
                ]);
            }

            activity()
                ->causedBy($request->user())
                ->performedOn($matter)
                ->withProperties([
                    'file_review_id' => $review->id,
                    'rating' => $review->rating,
                    'reviewed_on' => $validated['reviewed_on'],
                ])
                ->log('file_review_recorded');
        });

        return back()->with('success', 'File review recorded.');
    }

    private function ensureSupervisor($user): void
    {
        abort_unless($user->is_active, 403);
        abort_unless(
            $user->isFirmAdmin() || $user->hasPermissionTo('manage_supervision'),
            403
        );
    }
}
