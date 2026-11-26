<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * M&R Settings: whether damage severity is used (Settings -> M&R Settings).
 *
 * - company_settings.mr_show_severity, on by default (nothing changes until a
 *   yard turns it off). Off: the survey's damage rows, Pull From Rules, the
 *   survey view and PDF and the estimate do not show severity, and new damages
 *   are saved without one. The assessment rules keep theirs.
 * - damages.severity becomes nullable: with severity off a damage is saved
 *   blank, not with a made-up "minor" (the column was NOT NULL with no
 *   default, so MySQL filled its first value).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('company_settings', 'mr_show_severity')) {
            Schema::table('company_settings', function (Blueprint $t) {
                $t->boolean('mr_show_severity')->default(true);
            });
        }

        DB::statement("ALTER TABLE damages MODIFY severity ENUM('minor','moderate','severe') NULL");
    }

    public function down(): void
    {
        DB::statement("UPDATE damages SET severity = 'minor' WHERE severity IS NULL");
        DB::statement("ALTER TABLE damages MODIFY severity ENUM('minor','moderate','severe') NOT NULL");

        if (Schema::hasColumn('company_settings', 'mr_show_severity')) {
            Schema::table('company_settings', fn (Blueprint $t) => $t->dropColumn('mr_show_severity'));
        }
    }
};
