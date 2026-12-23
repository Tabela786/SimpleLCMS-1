<?php

namespace App\Support;

use App\Models\Firm;
use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;
use Illuminate\Support\Facades\Storage;

/**
 * Builds the branded invoice PDF once so the download endpoint and the
 * emailed attachment can never drift apart.
 *
 * Firm assets are resolved to absolute local paths because DomPDF does not
 * fetch remote images by default; a missing logo/signature simply renders
 * nothing rather than falling back to another firm's branding.
 */
class InvoicePdf
{
    public static function make(Invoice $invoice, Firm $firm, ?string $customMessage = null): DomPdfDocument
    {
        return Pdf::loadView('invoices.pdf', self::viewData($invoice, $firm, $customMessage))->setPaper('a4');
    }

    public static function output(Invoice $invoice, Firm $firm, ?string $customMessage = null): string
    {
        return self::make($invoice, $firm, $customMessage)->output();
    }

    /**
     * @return array<string, mixed>
     */
    public static function viewData(Invoice $invoice, Firm $firm, ?string $customMessage = null): array
    {
        $invoice->loadMissing(['matter.contacts', 'matter.responsibleUser', 'lineItems']);

        $clientContact = $invoice->clientContact();

        return [
            'invoice' => $invoice,
            'firm' => $firm,
            'clientName' => $clientContact?->getFullNameAttribute() ?: 'Valued Client',
            'clientContact' => $clientContact,
            'lineItems' => $invoice->lineItems,
            'bankDetails' => [
                'bank_name' => $firm->bank_name,
                'bank_account_name' => $firm->bank_account_name,
                'bank_sort_code' => $firm->bank_sort_code,
                'bank_account_number' => $firm->bank_account_number,
                'bank_iban' => $firm->bank_iban,
                'bank_swift_code' => $firm->bank_swift_code,
                'payment_instructions' => $firm->payment_instructions,
            ],
            'customMessage' => $customMessage,
            'logoPath' => self::assetPath($firm->logo_path),
            'signaturePath' => self::assetPath($firm->signature_path),
        ];
    }

    private static function assetPath(?string $path): ?string
    {
        if (! filled($path)) {
            return null;
        }

        // Legacy rows may hold an absolute path; new uploads live on the
        // public disk (storage/app/public/...).
        if (is_file($path)) {
            return $path;
        }

        $full = Storage::disk('public')->path($path);

        return is_file($full) ? $full : null;
    }
}
