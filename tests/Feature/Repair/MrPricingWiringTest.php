<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Survey;
use App\Models\MrCode;
use App\Services\RepairCategoryResolver;
use Tests\Support\FeatureTestCase;

/**
 * The IICL codes are fully wired: a survey using them imports priced
 * (tariff), charge-coded (charge mapping) and category-resolvable. A component
 * and repair the tariff does not have is left unpriced, with the reason.
 */
class MrPricingWiringTest extends FeatureTestCase
{
    private function surveyWithDamage(string $comp, string $damage, string $repair, array $extra = []): Survey
    {
        $customer  = Customer::factory()->create();
        $container = Container::factory()->create([
            'customer_id' => $customer->id, 'size' => '40', 'type_code' => 'HC',
        ]);
        $survey = Survey::create([
            'survey_no'   => 'INQ-' . $comp . $damage . $repair,
            'container_id' => $container->id, 'container_no' => $container->container_no,
            'size'         => '40', 'type_code' => 'HC', 'customer_id' => $customer->id,
            'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
        Damage::create($extra + [
            'survey_id'        => $survey->id,
            'component_code_id' => MrCode::where('type', 'component')->where('code', $comp)->value('id'),
            'damage_code_id'    => MrCode::where('type', 'damage')->where('code', $damage)->value('id'),
            'repair_code_id'    => MrCode::where('type', 'repair')->where('code', $repair)->value('id'),
            'severity'          => 'moderate', 'quantity' => 1,
        ]);

        return $survey;
    }

    private function importLine(Survey $survey): ?array
    {
        $res = $this->getJson(route('estimates.import-damages', $survey) . '?container_size=40&currency=USD&exchange_rate=1');
        $res->assertOk();
        return collect($res->json('lines'))->first();
    }

    public function test_a_combo_with_a_specific_tariff_imports_priced_and_charge_coded(): void
    {
        $this->actingAsSystemAdmin();

        // Locking bar × Dent × Section: SN-23-06, per foot.
        $line = $this->importLine($this->surveyWithDamage('LBR', 'DT', 'SN', ['measure_unit' => 'lft', 'size' => 1]));

        $this->assertNotNull($line);
        $this->assertGreaterThan(0, (float) $line['unit_price'], 'Sectioning must be priced from the tariff.');
        $this->assertNotNull($line['charge_code_id'], 'The line must carry a charge code.');
        $this->assertSame('tariff', $line['price_source']);
    }

    public function test_a_combo_the_tariff_does_not_have_is_flagged_not_priced(): void
    {
        $this->actingAsSystemAdmin();

        $line = $this->importLine($this->surveyWithDamage('PAA', 'CK', 'SN'));

        $this->assertSame('none', $line['price_source']);
        $this->assertEqualsWithDelta(0, (float) $line['unit_price'], 0.0001);
        $this->assertStringContainsString('no item for this component and repair', $line['price_note']);
    }

    public function test_a_component_resolves_to_a_repair_category(): void
    {
        $paa = MrCode::where('type', 'component')->where('code', 'PAA')->value('id');

        $category = app(RepairCategoryResolver::class)->resolve($paa, 'weld');
        $this->assertNotNull($category, 'A panel weld line should resolve to a repair category.');
        $this->assertSame('STR', $category->code);
    }
}
