<?php

namespace App\Support\Letters;

use App\Models\Contact;
use App\Models\Firm;
use App\Models\Matter;

/**
 * The letter kinds, matter-type slots and merge fields shared by the
 * template screen, the generator and the tests.
 *
 * A firm's uploaded Word file is never rewritten here. This class only
 * decides which file to use and which values may replace ${fields}.
 */
class LetterCatalogue
{
    public const KIND_CLIENT_CARE = 'client_care';

    public const KIND_AUTHORITY = 'authority';

    public const SAMPLE_BANNER = "SAMPLE TEMPLATE \u{2013} replace with your firm's own template";

    /** @var array<string, string> */
    public const KINDS = [
        self::KIND_CLIENT_CARE => 'Client care letter',
        self::KIND_AUTHORITY => 'Letter of authority',
    ];

    public static function kindLabel(string $kind): string
    {
        return match ($kind) {
            self::KIND_CLIENT_CARE => 'Client care letter',
            self::KIND_AUTHORITY => 'Letter of authority',
            'closing' => 'Closing letter',
            default => ucfirst(str_replace('_', ' ', $kind)),
        };
    }

    /**
     * Template slots. "default" is used when a matter's practice area has
     * no template of its own.
     *
     * @var array<string, string>
     */
    public const MATTER_TYPES = [
        'employment' => 'Employment',
        'civil_debt' => 'Civil / debt recovery',
        'family' => 'Family',
        'immigration' => 'Immigration / sponsorship',
        'sar' => 'Subject access request (SAR)',
        'default' => 'Default (any other matter)',
    ];

    /**
     * Practice area on the matter → template slot.
     * Anything not listed uses the default template.
     *
     * Litigation and civil litigation both use the civil / debt recovery
     * slot, because that is the civil work this screen is for.
     *
     * @var array<string, string>
     */
    public const PRACTICE_AREA_SLOTS = [
        'employment' => 'employment',
        'civil_litigation' => 'civil_debt',
        'litigation' => 'civil_debt',
        'family_law' => 'family',
        'immigration' => 'immigration',
        'sar' => 'sar',
    ];

    /**
     * Fields a firm may type into its Word template.
     * key is what PHPWord replaces; token is what staff type.
     *
     * @var list<array{key: string, token: string, label: string}>
     */
    public const MERGE_FIELDS = [
        ['key' => 'client_name', 'token' => '${client_name}', 'label' => 'Client’s name'],
        ['key' => 'client_reference', 'token' => '${client_reference}', 'label' => 'Client reference'],
        ['key' => 'client_address', 'token' => '${client_address}', 'label' => 'Client’s address'],
        ['key' => 'client_email', 'token' => '${client_email}', 'label' => 'Client’s email'],
        ['key' => 'client_phone', 'token' => '${client_phone}', 'label' => 'Client’s phone'],
        ['key' => 'matter_reference', 'token' => '${matter_reference}', 'label' => 'Matter reference'],
        ['key' => 'matter_name', 'token' => '${matter_name}', 'label' => 'Matter name'],
        ['key' => 'matter_type', 'token' => '${matter_type}', 'label' => 'Matter type'],
        ['key' => 'fee_earner_name', 'token' => '${fee_earner_name}', 'label' => 'Fee earner’s name'],
        ['key' => 'firm_name', 'token' => '${firm_name}', 'label' => 'Firm name'],
        ['key' => 'firm_address', 'token' => '${firm_address}', 'label' => 'Firm address'],
        ['key' => 'firm_phone', 'token' => '${firm_phone}', 'label' => 'Firm phone'],
        ['key' => 'firm_email', 'token' => '${firm_email}', 'label' => 'Firm email'],
        ['key' => 'date', 'token' => '${date}', 'label' => 'Today’s date (dd.mm.yyyy)'],
        ['key' => 'sra_number', 'token' => '${sra_number}', 'label' => 'Firm’s SRA number'],
    ];

    /** Fields the matter screen warns about when they are blank. */
    public const WARN_IF_BLANK = [
        'client_name',
        'client_reference',
        'client_address',
        'client_email',
        'client_phone',
        'matter_reference',
        'matter_name',
        'matter_type',
        'fee_earner_name',
        'firm_name',
    ];

    public static function slotForPracticeArea(?string $practiceArea): string
    {
        return self::PRACTICE_AREA_SLOTS[$practiceArea ?? ''] ?? 'default';
    }

    public static function fromAddress(Firm $firm): string
    {
        $configured = trim((string) $firm->letter_from_email);

        if (filter_var($configured, FILTER_VALIDATE_EMAIL)) {
            return $configured;
        }

        return (string) config('mail.from.address');
    }

    /**
     * @return array<string, string>
     */
    public static function mergeValues(Matter $matter): array
    {
        $matter->loadMissing(['contacts', 'responsibleUser', 'firm']);

        $client = $matter->primaryClientContact();
        $firm = $matter->firm;
        $values = [
            'client_name' => self::clientName($client),
            'client_reference' => trim((string) ($client?->reference ?? '')),
            'client_address' => self::addressLines(is_array($client?->address) ? $client->address : null),
            'client_email' => trim((string) ($client?->invoiceEmail() ?? '')),
            'client_phone' => trim((string) ($client?->phone ?? '')),
            'matter_reference' => trim((string) $matter->matter_number),
            'matter_name' => trim((string) $matter->name),
            'matter_type' => self::matterTypeLabel($matter),
            'fee_earner_name' => trim((string) ($matter->responsibleUser?->full_name ?? '')),
            'firm_name' => trim((string) ($firm?->name ?? '')),
            'firm_address' => self::firmAddress($firm),
            'firm_phone' => trim((string) ($firm?->phone ?? '')),
            'firm_email' => trim((string) ($firm?->email ?? '')),
            'date' => self::today($firm),
            'sra_number' => trim((string) ($firm?->sra_number ?? '')),
        ];

        foreach ($values as $key => $value) {
            $values[$key] = self::clean($value);
        }

        return $values;
    }

    /**
     * @param  array<string, string>  $values
     * @return list<string>
     */
    public static function missingLabels(array $values): array
    {
        $labels = [];
        foreach (self::MERGE_FIELDS as $field) {
            if (! in_array($field['key'], self::WARN_IF_BLANK, true)) {
                continue;
            }
            if (trim($values[$field['key']] ?? '') === '') {
                $labels[] = $field['label'];
            }
        }

        return $labels;
    }

    public static function matterTypeLabel(Matter $matter): string
    {
        return match ($matter->practice_area) {
            'conveyancing' => 'Conveyancing',
            'family_law' => 'Family',
            'litigation' => 'Litigation',
            'employment' => 'Employment',
            'wills_probate' => 'Wills and probate',
            'corporate' => 'Corporate',
            'immigration' => 'Immigration / sponsorship',
            'criminal' => 'Criminal',
            'personal_injury' => 'Personal injury',
            'discrimination' => 'Discrimination',
            'civil_litigation' => 'Civil litigation',
            'sar' => 'Subject access request',
            'custom' => trim((string) ($matter->custom_fields['custom_practice_area'] ?? '')) ?: 'Custom',
            default => trim((string) $matter->practice_area),
        };
    }

    private static function clientName(?Contact $client): string
    {
        if (! $client) {
            return '';
        }

        $full = trim($client->full_name);

        return $full !== '' ? $full : trim((string) $client->name);
    }

    /**
     * @param  array<string, mixed>|null  $address
     */
    private static function addressLines(?array $address): string
    {
        if (! $address) {
            return '';
        }

        $parts = array_filter([
            $address['line1'] ?? null,
            $address['line2'] ?? null,
            $address['city'] ?? null,
            $address['county'] ?? null,
            $address['postcode'] ?? null,
            $address['country'] ?? null,
        ], fn ($part) => filled($part));

        return implode(', ', array_map(strval(...), $parts));
    }

    private static function firmAddress(?Firm $firm): string
    {
        if (! $firm) {
            return '';
        }

        $parts = array_filter([
            $firm->address_line1,
            $firm->address_line2,
            $firm->city,
            $firm->county,
            $firm->postcode,
        ], fn ($part) => filled($part));

        return implode(', ', $parts);
    }

    private static function today(?Firm $firm): string
    {
        $timezone = $firm?->timezone ?: 'Europe/London';

        try {
            return now()->timezone($timezone)->format('d.m.Y');
        } catch (\Throwable) {
            return now()->timezone('Europe/London')->format('d.m.Y');
        }
    }

    /**
     * Keep a merge value as a single line of text so it cannot change the
     * Word layout or introduce a new merge field.
     */
    public static function clean(string $value): string
    {
        $value = str_replace(['${', '}'], '', $value);
        $value = preg_replace('/[\x00-\x1F\x7F]/u', ' ', $value) ?? '';
        $value = preg_replace('/\s+/u', ' ', $value) ?? '';
        $value = trim($value);

        return mb_substr($value, 0, 2000);
    }
}
