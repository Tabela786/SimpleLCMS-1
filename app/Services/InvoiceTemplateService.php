<?php

namespace App\Services;

use App\Models\Firm;
use App\Models\Invoice;
use App\Models\LetterTemplate;
use App\Support\Letters\LetterCatalogue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\TemplateProcessor;
use RuntimeException;

class InvoiceTemplateService
{
    public const KIND = 'invoice';

    public const MATTER_TYPE = 'default';

    /**
     * @return list<array{key: string, token: string, label: string}>
     */
    public static function mergeFields(): array
    {
        return [
            ['key' => 'invoice_number', 'token' => '${invoice_number}', 'label' => 'Invoice number'],
            ['key' => 'invoice_date', 'token' => '${invoice_date}', 'label' => 'Invoice date (dd.mm.yyyy)'],
            ['key' => 'due_date', 'token' => '${due_date}', 'label' => 'Due date (dd.mm.yyyy)'],
            ['key' => 'status', 'token' => '${status}', 'label' => 'Invoice status'],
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
            ['key' => 'sra_number', 'token' => '${sra_number}', 'label' => 'Firm’s SRA number'],
            ['key' => 'vat_number', 'token' => '${vat_number}', 'label' => 'Firm’s VAT number'],
            ['key' => 'bank_details', 'token' => '${bank_details}', 'label' => 'Firm bank details'],
            ['key' => 'subtotal', 'token' => '${subtotal}', 'label' => 'Subtotal'],
            ['key' => 'vat_rate', 'token' => '${vat_rate}', 'label' => 'VAT rate'],
            ['key' => 'vat_amount', 'token' => '${vat_amount}', 'label' => 'VAT amount'],
            ['key' => 'total', 'token' => '${total}', 'label' => 'Total'],
            ['key' => 'amount_paid', 'token' => '${amount_paid}', 'label' => 'Amount paid'],
            ['key' => 'balance_due', 'token' => '${balance_due}', 'label' => 'Balance due'],
            ['key' => 'line_items', 'token' => '${line_items}', 'label' => 'Line items as a plain list'],
            ['key' => 'item_description', 'token' => '${item_description}', 'label' => 'Line description, in a table row'],
            ['key' => 'item_quantity', 'token' => '${item_quantity}', 'label' => 'Line quantity, in the same table row'],
            ['key' => 'item_rate', 'token' => '${item_rate}', 'label' => 'Line rate, in the same table row'],
            ['key' => 'item_vat', 'token' => '${item_vat}', 'label' => 'Line VAT, in the same table row'],
            ['key' => 'item_amount', 'token' => '${item_amount}', 'label' => 'Line amount, in the same table row'],
        ];
    }

    public function templateFor(string $firmId): ?LetterTemplate
    {
        return LetterTemplate::where('firm_id', $firmId)
            ->where('kind', self::KIND)
            ->where('matter_type', self::MATTER_TYPE)
            ->first();
    }

    public function firmHasTemplate(?string $firmId): bool
    {
        if (! $firmId) {
            return false;
        }

        $template = $this->templateFor($firmId);

        return $template !== null && Storage::disk('local')->exists($template->storage_path);
    }

    /**
     * Fill the firm's invoice template and return the path of a temporary file.
     */
    public function render(Invoice $invoice): string
    {
        $template = $this->templateFor((string) $invoice->firm_id);
        if (! $template || ! Storage::disk('local')->exists($template->storage_path)) {
            throw new RuntimeException('This firm has not uploaded an invoice template.');
        }

        $invoice->loadMissing(['matter.contacts', 'matter.responsibleUser', 'matter.firm', 'lineItems', 'payments', 'firm']);

        $source = Storage::disk('local')->path($template->storage_path);
        $processor = new TemplateProcessor($source);
        $values = $this->values($invoice);

        foreach ($values as $key => $value) {
            $processor->setValue($key, $value);
        }

        $this->fillLineRows($processor, $invoice);

        $destination = tempnam(sys_get_temp_dir(), 'invoice-docx');
        $path = $destination.'.docx';
        @unlink($destination);
        $processor->saveAs($path);

        return $path;
    }

    /**
     * @return array<string, string>
     */
    public function values(Invoice $invoice): array
    {
        $matter = $invoice->matter;
        $firm = $invoice->firm ?? $matter?->firm;
        $letter = $matter ? LetterCatalogue::mergeValues($matter) : [];

        $paid = (float) $invoice->amount_paid;
        $balance = max(0, (float) $invoice->total - $paid);
        $invoiceDate = $invoice->sent_at ?? $invoice->created_at;

        $lines = [];
        foreach ($invoice->lineItems as $item) {
            $lines[] = trim($item->description).' — '.$this->money($item->amount);
        }

        $values = [
            'invoice_number' => (string) ($invoice->invoice_number ?: 'Draft'),
            'invoice_date' => $this->date($invoiceDate),
            'due_date' => $this->date($invoice->due_date),
            'status' => $this->statusLabel((string) $invoice->status),
            'client_name' => $letter['client_name'] ?? '',
            'client_reference' => $letter['client_reference'] ?? '',
            'client_address' => $letter['client_address'] ?? '',
            'client_email' => $letter['client_email'] ?? '',
            'client_phone' => $letter['client_phone'] ?? '',
            'matter_reference' => $letter['matter_reference'] ?? '',
            'matter_name' => $letter['matter_name'] ?? '',
            'matter_type' => $letter['matter_type'] ?? '',
            'fee_earner_name' => $letter['fee_earner_name'] ?? '',
            'firm_name' => $letter['firm_name'] ?? trim((string) ($firm?->name ?? '')),
            'firm_address' => $letter['firm_address'] ?? '',
            'firm_phone' => $letter['firm_phone'] ?? '',
            'firm_email' => $letter['firm_email'] ?? '',
            'sra_number' => $letter['sra_number'] ?? '',
            'vat_number' => trim((string) ($firm?->vat_number ?? '')),
            'bank_details' => $this->bankDetails($firm),
            'subtotal' => $this->money($invoice->subtotal),
            'vat_rate' => number_format((float) $invoice->vat_rate, 2).'%',
            'vat_amount' => $this->money($invoice->vat_amount),
            'total' => $this->money($invoice->total),
            'amount_paid' => $this->money($paid),
            'balance_due' => $this->money($balance),
            'line_items' => implode("\n", $lines),
        ];

        foreach ($values as $key => $value) {
            if ($key === 'line_items') {
                $values[$key] = $this->cleanMultiline($value);
                continue;
            }
            $values[$key] = LetterCatalogue::clean($value);
        }

        return $values;
    }

    private function fillLineRows(TemplateProcessor $processor, Invoice $invoice): void
    {
        if (! in_array('item_description', $processor->getVariables(), true)) {
            return;
        }

        $items = $invoice->lineItems->values();
        if ($items->isEmpty()) {
            foreach (['item_description', 'item_quantity', 'item_rate', 'item_vat', 'item_amount'] as $key) {
                $processor->setValue($key, '');
            }

            return;
        }

        $processor->cloneRow('item_description', $items->count());

        foreach ($items as $index => $item) {
            $row = $index + 1;
            $processor->setValue('item_description#'.$row, LetterCatalogue::clean((string) $item->description));
            $processor->setValue('item_quantity#'.$row, LetterCatalogue::clean(rtrim(rtrim(number_format((float) $item->quantity, 2, '.', ''), '0'), '.')));
            $processor->setValue('item_rate#'.$row, $this->money($item->unit_rate));
            $processor->setValue('item_vat#'.$row, $this->money($item->vat_amount));
            $processor->setValue('item_amount#'.$row, $this->money($item->amount));
        }
    }

    private function money(mixed $amount): string
    {
        return '£'.number_format((float) $amount, 2);
    }

    private function date(mixed $value): string
    {
        if (! $value) {
            return '';
        }

        return $value->timezone('Europe/London')->format('d.m.Y');
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            'draft' => 'Draft',
            'approved' => 'Approved',
            'sent' => 'Sent',
            'partial' => 'Part paid',
            'paid' => 'Paid',
            'written_off' => 'Written off',
            'cancelled' => 'Cancelled',
            'credited' => 'Credited',
            default => ucfirst(str_replace('_', ' ', $status)),
        };
    }

    private function bankDetails(?Firm $firm): string
    {
        if (! $firm) {
            return '';
        }

        $parts = array_filter([
            $firm->bank_account_name,
            $firm->bank_name,
            $firm->bank_sort_code ? 'Sort code '.$firm->bank_sort_code : null,
            $firm->bank_account_number ? 'Account '.$firm->bank_account_number : null,
            $firm->bank_iban ? 'IBAN '.$firm->bank_iban : null,
            $firm->payment_instructions,
        ], fn ($part) => filled($part));

        return implode(', ', $parts);
    }

    private function cleanMultiline(string $value): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $value) ?: [];

        return implode("\n", array_map(
            fn (string $line) => LetterCatalogue::clean($line),
            $lines,
        ));
    }
}
