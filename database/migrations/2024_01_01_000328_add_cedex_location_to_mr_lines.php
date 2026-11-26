<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The four-character ISO / CEDEX 9897 damage location (RB23, DH2N, IXXX)
 * beside the face (docs/mr-cedex-plan.md, Phase 3, decision 9).
 *
 * location_code_id keeps the face (mr_codes type location), filled from the
 * location's first letter, so face-based rules, tariffs and reports go on
 * working. location_cedex is copied survey -> estimate -> work order ->
 * repair invoice, like the other codes.
 *
 * damages.location, the pre-M&R enum, was NOT NULL with no default, so every
 * damage silently took its first value ('floor'). It is no longer written;
 * it becomes nullable.
 */
return new class extends Migration
{
    private const TABLES = ['damages', 'estimate_line_items', 'work_order_lines', 'repair_invoice_lines'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'location_cedex')) {
                Schema::table($table, function (Blueprint $t) {
                    $t->string('location_cedex', 4)->nullable()->after('location_code_id');
                });
            }
        }

        DB::statement("ALTER TABLE damages MODIFY location ENUM('floor','roof','left_side_wall','right_side_wall','front_wall','door','door_seal','corner_post','base_rail','cross_member') NULL");
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasColumn($table, 'location_cedex')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('location_cedex'));
            }
        }
        DB::statement("UPDATE damages SET location = 'floor' WHERE location IS NULL");
        DB::statement("ALTER TABLE damages MODIFY location ENUM('floor','roof','left_side_wall','right_side_wall','front_wall','door','door_seal','corner_post','base_rail','cross_member') NOT NULL");
    }
};
