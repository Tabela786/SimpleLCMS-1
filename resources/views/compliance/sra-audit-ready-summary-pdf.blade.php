<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <style>
        body { font-family: Helvetica, Arial, sans-serif; color: #1f2933; font-size: 12px; }
        h1 { font-size: 18px; margin: 0 0 4px; }
        h2 { font-size: 14px; margin: 18px 0 8px; }
        p { margin: 0 0 8px; }
        table { width: 100%; border-collapse: collapse; }
        th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        th { font-size: 11px; color: #52606d; }
        .muted { color: #52606d; }
        .badge { font-weight: bold; text-transform: uppercase; }
    </style>
</head>
<body>
    <p class="muted">{{ $firm->name }}@if($firm->sra_number) · SRA {{ $firm->sra_number }}@endif</p>
    <h1>SRA Audit Ready summary</h1>
    <p>Period covered: {{ $period_label }}</p>
    <p class="muted">Generated {{ $generated_at }} by {{ $generated_by }}</p>
    <p>Overall readiness: <span class="badge">{{ $dashboard['overall'] }}</span> — {{ $dashboard['overall_label'] }}</p>

    <h2>Checklist findings</h2>
    <table>
        <thead>
            <tr>
                <th>Item</th>
                <th>Status</th>
                <th>Count</th>
                <th>Finding</th>
            </tr>
        </thead>
        <tbody>
            @foreach($dashboard['items'] as $item)
                <tr>
                    <td>{{ $item['title'] }}<br><span class="muted">{{ $item['citation'] }}</span></td>
                    <td>{{ strtoupper($item['status']) }}</td>
                    <td>{{ $item['count'] }}</td>
                    <td>{{ $item['summary'] }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Register totals</h2>
    <p>Breaches: {{ $dashboard['register_totals']['breach'] }} · Complaints: {{ $dashboard['register_totals']['complaint'] }} · Undertakings: {{ $dashboard['register_totals']['undertaking'] }}</p>

    <h2>Note</h2>
    <p>{{ $honest_note }}</p>
</body>
</html>
