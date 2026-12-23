import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import type { Firm } from '@/types';

interface MatterReferenceFormatOption {
    value: string;
    label: string;
    preview: string;
}

interface FirmSetupFormProps {
    firm: Firm;
    isSuperAdmin: boolean;
    matterReferenceFormats?: MatterReferenceFormatOption[];
}

export default function FirmSetupForm({ firm, isSuperAdmin, matterReferenceFormats = [] }: FirmSetupFormProps) {
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({
        name: firm.name ?? '',
        vat_number: firm.vat_number ?? '',
        sra_number: firm.sra_number ?? '',
        company_number: firm.company_number ?? '',
        email: firm.email ?? '',
        phone: firm.phone ?? '',
        website: firm.website ?? '',
        address_line1: firm.address_line1 ?? '',
        address_line2: firm.address_line2 ?? '',
        city: firm.city ?? '',
        county: firm.county ?? '',
        postcode: firm.postcode ?? '',
        default_hourly_rate: firm.default_hourly_rate ?? 250,
        vat_rate: firm.vat_rate ?? 20,
        vat_registered: firm.vat_registered ?? true,
        invoice_prefix: firm.invoice_prefix ?? 'INV',
        matter_prefix: firm.matter_prefix ?? '',
        matter_reference_format: firm.matter_reference_format ?? 'prefix_year_sequence',
        payment_terms_days: firm.payment_terms_days ?? 30,
        file_retention_years: firm.file_retention_years ?? 6,
        client_update_interval_days: firm.client_update_interval_days ?? 28,
        invoice_reminders_enabled: firm.invoice_reminders_enabled ?? false,
        invoice_from_email: firm.invoice_from_email ?? '',
        allow_client_payment_self_approval: Boolean(firm.settings?.allow_client_payment_self_approval),
        bank_name: firm.bank_name ?? '',
        bank_sort_code: firm.bank_sort_code ?? '',
        bank_account_number: firm.bank_account_number ?? '',
        bank_account_name: firm.bank_account_name ?? '',
        bank_iban: firm.bank_iban ?? '',
        bank_swift_code: firm.bank_swift_code ?? '',
        payment_instructions: firm.payment_instructions ?? '',
    });

    const submit = (e: React.FormEvent) => {
        e.preventDefault();
        put('/admin/firm');
    };

    // Firm logo: uploaded separately so it saves immediately and the new
    // logo replaces the one printed on invoices (PDF + email).
    const logoForm = useForm<{ logo: File | null; remove_logo: boolean }>({
        logo: null,
        remove_logo: false,
    });
    const [logoPreview, setLogoPreview] = useState<string | null>(null);
    const existingLogoUrl = firm.logo_path
        ? (firm.logo_path.startsWith('http') ? firm.logo_path : `/storage/${firm.logo_path}`)
        : null;

    const submitLogo = (e: React.FormEvent) => {
        e.preventDefault();
        // Multipart booleans must be 0/1, not "true"/"false" strings.
        logoForm.transform((d) => ({ ...d, remove_logo: d.remove_logo ? 1 : 0 }));
        logoForm.put('/admin/firm', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                logoForm.reset('logo', 'remove_logo');
                setLogoPreview(null);
            },
        });
    };
                return (
        <>
<div className="max-w-2xl mx-auto space-y-6">
                <form onSubmit={submit} className="space-y-6">
                    {/* Basic Info */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Firm Information</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="name">Firm name *</Label>
                                <Input id="name" value={data.name} onChange={(e) => setData('name', e.target.value)} disabled={!isSuperAdmin} />
                                {!isSuperAdmin && <p className="text-xs text-muted-foreground">Only the platform owner can change the firm name.</p>}
                                {errors.name && <p className="text-xs text-destructive">{errors.name}</p>}
                            </div>

                            <div className="grid grid-cols-3 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="vat_number">VAT number</Label>
                                    <Input id="vat_number" value={data.vat_number} onChange={(e) => setData('vat_number', e.target.value)} placeholder="GB123456789" />
                                    {errors.vat_number && <p className="text-xs text-destructive">{errors.vat_number}</p>}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="sra_number">SRA number</Label>
                                    <Input id="sra_number" value={data.sra_number} onChange={(e) => setData('sra_number', e.target.value)} />
                                    {errors.sra_number && <p className="text-xs text-destructive">{errors.sra_number}</p>}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="company_number">Company number</Label>
                                    <Input id="company_number" value={data.company_number} onChange={(e) => setData('company_number', e.target.value)} placeholder="12345678" />
                                    {errors.company_number && <p className="text-xs text-destructive">{errors.company_number}</p>}
                                </div>
                            </div>

                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="email">Contact email</Label>
                                    <Input id="email" type="email" value={data.email} onChange={(e) => setData('email', e.target.value)} disabled={!isSuperAdmin} />
                                    {!isSuperAdmin && <p className="text-xs text-muted-foreground">Only the platform owner can change this.</p>}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="phone">Phone</Label>
                                    <Input id="phone" value={data.phone} onChange={(e) => setData('phone', e.target.value)} placeholder="+44 20 7946 0958" />
                                </div>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="website">Website</Label>
                                <Input id="website" type="url" value={data.website} onChange={(e) => setData('website', e.target.value)} placeholder="https://www.lawfirm.co.uk" />
                            </div>
                        </CardContent>
                    </Card>

                    {/* Address */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Office Address</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="space-y-2">
                                <Label htmlFor="address_line1">Address line 1</Label>
                                <Input id="address_line1" value={data.address_line1} onChange={(e) => setData('address_line1', e.target.value)} />
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="address_line2">Address line 2</Label>
                                <Input id="address_line2" value={data.address_line2} onChange={(e) => setData('address_line2', e.target.value)} />
                            </div>
                            <div className="grid grid-cols-3 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="city">City</Label>
                                    <Input id="city" value={data.city} onChange={(e) => setData('city', e.target.value)} />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="county">County</Label>
                                    <Input id="county" value={data.county} onChange={(e) => setData('county', e.target.value)} placeholder="Greater London" />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="postcode">Postcode</Label>
                                    <Input id="postcode" value={data.postcode} onChange={(e) => setData('postcode', e.target.value)} placeholder="EC1A 1BB" />
                                </div>
                            </div>
                        </CardContent>
                    </Card>

                    {/* Billing Defaults */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Billing Defaults</CardTitle>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="flex items-start gap-3 rounded-lg border p-4">
                                <input
                                    id="vat_registered"
                                    type="checkbox"
                                    className="mt-0.5 h-4 w-4 rounded accent-primary"
                                    checked={data.vat_registered}
                                    onChange={(e) => setData('vat_registered', e.target.checked)}
                                />
                                <div>
                                    <Label htmlFor="vat_registered">VAT registered</Label>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        When this is on, VAT is added at the rate below. The VAT number, if you enter one, is printed on invoices. Leave the number blank until you have it.
                                    </p>
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="default_hourly_rate">Default hourly rate (£)</Label>
                                    <Input
                                        id="default_hourly_rate"
                                        type="number"
                                        min="0"
                                        step="0.01"
                                        value={data.default_hourly_rate}
                                        onChange={(e) => setData('default_hourly_rate', parseFloat(e.target.value))}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="vat_rate">VAT rate (%)</Label>
                                    <Input
                                        id="vat_rate"
                                        type="number"
                                        min="0"
                                        max="100"
                                        step="0.1"
                                        value={data.vat_rate}
                                        onChange={(e) => setData('vat_rate', parseFloat(e.target.value))}
                                    />
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="matter_prefix">Matter reference prefix</Label>
                                    <Input
                                        id="matter_prefix"
                                        value={data.matter_prefix}
                                        onChange={(e) => setData('matter_prefix', e.target.value.toUpperCase())}
                                        placeholder="GA"
                                        maxLength={8}
                                        className="h-10"
                                    />
                                    <p className="text-xs text-muted-foreground">Used by formats that include the firm prefix. Leave this blank to use the initials of the firm name (Godwin Austen Solicitors becomes GA). It is never taken from the invoice prefix. Existing numbers stay as they are.</p>
                                    {errors.matter_prefix && <p className="text-xs text-destructive">{errors.matter_prefix}</p>}
                                    <div className="space-y-2 pt-2">
                                        <Label>Matter reference format</Label>
                                        <p className="text-xs text-muted-foreground">Applies to newly opened matters only. Existing matter references are not changed.</p>
                                        <div className="space-y-2">
                                            {(matterReferenceFormats.length ? matterReferenceFormats : [
                                                { value: 'client_initials_random', label: 'Client initials and a unique 4-digit number', preview: 'JS-4829' },
                                                { value: 'client_code_subnumber', label: 'Client code and matter sub-number', preview: 'SMI001/001' },
                                                { value: 'prefix_client_initials_sequence', label: 'Firm prefix, client initials and sequence', preview: 'GAS/JS/0001' },
                                                { value: 'prefix_year_sequence', label: 'Firm prefix, year and sequence', preview: 'GAS-2026-0001' },
                                                { value: 'fee_earner_client_initials_number', label: 'Fee earner initials, client initials and number', preview: 'TA/JS/4829' },
                                            ]).map((option) => (
                                                <label key={option.value} className="flex cursor-pointer items-start gap-2 rounded-lg border border-border/60 px-3 py-2">
                                                    <input
                                                        type="radio"
                                                        name="matter_reference_format"
                                                        className="mt-1"
                                                        checked={data.matter_reference_format === option.value}
                                                        onChange={() => setData('matter_reference_format', option.value)}
                                                    />
                                                    <span>
                                                        <span className="block text-sm font-medium text-foreground">{option.label}</span>
                                                        <span className="block font-mono text-xs text-muted-foreground">Preview: {option.preview}</span>
                                                    </span>
                                                </label>
                                            ))}
                                        </div>
                                        {errors.matter_reference_format && <p className="text-xs text-destructive">{errors.matter_reference_format}</p>}
                                    </div>
                                    <Label htmlFor="invoice_prefix">Invoice prefix</Label>
                                    <Input
                                        id="invoice_prefix"
                                        value={data.invoice_prefix}
                                        onChange={(e) => setData('invoice_prefix', e.target.value)}
                                        placeholder="INV"
                                        maxLength={10}
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="payment_terms_days">Payment terms (days)</Label>
                                    <Input
                                        id="payment_terms_days"
                                        type="number"
                                        min="0"
                                        value={data.payment_terms_days}
                                        onChange={(e) => setData('payment_terms_days', parseInt(e.target.value))}
                                    />
                                </div>
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="file_retention_years">File retention (years)</Label>
                                <Input
                                    id="file_retention_years"
                                    type="number"
                                    min="1"
                                    max="100"
                                    value={data.file_retention_years}
                                    onChange={(e) => setData('file_retention_years', parseInt(e.target.value))}
                                />
                                <p className="text-xs text-muted-foreground">
                                    When a file is closed, the destruction date starts this many years ahead. 6 years is the usual starting point.
                                </p>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="client_update_interval_days">Client update interval (days)</Label>
                                <Input
                                    id="client_update_interval_days"
                                    type="number"
                                    min="1"
                                    max="365"
                                    value={data.client_update_interval_days}
                                    onChange={(e) => setData('client_update_interval_days', parseInt(e.target.value))}
                                />
                                <p className="text-xs text-muted-foreground">
                                    Firm practice for how often a client is updated. Default 28 days. This is not an SRA day-count.
                                </p>
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="invoice_from_email">Sending address</Label>
                                <Input
                                    id="invoice_from_email"
                                    type="email"
                                    value={data.invoice_from_email}
                                    onChange={(e) => setData('invoice_from_email', e.target.value)}
                                    placeholder="accounts@yourfirm.co.uk"
                                />
                                <p className="text-xs text-muted-foreground">Invoices and chasers are sent from this address. If it is left blank, the application's usual mail-from address is used.</p>
                                {errors.invoice_from_email && <p className="text-xs text-destructive">{errors.invoice_from_email}</p>}
                            </div>

                            <div className="flex items-start gap-3 rounded-lg border p-4">
                                <input
                                    id="invoice_reminders_enabled"
                                    type="checkbox"
                                    className="mt-0.5 h-4 w-4 rounded accent-primary"
                                    checked={data.invoice_reminders_enabled}
                                    onChange={(e) => setData('invoice_reminders_enabled', e.target.checked)}
                                />
                                <div>
                                    <Label htmlFor="invoice_reminders_enabled">Automatic payment reminders</Label>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        Leave this off. Chasers are listed under Billing and are only emailed when someone clicks Send. This older switch, if turned on, still emails on its own.
                                    </p>
                                </div>
                            </div>

                            <div className="flex items-start gap-3 rounded-lg border p-4">
                                <input
                                    id="allow_client_payment_self_approval"
                                    type="checkbox"
                                    className="mt-0.5 h-4 w-4 rounded accent-primary"
                                    checked={data.allow_client_payment_self_approval}
                                    onChange={(e) => setData('allow_client_payment_self_approval', e.target.checked)}
                                />
                                <div>
                                    <Label htmlFor="allow_client_payment_self_approval">Allow the only authorised person to approve their own payment</Label>
                                    <p className="mt-1 text-xs text-muted-foreground">
                                        Off by default. Payments out of the client account need a second person.
                                        Turn this on only if the firm has one person who can approve them. They must write a reason, and the payment is flagged.
                                        This does not move money at the bank.
                                    </p>
                                </div>
                            </div>
                        </CardContent>
                    </Card>

                    {/* Bank Account */}
                    <Card>
                        <CardHeader>
                            <CardTitle>Bank Account (for receiving payments)</CardTitle>
                            <p className="text-xs text-muted-foreground mt-1">These details will appear on invoices sent to clients for manual bank transfer payments.</p>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="bank_name">Bank name</Label>
                                    <Input
                                        id="bank_name"
                                        value={data.bank_name}
                                        onChange={(e) => setData('bank_name', e.target.value)}
                                        placeholder="Barclays Bank PLC"
                                    />
                                    {errors.bank_name && <p className="text-xs text-destructive">{errors.bank_name}</p>}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="bank_account_name">Account name</Label>
                                    <Input
                                        id="bank_account_name"
                                        value={data.bank_account_name}
                                        onChange={(e) => setData('bank_account_name', e.target.value)}
                                        placeholder="Smith & Jones LLP Client Account"
                                    />
                                    {errors.bank_account_name && <p className="text-xs text-destructive">{errors.bank_account_name}</p>}
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="bank_sort_code">Sort code</Label>
                                    <Input
                                        id="bank_sort_code"
                                        value={data.bank_sort_code}
                                        onChange={(e) => setData('bank_sort_code', e.target.value)}
                                        placeholder="20-45-67"
                                    />
                                    {errors.bank_sort_code && <p className="text-xs text-destructive">{errors.bank_sort_code}</p>}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="bank_account_number">Account number</Label>
                                    <Input
                                        id="bank_account_number"
                                        value={data.bank_account_number}
                                        onChange={(e) => setData('bank_account_number', e.target.value)}
                                        placeholder="12345678"
                                    />
                                    {errors.bank_account_number && <p className="text-xs text-destructive">{errors.bank_account_number}</p>}
                                </div>
                            </div>
                            <div className="grid grid-cols-2 gap-4">
                                <div className="space-y-2">
                                    <Label htmlFor="bank_iban">IBAN</Label>
                                    <Input
                                        id="bank_iban"
                                        value={data.bank_iban}
                                        onChange={(e) => setData('bank_iban', e.target.value)}
                                        placeholder="GB29 BARC 2045 6712 3456 78"
                                    />
                                    {errors.bank_iban && <p className="text-xs text-destructive">{errors.bank_iban}</p>}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="bank_swift_code">SWIFT / BIC code</Label>
                                    <Input
                                        id="bank_swift_code"
                                        value={data.bank_swift_code}
                                        onChange={(e) => setData('bank_swift_code', e.target.value)}
                                        placeholder="BARCGB22"
                                    />
                                    {errors.bank_swift_code && <p className="text-xs text-destructive">{errors.bank_swift_code}</p>}
                                </div>
                            </div>
                            <div className="space-y-2">
                                <Label htmlFor="payment_instructions">Payment instructions / reference note</Label>
                                <Textarea
                                    id="payment_instructions"
                                    rows={3}
                                    value={data.payment_instructions}
                                    onChange={(e) => setData('payment_instructions', e.target.value)}
                                    placeholder="Please use the invoice number as the payment reference. Payments are typically processed within 2 business days."
                                />
                                {errors.payment_instructions && <p className="text-xs text-destructive">{errors.payment_instructions}</p>}
                            </div>
                        </CardContent>
                    </Card>

                    <div className="flex items-center justify-between">
                        {recentlySuccessful && (
                            <p className="text-sm text-green-600">Saved successfully.</p>
                        )}
                        <Button type="submit" disabled={processing} className="ml-auto">
                            {processing ? 'Saving…' : 'Save changes'}
                        </Button>
                    </div>
                </form>

                {/* Firm logo (shown on invoice PDF + emails) */}
                <form onSubmit={submitLogo} className="space-y-6">
                    <Card>
                        <CardHeader>
                            <CardTitle>Firm Logo (invoice header)</CardTitle>
                            <p className="text-xs text-muted-foreground mt-1">
                                Uploaded logo replaces the one printed on every invoice PDF and email.
                                PNG, JPG or WebP, up to 2&nbsp;MB.
                            </p>
                        </CardHeader>
                        <CardContent className="space-y-4">
                            <div className="flex items-start gap-4">
                                {(logoPreview ?? existingLogoUrl) && (
                                    <img
                                        src={logoPreview ?? existingLogoUrl ?? undefined}
                                        alt="Firm logo"
                                        className="h-20 w-20 rounded-full border object-contain bg-white"
                                    />
                                )}
                                <div className="space-y-2">
                                    <Label htmlFor="firm_logo">Upload logo</Label>
                                    <Input
                                        id="firm_logo"
                                        type="file"
                                        accept="image/png,image/jpeg,image/webp"
                                        onChange={(e) => {
                                            const file = e.target.files?.[0] ?? null;
                                            logoForm.setData('logo', file);
                                            setLogoPreview(file ? URL.createObjectURL(file) : null);
                                        }}
                                    />
                                    {logoForm.errors.logo && <p className="text-xs text-destructive">{logoForm.errors.logo}</p>}
                                    {!logoForm.data.logo && existingLogoUrl && (
                                        <div className="flex items-center gap-2">
                                            <input
                                                id="remove_logo"
                                                type="checkbox"
                                                className="h-4 w-4 rounded accent-primary"
                                                checked={logoForm.data.remove_logo}
                                                onChange={(e) => logoForm.setData('remove_logo', e.target.checked)}
                                            />
                                            <Label htmlFor="remove_logo">Remove current logo</Label>
                                        </div>
                                    )}
                                </div>
                            </div>
                            <div className="flex items-center justify-between">
                                {logoForm.recentlySuccessful && (
                                    <p className="text-sm text-green-600">Logo saved.</p>
                                )}
                                <Button type="submit" disabled={logoForm.processing} className="ml-auto">
                                    {logoForm.processing ? 'Uploading…' : 'Upload logo'}
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                </form>
            </div>
        </>
    );
}
