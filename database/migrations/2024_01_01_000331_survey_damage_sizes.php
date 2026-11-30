<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Damage sizes (docs/estimate-iicl-plan.md, R1; App\Support\DamageSize).
 *
 * - `damages.repeats` (how many) and `damages.size` (the size of one, in the
 *   measure unit; none for pieces). `quantity` stays as the total, which is
 *   what the tariff prices.
 * - `surveys.dimensions_required`: the survey's own choice, so a later change
 *   of the default leaves it alone. Existing surveys: no.
 * - `company_settings.mr_dimensions_required`: the default for new surveys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('damages', function (Blueprint $t) {
            $t->unsignedSmallInteger('repeats')->default(1)->after('repair_code_id')
              ->comment('How many damages of this kind and size');
            $t->decimal('size', 8, 2)->nullable()->after('repeats')
              ->comment('Size of one, in measure_unit; null for pieces');
        });
        Schema::table('surveys', fn (Blueprint $t) => $t->boolean('dimensions_required')->default(false));
        Schema::table('company_settings', fn (Blueprint $t) => $t->boolean('mr_dimensions_required')->default(false));

        // One figure was recorded until now: a count for pieces, otherwise the
        // size of a single damage.
        DB::table('damages')->where('measure_unit', 'nos')
            ->update(['repeats' => DB::raw('LEAST(GREATEST(ROUND(quantity), 1), 65535)')]);
        DB::table('damages')->where('measure_unit', '!=', 'nos')
            ->update(['size' => DB::raw('quantity')]);
    }

    public function down(): void
    {
        // `quantity` still holds every total, so only the split is lost.
        Schema::table('company_settings', fn (Blueprint $t) => $t->dropColumn('mr_dimensions_required'));
        Schema::table('surveys', fn (Blueprint $t) => $t->dropColumn('dimensions_required'));
        Schema::table('damages', fn (Blueprint $t) => $t->dropColumn(['repeats', 'size']));
    }
};
