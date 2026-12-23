<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Invoice {{ $invoice->invoice_number }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f0f0f0; font-family: Helvetica, Arial, sans-serif; color: #222222;">
@php
    $addrLines = array_filter([
        $firm->address_line1,
        $firm->address_line2,
        trim(implode(' ', array_filter([$firm->city, $firm->postcode]))),
        $firm->county,
    ]);

    $contactLines = array_filter([$firm->phone, $firm->email, $firm->website]);

    $clientContact = $invoice->clientContact();
    $clientAddr = is_array($clientContact?->address ?? null) ? $clientContact->address : [];
    $clientLines = array_filter([
        $clientAddr['line1'] ?? null,
        $clientAddr['line2'] ?? null,
        trim((($clientAddr['city'] ?? '') . ' ' . ($clientAddr['postcode'] ?? ''))),
        $clientAddr['country'] ?? null,
    ]);

    $qty = function ($q) {
        $s = number_format((float) $q, 2, '.', '');
        return rtrim(rtrim($s, '0'), '.') ?: '0';
    };

    $hasBankDetails = collect($bankDetails)->filter()->isNotEmpty();

    // Logo as a hosted URL for mail clients; falls back to the printed
    // wordmark when the firm has no publicly reachable logo file.
    $logoUrl = null;
    if ($firm->logo_path) {
        $logoUrl = \Illuminate\Support\Str::startsWith($firm->logo_path, 'http')
            ? $firm->logo_path
            : (file_exists(public_path('storage/' . $firm->logo_path))
                ? asset('storage/' . $firm->logo_path)
                : null);
    }

    // Same legal footer composition as the PDF template.
    $legalFooter = null;
    if ($firm->company_number) {
        $legalEntity = $bankDetails['bank_account_name'] ?: $firm->name;
        $legalFooter = $firm->name . ' is a trading style of ' . $legalEntity
            . ', a company registered in England and Wales under company registration number '
            . $firm->company_number;
        if (count($addrLines)) {
            $legalFooter .= ', with the registered office at ' . implode(', ', $addrLines);
        }
        $legalFooter .= '.';
        if ($firm->sra_number) {
            $legalFooter .= ' Authorised and regulated by the Solicitors Regulation Authority (SRA) under authorisation number '
                . $firm->sra_number . '.';
        }
    }

    $rows = [];
    if ($lineItems && $lineItems->count() > 0) {
        foreach ($lineItems as $item) {
            $rows[] = [
                'desc' => $item->description,
                'hours' => $qty($item->quantity),
                'rate' => '£' . number_format((float) $item->unit_rate, 2),
                'amount' => '£' . number_format((float) $item->amount, 2),
            ];
        }
    } else {
        $rows[] = [
            'desc' => 'Legal services',
            'hours' => '1',
            'rate' => '£' . number_format((float) $invoice->total, 2),
            'amount' => '£' . number_format((float) $invoice->total, 2),
        ];
    }

    $hasVat = (float) $invoice->vat_rate > 0;
    $hasDiscount = (float) $invoice->discount_amount > 0;
@endphp
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f0f0f0; padding: 24px 12px;">
        <tr>
            <td align="center">
                <table width="640" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px dotted #8a8a8a;">
                    <tr>
                        <td style="padding: 18px 20px 0;">
                            <!-- Header -->
                            <table width="100%" cellpadding="0" cellspacing="0">
                                <tr>
                                    <td width="150" valign="top">
                                        @if($logoUrl)
                                            <img src="{{ $logoUrl }}" alt="{{ $firm->name }}" width="118" style="display: block; max-width: 118px; border: 0;">
                                        @else
                                            <div style="font-size: 16pt; font-weight: bold; color: #b02a30; line-height: 1.2;">
                                                {{ $firm->name }}
                                                @if($firm->sra_number)<div style="font-size: 9pt; font-weight: normal; color: #555555; letter-spacing: 1px; text-transform: uppercase; margin-top: 3px;">SRA {{ $firm->sra_number }}</div>@endif
                                            </div>
                                        @endif
                                    </td>
                                    <td valign="top" style="font-size: 13px; color: #222222; line-height: 1.5;">
                                        @foreach($addrLines as $line){{ $line }}<br>@endforeach
                                        @if(count($addrLines) && count($contactLines))<br>@endif
                                        @foreach($contactLines as $line){{ $line }}<br>@endforeach
                                    </td>
                                    <td width="180" valign="top" align="right">
                                        <div style="font-size: 25pt; font-weight: bold; color: #b02a30; letter-spacing: 1px; margin-bottom: 10px;">INVOICE</div>
                                        <div style="font-size: 13px; color: #444444; line-height: 1.5;">
                                            INVOICE: <span style="color: #1a5a8a;">{{ $invoice->invoice_number }}</span><br>
                                            DATE: {{ $invoice->created_at->format('d.m.Y') }}
                                        </div>
                                    </td>
                                </tr>
                            </table>

                            <div style="border-top: 1px dotted #8a8a8a; margin-top: 12px;"></div>

                            <!-- TO / FOR -->
                            <table width="100%" cellpadding="0" cellspacing="0" style="margin-top: 4px;">
                                <tr>
                                    <td width="50%" valign="top" style="padding: 10px 14px 12px 2px; font-size: 14px; line-height: 1.5;">
                                        <div style="font-weight: bold; color: #b02a30; margin-bottom: 3px;">TO:</div>
                                        {{ $clientContact?->getFullNameAttribute() ?: $clientName }}<br>
                                        @if($clientContact?->reference)Client ref: {{ $clientContact->reference }}<br>@endif
                                        @foreach($clientLines as $line){{ $line }}<br>@endforeach
                                        @if($clientContact?->invoiceEmail()){{ $clientContact->invoiceEmail() }}<br>@endif
                                        @if($clientContact?->phone){{ $clientContact->phone }}<br>@endif
                                        <span style="font-style: italic; text-decoration: underline;">Delivered via email</span>
                                    </td>
                                    <td width="50%" valign="top" style="padding: 10px 2px 12px 14px; border-left: 1px dotted #8a8a8a; font-size: 14px; line-height: 1.5;">
                                        <div style="font-weight: bold; color: #b02a30; margin-bottom: 3px;">FOR:</div>
                                        Advice re {{ $invoice->matter->name ?? 'legal services' }}<br>
                                        @if($invoice->matter?->matter_number)Our ref: {{ $invoice->matter->matter_number }}<br>@endif
                                        @if($invoice->matter?->practice_area){{ \App\Support\Letters\LetterCatalogue::matterTypeLabel($invoice->matter) }}<br>@endif
                                        @if($invoice->matter?->responsibleUser?->full_name)Fee earner: {{ $invoice->matter->responsibleUser->full_name }}<br>@endif
                                    </td>
                                </tr>
                            </table>

                            <div style="border-top: 1px dotted #8a8a8a;"></div>

                            <!-- Greeting / intro -->
                            <p style="margin: 16px 0 0; font-size: 14px; line-height: 1.6;">Dear {{ $clientName }},</p>
                            <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.6;">
                                Please find attached invoice <strong>{{ $invoice->invoice_number }}</strong> for
                                <strong>{{ $invoice->matter->name ?? 'legal services' }}</strong> for your records.
                            </p>

                            @if($customMessage)
                            <table width="100%" cellpadding="0" cellspacing="0" style="margin-top: 14px; border-left: 3px solid #b02a30; background-color: #fafafa;">
                                <tr>
                                    <td style="padding: 12px 16px; font-size: 13px; color: #333333; line-height: 1.6;">
                                        {!! nl2br(e($customMessage)) !!}
                                    </td>
                                </tr>
                            </table>
                            @endif

                            <!-- Items -->
                            <table width="100%" cellpadding="0" cellspacing="0" style="border-collapse: collapse; margin-top: 18px;">
                                <tr>
                                    <th align="left" style="padding: 6px 8px; font-size: 13px; font-weight: bold; color: #b02a30; text-transform: uppercase; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">Description</th>
                                    <th align="center" width="90" style="padding: 6px 8px; font-size: 13px; font-weight: bold; color: #b02a30; text-transform: uppercase; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">Hours</th>
                                    <th align="center" width="100" style="padding: 6px 8px; font-size: 13px; font-weight: bold; color: #b02a30; text-transform: uppercase; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">Rate</th>
                                    <th align="right" width="110" style="padding: 6px 8px; font-size: 13px; font-weight: bold; color: #b02a30; text-transform: uppercase; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">Amount</th>
                                </tr>
                                @foreach($rows as $row)
                                <tr>
                                    <td style="padding: 7px 8px; font-size: 13px; border-bottom: 1px solid #63a78f;">{{ $row['desc'] }}</td>
                                    <td align="center" style="padding: 7px 8px; font-size: 13px; border-bottom: 1px solid #63a78f;">{{ $row['hours'] }}</td>
                                    <td align="center" style="padding: 7px 8px; font-size: 13px; border-bottom: 1px solid #63a78f;">{{ $row['rate'] }}</td>
                                    <td align="right" style="padding: 7px 8px; font-size: 13px; border-bottom: 1px solid #63a78f;">{{ $row['amount'] }}</td>
                                </tr>
                                @endforeach
                            </table>

                            <!-- Totals -->
                            <table width="260" cellpadding="0" cellspacing="0" align="right" style="border-collapse: collapse; margin-top: 6px;">
                                @if($hasVat)
                                <tr>
                                    <td style="padding: 4px 8px; font-size: 13px;">VAT ({{ rtrim(rtrim(number_format((float) $invoice->vat_rate, 2, '.', ''), '0'), '.') }}%)</td>
                                    <td align="right" style="padding: 4px 8px; font-size: 13px;">£{{ number_format((float) $invoice->vat_amount, 2) }}</td>
                                </tr>
                                @endif
                                @if($hasDiscount)
                                <tr>
                                    <td style="padding: 4px 8px; font-size: 13px;">Discount @if($invoice->discount_reason)<span style="color: #666666;">({{ $invoice->discount_reason }})</span>@endif</td>
                                    <td align="right" style="padding: 4px 8px; font-size: 13px;">-£{{ number_format((float) $invoice->discount_amount, 2) }}</td>
                                </tr>
                                @endif
                                <tr>
                                    <td style="padding: 6px 8px; font-size: 14px; font-weight: bold; color: #b02a30; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">TOTAL</td>
                                    <td align="right" style="padding: 6px 8px; font-size: 14px; font-weight: bold; color: #b02a30; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">£{{ number_format((float) $invoice->total, 2) }}</td>
                                </tr>
                                @if($amountPaid > 0)
                                <tr>
                                    <td style="padding: 4px 8px; font-size: 13px;">Paid to date</td>
                                    <td align="right" style="padding: 4px 8px; font-size: 13px;">-£{{ number_format($amountPaid, 2) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding: 4px 8px; font-size: 13px; font-weight: bold; color: #b02a30;">Outstanding</td>
                                    <td align="right" style="padding: 4px 8px; font-size: 13px; font-weight: bold; color: #b02a30;">£{{ number_format($amountOutstanding, 2) }}</td>
                                </tr>
                                @endif
                            </table>
                            <div style="clear: both;"></div>

                            <p style="margin: 14px 0 0; font-size: 13px;">
                                <strong style="color: #b02a30;">Payment Terms:</strong> Payment due on receipt of invoice
                            </p>
                            <p style="margin: 6px 0 0; font-size: 14px; font-weight: bold; color: #b02a30;">THANK YOU</p>

                            @if($hasBankDetails)
                            <div style="border-top: 1px dotted #8a8a8a; margin-top: 14px; padding-top: 12px; font-size: 14px;">
                                <div style="font-size: 15px; font-weight: bold;">Please make bank transfers to (preferred):</div>
                                <div style="margin-top: 8px; line-height: 1.6;">
                                    @if($bankDetails['bank_account_name'])<div style="font-weight: bold; color: #b02a30;">{{ $bankDetails['bank_account_name'] }}</div>@endif
                                    @if($bankDetails['bank_name'])<div>Bank Name: {{ $bankDetails['bank_name'] }}</div>@endif
                                    @if($bankDetails['bank_sort_code'])<div>Sort Code: {{ $bankDetails['bank_sort_code'] }}</div>@endif
                                    @if($bankDetails['bank_account_number'])<div>Account No: {{ $bankDetails['bank_account_number'] }}</div>@endif
                                    @if($bankDetails['bank_swift_code'])<div>SWIFT BIC: {{ $bankDetails['bank_swift_code'] }}</div>@endif
                                    @if($bankDetails['bank_iban'])<div>IBAN: {{ $bankDetails['bank_iban'] }}</div>@endif
                                    @if($bankDetails['payment_instructions'])<div style="margin-top: 8px; font-size: 12px;">{!! nl2br(e($bankDetails['payment_instructions'])) !!}</div>@endif
                                </div>
                                <div style="font-weight: bold; color: #b02a30; margin-top: 14px;">IMPORTANT</div>
                                <div style="font-size: 13px; margin-top: 4px;">Please include the invoice number(s) when transferring funds to assist us in identifying the payment.</div>
                            </div>
                            @endif

                            <p style="margin: 18px 0 0; font-size: 13px; line-height: 1.6;">
                                Kind regards,<br><strong>{{ $firm->name }}</strong>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <td style="background-color: #e3bcbc; padding: 12px 20px; font-size: 10px; color: #5a2b2b; text-align: center; line-height: 1.5;">
                            @if($legalFooter)
                                {{ $legalFooter }}
                            @else
                                {{ $firm->name }}@if(count($addrLines)) · {{ implode(', ', $addrLines) }}@endif
                                @if($firm->company_number)<br>Registered in England and Wales under company number {{ $firm->company_number }}.@endif
                                @if($firm->sra_number) Authorised and regulated by the Solicitors Regulation Authority (SRA) under number {{ $firm->sra_number }}.@endif
                                @if($firm->vat_number) VAT No: {{ $firm->vat_number }}.@endif
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
