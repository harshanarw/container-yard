<?php

namespace Tests\Unit\Services;

use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\MrTariffSlab;
use App\Services\TariffRateCalculator;
use Tests\TestCase;

/** Pricing one tariff item (docs/estimate-iicl-plan.md, section 12). No database. */
class TariffRateCalculatorTest extends TestCase
{
    /** [quantity, hours, material] each; $extra is the "each additional". */
    private function tariffItem(string $unit, array $sizes, ?array $extra = null, array $attributes = [], bool $fullBlock = true): MrTariffItem
    {
        $slab = fn (array $s, bool $add) => new MrTariffSlab([
            'qty_from' => $s[0], 'labor_hours' => $s[1], 'material_cost' => $s[2], 'is_additional' => $add,
        ]);
        $item = new MrTariffItem(['unit_type' => $unit] + $attributes);
        $item->setRelation('slabs', collect($sizes)->map(fn ($s) => $slab($s, false))->when($extra, fn ($c) => $c->push($slab($extra, true))));
        $item->setRelation('tariffHeader', new MrTariffHeader(['charge_full_block' => $fullBlock]));

        return $item;
    }

    private function assertPrice(float $hours, float $material, float $total, array $price): void
    {
        $this->assertFalse($price['rate_missing'], (string) $price['rate_missing_reason']);
        $this->assertEqualsWithDelta([$hours, $material, $total], [$price['labor_hours'], $price['material_cost'], $price['total']], 0.0001);
    }

    private function quote(MrTariffItem $item, int $repeats, ?float $size, ?float $rate = 3.5): array
    {
        return (new TariffRateCalculator())->calculate($item, $repeats, $size, $rate);
    }

    public function test_the_agreed_example_4_ft_is_3_ft_plus_one_extra(): void
    {
        $item = $this->tariffItem('lft', [[1, .5, 4], [3, 1, 10], [6, 1.5, 18]], [1, .25, 3]);

        $this->assertPrice(1.25, 13, 25.50, $this->quote($item, 1, 4, 10));
        $this->assertPrice(2, 24, 44, $this->quote($item, 1, 8, 10));       // above the last
        $this->assertPrice(.5, 4, 9, $this->quote($item, 1, .5, 10));       // below the first
        $this->assertPrice(2, 20, 40, $this->quote($item, 2, 3, 10));       // two 3 ft dents, not one of 6 ft
    }

    /** The PAINT sheet's own note: 10 sq ft = the first + 9 extra = 1 h + 5.00. */
    public function test_the_workbooks_paint_example(): void
    {
        $this->assertPrice(1, 5, 8.50, $this->quote($this->tariffItem('sqft', [[1, .1, .5]], [1, .1, .5]), 1, 10));
    }

    public function test_between_two_sizes_never_costs_more_than_the_next(): void
    {
        // IT-15-05 panel insert, 0.75 sq ft: 0.5 + a whole extra is 13.38; 1 sq ft is 9.50.
        $panel = $this->tariffItem('sqft', [[.25, 1, 4], [.5, 1, 5], [1, 1, 6]], [1, .25, 4]);
        $this->assertPrice(1, 6, 9.50, $this->quote($panel, 1, .75));

        // GS-11-04 front corner post, 0.75 ft: the extra is cheaper, so it applies.
        $post = $this->tariffItem('lft', [[.5, 1, 4], [1, 2, 8]], [.5, .5, 2]);
        $this->assertPrice(1.5, 6, 11.25, $this->quote($post, 1, .75));
    }

    public function test_part_of_a_block_is_a_full_block_unless_the_tariff_says_otherwise(): void
    {
        // WD-01-01 cross member weld, 8 inches.
        $weld = fn (bool $full) => $this->tariffItem('inches', [[6, .5, 2]], [6, .25, 1], [], $full);

        $this->assertPrice(.75, 3, 5.63, $this->quote($weld(true), 1, 8));
        $this->assertPrice(.58, 2.33, 4.36, $this->quote($weld(false), 1, 8));
        $this->assertPrice(.75, 3, 5.63, $this->quote($weld(true), 1, 12));   // exactly one block

        // Pieces always use whole blocks: 11 nails are 10 and one more 10.
        $nails = $this->tariffItem('nos', [[10, .25, 0]], [10, .25, 0], [], false);
        $this->assertPrice(.5, 0, 1.75, $this->quote($nails, 11, null));
    }

    public function test_fractions_of_a_foot_do_not_add_a_block_by_rounding(): void
    {
        $item = $this->tariffItem('lft', [[.1, 1, 1]], [.1, 0, 1]);
        $this->assertPrice(1, 3, 6.50, $this->quote($item, 1, .3));   // (0.3 - 0.1) / 0.1 = 1.9999...
    }

    public function test_no_extra_uses_the_next_size_and_stops_at_the_last(): void
    {
        // IT-86-07 plywood floor, sold by the sheet.
        $ply = $this->tariffItem('sqft', [[8, 3, 40], [16, 4, 80], [24, 5, 120], [32, 6, 160]]);

        $this->assertPrice(5, 120, 137.50, $this->quote($ply, 1, 20));
        $above = $this->quote($ply, 1, 33);
        $this->assertTrue($above['rate_missing']);
        $this->assertEqualsWithDelta(0, $above['total'], 0.0001);
        $this->assertStringContainsString('stops at 32 SQFT', $above['rate_missing_reason']);
    }

    public function test_pieces_are_priced_together_by_count(): void
    {
        // RP-20-06 hinges: two are 3 h + 40, not 4 h + 40.
        $hinges = $this->tariffItem('nos', [[1, 2, 20]], [1, 1, 20]);
        $this->assertPrice(3, 40, 50.50, $this->quote($hinges, 2, null));

        // Without an extra, only the listed counts.
        $strap = $this->tariffItem('nos', [[1, 2, 12], [2, 4, 24]]);
        $this->assertPrice(4, 24, 38, $this->quote($strap, 2, null));
        $three = $this->quote($strap, 3, null);
        $this->assertTrue($three['rate_missing']);
        $this->assertStringContainsString('Listed: 1, 2 PCS', $three['rate_missing_reason']);
        $this->assertTrue($this->quote($this->tariffItem('nos', [[4, 1, 3], [8, 1.5, 6]]), 1, null)['rate_missing']);
    }

    public function test_hours_need_a_labour_rate_but_0_hours_do_not(): void
    {
        $missing = $this->quote($this->tariffItem('nos', [[1, 2, 20]]), 1, null, null);
        $this->assertTrue($missing['rate_missing']);
        $this->assertEqualsWithDelta(0, $missing['total'], 0.0001, 'Never the material alone.');

        // PS-76-06 complete door paint: material only.
        $this->assertPrice(0, 30, 30, $this->quote($this->tariffItem('nos', [[1, 0, 30], [2, 0, 50]]), 1, null, null));
    }

    public function test_a_flat_price_is_per_repair_and_its_hours_are_not_charged(): void
    {
        $price = $this->quote($this->tariffItem('nos', [], null, ['flat_price' => 120, 'planned_hours' => 1.5]), 2, null, 3.5);

        $this->assertPrice(3, 240, 240, $price);
        $this->assertTrue($price['flat']);
        $this->assertEqualsWithDelta(0, $price['labor_rate'], 0.0001, 'So hours x rate stays 0 on the estimate.');
    }
}
