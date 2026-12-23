<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Invoice {{ $invoice->invoice_number }}</title>
    <style>
        /* DomPDF-safe: tables only, no flexbox. A4 with narrow margins so the
           dotted frame sits close to the edge like the firm template. */
        @page { size: A4; margin: 26px 30px; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Helvetica, Arial, sans-serif; color: #222222; font-size: 10.5pt; line-height: 1.45; }
        .brand { color: #b02a30; }
        .frame { border: 1px dotted #8a8a8a; padding: 14px 16px; }
        /* Full-page stretch (page 1): header at the top, footer band pinned
           to the bottom of the A4 frame, content flows between them.
           A4 content height at 26px page margins ≈ 1070px; 1060px leaves
           rounding headroom so the frame never spills to a blank page. */
        .frame-full { position: relative; height: 1060px; }
        .frame-full .footer-band { position: absolute; left: 0; right: 0; bottom: 0; margin: 0 -16px -14px -16px; }
        table.layout { width: 100%; border-collapse: collapse; }
        table.layout td { vertical-align: top; }

        /* ── Header ── */
        .logo-cell { width: 128px; }
        .logo-cell img { width: 118px; }
        .wordmark { font-size: 16pt; font-weight: bold; color: #b02a30; line-height: 1.2; }
        .wordmark small { display: block; font-size: 9pt; font-weight: normal; color: #555555; letter-spacing: 1px; text-transform: uppercase; margin-top: 3px; }
        .firm-address { text-align: left; font-size: 9.5pt; padding-left: 8px; }
        .firm-address .addr { margin-bottom: 10px; }
        .invoice-title-cell { text-align: right; width: 180px; }
        .invoice-title { font-size: 25pt; font-weight: bold; color: #b02a30; letter-spacing: 1px; margin-bottom: 12px; }
        .invoice-meta { font-size: 9.5pt; color: #444444; }
        .invoice-meta .num { color: #1a5a8a; }
        .header-rule { border-top: 1px dotted #8a8a8a; margin: 10px 0 0 0; }

        /* ── TO / FOR ── */
        .tofor { margin-top: 10px; border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a; }
        .tofor td { padding: 8px 10px 12px 10px; }
        .tofor .divider { border-left: 1px dotted #8a8a8a; }
        .block-label { font-size: 10.5pt; font-weight: bold; color: #b02a30; margin-bottom: 2px; }
        .tofor p { font-size: 10pt; }
        .delivered { font-style: italic; text-decoration: underline; margin-top: 10px; }

        /* ── Items table ── */
        table.items { width: 100%; border-collapse: collapse; margin-top: 10px; }
        table.items th {
            font-size: 10pt; font-weight: bold; color: #b02a30; text-transform: uppercase;
            text-align: left; padding: 4px 8px;
            border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;
        }
        table.items th.num, table.items td.num { text-align: right; }
        table.items th.c, table.items td.c { text-align: center; }
        table.items td {
            font-size: 10pt; padding: 5px 8px;
            border-bottom: 1px solid #63a78f;
        }
        table.totals { width: 42%; margin-left: 58%; border-collapse: collapse; margin-top: 4px; }
        table.totals td { font-size: 10pt; padding: 3px 8px; }
        table.totals td.num { text-align: right; }
        table.totals tr.grand td {
            border-top: 1px dotted #8a8a8a; border-bottom: 1px dotted #8a8a8a;
            padding: 6px 8px; font-weight: bold; color: #b02a30;
        }

        /* ── Greeting (mirrors the email body) ── */
        .greeting { margin-top: 12px; font-size: 10.5pt; }
        .intro { margin-top: 5px; font-size: 10.5pt; }
        .custom-message { margin-top: 10px; border-left: 3px solid #b02a30; background: #fafafa; padding: 8px 12px; font-size: 10pt; }

        /* ── Below the table ── */
        .terms { margin-top: 8px; font-size: 10pt; }
        .terms .brand { font-weight: bold; }
        .thanks { margin-top: 8px; font-size: 10.5pt; font-weight: bold; color: #b02a30; }
        .bank-heading { margin-top: 14px; font-size: 11pt; font-weight: bold; color: #222222; }
        .footer-band {
            margin: 12px -16px -14px -16px; background: #e3bcbc;
            padding: 10px 16px; font-size: 7.5pt; color: #5a2b2b;
            text-align: center; line-height: 1.5;
        }

        /* ── Bank block + sign-off (page 1, as in the email) ── */
        .bank-block { font-size: 10.5pt; margin-top: 8px; line-height: 1.5; }
        .bank-block .acct-name { font-weight: bold; color: #b02a30; }
        .important { font-size: 10.5pt; font-weight: bold; color: #b02a30; margin: 12px 0 4px 0; }
        .kind-regards { margin-top: 16px; font-size: 10.5pt; }
        .kind-regards strong { color: #222222; }

        /* ── Page 2 ── */
        .page-break { page-break-before: always; }
        .assess-title { font-size: 10.5pt; font-weight: bold; color: #b02a30; margin: 14px 0 6px 0; }
        ul.assess { margin: 4px 0 0 18px; font-size: 10pt; }
        ul.assess li { margin-bottom: 7px; }
        .signed-label { font-size: 10.5pt; font-weight: bold; color: #b02a30; margin-top: 26px; }
        .signature img { width: 190px; margin-top: 2px; }
        .signature-line { margin-top: 30px; border-top: 1px solid #8a8a8a; width: 220px; }
    </style>
</head>
<body>
@php
    $addrLines = array_filter([
        $firm->address_line1,
        $firm->address_line2,
        trim(implode(' ', array_filter([$firm->city, $firm->postcode]))),
        $firm->county,
    ]);

    $contactLines = array_filter([
        $firm->phone,
        $firm->email,
        $firm->website,
    ]);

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

    $rows = [];
    if ($lineItems && $lineItems->count() > 0) {
        foreach ($lineItems as $item) {
            $rows[] = [
                'desc'   => $item->description,
                'hours'  => $qty($item->quantity),
                'rate'   => '£' . number_format((float) $item->unit_rate, 2),
                'amount' => '£' . number_format((float) $item->amount, 2),
            ];
        }
    } else {
        $rows[] = [
            'desc'   => 'Legal services',
            'hours'  => '1',
            'rate'   => '£' . number_format((float) $invoice->total, 2),
            'amount' => '£' . number_format((float) $invoice->total, 2),
        ];
    }
    $hasBankDetails = collect($bankDetails)->filter()->isNotEmpty();
    $amountPaid = (float) $invoice->amount_paid;
    $amountOutstanding = (float) $invoice->amount_outstanding;
    $hasDiscount = (float) $invoice->discount_amount > 0;
    $hasVat = (float) $invoice->vat_rate > 0;

    $footerBits = array_filter([
        $firm->company_number ? 'Registered in England and Wales under company number ' . $firm->company_number . '.' : null,
        $firm->sra_number ? 'Authorised and regulated by the Solicitors Regulation Authority (SRA) under number ' . $firm->sra_number . '.' : null,
        $firm->vat_number ? 'VAT No: ' . $firm->vat_number . '.' : null,
    ]);

    // Firm legal footer, composed from the firm's own record: trading name,
    // legal entity (the bank account name), company/SRA numbers and the
    // registered-office address on file. Firms without a company number
    // fall back to the generic name/address band below.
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
@endphp

    {{-- ══════════ PAGE 1 ══════════ --}}
    <div class="frame frame-full">
        <table class="layout">
            <tr>
                <td class="logo-cell">
                    @if($logoPath)
                        <img src="{{ $logoPath }}" alt="{{ $firm->name }}">
                    @else
                        <div class="wordmark">
                            {{ $firm->name }}
                            @if($firm->sra_number)<small>SRA {{ $firm->sra_number }}</small>@endif
                        </div>
                    @endif
                </td>
                <td class="firm-address">
                    <div class="addr">
                        @foreach($addrLines as $line){{ $line }}<br>@endforeach
                    </div>
                    @if(count($contactLines))
                    <div class="addr">
                        @foreach($contactLines as $line){{ $line }}<br>@endforeach
                    </div>
                    @endif
                </td>
                <td class="invoice-title-cell">
                    <div class="invoice-title">INVOICE</div>
                    <div class="invoice-meta">
                        INVOICE: <span class="num">{{ $invoice->invoice_number }}</span><br>
                        DATE: {{ $invoice->created_at->format('d.m.Y') }}
                    </div>
                </td>
            </tr>
        </table>
        <div class="header-rule"></div>

        <table class="layout tofor">
            <tr>
                <td style="width: 50%;">
                    <div class="block-label">TO:</div>
                    <p>{{ $clientContact?->getFullNameAttribute() ?: $clientName }}</p>
                    @if($clientContact?->reference)
                        <p>Client ref: {{ $clientContact->reference }}</p>
                    @endif
                    @foreach($clientLines as $line)<p>{{ $line }}</p>@endforeach
                    @if($clientContact?->invoiceEmail())
                        <p>{{ $clientContact->invoiceEmail() }}</p>
                    @endif
                    @if($clientContact?->phone)
                        <p>{{ $clientContact->phone }}</p>
                    @endif
                    @if($invoice->sent_at || $invoice->last_emailed_at)
                        <p class="delivered">Delivered via email</p>
                    @endif
                </td>
                <td class="divider" style="width: 50%;">
                    <div class="block-label">FOR:</div>
                    <p>Advice re {{ $invoice->matter->name ?? 'legal services' }}</p>
                    @if($invoice->matter?->matter_number)
                        <p>Our ref: {{ $invoice->matter->matter_number }}</p>
                    @endif
                    @if($invoice->matter?->practice_area)
                        <p>{{ \App\Support\Letters\LetterCatalogue::matterTypeLabel($invoice->matter) }}</p>
                    @endif
                    @if($invoice->matter?->responsibleUser?->full_name)
                        <p>Fee earner: {{ $invoice->matter->responsibleUser->full_name }}</p>
                    @endif
                </td>
            </tr>
        </table>

        <p class="greeting">Dear {{ $clientName }},</p>
        <p class="intro">Please find attached invoice <strong>{{ $invoice->invoice_number }}</strong> for <strong>{{ $invoice->matter->name ?? 'legal services' }}</strong> for your records.</p>
        @if(!empty($customMessage))
            <div class="custom-message">{!! nl2br(e($customMessage)) !!}</div>
        @endif

        <table class="items">
            <thead>
                <tr>
                    <th style="width: 52%;">Description</th>
                    <th class="c" style="width: 14%;">Hours</th>
                    <th class="c" style="width: 16%;">Rate</th>
                    <th class="num" style="width: 18%;">Amount</th>
                </tr>
            </thead>
            <tbody>
                @foreach($rows as $row)
                <tr>
                    <td>{{ $row['desc'] }}</td>
                    <td class="c">{{ $row['hours'] }}</td>
                    <td class="c">{{ $row['rate'] }}</td>
                    <td class="num">{{ $row['amount'] }}</td>
                </tr>
                @endforeach
            </tbody>
        </table>

        <table class="totals">
            @if($hasVat)
            <tr>
                <td>VAT ({{ rtrim(rtrim(number_format((float) $invoice->vat_rate, 2, '.', ''), '0'), '.') }}%)</td>
                <td class="num">£{{ number_format((float) $invoice->vat_amount, 2) }}</td>
            </tr>
            @endif
            @if($hasDiscount)
            <tr>
                <td>
                    Discount
                    @if($invoice->discount_reason)
                        <br><span style="font-size: 8.5pt; color: #666666;">{{ $invoice->discount_reason }}</span>
                    @endif
                </td>
                <td class="num">-£{{ number_format((float) $invoice->discount_amount, 2) }}</td>
            </tr>
            @endif
            <tr class="grand">
                <td>TOTAL</td>
                <td class="num">£{{ number_format((float) $invoice->total, 2) }}</td>
            </tr>
            @if($amountPaid > 0)
            <tr>
                <td>Paid to date</td>
                <td class="num">-£{{ number_format($amountPaid, 2) }}</td>
            </tr>
            <tr>
                <td><strong>Outstanding</strong></td>
                <td class="num"><strong>£{{ number_format($amountOutstanding, 2) }}</strong></td>
            </tr>
            @endif
        </table>

        <p class="terms">
            <span class="brand">Payment Terms:</span> Payment due on receipt of invoice
        </p>
        <p class="thanks">THANK YOU</p>
        @if($hasBankDetails)
            <p class="bank-heading">Please make bank transfers to (preferred):</p>
            <div class="bank-block">
                @if($bankDetails['bank_account_name'])
                    <div class="acct-name">{{ $bankDetails['bank_account_name'] }}</div>
                @endif
                @if($bankDetails['bank_name'])<div>Bank Name: {{ $bankDetails['bank_name'] }}</div>@endif
                @if($bankDetails['bank_sort_code'])<div>Sort Code: {{ $bankDetails['bank_sort_code'] }}</div>@endif
                @if($bankDetails['bank_account_number'])<div>Account No: {{ $bankDetails['bank_account_number'] }}</div>@endif
                @if($bankDetails['bank_swift_code'])<div>SWIFT BIC: {{ $bankDetails['bank_swift_code'] }}</div>@endif
                @if($bankDetails['bank_iban'])<div>IBAN: {{ $bankDetails['bank_iban'] }}</div>@endif
                @if($bankDetails['payment_instructions'])
                    <div style="margin-top: 8px;">{{ $bankDetails['payment_instructions'] }}</div>
                @endif
            </div>

            <div class="important">IMPORTANT</div>
            <p style="font-size: 10pt;">Please include the invoice number(s) when transferring funds to assist us in identifying the payment.</p>
        @endif

        <p class="kind-regards">Kind regards,<br><strong>{{ $firm->name }}</strong></p>

        <div class="footer-band">
            @if($legalFooter)
                {{ $legalFooter }}
            @else
                {{ $firm->name }}@if(count($addrLines)) · {{ implode(', ', $addrLines) }}@endif
                @if(count($footerBits))<br>{{ implode(' ', $footerBits) }}@endif
            @endif
        </div>
    </div>

    {{-- ══════════ PAGE 2 ══════════ --}}
    <div class="page-break"></div>
    <div class="frame">
        <div class="assess-title">Detailed Assessment by the Court</div>
        <ul class="assess">
            <li>If this is a contentious matter, you have the right to request, within 3 months of receiving this bill (provided we have not begun debt recovery proceedings), that we send you a detailed bill outlining the costs charged.</li>
            <li>Please note, requesting a detailed bill will render the original bill invalid. The detailed bill may reflect a higher amount if the recalculated costs warrant it.</li>
            <li>You are entitled to apply to the Court to have our bill assessed, regardless of whether the bill is contentious or non-contentious. However, you must make the application.</li>
            <li>If you apply within one month of receiving the bill, you have an automatic right to have it assessed. If you apply after one month, the Court may agree to an assessment but could impose conditions. In such cases, we will generally ask the Court to require you to pay the full bill amount into Court while the assessment is pending.</li>
            <li>If more than 12 months have passed since the bill was issued, the Court will typically only order an assessment under exceptional circumstances.</li>
        </ul>

        <div class="signed-label">Signed:</div>
        @if($signaturePath)
            <div class="signature"><img src="{{ $signaturePath }}" alt="Signature"></div>
        @else
            <div class="signature-line"></div>
        @endif
    </div>
</body>
</html>
