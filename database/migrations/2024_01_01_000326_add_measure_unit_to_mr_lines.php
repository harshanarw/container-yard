<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * How a damage is measured is chosen on the survey (App\Support\MeasureUnit):
 * Pieces (nos), Linear feet (lft), Inches (inches) or Square feet (sqft), and
 * the figure goes straight into the quantity. It replaces the length × width
 * entry, whose columns are no longer written (left in place, nullable).
 *
 * - measure_unit on survey damages and on estimate, work-order and repair
 *   invoice lines, so the unit travels with the quantity;
 * - estimate_line_items.unit_price to 4 decimals: a slab-priced line stores
 *   its total ÷ quantity, and 2 decimals would drift by cents;
 * - linear feet as a tariff unit on M&R tariff items.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('damages', function (Blueprint $t) {
            $t->string('measure_unit', 10)->default('nos')->after('quantity');
        });
        foreach (['estimate_line_items', 'work_order_lines', 'repair_invoice_lines'] as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('measure_unit', 10)->nullable()->after('qty');
            });
        }

        DB::statement('ALTER TABLE estimate_line_items MODIFY unit_price DECIMAL(14,4) NOT NULL DEFAULT 0');
        DB::statement("ALTER TABLE mr_tariff_items MODIFY unit_type ENUM('nos','lft','inches','sqft','lift') NOT NULL DEFAULT 'nos'");
    }

    public function down(): void
    {
        DB::statement("UPDATE mr_tariff_items SET unit_type = 'nos' WHERE unit_type = 'lft'");
        DB::statement("ALTER TABLE mr_tariff_items MODIFY unit_type ENUM('nos','lift','sqft','inches') NOT NULL DEFAULT 'nos'");
        DB::statement('ALTER TABLE estimate_line_items MODIFY unit_price DECIMAL(12,2) NOT NULL DEFAULT 0');

        foreach (['damages', 'estimate_line_items', 'work_order_lines', 'repair_invoice_lines'] as $table) {
            Schema::table($table, fn (Blueprint $t) => $t->dropColumn('measure_unit'));
        }
    }
};
