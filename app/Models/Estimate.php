<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Traits\HasDocuments;
use App\Traits\HasYardJob;

class Estimate extends Model
{
    use HasFactory, HasDocuments, HasYardJob;

    /** With the customer: the only time it can be approved or rejected. */
    public const WITH_CUSTOMER_STATUSES = ['sent', 'under_review'];

    /** Its approved lines can be repaired and invoiced. */
    public const REPAIRABLE_STATUSES = ['approved', 'partially_approved'];

    protected $fillable = [
        'estimate_no', 'version_no', 'revision_reason', 'parent_estimate_id', 'yard_job_id',
        'survey_id', 'container_id', 'equipment_type_id', 'container_no', 'customer_id',
        'size', 'type_code', 'estimate_date', 'valid_until', 'currency', 'exchange_rate', 'priority',
        'tax_applicable',
        'status', 'scope_of_work', 'terms', 'subtotal', 'sscl_amount', 'vat_amount',
        'tax_percentage', 'tax_amount', 'grand_total', 'send_to_email', 'send_cc_email', 'email_message', 'attach_pdf',
        'attach_photos', 'created_by', 'updated_by', 'approved_by', 'approved_date', 'rejected_reason', 'cancel_reason',
        'sent_at',
    ];

    protected $casts = [
        'estimate_date' => 'date',
        'valid_until'   => 'date',
        'subtotal'       => 'decimal:2',
        'sscl_amount'    => 'decimal:2',
        'vat_amount'     => 'decimal:2',
        'tax_percentage' => 'decimal:2',
        'tax_amount'     => 'decimal:2',
        'grand_total'    => 'decimal:2',
        'exchange_rate'  => 'decimal:6',
        'tax_applicable' => 'boolean',
        'attach_pdf'    => 'boolean',
        'attach_photos' => 'boolean',
        'approved_date' => 'datetime',
        'sent_at'       => 'datetime',
    ];

    // Relationships
    public function equipmentType()
    {
        return $this->belongsTo(EquipmentType::class);
    }

    public function survey()
    {
        return $this->belongsTo(Survey::class);
    }

    public function container()
    {
        return $this->belongsTo(Container::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function lineItems()
    {
        return $this->hasMany(EstimateLineItem::class);
    }

    /** A party key: the yard's own cost. Any other key is a customer's id. */
    public const YARD = 0;

    /**
     * Who decides lines on this estimate: each billed customer's id (the
     * estimate's customer first), then YARD when it has lines of its own. A
     * line with no customer yet counts as the estimate's customer's, as on
     * every line from before parties.
     *
     * @return list<int>
     */
    public function partyKeys(): array
    {
        $keys = $this->lineItems()->get(['estimate_id', 'bill_to_customer_id', 'is_yard_cost'])
            ->map(fn (EstimateLineItem $line) => $line->setRelation('estimate', $this)->partyKey())->unique();
        if ($keys->isEmpty()) {
            return [(int) $this->customer_id];
        }

        return $keys->sortBy(fn (int $key) => match ($key) {
            (int) $this->customer_id => [0, 0],
            self::YARD               => [2, 0],
            default                  => [1, $key],
        })->values()->all();
    }

    /** @return list<int> the billed customers */
    public function payerIds(): array
    {
        return array_values(array_filter($this->partyKeys()));
    }

    public function authorisations()
    {
        return $this->hasMany(EstimateAuthorisation::class);
    }

    /** Past its last valid day (it is valid to the end of that day). */
    public function isExpired(): bool
    {
        return (bool) $this->valid_until?->copy()->endOfDay()->isPast();
    }

    /** The lines in the order they are shown. */
    public function orderedLines()
    {
        return $this->lineItems()->orderBy('line_no')->orderBy('id');
    }

    /** Each version as it was sent, newest first. */
    public function versions()
    {
        return $this->hasMany(EstimateVersion::class)->orderByDesc('version_no');
    }

    public function approvalActions()
    {
        return $this->hasMany(EstimateApprovalAction::class);
    }

    public function parentEstimate()
    {
        return $this->belongsTo(Estimate::class, 'parent_estimate_id');
    }

    public function revisions()
    {
        return $this->hasMany(Estimate::class, 'parent_estimate_id');
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updatedBy()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function workOrders()
    {
        return $this->hasMany(WorkOrder::class);
    }

    public function repairInvoices()
    {
        return $this->hasMany(RepairInvoice::class);
    }
}
