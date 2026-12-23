<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class UpdateFirmRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'vat_number' => ['nullable', 'string', 'max:50'],
            'sra_number' => ['nullable', 'string', 'max:50'],
            'company_number' => ['nullable', 'string', 'max:50'],
            'address_line1' => ['nullable', 'string', 'max:255'],
            'address_line2' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'county' => ['nullable', 'string', 'max:100'],
            'postcode' => ['nullable', 'string', 'max:10'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => ['nullable', 'url', 'max:255'],
            'timezone' => ['nullable', 'string'],
            'default_hourly_rate' => ['nullable', 'numeric', 'min:0'],
            'invoice_prefix' => ['nullable', 'string', 'max:20'],
            'matter_prefix' => ['nullable', 'string', 'max:8', 'regex:/^[A-Za-z0-9]*$/'],
            'matter_reference_format' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Services\MatterReferenceGenerator::FORMATS)],
            'vat_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'vat_registered' => ['nullable', 'boolean'],
            'payment_terms_days' => ['nullable', 'integer', 'min:1'],
            'file_retention_years' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'client_update_interval_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'invoice_reminders_enabled' => ['nullable', 'boolean'],
            'invoice_from_email' => ['nullable', 'email', 'max:255'],
            'allow_client_payment_self_approval' => ['nullable', 'boolean'],
            'bank_name' => ['nullable', 'string', 'max:255'],
            'bank_sort_code' => ['nullable', 'string', 'max:10'],
            'bank_account_number' => ['nullable', 'string', 'max:30'],
            'bank_account_name' => ['nullable', 'string', 'max:255'],
            'bank_iban' => ['nullable', 'string', 'max:50'],
            'bank_swift_code' => ['nullable', 'string', 'max:20'],
            'payment_instructions' => ['nullable', 'string', 'max:2000'],
            // Firm logo shown on invoices (PDF + email). PNG/JPG/WebP only:
            // DomPDF cannot render SVG reliably.
            'logo' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
            'remove_logo' => ['nullable', 'boolean'],
        ];

        // Only super_admin can change name and email
        if ($this->user()->hasRole('super_admin')) {
            $rules['name'] = ['sometimes', 'string', 'max:255'];
            $rules['email'] = ['sometimes', 'email', 'max:255'];
        }

        return $rules;
    }
}
