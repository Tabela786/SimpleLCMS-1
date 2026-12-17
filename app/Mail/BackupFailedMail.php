<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Sent when a backup fails. It is not queued: a stopped queue must not
 * swallow the only notice. The message never includes backup contents or keys.
 */
class BackupFailedMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $failedAtDisplay,
        public string $reason,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            from: new Address(
                (string) (config('mail.from.address') ?: 'no-reply@simplelaw.local'),
                'SimpleLaw',
            ),
            subject: 'Backup failed — Simple Case Management',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.backup-failed',
        );
    }
}
