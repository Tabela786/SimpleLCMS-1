<?php

namespace App\Mail;

use App\Models\Firm;
use App\Support\Letters\LetterCatalogue;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class MatterLetterMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public Firm $firm,
        public string $letterLabel,
        public string $matterReference,
        public string $clientName,
        public string $clientReference = '',
        public string $attachmentPath,
        public string $attachmentName,
        public bool $chaser = false,
    ) {}

    public function envelope(): Envelope
    {
        $replyTo = filled($this->firm->email)
            ? [new Address($this->firm->email, $this->firm->name)]
            : [];

        $subject = $this->chaser
            ? 'Reminder: '.$this->letterLabel.' - '.$this->matterReference
            : $this->letterLabel.' - '.$this->matterReference;

        return new Envelope(
            from: new Address(LetterCatalogue::fromAddress($this->firm), $this->firm->name),
            replyTo: $replyTo,
            subject: $subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.matter-letter',
            with: [
                'firm' => $this->firm,
                'letterLabel' => $this->letterLabel,
                'matterReference' => $this->matterReference,
                'clientName' => $this->clientName,
                'clientReference' => $this->clientReference,
                'chaser' => $this->chaser,
            ],
        );
    }

    /**
     * @return array<int, Attachment>
     */
    public function attachments(): array
    {
        return [
            Attachment::fromPath($this->attachmentPath)
                ->as($this->attachmentName)
                ->withMime('application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
        ];
    }
}
