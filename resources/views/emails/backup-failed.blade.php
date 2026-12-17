<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Backup failed</title>
</head>
<body style="margin: 0; padding: 0; background-color: #f5f5f5; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, 'Helvetica Neue', Arial, sans-serif;">
    <table width="100%" cellpadding="0" cellspacing="0" style="background-color: #f5f5f5; padding: 20px 0;">
        <tr>
            <td align="center">
                <table width="600" cellpadding="0" cellspacing="0" style="background-color: #ffffff; border-radius: 8px; overflow: hidden;">
                    <tr>
                        <td style="background: #003837; padding: 24px 32px;">
                            <h1 style="margin: 0; color: #ffffff; font-size: 20px; font-weight: 700;">Simple Case Management</h1>
                            <p style="margin: 4px 0 0; color: rgba(255,255,255,0.75); font-size: 13px;">Backup failed</p>
                        </td>
                    </tr>
                    <tr>
                        <td style="padding: 28px 32px;">
                            <p style="margin: 0 0 16px; font-size: 15px; color: #333;">A backup did not complete.</p>
                            <p style="margin: 0 0 8px; font-size: 14px; color: #555;">When: {{ $failedAtDisplay }}</p>
                            <p style="margin: 0 0 16px; font-size: 14px; color: #555; line-height: 1.5;">What happened: {{ $reason }}</p>
                            <p style="margin: 0; font-size: 14px; color: #555; line-height: 1.5;">
                                No unencrypted backup was saved. Please sign in as the super admin and open Backups, or ask whoever looks after the server to check the backup key and that the nightly task is running.
                            </p>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
