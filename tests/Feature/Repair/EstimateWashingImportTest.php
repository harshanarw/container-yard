<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Survey;
use Tests\Support\FeatureTestCase;

/**
 * Phase 2 — a survey's washing intent is pulled into the estimate as washing
 * line(s), like repair categories. Works for a washing-only survey (no damages):
 * both → internal + external, single scope → one, no tariff → 0-priced line.
 */
class EstimateWashingImportTest extends FeatureTestCase
{
    private function washingSurvey(string $scope, string $type = 'standard'): Survey
    {
        $customer  = Customer::factory()->create();
        $container = Container::factory()->create([
            'customer_id' => $customer->id, 'size' => '40', 'type_code' => 'HC',
        ]);

        return Survey::create([
            'survey_no'    => 'INQ-' . substr($scope, 0, 3),
            'container_id'  => $container->id,
            'container_no'  => $container->container_no,
            'size'          => $container->size,
            'type_code'     => $container->type_code,
            'customer_id'   => $customer->id,
            'survey_type'  => 'condition_survey',
            'status'        => 'open',
            'priority'      => 'normal',
            'wash_required' => true,
            'wash_scope'    => $scope,
            'wash_type'     => $type,
        ]);
    }

    private function import(Survey $survey)
    {
        return $this->getJson(
            route('estimates.import-damages', $survey) . '?container_size=40&currency=USD&exchange_rate=1'
        );
    }

    public function test_both_scope_washing_only_survey_yields_two_priced_lines(): void
    {
        $this->actingAsSystemAdmin();

        $res = $this->import($this->washingSurvey('both'));
        $res->assertOk();

        $wash = collect($res->json('lines'));
        $this->assertCount(2, $wash, 'No damages, so only the washing.');
        $this->assertEqualsCanonicalizing(['internal', 'external'], $wash->pluck('wash_scope')->all());
        // Seeded standard rates → priced, tariff matched, marked as washing repair type.
        $this->assertTrue($wash->every(fn ($l) => (float) $l['unit_price'] > 0));
        $this->assertTrue($wash->every(fn ($l) => $l['price_source'] === 'washing'));
        $this->assertTrue($wash->every(fn ($l) => $l['repair_type'] === 'clean_and_treat'));

        // Phase 3: washing rolls up under the Cleaning & Treatment (CLN) category.
        $cln = \App\Models\RepairCategory::where('code', 'CLN')->value('id');
        $this->assertNotNull($cln, 'CLN repair category should be seeded.');
        $this->assertTrue($wash->every(fn ($l) => $l['repair_category_id'] === $cln));
    }

    public function test_single_scope_yields_one_line(): void
    {
        $this->actingAsSystemAdmin();

        $res = $this->import($this->washingSurvey('internal'));
        $res->assertOk();

        $wash = collect($res->json('lines'));
        $this->assertCount(1, $wash);
        $this->assertSame('internal', $wash->first()['wash_scope']);
    }

    public function test_unpriced_wash_type_still_creates_a_zero_line(): void
    {
        $this->actingAsSystemAdmin();

        // 'degas' has no seeded tariff → line is still created, at price 0.
        $res = $this->import($this->washingSurvey('external', 'degas'));
        $res->assertOk();

        $this->assertCount(1, $res->json('lines'));
        $line = $res->json('lines.0');
        $this->assertSame(0.0, (float) $line['unit_price']);
        $this->assertSame('none', $line['price_source']);
        $this->assertNull($line['washing_tariff_id']);
    }
}
