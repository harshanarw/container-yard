<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The M&R tariff on the yard's own structure (docs/estimate-iicl-plan.md,
 * sections 11 and 12): one kind of entry (mr_tariff_items with its sizes),
 * labour rates beside the tariff, and what narrows an entry.
 *
 * Adds columns only. The simple rules (mr_tariff_rules) are no longer priced
 * or shown; the rows stay, because old estimate lines point to them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mr_tariff_headers', function (Blueprint $t) {
            $t->decimal('labour_rate', 8, 2)->nullable()->after('currency')
              ->comment('Per hour, in the tariff currency; null = not set, so labour cannot be priced');
            $t->boolean('charge_full_block')->default(true)->after('labour_rate')
              ->comment('Part of an "each additional" block is charged as a whole block');
            $t->char('import_hash', 40)->nullable()->after('notes')
              ->comment('SHA-1 of the file mr-tariff:import built it from');
        });

        Schema::table('mr_tariff_items', function (Blueprint $t) {
            $t->unsignedBigInteger('damage_code_id')->nullable()->after('repair_code_id');
            $t->string('box_types', 30)->nullable()->after('damage_code_id')->comment('Equipment type codes, e.g. OT or RF,RH; null = any');
            $t->string('box_size', 2)->nullable()->after('box_types')->comment('20 / 40 / 45; null = any');
            $t->string('location_faces', 20)->nullable()->after('box_size')->comment('ISO 9897 faces, e.g. L,R; null = any');
            $t->string('location_rows', 10)->nullable()->after('location_faces')->comment('ISO 9897 rows, e.g. H; null = any');
            $t->decimal('flat_price', 10, 2)->nullable()->after('unit_type')->comment('Set = a fixed price per repair, instead of sizes');
            $t->decimal('planned_hours', 8, 2)->nullable()->after('flat_price')->comment('Flat price only: hours per repair, for planning; not priced');
            $t->foreign('damage_code_id')->references('id')->on('mr_codes')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('mr_tariff_items', function (Blueprint $t) {
            $t->dropForeign(['damage_code_id']);
            $t->dropColumn(['damage_code_id', 'box_types', 'box_size', 'location_faces', 'location_rows', 'flat_price', 'planned_hours']);
        });
        Schema::table('mr_tariff_headers', fn (Blueprint $t) => $t->dropColumn(['labour_rate', 'charge_full_block', 'import_hash']));
    }
};
