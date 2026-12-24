<?php

namespace App\Models;

use App\Models\Concerns\BelongsToFirm;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Concerns\LogsActivity;
use Spatie\Activitylog\Support\LogOptions;

class Matter extends Model
{
    use BelongsToFirm, HasFactory, HasUuids, LogsActivity, SoftDeletes;

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Every status the database column will currently accept. This is the
     * single source of truth for validation -- the database enum has grown
     * across a few migrations, so hand-listing the values again anywhere
     * else is exactly how a value ends up accepted by one layer and rejected
     * by another.
     */
    public const ALL_STATUSES = [
        'open', 'pending_court_date', 'awaiting_client', 'awaiting_opponent',
        'on_hold', 'closed', 'archived',
        'actively_progressing', 'reviewing', 'being_worked', 'in_progress', 'in_review',
        'awaiting_response', 'awaiting_third_party',
        'awaiting_respondent_solicitors', 'awaiting_claimant_solicitors',
    ];

    /**
     * Statuses that mean "this matter is currently open and being worked",
     * as opposed to waiting on someone else's action (the awaiting_*
     * statuses) or a terminal/paused state (on_hold, closed, archived).
     *
     * Several places used to check status = 'open' specifically to decide
     * whether a matter counts toward the dashboard's open-matters figure,
     * whether it is eligible to appear in the invoice-creation matter
     * picker, and the reports page's default filter. A matter moved into
     * one of the newer "actively working" statuses would otherwise vanish
     * from all three without anything actually changing about the work. Use
     * this list wherever "open" was meant loosely rather than literally.
     */
    public const ACTIVE_STATUSES = [
        'open', 'actively_progressing', 'reviewing', 'being_worked', 'in_progress', 'in_review',
    ];

    /**
     * Terminal states: the work is finished and the user marked the matter
     * done/closed. Everything else -- including every awaiting_* status and
     * on_hold -- counts as OPEN. This is the definition behind the dashboard's
     * open-matters figure and the Matters page Opened/Closed tabs.
     */
    public const CLOSED_STATUSES = [
        'closed', 'archived',
    ];

    /**
     * Dashboard buckets. Together with PROGRESS_STATUSES, on_hold and
     * CLOSED_STATUSES they partition ALL_STATUSES with nothing left over:
     * opened = received but not yet actively worked (fresh opens, court
     * dates pending, and every awaiting_* wait state).
     */
    public const OPENED_STATUSES = [
        'open', 'pending_court_date',
        'awaiting_client', 'awaiting_opponent', 'awaiting_response',
        'awaiting_third_party', 'awaiting_respondent_solicitors',
        'awaiting_claimant_solicitors',
    ];

    public const PROGRESS_STATUSES = [
        'actively_progressing', 'reviewing', 'being_worked',
        'in_progress', 'in_review',
    ];

    /**
     * Pivot roles that identify the paying client rather than an opponent,
     * witness or other party. Kept in one place so invoice emails, PDFs and
     * reminder recipients all agree on who "the client" is.
     */
    public const CLIENT_CONTACT_ROLES = ['client', 'claimant', 'applicant', 'petitioner'];

    public function isClosed(): bool
    {
        return in_array($this->status, self::CLOSED_STATUSES, true);
    }

    public function scopeOpen($query)
    {
        return $query->whereNotIn('status', self::CLOSED_STATUSES);
    }

    public function scopeClosed($query)
    {
        return $query->whereIn('status', self::CLOSED_STATUSES);
    }

    protected $fillable = [
        'firm_id', 'matter_number', 'name', 'description', 'status', 'priority',
        'practice_area', 'fee_arrangement', 'responsible_user_id',
        'originating_user_id', 'court', 'court_reference',
        'opened_at', 'closed_at', 'deadline', 'next_step', 'next_step_due', 'custom_fields',
        'imported_via', 'imported_at', 'starter_pack',
        'last_client_update_at', 'last_client_update_note', 'last_client_update_by',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            // A calendar date set by staff. Separate from task due dates.
            'deadline' => 'date',
            'next_step_due' => 'date',
            'custom_fields' => 'array',
            'imported_at' => 'datetime',
            'last_client_update_at' => 'datetime',
        ];
    }

    protected $appends = ['next_deadline', 'client_names', 'hearing_date', 'hearing_end'];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()->logFillable()->logOnlyDirty();
    }

    public function firm(): BelongsTo
    {
        return $this->belongsTo(Firm::class);
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function originatingUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'originating_user_id');
    }

    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'matter_contacts')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function otherParties(): HasMany
    {
        return $this->hasMany(MatterOtherParty::class);
    }

    public function conflictChecks(): HasMany
    {
        return $this->hasMany(ConflictCheck::class);
    }

    /**
     * Matter contacts ordered so client-role contacts come first. Works with
     * an already-loaded relation (no extra query) and falls back to a query
     * for callers that only have the matter.
     *
     * @return Collection<int, Contact>
     */
    public function clientContacts(): Collection
    {
        $contacts = $this->relationLoaded('contacts')
            ? $this->contacts
            : $this->contacts()->get();

        return $contacts
            ->sortByDesc(fn (Contact $contact) => in_array($contact->pivot?->role, self::CLIENT_CONTACT_ROLES, true) ? 1 : 0)
            ->values();
    }

    public function primaryClientContact(): ?Contact
    {
        return $this->clientContacts()->first();
    }

    /**
     * The first contact (client roles first) that actually has an email we
     * can send to. This is the single gate used before any invoice email is
     * queued, so an invoice can never be marked "sent" with nowhere to go.
     */
    public function emailableClientContact(): ?Contact
    {
        return $this->clientContacts()->first(fn (Contact $contact) => filled($contact->invoiceEmail()));
    }

    /**
     * Staff assigned to this matter. Assignment decides who sees this
     * matter's money. Opening the file is firm-wide (see scopeVisibleTo).
     */
    public function assignees(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'matter_user')->using(MatterUser::class)->withTimestamps();
    }

    /**
     * Whether the user is assigned to this matter. The responsible user
     * counts as assigned (safety net: assignment and responsibility must
     * never disagree into invisibility).
     */
    public function isAssignedTo(User $user): bool
    {
        if ($this->responsible_user_id === $user->id) {
            return true;
        }
        if ($this->relationLoaded('assignees')) {
            return $this->assignees->contains('id', $user->id);
        }

        return $this->assignees()->where('users.id', $user->id)->exists();
    }

    /**
     * Write-freeze for the closed archive (GDPR least-privilege: closed
     * client files are read-only for lawyers). Call at every mutation
     * entry point after establishing the matter. Firm admins bypass as the
     * accountable owners (super_admin never reaches here — Gate::before).
     */
    public function ensureMutableBy(User $user): void
    {
        abort_if($this->isClosed() && ! $user->isFirmAdmin(), 403, 'This matter is closed and read-only.');
    }

    public function scopeVisibleTo($query, User $user)
    {
        // Everyone working in the firm can open every matter of that firm.
        // Callers already limit the query to one firm. An inactive user sees none.
        // Another firm's matters never appear: the tenant scope and firm_id
        // filters exclude them, and the policy returns 404 for a cross-firm id.
        if (! $user->is_active) {
            return $query->whereRaw('0 = 1');
        }

        return $query;
    }

    public function timeEntries(): HasMany
    {
        return $this->hasMany(TimeEntry::class);
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(MatterEmail::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    public function calendarEvents(): HasMany
    {
        return $this->hasMany(CalendarEvent::class);
    }

    /**
     * The single next upcoming court hearing. Plain ordered HasOne (not
     * ofMany: the aggregate uses MAX(id), which Postgres rejects on UUID
     * keys). Lazy first() is limit-1 ordered, correct; eager loading groups
     * rows per parent in query order and matches the first, so the
     * earliest hearing wins there too (covered by test).
     */
    public function nextHearing(): HasOne
    {
        return $this->hasOne(CalendarEvent::class, 'matter_id')
            ->where('is_court_date', true)
            ->where('start_at', '>=', now())
            ->orderBy('start_at');
    }

    /**
     * Memoized next-hearing lookup shared by the hearing_date/hearing_end
     * appends, so serializing a matter never costs more than the single
     * lookup hearing_date always performed. Prefers the eager-loaded
     * nextHearing relation (index/show load it: zero queries there).
     */
    private ?CalendarEvent $nextHearingMemo = null;

    private bool $nextHearingMemoDone = false;

    public function resolveNextHearing(): ?CalendarEvent
    {
        if ($this->relationLoaded('nextHearing')) {
            return $this->nextHearing;
        }
        if (! $this->nextHearingMemoDone) {
            $this->nextHearingMemo = $this->nextHearing()->first();
            $this->nextHearingMemoDone = true;
        }

        return $this->nextHearingMemo;
    }

    public function notes(): HasMany
    {
        return $this->hasMany(Note::class);
    }

    public function handovers(): HasMany
    {
        return $this->hasMany(MatterHandover::class);
    }

    public function closures(): HasMany
    {
        return $this->hasMany(MatterClosure::class);
    }

    public function fileReviews(): HasMany
    {
        return $this->hasMany(FileReview::class);
    }

    public function trustEntries(): HasMany
    {
        return $this->hasMany(TrustEntry::class);
    }

    public function getTrustBalanceAttribute(): float
    {
        $receipts = (float) $this->trustEntries()->where('type', 'receipt')->sum('amount');
        $disbursements = (float) $this->trustEntries()->where('type', 'disbursement')->sum('amount');

        return $receipts - $disbursements;
    }

    public function getUnbilledTimeValueAttribute(): float
    {
        return (float) $this->timeEntries()->where('billable', true)->where('billed', false)->sum('amount');
    }

    /**
     * Staff-set next step wins. Until someone sets one, the earliest open
     * task title is shown so existing files still have a next step.
     */
    public function getNextStepAttribute(?string $value): ?string
    {
        if (filled($value)) {
            return $value;
        }

        $task = $this->tasks()
            ->whereIn('status', ['todo', 'in_progress'])
            ->whereNull('completed_at')
            ->orderBy('due_date')
            ->first();

        return $task?->title;
    }

    /**
     * The date staff set on the matter itself. Date-only (no clock time),
     * so the screens treat it as due all day. Task due dates are separate
     * and do not change this.
     */
    public function getNextDeadlineAttribute(): ?string
    {
        return $this->deadline?->format('Y-m-d');
    }

    public function getClientNamesAttribute(): ?string
    {
        $clients = $this->contacts()
            ->wherePivotIn('role', ['client', 'claimant', 'applicant', 'petitioner'])
            ->get()
            ->map(fn ($c) => $c->full_name ?: $c->name);
        if ($clients->isEmpty()) {
            $clients = $this->contacts()->get()->map(fn ($c) => $c->full_name ?: $c->name);
        }

        return $clients->isEmpty() ? null : $clients->join(', ');
    }

    public function getHearingDateAttribute(): ?string
    {
        return $this->resolveNextHearing()?->start_at?->format('Y-m-d H:i:s');
    }

    public function getHearingEndAttribute(): ?string
    {
        return $this->resolveNextHearing()?->end_at?->format('Y-m-d H:i:s');
    }
}
