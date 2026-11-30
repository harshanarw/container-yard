<?php

namespace App\Services;

use App\Models\MrTariffItem;
use App\Support\MeasureUnit;

/**
 * Prices one M&R tariff item (docs/estimate-iicl-plan.md, section 12). The
 * only place tariff hours, material and amounts are worked out.
 *
 *   pieces                  priced together, by their count
 *   feet, inches, sq ft     the size of one damage is priced, times how many
 *
 * A size (or count) that is listed has its listed price. Otherwise:
 *   below the first        the first price
 *   between two            the lower one plus "each additional", but never
 *                          more than the next one; the next one when the item
 *                          has no additional
 *   above the last         the last one plus "each additional"; not priced
 *                          when the item has no additional
 * Pieces without an additional are priced only for a listed count.
 * Part of an additional block counts as a whole one
 * (mr_tariff_headers.charge_full_block), or in proportion when that is off.
 *
 * Nothing is guessed: what cannot be priced comes back as `rate_missing` with
 * a reason and no amounts. 0 hours is a valid price (material only), but
 * hours without a labour rate are not.
 */
class TariffRateCalculator
{
    private const EPSILON = 0.00001;

    /**
     * @param  int     $repeats     how many damages (pieces: the count)
     * @param  ?float  $size        size of one, in the item's unit; null for pieces
     * @param  ?float  $labourRate  per hour; null = not set
     * @return array{labor_hours: float, labor_rate: float, labor_amount: float, material_cost: float, total: float, flat: bool, rate_missing: bool, rate_missing_reason: ?string}
     */
    public function calculate(MrTariffItem $item, int $repeats, ?float $size, ?float $labourRate): array
    {
        $repeats = max(1, $repeats);

        if ($item->flat_price !== null) {
            $amount = round((float) $item->flat_price * $repeats, 2);

            return ['labor_hours' => round((float) $item->planned_hours * $repeats, 2), 'flat' => true]
                + $this->priced(0, 0, 0, $amount);
        }

        $pieces = MeasureUnit::convert(1, $item->unit_type, MeasureUnit::PIECES) !== null;
        if (! $pieces && ! ($size > 0)) {
            return $this->missing('The size of one damage is not known.');
        }

        $one = $this->steps($item, $pieces ? (float) $repeats : $size, $pieces, $labourRate);
        if (is_string($one)) {
            return $this->missing($one);
        }

        $times = $pieces ? 1 : $repeats;
        // Estimates keep hours to 2 decimals, so labour is worked out from that.
        $hours = round($one['hours'] * $times, 2);
        $rate  = $hours > 0 ? (float) $labourRate : 0.0;

        return $this->priced($hours, $rate, round($hours * $rate, 2), round($one['material'] * $times, 2));
    }

    /** @return array{hours: float, material: float}|string the price of this size or count, or why there is none */
    private function steps(MrTariffItem $item, float $qty, bool $pieces, ?float $labourRate): array|string
    {
        $sizes = $item->slabs->where('is_additional', false)->sortBy(fn ($s) => (float) $s->qty_from)->values();
        $extra = $item->slabs->firstWhere('is_additional', true);
        if ($sizes->isEmpty()) {
            return 'This tariff item has no prices.';
        }
        if ($labourRate === null && $item->slabs->contains(fn ($s) => (float) $s->labor_hours > 0)) {
            return 'No labour rate is set. Set it on the M&R tariff.';
        }

        $at = fn ($s) => ['hours' => (float) $s->labor_hours, 'material' => (float) $s->material_cost];
        $unit = MeasureUnit::short($item->unit_type);

        $listed = $sizes->first(fn ($s) => abs((float) $s->qty_from - $qty) < self::EPSILON);
        if ($listed) {
            return $at($listed);
        }
        if ($pieces && ! $extra) {
            return 'The tariff has no price for ' . MeasureUnit::format($qty, $item->unit_type) . '. Listed: '
                . $sizes->map(fn ($s) => (float) $s->qty_from)->implode(', ') . " {$unit}.";
        }

        $lower = $sizes->last(fn ($s) => (float) $s->qty_from < $qty);
        $next  = $sizes->first(fn ($s) => (float) $s->qty_from > $qty);
        if (! $lower) {
            return $at($next);
        }
        if (! $extra) {
            return $next ? $at($next)
                : 'The tariff stops at ' . MeasureUnit::format($lower->qty_from, $item->unit_type)
                    . ' and has no price for each additional. Price this line by hand.';
        }

        $block = (float) $extra->qty_from;
        if ($block <= 0) {
            return 'The "each additional" of this tariff item has no quantity.';
        }
        $blocks = ($qty - (float) $lower->qty_from) / $block;
        if ($pieces || ($item->tariffHeader?->charge_full_block ?? true)) {
            $blocks = ceil($blocks - self::EPSILON);
        }
        $price = [
            'hours'    => (float) $lower->labor_hours + $blocks * (float) $extra->labor_hours,
            'material' => (float) $lower->material_cost + $blocks * (float) $extra->material_cost,
        ];

        $total = fn (array $p) => $p['hours'] * (float) $labourRate + $p['material'];
        if ($next && $total($price) > $total($at($next))) {
            return $at($next);
        }

        return $price;
    }

    private function priced(float $hours, float $rate, float $labour, float $material): array
    {
        return [
            'labor_hours'   => $hours,
            'labor_rate'    => $rate,
            'labor_amount'  => $labour,
            'material_cost' => $material,
            'total'         => round($labour + $material, 2),
            'flat'          => false,
            'rate_missing'  => false,
            'rate_missing_reason' => null,
        ];
    }

    private function missing(string $reason): array
    {
        return ['rate_missing' => true, 'rate_missing_reason' => $reason] + $this->priced(0, 0, 0, 0);
    }
}
