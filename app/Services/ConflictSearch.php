<?php

namespace App\Services;

use App\Models\Contact;
use App\Models\Matter;
use App\Models\MatterOtherParty;
use App\Models\User;
use App\Support\ConflictSearchName;
use Carbon\Carbon;

/**
 * Looks through one firm's own records for a prospective client and the
 * other people involved. Another firm's rows are never loaded.
 *
 * A small firm is searched in PHP so encrypted dates of birth (which
 * cannot be queried in SQL) and simple spelling differences both work.
 */
class ConflictSearch
{
    /**
     * @param  list<array<string, mixed>>  $subjects
     * @return list<array<string, mixed>>
     */
    public function search(string $firmId, array $subjects): array
    {
        $subjects = array_values(array_filter($subjects, fn ($subject) => is_array($subject)));
        if ($subjects === []) {
            return [];
        }

        $contacts = Contact::withTrashed()
            ->where('firm_id', $firmId)
            ->with(['matters' => function ($query) {
                $query->select('matters.id', 'matters.matter_number', 'matters.name', 'matters.status', 'matters.opened_at', 'matters.closed_at');
            }])
            ->get();

        $parties = MatterOtherParty::where('firm_id', $firmId)
            ->with('matter:id,matter_number,name,status,opened_at,closed_at')
            ->get();

        $matters = Matter::where('firm_id', $firmId)
            ->get(['id', 'matter_number', 'name', 'description', 'status', 'opened_at', 'closed_at']);

        $staff = User::where('firm_id', $firmId)
            ->where('is_active', true)
            ->get(['id', 'full_name', 'email', 'phone']);

        $hits = [];

        foreach ($contacts as $contact) {
            $hit = $this->matchContact($contact, $subjects);
            if ($hit !== null) {
                $hits[] = $hit;
            }
        }

        foreach ($parties as $party) {
            $hit = $this->matchOtherParty($party, $subjects);
            if ($hit !== null) {
                $hits[] = $hit;
            }
        }

        foreach ($matters as $matter) {
            $hit = $this->matchMatter($matter, $subjects);
            if ($hit !== null) {
                $hits[] = $hit;
            }
        }

        foreach ($staff as $person) {
            $hit = $this->matchStaff($person, $subjects);
            if ($hit !== null) {
                $hits[] = $hit;
            }
        }

        return array_values($hits);
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     * @return array<string, mixed>|null
     */
    private function matchContact(Contact $contact, array $subjects): ?array
    {
        $names = array_values(array_filter([
            $contact->name,
            $contact->full_name,
            $contact->contact_person_name,
        ]));
        $emails = array_values(array_filter([
            $contact->email,
            $contact->email_secondary,
            $contact->contact_person_email,
        ]));
        $phones = array_values(array_filter([
            $contact->phone,
            $contact->phone_secondary,
            $contact->contact_person_phone,
        ]));
        $postcode = $contact->address['postcode'] ?? null;
        $dob = $this->dateKey($contact->dob);

        $reasons = [];
        $matchedOn = [];

        foreach ($subjects as $subject) {
            if ($this->isOwnClientRecord($subject, $contact)) {
                continue;
            }

            $nameReason = $this->firstNameReason($subject['name'] ?? null, $names);
            if ($nameReason !== null) {
                $reasons[] = $nameReason;
                $matchedOn[] = 'name';
            }
            if ($this->emailsMatch($subject['email'] ?? null, $emails)) {
                $reasons[] = 'Email address matches';
                $matchedOn[] = 'email';
            }
            if ($this->phonesMatch($subject['phone'] ?? null, $phones)) {
                $reasons[] = 'Phone number matches';
                $matchedOn[] = 'phone';
            }
            if ($dob !== null && $dob === $this->dateKey($subject['date_of_birth'] ?? null)) {
                $reasons[] = 'Date of birth matches';
                $matchedOn[] = 'date_of_birth';
            }
            if ($this->postcodesMatch($subject['postcode'] ?? null, $postcode)) {
                $reasons[] = 'Postcode matches';
                $matchedOn[] = 'postcode';
            }
            if ($this->companyNumbersMatch($subject['company_number'] ?? null, $contact->company_number)) {
                $reasons[] = 'Company number matches';
                $matchedOn[] = 'company_number';
            }
        }

        if ($reasons === []) {
            return null;
        }

        $matterLines = $this->contactMatterLines($contact, $this->subjectIsThisContact($subjects, $contact));
        foreach ($matterLines as $line) {
            $reasons[] = $line;
        }

        if ($contact->trashed()) {
            $reasons[] = 'This contact has been removed from the contact list';
        }

        $type = match ($contact->type) {
            'company' => 'Company',
            'other_party' => 'Other party',
            default => 'Individual',
        };

        return [
            'kind' => 'contact',
            'record_id' => $contact->id,
            'label' => $contact->full_name ?: $contact->name,
            'detail' => $type.' contact',
            'matched_on' => array_values(array_unique($matchedOn)),
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    /**
     * The prospective client matching their own contact card, including
     * files where they are already the client, is not a conflict. A file
     * where that same person was on the other side still is.
     *
     * @param  array<string, mixed>  $subject
     */
    private function isOwnClientRecord(array $subject, Contact $contact): bool
    {
        if (($subject['contact_id'] ?? null) !== $contact->id) {
            return false;
        }

        $role = (string) ($subject['role'] ?? 'client');
        if (! in_array($role, Matter::CLIENT_CONTACT_ROLES, true) && $role !== 'enquiry') {
            return false;
        }

        foreach ($contact->matters as $matter) {
            $pivot = (string) ($matter->pivot->role ?? 'client');
            if (! in_array($pivot, Matter::CLIENT_CONTACT_ROLES, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     */
    private function subjectIsThisContact(array $subjects, Contact $contact): bool
    {
        foreach ($subjects as $subject) {
            if (($subject['contact_id'] ?? null) === $contact->id) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    private function contactMatterLines(Contact $contact, bool $onlyAdverse): array
    {
        $lines = [];
        foreach ($contact->matters as $matter) {
            $role = (string) ($matter->pivot->role ?? 'other');
            if ($onlyAdverse && in_array($role, Matter::CLIENT_CONTACT_ROLES, true)) {
                continue;
            }
            $lines[] = $this->matterSentence($role, $matter);
        }

        return $lines;
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     * @return array<string, mixed>|null
     */
    private function matchOtherParty(MatterOtherParty $party, array $subjects): ?array
    {
        $reasons = [];
        $matchedOn = [];

        foreach ($subjects as $subject) {
            $nameReason = $this->firstNameReason($subject['name'] ?? null, [$party->name]);
            if ($nameReason !== null) {
                $reasons[] = $nameReason;
                $matchedOn[] = 'name';
            }
            if ($this->emailsMatch($subject['email'] ?? null, [$party->email])) {
                $reasons[] = 'Email address matches';
                $matchedOn[] = 'email';
            }
            if ($this->phonesMatch($subject['phone'] ?? null, [$party->phone])) {
                $reasons[] = 'Phone number matches';
                $matchedOn[] = 'phone';
            }
            $dob = $party->date_of_birth?->format('Y-m-d');
            if ($dob !== null && $dob === $this->dateKey($subject['date_of_birth'] ?? null)) {
                $reasons[] = 'Date of birth matches';
                $matchedOn[] = 'date_of_birth';
            }
            if ($this->postcodesMatch($subject['postcode'] ?? null, $party->postcode)) {
                $reasons[] = 'Postcode matches';
                $matchedOn[] = 'postcode';
            }
            if ($this->companyNumbersMatch($subject['company_number'] ?? null, $party->company_number)) {
                $reasons[] = 'Company number matches';
                $matchedOn[] = 'company_number';
            }
        }

        if ($reasons === [] || $party->matter === null) {
            return null;
        }

        $reasons[] = $this->matterSentence($party->role, $party->matter);

        return [
            'kind' => 'other_party',
            'record_id' => $party->id,
            'label' => $party->name,
            'detail' => $party->role_label,
            'matched_on' => array_values(array_unique($matchedOn)),
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     * @return array<string, mixed>|null
     */
    private function matchMatter(Matter $matter, array $subjects): ?array
    {
        $reasons = [];
        foreach ($subjects as $subject) {
            $query = trim((string) ($subject['name'] ?? ''));
            if ($query === '') {
                continue;
            }
            $nameReason = $this->nameReason($query, (string) $matter->name);
            if ($nameReason !== null) {
                $reasons[] = 'Matter name: '.$nameReason;
            }
            $needle = ConflictSearchName::key($query);
            $haystack = ConflictSearchName::key((string) $matter->description);
            if (mb_strlen($needle) >= 6 && $haystack !== '' && str_contains($haystack, $needle)) {
                $reasons[] = 'Named in the matter description';
            }
        }

        if ($reasons === []) {
            return null;
        }

        $when = $this->whenPhrase($matter);

        return [
            'kind' => 'matter',
            'record_id' => $matter->id,
            'label' => $matter->matter_number.' · '.$matter->name,
            'detail' => 'Matter file, '.$when,
            'matched_on' => ['name'],
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $subjects
     * @return array<string, mixed>|null
     */
    private function matchStaff(User $person, array $subjects): ?array
    {
        $reasons = [];
        $matchedOn = [];

        foreach ($subjects as $subject) {
            $nameReason = $this->nameReason((string) ($subject['name'] ?? ''), (string) $person->full_name);
            if ($nameReason !== null) {
                $reasons[] = $nameReason;
                $matchedOn[] = 'name';
            }
            if ($this->emailsMatch($subject['email'] ?? null, [$person->email])) {
                $reasons[] = 'Email address matches';
                $matchedOn[] = 'email';
            }
            if ($this->phonesMatch($subject['phone'] ?? null, [$person->phone])) {
                $reasons[] = 'Phone number matches';
                $matchedOn[] = 'phone';
            }
        }

        if ($reasons === []) {
            return null;
        }

        array_unshift($reasons, 'Own interest: '.$person->full_name.' works at the firm');

        return [
            'kind' => 'staff',
            'record_id' => $person->id,
            'label' => $person->full_name,
            'detail' => 'Member of staff',
            'matched_on' => array_values(array_unique($matchedOn)),
            'reasons' => array_values(array_unique($reasons)),
        ];
    }

    private function matterSentence(string $role, Matter $matter): string
    {
        $label = match ($role) {
            'client', 'claimant', 'applicant', 'petitioner' => 'client',
            'opposing_party', 'opponent' => 'other party',
            'respondent' => 'respondent',
            'employer' => 'employer',
            'other_side_solicitor' => "other side's solicitor",
            'witness' => 'witness',
            'expert' => 'expert',
            'related_party' => 'related party',
            default => 'other party',
        };

        $closed = $matter->closed_at !== null || in_array($matter->status, Matter::CLOSED_STATUSES, true);
        if ($closed) {
            $when = $matter->closed_at ? 'closed '.$this->ukDate($matter->closed_at) : 'closed';

            return "Was the {$label} in {$matter->matter_number}, {$when}";
        }

        $when = $matter->opened_at ? 'opened '.$this->ukDate($matter->opened_at) : 'still open';

        return "Is the {$label} in {$matter->matter_number}, {$when}";
    }

    private function whenPhrase(Matter $matter): string
    {
        if ($matter->closed_at !== null || in_array($matter->status, Matter::CLOSED_STATUSES, true)) {
            return $matter->closed_at ? 'closed '.$this->ukDate($matter->closed_at) : 'closed';
        }

        return $matter->opened_at ? 'opened '.$this->ukDate($matter->opened_at) : 'open';
    }

    private function ukDate(Carbon $date): string
    {
        return $date->timezone('Europe/London')->format('d.m.Y');
    }

    /**
     * @param  list<string|null>  $candidates
     */
    private function firstNameReason(?string $query, array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }
            $reason = $this->nameReason((string) $query, $candidate);
            if ($reason !== null) {
                return $reason;
            }
        }

        return null;
    }

    private function nameReason(?string $query, ?string $candidate): ?string
    {
        $query = trim((string) $query);
        $candidate = trim((string) $candidate);
        if ($query === '' || $candidate === '') {
            return null;
        }

        $left = ConflictSearchName::key($query);
        $right = ConflictSearchName::key($candidate);
        if ($left === '' || $right === '' || mb_strlen($left) < 2 || mb_strlen($right) < 2) {
            return null;
        }

        if ($left === $right) {
            $basicLeft = ConflictSearchName::basic($query);
            $basicRight = ConflictSearchName::basic($candidate);
            if ($basicLeft !== $basicRight) {
                return 'Company name matches (Ltd and Limited treated as the same)';
            }

            return 'Name matches';
        }

        if ($this->tokensMatch(explode(' ', $left), explode(' ', $right))) {
            return 'Name matches, allowing for initials or a middle name';
        }

        if ($this->similarSpelling($left, $right)) {
            return 'Name is spelled similarly';
        }

        return null;
    }

    /**
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private function tokensMatch(array $left, array $right): bool
    {
        $left = array_values(array_filter($left, fn ($token) => $token !== ''));
        $right = array_values(array_filter($right, fn ($token) => $token !== ''));
        if (count($left) < 2 || count($right) < 2) {
            return $this->surnameMatch($left, $right);
        }

        $shorter = count($left) <= count($right) ? $left : $right;
        $longer = count($left) <= count($right) ? $right : $left;
        $used = [];
        $exactLong = false;

        foreach ($shorter as $token) {
            $found = false;
            foreach ($longer as $index => $other) {
                if (isset($used[$index])) {
                    continue;
                }
                if ($token === $other) {
                    $used[$index] = true;
                    $found = true;
                    if (mb_strlen($token) >= 3) {
                        $exactLong = true;
                    }
                    break;
                }
                if ((mb_strlen($token) === 1 && str_starts_with($other, $token))
                    || (mb_strlen($other) === 1 && str_starts_with($token, $other))) {
                    $used[$index] = true;
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return false;
            }
        }

        return $exactLong;
    }

    /**
     * A single surname ("Smith") hits "Jane Smith", and a one-word company
     * name hits itself. A one-letter query never matches on its own.
     *
     * @param  list<string>  $left
     * @param  list<string>  $right
     */
    private function surnameMatch(array $left, array $right): bool
    {
        if (count($left) !== 1 || count($right) < 1) {
            if (count($right) === 1 && count($left) > 1) {
                return $this->surnameMatch($right, $left);
            }

            return false;
        }

        $token = $left[0];
        if (mb_strlen($token) < 4) {
            return false;
        }

        $surname = $right[count($right) - 1];

        return $token === $surname || $this->close($token, $surname);
    }

    private function similarSpelling(string $left, string $right): bool
    {
        if ($this->close($left, $right)) {
            return true;
        }

        $a = explode(' ', $left);
        $b = explode(' ', $right);
        if (count($a) !== count($b) || count($a) < 2) {
            return false;
        }

        $changed = false;
        foreach ($a as $index => $token) {
            $other = $b[$index];
            if ($token === $other) {
                continue;
            }
            if (! $this->close($token, $other)) {
                return false;
            }
            $changed = true;
        }

        return $changed;
    }

    private function close(string $left, string $right): bool
    {
        if ($left === '' || $right === '') {
            return false;
        }
        if (abs(mb_strlen($left) - mb_strlen($right)) > 2) {
            return false;
        }
        if (strlen($left) > 255 || strlen($right) > 255) {
            return false;
        }

        $distance = levenshtein($left, $right);
        $length = max(strlen($left), strlen($right));
        if ($length < 4) {
            return false;
        }
        if ($length <= 8) {
            return $distance === 1;
        }

        return $distance > 0 && $distance <= 2 && ($distance / $length) <= 0.25;
    }

    /**
     * @param  list<string|null>  $candidates
     */
    private function emailsMatch(?string $query, array $candidates): bool
    {
        $query = mb_strtolower(trim((string) $query));
        if ($query === '' || ! str_contains($query, '@')) {
            return false;
        }
        foreach ($candidates as $candidate) {
            if ($query === mb_strtolower(trim((string) $candidate))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  list<string|null>  $candidates
     */
    private function phonesMatch(?string $query, array $candidates): bool
    {
        $query = $this->phoneKey($query);
        if ($query === null) {
            return false;
        }
        foreach ($candidates as $candidate) {
            if ($query === $this->phoneKey($candidate)) {
                return true;
            }
        }

        return false;
    }

    private function phoneKey(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';
        if (str_starts_with($digits, '0044')) {
            $digits = substr($digits, 4);
        }
        if (str_starts_with($digits, '44')) {
            $digits = substr($digits, 2);
        }
        $digits = ltrim($digits, '0');
        if (strlen($digits) < 10) {
            return null;
        }

        return $digits;
    }

    private function postcodesMatch(?string $left, ?string $right): bool
    {
        $left = $this->postcodeKey($left);
        $right = $this->postcodeKey($right);

        return $left !== null && $left === $right;
    }

    private function postcodeKey(?string $postcode): ?string
    {
        $key = strtoupper(preg_replace('/\s+/', '', (string) $postcode) ?? '');
        if (strlen($key) < 5 || strlen($key) > 8) {
            return null;
        }

        return $key;
    }

    private function companyNumbersMatch(?string $left, ?string $right): bool
    {
        $left = $this->companyKey($left);
        $right = $this->companyKey($right);

        return $left !== null && $left === $right;
    }

    private function companyKey(?string $number): ?string
    {
        $key = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $number) ?? '');
        $key = ltrim($key, '0');
        if (strlen($key) < 6) {
            return null;
        }

        return $key;
    }

    private function dateKey(mixed $value): ?string
    {
        if ($value instanceof Carbon) {
            return $value->format('Y-m-d');
        }
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $head = substr($value, 0, 10);
        foreach (['Y-m-d', 'd/m/Y', 'd.m.Y', 'd-m-Y'] as $format) {
            try {
                $parsed = Carbon::createFromFormat('!'.$format, $head);
            } catch (\Throwable) {
                continue;
            }
            if ($parsed instanceof Carbon) {
                return $parsed->format('Y-m-d');
            }
        }

        return null;
    }
}
