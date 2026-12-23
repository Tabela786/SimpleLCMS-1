<!DOCTYPE html>
<html lang="en-GB">
<head>
    <meta charset="UTF-8">
    <title>{{ $letterLabel }}</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f0f0f0; font-family: Helvetica, Arial, sans-serif; color: #222222;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f0f0f0; padding: 24px 12px;">
        <tr>
            <td align="center">
                <table width="640" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border: 1px dotted #8a8a8a;">
                    <tr>
                        <td style="padding: 18px 20px 20px;">
                            <div style="font-size: 16pt; font-weight: bold; color: #b02a30; line-height: 1.2;">
                                {{ $firm->name }}
                            </div>
                            @if($firm->sra_number)
                                <div style="font-size: 9pt; color: #555555; letter-spacing: 1px; text-transform: uppercase; margin-top: 3px;">SRA {{ $firm->sra_number }}</div>
                            @endif
                            <div style="border-top: 1px dotted #8a8a8a; margin: 12px 0;"></div>
                            <p style="margin: 0; font-size: 14px; line-height: 1.6;">Dear {{ $clientName }},</p>
                            @if(!empty($clientReference))
                                <p style="margin: 8px 0 0; font-size: 13px; line-height: 1.6; color: #555555;">Client ref: {{ $clientReference }}</p>
                            @endif
                            @if($chaser)
                                <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.6;">
                                    Please find attached a reminder about your {{ strtolower($letterLabel) }} for matter {{ $matterReference }}.
                                    Kindly sign it and return a copy to us.
                                </p>
                            @else
                                <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.6;">
                                    Please find attached your {{ strtolower($letterLabel) }} for matter {{ $matterReference }}.
                                    Please read it and return a signed copy.
                                </p>
                            @endif
                            <p style="margin: 8px 0 0; font-size: 14px; line-height: 1.6;">Yours faithfully,<br>{{ $firm->name }}</p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
