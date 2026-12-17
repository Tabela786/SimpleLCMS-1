<?php

namespace App\Mail;

use App\Models\Firm;
use App\Models\User;
use App\Support\HealthReportPdf;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;

class HealthCheckMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<array<string, mixed>>  $rows
     * @param  array<string, mixed>|null  $report
     */
    public function __construct(
        public Firm $firm,
        public User $recipient,
        public string $kind,
        public array $rows,
        public ?array $report = null,
    ) {}

    public function envelope(): Envelope
    {
        $date = Carbon::now('Europe/London')->format('d.m.Y');
        $subject = match ($this->kind) {
            'serious' => 'Serious compliance alert — '.$date,
            'monthly' => 'Monthly compliance report — '.$date,
            default => 'Weekly compliance summary — '.$date,
        };

        return new Envelope(
            from: new Address((string) config('mail.from.address'), $this->firm->name),
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.health-check',
            with: [
                'firm' => $this->firm,
                'recipientName' => $this->recipient->full_name,
                'kind' => $this->kind,
                'rows' => $this->rows,
                'report' => $this->report,
                'sentOn' => Carbon::now('Europe/London')->format('d.m.Y'),
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        if ($this->kind !== 'monthly' || $this->report === null) {
            return [];
        }

        $file = 'compliance-report-'.($this->report['period_start'] ?? 'month').'.pdf';

        return [
            Attachment::fromData(
                fn () => HealthReportPdf::output($this->firm, $this->report),
                $file,
            )->withMime('application/pdf'),
        ];
    }
}
