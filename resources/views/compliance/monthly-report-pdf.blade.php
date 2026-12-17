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
        th, td { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e5e7eb; }
        th { font-size: 11px; color: #52606d; }
        .muted { color: #52606d; }
    </style>
</head>
<body>
    <p class="muted">{{ $firm->name }}</p>
    <h1>Monthly compliance report</h1>
    <p>{{ $report['period_label'] ?? '' }}</p>
    <p class="muted">For staff of the firm only. Money figures are not printed on this report.</p>

    <h2>Scores</h2>
    <table>
        <thead>
            <tr>
                <th>Area</th>
                <th>Score</th>
                <th>Open items</th>
                <th>Since last month</th>
            </tr>
        </thead>
        <tbody>
            @foreach(($report['scores'] ?? []) as $score)
                <tr>
                    <td>{{ $score['label'] }}</td>
                    <td>{{ $score['score'] }} / 100</td>
                    <td>{{ $score['open'] }}@if(($score['serious'] ?? 0) > 0) ({{ $score['serious'] }} serious) @endif</td>
                    <td>
                        @if(($score['direction'] ?? '') === 'better') Better
                        @elseif(($score['direction'] ?? '') === 'worse') Worse
                        @elseif(($score['direction'] ?? '') === 'unchanged') No change
                        @else First report
                        @endif
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <h2>Top things to put right</h2>
    @forelse(($report['top_fixes'] ?? []) as $index => $fix)
        <p>
            <strong>{{ $index + 1 }}. {{ $fix['title'] }}</strong>
            @if(!empty($fix['matter_number']))
                — {{ $fix['matter_number'] }}@if(!empty($fix['matter_name'])) {{ $fix['matter_name'] }} @endif
            @endif
            <br>{{ $fix['suggested_fix'] }}
        </p>
    @empty
        <p>Nothing needs attention.</p>
    @endforelse

    <p class="muted">{{ $report['open_count'] ?? 0 }} open items, {{ $report['serious_count'] ?? 0 }} of them serious.</p>
</body>
</html>
