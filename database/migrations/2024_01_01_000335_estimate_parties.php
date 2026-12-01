<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Responsible parties, who is billed and their authorisations
 * (docs/estimate-iicl-plan.md, section 17).
 *
 * - IICL's responsibility and material codes (TB 002, 12 May 2022). The
 *   yard's Owner, Lessee, Operator and Third Party become O, U, U and T:
 *   damages are moved and the old codes switched off. Cargo Damage, Unknown
 *   and Not Applicable stay as the yard's own. Its materials stay too.
 * - A line has a responsible party and the customer billed for it. Null is
 *   the estimate's customer, as on every older line, so none is converted.
 * - A customer's link and signed copy belong to that customer (null: the
 *   estimate's customer).
 */
return new class extends Migration
{
    private const REVISION = '2022-05-12';

    private const RESPONSIBILITY = [
        'U' => 'User / Lessee', 'O' => 'Owner / Lessor', 'D' => 'Depot', 'I' => 'DPP / Insurance',
        'T' => 'Third Party', 'J' => 'Joint survey allocation assigned', 'R' => 'Lessee Refused', 'S' => 'Central Billing',
    ];

    private const MATERIAL = [
        'AU' => 'Aluminium', 'AP' => 'Aluminium - Pre painted', 'PM' => 'Plymetal', 'PP' => 'Plywood', 'RU' => 'Rubber',
        'SU' => 'Steel', 'ST' => 'Steel - Carbon', 'SK' => 'Steel - Corten', 'SG' => 'Steel - Galvanised', 'WU' => 'Wood',
        'LH' => 'Wood - Hard Laminated Plank', 'WH' => 'Wood - Hard Plank',
        'LS' => 'Wood - Soft Laminated Plank', 'WS' => 'Wood - Soft Plank',
    ];

    /** The yard's code => IICL's. */
    private const REPLACED = ['OWN' => 'O', 'LSE' => 'U', 'OPR' => 'U', '3PY' => 'T'];

    public function up(): void
    {
        $this->checkCodes();

        Schema::table('estimate_line_items', function (Blueprint $table) {
            $table->foreignId('responsibility_code_id')->nullable()->after('material_code_id')
                  ->constrained('mr_codes')->nullOnDelete();
            $table->foreignId('bill_to_customer_id')->nullable()->after('responsibility_code_id')
                  ->comment('Null: the estimate customer')
                  ->constrained('customers')->restrictOnDelete();
            $table->boolean('is_yard_cost')->default(false)->after('bill_to_customer_id')
                  ->comment('Depot (D): never shown to or billed to a customer');
        });

        Schema::table('portal_tokens', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('tokenable_id')
                  ->comment('Whose link it is; null: the estimate customer')
                  ->constrained('customers')->cascadeOnDelete();
        });

        Schema::table('documents', function (Blueprint $table) {
            $table->foreignId('customer_id')->nullable()->after('documentable_id')
                  ->comment('The customer who sent it from their link; null: the estimate customer, or not from a link')
                  ->constrained('customers')->nullOnDelete();
        });

        Schema::create('estimate_authorisations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('estimate_id')->constrained('estimates')->cascadeOnDelete();
            $table->unsignedSmallInteger('version_no');
            $table->foreignId('customer_id')->constrained('customers')->restrictOnDelete();
            $table->string('number', 35)->nullable()->comment('The customer reference, e.g. a purchase order');
            $table->decimal('amount', 15, 2)->comment('Their approved lines, with tax');
            $table->char('currency', 3);
            $table->date('authorised_on');
            $table->string('authorised_by', 150)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['estimate_id', 'version_no', 'customer_id'], 'estimate_authorisations_party_unique');
        });

        $this->addCodes('responsibility', self::RESPONSIBILITY);
        $this->addCodes('material', self::MATERIAL);
        $this->moveDamages();
    }

    /** Before changing anything: a yard's own code with an IICL letter would be taken over silently. */
    private function checkCodes(): void
    {
        foreach (['responsibility' => self::RESPONSIBILITY, 'material' => self::MATERIAL] as $type => $codes) {
            $taken = DB::table('mr_codes')->where('type', $type)->where('is_iicl', false)
                ->whereIn('code', array_keys($codes))->pluck('code');
            if ($taken->isNotEmpty()) {
                throw new RuntimeException("Nothing was changed. The yard's own {$type} code(s) {$taken->implode(', ')} "
                    . 'are also IICL codes. Rename them under Setup > M&R Codes, then migrate again.');
            }
        }
    }

    private function addCodes(string $type, array $codes): void
    {
        $sort = 0;
        foreach ($codes as $code => $name) {
            DB::table('mr_codes')->updateOrInsert(['type' => $type, 'code' => $code], [
                'name' => $name, 'is_active' => true, 'is_iicl' => true, 'iicl_revision' => self::REVISION,
                'sort_order' => ++$sort, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
        // The yard's own codes come after IICL's.
        DB::table('mr_codes')->where('type', $type)->where('is_iicl', false)
            ->where('sort_order', '<', 100)->update(['sort_order' => DB::raw('sort_order + 100')]);
    }

    private function moveDamages(): void
    {
        $ids = DB::table('mr_codes')->where('type', 'responsibility')->pluck('id', 'code');
        foreach (self::REPLACED as $old => $new) {
            if (isset($ids[$old])) {
                DB::table('damages')->where('responsibility_code_id', $ids[$old])->update(['responsibility_code_id' => $ids[$new]]);
                DB::table('mr_codes')->where('id', $ids[$old])->update(['is_active' => false]);
            }
        }
    }

    /** Damages keep their IICL codes: U came from two codes, so the old ones are not known. */
    public function down(): void
    {
        DB::table('mr_codes')->where('type', 'responsibility')
            ->whereIn('code', array_keys(self::REPLACED))->update(['is_active' => true]);

        Schema::dropIfExists('estimate_authorisations');
        Schema::table('documents', fn (Blueprint $table) => $table->dropConstrainedForeignId('customer_id'));
        Schema::table('portal_tokens', fn (Blueprint $table) => $table->dropConstrainedForeignId('customer_id'));
        Schema::table('estimate_line_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('responsibility_code_id');
            $table->dropConstrainedForeignId('bill_to_customer_id');
            $table->dropColumn('is_yard_cost');
        });
    }
};
