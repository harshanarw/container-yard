<?php

namespace App\Mail;

use App\Models\Estimate;
use App\Models\PortalToken;
use App\Models\CompanySetting;
use App\Services\EstimateDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Queue\SerializesModels;

class EstimateIssuedMail extends Mailable
{
    use Queueable, SerializesModels;

    public CompanySetting $company;
    public int $photoCount = 0;

    /** Customer-safe (EstimateDocument). */
    public array $doc;

    public bool $pdfAttached;

    public function __construct(
        public Estimate $estimate,
        public PortalToken $portalToken,
        public ?string $customMessage = null,
    ) {
        $this->company = CompanySetting::current();
        $this->doc = app(EstimateDocument::class)->build($this->estimate, null,
            (int) ($this->portalToken->customer_id ?? $this->estimate->customer_id));
        $this->pdfAttached = (bool) $this->estimate->attach_pdf;
        $this->photoCount = EstimateDocument::photoCount($this->estimate);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Repair Estimate {$this->doc['estimate_no']}"
                . ($this->doc['version_no'] > 1 ? " version {$this->doc['version_no']}" : '')
                . " - {$this->doc['container_no']}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.estimate-issued',
        );
    }

    public function attachments(): array
    {
        if (! $this->pdfAttached) {
            return [];
        }
        $documents = app(EstimateDocument::class);

        return [Attachment::fromData(fn () => $documents->pdf($this->doc)->output(), $documents->filename($this->doc))
            ->withMime('application/pdf')];
    }
}
