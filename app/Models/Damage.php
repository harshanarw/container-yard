<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasCedexLocation;
use Illuminate\Database\Eloquent\Model;

class Damage extends Model
{
    use HasFactory, HasCedexLocation;

    protected $fillable = [
        'survey_id',
        'location_code_id', 'location_cedex', 'component_code_id', 'damage_code_id',
        'repair_code_id', 'material_code_id', 'responsibility_code_id',
        'location', 'damage_type', 'severity',
        'dimensions', 'dim_length', 'dim_width', 'dim_depth', 'dim_area', 'dim_uom',
        'repeats', 'size', 'quantity', 'measure_unit', 'cedex_code', 'description',
        'repair_cost', 'repaired',
    ];

    protected $casts = [
        'repaired'    => 'boolean',
        'repair_cost' => 'decimal:2',
        'dim_length'  => 'decimal:2',
        'dim_width'   => 'decimal:2',
        'dim_depth'   => 'decimal:2',
        'dim_area'    => 'decimal:4',
        'quantity'    => 'decimal:2',
        'repeats'     => 'integer',
        'size'        => 'decimal:2',
    ];

    /** How many, how big and the total: "2 × 3 LFT = 6 LFT" (App\Support\DamageSize). */
    public function sizeLabel(): string
    {
        return \App\Support\DamageSize::label(
            $this->repeats ?? 1, $this->size, $this->quantity, $this->measure_unit, $this->dim_length, $this->dim_width
        );
    }

    public function survey()
    {
        return $this->belongsTo(Survey::class);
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

    public function responsibilityCode()
    {
        return $this->belongsTo(MrCode::class, 'responsibility_code_id');
    }

    public function estimateLineItem()
    {
        return $this->hasOne(EstimateLineItem::class, 'damage_id');
    }

    /**
     * Generate CEDEX-compatible code string from the selected codes.
     *
     * The location is the four-character ISO 9897 code (location_cedex,
     * e.g. RB23); a damage recorded with only its face is written as the
     * whole face, D -> DXXX (HasCedexLocation).
     */
    public function buildCedexCode(): string
    {
        return implode('/', array_filter([
            $this->cedexLocation(),
            optional($this->componentCode)->code,
            optional($this->damageCode)->code,
            optional($this->repairCode)->code,
        ]));
    }
}
