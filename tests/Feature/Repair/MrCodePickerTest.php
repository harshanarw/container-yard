<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Models\Survey;
use App\Services\MrCodes\MrCodeCatalog;
use Tests\Support\FeatureTestCase;

/**
 * The M&R code pickers (docs/mr-cedex-plan.md, Phase 4): codes from the
 * box's IICL family, searched by code or name in that family's wording,
 * narrowed to IICL's combinations, warned (never refused) outside them, and
 * a one-line quick entry.
 *
 * IICL dry van: panel PAA dented DT may be straightened GS, IT, PT, RP or SN.
 */
class MrCodePickerTest extends FeatureTestCase
{
    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        $this->customer = Customer::factory()->create();
    }

    public function test_the_box_equipment_type_decides_the_family(): void
    {
        $f = fn (string $type) => app(MrCodeCatalog::class)->families($this->box('40', $type));

        $this->assertSame(['RB', 'RM'], $f('RF'));
        $this->assertSame(['RB', 'RM'], $f('RH'));
        $this->assertSame(['DV', 'OT'], $f('OT'), 'The IICL open-top list is only the open-top parts; walls and floor are dry van.');
        $this->assertSame(['DV'], $f('GP'));
        $this->assertSame(['DV'], $f('HC'));
        $this->assertSame([], $f('FR'), 'No IICL family for a flat rack: every code.');
    }

    public function test_a_code_reads_in_its_family_wording(): void
    {
        $dry    = $this->search('component', $this->box('40', 'GP'), 'PAA');
        $reefer = $this->search('component', $this->box('40', 'RF'), 'PAA');

        $this->assertSame('Panel Assembly', $dry['results'][0]['name']);
        $this->assertSame('Subfloor', $reefer['results'][0]['name']);
        $this->assertSame('Box', $reefer['results'][0]['group'], 'A reefer splits box from machinery.');
        $this->assertSame('dry van', strtolower($dry['family']));
    }

    public function test_search_finds_by_code_or_name_and_stays_in_the_family(): void
    {
        $byName = collect($this->search('component', $this->box('40', 'GP'), 'panel')['results'])->pluck('code');
        $this->assertContains('PAA', $byName->all());

        $dryCodes = collect($this->search('component', $this->box('40', 'GP'), 'AMS')['results'])->pluck('code');
        $this->assertNotContains('AMS', $dryCodes->all(), 'The ambient sensor is reefer machinery only.');
        $reefer = collect($this->search('component', $this->box('40', 'RF'), 'AMS')['results'])->firstWhere('code', 'AMS');
        $this->assertNotNull($reefer);
        $this->assertSame('Machinery', $reefer['group']);
    }

    public function test_the_component_narrows_damage_and_repair(): void
    {
        $box = $this->box('40', 'GP');
        $dmg = $this->search('damage', $box, '', ['component_id' => $this->code('component', 'PAA')]);
        $this->assertTrue($dmg['narrowed']);
        $this->assertSame('Allowed by IICL', $dmg['results'][0]['text']);
        $this->assertContains('DT', collect($dmg['results'][0]['children'])->pluck('code')->all());

        $rep = $this->search('repair', $box, '', ['component_id' => $this->code('component', 'PAA'), 'damage_id' => $this->code('damage', 'DT')]);
        $allowed = collect($rep['results'][0]['children'])->pluck('code')->sort()->values()->all();
        $this->assertSame(['GS', 'IT', 'PT', 'RP', 'SN'], $allowed);
        $this->assertFalse($rep['results'][1]['children'][0]['allowed'], 'The rest stay pickable, marked.');
    }

    public function test_a_combination_outside_iicl_is_warned_on_the_row_and_on_save(): void
    {
        $box = $this->box('40', 'GP');
        $odd = $this->oddRepair();

        $check = fn (string $rep) => $this->getJson(route('surveys.codes.check', [
            'container_id' => $box->id, 'component_id' => $this->code('component', 'PAA'),
            'damage_id' => $this->code('damage', 'DT'), 'repair_id' => $rep,
        ]))->assertOk()->json();
        $this->assertFalse($check($this->code('repair', 'GS'))['outside']);
        $this->assertTrue($check($odd)['outside']);

        $this->postSurvey($box, $this->code('repair', 'GS'))->assertSessionHasNoErrors()->assertSessionMissing('warning');
        $this->postSurvey($box, $odd)->assertSessionHasNoErrors()->assertSessionHas('warning');
        $this->assertSame(2, Damage::whereIn('survey_id', Survey::where('container_id', $box->id)->pluck('id'))->count(), 'Saved, not refused.');
    }

    public function test_quick_entry_reads_a_whole_row(): void
    {
        $box = $this->box('40', 'GP');
        $row = $this->getJson(route('surveys.codes.quick', ['container_id' => $box->id, 'line' => 'rb23 paa dt gs 2 lft']))->assertOk()->json();

        $this->assertSame([], $row['errors']);
        $this->assertSame('RB23', $row['location_cedex']);
        $this->assertSame($this->code('component', 'PAA'), $row['component']['id']);
        $this->assertSame($this->code('damage', 'DT'), $row['damage']['id']);
        $this->assertSame($this->code('repair', 'GS'), $row['repair']['id']);
        $this->assertSame([1, 2.0], [$row['repeats'], (float) $row['size']], 'One of 2 ft.');
        $this->assertSame('lft', $row['measure_unit']);
        $this->assertFalse($row['outside']);

        $short = $this->getJson(route('surveys.codes.quick', ['container_id' => $this->box('20', 'GP')->id, 'line' => 'RB6N PAA ZZ']))->json();
        $this->assertCount(2, $short['errors'], 'Section 6 on a 20\', and ZZ is no damage code.');
        $this->assertSame($this->code('component', 'PAA'), $short['component']['id'], 'What was read is kept.');
        $face = $this->getJson(route('surveys.codes.quick', ['container_id' => $box->id, 'line' => 'r paa dt gs']))->json();
        $this->assertSame([], $face['errors']);
        $this->assertSame('R', $face['location_cedex'], 'The face alone is a location.');
        $this->assertSame($this->code('component', 'PAA'), $face['component']['id']);
    }

    public function test_quick_entry_reads_the_number_and_the_size(): void
    {
        $box  = $this->box('40', 'GP');
        $read = function (string $end) use ($box) {
            $row = $this->getJson(route('surveys.codes.quick', ['container_id' => $box->id, 'line' => 'paa dt gs ' . $end]))->assertOk()->json();

            return [$row['repeats'], $row['size'], $row['measure_unit'], count($row['errors'])];
        };

        $this->assertEquals([2, 3, 'lft', 0], $read('2x3 lft'));
        $this->assertEquals([2, 4.5, 'sqft', 0], $read('2 x 4.5 sqft'));
        $this->assertEquals([1, 4.5, 'inches', 0], $read('4.5in'));
        $this->assertEquals([3, null, 'nos', 0], $read('3'), 'A number alone is pieces.');
        $this->assertEquals([3, null, 'nos', 0], $read('3 pcs'));
        $this->assertEquals([null, null, null, 1], $read('2x3'), 'A size needs its unit.');
        $this->assertSame(1, $read('1.5 pcs')[3], 'Pieces are whole numbers.');
    }

    public function test_the_edit_screen_shows_saved_codes_in_family_wording(): void
    {
        $box = $this->box('40', 'RF');
        $this->postSurvey($box, $this->code('repair', 'GS'))->assertSessionHasNoErrors();
        $survey = Survey::where('container_id', $box->id)->latest('id')->firstOrFail();

        $this->get(route('surveys.edit', $survey))->assertOk()
            ->assertSee('data-name="Subfloor"', false)
            ->assertSee('data-mr-type="component"', false);
    }

    public function test_the_catalog_gives_the_screen_the_box_codes_and_combinations_in_one_go(): void
    {
        $dry = $this->getJson(route('surveys.codes.catalog', ['container_id' => $this->box('40', 'GP')->id]))->assertOk()->json();

        $this->assertSame('Dry van', $dry['family']);
        $this->assertContains('PAA', collect($dry['component'])->pluck('code')->all());
        $this->assertNotContains('AMS', collect($dry['component'])->pluck('code')->all(), 'Reefer machinery is not offered on a dry box.');
        $paaDt = collect($dry['combos'])->filter(fn ($c) => $c[0] === $this->code('component', 'PAA') && $c[1] === $this->code('damage', 'DT'))
            ->map(fn ($c) => MrCode::find($c[2])->code)->sort()->values()->all();
        $this->assertSame(['GS', 'IT', 'PT', 'RP', 'SN'], $paaDt, 'The same combinations the server narrows with.');

        $reefer = $this->getJson(route('surveys.codes.catalog', ['container_id' => $this->box('40', 'RF')->id]))->json();
        $this->assertSame('Subfloor', collect($reefer['component'])->firstWhere('code', 'PAA')['name']);
    }

    // ── Pull From Rules ─────────────────────────────────────────────────────

    public function test_rules_offered_are_the_ones_iicl_lists_for_the_box(): void
    {
        $dry    = $this->rules($this->box('40', 'GP'));
        $reefer = $this->rules($this->box('40', 'RF'));

        $this->assertSame(MrCodeCombination::where('family', 'DV')->count(), $dry['total'], 'A dry van: its IICL rules.');
        $this->assertGreaterThan(0, $dry['hidden'], 'The reefer-only rules are left out.');
        $this->assertGreaterThan(0, $reefer['hidden'], 'A reefer leaves out the dry-van-only rules.');
        $this->assertGreaterThan($dry['total'], $reefer['total'], 'Reefer box and machinery rules (Phase 6).');
        $this->assertTrue(collect($reefer['rules'])->every(fn ($r) => $r['fits'] === true));
        $this->assertTrue(collect($dry['rules'])->every(fn ($r) => $r['fits'] === true));

        $all = $this->rules($this->box('40', 'RF'), ['show_all' => 1]);
        $this->assertSame(\App\Models\DamageAssessmentRule::active()->count(), $all['total']);
        $this->assertTrue(collect($all['rules'])->contains(fn ($r) => $r['fits'] === false), 'The rest, marked.');
    }

    public function test_rules_are_found_word_by_word_and_read_in_the_family_wording(): void
    {
        $found = collect($this->rules($this->box('40', 'RF'), ['q' => 'PAA DT'])['rules']);

        $this->assertNotEmpty($found);
        $this->assertTrue($found->every(fn ($r) => $r['component_code'] === 'PAA' && $r['damage_code'] === 'DT'));
        $this->assertSame('Subfloor', $found->first()['component_name']);
    }

    public function test_the_cedex_filter_reads_codes_by_position(): void
    {
        $box  = $this->box('40', 'GP');
        $only = fn (string $cedex) => collect($this->rules($box, ['cedex' => $cedex])['rules']);

        $exact = $only('flb bn rp');
        $this->assertNotEmpty($exact);
        $this->assertTrue($exact->every(fn ($r) => [$r['component_code'], $r['damage_code'], $r['repair_code']] === ['FLB', 'BN', 'RP']));

        $anyComponent = $only('* BN RP');
        $this->assertGreaterThan($exact->count(), $anyComponent->count());
        $this->assertTrue($anyComponent->every(fn ($r) => $r['damage_code'] === 'BN' && $r['repair_code'] === 'RP'));

        $floor = $only('BXXX FLB');
        $this->assertNotEmpty($floor);
        $this->assertTrue($floor->every(fn ($r) => $r['component_code'] === 'FLB' && in_array($r['location_code'], ['B', null], true)),
            'Face B, or a rule for any location.');

        // By position, not inside names ("Ta-rp-aulin"): a lone RP is the component slot.
        $this->assertStringContainsString('RP is not a component code', $this->rules($box, ['cedex' => 'RP'])['cedex_error']);
        $bad = $this->rules($box, ['cedex' => 'FLB ZZ']);
        $this->assertSame([], $bad['rules']);
        $this->assertStringContainsString('ZZ is not a damage code', $bad['cedex_error']);
    }

    public function test_the_rule_list_loads_once_with_fit_and_family_wording(): void
    {
        $dry    = $this->getJson(route('surveys.codes.rules', ['container_id' => $this->box('40', 'GP')->id]))->assertOk()->json();
        $reefer = $this->getJson(route('surveys.codes.rules', ['container_id' => $this->box('40', 'RF')->id]))->json();

        $this->assertSame(\App\Models\DamageAssessmentRule::active()->count(), count($dry['rules']));
        $this->assertSame(MrCodeCombination::where('family', 'DV')->count(), collect($dry['rules'])->where(8, true)->count(), 'The dry-van rules fit a dry van.');
        $search = $this->rules($this->box('40', 'RF'));
        $this->assertSame($search['total'], collect($reefer['rules'])->where(8, true)->count(), 'The same fit as the server search.');
        $this->assertSame('Subfloor', $reefer['codes'][$this->code('component', 'PAA')][2]);
    }

    public function test_without_a_box_every_rule_is_offered(): void
    {
        $res = $this->getJson(route('masters.damage-assessment-rules.search'))->assertOk()->json();

        $this->assertNull($res['family']);
        $this->assertNull($res['rules'][0]['fits']);
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function rules(Container $box, array $extra = []): array
    {
        return $this->getJson(route('masters.damage-assessment-rules.search', $extra + ['container_id' => $box->id]))->assertOk()->json();
    }

    private function search(string $type, Container $box, string $q, array $extra = []): array
    {
        return $this->getJson(route('surveys.codes.search', $extra + ['type' => $type, 'q' => $q, 'container_id' => $box->id]))
            ->assertOk()->json();
    }

    /** A repair IICL does not list for a dented dry-van panel. */
    private function oddRepair(): int
    {
        $listed = MrCodeCombination::where('family', 'DV')->where('component_code_id', $this->code('component', 'PAA'))
            ->where('damage_code_id', $this->code('damage', 'DT'))->pluck('repair_code_id');

        return MrCode::ofType('repair')->active()->whereNotIn('id', $listed)->orderBy('code')->value('id');
    }

    private function postSurvey(Container $box, int $repairId): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $box->id, 'customer_id' => $this->customer->id,
            'survey_type' => 'damage_survey', 'priority' => 'normal',
            'damages' => [[
                'component_code_id' => $this->code('component', 'PAA'),
                'damage_code_id'    => $this->code('damage', 'DT'),
                'repair_code_id'    => $repairId,
                'severity'          => 'moderate',
            ]],
        ]);
    }

    private function box(string $size, string $type): Container
    {
        return Container::factory()->create([
            'customer_id' => $this->customer->id, 'status' => 'in_yard', 'size' => $size,
            'type_code' => $type, 'equipment_type_id' => null,
        ]);
    }

    private function code(string $type, string $code): ?int
    {
        return MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
