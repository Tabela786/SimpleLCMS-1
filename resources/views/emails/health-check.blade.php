<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="utf-8">
    <title>Compliance update</title>
</head>
<body style="margin:0;padding:0;background:#f4f4f5;font-family:Helvetica,Arial,sans-serif;color:#1f2933;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background:#f4f4f5;padding:24px 12px;">
        <tr>
            <td align="center">
                <table width="640" cellpadding="0" cellspacing="0" style="background:#ffffff;border:1px solid #e5e7eb;">
                    <tr>
                        <td style="padding:24px 28px 8px;">
                            <p style="margin:0;font-size:12px;letter-spacing:0.08em;text-transform:uppercase;color:#00856E;">{{ $firm->name }}</p>
                            <h1 style="margin:8px 0 0;font-size:22px;line-height:1.3;">
                                @if($kind === 'serious')
                                    Serious compliance alert
                                @elseif($kind === 'monthly')
                                    Monthly compliance report
                                @else
                                    Weekly compliance summary
                                @endif
                            </h1>
                            <p style="margin:8px 0 0;font-size:14px;color:#52606d;">{{ $sentOn }} · For {{ $recipientName }}</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding:8px 28px 24px;font-size:14px;line-height:1.5;">
                            @if($kind === 'monthly' && $report)
                                <p>This is the monthly report for {{ $report['period_label'] }}. It is also saved in the system under Compliance, Monthly report.</p>
                                <table width="100%" cellpadding="8" cellspacing="0" style="border-collapse:collapse;margin:12px 0 18px;">
                                    <tr style="background:#f8fafc;text-align:left;">
                                        <th style="border-bottom:1px solid #e5e7eb;font-size:12px;">Area</th>
                                        <th style="border-bottom:1px solid #e5e7eb;font-size:12px;">Score</th>
                                        <th style="border-bottom:1px solid #e5e7eb;font-size:12px;">Since last month</th>
                                    </tr>
                                    @foreach($report['scores'] as $score)
                                        <tr>
                                            <td style="border-bottom:1px solid #e5e7eb;">{{ $score['label'] }}</td>
                                            <td style="border-bottom:1px solid #e5e7eb;">{{ $score['score'] }} out of 100</td>
                                            <td style="border-bottom:1px solid #e5e7eb;">
                                                @if($score['direction'] === 'better') Better @elseif($score['direction'] === 'worse') Worse @elseif($score['direction'] === 'unchanged') No change @else First report @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </table>
                                <p style="font-weight:bold;margin-bottom:6px;">Top things to put right</p>
                                @forelse($report['top_fixes'] as $fix)
                                    <p style="margin:0 0 10px;">
                                        <strong>{{ $fix['title'] }}</strong>
                                        @if(!empty($fix['matter_number'])) ({{ $fix['matter_number'] }}) @endif
                                        <br>{{ $fix['suggested_fix'] }}
                                    </p>
                                @empty
                                    <p>Nothing needs attention. The scores above are the whole report.</p>
                                @endforelse
                            @endif

                            @if($kind !== 'monthly')
                                @if(count($rows) === 0)
                                    <p>Nothing needs attention this week.</p>
                                @else
                                    <p>{{ $kind === 'serious' ? 'These need attention straight away.' : 'This is what still needs attention.' }}</p>
                                    @foreach($rows as $row)
                                        <div style="margin:0 0 16px;padding:12px 14px;border:1px solid #e5e7eb;border-left:4px solid {{ $row['severity'] === 'serious' ? '#b42318' : '#b45309' }};">
                                            <p style="margin:0;font-size:12px;color:#52606d;">{{ $row['area_label'] }} · {{ $row['severity'] === 'serious' ? 'Serious' : 'Needs attention' }}@if($row['status'] === 'reviewed') · Reviewed @endif</p>
                                            <p style="margin:4px 0 0;font-weight:bold;">{{ $row['title'] }}</p>
                                            @if($row['matter'])
                                                <p style="margin:4px 0 0;">{{ $row['matter']['number'] }} — {{ $row['matter']['name'] }}</p>
                                            @endif
                                            <p style="margin:6px 0 0;">{{ $row['reason'] }}</p>
                                            @if($row['amount_label'])
                                                <p style="margin:6px 0 0;">Amount: {{ $row['amount_label'] }}</p>
                                            @endif
                                            <p style="margin:6px 0 0;"><strong>Suggested fix.</strong> {{ $row['suggested_fix'] }}</p>
                                            <p style="margin:6px 0 0;font-size:12px;color:#52606d;">Flagged on {{ $row['detected_on'] }}</p>
                                        </div>
                                    @endforeach
                                @endif
                            @endif

                            <p style="margin-top:18px;font-size:12px;color:#52606d;">This email is only for staff of {{ $firm->name }}. It is not sent to clients or anyone outside the firm. Open Compliance in the system to mark an item as reviewed.</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
