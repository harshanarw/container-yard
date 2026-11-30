<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estimate safeguards (docs/estimate-iicl-plan.md, R0).
 *
 * - `estimates.currency` takes any currency code. It was an enum of LKR, USD
 *   and SGD while the screens also offer EUR, GBP and AUD, which failed at save.
 * - An approval action keeps a copy of the line it was about. Editing a
 *   rejected or returned estimate replaces its lines, and the record of what
 *   the customer decided on went with them.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("ALTER TABLE estimates MODIFY COLUMN currency CHAR(3) NOT NULL DEFAULT 'LKR'");

        Schema::table('estimate_approval_actions', function (Blueprint $table) {
            $table->json('line_snapshot')->nullable()->after('estimate_line_item_id')
                  ->comment('The line as it was when it was decided');
        });
    }

    public function down(): void
    {
        $other = DB::table('estimates')->whereNotIn('currency', ['LKR', 'USD', 'SGD'])->count();
        if ($other > 0) {
            throw new RuntimeException("{$other} estimate(s) use a currency the old column cannot hold. Nothing was rolled back.");
        }

        Schema::table('estimate_approval_actions', function (Blueprint $table) {
            $table->dropColumn('line_snapshot');
        });

        DB::statement("ALTER TABLE estimates MODIFY COLUMN currency ENUM('LKR','USD','SGD') NOT NULL DEFAULT 'LKR'");
    }
};
