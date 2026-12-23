<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Payment received — {{ $invoice->invoice_number }}</title>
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

    $methodLabel = match ($payment->method) {
        'cash' => 'Cash',
        'cheque' => 'Cheque',
        'bacs' => 'BACS',
        'faster_payments' => 'Faster Payments',
        'chaps' => 'CHAPS',
        'card' => 'Card',
        'bank_transfer' => 'Bank Transfer',
        'stripe_card' => 'Card',
        'stripe_sepa' => 'Bank Debit (SEPA)',
        default => str_replace('_', ' ', (string) $payment->method),
    };

    $logoUrl = null;
    if ($firm->logo_path) {
        $logoUrl = \Illuminate\Support\Str::startsWith($firm->logo_path, 'http')
            ? $firm->logo_path
            : (file_exists(public_path('storage/' . $firm->logo_path))
                ? asset('storage/' . $firm->logo_path)
                : null);
    }

    $legalFooter = null;
    if ($firm->company_number) {
        $legalEntity = $firm->bank_account_name ?: $firm->name;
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
@endphp
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f0f0f0; padding: 24px 12px;">
        <tr>
            <td align="center">
                <table width="640" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px dotted #8a8a8a;">
                    <tr>
                        <td style="padding: 18px 20px 0;">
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

                            <table width="100%" cellpadding="0" cellspacing="0" style="margin-top: 4px;">
                                <tr>
                                    <td width="50%" valign="top" style="padding: 10px 14px 12px 2px; font-size: 14px; line-height: 1.5;">
                                        <div style="font-weight: bold; color: #b02a30; margin-bottom: 3px;">TO:</div>
                                        {{ $clientContact?->getFullNameAttribute() ?: $clientName }}<br>
                                        @if($clientContact?->reference)Client ref: {{ $clientContact->reference }}<br>@endif
                                        @foreach($clientLines as $line){{ $line }}<br>@endforeach
                                        <span style="font-style: italic; text-decoration: underline;">Delivered via email</span>
                                    </td>
                                    <td width="50%" valign="top" style="padding: 10px 2px 12px 14px; border-left: 1px dotted #8a8a8a; font-size: 14px; line-height: 1.5;">
                                        <div style="font-weight: bold; color: #b02a30; margin-bottom: 3px;">FOR:</div>
                                        Advice re {{ $invoice->matter->name ?? 'legal services' }}<br>
                                        @if($invoice->matter?->matter_number)Our ref: {{ $invoice->matter->matter_number }}<br>@endif
                                    </td>
                                </tr>
                            </table>

                            <div style="border-top: 1px dotted #8a8a8a;"></div>

                            <p style="margin: 16px 0 0; font-size: 14px; line-height: 1.6;">Dear {{ $clientName }},</p>
                            <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.6;">
                                Thank you — we have received your payment of
                                <strong>£{{ number_format((float) $payment->amount, 2) }}</strong>
                                on {{ $payment->paid_at->timezone('Europe/London')->format('d.m.Y') }} by {{ $methodLabel }}
                                towards invoice <strong>{{ $invoice->invoice_number }}</strong>
                                for <strong>{{ $invoice->matter->name ?? 'legal services' }}</strong>.
                                A copy of the invoice, showing your payment, is attached for your records.
                            </p>

                            <!-- Totals -->
                            <table width="260" cellpadding="0" cellspacing="0" align="right" style="border-collapse: collapse; margin-top: 18px;">
                                <tr>
                                    <td style="padding: 4px 8px; font-size: 13px;">TOTAL</td>
                                    <td align="right" style="padding: 4px 8px; font-size: 13px;">£{{ number_format((float) $invoice->total, 2) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding: 4px 8px; font-size: 13px;">Paid to date</td>
                                    <td align="right" style="padding: 4px 8px; font-size: 13px;">-£{{ number_format($amountPaid, 2) }}</td>
                                </tr>
                                <tr>
                                    <td style="padding: 6px 8px; font-size: 14px; font-weight: bold; color: #b02a30; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">OUTSTANDING</td>
                                    <td align="right" style="padding: 6px 8px; font-size: 14px; font-weight: bold; color: #b02a30; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;">£{{ number_format($amountOutstanding, 2) }}</td>
                                </tr>
                            </table>
                            <div style="clear: both;"></div>

                            @if($amountOutstanding <= 0.01)
                                <p style="margin: 14px 0 0; font-size: 14px; font-weight: bold; color: #b02a30;">This invoice is now paid in full.</p>
                            @endif

                            <p style="margin: 14px 0 0; font-size: 14px; font-weight: bold; color: #b02a30;">THANK YOU</p>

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
