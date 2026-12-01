<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Each repair invoice line keeps its own job and the customer's authorisation
 * number (docs/estimate-iicl-plan.md, section 18).
 *
 * A consolidated invoice spans many jobs, so its header has none: its revenue
 * was posted to no job, and the checks for a billed job did not see it. The
 * ledger is not changed here; only invoices posted from now on use the job.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('repair_invoice_lines', function (Blueprint $table) {
            $table->foreignId('yard_job_id')->nullable()->after('estimate_line_item_id')
                ->constrained('yard_jobs')->nullOnDelete();
            $table->string('authorisation_no', 35)->nullable()->after('description')
                ->comment("The customer's authorisation or PO number for this line's estimate");
        });

        // An invoice for one estimate has its job; otherwise the line's estimate does.
        DB::statement('
            UPDATE repair_invoice_lines l
            JOIN repair_invoices i ON i.id = l.repair_invoice_id
            LEFT JOIN estimate_line_items el ON el.id = l.estimate_line_item_id
            LEFT JOIN estimates e ON e.id = el.estimate_id
            SET l.yard_job_id = COALESCE(i.yard_job_id, e.yard_job_id)
        ');
    }

    public function down(): void
    {
        Schema::table('repair_invoice_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('yard_job_id');
            $table->dropColumn('authorisation_no');
        });
    }
};
