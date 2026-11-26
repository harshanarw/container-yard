<?php

namespace App\Services;

use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\MrTariffRule;
use App\Support\MeasureUnit;
use Illuminate\Support\Collection;

/**
 * Finds the M&R tariff that prices a damage: its component and repair, in
 * the unit it was measured in (App\Support\MeasureUnit).
 *
 * Order: a slab item (the detailed tariff: base slab + each additional), then
 * a simple rule (amount per unit). Within each, component + repair, then
 * component only, then repair only. A tariff is only used when its unit fits
 * the measured one: the same unit, or linear feet ↔ inches. Anything else is
 * reported as a unit mismatch and left unpriced, never guessed.
 */
class MrTariffMatcher
{
    /** The customer's active tariff, else the general one. */
    public function header(?int $customerId): ?MrTariffHeader
    {
        return MrTariffHeader::with(['rules', 'items' => fn ($q) => $q->where('is_active', true)])
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('customer_id', $customerId)->orWhereNull('customer_id'))
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhere('valid_to', '>=', now()))
            ->orderByRaw('CASE WHEN customer_id IS NOT NULL THEN 0 ELSE 1 END')
            ->first();
    }

    /**
     * @return array{item: ?MrTariffItem, rule: ?MrTariffRule, unit: ?string, qty: ?float, mismatch: ?string}
     *   `qty` is the measured quantity in the tariff's unit.
     */
    public function match(?MrTariffHeader $header, ?int $componentId, ?int $repairId, ?string $measure, float $qty): array
    {
        $none = ['item' => null, 'rule' => null, 'unit' => null, 'qty' => null, 'mismatch' => null];
        if (! $header || (! $componentId && ! $repairId)) {
            return $none;
        }

        $seen = [];
        foreach ([$this->candidates($header->items, $componentId, $repairId), $this->candidates($header->rules, $componentId, $repairId)] as $kind => $candidates) {
            foreach ($candidates as $tariff) {
                $unit = $tariff->unit_type ?: MeasureUnit::PIECES;
                $converted = MeasureUnit::convert($qty, $measure, $unit);
                if ($converted !== null) {
                    return [
                        'item'     => $tariff instanceof MrTariffItem ? $tariff : null,
                        'rule'     => $tariff instanceof MrTariffRule ? $tariff : null,
                        'unit'     => $unit,
                        'qty'      => $converted,
                        'mismatch' => null,
                    ];
                }
                $seen[] = MeasureUnit::short($unit);
            }
        }

        if ($seen) {
            $none['mismatch'] = 'Measured in ' . MeasureUnit::short($measure) . '; the tariff for this component and repair is priced per '
                . implode(' / ', array_unique($seen)) . '. Re-measure in that unit or price the line by hand.';
        }

        return $none;
    }

    /** The unit the tariff prices this component and repair in, to suggest on the survey. */
    public function suggestedUnit(?int $customerId, ?int $componentId, ?int $repairId): ?string
    {
        $header = $this->header($customerId);
        if (! $header) {
            return null;
        }
        $first = $this->candidates($header->items, $componentId, $repairId)->first()
            ?? $this->candidates($header->rules, $componentId, $repairId)->first();
        $unit = $first?->unit_type;

        return $unit === 'lift' ? MeasureUnit::PIECES : $unit;
    }

    /** Component + repair, then component only, then repair only. */
    private function candidates(Collection $tariffs, ?int $componentId, ?int $repairId): Collection
    {
        $out = collect();
        if ($componentId && $repairId) {
            $out = $out->merge($tariffs->where('component_code_id', $componentId)->where('repair_code_id', $repairId));
        }
        if ($componentId) {
            $out = $out->merge($tariffs->where('component_code_id', $componentId)->whereNull('repair_code_id'));
        }
        if ($repairId) {
            $out = $out->merge($tariffs->whereNull('component_code_id')->where('repair_code_id', $repairId));
        }

        return $out->values();
    }
}
