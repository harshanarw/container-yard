<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A billed customer's work authorisation for one version of an estimate:
 * their reference, what their approved lines come to with tax, who and when
 * (IICL TB 002's AUTH fields). Written by EstimateApprovalService; the
 * amount always follows the approved lines.
 */
class EstimateAuthorisation extends Model
{
    protected $fillable = [
        'estimate_id', 'version_no', 'customer_id', 'number', 'amount', 'currency',
        'authorised_on', 'authorised_by', 'recorded_by',
    ];

    protected $casts = [
        'amount'        => 'decimal:2',
        'authorised_on' => 'date',
    ];

    public function estimate()
    {
        return $this->belongsTo(Estimate::class);
    }

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }
}
