<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Estimate lines and versions (docs/estimate-iicl-plan.md, R2, section 14).
 *
 * - A line keeps how many, the size of one, where its price came from, and
 *   the tariff's own figures beside any change the estimator made.
 * - Each version sent is kept whole (estimate_versions), and each decision
 *   says which version it was about.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estimate_line_items', function (Blueprint $table) {
            $table->unsignedSmallInteger('line_no')->default(0)->after('estimate_id');
            $table->unsignedSmallInteger('repeats')->default(1)->after('repair_type')
                  ->comment('How many of this repair');
            $table->decimal('size', 8, 2)->nullable()->after('repeats')
                  ->comment('Size of one, in measure_unit; null for pieces');
            $table->string('wash_type', 20)->nullable()->after('wash_scope');
            $table->boolean('item_chosen')->default(false)->after('mr_tariff_item_id')
                  ->comment('The tariff item was picked by hand, not matched from the codes');
            $table->string('price_source', 10)->default('typed')->after('unit_price')
                  ->comment('tariff | washing | typed | none');
            $table->boolean('price_is_flat')->default(false)->after('price_source')
                  ->comment('A flat price: the hours are planned, not charged');
            $table->boolean('is_default_price')->default(false)->after('price_is_flat');
            $table->boolean('is_default_rate')->default(false)->after('is_default_price');
            $table->string('price_note', 500)->nullable()->after('is_default_rate');
            $table->decimal('tariff_hours', 8, 2)->nullable()->after('price_note')
                  ->comment('What the tariff gave, in the estimate currency; null when it gave no price');
            $table->decimal('tariff_labor_rate', 10, 2)->nullable()->after('tariff_hours');
            $table->decimal('tariff_material', 15, 2)->nullable()->after('tariff_labor_rate');
        });

        // Older lines hold one figure: a count for pieces, otherwise a size.
        DB::statement("
            UPDATE estimate_line_items
               SET repeats = CASE WHEN COALESCE(measure_unit, 'nos') IN ('nos', 'lift')
                                  THEN LEAST(GREATEST(ROUND(qty), 1), 999) ELSE 1 END,
                   size    = CASE WHEN COALESCE(measure_unit, 'nos') IN ('nos', 'lift') THEN NULL ELSE qty END,
                   price_source = CASE WHEN line_amount > 0 OR unit_price > 0 THEN 'typed' ELSE 'none' END
        ");

        Schema::table('estimates', function (Blueprint $table) {
            $table->string('revision_reason', 500)->nullable()->after('version_no')
                  ->comment('Why this version replaced the one before it');
            $table->string('cancel_reason', 500)->nullable()->after('rejected_reason');
        });

        Schema::table('estimate_approval_actions', function (Blueprint $table) {
            $table->unsignedSmallInteger('version_no')->nullable()->after('estimate_id');
        });
        DB::statement("
            UPDATE estimate_approval_actions
               SET version_no = JSON_UNQUOTE(JSON_EXTRACT(line_snapshot, '$.version_no'))
             WHERE JSON_EXTRACT(line_snapshot, '$.version_no') IS NOT NULL
        ");

        Schema::create('estimate_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->constrained('estimates')->cascadeOnDelete();
            $table->unsignedSmallInteger('version_no');
            $table->json('content')->comment('The estimate and its lines exactly as sent');
            $table->char('currency', 3);
            $table->decimal('grand_total', 15, 2);
            $table->string('reason', 500)->nullable()->comment('Why it replaced the version before it');
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('sent_to')->nullable()->comment('E-mail addresses; null when the link was shared another way');
            $table->string('outcome', 20)->nullable()
                  ->comment('approved | partially_approved | returned | rejected | replaced | cancelled');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['estimate_id', 'version_no']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estimate_versions');

        Schema::table('estimate_approval_actions', fn (Blueprint $table) => $table->dropColumn('version_no'));
        Schema::table('estimates', fn (Blueprint $table) => $table->dropColumn(['revision_reason', 'cancel_reason']));
        Schema::table('estimate_line_items', function (Blueprint $table) {
            $table->dropColumn([
                'line_no', 'repeats', 'size', 'wash_type', 'item_chosen', 'price_source', 'price_is_flat',
                'is_default_price', 'is_default_rate', 'price_note', 'tariff_hours', 'tariff_labor_rate', 'tariff_material',
            ]);
        });
    }
};
