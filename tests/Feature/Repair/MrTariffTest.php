<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\MrCode;
use App\Models\MrTariffCustomerRate;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\MrTariffRule;
use App\Models\Survey;
use App\Models\WashingTariff;
use App\Services\MrTariffImporter;
use App\Services\MrTariffMatcher;
use Database\Seeders\WashingTariffSeeder;
use Tests\Support\FeatureTestCase;

/**
 * The yard's general tariff (database/data/mr-tariff), importing it, and
 * which of its items prices a damage (docs/estimate-iicl-plan.md, section
 * 12). How one item is priced: TariffRateCalculatorTest.
 */
class MrTariffTest extends FeatureTestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        $this->customer = Customer::factory()->create();
    }

    // ── The file ────────────────────────────────────────────────────────────

    public function test_the_yards_file_is_valid_and_complete(): void
    {
        $read = app(MrTariffImporter::class)->read(MrTariffImporter::defaultPath());

        $this->assertSame([], $read['errors']);
        $items = collect($read['items']);
        $flat  = $items->whereNotNull('flat_price');
        $this->assertCount(249, $items->whereNull('flat_price'), 'The workbook.');
        $this->assertSame(['33-10-04', 'IT-BA-15', 'RP-BG-09'], $items->where('is_active', false)->pluck('tariff_code')->sort()->values()->all(),
            'Only the second price of each pair is off.');
        $this->assertCount(15, $items->whereNull('flat_price')->where('is_default_price', true));

        // Reefer machinery is all defaults, only for reefers, on IICL combinations.
        $this->assertCount(77, $flat);
        $this->assertTrue($flat->every(fn ($i) => $i['is_default_price'] && $i['box_types'] === 'RF,RH' && $i['flat_price'] > 0 && $i['planned_hours'] > 0));
        $this->assertStringNotContainsString('REEFER-', implode(' ', $read['warnings']));
        $this->assertTrue($items->where('is_default_price', true)->every(fn ($i) => str_starts_with($i['notes'], 'Default: ')));

        $auto = $items->filter(fn ($i) => $i['is_active'] && $i['component_code_id'] && $i['repair_code_id']);
        $this->assertCount(172 + 77, $auto);

        // A whole floor must never price one floorboard.
        $floor = $items->firstWhere('tariff_code', '33-83-07');
        $this->assertNull($floor['component_code_id']);
        // "LIFT" is linear feet.
        $this->assertSame('lft', $items->firstWhere('tariff_code', 'GS-01-01')['unit_type']);
    }

    public function test_a_file_with_an_error_is_refused_whole(): void
    {
        $csv = implode(',', MrTariffImporter::COLUMNS) . "\n"
            . "A-1,straight,Good,GS,CMA,lft,,,,,active,,size,1,1,3\n"
            . "A-1,straight,Bad,GS,QQQ,lift,,,,,active,,size,1..0,1,3\n";
        $path = tempnam(sys_get_temp_dir(), 'mrt');
        file_put_contents($path, $csv);
        $before = MrTariffHeader::count();

        $this->artisan('mr-tariff:import', ['file' => $path, '--fix' => true])
            ->expectsOutputToContain('nothing can be imported')->assertFailed();
        $errors = implode(' ', app(MrTariffImporter::class)->read($path)['errors']);
        unlink($path);

        foreach (['"QQQ" is not an active', 'unit "lift"', '"1..0" is not a number', 'A-1 is used more than once', 'A-1 Bad: no price'] as $expected) {
            $this->assertStringContainsString($expected, $errors);
        }
        $this->assertSame($before, MrTariffHeader::count());
    }

    public function test_the_import_reports_first_then_replaces_without_deleting(): void
    {
        MrTariffHeader::query()->update(['import_hash' => null]);
        $old  = MrTariffHeader::whereNull('customer_id')->where('is_active', true)->firstOrFail();
        $used = $old->items()->firstOrFail();
        $rule = MrTariffRule::create(['mr_tariff_header_id' => $old->id, 'std_labor_hours' => 1, 'labor_rate' => 18]);
        $emptyOwn = $this->makeTariff(['customer_id' => $this->customer->id, 'name' => 'Empty']);
        $filledOwn = $this->makeTariff(['customer_id' => Customer::factory()->create()->id, 'name' => 'Filled']);
        $this->makeItem($filledOwn, 'CMA', 'GS');

        $this->artisan('mr-tariff:import')->expectsOutputToContain('Report only')->assertSuccessful();
        $this->assertTrue($old->fresh()->is_active);

        $this->artisan('mr-tariff:import', ['--fix' => true])->assertSuccessful();

        $new = MrTariffHeader::whereNull('customer_id')->where('is_active', true)->sole();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame(249 + 77, $new->items()->count());
        $this->assertEqualsWithDelta(3.50, (float) $new->labour_rate, 0.001);
        $this->assertTrue($new->labour_rate_is_default);
        $this->assertSame('USD', $new->currency);
        $this->assertTrue($new->charge_full_block);
        $this->assertFalse($emptyOwn->fresh()->is_active, 'It would price nothing.');
        $this->assertTrue($filledOwn->fresh()->is_active);
        $this->assertNotNull($used->fresh(), 'Old estimate lines still point to it.');
        $this->assertNotNull($rule->fresh());

        $this->artisan('mr-tariff:import', ['--fix' => true])->expectsOutputToContain('Already imported')->assertSuccessful();
        $this->assertSame(1, MrTariffHeader::whereNull('customer_id')->where('is_active', true)->count());
    }

    // ── Which item prices a damage ──────────────────────────────────────────

    public function test_the_location_chooses_between_rails(): void
    {
        $price = fn (string $location) => $this->importOne('RLA', 'DT', 'GS', 'lft', 1, 1, ['location_cedex' => $location]);

        $this->assertSame('GS-64-03', $this->itemCode($price('RH23')));   // top side rail
        $this->assertSame('GS-66-03', $this->itemCode($price('LG23')));   // bottom side rail
        $this->assertSame('GS-68-03', $this->itemCode($price('FH2N')));   // front header
        $this->assertSame('GS-69-03', $this->itemCode($price('DH2N')));   // door header

        // Straightening a top side rail, 1 ft: 1 h x 3.50 + 4.00.
        $this->assertEqualsWithDelta(7.50, $price('RH23')['unit_price'], 0.001);
    }

    public function test_a_face_alone_is_not_enough_to_choose_a_rail(): void
    {
        $line = $this->importOne('RLA', 'DT', 'GS', 'lft', 1, 1, ['location_code_id' => $this->code('location', 'R')]);

        $this->assertFalse($line['_tariff_matched']);
        $this->assertEqualsWithDelta(0, $line['unit_price'], 0.0001);
        $this->assertStringContainsString('row of the location', $line['_unit_note']);
        $this->assertStringContainsString('GS-64-03 TOP SIDE RAIL; GS-66-03 BOTTOM SIDE RAIL', $line['_unit_note']);
    }

    public function test_the_box_size_chooses_the_replacement_rail(): void
    {
        $this->assertSame('RP-65-03', $this->itemCode($this->importOne('RLA', 'DT', 'RP', 'nos', 1, null, ['location_cedex' => 'RHXX'], '40')));
        $this->assertSame('RP-64-03', $this->itemCode($this->importOne('RLA', 'DT', 'RP', 'nos', 1, null, ['location_cedex' => 'RHXX'], '20')));
        $this->assertFalse($this->importOne('RLA', 'DT', 'RP', 'nos', 1, null, ['location_cedex' => 'RHXX'], '45')['_tariff_matched']);
    }

    public function test_the_box_type_chooses_between_tarp_bow_and_roof_bow(): void
    {
        $this->assertSame('GS-05-08', $this->itemCode($this->importOne('RBO', 'DT', 'GS', 'nos', 1, null, [], '40', 'OT')));
        $this->assertSame('GS-44-08', $this->itemCode($this->importOne('RBO', 'DT', 'GS', 'nos', 1, null, [], '40', 'HC')));
    }

    public function test_two_items_that_fit_are_reported_unless_they_price_alike(): void
    {
        // Two extension plates with different insert prices, but the same weld prices.
        $insert = $this->importOne('HEP', 'HO', 'IT', 'sqft', 1, 1);
        $this->assertFalse($insert['_tariff_matched']);
        $this->assertStringContainsString('More than one tariff item fits', $insert['_unit_note']);

        $this->assertTrue($this->importOne('HEP', 'CK', 'WD', 'inches', 1, 3)['_tariff_matched']);
    }

    public function test_held_and_hand_picked_items_never_price_a_damage(): void
    {
        MrTariffItem::where('tariff_code', 'RP-10-04')->update(['is_active' => false]);
        $this->assertFalse($this->importOne('CFG', 'DT', 'RP', 'nos', 1, null)['_tariff_matched'], 'Both corner fitting prices are off.');
        $floor = $this->importOne('FPP', 'BR', 'RP', 'nos', 1, null);
        $this->assertFalse($floor['_tariff_matched']);
        $this->assertStringContainsString('no item for this component and repair', $floor['_unit_note']);
    }

    public function test_two_damages_of_one_size_are_priced_one_at_a_time(): void
    {
        // IT-01-01, 1 ft: 0.5 ft (1 h + 6) + one extra (0.25 h + 2.50) = 12.875 -> 4.38 + 8.50.
        $one = $this->importOne('CMA', 'DT', 'IT', 'lft', 1, 1);
        $two = $this->importOne('CMA', 'DT', 'IT', 'lft', 2, 1);

        $this->assertEqualsWithDelta(12.88, $one['labor_amount'] + $one['material_amount'], 0.001);
        $this->assertEqualsWithDelta(25.75, $two['labor_amount'] + $two['material_amount'], 0.001);
        $this->assertEqualsWithDelta(2, $two['qty'], 0.001);
        $this->assertEqualsWithDelta(25.75, $two['qty'] * $two['unit_price'], 0.01);
        // As one 2 ft damage: 1 h + 6, and three extras.
        $together = $this->importOne('CMA', 'DT', 'IT', 'lft', 1, 2);
        $this->assertEqualsWithDelta(19.63, $together['labor_amount'] + $together['material_amount'], 0.001);
    }

    public function test_feet_are_priced_by_an_inch_item_one_damage_at_a_time(): void
    {
        // WD-01-01: 6 in = 0.5 h + 2; each extra 6 in = 0.25 h + 1. 1 ft = 0.75 h + 3.
        $line = $this->importOne('CMA', 'CK', 'WD', 'lft', 2, 1);

        $this->assertSame('inches', $line['measure_unit']);
        $this->assertEqualsWithDelta(24, $line['qty'], 0.001);
        $this->assertEqualsWithDelta(1.5, $line['std_labor_hours'], 0.001);
        $this->assertEqualsWithDelta(6, $line['material_amount'], 0.001);
        $this->assertStringContainsString('Measured 2 LFT, priced as 24 IN', $line['_unit_note']);
    }

    // ── Labour rates ────────────────────────────────────────────────────────

    public function test_a_customers_rate_replaces_the_general_one(): void
    {
        $matcher = app(MrTariffMatcher::class);
        $general = $matcher->header($this->customer->id);
        $this->assertEqualsWithDelta(3.50, $matcher->labourRate($general, $this->customer->id), 0.001);

        $this->post(route('masters.mr-tariff.customer-rates.store'), [
            'rate_customer_id' => $this->customer->id, 'rate_per_hour' => '3.00',
        ])->assertSessionHasNoErrors();
        $line = $this->importOne('CMA', 'DT', 'GS', 'lft', 1, 1);
        $this->assertEqualsWithDelta(3.00, $line['labor_rate'], 0.001);
        $this->assertEqualsWithDelta(6.00, $line['unit_price'], 0.001);

        // Their own tariff's rate comes first.
        $own = $this->makeTariff(['customer_id' => $this->customer->id, 'labour_rate' => 9]);
        $this->makeItem($own, 'CMA', 'GS');
        $this->assertEqualsWithDelta(9, $matcher->labourRate($matcher->header($this->customer->id), $this->customer->id), 0.001);

        $this->delete(route('masters.mr-tariff.customer-rates.destroy', MrTariffCustomerRate::sole()))->assertRedirect();
        $this->assertSame(0, MrTariffCustomerRate::count());
    }

    public function test_without_a_labour_rate_nothing_with_hours_is_priced(): void
    {
        MrTariffHeader::query()->update(['labour_rate' => null]);
        $line = $this->importOne('CMA', 'DT', 'GS', 'lft', 1, 1);

        $this->assertFalse($line['_tariff_matched']);
        $this->assertEqualsWithDelta(0, $line['unit_price'] + $line['material_amount'], 0.0001);
        $this->assertStringContainsString('No labour rate is set', $line['_unit_note']);
    }

    public function test_amounts_follow_the_estimate_currency(): void
    {
        $line = $this->importOne('CMA', 'DT', 'GS', 'lft', 1, 1, [], '40', 'HC', '&currency=LKR&exchange_rate=300');

        $this->assertEqualsWithDelta(1050, $line['labor_rate'], 0.001);
        $this->assertEqualsWithDelta(1950, $line['unit_price'], 0.001);   // (3.50 + 3.00) x 300
    }

    // ── Which tariff ────────────────────────────────────────────────────────

    public function test_the_tariff_must_be_current_fit_the_box_and_have_items(): void
    {
        $matcher = app(MrTariffMatcher::class);
        $general = $matcher->header(null);

        $own = $this->makeTariff(['customer_id' => $this->customer->id, 'applicable_sizes' => ['20']]);
        $this->assertSame($general->id, $matcher->header($this->customer->id)->id, 'An empty tariff does not hide the general one.');

        $this->makeItem($own, 'CMA', 'GS');
        $this->assertSame(['20'], $own->fresh()->applicable_sizes);
        $this->assertSame($own->id, $matcher->header($this->customer->id, '20')->id);
        $this->assertSame($general->id, $matcher->header($this->customer->id, '40')->id);

        $own->update(['valid_from' => today()->addDay()]);
        $this->assertSame($general->id, $matcher->header($this->customer->id, '20')->id, 'Not started yet.');
    }

    // ── Screens ─────────────────────────────────────────────────────────────

    public function test_get_rate_lists_the_current_tariff_and_prices_like_the_import(): void
    {
        $this->makeItem($this->makeTariff(['is_active' => false]), 'CMA', 'GS', ['description' => 'CROSS MEMBER OLD']);

        $found = $this->getJson(route('masters.mr-tariff.item-search', ['q' => 'cross member', 'operation_type' => 'straight']))->assertOk();
        $this->assertSame(['GS-01-01'], $found->json('items.*.tariff_code'));
        $this->assertEqualsWithDelta(3.5, $found->json('labour_rate'), 0.001);
        $this->assertSame('0.5 = 1 h + 2.00 · 1 = 1 h + 3.00 · each extra 1 = 0.5 h + 1.00', $found->json('items.0.prices'));
        $this->assertSame([], $this->getJson(route('masters.mr-tariff.item-search', ['q' => '33-10-04']))->json('items'), 'Off.');

        $lookup = fn (array $q) => $this->getJson(route('masters.mr-tariff.rate-lookup', ['item_id' => $found->json('items.0.id')] + $q));
        $this->assertEqualsWithDelta(13, $lookup(['qty' => 1, 'repeats' => 2])->assertOk()->json('total'), 0.001);
        $this->assertEqualsWithDelta(8, $lookup(['qty' => 1, 'labor_rate' => 5])->json('total'), 0.001, 'A typed rate wins.');

        $hinges = MrTariffItem::where('tariff_code', 'RP-20-06')->firstOrFail();
        $this->getJson(route('masters.mr-tariff.rate-lookup', ['item_id' => $hinges->id, 'qty' => 1.5]))->assertStatus(422);
    }

    public function test_the_tariff_page_shows_prices_and_what_is_held(): void
    {
        $tariff = MrTariffHeader::whereNull('customer_id')->where('is_active', true)->firstOrFail();

        $this->get(route('masters.mr-tariff.show', $tariff))->assertOk()
            ->assertSee('LAMINATED S/H WOOD 12"WIDE')
            ->assertSee('Not used: RP-10-04 is the default for this repair')
            ->assertSee('Default prices (92)')
            ->assertSee('Confirm this default rate')
            ->assertSee('Only face L/R · row H')
            ->assertSee('Customer Labour Rates')
            ->assertDontSee('Rate Rules');

        $tariff->update(['labour_rate' => null]);
        $this->get(route('masters.mr-tariff.show', $tariff))->assertSee('No labour rate is set on this tariff');
    }

    public function test_the_header_saves_its_rate_block_choice_and_sizes(): void
    {
        $tariff = $this->makeTariff();
        $save = fn (array $data) => $this->patch(route('masters.mr-tariff.update', $tariff), $data + [
            'name' => 'Edited', 'valid_from' => '2026-01-01', 'currency' => 'USD',
        ]);

        $save(['labour_rate' => '3.75', 'charge_full_block' => '0', 'applicable_sizes' => ['20', '40']])->assertSessionHasNoErrors();
        $tariff->refresh();
        $this->assertEqualsWithDelta(3.75, (float) $tariff->labour_rate, 0.001);
        $this->assertFalse($tariff->charge_full_block);
        $this->assertSame(['20', '40'], $tariff->applicable_sizes);

        $save(['labour_rate' => '0'])->assertSessionHasErrors('labour_rate');
        $save(['labour_rate' => ''])->assertSessionHasNoErrors();
        $this->assertNull($tariff->fresh()->labour_rate);
    }

    public function test_items_and_prices_are_checked_when_saved(): void
    {
        $tariff = $this->makeTariff();
        $add = fn (array $data) => $this->post(route('masters.mr-tariff.items.store', $tariff), $data + [
            'operation_type' => 'replace', 'description' => 'Fan motor', 'unit_type' => 'nos',
        ]);

        $add(['location_faces' => 'l, r', 'location_rows' => 'h', 'flat_price' => '120', 'planned_hours' => '1.5'])->assertSessionHasNoErrors();
        $item = $tariff->items()->sole();
        $this->assertSame(['L,R', 'H', '120.00', '1.50'], [$item->location_faces, $item->location_rows, $item->flat_price, $item->planned_hours]);

        $add(['location_faces' => 'Q'])->assertSessionHasErrors('location_faces');
        $add(['unit_type' => 'lift'])->assertSessionHasErrors('unit_type');
        $add(['component_code_id' => $this->code('repair', 'GS')])->assertSessionHasErrors('component_code_id');

        $price = fn (array $data) => $this->post(route('masters.mr-tariff.items.slabs.store', [$tariff, $item]), $data + ['labor_hours' => 1, 'material_cost' => 2]);
        $price(['qty_from' => 1, 'is_additional' => 0])->assertSessionHasNoErrors();
        $price(['qty_from' => 1, 'is_additional' => 0])->assertSessionHasErrors('qty_from');
        $price(['qty_from' => 1, 'is_additional' => 1])->assertSessionHasNoErrors();
        $price(['qty_from' => 2, 'is_additional' => 1])->assertSessionHasErrors('qty_from');
        $price(['qty_from' => 0, 'is_additional' => 0])->assertSessionHasErrors('qty_from');

        $first = $item->slabs()->where('is_additional', false)->sole();
        $this->patch(route('masters.mr-tariff.items.slabs.update', [$tariff, $item, $first]), [
            'qty_from' => 1, 'is_additional' => 0, 'labor_hours' => 2, 'material_cost' => 2,
        ])->assertSessionHasNoErrors();
        $this->assertEqualsWithDelta(2, (float) $first->fresh()->labor_hours, 0.001);
    }

    // ── Default prices ──────────────────────────────────────────────────────

    public function test_a_default_price_is_used_and_said_to_be_one(): void
    {
        // Of the two corner fitting prices, RP-10-04: 2 = 6 h + 80.
        $line = $this->importOne('CFG', 'DT', 'RP', 'nos', 2, null);
        $this->assertSame('RP-10-04', $this->itemCode($line));
        $this->assertEqualsWithDelta(101.00, $line['labor_amount'] + $line['material_amount'], 0.001);
        $this->assertStringContainsString('Default price, not yet confirmed', $line['_unit_note']);

        $this->assertNull($this->importOne('CMA', 'DT', 'GS', 'lft', 1, 1)['_unit_note'], 'A workbook price has no note.');
    }

    public function test_reefer_machinery_has_a_flat_price_on_reefers_only(): void
    {
        $line = $this->importOne('MVS', 'BR', 'RP', 'nos', 2, null, [], '40', 'RH');
        $this->assertSame('REEFER-MVS-RP', $this->itemCode($line));
        $this->assertEqualsWithDelta(320, $line['qty'] * $line['unit_price'], 0.001);
        $this->assertEqualsWithDelta(5, $line['std_labor_hours'], 0.001, 'Planned, not charged.');
        $this->assertEqualsWithDelta(0, $line['labor_amount'], 0.001);

        $this->assertFalse($this->importOne('MVS', 'BR', 'RP', 'nos', 1, null, [], '40', 'HC')['_tariff_matched']);
    }

    public function test_changing_or_confirming_a_default_price_removes_the_mark(): void
    {
        $tariff = MrTariffHeader::whereNull('customer_id')->where('is_active', true)->firstOrFail();
        $find = fn (string $code) => $tariff->items()->where('tariff_code', $code)->firstOrFail();
        $save = fn (MrTariffItem $i, array $data) => $this->patch(route('masters.mr-tariff.items.update', [$tariff, $i]), $data + [
            'tariff_code' => $i->tariff_code, 'operation_type' => $i->operation_type, 'description' => $i->description, 'unit_type' => $i->unit_type,
            'component_code_id' => $i->component_code_id, 'repair_code_id' => $i->repair_code_id, 'box_types' => $i->box_types,
            'flat_price' => $i->flat_price, 'planned_hours' => $i->planned_hours, 'is_active' => 1,
        ])->assertSessionHasNoErrors();

        $motor = $find('REEFER-MVS-RP');
        $save($motor, ['notes' => 'Only a note']);
        $this->assertTrue($motor->fresh()->is_default_price);
        $save($motor, ['flat_price' => '175']);
        $this->assertFalse($motor->fresh()->is_default_price);

        $fan = $find('REEFER-FVN-RP');
        $save($fan, ['confirm_price' => 1]);
        $this->assertFalse($fan->fresh()->is_default_price);

        $fitting = $find('RP-10-04');
        $first = $fitting->slabs()->where('is_additional', false)->sole();
        $price = fn (array $data) => $this->patch(route('masters.mr-tariff.items.slabs.update', [$tariff, $fitting, $first]), $data + [
            'qty_from' => 1, 'is_additional' => 0, 'labor_hours' => 3, 'material_cost' => 40,
        ])->assertSessionHasNoErrors();
        $price([]);
        $this->assertTrue($fitting->fresh()->is_default_price, 'Saved unchanged.');
        $price(['labor_hours' => 4.5]);
        $this->assertFalse($fitting->fresh()->is_default_price);
    }

    public function test_the_default_labour_rate_is_flagged_until_changed_or_confirmed(): void
    {
        $matcher = app(MrTariffMatcher::class);
        $tariff  = MrTariffHeader::whereNull('customer_id')->where('is_active', true)->firstOrFail();
        $flagged = fn () => $matcher->usesDefaultLabourRate($tariff->fresh(), $this->customer->id);
        $save    = fn (array $data) => $this->patch(route('masters.mr-tariff.update', $tariff), $data + [
            'name' => $tariff->name, 'valid_from' => '2024-01-01', 'currency' => 'USD', 'charge_full_block' => 1, 'labour_rate' => '3.50',
        ])->assertSessionHasNoErrors();

        $save([]);
        $this->assertTrue($flagged(), 'Saved unchanged.');

        MrTariffCustomerRate::create(['customer_id' => $this->customer->id, 'rate_code' => 'LR', 'rate_per_hour' => 4]);
        $this->assertFalse($flagged(), 'This customer has an agreed rate.');
        MrTariffCustomerRate::query()->delete();

        $save(['confirm_labour_rate' => 1]);
        $this->assertFalse($flagged());
        $tariff->update(['labour_rate_is_default' => true]);
        $save(['labour_rate' => '4.00']);
        $this->assertFalse($flagged());
    }

    public function test_the_washing_seeder_adds_what_is_missing_and_changes_nothing(): void
    {
        WashingTariff::query()->delete();
        $own = WashingTariff::create(['wash_scope' => 'internal', 'wash_type' => 'standard', 'container_size' => '20',
            'rate' => 7, 'currency' => 'USD', 'is_active' => false]);
        WashingTariff::create(['wash_scope' => 'external', 'wash_type' => 'steam', 'container_size' => null,
            'rate' => 12, 'currency' => 'USD', 'is_active' => true]);

        $this->seed(WashingTariffSeeder::class);
        $this->seed(WashingTariffSeeder::class);

        $this->assertSame(['7.00', false], [$own->fresh()->rate, $own->fresh()->is_active]);
        $this->assertSame(2 * 9 - 3 + 1, WashingTariff::count(), 'Nothing twice, and no sizes over the all-sizes steam rate.');
        $this->assertSame('10.00', WashingTariff::resolve(null, 'internal', 'standard', '40')->rate);
        $this->assertSame('20.00', WashingTariff::resolve(null, 'internal', 'steam', '20')->rate);
        $this->assertSame('12.00', WashingTariff::resolve(null, 'external', 'steam', '40')->rate);
    }

    /** An imported line saves as it came: its breakdown agrees with its price (ChecksEstimateLines). */
    public function test_an_imported_line_saves_on_an_estimate(): void
    {
        $line = $this->importOne('CMA', 'DT', 'IT', 'lft', 3, 1.3);
        $survey = Damage::findOrFail($line['damage_id'])->survey;

        $this->post(route('estimates.store'), [
            'survey_id' => $survey->id, 'container_id' => $survey->container_id, 'container_no' => $survey->container_no,
            'customer_id' => $this->customer->id, 'estimate_date' => today()->toDateString(),
            'valid_until' => today()->addMonth()->toDateString(), 'currency' => 'USD', 'exchange_rate' => 1, 'priority' => 'normal',
            'line_items' => [array_filter($line, fn ($v, $k) => $k[0] !== '_' && $v !== null, ARRAY_FILTER_USE_BOTH)],
        ])->assertSessionHasNoErrors();

        $saved = Estimate::latest('id')->firstOrFail()->lineItems()->sole();
        $this->assertSame($line['mr_tariff_item_id'], $saved->mr_tariff_item_id);
        $this->assertEqualsWithDelta($line['labor_amount'] + $line['material_amount'], (float) $saved->labor_amount + (float) $saved->material_amount, 0.001);
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function code(string $type, string $code): int
    {
        return (int) MrCode::where('type', $type)->where('code', $code)->valueOrFail('id');
    }

    private function itemCode(array $line): ?string
    {
        $this->assertTrue($line['_tariff_matched'], (string) $line['_unit_note']);

        return MrTariffItem::find($line['mr_tariff_item_id'])?->tariff_code;
    }

    private function makeTariff(array $attributes = []): MrTariffHeader
    {
        return MrTariffHeader::create($attributes + [
            'name' => 'Test tariff', 'valid_from' => '2026-01-01', 'currency' => 'USD', 'is_active' => true,
        ]);
    }

    private function makeItem(MrTariffHeader $tariff, string $component, string $repair, array $attributes = []): MrTariffItem
    {
        $item = $tariff->items()->create($attributes + [
            'operation_type' => 'straight', 'description' => 'Test item', 'unit_type' => 'lft', 'is_active' => true,
            'component_code_id' => $this->code('component', $component), 'repair_code_id' => $this->code('repair', $repair),
        ]);
        $item->slabs()->create(['slab_label' => '1', 'qty_from' => 1, 'is_additional' => false, 'labor_hours' => 1, 'material_cost' => 1]);

        return $item;
    }

    private function importOne(string $component, string $damage, string $repair, string $unit, int $repeats, ?float $size,
        array $extra = [], string $boxSize = '40', string $boxType = 'HC', string $query = '&currency=USD&exchange_rate=1'): array
    {
        $container = Container::factory()->create([
            'customer_id' => $this->customer->id, 'size' => $boxSize, 'type_code' => $boxType, 'equipment_type_id' => null,
        ]);
        $survey = Survey::create([
            'survey_no' => 'SRV-' . uniqid(), 'container_id' => $container->id, 'container_no' => $container->container_no,
            'size' => $boxSize, 'type_code' => $boxType, 'customer_id' => $this->customer->id,
            'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
        Damage::create($extra + [
            'survey_id' => $survey->id, 'severity' => 'moderate',
            'component_code_id' => $this->code('component', $component), 'damage_code_id' => $this->code('damage', $damage),
            'repair_code_id' => $this->code('repair', $repair),
            'measure_unit' => $unit, 'repeats' => $repeats, 'size' => $size, 'quantity' => $repeats * ($size ?? 1),
        ]);

        return $this->getJson(route('estimates.import-damages', $survey) . "?container_size={$boxSize}{$query}")
            ->assertOk()->json('lines.0');
    }
}
