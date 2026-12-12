<?php

namespace App\Modules\Accounting\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The e-mail that carries a customer's statement of open bills (the collection letter). Sent at once, not queued: the person asked for it and is told if it fails. */
class CollectionLetterMail extends Mailable
{
    public function __construct(
        public readonly string $subjectLine,
        public readonly string $customerName,
        public readonly string $companyName,
        public readonly ?string $note,
        public readonly string $outstanding,
        public readonly string $overdue,
        public readonly string $senderName,
        public readonly string $senderEmail,
        private readonly string $pdf,
        private readonly string $filename,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->subjectLine, replyTo: [new Address($this->senderEmail, $this->senderName)]);
    }

    public function content(): Content
    {
        return new Content(view: 'accounts.mail.collection-letter');
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [Attachment::fromData(fn () => $this->pdf, $this->filename)->withMime('application/pdf')];
    }
}
