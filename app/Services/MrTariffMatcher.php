<?php

namespace App\Services;

use App\Models\MrTariffCustomerRate;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Support\CedexLocation;
use App\Support\MeasureUnit;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Finds the M&R tariff item that prices a repair
 * (docs/estimate-iicl-plan.md, section 12); TariffRateCalculator prices it.
 *
 * An item matches on its component AND repair. An item without both is only
 * picked by hand, never matched. It can be narrowed by damage, box type, box
 * size, and the face and row of the location: IICL has one code for every
 * rail (RLA) and corner post (CPA), and the tariff prices top and bottom,
 * front and door separately.
 *
 * The item with the most narrowing that fits wins. When two fit equally
 * well at different prices, or the survey does not say enough to tell (only a
 * face was recorded), nothing is matched and the reason says what to choose
 * from. Units must fit: the same, or linear feet <-> inches.
 */
class MrTariffMatcher
{
    /** Faces that do not say where on the box the damage is. */
    private const VAGUE_FACES = ['X', 'E', 'I'];

    /** The customer's own tariff, else the general one; current on the date and with items in use. */
    public function header(?int $customerId, ?string $boxSize = null, $date = null): ?MrTariffHeader
    {
        $date = Carbon::parse($date ?: today())->toDateString();

        $header = MrTariffHeader::query()
            ->where('is_active', true)
            ->where(fn ($q) => $q->where('customer_id', $customerId)->orWhereNull('customer_id'))
            ->whereDate('valid_from', '<=', $date)
            ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $date))
            ->whereHas('items', fn ($q) => $q->where('is_active', true))
            ->with(['items' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order'), 'items.slabs'])
            ->orderByRaw('CASE WHEN customer_id IS NOT NULL THEN 0 ELSE 1 END')
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->get()
            ->first(fn ($h) => ! $boxSize || ! $h->applicable_sizes || in_array((string) $boxSize, $h->applicable_sizes, true));
        $header?->items->each(fn ($i) => $i->setRelation('tariffHeader', $header->withoutRelations()));

        return $header;
    }

    /**
     * The hourly rate, or null when none is set. A customer's own tariff
     * carries their rate; on the general tariff their agreed rate
     * (mr_tariff_customer_rates, LR) replaces the general one.
     */
    public function labourRate(?MrTariffHeader $header, ?int $customerId): ?float
    {
        $own = $customerId
            ? MrTariffCustomerRate::where('customer_id', $customerId)->where('rate_code', MrTariffCustomerRate::LABOUR)->value('rate_per_hour')
            : null;
        $tariff = $header?->labour_rate;
        $rate = $header?->customer_id ? ($tariff ?? $own) : ($own ?? $tariff);

        return $rate === null ? null : (float) $rate;
    }

    /** The rate used is the tariff's own, and only a default. */
    public function usesDefaultLabourRate(?MrTariffHeader $header, ?int $customerId): bool
    {
        if (! $header?->labour_rate_is_default) {
            return false;
        }

        return $header->customer_id !== null || ! $customerId
            || ! MrTariffCustomerRate::where('customer_id', $customerId)->where('rate_code', MrTariffCustomerRate::LABOUR)->exists();
    }

    /**
     * What an item can be narrowed by; null = not recorded.
     *
     * @param  ?string  $location  four characters (RB23), or null when only the face is known
     */
    public function facts(?string $location, ?string $faceCode, ?int $damageId, ?string $boxType, ?string $boxSize): array
    {
        $location = CedexLocation::normalise($location);
        $face = CedexLocation::face($location ?: $faceCode);
        $row  = strlen($location) === 4 ? $location[1] : null;

        return [
            'damage'   => $damageId,
            'box_type' => $boxType ? strtoupper($boxType) : null,
            'box_size' => $boxSize ?: null,
            'face'     => in_array($face, self::VAGUE_FACES, true) ? null : $face,
            'row'      => $row === 'X' ? null : $row,
        ];
    }

    /** Whether the item is for this box's type and size, wherever the damage is. */
    public function suitsBox(MrTariffItem $item, ?string $boxType, ?string $boxSize): bool
    {
        $allows = fn (?string $codes, ?string $value) => ! MrTariffItem::codeList($codes) || ! $value
            || in_array(strtoupper($value), MrTariffItem::codeList($codes), true);

        return $allows($item->box_types, $boxType) && $allows($item->box_size, $boxSize);
    }

    /** Whether an item picked by hand suits these facts; null when something it needs was not recorded. */
    public function fits(MrTariffItem $item, array $facts): ?bool
    {
        return $this->fit($item, $facts)['fit'];
    }

    /** @return array{item: ?MrTariffItem, reason: ?string} */
    public function match(?MrTariffHeader $header, ?int $componentId, ?int $repairId, array $facts, ?string $unit): array
    {
        if (! $header) {
            return $this->none(null);
        }
        $coded = $this->coded($header, $componentId, $repairId);
        if ($coded->isEmpty()) {
            return $this->none('The tariff has no item for this component and repair. Choose an item, or price it by hand.');
        }

        // Fits, or might fit: something the item needs was not recorded.
        $fits = $coded->map(fn ($item) => ['item' => $item] + $this->fit($item, $facts))->where('fit', '!==', false);
        if ($fits->isEmpty()) {
            return $this->none('No tariff item fits this box and location. The tariff has ' . $this->names($coded) . '.');
        }

        $usable = $fits->filter(fn ($f) => MeasureUnit::convert(1, $unit, $f['item']->unit_type) !== null);
        if ($usable->isEmpty()) {
            return $this->none('Measured in ' . MeasureUnit::short($unit) . '; the tariff for this component and repair is priced per '
                . $fits->map(fn ($f) => MeasureUnit::short($f['item']->unit_type))->unique()->implode(' / ')
                . '. Change the size to that unit, or price the line by hand.');
        }

        $best = $usable->where('narrowing', $usable->max('narrowing'))->values();
        if ($best->contains(fn ($f) => $f['fit'] === null)) {
            return $this->none('Not enough is recorded to choose the price (' . $best->pluck('unknown')->flatten()->unique()->implode(', ')
                . '). The tariff has ' . $this->names($best->pluck('item')) . '.');
        }
        if ($best->map(fn ($f) => $this->priceKey($f['item']))->unique()->count() > 1) {
            return $this->none('More than one tariff item fits: ' . $this->names($best->pluck('item')) . '. Choose one of them.');
        }

        return ['item' => $best[0]['item'], 'reason' => null];
    }

    /** The unit the tariff prices this component and repair in, to suggest on the survey; null when it varies. */
    public function suggestedUnit(?int $customerId, ?int $componentId, ?int $repairId): ?string
    {
        $header = $this->header($customerId);
        $units = $header
            ? $this->coded($header, $componentId, $repairId)
                ->map(fn ($i) => $i->unit_type === 'lift' ? MeasureUnit::PIECES : $i->unit_type)->unique()
            : collect();

        return $units->count() === 1 ? $units->first() : null;
    }

    private function coded(MrTariffHeader $header, ?int $componentId, ?int $repairId): Collection
    {
        return $componentId && $repairId
            ? $header->items->where('component_code_id', $componentId)->where('repair_code_id', $repairId)->values()
            : collect();
    }

    /** @return array{fit: ?bool, narrowing: int, unknown: list<string>} fit null: it depends on something not recorded */
    private function fit(MrTariffItem $item, array $facts): array
    {
        $needs = array_filter([
            'damage'   => $item->damage_code_id ? [(string) $item->damage_code_id] : [],
            'box_type' => MrTariffItem::codeList($item->box_types),
            'box_size' => MrTariffItem::codeList($item->box_size),
            'face'     => MrTariffItem::codeList($item->location_faces),
            'row'      => MrTariffItem::codeList($item->location_rows),
        ]);
        $labels = ['damage' => 'damage code', 'box_type' => 'box type', 'box_size' => 'box size', 'face' => 'face', 'row' => 'row of the location'];

        $unknown = [];
        foreach ($needs as $fact => $allowed) {
            $value = $facts[$fact] ?? null;
            if ($value === null || $value === '') {
                $unknown[] = $labels[$fact];
            } elseif (! in_array((string) $value, $allowed, true)) {
                return ['fit' => false, 'narrowing' => count($needs), 'unknown' => []];
            }
        }

        return ['fit' => $unknown ? null : true, 'narrowing' => count($needs), 'unknown' => $unknown];
    }

    /** Two items with the same key price everything alike. */
    private function priceKey(MrTariffItem $item): string
    {
        return json_encode([$item->unit_type, $item->flat_price, $item->planned_hours, $item->slabs
            ->map(fn ($s) => [(bool) $s->is_additional, (float) $s->qty_from, (float) $s->labor_hours, (float) $s->material_cost])
            ->sort()->values()]);
    }

    private function names(Collection $items): string
    {
        return $items->map(fn ($i) => trim("{$i->tariff_code} {$i->description}"))->implode('; ');
    }

    private function none(?string $reason): array
    {
        return ['item' => null, 'reason' => $reason];
    }
}
