<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\SortsIndexTables;
use App\Models\Contact;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\Matter;
use App\Models\TablePreference;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class ContactController extends Controller
{
    use SortsIndexTables;

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Contact::class);

        $search = $request->search;

        $contacts = Contact::where('firm_id', $request->user()->firm_id)
            ->when(! $request->user()->isFirmAdmin(), fn ($q) => $q->whereHas('matters', fn ($qq) => $qq->visibleTo($request->user())));

        $sortBy = $request->input('sort_by');
        $sortDir = $this->normalizeSortDir($request->input('sort_dir'));
        $sortApplied = $this->applyTableSort($contacts, [
            // Displayed name prefers the computed full name (prefix + first +
            // middle + last); fall back to name. Mirrors getFullNameAttribute.
            'contact' => ['expr' => "COALESCE(NULLIF(CONCAT_WS(' ', contacts.prefix, contacts.first_name, contacts.middle_name, contacts.last_name), ''), contacts.name)"],
            'email' => ['expr' => 'contacts.email'],
            'phone' => ['expr' => 'contacts.phone'],
            'phone_secondary' => ['expr' => 'contacts.phone_secondary'],
            'type' => ['expr' => 'contacts.type'],
            'lead_status' => ['expr' => 'contacts.lead_status'],
            'source' => ['expr' => 'contacts.source'],
            'added' => ['expr' => 'contacts.created_at'],
        ], $sortBy, $sortDir);
        if (! $sortApplied) {
            $sortBy = null;
            $contacts->orderBy('name');
        }
        $contacts->orderBy('contacts.created_at', 'desc');

        $contacts = $contacts
            ->when($request->search, fn ($q) => $q->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%");
            }))
            ->when($request->type, fn ($q) => $q->where('type', $request->type))
            ->when($request->lead_status, fn ($q) => $q->where('lead_status', $request->lead_status))
            ->paginate(25)
            ->withQueryString();

        $tablePreferences = TablePreference::where('user_id', $request->user()->id)
            ->where('table_key', 'contacts.index')
            ->value('preferences');

        return Inertia::render('Contacts/Index', [
            'contacts' => $contacts,
            'filters' => [...$request->only('search', 'type', 'lead_status'), 'sort_by' => $sortBy, 'sort_dir' => $sortBy ? $sortDir : null],
            'tablePreferences' => $tablePreferences,
        ]);
    }

    public function create(): Response
    {
        $this->authorize('create', Contact::class);

        return Inertia::render('Contacts/Create');
    }

    public function store(Request $request): SymfonyResponse
    {
        $this->authorize('create', Contact::class);

        $validated = $request->validate([
            'type' => ['required', 'in:individual,company,other_party'],
            'prefix' => ['nullable', 'string', 'max:20'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => $this->lastNameRules($request),
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'email_secondary' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'national_insurance_number' => ['nullable', 'string'],
            'dob' => ['nullable', 'date'],
            'address' => ['nullable', 'array'],
            'source' => ['nullable', 'string'],
            'source_detail' => ['nullable', 'string', 'max:255'],
            'tags' => ['nullable', 'array'],
            'contact_person_name' => ['nullable', 'string', 'max:255'],
            'contact_person_email' => ['nullable', 'email', 'max:255'],
            'contact_person_phone' => ['nullable', 'string', 'max:50'],
        ], [
            'last_name.required' => 'Please enter the last name.',
        ]);

        $duplicate = Contact::where('firm_id', $request->user()->firm_id)
            ->where('name', $validated['name'])
            ->where('email', $validated['email'] ?? null)
            ->exists();

        if ($duplicate && ! $request->boolean('confirm_duplicate')) {
            return back()->withErrors(['duplicate' => 'A contact with this name and email already exists.'])
                ->with('show_duplicate_warning', true);
        }

        $contact = Contact::create([
            ...$validated,
            'firm_id' => $request->user()->firm_id,
        ]);

        activity()->causedBy($request->user())->performedOn($contact)->log('created');

        if ($request->expectsJson()) {
            return response()->json([
                'contact' => $contact,
            ]);
        }

        return redirect()->route('contacts.show', $contact)->with('success', 'Contact created.');
    }

    public function show(Contact $contact, Request $request): Response
    {
        $this->authorize('view', $contact);

        $contact->load([
            'gdprConsents',
            'matters' => fn ($q) => $q->with('responsibleUser')->orderBy('opened_at', 'desc'),
            'notes.user:id,full_name',
        ]);

        // Load invoices for this contact's matters (financial eyes only,
        // and only on matters the viewer can see).
        $matterIds = $contact->matters->pluck('id');
        $visibleIds = Matter::where('firm_id', $request->user()->firm_id)
            ->visibleTo($request->user())
            ->pluck('id');
        $invoices = $request->user()->canViewFinances() && $matterIds->isNotEmpty()
            ? Invoice::whereIn('matter_id', $matterIds->intersect($visibleIds))
                ->with(['matter', 'payments'])
                ->orderBy('created_at', 'desc')
                ->get()
            : collect();

        // Documents belong to matters, so a contact's documents are those on
        // the matters they are party to — intersected with what the viewer
        // may see, so unassigned matters never leak through a shared contact.
        $documents = $matterIds->isNotEmpty()
            ? Document::whereIn('matter_id', $matterIds->intersect($visibleIds))
                ->with(['matter:id,name,matter_number', 'uploadedBy:id,full_name'])
                ->orderBy('created_at', 'desc')
                ->get(['id', 'matter_id', 'uploaded_by_id', 'name', 'original_name', 'mime_type', 'size_bytes', 'created_at'])
            : collect();

        return Inertia::render('Contacts/Show', [
            'contact' => $contact,
            'invoices' => $invoices,
            'documents' => $documents,
            'canEditContact' => $request->user()->can('update', $contact),
            // Anyone viewing the contact sees the tab; the rows above are
            // already scoped to matters they can see.
            'canViewDocuments' => true,
        ]);
    }

    public function edit(Contact $contact): Response
    {
        $this->authorize('update', $contact);

        return Inertia::render('Contacts/Edit', [
            'contact' => $contact,
        ]);
    }

    public function update(Request $request, Contact $contact): RedirectResponse
    {
        $this->authorize('update', $contact);

        $contact->update($request->validate([
            'type' => ['sometimes', 'in:individual,company,other_party'],
            'prefix' => ['nullable', 'string', 'max:20'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => $this->lastNameRules($request, $contact),
            'name' => ['sometimes', 'string', 'max:255'],
            'email' => ['nullable', 'email'],
            'email_secondary' => ['nullable', 'email'],
            'phone' => ['nullable', 'string'],
            'national_insurance_number' => ['nullable', 'string'],
            'dob' => ['nullable', 'date'],
            'address' => ['nullable', 'array'],
            'tags' => ['nullable', 'array'],
            'lead_status' => ['nullable', 'in:enquiry,consultation_booked,engaged,matter_opened,declined'],
            'source' => ['nullable', 'string'],
            'source_detail' => ['nullable', 'string', 'max:255'],
            'contact_person_name' => ['nullable', 'string', 'max:255'],
            'contact_person_email' => ['nullable', 'email', 'max:255'],
            'contact_person_phone' => ['nullable', 'string', 'max:50'],
        ], [
            'last_name.required' => 'Please enter the last name.',
        ]));

        activity()->causedBy($request->user())->performedOn($contact)->log('updated');

        // Always land on the contact itself: back() from the edit form just
        // redisplays the edit form (its own referer), stranding the user.
        return redirect()->route('contacts.show', $contact)->with('success', 'Contact updated.');
    }

    public function destroy(Contact $contact, Request $request): RedirectResponse
    {
        $this->authorize('delete', $contact);

        $contact->delete();

        activity()->causedBy($request->user())->performedOn($contact)->log('deleted');

        return redirect()->route('contacts.index')->with('success', 'Contact deleted.');
    }

    /**
     * Individuals already on file with no surname. Firm admins only, and
     * only their own firm. Nothing is changed; staff open the contact to
     * fill the name in.
     */
    public function missingSurnames(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->is_active && $user->isFirmAdmin(), 403);

        $contacts = Contact::where('firm_id', $user->firm_id)
            ->where('type', 'individual')
            ->where(function ($q) {
                $q->whereNull('last_name')
                    ->orWhereRaw("TRIM(COALESCE(last_name, '')) = ''");
            })
            ->orderBy('name')
            ->orderBy('created_at')
            ->get(['id', 'firm_id', 'type', 'name', 'prefix', 'first_name', 'middle_name', 'last_name', 'email', 'phone', 'created_at'])
            ->each->append('full_name');

        return Inertia::render('Contacts/MissingSurnames', [
            'contacts' => $contacts,
        ]);
    }

    /**
     * Individuals must have a surname. Companies and other parties do not.
     * Blank and whitespace-only values count as missing.
     *
     * @return array<int, mixed>
     */
    private function lastNameRules(Request $request, ?Contact $contact = null): array
    {
        $type = $request->input('type', $contact?->type);

        return [
            Rule::requiredIf(fn () => $type === 'individual'),
            'nullable',
            'string',
            'max:255',
            function (string $attribute, mixed $value, Closure $fail) use ($type): void {
                if ($type === 'individual' && is_string($value) && trim($value) === '') {
                    $fail('Please enter the last name.');
                }
            },
        ];
    }
}
