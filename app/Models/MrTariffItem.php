<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MrTariffItem extends Model
{
    const OPERATION_TYPES = [
        'straight', 'insert', 'section', 'replace',
        'weld', 'remove', 'paint', 'resecure', 'free',
    ];

    /** `lift` (a crane lift, counted like pieces) is kept for old items only: the yard's "LIFT" means linear feet. */
    const UNIT_TYPES = ['nos', 'lft', 'inches', 'sqft'];

    protected $fillable = [
        'mr_tariff_header_id',
        'tariff_code',
        'operation_type',
        'description',
        'component_code_id',
        'repair_code_id',
        'damage_code_id',
        'box_types',
        'box_size',
        'location_faces',
        'location_rows',
        'unit_type',
        'flat_price',
        'planned_hours',
        'is_default_price',
        'notes',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active'  => 'boolean',
        'sort_order' => 'integer',
        'flat_price' => 'decimal:2',
        'planned_hours' => 'decimal:2',
        'is_default_price' => 'boolean',
    ];

    /** "L, r" -> ['L', 'R']; blank -> [] (any). @return list<string> */
    public static function codeList(?string $codes): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', strtoupper((string) $codes))), 'strlen')));
    }

    /** Only an item with both codes prices survey damages; the rest are picked by hand. */
    public function isMatched(): bool
    {
        return $this->component_code_id !== null && $this->repair_code_id !== null;
    }

    /** What narrows it, in short: "40' · OT · face L/R · row H". */
    public function narrowingLabel(): string
    {
        return implode(' · ', array_filter([
            $this->damageCode ? 'damage ' . $this->damageCode->code : null,
            $this->box_size ? $this->box_size . "'" : null,
            $this->box_types ? implode('/', self::codeList($this->box_types)) : null,
            $this->location_faces ? 'face ' . implode('/', self::codeList($this->location_faces)) : null,
            $this->location_rows ? 'row ' . implode('/', self::codeList($this->location_rows)) : null,
        ]));
    }

    /** The prices in one line: "0.5 = 1 h + 2.00 · each extra 1 = 0.5 h + 1.00". */
    public function priceLabel(): string
    {
        $n = fn ($v) => (string) (float) $v;
        if ($this->flat_price !== null) {
            return 'Flat ' . number_format((float) $this->flat_price, 2) . ' per repair'
                . ($this->planned_hours !== null ? " ({$n($this->planned_hours)} h planned)" : '');
        }

        return $this->slabs->sortBy(fn ($s) => [(int) $s->is_additional, (float) $s->qty_from])
            ->map(fn ($s) => ($s->is_additional ? 'each extra ' : '') . $n($s->qty_from) . ' = '
                . $n($s->labor_hours) . ' h + ' . number_format((float) $s->material_cost, 2))
            ->implode(' · ');
    }

    public function damageCode()
    {
        return $this->belongsTo(MrCode::class, 'damage_code_id');
    }

    public function tariffHeader()
    {
        return $this->belongsTo(MrTariffHeader::class, 'mr_tariff_header_id');
    }

    public function componentCode()
    {
        return $this->belongsTo(MrCode::class, 'component_code_id');
    }

    public function repairCode()
    {
        return $this->belongsTo(MrCode::class, 'repair_code_id');
    }

    public function slabs()
    {
        return $this->hasMany(MrTariffSlab::class, 'mr_tariff_item_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
