<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\MrCode;
use App\Models\MrTariffCustomerRate;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\MrTariffRule;
use App\Models\MrTariffSlab;
use App\Models\Survey;
use Tests\Support\FeatureTestCase;

/**
 * The surveyor chooses how a damage is measured (Pieces, Linear ft, Inches,
 * Sq ft) and enters the figure as the quantity; the estimate prices that
 * quantity in the tariff's unit (App\Support\MeasureUnit, MrTariffMatcher).
 *
 * The customer's own tariff below:
 *   FPP floorboard × RP replace  slab item per SQFT: base 1 sqft = 1 h + 10.00,
 *                                each additional sqft = 0.5 h + 5.00; labour 20/h
 *   PAA panel × GS straighten    rule per INCH: 2.00 an inch
 *   CMA crossmember × GS         rule per SQFT
 *   RLA rail × GS                rule per piece: 1 h × 18 + 5 ancillary, min 30
 */
class SurveyMeasureTest extends FeatureTestCase
{
    private Customer $customer;
    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();

        $this->customer  = Customer::factory()->create();
        $this->container = Container::factory()->create([
            'customer_id' => $this->customer->id, 'status' => 'in_yard', 'size' => '40', 'type_code' => 'HC',
        ]);

        $header = MrTariffHeader::create([
            'customer_id' => $this->customer->id, 'name' => 'Measure test tariff',
            'valid_from' => '2026-01-01', 'currency' => 'USD', 'is_active' => true,
        ]);
        MrTariffCustomerRate::create(['customer_id' => $this->customer->id, 'rate_code' => 'LR', 'rate_per_hour' => 20]);

        $item = MrTariffItem::create([
            'mr_tariff_header_id' => $header->id, 'tariff_code' => 'FPP-RP', 'operation_type' => 'replace',
            'description' => 'Replace floorboard', 'component_code_id' => $this->code('component', 'FPP'),
            'repair_code_id' => $this->code('repair', 'RP'), 'unit_type' => 'sqft', 'is_active' => true,
        ]);
        MrTariffSlab::create(['mr_tariff_item_id' => $item->id, 'slab_label' => 'Up to 1 sqft', 'qty_from' => 1,
            'is_additional' => false, 'labor_hours' => 1, 'material_cost' => 10, 'sort_order' => 1]);
        MrTariffSlab::create(['mr_tariff_item_id' => $item->id, 'slab_label' => 'Each additional sqft', 'qty_from' => 1,
            'is_additional' => true, 'labor_hours' => 0.5, 'material_cost' => 5, 'sort_order' => 2]);

        $rule = fn (string $comp, string $unit, array $amounts) => MrTariffRule::create($amounts + [
            'mr_tariff_header_id' => $header->id, 'component_code_id' => $this->code('component', $comp),
            'repair_code_id' => $this->code('repair', 'GS'), 'unit_type' => $unit,
            'std_labor_hours' => 0, 'labor_rate' => 0, 'material_qty' => 0, 'material_rate' => 0, 'ancillary' => 0,
        ]);
        $rule('PAA', 'inches', ['material_qty' => 1, 'material_rate' => 2]);
        $rule('CMA', 'sqft', ['material_qty' => 1, 'material_rate' => 4]);
        $rule('RLA', 'nos', ['std_labor_hours' => 1, 'labor_rate' => 18, 'ancillary' => 5, 'min_charge' => 30]);
    }

    // ── The survey ──────────────────────────────────────────────────────────

    public function test_a_damage_is_saved_with_its_measure_and_figure(): void
    {
        $this->postSurvey(['measure_unit' => 'lft', 'quantity' => '2.4'])->assertSessionHasNoErrors();

        $damage = Damage::latest('id')->firstOrFail();
        $this->assertSame('lft', $damage->measure_unit);
        $this->assertEqualsWithDelta(2.4, (float) $damage->quantity, 0.001);
        $this->assertNull($damage->dim_length, 'Length × width is no longer recorded.');
    }

    public function test_half_inches_are_accepted_and_other_fractions_refused(): void
    {
        $this->postSurvey(['measure_unit' => 'inches', 'quantity' => '4.5'])->assertSessionHasNoErrors();
        $this->postSurvey(['measure_unit' => 'inches', 'quantity' => '4.3'])->assertSessionHasErrors('damages.0.quantity');
    }

    public function test_pieces_are_whole_numbers(): void
    {
        $this->postSurvey(['measure_unit' => 'nos', 'quantity' => '1.5'])->assertSessionHasErrors('damages.0.quantity');
        $this->postSurvey(['measure_unit' => 'nos', 'quantity' => '2'])->assertSessionHasNoErrors();
    }

    public function test_the_tariff_suggests_the_measure(): void
    {
        $hint = fn (string $comp, string $rep) => $this->getJson(route('surveys.measure-hint', [
            'component_code_id' => $this->code('component', $comp),
            'repair_code_id'    => $this->code('repair', $rep),
            'customer_id'       => $this->customer->id,
        ]))->assertOk()->json('unit');

        $this->assertSame('sqft', $hint('FPP', 'RP'), 'The slab item is priced per square foot.');
        $this->assertSame('inches', $hint('PAA', 'GS'));
        $this->assertNull($hint('HGA', 'RP'), 'No tariff, no suggestion.');
    }

    // ── The estimate ────────────────────────────────────────────────────────

    /** The bug this replaces: the slab total used to be stored as the unit price and charged qty times. */
    public function test_a_slab_priced_line_charges_the_slab_total_once(): void
    {
        $line = $this->importOne('FPP', 'RP', 'sqft', 10);

        // 1 h + 10.00, plus 9 × (0.5 h + 5.00) = 5.5 h × 20 + 55.00 = 165.00
        $this->assertEqualsWithDelta(10, $line['qty'], 0.0001);
        $this->assertSame('sqft', $line['measure_unit']);
        $this->assertEqualsWithDelta(165.00, $line['qty'] * $line['unit_price'], 0.01);
        $this->assertEqualsWithDelta(165.00, $line['labor_amount'] + $line['material_amount'] + $line['ancillary_amount'], 0.01);
        $this->assertNotNull($line['mr_tariff_item_id']);
    }

    public function test_linear_feet_are_priced_by_an_inch_tariff(): void
    {
        $line = $this->importOne('PAA', 'GS', 'lft', 2);

        $this->assertSame('inches', $line['measure_unit']);
        $this->assertEqualsWithDelta(24, $line['qty'], 0.0001);
        $this->assertEqualsWithDelta(48.00, $line['qty'] * $line['unit_price'], 0.01);
        $this->assertStringContainsString('Measured 2 LFT, priced as 24 IN', $line['_unit_note']);
    }

    public function test_a_unit_mismatch_is_flagged_not_guessed(): void
    {
        $line = $this->importOne('CMA', 'GS', 'lft', 3);

        $this->assertEqualsWithDelta(0, $line['unit_price'], 0.0001);
        $this->assertFalse($line['_tariff_matched']);
        $this->assertStringContainsString('priced per SQFT', $line['_unit_note']);
    }

    public function test_a_rule_line_breakdown_adds_up_to_the_line_total(): void
    {
        $line = $this->importOne('RLA', 'GS', 'nos', 3);

        // 18 + 5 = 23 a piece, raised to the 30.00 minimum; 3 pieces = 90.00.
        $this->assertEqualsWithDelta(30.00, $line['unit_price'], 0.001);
        $this->assertEqualsWithDelta(90.00, $line['labor_amount'] + $line['material_amount'] + $line['ancillary_amount'], 0.01);
        $this->assertEqualsWithDelta(54.00, $line['labor_amount'], 0.01, '3 h × 18');
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function postSurvey(array $damage): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $this->container->id,
            'customer_id'  => $this->customer->id,
            'survey_type'  => 'damage_survey',
            'priority'     => 'normal',
            'damages'      => [array_merge([
                'location_code_id'  => $this->code('location', 'B'),
                'component_code_id' => $this->code('component', 'FPP'),
                'damage_code_id'    => $this->code('damage', 'BR'),
                'repair_code_id'    => $this->code('repair', 'RP'),
                'severity'          => 'moderate',
            ], $damage)],
        ]);
    }

    private function importOne(string $comp, string $rep, string $measure, float $qty): array
    {
        $survey = Survey::create([
            'survey_no' => 'SRV-M' . substr(uniqid(), -6), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->customer->id, 'survey_type' => 'damage_survey',
            'status' => 'open', 'priority' => 'normal',
        ]);
        Damage::create([
            'survey_id' => $survey->id, 'component_code_id' => $this->code('component', $comp),
            'damage_code_id' => $this->code('damage', 'DT'), 'repair_code_id' => $this->code('repair', $rep),
            'severity' => 'moderate', 'measure_unit' => $measure, 'quantity' => $qty,
        ]);

        $res = $this->getJson(route('estimates.import-damages', $survey) . '?container_size=40&currency=USD&exchange_rate=1')->assertOk();

        return collect($res->json('lines'))->firstWhere('component_code_id', $this->code('component', $comp));
    }

    private function code(string $type, string $code): ?int
    {
        return MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
