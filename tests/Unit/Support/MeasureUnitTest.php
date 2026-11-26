<?php

namespace Tests\Unit\Support;

use App\Support\MeasureUnit;
use PHPUnit\Framework\TestCase;

/**
 * How an M&R damage is measured: Pieces, Linear feet, Inches, Square feet.
 */
class MeasureUnitTest extends TestCase
{
    public function test_linear_feet_and_inches_convert_by_twelve(): void
    {
        $this->assertSame(24.0, MeasureUnit::convert(2, 'lft', 'inches'));
        $this->assertSame(0.5, MeasureUnit::convert(6, 'inches', 'lft'));
        $this->assertSame(2.4, MeasureUnit::convert(2.4, 'lft', 'lft'));
    }

    public function test_units_of_a_different_kind_do_not_convert(): void
    {
        $this->assertNull(MeasureUnit::convert(2, 'lft', 'sqft'));
        $this->assertNull(MeasureUnit::convert(3, 'nos', 'sqft'));
        $this->assertNull(MeasureUnit::convert(10, 'sqft', 'inches'));
    }

    public function test_a_lift_counts_like_pieces(): void
    {
        $this->assertSame(2.0, MeasureUnit::convert(2, 'nos', 'lift'));
        $this->assertSame(2.0, MeasureUnit::convert(2, null, 'nos'), 'No unit means pieces.');
    }

    public function test_quantity_rules_per_unit(): void
    {
        $this->assertNull(MeasureUnit::quantityError('nos', 2));
        $this->assertNotNull(MeasureUnit::quantityError('nos', 1.5), 'Pieces are whole.');
        $this->assertNull(MeasureUnit::quantityError('inches', 4.5), 'Half inches are allowed.');
        $this->assertNotNull(MeasureUnit::quantityError('inches', 4.3));
        $this->assertNull(MeasureUnit::quantityError('lft', 1.3));
        $this->assertNull(MeasureUnit::quantityError('sqft', 2.75));
        $this->assertNotNull(MeasureUnit::quantityError('lft', 0));
    }

    public function test_a_quantity_is_written_with_its_unit(): void
    {
        $this->assertSame('2.4 LFT', MeasureUnit::format(2.4, 'lft'));
        $this->assertSame('3 PCS', MeasureUnit::format(3, 'nos'));
        $this->assertSame('4.5 IN', MeasureUnit::format(4.5, 'inches'));
        $this->assertSame('-', MeasureUnit::format(null, 'sqft'));
    }
}
