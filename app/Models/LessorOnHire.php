<?php

namespace App\Models;

use App\Traits\HasHireRateTiers;
use Illuminate\Database\Eloquent\Model;

/**
 * **Lease-in: the yard is the LESSEE. The yard pays. This is AP.**
 *
 * The yard takes a container on hire from a shipping line or leasing company
 * (`lessor_id`) for a period. Each record has its own `YardJob`, so the
 * on-hire→off-hire window carries its own P&L: the lessor's fee is the cost,
 * and anything earned from using the box is the revenue.
 * {@see \App\Services\JobPnlService} already accrues `per_diem_rate` daily as
 * WIP cost until the supplier invoice lands.
 *
 * **Do not confuse this with {@see ContainerHire}, which is the opposite
 * direction.** Both are called "hire" and both have an `on_hire_date`:
 *
 *   - `LessorOnHire`  — the yard takes a box FROM a shipping line. Yard as
 *                       lessee. The yard **pays**. AP.  ← this class
 *   - `ContainerHire` — the yard gives a box TO a customer. Yard as lessor.
 *                       The yard **is paid**. AR.
 *
 * Both can be live on the same container at once, and that is the normal case:
 * the yard leases a box in here and sub-hires it onward there. The margin is
 * that class's revenue minus this one's cost.
 *
 * Note: `onHire()` currently *creates* a gate-in movement, so it models a box
 * arriving on hire — not one already on the ground being taken on hire, which
 * is the commoner case. See docs/container-hire-rental-plan.md, phase 2.
 */
class LessorOnHire extends Model
{
    use HasHireRateTiers;

    protected $fillable = [
        'yard_job_id',
        'container_id',
        'lessor_id',
        'gate_movement_id',
        // Which shape this lease is: a box arriving on hire, or one already on
        // the ground taken on hire. See LessorOnHireService.
        'on_hire_mode',
        'on_hire_date',
        'expected_off_hire_date',
        'off_hire_date',
        // The storage this lease suspended and the row that resumed it. Null on
        // an `arrival` lease, which suspends none.
        'original_yard_storage_id',
        'resumed_yard_storage_id',
        'original_gate_in_date',
        'hire_reference',
        // Superseded by the rate tiers for billing; kept because
        // JobPnlService still accrues WIP cost from it.
        'per_diem_rate',
        'status',
        // Tiered-rate agreement terms. See HasHireRateTiers.
        'partial_tier_rule',
        'hire_currency',
        'notes',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'on_hire_date'           => 'date',
        'expected_off_hire_date' => 'date',
        'off_hire_date'          => 'date',
        'original_gate_in_date'  => 'date',
        'per_diem_rate' => 'decimal:2',
    ];

    /** True when this lease took a container that was already in the yard. */
    public function isInYardLease(): bool
    {
        return $this->on_hire_mode === 'in_yard';
    }

    /**
     * True when the lease has no agreed end.
     *
     * Common enough to be the normal case: a lease is often opened without an
     * end date, which is exactly why the rate tiers are measured in elapsed
     * duration rather than against the calendar.
     */
    public function isOpenEnded(): bool
    {
        return $this->expected_off_hire_date === null && $this->off_hire_date === null;
    }

    /**
     * The lettings made during this lease.
     *
     * Many, over one lease: the yard takes a box on hire and puts it out to a
     * succession of customers, each letting its own sub-job opening and closing
     * inside the lease's life.
     */
    public function reLets()
    {
        return $this->hasMany(ContainerHire::class, 'lessor_on_hire_id');
    }

    /** The letting currently running, if the box is out with someone. */
    public function activeReLet()
    {
        return $this->hasOne(ContainerHire::class, 'lessor_on_hire_id')
            ->where('status', 'active');
    }

    public function yardJob()
    {
        return $this->belongsTo(YardJob::class);
    }

    public function container()
    {
        return $this->belongsTo(Container::class);
    }

    public function lessor()
    {
        return $this->belongsTo(Customer::class, 'lessor_id');
    }

    public function gateMovement()
    {
        return $this->belongsTo(GateMovement::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * Chargeable days on hire as of a date, inclusive of the on-hire day (each
     * calendar day the box is out is a per-diem day). An active hire accrues up
     * to $asOf (today); a completed hire stops at its off-hire date. Cancelled
     * hires and reversed ranges accrue nothing.
     */
    public function accruedDays(?\Carbon\Carbon $asOf = null): int
    {
        return $this->hireDays($asOf);
    }

    /**
     * The lessor's cost run up and not yet invoiced, from the hire terms (the
     * tiers Finance → Hire Billing prices with), less what the lessor has
     * already billed, in the hire currency and in the base currency.
     *
     * A lease from before hire terms existed has only `per_diem_rate`, a single
     * daily rate in the base currency. It is read as one open-ended daily tier
     * until `leases:per-diem-to-tiers --fix` converts it, so the P&L does not
     * drop to nothing in between.
     */
    public function costAccrual(?\Carbon\Carbon $asOf = null): array
    {
        $billed = \App\Services\Billing\HirePriorBilling::for([$this->id])->amountBilled($this->id);

        if ($this->rateTiers->isEmpty() && (float) $this->per_diem_rate > 0) {
            $days    = $this->hireDays($asOf);
            $total   = round($days * (float) $this->per_diem_rate, 2);
            $accrued = max(0.0, round($total - $billed, 2));
            $base    = CompanySetting::baseCurrency();

            return [
                'has_terms' => false, 'days' => $days, 'currency' => $base, 'base' => $base,
                'total' => $total, 'billed' => round($billed, 2), 'accrued' => $accrued,
                'rate' => 1.0, 'rate_found' => true, 'accrued_base' => $accrued,
                'describe' => "{$days} day" . ($days === 1 ? '' : 's') . ' @ ' . number_format((float) $this->per_diem_rate, 2) . ' (per-diem)',
                'warnings' => ['Priced from the old per-diem rate. Enter hire terms to replace it.'],
            ];
        }

        return $this->termsAccrual($asOf, $billed);
    }

    /** Accrued (un-invoiced) lessor cost as of a date, in the base currency. */
    public function accruedCost(?\Carbon\Carbon $asOf = null): float
    {
        return $this->costAccrual($asOf)['accrued_base'];
    }
}
