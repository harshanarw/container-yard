<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasCedexLocation;
use Illuminate\Database\Eloquent\Model;

class EstimateLineItem extends Model
{
    use HasFactory, HasCedexLocation;

    protected $fillable = [
        'estimate_id', 'damage_id', 'mr_tariff_rule_id', 'mr_tariff_item_id',
        'washing_tariff_id', 'wash_scope',
        'location_code_id', 'location_cedex', 'component_code_id', 'damage_code_id',
        'repair_code_id', 'material_code_id',
        'component', 'repair_type',
        'qty', 'measure_unit', 'unit_price', 'tax_percentage', 'line_amount',
        'std_labor_hours', 'labor_rate', 'labor_amount',
        'material_qty', 'material_rate', 'material_amount',
        'ancillary_amount',
        'approval_status', 'is_override', 'override_reason', 'override_by', 'override_at',
        'cedex_code', 'repair_category_id',
        'charge_code_id', 'tax_code_id',
        'tax1_rate', 'tax2_rate', 'tax1_amount', 'tax2_amount', 'gross_amount',
        'dim_length', 'dim_width', 'dim_uom',
    ];

    protected $casts = [
        'qty'             => 'decimal:2',
        'unit_price'      => 'decimal:4',
        'tax_percentage'  => 'decimal:2',
        'line_amount'     => 'decimal:2',
        'std_labor_hours' => 'decimal:2',
        'labor_rate'      => 'decimal:2',
        'labor_amount'    => 'decimal:2',
        'material_qty'    => 'decimal:3',
        'material_rate'   => 'decimal:2',
        'material_amount' => 'decimal:2',
        'ancillary_amount' => 'decimal:2',
        'tax1_rate'        => 'decimal:4',
        'tax2_rate'        => 'decimal:4',
        'tax1_amount'      => 'decimal:2',
        'tax2_amount'      => 'decimal:2',
        'gross_amount'     => 'decimal:2',
        'is_override'  => 'boolean',
        'override_at'  => 'datetime',
        'dim_length'   => 'decimal:3',
        'dim_width'    => 'decimal:3',
    ];

    /**
     * Lines the customer agreed to: the only ones a work order or an invoice
     * may take. A line still `pending` on an approved estimate counts: that
     * is an estimate approved before each line recorded its own decision.
     */
    public function scopeClearedForRepair($query)
    {
        return $query->where(fn ($q) => $q
            ->where(fn ($a) => $a->where('approval_status', 'approved')
                ->whereHas('estimate', fn ($e) => $e->whereIn('status', Estimate::REPAIRABLE_STATUSES)))
            ->orWhere(fn ($p) => $p->where('approval_status', 'pending')
                ->whereHas('estimate', fn ($e) => $e->where('status', 'approved'))));
    }

    /** The amount the customer approved, before tax: what is invoiced. */
    public function billableAmount(): float
    {
        $amount = (float) $this->line_amount;
        if ($amount == 0.0) {
            // Lines saved before line_amount was kept.
            $amount = (float) $this->labor_amount + (float) $this->material_amount + (float) $this->ancillary_amount;
        }
        if ($amount == 0.0) {
            $amount = (float) $this->unit_price * (float) ($this->qty ?? 1);
        }

        return round($amount, 2);
    }

    /** @return list<int> those of $damageIds already approved on an estimate */
    public static function approvedDamageIds(array $damageIds, ?int $exceptEstimateId = null): array
    {
        return $damageIds === [] ? [] : self::clearedForRepair()
            ->whereIn('damage_id', $damageIds)
            ->when($exceptEstimateId, fn ($q) => $q->where('estimate_id', '!=', $exceptEstimateId))
            ->pluck('damage_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** @return list<string> the survey's wash scopes already approved on an estimate */
    public static function approvedWashScopes(int $surveyId, ?int $exceptEstimateId = null): array
    {
        return self::clearedForRepair()
            ->whereNotNull('wash_scope')
            ->whereHas('estimate', fn ($e) => $e->where('survey_id', $surveyId))
            ->when($exceptEstimateId, fn ($q) => $q->where('estimate_id', '!=', $exceptEstimateId))
            ->pluck('wash_scope')->unique()->values()->all();
    }

    public function estimate()
    {
        return $this->belongsTo(Estimate::class);
    }

    public function damage()
    {
        return $this->belongsTo(Damage::class);
    }

    public function tariffRule()
    {
        return $this->belongsTo(MrTariffRule::class, 'mr_tariff_rule_id');
    }

    public function tariffItem()
    {
        return $this->belongsTo(MrTariffItem::class, 'mr_tariff_item_id');
    }

    public function washingTariff()
    {
        return $this->belongsTo(WashingTariff::class, 'washing_tariff_id');
    }

    public function locationCode()
    {
        return $this->belongsTo(MrCode::class, 'location_code_id');
    }

    public function componentCode()
    {
        return $this->belongsTo(MrCode::class, 'component_code_id');
    }

    public function damageCode()
    {
        return $this->belongsTo(MrCode::class, 'damage_code_id');
    }

    public function repairCode()
    {
        return $this->belongsTo(MrCode::class, 'repair_code_id');
    }

    public function materialCode()
    {
        return $this->belongsTo(MrCode::class, 'material_code_id');
    }

    public function overrideBy()
    {
        return $this->belongsTo(User::class, 'override_by');
    }

    public function repairCategory()
    {
        return $this->belongsTo(RepairCategory::class);
    }

    public function chargeCode()
    {
        return $this->belongsTo(ChargeCode::class);
    }

    public function taxCode()
    {
        return $this->belongsTo(TaxCode::class);
    }

    public function workOrderLine()
    {
        return $this->hasOne(WorkOrderLine::class, 'estimate_line_item_id');
    }
}
