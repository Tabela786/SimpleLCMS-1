<?php

namespace App\Http\Controllers;

use App\Models\AmlVerification;
use App\Models\Contact;
use App\Models\Document;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AmlVerificationController extends Controller
{
    public function store(Request $request, Contact $contact): RedirectResponse
    {
        $this->authorize('update', $contact);
        abort_unless($contact->firm_id === $request->user()->firm_id, 404);

        $validated = $this->validated($request, $contact);
        if (! empty($validated['document_id'])) {
            $matterIds = $contact->matters()->pluck('matters.id');
            $linked = Document::where('firm_id', $contact->firm_id)
                ->where('id', $validated['document_id'])
                ->whereIn('matter_id', $matterIds)
                ->exists();
            abort_unless($linked, 422);
        }
        $existing = AmlVerification::where('firm_id', $contact->firm_id)->where('contact_id', $contact->id)->latest()->first();

        if (($validated['verification_status'] ?? '') === 'verified') {
            $validated['verified_by'] = $request->user()->id;
            $validated['verified_at'] = now();
        }

        if ($existing) {
            $existing->update($validated);
            activity()->causedBy($request->user())->performedOn($existing)->log('aml_verification_updated');
        } else {
            $record = AmlVerification::create([
                ...$validated,
                'firm_id' => $contact->firm_id,
                'contact_id' => $contact->id,
            ]);
            activity()->causedBy($request->user())->performedOn($record)->log('aml_verification_created');
        }

        return back()->with('success', 'ID and AML check saved.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Contact $contact): array
    {
        $firmId = $request->user()->firm_id;

        return $request->validate([
            'entity_type' => ['required', Rule::in(['individual', 'company'])],
            'company_number' => ['nullable', 'string', 'max:30'],
            'ubo_notes' => ['nullable', 'string', 'max:4000'],
            'id_document_type' => ['nullable', Rule::in(['passport', 'uk_driving_licence', 'brp_evisa', 'national_id', 'proof_of_address', 'certificate_of_incorporation', 'other'])],
            'id_document_reference' => ['nullable', 'string', 'max:80'],
            'id_issued_at' => ['nullable', 'date'],
            'id_expires_at' => ['nullable', 'date'],
            'document_id' => ['nullable', 'uuid', Rule::exists('documents', 'id')->where(fn ($q) => $q->where('firm_id', $firmId))],
            'proof_of_address_type' => ['nullable', Rule::in(['utility_bill', 'bank_statement', 'council_tax', 'hmrc_letter'])],
            'proof_of_address_date' => ['nullable', 'date'],
            'aml_risk_level' => ['required', Rule::in(['low', 'medium', 'high'])],
            'source_of_funds_notes' => ['nullable', 'string', 'max:4000'],
            'pep_sanctions_status' => ['required', Rule::in(['pending', 'clear', 'possible_match', 'referred'])],
            'pep_sanctions_checked_at' => ['nullable', 'date'],
            'verification_status' => ['required', Rule::in(['unverified', 'pending', 'verified', 'expired', 'failed'])],
            'next_review_at' => ['nullable', 'date'],
            'notes' => ['nullable', 'string', 'max:4000'],
            'external_provider' => ['nullable', 'string', 'max:40'],
            'external_reference' => ['nullable', 'string', 'max:80'],
        ]);
    }
}
