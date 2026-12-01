<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Models\Concerns\HasCedexLocation;
use Illuminate\Database\Eloquent\Model;

class EstimateLineItem extends Model
{
    use HasFactory, HasCedexLocation;

    protected $fillable = [
        'estimate_id', 'line_no', 'damage_id', 'mr_tariff_rule_id', 'mr_tariff_item_id', 'item_chosen',
        'washing_tariff_id', 'wash_scope', 'wash_type',
        'location_code_id', 'location_cedex', 'component_code_id', 'damage_code_id',
        'repair_code_id', 'material_code_id',
        'responsibility_code_id', 'bill_to_customer_id', 'is_yard_cost',
        'component', 'repair_type', 'repeats', 'size',
        'qty', 'measure_unit', 'unit_price', 'tax_percentage', 'line_amount',
        'price_source', 'price_is_flat', 'is_default_price', 'is_default_rate', 'price_note',
        'tariff_hours', 'tariff_labor_rate', 'tariff_material',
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
        'line_no'         => 'integer',
        'is_yard_cost'    => 'boolean',
        'repeats'         => 'integer',
        'size'            => 'decimal:2',
        'item_chosen'       => 'boolean',
        'price_is_flat'     => 'boolean',
        'is_default_price'  => 'boolean',
        'is_default_rate'   => 'boolean',
        'tariff_hours'      => 'decimal:2',
        'tariff_labor_rate' => 'decimal:2',
        'tariff_material'   => 'decimal:2',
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

    /** Whose line it is to decide: Estimate::YARD, or the billed customer's id. */
    public function partyKey(): int
    {
        return $this->is_yard_cost ? Estimate::YARD
            : (int) ($this->bill_to_customer_id ?? $this->estimate?->customer_id);
    }

    /** partyKey(), in a query. */
    public function scopeForParty($query, int $party)
    {
        return $party === Estimate::YARD
            ? $query->where('is_yard_cost', true)
            : $query->where('is_yard_cost', false)->where(fn ($q) => $q
                ->where('bill_to_customer_id', $party)
                ->orWhere(fn ($own) => $own->whereNull('bill_to_customer_id')
                    ->whereHas('estimate', fn ($e) => $e->where('customer_id', $party))));
    }

    /**
     * What may be invoiced to this customer: their approved lines, never
     * another customer's nor the yard's own cost.
     */
    public function scopeBillableTo($query, int $customerId)
    {
        return $query->clearedForRepair()->forParty($customerId);
    }

    /** Not on a live invoice ($exceptInvoiceId: one being edited). */
    public function scopeNotInvoiced($query, ?int $exceptInvoiceId = null)
    {
        return $query->whereDoesntHave('repairInvoiceLines', fn ($l) => $l
            ->when($exceptInvoiceId, fn ($q) => $q->where('repair_invoice_id', '!=', $exceptInvoiceId))
            ->whereHas('invoice', fn ($i) => $i->whereNotIn('status', ['cancelled', 'void'])));
    }

    /** Not on a work order, or only on cancelled ones. */
    public function scopeAwaitingWorkOrder($query)
    {
        return $query->whereDoesntHave('workOrderLines', fn ($l) => $l
            ->whereHas('workOrder', fn ($w) => $w->where('status', '!=', 'cancelled')));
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

    /** "2 x 3 LFT = 6 LFT" (App\Support\DamageSize). */
    public function sizeLabel(): string
    {
        return \App\Support\DamageSize::label(
            $this->repeats ?? 1, $this->size, $this->qty, $this->measure_unit, $this->dim_length, $this->dim_width
        );
    }

    /**
     * What still has to be filled in before the estimate can be sent. A
     * draft can be saved without it.
     *
     * @return list<string>
     */
    public function sendProblems(): array
    {
        $missing = array_keys(array_filter([
            'location'  => ! $this->location_code_id && ! $this->location_cedex,
            'component' => ! $this->component_code_id,
            'damage'    => ! $this->damage_code_id,
            'repair'    => ! $this->repair_code_id,
        ]));

        return array_values(array_filter([
            $missing ? 'add the ' . implode(', ', $missing) : null,
            match (true) {
                ! $this->responsibility_code_id => 'choose the responsible party',
                ! $this->is_yard_cost && ! $this->bill_to_customer_id => 'choose the customer to bill for ' . $this->responsibilityCode?->code,
                default => null,
            },
            $this->repair_category_id ? null : 'choose the work category',
            match (true) {
                $this->price_source === 'none' => 'set a price',
                (float) $this->line_amount <= 0 && blank($this->override_reason) => 'set a price, or give the reason for charging nothing',
                $this->is_override && blank($this->override_reason) => 'give the reason for changing the price',
                default => null,
            },
        ]));
    }

    /** What snapshot() reads, to load once for all the lines. */
    public const SNAPSHOT_RELATIONS = [
        'locationCode', 'componentCode', 'damageCode', 'repairCode', 'tariffItem',
        'taxCode', 'chargeCode', 'repairCategory', 'overrideBy', 'damage',
        'responsibilityCode', 'billTo',
    ];

    /** The line as shown on the estimate and kept in each version sent. */
    public function snapshot(): array
    {
        $code = fn ($c) => $c ? ['code' => $c->code, 'name' => $c->name] : null;
        $item = $this->tariffItem;

        return [
            'location'       => $this->cedexLocation(),
            // A face alone does not say the whole face is damaged.
            'location_label' => $this->location_cedex ? $this->cedexLocationLabel()
                : (\App\Support\CedexLocation::FACES[$this->locationCode?->code] ?? null),
            'component_code' => $code($this->componentCode),
            'damage_code'    => $code($this->damageCode),
            'repair_code'    => $code($this->repairCode),
            'responsibility' => $code($this->responsibilityCode),
            'bill_to'        => $this->billTo?->name,
            // The surveyor's words, as they were then: the survey can still be edited.
            'damage_note'    => $this->damage?->description,
            'size_label'     => $this->sizeLabel(),
            'tax_code'       => $this->taxCode?->code,
            'charge_code'    => $this->chargeCode?->code,
            'category'       => $this->repairCategory?->name,
            'tariff_item'    => $item ? trim("{$item->tariff_code} {$item->description}") : null,
            'override_by_name' => $this->overrideBy?->name,
        ] + $this->only([
            'id', 'line_no', 'damage_id', 'bill_to_customer_id', 'is_yard_cost', 'cedex_code', 'component', 'repair_type',
            'repeats', 'size', 'qty', 'measure_unit', 'dim_length', 'dim_width', 'unit_price',
            'std_labor_hours', 'labor_rate', 'labor_amount', 'material_amount', 'ancillary_amount', 'line_amount',
            'tax1_rate', 'tax2_rate', 'tax1_amount', 'tax2_amount', 'gross_amount',
            'wash_scope', 'wash_type', 'washing_tariff_id', 'mr_tariff_item_id', 'item_chosen',
            'price_source', 'price_is_flat', 'price_note', 'is_default_price', 'is_default_rate',
            'tariff_hours', 'tariff_labor_rate', 'tariff_material', 'is_override', 'override_reason',
        ]);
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

    public function responsibilityCode()
    {
        return $this->belongsTo(MrCode::class, 'responsibility_code_id');
    }

    public function billTo()
    {
        return $this->belongsTo(Customer::class, 'bill_to_customer_id');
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

    /** Every one, also on cancelled work orders (scopeAwaitingWorkOrder). */
    public function workOrderLines()
    {
        return $this->hasMany(WorkOrderLine::class, 'estimate_line_item_id');
    }

    public function repairInvoiceLines()
    {
        return $this->hasMany(RepairInvoiceLine::class, 'estimate_line_item_id');
    }
}
