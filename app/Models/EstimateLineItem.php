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
