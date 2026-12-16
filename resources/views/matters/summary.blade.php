<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <title>Matter summary — {{ $summary['matter_number'] }}</title>
    <style>
        @page { size: A4; margin: 16mm 14mm; }
        * { box-sizing: border-box; }
        body { font-family: Helvetica, Arial, sans-serif; color: #1a1a1a; font-size: 10.5pt; line-height: 1.4; margin: 0; }
        h1 { font-size: 16pt; margin: 0 0 2px; }
        h2 { font-size: 11pt; margin: 14px 0 4px; }
        .rule { height: 3px; background: #01B88E; margin: 8px 0 12px; }
        .kicker { font-size: 9pt; letter-spacing: 0.08em; text-transform: uppercase; color: #555; margin: 0; }
        table.facts { width: 100%; border-collapse: collapse; }
        table.facts td { vertical-align: top; padding: 2px 8px 2px 0; }
        table.facts td.k { width: 28%; color: #555; }
        ul { margin: 4px 0 0; padding-left: 16px; }
        li { margin: 0 0 2px; }
        .actions { margin: 0 0 12px; }
        .actions a, .actions button { font: inherit; margin-right: 8px; }
        .foot { margin-top: 16px; font-size: 8.5pt; color: #666; }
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
    <p class="kicker">{{ $summary['firm_name'] }} · Prepared {{ $summary['prepared_on'] }}</p>
    <h1>{{ $summary['matter_number'] }}</h1>
    <p style="margin:0 0 4px;">{{ $summary['name'] }}</p>
    <div class="rule"></div>

    <h2>Key facts</h2>
    <table class="facts">
        <tr><td class="k">Status</td><td>{{ $summary['status'] }}</td></tr>
        <tr><td class="k">Practice area</td><td>{{ $summary['practice_area'] }}</td></tr>
        <tr><td class="k">Fee arrangement</td><td>{{ $summary['fee_arrangement'] }}</td></tr>
        <tr><td class="k">Fee earner</td><td>{{ $summary['fee_earner'] }}</td></tr>
        @if($summary['originator'])
            <tr><td class="k">Originator</td><td>{{ $summary['originator'] }}</td></tr>
        @endif
        <tr><td class="k">Opened</td><td>{{ $summary['opened_on'] }}</td></tr>
        @if($summary['court'] || $summary['court_reference'])
            <tr><td class="k">Court</td><td>{{ $summary['court'] }}@if($summary['court_reference']) ({{ $summary['court_reference'] }})@endif</td></tr>
        @endif
        @if($summary['retention_until'])
            <tr><td class="k">Keep until</td><td>{{ $summary['retention_until'] }}</td></tr>
        @endif
    </table>
    @if($summary['description'])
        <p>{{ $summary['description'] }}</p>
    @endif

    <h2>Client and other parties</h2>
    @if(count($summary['clients']) === 0)
        <p>No client recorded.</p>
    @else
        <ul>
            @foreach($summary['clients'] as $party)
                <li>{{ $party['name'] }} — {{ $party['role'] }}</li>
            @endforeach
        </ul>
    @endif
    @if(count($summary['other_parties']) === 0)
        <p>No other parties recorded.</p>
    @else
        <ul>
            @foreach($summary['other_parties'] as $party)
                <li>{{ $party['name'] }} — {{ $party['role'] }}</li>
            @endforeach
        </ul>
    @endif

    <h2>Key dates</h2>
    <ul>
        <li>Next deadline: {{ $summary['deadline'] ?: 'None' }}@if($summary['next_step']) — {{ $summary['next_step'] }}@endif</li>
        @forelse($summary['dates'] as $date)
            <li>{{ $date['kind'] }}: {{ $date['when'] }} — {{ $date['title'] }}</li>
        @empty
            <li>No upcoming hearings or key dates.</li>
        @endforelse
    </ul>

    <h2>Open tasks and next steps</h2>
    @if(count($summary['tasks']) === 0)
        <p>No open tasks.</p>
    @else
        <ul>
            @foreach($summary['tasks'] as $task)
                <li>{{ $task['title'] }}@if($task['due']) (due {{ $task['due'] }})@endif</li>
            @endforeach
        </ul>
        @if($summary['tasks_more'] > 0)
            <p>And {{ $summary['tasks_more'] }} more on the file.</p>
        @endif
    @endif

    @if($summary['money'])
        <h2>Money</h2>
        <table class="facts">
            <tr><td class="k">Client ledger</td><td>{{ $summary['money']['client_ledger'] }}</td></tr>
            <tr><td class="k">Office ledger</td><td>{{ $summary['money']['office_ledger'] }}</td></tr>
            <tr><td class="k">Unbilled time</td><td>{{ $summary['money']['unbilled_time'] }}</td></tr>
        </table>
    @endif

    <p class="foot">One-page summary of the file. It is not a substitute for the file itself.</p>
</body>
</html>
