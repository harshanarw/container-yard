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
use Illuminate\Queue\SerializesModels;

class EstimateReminderMail extends Mailable
{
    use Queueable, SerializesModels;

    public CompanySetting $company;

    /** Customer-safe (EstimateDocument). */
    public array $doc;

    public function __construct(
        public Estimate $estimate,
        public PortalToken $portalToken,
    ) {
        $this->company = CompanySetting::current();
        $this->doc = app(EstimateDocument::class)->build($this->estimate, null,
            (int) ($this->portalToken->customer_id ?? $this->estimate->customer_id));
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Reminder: Repair Estimate {$this->doc['estimate_no']} - {$this->doc['container_no']}",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.estimate-reminder',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
