<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * An estimate exactly as it was sent (docs/estimate-iicl-plan.md, section 14).
 * `content` is never changed; only the outcome is filled in later. Written
 * only by App\Services\EstimateLifecycleService.
 */
class EstimateVersion extends Model
{
    public const OUTCOMES = [
        'approved'           => ['Approved', 'success'],
        'partially_approved' => ['Partially approved', 'warning'],
        'returned'           => ['Returned for changes', 'dark'],
        'rejected'           => ['Rejected', 'danger'],
        'replaced'           => ['Replaced before a decision', 'secondary'],
        'cancelled'          => ['Cancelled', 'secondary'],
    ];

    protected $fillable = [
        'estimate_id', 'version_no', 'content', 'currency', 'grand_total',
        'reason', 'sent_at', 'sent_by', 'sent_to', 'outcome', 'decided_at',
    ];

    protected $casts = [
        'content'     => 'array',
        'grand_total' => 'decimal:2',
        'sent_at'     => 'datetime',
        'decided_at'  => 'datetime',
    ];

    public function estimate()
    {
        return $this->belongsTo(Estimate::class);
    }

    public function sentBy()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return array{0: string, 1: string} label and colour */
    public function outcomeBadge(): array
    {
        return self::OUTCOMES[$this->outcome] ?? ['With the customer', 'info'];
    }
}
