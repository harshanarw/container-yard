<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\EquipmentType;
use App\Models\Estimate;
use App\Models\Survey;
use Tests\Support\FeatureTestCase;

/**
 * End-to-end cover for the front of the repair chain: recording a survey creates
 * a survey, and an estimate generated from that survey carries its line items
 * and links back to the survey. (Approval → Work Order is covered separately in
 * WorkOrderFlowTest.)
 */
class SurveyToEstimateFlowTest extends FeatureTestCase
{
    public function test_survey_creates_survey_then_estimate_is_generated_from_it(): void
    {
        $this->actingAsSystemAdmin();

        $customer  = Customer::factory()->create();
        $equipment = EquipmentType::query()->first();
        $container = Container::factory()->create([
            'customer_id' => $customer->id,
            'status'      => 'in_yard',
        ]);

        $this->assertNotNull($equipment, 'Expected a seeded equipment type.');

        // ── Record a survey → creates the survey ──
        $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $container->id,
            'customer_id'  => $customer->id,
            'survey_type' => 'damage_survey',
            'priority'     => 'normal',
        ])->assertSessionHasNoErrors();

        $survey = Survey::where('container_id', $container->id)->latest('id')->first();
        $this->assertNotNull($survey, 'Survey was not created.');

        // ── Generate an estimate from the survey ──
        $create = $this->from(route('estimates.create', ['survey_id' => $survey->id]))
            ->post(route('estimates.store'), [
                'survey_id'        => $survey->id,
                'container_id'      => $container->id,
                'equipment_type_id' => $equipment->id,
                'customer_id'       => $customer->id,
                'estimate_date'     => now()->toDateString(),
                'valid_until'       => now()->addDays(30)->toDateString(),
                // Repair tariffs are natively USD; a USD estimate is legitimately
                // 1:1, whereas a foreign-currency estimate needs a real USD→x rate.
                'currency'          => 'USD',
                'exchange_rate'     => 1,
                'tax_applicable'    => 0,
                'priority'          => 'normal',
                'attach_pdf'        => 0,
                'attach_photos'     => 0,
                'line_items'        => [[
                    'component'       => 'Door panel',
                    'repeats'         => 1,
                    'measure_unit'    => 'nos',
                    'price_typed'     => 1,
                    'material_amount' => 500,
                ]],
            ]);

        $create->assertSessionHasNoErrors();
        $create->assertRedirect();

        $estimate = Estimate::where('survey_id', $survey->id)->latest('id')->first();
        $this->assertNotNull($estimate, 'Estimate was not created from the survey.');
        $this->assertSame('draft', $estimate->status);
        $this->assertSame($container->id, $estimate->container_id);
        $this->assertSame(1, $estimate->lineItems()->count());
        $this->assertGreaterThan(0, (float) $estimate->grand_total);
    }
}
