<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="UTF-8">
    <title>Client account reconciliation {{ $report['as_at_display'] }}</title>
    <style>
        @page { size: A4; margin: 28px 32px; }
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body { font-family: Helvetica, Arial, sans-serif; color: #1f2933; font-size: 10pt; line-height: 1.4; }
        h1 { font-size: 16pt; margin-bottom: 2px; }
        h2 { font-size: 12pt; margin: 16px 0 6px; }
        .muted { color: #52606d; }
        .rule { border-top: 1px solid #cbd2d9; margin: 10px 0; }
        table { width: 100%; border-collapse: collapse; margin-top: 4px; }
        th, td { text-align: left; vertical-align: top; padding: 4px 6px; border-bottom: 1px solid #e4e7eb; }
        th { font-size: 8.5pt; text-transform: uppercase; letter-spacing: 0.04em; color: #52606d; }
        .num { text-align: right; font-variant-numeric: tabular-nums; white-space: nowrap; }
        .serious { color: #9b1c1c; font-weight: bold; }
        .box { width: 100%; margin-top: 8px; }
        .box td { width: 33%; border: 1px solid #cbd2d9; padding: 8px; }
        .figure { font-size: 13pt; font-weight: bold; }
        .footer { margin-top: 18px; font-size: 8.5pt; color: #52606d; }
    </style>
</head>
<body>
    <h1>Client account reconciliation</h1>
    <p class="muted">
        {{ $report['firm_name'] }}
        @if (! empty($report['bank_account_name']) || ! empty($report['masked_account']))
            · {{ $report['bank_account_name'] }}
            @if (! empty($report['masked_account']))
                {{ $report['masked_account'] }}
            @endif
        @endif
    </p>
    <p>Statement date {{ $report['as_at_display'] }}. Prepared {{ $report['reconciliation_date_display'] }}@if ($report['performer_name']) by {{ $report['performer_name'] }}@endif.</p>
    <p class="muted">SRA Accounts Rules 2019, rule 8.3. Bank statement, client cash book and client ledgers.</p>

    @if ($report['workflow_status'] === 'signed_off')
        <p><strong>Signed off</strong> by {{ $report['sign_off_name'] }} on {{ $report['signed_off_display'] }}. This record is locked.</p>
        @if ($report['sign_off_comment'])
            <p>Comment: {{ $report['sign_off_comment'] }}</p>
        @endif
    @elseif ($report['workflow_status'] === 'draft')
        <p><strong>In progress.</strong> Not yet signed off.</p>
    @else
        <p><strong>Quick balance check.</strong> This is not a signed client-account reconciliation.</p>
    @endif

    <table class="box">
        <tr>
            <td>
                <div class="muted">Bank statement</div>
                <div class="figure">£{{ $report['paper_statement_balance'] }}</div>
                @if ($report['adjusted_bank_balance'] !== null)
                    <div class="muted">Adjusted for uncleared items £{{ $report['adjusted_bank_balance'] }}</div>
                @endif
            </td>
            <td>
                <div class="muted">Client cash book</div>
                <div class="figure">£{{ $report['system_cash_sheet_balance'] }}</div>
                <div class="muted">Difference £{{ $report['bank_cash_difference'] }}</div>
            </td>
            <td>
                <div class="muted">Client ledgers</div>
                <div class="figure">£{{ $report['aggregate_client_ledger_balance'] }}</div>
                <div class="muted">Difference £{{ $report['cash_ledger_difference'] }}</div>
            </td>
        </tr>
    </table>

    @if ($report['bank_difference_explanation'])
        <p style="margin-top: 8px;"><strong>Bank and cash book:</strong> {{ $report['bank_difference_explanation'] }}</p>
    @endif
    @if ($report['ledger_difference_explanation'])
        <p><strong>Cash book and ledgers:</strong> {{ $report['ledger_difference_explanation'] }}</p>
    @endif

    @if (count($report['overdrawn']))
        <h2 class="serious">Overdrawn client ledgers</h2>
        <table>
            <thead>
                <tr><th>Matter</th><th class="num">Balance</th><th>Explanation</th></tr>
            </thead>
            <tbody>
                @foreach ($report['overdrawn'] as $row)
                    <tr>
                        <td>{{ $row['matter_number'] }} {{ $row['matter_name'] }}</td>
                        <td class="num serious">£{{ $row['balance'] }}</td>
                        <td>{{ $row['explanation'] ?: 'No explanation' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @else
        <p style="margin-top: 10px;">No client ledger is overdrawn.</p>
    @endif

    <h2>Cash book</h2>
    @if (count($report['cash_items']) === 0)
        <p class="muted">No uncleared cash book items were outstanding at this date.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>Date</th><th>Matter</th><th>Description</th><th class="num">In</th><th class="num">Out</th><th>On statement</th><th>Reason</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report['cash_items'] as $item)
                    <tr>
                        <td>{{ $item['value_date_display'] }}</td>
                        <td>{{ $item['matter_number'] }} {{ $item['matter_name'] }}</td>
                        <td>{{ $item['narrative'] }}@if ($item['reference']) ({{ $item['reference'] }})@endif</td>
                        <td class="num">{{ $item['entry_type'] === 'debit' ? '£'.$item['amount'] : '' }}</td>
                        <td class="num">{{ $item['entry_type'] === 'credit' ? '£'.$item['amount'] : '' }}</td>
                        <td>{{ $item['cleared'] ? 'Yes' : 'No' }}</td>
                        <td>{{ $item['explanation'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <h2>Bank statement lines</h2>
    @if (! $report['has_statement'])
        <p class="muted">No statement file was uploaded. Items were ticked against the paper statement.</p>
    @elseif (count($report['statement_lines']) === 0)
        <p class="muted">A file was uploaded{{ $report['statement_name'] ? ' ('.$report['statement_name'].')' : '' }} but no lines were kept.</p>
    @else
        <p class="muted">{{ $report['statement_name'] }}</p>
        <table>
            <thead>
                <tr><th>Date</th><th>Description</th><th class="num">In</th><th class="num">Out</th><th class="num">Balance</th><th>Matched</th><th>Reason</th></tr>
            </thead>
            <tbody>
                @foreach ($report['statement_lines'] as $line)
                    <tr>
                        <td>{{ $line['line_date_display'] }}</td>
                        <td>{{ $line['description'] }}</td>
                        <td class="num">{{ $line['money_in'] !== '0.00' ? '£'.$line['money_in'] : '' }}</td>
                        <td class="num">{{ $line['money_out'] !== '0.00' ? '£'.$line['money_out'] : '' }}</td>
                        <td class="num">{{ $line['balance'] !== null ? '£'.$line['balance'] : '' }}</td>
                        <td>{{ $line['fully_matched'] ? 'Yes' : 'No' }}</td>
                        <td>{{ $line['explanation'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if (count($report['ledger_lines']))
        <h2>Client ledger balances</h2>
        <table>
            <thead>
                <tr><th>Matter</th><th>Name</th><th class="num">Balance</th></tr>
            </thead>
            <tbody>
                @foreach ($report['ledger_lines'] as $line)
                    <tr>
                        <td>{{ $line['matter_number'] }}</td>
                        <td>{{ $line['matter_name'] }}</td>
                        <td class="num {{ (isset($line['balance']) && str_starts_with((string) $line['balance'], '-')) ? 'serious' : '' }}">£{{ $line['balance'] }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    <p class="footer">Nothing in this report was sent to the bank or to a client. It is the firm's own record of the reconciliation.</p>
</body>
</html>
