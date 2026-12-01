<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\EstimateLineItem;
use App\Models\MrCode;
use App\Models\MrCodeChargeMapping;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\TaxCode;
use App\Models\WashingTariff;
use App\Support\CedexLocation;
use App\Support\DamageSize;
use App\Support\EstimateBasis;
use App\Support\MeasureUnit;
use App\Support\RepairType;

/**
 * Sets every price on an estimate (docs/estimate-iicl-plan.md, section 14):
 * the screen's preview, the survey import and the save all use it, so they
 * cannot disagree. Prices sent by the browser are ignored unless the
 * estimator typed them.
 *
 *   labour = hours x the line's labour rate   (a flat price has none; its
 *            hours are only planned)
 *   line   = labour + material, for the whole line
 *
 * Rows come with their billed customer already set (EstimateParties::assign).
 *
 * The tariff's own figures are kept beside a typed price. A reason is needed
 * to change a tariff price, to use another item than the one that matches, to
 * charge nothing, or to charge no rate for hours. Pricing by hand what the
 * tariff cannot price needs none.
 */
class EstimatePricing
{
    public function __construct(private MrTariffMatcher $matcher, private TariffRateCalculator $calculator)
    {
    }

    /**
     * @param  list<array>  $rows  submitted lines, locations already tidied (CedexLocationInput)
     * @return array{lines: list<array{attributes: array, meta: array}>, totals: array, tariff: ?string, default_labour_rate: bool}
     */
    public function price(EstimateBasis $basis, array $rows): array
    {
        $rows      = array_values($rows);
        $header    = $this->matcher->header($basis->customerId, $basis->boxSize, $basis->date);
        $rate      = $this->matcher->labourRate($header, $basis->customerId);
        $isDefault = $this->matcher->usesDefaultLabourRate($header, $basis->customerId);
        $factor    = $basis->factor($header?->currency);
        // In the estimate's currency, for a repair the tariff cannot price.
        $labourRate = $header && $rate !== null && $factor !== null ? round($rate * $factor, 2) : null;

        $ids = [];
        foreach ($rows as $row) {
            foreach (['location', 'component', 'damage', 'repair', 'responsibility'] as $type) {
                $ids[] = $row["{$type}_code_id"] ?? null;
            }
        }
        $codes    = MrCode::whereIn('id', array_unique(array_filter($ids)))->get()->keyBy('id');
        $taxCodes = TaxCode::whereIn('id', array_unique(array_filter(array_column($rows, 'tax_code_id'))))->get()->keyBy('id');
        $resolver = new RepairCategoryResolver();
        // As on their invoice (RepairInvoiceService), so they approve what they are billed.
        $exempt   = Customer::whereIn('id', array_unique(array_filter(array_column($rows, 'bill_to_customer_id'))))
            ->where('tax_exempt', true)->pluck('id')->all();

        $lines = [];
        foreach ($rows as $i => $row) {
            $found = filled($row['wash_scope'] ?? null)
                ? $this->washingPrice($basis, $row)
                : $this->repairPrice($basis, $header, $rate, $row, $codes);

            $lines[] = $this->line($basis, $i + 1, $row, $found, $isDefault, $labourRate, $codes, $taxCodes, $resolver, $exempt);
        }

        return [
            'lines'  => $lines,
            'totals' => $this->totals(array_column($lines, 'attributes')),
            'tariff' => $header?->name,
            'labour_rate' => $labourRate,
            'default_labour_rate' => $isDefault
                && collect($lines)->contains(fn ($l) => $l['attributes']['is_default_rate']),
        ];
    }

    /** The codes a new washing line starts with; a type with no clear IICL repair has none. */
    public static function washCodes(string $scope, string $type): array
    {
        $repair = ['standard' => 'WW', 'food_grade' => 'WW', 'steam' => 'SC', 'chemical' => 'CC'][$type] ?? null;
        $id     = fn (string $t, ?string $code) => $code ? MrCode::ofType($t)->where('code', $code)->value('id') : null;

        return [
            'location_cedex'    => $scope === 'external' ? 'EXXX' : 'IXXX',
            'component_code_id' => $id(MrCode::TYPE_COMPONENT, 'MCO'),
            'damage_code_id'    => $id(MrCode::TYPE_DAMAGE, 'DY'),
            'repair_code_id'    => $id(MrCode::TYPE_REPAIR, $repair),
            'component'         => (WashingTariff::SCOPES[$scope] ?? ucfirst($scope)) . ' - ' . (WashingTariff::TYPES[$type] ?? ucfirst($type)),
        ];
    }

    // ── What the tariffs say ────────────────────────────────────────────────

    /** The M&R tariff's price for a repair line, or why it has none. */
    private function repairPrice(EstimateBasis $basis, ?MrTariffHeader $header, ?float $rate, array $row, $codes): array
    {
        $chosenId = ! empty($row['item_chosen']) ? (int) ($row['mr_tariff_item_id'] ?? 0) : 0;
        if (! $header) {
            return $this->noPrice('No active M&R tariff for this customer, box size and date.', $chosenId);
        }

        $facts = $this->matcher->facts(
            $row['location_cedex'] ?? null,
            $codes->get($row['location_code_id'] ?? 0)?->code,
            isset($row['damage_code_id']) ? (int) $row['damage_code_id'] : null,
            $basis->boxType,
            $basis->boxSize,
        );
        $componentId = (int) ($row['component_code_id'] ?? 0) ?: null;
        $repairId    = (int) ($row['repair_code_id'] ?? 0) ?: null;

        $match = $componentId && $repairId
            ? $this->matcher->match($header, $componentId, $repairId, $facts, ($row['measure_unit'] ?? null) ?: MeasureUnit::PIECES)
            : ['item' => null, 'reason' => 'Add the component and the repair, or choose a tariff item.'];
        $matched = $match['item'] ? $this->itemPrice($basis, $match['item'], $rate, $row) : $this->noPrice($match['reason']);

        if (! $chosenId || $match['item']?->id === $chosenId) {
            return $matched;
        }

        $item = $header->items->firstWhere('id', $chosenId);
        if (! $item) {
            return $this->noPrice('The chosen tariff item is not in the tariff for this date. Choose another.', $chosenId);
        }

        $found = ['chosen' => true] + $this->itemPrice($basis, $item, $rate, $row);
        if ($this->matcher->fits($item, $facts) === false) {
            $found['note'] = trim("{$found['note']} This item is for {$item->narrowingLabel()}: check that it suits this box and location.");
        }
        // Passing over the item that matches is a change of price, like typing one.
        $found['instead_of'] = $matched['priced'] ? $this->itemName($match['item']) : null;

        return $found;
    }

    private function itemPrice(EstimateBasis $basis, MrTariffItem $item, ?float $rate, array $row): array
    {
        $size    = DamageSize::attributes($row, false);
        $unit    = $size['measure_unit'];
        $factor  = $basis->factor($item->tariffHeader?->currency);
        $pieces  = $unit === MeasureUnit::PIECES;
        $base    = $this->noPrice(null);
        $base['item'] = $item;

        if (MeasureUnit::convert(1, $unit, $item->unit_type) === null) {
            return ['note' => 'Measured in ' . MeasureUnit::short($unit) . ', but ' . $this->itemName($item)
                . ' is priced per ' . MeasureUnit::short($item->unit_type) . '.'] + $base;
        }
        if ($factor === null) {
            return ['note' => "The tariff is in {$item->tariffHeader->currency}. There is no rate from it to {$basis->currency}."] + $base;
        }

        $one   = $pieces ? null : MeasureUnit::convert((float) $size['size'], $unit, $item->unit_type);
        $price = $this->calculator->calculate($item, $size['repeats'], $one, $rate);
        if ($price['rate_missing']) {
            return ['note' => $this->itemName($item) . ': ' . $price['rate_missing_reason']] + $base;
        }

        return [
            'priced'   => true,
            'source'   => 'tariff',
            'hours'    => (float) $price['labor_hours'],
            'rate'     => round($price['labor_rate'] * $factor, 2),
            'material' => round($price['material_cost'] * $factor, 2),
            'flat'     => (bool) $price['flat'],
            'default'  => (bool) $item->is_default_price,
            'note'     => $item->unit_type !== $unit && ! $pieces
                ? 'Measured ' . MeasureUnit::format($size['quantity'], $unit) . ', priced as '
                    . MeasureUnit::format(MeasureUnit::convert($size['quantity'], $unit, $item->unit_type), $item->unit_type) . '.'
                : null,
        ] + $base;
    }

    /** The washing tariff's flat price, or why it has none. */
    private function washingPrice(EstimateBasis $basis, array $row): array
    {
        $type    = ($row['wash_type'] ?? null) ?: 'standard';
        $tariff  = WashingTariff::resolve($basis->customerId, $row['wash_scope'], $type, $basis->boxSize, $basis->date);
        if (! $tariff) {
            return $this->noPrice('No washing rate for this wash, box size and date.');
        }
        $factor = $basis->factor($tariff->currency);
        if ($factor === null) {
            return $this->noPrice("The washing rate is in {$tariff->currency}. There is no rate from it to {$basis->currency}.");
        }
        $charge = max((float) $tariff->rate, (float) $tariff->min_charge);

        return [
            'priced'   => true,
            'source'   => 'washing',
            'material' => round($charge * $factor * max(1, (int) ($row['repeats'] ?? 1)), 2),
            'flat'     => true,
            'washing'  => $tariff,
        ] + $this->noPrice(null);
    }

    private function noPrice(?string $note, int $keepChosenId = 0): array
    {
        return [
            'priced' => false, 'source' => 'none', 'hours' => 0.0, 'rate' => 0.0, 'material' => 0.0,
            'flat' => false, 'default' => false, 'note' => $note, 'item' => null, 'washing' => null,
            'chosen' => $keepChosenId > 0, 'chosen_id' => $keepChosenId ?: null, 'instead_of' => null,
        ];
    }

    // ── The line ────────────────────────────────────────────────────────────

    /** @return array{attributes: array, meta: array} */
    private function line(EstimateBasis $basis, int $no, array $row, array $found, bool $defaultRate, ?float $labourRate, $codes, $taxCodes, RepairCategoryResolver $resolver, array $exempt): array
    {
        $size   = DamageSize::attributes($row, false);
        $isWash = filled($row['wash_scope'] ?? null);
        $id     = fn (string $key) => (int) ($row[$key] ?? 0) ?: null;
        $number = fn (string $key) => round(max(0, (float) ($row[$key] ?? 0)), 2);

        $typed = filter_var($row['price_typed'] ?? false, FILTER_VALIDATE_BOOL);
        [$hours, $rate, $material] = $typed
            ? [$number('std_labor_hours'), $number('labor_rate'), $number('material_amount')]
            : [$found['hours'], $found['rate'], $found['material']];

        $changed = $typed && $found['priced']
            && (abs($hours - $found['hours']) > 0.004 || abs($rate - $found['rate']) > 0.004 || abs($material - $found['material']) > 0.004);
        if ($typed && $found['priced'] && ! $changed) {
            $typed = false;   // typed back to what the tariff says
        }

        $flat   = $found['flat'] && $rate == 0.0;
        $labour = $flat ? 0.0 : round($hours * $rate, 2);
        $net    = round($labour + $material, 2);
        $source = $typed ? 'typed' : $found['source'];

        $needsReason = match (true) {
            $changed => 'the tariff price was changed',
            $found['instead_of'] !== null => "{$found['instead_of']} is the item that matches",
            $typed && ! $flat && $hours > 0 && $rate == 0.0 => 'the hours have no labour rate',
            $source !== 'none' && $net <= 0 => 'nothing is charged',
            default => null,
        };

        $taxCode = $taxCodes->get($id('tax_code_id') ?? 0);
        // Nobody is invoiced for the yard's own cost (EstimateParties).
        $yard    = ! empty($row['is_yard_cost']);
        $noTax   = match (true) {
            ! $basis->taxApplicable => 'Tax is not applicable',
            $yard => "No tax: the yard's own cost",
            in_array($id('bill_to_customer_id'), $exempt, true) => 'No tax: tax-exempt customer',
            default => null,
        };
        $taxed   = $noTax === null;
        $tax1    = $taxed ? (float) ($taxCode?->tax1_rate ?? 0) : 0.0;
        $tax2    = $taxed ? (float) ($taxCode?->tax2_rate ?? 0) : 0.0;
        $tax1Amt = round($net * $tax1 / 100, 2);
        $tax2Amt = round(($net + $tax1Amt) * $tax2 / 100, 2);

        $repairType = RepairType::forCode($codes->get($id('repair_code_id') ?? 0)?->code);
        if ($isWash) {
            $repairType = 'clean_and_treat';
        }
        $category = $isWash ? $resolver->resolve(null, $repairType) : $resolver->resolve($id('component_code_id'), $repairType);
        $item     = $found['item'];

        $line = new EstimateLineItem([
            'line_no'            => $no,
            'damage_id'          => $id('damage_id'),
            'location_code_id'   => $id('location_code_id'),
            'location_cedex'     => $row['location_cedex'] ?? null,
            'component_code_id'  => $id('component_code_id'),
            'damage_code_id'     => $id('damage_code_id'),
            'repair_code_id'     => $id('repair_code_id'),
            'material_code_id'   => $id('material_code_id'),
            'responsibility_code_id' => $id('responsibility_code_id'),
            'bill_to_customer_id' => $yard ? null : $id('bill_to_customer_id'),
            'is_yard_cost'       => $yard,
            'component'          => $this->description($row, $codes, $item),
            'repair_type'        => $repairType,
            'repair_category_id' => $id('repair_category_id') ?? $category?->id,
            'charge_code_id'     => $id('charge_code_id'),
            'tax_code_id'        => $id('tax_code_id'),
            'repeats'            => $size['repeats'],
            'size'               => $size['size'],
            'measure_unit'       => $size['measure_unit'],
            'qty'                => $size['quantity'],
            'wash_scope'         => $isWash ? $row['wash_scope'] : null,
            'wash_type'          => $isWash ? (($row['wash_type'] ?? null) ?: 'standard') : null,
            'washing_tariff_id'  => $found['washing']?->id,
            'mr_tariff_item_id'  => $item?->id ?? $found['chosen_id'],
            'item_chosen'        => $found['chosen'],

            'price_source'       => $source,
            'price_is_flat'      => $flat,
            // Still a default when the estimator changed only the other part.
            'is_default_price'   => $found['default'] && abs($hours - $found['hours']) < 0.005
                                    && abs($material - $found['material']) < 0.005,
            // Also on hours typed at that rate where the tariff has no price.
            'is_default_rate'    => $defaultRate && ! $isWash && $hours > 0 && match ($found['source']) {
                'tariff' => $found['rate'] > 0 && abs($rate - $found['rate']) < 0.005,
                'none'   => $labourRate > 0 && abs($rate - $labourRate) < 0.005,
                default  => false,
            },
            'price_note'         => $found['note'] ? mb_substr($found['note'], 0, 500) : null,
            'tariff_hours'       => $found['priced'] ? $found['hours'] : null,
            'tariff_labor_rate'  => $found['priced'] ? $found['rate'] : null,
            'tariff_material'    => $found['priced'] ? $found['material'] : null,
            'std_labor_hours'    => $hours,
            'labor_rate'         => $rate,
            'labor_amount'       => $labour,
            'material_qty'       => $material > 0 ? 1 : 0,
            'material_rate'      => $material,
            'material_amount'    => $material,
            'ancillary_amount'   => 0,
            'line_amount'        => $net,
            // Worked out for the documents that still show one; nothing is priced from it.
            'unit_price'         => $size['quantity'] > 0 ? round($net / $size['quantity'], 4) : $net,

            'is_override'        => $changed || $found['instead_of'] !== null,
            'override_reason'    => $needsReason || $typed ? (trim((string) ($row['override_reason'] ?? '')) ?: null) : null,

            'tax_percentage'     => $tax1 + $tax2,
            'tax1_rate'          => $tax1,
            'tax2_rate'          => $tax2,
            'tax1_amount'        => $tax1Amt,
            'tax2_amount'        => $tax2Amt,
            'gross_amount'       => round($net + $tax1Amt + $tax2Amt, 2),
        ]);
        $line->setRelation('locationCode', $codes->get($line->location_code_id))
            ->setRelation('componentCode', $codes->get($line->component_code_id))
            ->setRelation('damageCode', $codes->get($line->damage_code_id))
            ->setRelation('repairCode', $codes->get($line->repair_code_id))
            ->setRelation('responsibilityCode', $codes->get($line->responsibility_code_id));
        $line->cedex_code = $line->buildCedexCode() ?: null;

        $mapping = $isWash ? null : $this->chargeMapping($line->component_code_id, $line->repair_code_id);
        $charge  = $isWash ? $found['washing']?->chargeCode : $mapping?->chargeCode;

        return [
            'attributes' => $line->getAttributes(),
            'meta' => [
                'item'          => $item ? $this->itemName($item) : null,
                'item_unit'     => $item?->unit_type,
                'needs_reason'  => $needsReason,
                'no_tax'        => $noTax,
                'size_label'    => $line->sizeLabel(),
                'problems'      => $line->sendProblems(),
                'auto_category' => $category?->name,
                'default_charge_code_id' => $charge?->id,
                'default_tax_code_id'    => $found['washing']?->tax_code_id ?? $charge?->tax_code_id,
            ],
        ];
    }

    private function description(array $row, $codes, ?MrTariffItem $item): string
    {
        $text = trim((string) ($row['component'] ?? ''));

        return mb_substr($text !== '' ? $text
            : ($codes->get($row['component_code_id'] ?? 0)?->name ?? $item?->description ?? 'Repair'), 0, 255);
    }

    /** @var array<string, ?MrCodeChargeMapping> */
    private array $mappings = [];

    private function chargeMapping(?int $componentId, ?int $repairId): ?MrCodeChargeMapping
    {
        $key = "{$componentId}-{$repairId}";
        if (! array_key_exists($key, $this->mappings)) {
            $this->mappings[$key] = $componentId || $repairId ? MrCodeChargeMapping::resolve($componentId, $repairId) : null;
        }

        return $this->mappings[$key];
    }

    private function itemName(MrTariffItem $item): string
    {
        return trim("{$item->tariff_code} {$item->description}");
    }

    /** SSCL (tax 1) is on the net amount and VAT (tax 2) on net + SSCL, line by line. */
    private function totals(array $lines): array
    {
        $sum = fn (string $key) => round(array_sum(array_map(fn ($l) => (float) $l[$key], $lines)), 2);

        $subtotal = $sum('line_amount');
        $sscl     = $sum('tax1_amount');
        $vat      = $sum('tax2_amount');
        $tax      = round($sscl + $vat, 2);

        return [
            'subtotal'       => $subtotal,
            'sscl_amount'    => $sscl,
            'vat_amount'     => $vat,
            'tax_amount'     => $tax,
            'grand_total'    => round($subtotal + $tax, 2),
            'tax_percentage' => $subtotal > 0 ? round($tax / $subtotal * 100, 2) : 0,
        ];
    }
}
