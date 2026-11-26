<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * IICL Equipment Code Standards (ISO/CEDEX 9897) on the M&R code masters.
 * Phase 1 of docs/mr-cedex-plan.md.
 *
 * - `mr_codes.is_iicl` / `iicl_revision`: the code comes from IICL, and the
 *   revision of the IICL file that last listed it. A code without the flag is
 *   one of the yard's own.
 * - `mr_code_families`: which equipment a code applies to: DV dry van, OT open
 *   top, PW palletwide, RB reefer box, RM reefer machinery. The name can
 *   differ by equipment: IICL's `PAA` is "Panel assembly" on a dry box and
 *   "Subfloor" on a reefer.
 * - `mr_code_combinations`: the damages IICL allows on each component, and
 *   the repairs for each, per equipment. A pick outside it is warned about,
 *   not refused.
 *
 * Nothing here changes what the screens offer: imported codes arrive inactive
 * and are switched on in Phase 2, when the old codes are retired.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mr_codes', function (Blueprint $table) {
            $table->boolean('is_iicl')->default(false)->after('is_active');
            $table->date('iicl_revision')->nullable()->after('is_iicl');
        });

        Schema::create('mr_code_families', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mr_code_id')->constrained('mr_codes')->cascadeOnDelete();
            $table->string('family', 2);
            $table->string('name', 100)->nullable();
            $table->string('description', 255)->nullable();
            $table->date('iicl_revision')->nullable();
            $table->timestamps();

            $table->unique(['mr_code_id', 'family']);
            $table->index('family');
        });

        Schema::create('mr_code_combinations', function (Blueprint $table) {
            $table->id();
            $table->string('family', 2);
            $table->foreignId('component_code_id')->constrained('mr_codes')->cascadeOnDelete();
            $table->foreignId('damage_code_id')->constrained('mr_codes')->cascadeOnDelete();
            $table->foreignId('repair_code_id')->constrained('mr_codes')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['family', 'component_code_id', 'damage_code_id', 'repair_code_id'], 'mr_combo_unique');
            $table->index(['component_code_id', 'damage_code_id'], 'mr_combo_cmp_dmg');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mr_code_combinations');
        Schema::dropIfExists('mr_code_families');

        Schema::table('mr_codes', function (Blueprint $table) {
            $table->dropColumn(['is_iicl', 'iicl_revision']);
        });
    }
};
