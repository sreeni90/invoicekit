<?php

namespace App\Mail;

use App\Models\Document;
use App\Support\Billing\DocumentPdf;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** A frozen estimate or invoice, with its PDF attached. Rebuilt from the document each time it is sent. */
class DocumentMail extends Mailable
{
    public function __construct(public Document $document) {}

    public function envelope(): Envelope
    {
        $business = $this->document->party_snapshot['business'] ?? [];

        return new Envelope(
            subject: $this->document->title().' from '.($business['name'] ?? config('app.name')),
            replyTo: ! empty($business['email']) ? [$business['email']] : [],
        );
    }

    public function content(): Content
    {
        return new Content(text: 'mail.document-text', with: [
            'document' => $this->document,
            'business' => $this->document->party_snapshot['business'] ?? [],
            'customer' => $this->document->party_snapshot['customer'] ?? [],
        ]);
    }

    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => DocumentPdf::render($this->document), DocumentPdf::filename($this->document))->withMime('application/pdf'),
        ];
    }
}
