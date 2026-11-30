<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Marks the prices and labour rate that are only starting points, not the
 * yard's own (docs/estimate-iicl-plan.md, section 13). They are used like any
 * other, shown as "Default", and the mark goes when the yard changes the
 * figure or confirms it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mr_tariff_items', fn (Blueprint $t) => $t->boolean('is_default_price')->default(false)->after('planned_hours'));
        Schema::table('mr_tariff_headers', fn (Blueprint $t) => $t->boolean('labour_rate_is_default')->default(false)->after('labour_rate'));
    }

    public function down(): void
    {
        Schema::table('mr_tariff_headers', fn (Blueprint $t) => $t->dropColumn('labour_rate_is_default'));
        Schema::table('mr_tariff_items', fn (Blueprint $t) => $t->dropColumn('is_default_price'));
    }
};
