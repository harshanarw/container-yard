<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Survey;
use Illuminate\Support\Facades\DB;
use Tests\Support\FeatureTestCase;

/**
 * Migration 000331 splits the one figure recorded until then. Its statements
 * are repeated here, because running the migration would commit the test's
 * transaction (it alters tables).
 */
class SurveyDamageSizesMigrationTest extends FeatureTestCase
{
    public function test_existing_damages_keep_their_total(): void
    {
        $source = file_get_contents(database_path('migrations/2024_01_01_000331_survey_damage_sizes.php'));
        $count  = 'LEAST(GREATEST(ROUND(quantity), 1), 65535)';
        $this->assertStringContainsString("'repeats' => DB::raw('{$count}')", $source, 'The statement tested below is the migration\'s.');
        $this->assertStringContainsString("'size' => DB::raw('quantity')", $source);

        $this->actingAsSystemAdmin();
        $customer  = Customer::factory()->create();
        $container = Container::factory()->create(['customer_id' => $customer->id]);
        $survey = Survey::create([
            'survey_no' => 'SRV-MIG', 'container_id' => $container->id, 'container_no' => $container->container_no,
            'size' => '40', 'type_code' => 'HC', 'customer_id' => $customer->id,
            'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
        $old = fn (string $unit, float $qty) => Damage::create([
            'survey_id' => $survey->id, 'severity' => 'minor', 'measure_unit' => $unit, 'quantity' => $qty,
        ]);
        [$pieces, $feet, $area] = [$old('nos', 3), $old('lft', 2.4), $old('sqft', 6)];

        DB::table('damages')->where('measure_unit', 'nos')->update(['repeats' => DB::raw($count)]);
        DB::table('damages')->where('measure_unit', '!=', 'nos')->update(['size' => DB::raw('quantity')]);

        $this->assertSame(
            ['3 PCS', '2.4 LFT', '6 SQFT'],
            [$pieces->fresh()->sizeLabel(), $feet->fresh()->sizeLabel(), $area->fresh()->sizeLabel()]
        );
        foreach ([$pieces, $feet, $area] as $damage) {
            $damage->refresh();
            $this->assertEqualsWithDelta((float) $damage->quantity, $damage->repeats * (float) ($damage->size ?? 1), 0.001);
        }
    }
}
