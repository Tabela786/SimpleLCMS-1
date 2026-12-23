<?php

namespace App\Http\Controllers;

use App\Models\ComplianceRegisterEntry;
use App\Models\Matter;
use App\Services\Compliance\UkDate;
use App\Services\SraAuditReady\SraAuditReadyAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class ComplianceRegisterController extends Controller
{
    public function __construct(private SraAuditReadyAccess $access) {}

    public function index(Request $request): Response
    {
        $firm = $this->access->abortUnlessOverseer($request->user());
        $type = $request->string('type')->toString();
        if (! in_array($type, ComplianceRegisterEntry::TYPES, true)) {
            $type = 'breach';
        }

        $entries = ComplianceRegisterEntry::query()
            ->where('firm_id', $firm->id)
            ->where('type', $type)
            ->with(['matter:id,matter_number,name', 'recorder:id,full_name'])
            ->orderByDesc('occurred_on')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (ComplianceRegisterEntry $entry) => $this->present($entry));

        $matters = Matter::query()
            ->where('firm_id', $firm->id)
            ->orderBy('matter_number')
            ->get(['id', 'matter_number', 'name']);

        return Inertia::render('Compliance/Registers', [
            'type' => $type,
            'entries' => $entries,
            'matters' => $matters,
            'counts' => [
                'breach' => ComplianceRegisterEntry::where('firm_id', $firm->id)->where('type', 'breach')->count(),
                'complaint' => ComplianceRegisterEntry::where('firm_id', $firm->id)->where('type', 'complaint')->count(),
                'undertaking' => ComplianceRegisterEntry::where('firm_id', $firm->id)->where('type', 'undertaking')->count(),
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();
        $firm = $this->access->abortUnlessOverseer($user);

        $data = $request->validate([
            'type' => ['required', 'in:breach,complaint,undertaking'],
            'title' => ['required', 'string', 'max:255'],
            'details' => ['required', 'string', 'max:5000'],
            'occurred_on' => ['required', 'date'],
            'due_on' => ['nullable', 'date'],
            'matter_id' => ['nullable', 'uuid'],
        ]);

        if (! empty($data['matter_id'])) {
            $matter = Matter::where('firm_id', $firm->id)->where('id', $data['matter_id'])->first();
            abort_unless($matter, 404);
        }

        $entry = ComplianceRegisterEntry::create([
            'firm_id' => $firm->id,
            'type' => $data['type'],
            'title' => $data['title'],
            'details' => $data['details'],
            'status' => 'open',
            'matter_id' => $data['matter_id'] ?? null,
            'recorded_by' => $user->id,
            'occurred_on' => $data['occurred_on'],
            'due_on' => $data['due_on'] ?? null,
        ]);

        activity()
            ->causedBy($user)
            ->performedOn($entry)
            ->withProperties(['type' => $entry->type, 'firm_id' => $firm->id])
            ->log('compliance_register_recorded');

        return back()->with('success', 'Register entry recorded.');
    }

    public function resolve(Request $request, ComplianceRegisterEntry $entry): RedirectResponse
    {
        $user = $request->user();
        $firm = $this->access->abortUnlessOverseer($user);
        abort_unless((string) $entry->firm_id === (string) $firm->id, 404);

        $data = $request->validate([
            'resolution_notes' => ['required', 'string', 'min:3', 'max:2000'],
        ]);

        $entry->forceFill([
            'status' => 'resolved',
            'resolved_at' => now(),
            'resolved_by' => $user->id,
            'resolution_notes' => $data['resolution_notes'],
        ])->save();

        activity()
            ->causedBy($user)
            ->performedOn($entry)
            ->withProperties(['type' => $entry->type, 'firm_id' => $firm->id])
            ->log('compliance_register_resolved');

        return back()->with('success', 'Register entry resolved.');
    }

    public function signOff(Request $request, ComplianceRegisterEntry $entry): RedirectResponse
    {
        $user = $request->user();
        $firm = $this->access->abortUnlessOverseer($user);
        abort_unless((string) $entry->firm_id === (string) $firm->id, 404);
        abort_unless(in_array($entry->status, ['resolved', 'open', 'in_progress'], true), 422);

        $data = $request->validate([
            'sign_off_name' => ['required', 'string', 'max:255'],
            'resolution_notes' => ['nullable', 'string', 'max:2000'],
        ]);

        $entry->forceFill([
            'status' => 'signed_off',
            'resolved_at' => $entry->resolved_at ?? now(),
            'resolved_by' => $entry->resolved_by ?? $user->id,
            'resolution_notes' => $data['resolution_notes'] ?? $entry->resolution_notes,
            'signed_off_at' => now(),
            'signed_off_by' => $user->id,
            'sign_off_name' => $data['sign_off_name'],
        ])->save();

        activity()
            ->causedBy($user)
            ->performedOn($entry)
            ->withProperties(['type' => $entry->type, 'firm_id' => $firm->id])
            ->log('compliance_register_signed_off');

        return back()->with('success', 'Register entry signed off.');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ComplianceRegisterEntry $entry): array
    {
        return [
            'id' => $entry->id,
            'type' => $entry->type,
            'title' => $entry->title,
            'details' => $entry->details,
            'status' => $entry->status,
            'occurred_on' => UkDate::format($entry->occurred_on),
            'due_on' => $entry->due_on ? UkDate::format($entry->due_on) : null,
            'resolved_on' => $entry->resolved_at ? UkDate::format($entry->resolved_at) : null,
            'signed_off_on' => $entry->signed_off_at ? UkDate::format($entry->signed_off_at) : null,
            'sign_off_name' => $entry->sign_off_name,
            'resolution_notes' => $entry->resolution_notes,
            'recorded_by' => $entry->recorder?->full_name,
            'matter' => $entry->matter ? [
                'id' => $entry->matter->id,
                'number' => $entry->matter->matter_number,
                'name' => $entry->matter->name,
            ] : null,
        ];
    }
}
