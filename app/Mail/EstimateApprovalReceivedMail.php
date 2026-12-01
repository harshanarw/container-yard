<?php

namespace App\Mail;

use App\Models\Estimate;
use App\Models\CompanySetting;
use App\Services\EstimateDocument;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class EstimateApprovalReceivedMail extends Mailable
{
    use Queueable, SerializesModels;

    public CompanySetting $company;

    public array $doc;

    public function __construct(
        public Estimate $estimate,
        public string $action,
        public ?string $ownerNotes = null,
        /** The customer who decided; null: the whole estimate. */
        public ?int $party = null,
    ) {
        $this->company = CompanySetting::current();
        $this->doc = app(EstimateDocument::class)->build($this->estimate, null, $this->party);
    }

    public function envelope(): Envelope
    {
        $label = match($this->action) {
            'approved'           => 'Approved',
            'rejected'           => 'Rejected',
            'partially_approved' => 'Partially Approved',
            default              => ucfirst($this->action),
        };

        return new Envelope(
            subject: "Estimate {$this->estimate->estimate_no} {$label} by the customer",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'mail.estimate-approval-received',
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
