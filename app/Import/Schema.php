<?php

namespace App\Import;

/**
 * The columns each import file uses. Spreadsheet headers and the API use
 * the same names, so a file and a program are checked the same way.
 */
class Schema
{
    public const TYPES = [
        'contacts',
        'matters',
        'tasks',
        'time_entries',
        'opening_balances',
    ];

    public static function isType(string $type): bool
    {
        return in_array($type, self::TYPES, true);
    }

    public static function label(string $type): string
    {
        return match ($type) {
            'contacts' => 'Clients and contacts',
            'matters' => 'Matters',
            'tasks' => 'Tasks and key dates',
            'time_entries' => 'Time entries',
            'opening_balances' => 'Client ledger opening balances',
            'zip_folder' => 'ZIP folder',
            default => $type,
        };
    }

    public static function summary(string $type): string
    {
        return match ($type) {
            'contacts' => 'People and companies. Do this first. Later files find a client by the reference you give them here.',
            'matters' => 'Files of work, linked to a client reference. Includes the fee earner, the open date and an optional deadline.',
            'tasks' => 'Tasks and key dates, each linked to a matter reference.',
            'time_entries' => 'Time already worked, linked to a matter and to a person in your firm by their email address.',
            'opening_balances' => 'One opening balance per matter. It is added as a single new dated entry. Entries already on the ledger are never changed.',
            default => '',
        };
    }

    /**
     * @return array<string, array{label: string, hint: string, kind: string}>
     */
    public static function fields(string $type): array
    {
        return match ($type) {
            'contacts' => [
                'reference' => self::field('Reference', 'Your own code for this client, for example CLI-0001.', 'text'),
                'type' => self::field('Type', 'individual or company.', 'text'),
                'prefix' => self::field('Prefix', 'For example Mrs, Mr or Dr.', 'text'),
                'first_name' => self::field('First name', 'For an individual.', 'text'),
                'middle_name' => self::field('Middle name', 'Optional.', 'text'),
                'last_name' => self::field('Last name', 'For an individual.', 'text'),
                'company_name' => self::field('Company name', 'Required when the type is company.', 'text'),
                'email' => self::field('Email', 'Used as well as the reference to recognise a client who is already here.', 'text'),
                'email_secondary' => self::field('Secondary email', 'Optional.', 'text'),
                'phone' => self::field('Phone', 'Optional.', 'text'),
                'phone_secondary' => self::field('Secondary phone', 'Optional.', 'text'),
                'address_line1' => self::field('Address line 1', 'Optional.', 'text'),
                'address_line2' => self::field('Address line 2', 'Optional.', 'text'),
                'city' => self::field('City', 'Optional.', 'text'),
                'county' => self::field('County', 'Optional.', 'text'),
                'postcode' => self::field('Postcode', 'Optional.', 'text'),
                'country' => self::field('Country', 'Optional.', 'text'),
                'date_of_birth' => self::field('Date of birth', 'dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd.', 'date'),
                'company_number' => self::field('Company number', 'Optional, for a company.', 'text'),
                'contact_person_name' => self::field('Contact person', 'The named person at a company.', 'text'),
                'contact_person_email' => self::field('Contact person email', 'Optional.', 'text'),
                'contact_person_phone' => self::field('Contact person phone', 'Optional.', 'text'),
                'source' => self::field('Source', 'How the client found the firm. Optional.', 'text'),
            ],
            'matters' => [
                'reference' => self::field('Matter reference', 'Your matter number, for example MAT-0045. This is how later files find the matter.', 'text'),
                'name' => self::field('Matter name', 'A short name for the file.', 'text'),
                'client_reference' => self::field('Client reference', 'Must match a reference from the clients file.', 'text'),
                'matter_type' => self::field('Matter type', 'For example conveyancing, family law or litigation.', 'text'),
                'status' => self::field('Status', 'For example open, on hold or closed. Blank means open.', 'text'),
                'fee_earner_email' => self::field('Fee earner email', 'The email address of someone who already works at your firm.', 'text'),
                'open_date' => self::field('Open date', 'dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd.', 'date'),
                'deadline' => self::field('Deadline', 'Optional. Written to the matter deadline. A matching task is also kept so the date shows in the task list.', 'date'),
                'description' => self::field('Description', 'Optional.', 'text'),
                'fee_arrangement' => self::field('Fee arrangement', 'hourly rate, fixed fee, contingency or retainer. Blank means hourly rate.', 'text'),
                'priority' => self::field('Priority', 'low, medium or high. Blank means medium.', 'text'),
                'court' => self::field('Court', 'Optional.', 'text'),
                'court_reference' => self::field('Court reference', 'Optional.', 'text'),
            ],
            'tasks' => [
                'reference' => self::field('Reference', 'Optional. Your own code so the same task is not added twice.', 'text'),
                'matter_reference' => self::field('Matter reference', 'Must match a matter reference, for example MAT-0045.', 'text'),
                'kind' => self::field('Kind', 'task or key_date. Blank means task.', 'text'),
                'title' => self::field('Title', 'What needs doing, or the name of the key date.', 'text'),
                'description' => self::field('Description', 'Optional.', 'text'),
                'date' => self::field('Date', 'Due date for a task, or the date of a key date. dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd.', 'date'),
                'time' => self::field('Time', 'Optional, 24-hour, for example 16:00. A key date with no time is set to 16:00.', 'time'),
                'priority' => self::field('Priority', 'For a task: low, medium or high. Blank means medium.', 'text'),
                'status' => self::field('Status', 'For a task: todo, in progress, review or done. Blank means todo.', 'text'),
                'assignee_email' => self::field('Assignee email', 'Optional. Someone who already works at your firm.', 'text'),
                'key_date_type' => self::field('Key date type', 'For a key date: deadline, court date, appointment, file review, consultation or other. Blank means deadline.', 'text'),
            ],
            'time_entries' => [
                'reference' => self::field('Reference', 'Optional. Your own code so the same time entry is not added twice.', 'text'),
                'matter_reference' => self::field('Matter reference', 'Must match a matter reference.', 'text'),
                'user_email' => self::field('User email', 'The person who did the work. They must already work at your firm.', 'text'),
                'date' => self::field('Date', 'The day the work was done.', 'date'),
                'duration_minutes' => self::field('Duration in minutes', 'Whole minutes, for example 90. You can use hours instead.', 'text'),
                'duration_hours' => self::field('Duration in hours', 'For example 1.5. Used only when minutes are blank. The amount is worked out by the system.', 'text'),
                'description' => self::field('Description', 'What the time was for.', 'text'),
                'activity_type' => self::field('Activity', 'advising, drafting, research, court attendance, travel, telephone, correspondence, meeting or other. Blank means other.', 'text'),
                'billable' => self::field('Billable', 'yes or no. Blank means yes.', 'text'),
                'rate' => self::field('Hourly rate', 'Optional, in pounds. If blank, the person’s rate or the firm’s standard rate is used. The amount is calculated here and is not taken from the file.', 'text'),
            ],
            'opening_balances' => [
                'matter_reference' => self::field('Matter reference', 'The matter this opening balance belongs to.', 'text'),
                'date' => self::field('Date', 'The date of the opening balance.', 'date'),
                'amount' => self::field('Amount held for the client', 'Pounds held for the client, for example 1500.00. This is labelled as an opening balance and added as one new entry. It never changes an entry that is already on the ledger. Zero and negative amounts are not posted.', 'text'),
                'narrative' => self::field('Narrative', 'Optional note. It is stored as an opening balance even if you leave this blank.', 'text'),
                'reference' => self::field('Reference', 'Optional. Blank becomes OPENING- followed by the matter reference.', 'text'),
            ],
            default => throw new \InvalidArgumentException('Unknown import type.'),
        };
    }

    /**
     * Each inner list is a set of columns of which at least one must be mapped.
     *
     * @return array<int, array<int, string>>
     */
    public static function requirements(string $type): array
    {
        return match ($type) {
            'contacts' => [['reference', 'email'], ['type']],
            'matters' => [['reference'], ['name'], ['client_reference'], ['matter_type'], ['fee_earner_email'], ['open_date']],
            'tasks' => [['matter_reference'], ['title']],
            'time_entries' => [['matter_reference'], ['user_email'], ['date'], ['duration_minutes', 'duration_hours']],
            'opening_balances' => [['matter_reference'], ['date'], ['amount']],
            default => [],
        };
    }

    /**
     * @param  array<string, string>  $map
     * @return array<int, string>
     */
    public static function missingMappings(string $type, array $map): array
    {
        $mapped = array_values(array_filter(
            $map,
            fn ($field) => is_string($field) && $field !== '' && $field !== 'ignore'
        ));
        $fields = self::fields($type);
        $missing = [];

        foreach (self::requirements($type) as $group) {
            $hit = false;
            foreach ($group as $key) {
                if (in_array($key, $mapped, true)) {
                    $hit = true;
                }
            }
            if ($hit) {
                continue;
            }
            $labels = array_map(fn (string $key) => $fields[$key]['label'], $group);
            $missing[] = implode(' or ', $labels);
        }

        return $missing;
    }

    /**
     * Header text, already normalised, to a field key.
     *
     * @return array<string, string>
     */
    public static function aliases(string $type): array
    {
        $shared = [
            'client_ref' => 'client_reference',
            'client_reference' => 'client_reference',
            'matter_ref' => $type === 'matters' ? 'reference' : 'matter_reference',
            'matter_reference' => $type === 'matters' ? 'reference' : 'matter_reference',
            'matter_number' => $type === 'matters' ? 'reference' : 'matter_reference',
            'matter_no' => $type === 'matters' ? 'reference' : 'matter_reference',
            'dob' => 'date_of_birth',
            'date_of_birth' => 'date_of_birth',
            'birth_date' => 'date_of_birth',
            'fee_earner' => 'fee_earner_email',
            'fee_earner_email' => 'fee_earner_email',
            'email_address' => 'email',
            'company' => 'company_name',
            'organisation' => 'company_name',
            'organization' => 'company_name',
            'practice_area' => 'matter_type',
            'matter_type' => 'matter_type',
            'opened' => 'open_date',
            'opened_at' => 'open_date',
            'date_opened' => 'open_date',
            'open_date' => 'open_date',
            'user' => 'user_email',
            'user_email' => 'user_email',
            'minutes' => 'duration_minutes',
            'hours' => 'duration_hours',
            'duration' => 'duration_minutes',
            'hourly_rate' => 'rate',
            'balance' => 'amount',
            'opening_balance' => 'amount',
            'due' => 'date',
            'due_date' => 'date',
            'key_date' => 'date',
            'assignee' => 'assignee_email',
            'post_code' => 'postcode',
            'zip' => 'postcode',
        ];

        $fields = self::fields($type);
        $aliases = [];
        foreach ($shared as $alias => $field) {
            if (isset($fields[$field])) {
                $aliases[$alias] = $field;
            }
        }

        return $aliases;
    }

    /**
     * @param  array<int, mixed>  $headers
     * @return array<string, string>
     */
    public static function suggestMap(string $type, array $headers): array
    {
        $fields = self::fields($type);
        $aliases = self::aliases($type);
        $used = [];
        $map = [];

        foreach ($headers as $header) {
            $label = trim((string) $header);
            $key = self::normalise($label);
            $field = null;
            if (isset($fields[$key]) && ! isset($used[$key])) {
                $field = $key;
            } elseif (isset($aliases[$key]) && ! isset($used[$aliases[$key]])) {
                $field = $aliases[$key];
            }
            if ($field !== null) {
                $used[$field] = true;
                $map[$label] = $field;
            } else {
                $map[$label] = 'ignore';
            }
        }

        return $map;
    }

    public static function normalise(string $header): string
    {
        $header = strtolower(trim($header));
        $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?? $header;

        return trim($header, '_');
    }

    /**
     * @return array<int, array<int, string>>
     */
    public static function examples(string $type): array
    {
        $width = count(self::fields($type));
        $row = function (array $values) use ($width): array {
            $blank = array_fill(0, $width, '');
            foreach (array_values($values) as $i => $value) {
                $blank[$i] = $value;
            }

            return $blank;
        };

        return match ($type) {
            'contacts' => [
                $row(['CLI-0001', 'individual', 'Mrs', 'Jane', 'Anne', 'Smith', '', 'jane.smith@example.com', '', '02079460000', '', '1 Example Street', '', 'London', '', 'SW1A 1AA', 'United Kingdom', '16.12.1980', '', '', '', '', 'example']),
                $row(['CLI-0002', 'company', '', '', '', '', 'Example Holdings Ltd', 'accounts@example-holdings.test', '', '02079460001', '', '2 Example Street', '', 'Manchester', '', 'M1 1AE', 'United Kingdom', '', '00000001', 'Alex Example', 'alex@example-holdings.test', '02079460002', 'example']),
            ],
            'matters' => [
                $row(['MAT-0045', 'Purchase of 1 Example Street', 'CLI-0001', 'conveyancing', 'open', 'fee.earner@example.com', '01.03.2026', '15.04.2026', 'Made-up conveyancing file', 'fixed fee', 'medium', '', '']),
            ],
            'tasks' => [
                $row(['TSK-0001', 'MAT-0045', 'task', 'Chase example search results', 'Made-up task', '20.04.2026', '', 'medium', 'todo', 'fee.earner@example.com', '']),
                $row(['KD-0001', 'MAT-0045', 'key_date', 'Exchange of example contracts', '', '15.04.2026', '16:00', '', '', '', 'deadline']),
            ],
            'time_entries' => [
                $row(['TE-0001', 'MAT-0045', 'fee.earner@example.com', '02.03.2026', '90', '', 'Review of an example contract', 'advising', 'yes', '250']),
            ],
            'opening_balances' => [
                $row(['MAT-0045', '01.03.2026', '1500.00', 'Opening balance brought forward from the old system', 'OPENING-MAT-0045']),
            ],
            default => [],
        };
    }

    /**
     * @return array<int, string>
     */
    public static function instructions(string $type): array
    {
        return [
            'These rows are instructions. They are not imported.',
            'The example rows on the Data sheet are made up. Delete them before you import a real file.',
            'Dates may be written as dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd.',
            'Bring files in this order: clients, then matters, then tasks and key dates, then time, then opening balances.',
            'A row that matches a record already in the firm is skipped unless you choose Update. Nothing is ever deleted by an import.',
            'A blank cell does not wipe what is already stored.',
            self::summary($type),
            'Columns: '.implode('; ', array_map(
                fn (string $key, array $field) => $field['label'].' ('.$key.') — '.$field['hint'],
                array_keys(self::fields($type)),
                self::fields($type),
            )),
        ];
    }

    public static function note(string $type): string
    {
        return '# Delete this row and the example rows before you import. Dates can be dd.mm.yyyy, dd/mm/yyyy or yyyy-mm-dd. '
            .self::summary($type);
    }

    /**
     * @return array{label: string, hint: string, kind: string}
     */
    private static function field(string $label, string $hint, string $kind): array
    {
        return ['label' => $label, 'hint' => $hint, 'kind' => $kind];
    }
}
