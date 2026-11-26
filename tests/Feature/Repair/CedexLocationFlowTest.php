<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\MrCode;
use App\Models\RepairCategory;
use App\Models\RepairInvoice;
use App\Models\Survey;
use App\Models\WorkOrder;
use Tests\Support\FeatureTestCase;

/**
 * The four-character ISO 9897 location (location_cedex, Phase 3 of
 * docs/mr-cedex-plan.md): typed on the survey, checked against the box's
 * length, its face kept in location_code_id, and copied survey -> estimate
 * -> work order -> repair invoice.
 */
class CedexLocationFlowTest extends FeatureTestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        $this->customer = Customer::factory()->create();
    }

    public function test_a_survey_damage_keeps_its_location_and_face(): void
    {
        $box = $this->box('40');
        $this->postSurvey($box, 'rb23')->assertSessionHasNoErrors();

        $dmg = Damage::latest('id')->firstOrFail();
        $this->assertSame('RB23', $dmg->location_cedex, 'Stored tidied.');
        $this->assertSame($this->code('location', 'R'), $dmg->location_code_id, 'The face, for face-based rules.');
        $this->assertStringStartsWith('RB23/PAA/', $dmg->cedex_code);
        $this->assertSame('Right side · bottom half · sections 2-3', $dmg->cedexLocationLabel());

        $this->get(route('surveys.show', $dmg->survey_id))->assertOk()
            ->assertSee('RB23')->assertSee('Right side · bottom half · sections 2-3');
    }

    public function test_sections_follow_the_box_length(): void
    {
        $this->postSurvey($this->box('20'), 'RB6N')->assertSessionHasErrors('damages.0.location_cedex');
        $this->postSurvey($this->box('20'), 'RB5N')->assertSessionHasNoErrors();
        $this->postSurvey($this->box('40'), 'RB6N')->assertSessionHasNoErrors();
        $this->postSurvey($this->box('40'), 'RR2N')->assertSessionHasErrors('damages.0.location_cedex');
    }

    public function test_a_damage_with_only_a_face_reads_as_the_whole_face(): void
    {
        $this->postSurvey($this->box('40'), null, ['location_code_id' => $this->code('location', 'B')])->assertSessionHasNoErrors();

        $dmg = Damage::latest('id')->firstOrFail();
        $this->assertNull($dmg->location_cedex);
        $this->assertSame('BXXX', $dmg->cedexLocation());
        $this->assertStringStartsWith('BXXX/', $dmg->cedex_code);
    }

    public function test_the_face_alone_is_saved_as_the_face_only(): void
    {
        $this->postSurvey($this->box('40'), 'r')->assertSessionHasNoErrors();

        $dmg = Damage::latest('id')->firstOrFail();
        $this->assertNull($dmg->location_cedex, 'No row or section was given.');
        $this->assertSame($this->code('location', 'R'), $dmg->location_code_id);
        $this->assertSame('RXXX', $dmg->cedexLocation(), 'Read as the whole face.');

        $this->get(route('surveys.edit', $dmg->survey_id))->assertOk()
            ->assertSee('name="damages[0][location_cedex]" value="R"', false);

        $this->postSurvey($this->box('40'), 'Q')->assertSessionHasErrors('damages.0.location_cedex');
        $this->postSurvey($this->box('40'), 'RB')->assertSessionHasErrors('damages.0.location_cedex');
    }

    public function test_the_estimate_import_carries_the_location(): void
    {
        $this->postSurvey($this->box('40'), 'TX9N')->assertSessionHasNoErrors();
        $survey = Survey::latest('id')->firstOrFail();

        $line = $this->getJson(route('estimates.import-damages', $survey) . '?container_size=40&currency=USD&exchange_rate=1')
            ->assertOk()->json('lines.0');
        $this->assertSame('TX9N', $line['location_cedex']);
        $this->assertStringContainsString('Roof · both halves · section 9', $line['_location']);
    }

    public function test_the_work_order_and_repair_invoice_copy_the_location(): void
    {
        $this->openAccountingPeriodForToday();
        $estimate = Estimate::where('status', 'approved')->with('lineItems')->first();
        $this->assertNotNull($estimate, 'Expected a seeded approved estimate.');
        $category = RepairCategory::query()->firstOrFail();
        $estimate->lineItems()->update(['repair_category_id' => $category->id, 'location_cedex' => 'LG45',
            'location_code_id' => $this->code('location', 'L')]);

        $this->post(route('work-orders.store'), [
            'estimate_id' => $estimate->id, 'repair_category_id' => $category->id, 'priority' => 'normal',
        ])->assertSessionHasNoErrors();
        $wo = WorkOrder::where('estimate_id', $estimate->id)->latest('id')->firstOrFail();
        $this->assertSame(['LG45'], $wo->lines()->pluck('location_cedex')->unique()->values()->all());

        $this->post(route('repair-invoices.store'), ['estimate_id' => $estimate->id])->assertSessionHasNoErrors();
        $invoice = RepairInvoice::where('estimate_id', $estimate->id)->latest('id')->firstOrFail();
        $this->assertContains('LG45', $invoice->lines()->pluck('location_cedex')->all());
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function box(string $size): Container
    {
        return Container::factory()->create([
            'customer_id' => $this->customer->id, 'status' => 'in_yard', 'size' => $size, 'type_code' => 'GP',
        ]);
    }

    private function postSurvey(Container $box, ?string $location, array $extra = []): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $box->id,
            'customer_id'  => $this->customer->id,
            'survey_type'  => 'damage_survey',
            'priority'     => 'normal',
            'damages'      => [$extra + [
                'location_cedex'    => $location,
                'component_code_id' => $this->code('component', 'PAA'),
                'damage_code_id'    => $this->code('damage', 'DT'),
                'repair_code_id'    => $this->code('repair', 'GS'),
                'severity'          => 'moderate',
            ]],
        ]);
    }

    private function code(string $type, string $code): ?int
    {
        return MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
