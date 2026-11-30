<?php

namespace Tests\Unit\Support;

use App\Support\DamageSize;
use PHPUnit\Framework\TestCase;

/** How many damages and the size of one (App\Support\DamageSize). */
class DamageSizeTest extends TestCase
{
    public function test_the_total_is_the_number_times_the_size_of_one(): void
    {
        $feet = DamageSize::attributes(['measure_unit' => 'lft', 'repeats' => '2', 'size' => '3'], false);
        $this->assertSame([2, 3.0, 6.0], [$feet['repeats'], $feet['size'], $feet['quantity']]);

        $pieces = DamageSize::attributes(['measure_unit' => 'nos', 'repeats' => '3', 'size' => '9'], false);
        $this->assertSame([3, null, 3.0], [$pieces['repeats'], $pieces['size'], $pieces['quantity']], 'Pieces have no size.');
    }

    public function test_only_square_feet_need_length_and_width_and_only_when_dimensions_are_on(): void
    {
        $this->assertTrue(DamageSize::needsSides('sqft', true));
        $this->assertFalse(DamageSize::needsSides('sqft', false));
        foreach (['lft', 'inches', 'nos', null] as $unit) {
            $this->assertFalse(DamageSize::needsSides($unit, true));
        }
    }

    public function test_with_dimensions_the_area_is_worked_out_and_a_typed_one_ignored(): void
    {
        $row = ['measure_unit' => 'sqft', 'repeats' => 2, 'size' => 99, 'dim_length' => 2.5, 'dim_width' => 2];

        $on = DamageSize::attributes($row, true);
        $this->assertSame([5.0, 10.0, 2.5, 2.0, 'ft'],
            [$on['size'], $on['quantity'], $on['dim_length'], $on['dim_width'], $on['dim_uom']]);

        $off = DamageSize::attributes(['size' => 4] + $row, false);
        $this->assertSame([4.0, 8.0, null, null, null],
            [$off['size'], $off['quantity'], $off['dim_length'], $off['dim_width'], $off['dim_uom']]);
    }

    public function test_what_is_refused(): void
    {
        $bad = fn (array $row, bool $on = false) => array_keys(DamageSize::errors($row, $on));

        $this->assertSame(['size'], $bad(['measure_unit' => 'lft']), 'A length needs its size.');
        $this->assertSame(['size'], $bad(['measure_unit' => 'sqft', 'size' => 0]));
        $this->assertSame(['size'], $bad(['measure_unit' => 'lft', 'size' => 'abc']));
        $this->assertSame(['size'], $bad(['measure_unit' => 'inches', 'size' => 4.3]), 'Whole or half inches.');
        $this->assertSame(['size'], $bad(['measure_unit' => 'lft', 'size' => 10000]));
        foreach ([0, 1.5, -1, 1000, 'x'] as $repeats) {
            $this->assertSame(['repeats'], $bad(['measure_unit' => 'nos', 'repeats' => $repeats]));
        }
        $this->assertSame(['repeats'], $bad(['measure_unit' => 'lft', 'repeats' => 999, 'size' => 9999]), 'The total has to fit.');

        $area = ['measure_unit' => 'sqft', 'size' => 5];
        $this->assertSame(['dim_length', 'dim_width'], $bad($area, true), 'A typed area is not enough.');
        $this->assertSame(['dim_width'], $bad($area + ['dim_length' => 2, 'dim_width' => 0], true));
        $this->assertSame(['dim_width'], $bad($area + ['dim_length' => 2, 'dim_width' => 600], true), 'Feet, not inches or cm.');
        $this->assertSame(['dim_length'], $bad($area + ['dim_length' => 0.05, 'dim_width' => 0.05], true), 'Rounds to no area.');
    }

    public function test_what_is_accepted(): void
    {
        $this->assertSame([], DamageSize::errors([], false), 'One piece is the default.');
        $this->assertSame([], DamageSize::errors([], true));
        $this->assertSame([], DamageSize::errors(['measure_unit' => 'inches', 'size' => '4.5'], true));
        $this->assertSame([], DamageSize::errors(['measure_unit' => 'sqft', 'dim_length' => '2.5', 'dim_width' => '0.5'], true));
    }

    public function test_labels(): void
    {
        $this->assertSame('3 PCS', DamageSize::label(3, null, 3, 'nos'));
        $this->assertSame('5 LFT', DamageSize::label(1, 5, 5, 'lft'));
        $this->assertSame('2 × 3 LFT = 6 LFT', DamageSize::label(2, '3.00', '6.00', 'lft'));
        $this->assertSame('5 SQFT (2.5 × 2 ft)', DamageSize::label(1, 5, 5, 'sqft', '2.50', '2.00'));
        $this->assertSame('2 × 5 SQFT (2.5 × 2 ft) = 10 SQFT', DamageSize::label(2, 5, 10, 'sqft', 2.5, 2));
        $this->assertSame('10 × 3 LFT = 30 LFT', DamageSize::label(10, 3, 30, 'lft'), 'The 0 of 10 is kept.');
        $this->assertSame('4 LFT', DamageSize::label(1, null, 4, 'lft'), 'A row saved without a size shows its total.');
    }

    public function test_the_single_figure_of_an_older_page_is_still_understood(): void
    {
        $this->assertSame(['measure_unit' => 'nos', 'repeats' => '2'], DamageSize::fromQuantity(['measure_unit' => 'nos', 'quantity' => '2']));
        $this->assertSame(['measure_unit' => 'lft', 'size' => '2.4'], DamageSize::fromQuantity(['measure_unit' => 'lft', 'quantity' => '2.4']));
        $this->assertSame(['repeats' => 1, 'size' => 3], DamageSize::fromQuantity(['quantity' => 50, 'repeats' => 1, 'size' => 3]),
            'A total never replaces the figures it is worked out from.');
    }
}
