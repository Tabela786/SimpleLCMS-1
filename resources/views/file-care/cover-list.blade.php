<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <title>Holiday cover — {{ $feeEarner }}</title>
    <style>
        @page { size: A4; margin: 18mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: Helvetica, Arial, sans-serif; color: #1a1a1a; font-size: 11pt; line-height: 1.4; margin: 0; }
        h1 { font-size: 16pt; margin: 0 0 4px; }
        .rule { height: 3px; background: #01B88E; margin: 10px 0 14px; }
        .meta { color: #444; font-size: 10pt; margin-bottom: 14px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; vertical-align: top; border-bottom: 1px solid #ddd; padding: 6px 8px; font-size: 10pt; }
        th { font-size: 9pt; text-transform: uppercase; letter-spacing: 0.04em; color: #555; }
        .actions { margin: 0 0 12px; }
        .actions a, .actions button { font: inherit; margin-right: 8px; }
        @media print { .actions { display: none; } }
    </style>
</head>
<body>
    @unless($forPdf)
        <div class="actions">
            <button type="button" onclick="window.print()">Print</button>
            <a href="{{ $pdfUrl }}">Download PDF</a>
        </div>
    @endunless
    <p style="font-size:9pt;letter-spacing:0.08em;text-transform:uppercase;color:#555;margin:0;">{{ $firmName }}</p>
    <h1>Holiday cover</h1>
    <div class="rule"></div>
    <p class="meta">{{ $feeEarner }} · {{ $fromLabel }} to {{ $toLabel }}</p>
    @if(count($items) === 0)
        <p>Nothing falls in these dates.</p>
    @else
        <table>
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Kind</th>
                    <th>Matter</th>
                    <th>What</th>
                    <th>Cover</th>
                </tr>
            </thead>
            <tbody>
                @foreach($items as $item)
                    <tr>
                        <td>{{ $item['when_label'] }}</td>
                        <td>{{ $item['kind'] }}</td>
                        <td>{{ $item['matter_number'] }}<br>{{ $item['matter_name'] }}</td>
                        <td>{{ $item['title'] }}</td>
                        <td>{{ $item['cover_name'] ?: '—' }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
