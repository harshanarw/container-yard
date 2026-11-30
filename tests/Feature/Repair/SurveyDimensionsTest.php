<?php

namespace Tests\Feature\Repair;

use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\MrCode;
use App\Models\Survey;
use App\Support\MrSettings;
use Tests\Support\FeatureTestCase;

/**
 * "Dimensions required?" on a survey: its default, what Yes asks for, changing
 * it, and locking it once there is an estimate (docs/estimate-iicl-plan.md).
 * Also that editing a survey keeps each damage's record, which estimate lines
 * point at and the double-charging check relies on.
 */
class SurveyDimensionsTest extends FeatureTestCase
{
    private const AREA = ['measure_unit' => 'sqft', 'repeats' => 2, 'dim_length' => 2.5, 'dim_width' => 2];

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
    }

    // ── The default ─────────────────────────────────────────────────────────

    public function test_the_default_is_no_and_an_admin_can_change_it(): void
    {
        $this->assertFalse(MrSettings::dimensionsRequiredByDefault());
        $this->get(route('settings.mr.index'))->assertOk()->assertSee('Dimensions required by default');
        $this->assertChoice($this->get(route('surveys.create')), 'No');

        $this->post(route('settings.mr.update'), ['mr_dimensions_required' => '1'])->assertSessionHas('success');

        $this->assertTrue(MrSettings::dimensionsRequiredByDefault());
        $this->assertTrue(MrSettings::showSeverity(), 'A setting the request does not carry is left alone.');
        $this->assertTrue(AuditLog::where('description', 'M&R Settings: dimensions required by default.')->exists());
        $this->assertChoice($this->get(route('surveys.create')), 'Yes');
    }

    public function test_a_survey_keeps_its_own_choice_when_the_default_changes(): void
    {
        $no = $this->saveSurvey([['measure_unit' => 'sqft', 'size' => 4]], '0');
        $this->defaultDimensions(true);

        $this->assertFalse($no->fresh()->dimensions_required);
        $this->assertChoice($this->get(route('surveys.edit', $no)), 'No');
        $this->assertTrue($this->saveSurvey([self::AREA], null)->dimensions_required, 'A new one takes the default.');
        $this->assertFalse($this->saveSurvey([['measure_unit' => 'sqft', 'size' => 4]], '0')->dimensions_required,
            'The surveyor can still say No.');
    }

    // ── What Yes asks for ───────────────────────────────────────────────────

    public function test_no_takes_the_square_feet_as_typed(): void
    {
        $damage = $this->saveSurvey([['measure_unit' => 'sqft', 'repeats' => 2, 'size' => 4, 'dim_length' => 9, 'dim_width' => 9]], '0')
            ->damages()->firstOrFail();

        $this->assertSize([2, 4, 8], $damage);
        $this->assertNull($damage->dim_length, 'Sides are not recorded with No.');
    }

    public function test_yes_needs_length_and_width_and_works_out_the_area(): void
    {
        $this->postSurvey([['measure_unit' => 'sqft', 'size' => 4]], '1')
            ->assertSessionHasErrors(['damages.0.dim_length', 'damages.0.dim_width']);

        $survey = $this->saveSurvey([['size' => 99] + self::AREA], '1');
        $damage = $survey->damages()->firstOrFail();
        $this->assertSize([2, 5, 10], $damage);
        $this->assertEqualsWithDelta(2.5, (float) $damage->dim_length, 0.001);

        $label = '2 × 5 SQFT (2.5 × 2 ft) = 10 SQFT';
        $this->get(route('surveys.show', $survey))->assertOk()->assertSee($label);
        $this->get(route('surveys.pdf', $survey))->assertOk();
        $this->assertStringContainsString($label,
            view('surveys.pdf', ['survey' => $survey->fresh(), 'dimUom' => 'ft_in', 'company' => CompanySetting::current()])->render());
    }

    public function test_yes_changes_nothing_for_feet_inches_and_pieces(): void
    {
        $damages = $this->saveSurvey([
            ['measure_unit' => 'lft', 'repeats' => 2, 'size' => 3],
            ['measure_unit' => 'inches', 'size' => 4.5],
            ['measure_unit' => 'nos', 'repeats' => 3],
        ], '1')->damages()->orderBy('id')->get();

        $this->assertSize([2, 3, 6], $damages[0]);
        $this->assertSize([1, 4.5, 4.5], $damages[1]);
        $this->assertSize([3, null, 3], $damages[2]);
    }

    public function test_the_estimate_gets_the_same_quantity_either_way(): void
    {
        $yes = $this->importLine($this->saveSurvey([self::AREA], '1'));
        $no  = $this->importLine($this->saveSurvey([['measure_unit' => 'sqft', 'repeats' => 2, 'size' => 5]], '0'));

        $same = ['qty', 'measure_unit', 'unit_price', 'labor_amount', 'material_amount'];
        $this->assertSame(array_intersect_key($no, array_flip($same)), array_intersect_key($yes, array_flip($same)));
        $this->assertEqualsWithDelta(10, $yes['qty'], 0.001);
        $this->assertSame('2 × 5 SQFT (2.5 × 2 ft) = 10 SQFT', $yes['_survey_size']);
        $this->assertSame('2 × 5 SQFT = 10 SQFT', $no['_survey_size']);
    }

    // ── Changing the choice ─────────────────────────────────────────────────

    public function test_changing_to_yes_needs_the_sides_and_to_no_keeps_the_area(): void
    {
        $survey = $this->saveSurvey([['measure_unit' => 'sqft', 'size' => 4]], '0');
        $row    = ['id' => $survey->damages()->value('id'), 'measure_unit' => 'sqft', 'size' => 4];

        $this->updateSurvey($survey, [$row], '1')->assertSessionHasErrors('damages.0.dim_length');
        $this->assertFalse($survey->fresh()->dimensions_required, 'Nothing was saved.');

        $this->updateSurvey($survey, [['dim_length' => 2, 'dim_width' => 1.5] + $row], '1')->assertSessionHasNoErrors();
        $this->assertTrue($survey->fresh()->dimensions_required);
        $this->assertSize([1, 3, 3], $survey->damages()->firstOrFail());

        $this->updateSurvey($survey, [['size' => 3] + $row], '0')->assertSessionHasNoErrors();
        $damage = $survey->damages()->firstOrFail();
        $this->assertSize([1, 3, 3], $damage);
        $this->assertSame([null, null, null], [$damage->dim_length, $damage->dim_width, $damage->dim_uom]);
    }

    public function test_the_choice_is_locked_once_the_survey_has_an_estimate(): void
    {
        $survey = $this->saveSurvey([self::AREA], '1');
        $row    = ['id' => $survey->damages()->value('id')] + self::AREA;
        $this->get(route('surveys.edit', $survey))->assertOk()->assertDontSee('this survey has an estimate');
        $estimate = $this->makeEstimate($survey, 'draft');

        $this->get(route('surveys.edit', $survey))->assertOk()->assertSee('this survey has an estimate');
        $this->updateSurvey($survey, [$row], '0')->assertSessionHasNoErrors();
        $this->assertTrue($survey->fresh()->dimensions_required, 'The change was ignored.');
        $this->assertEqualsWithDelta(2.5, (float) $survey->damages()->value('dim_length'), 0.001, 'So the sides were kept.');

        $estimate->lineItems()->delete();
        $estimate->delete();
        $this->updateSurvey($survey, [['size' => 5] + $row], '0')->assertSessionHasNoErrors();
        $this->assertFalse($survey->fresh()->dimensions_required, 'No estimate, so it can change again.');
    }

    // ── Editing keeps each damage's record ──────────────────────────────────

    public function test_editing_updates_a_damage_in_place_and_removes_only_what_was_removed(): void
    {
        $survey = $this->saveSurvey([['measure_unit' => 'lft', 'size' => 1], ['measure_unit' => 'lft', 'size' => 2]], '0');
        [$first, $second] = $survey->damages()->orderBy('id')->pluck('id')->all();
        $line = $this->makeEstimate($survey, 'draft', $first)->lineItems()->firstOrFail();

        $this->updateSurvey($survey, [
            ['id' => $first, 'measure_unit' => 'lft', 'size' => 7, 'damage_code_id' => $this->code('damage', 'HO')],
            ['measure_unit' => 'nos', 'repeats' => 4],
        ])->assertSessionHasNoErrors();

        $damages = $survey->damages()->orderBy('id')->get();
        $this->assertCount(2, $damages);
        $this->assertSame($first, $damages[0]->id);
        $this->assertSize([1, 7, 7], $damages[0]);
        $this->assertStringContainsString('/HO/', $damages[0]->cedex_code, 'The CEDEX string follows the new code.');
        $this->assertNull(Damage::find($second), 'The row taken off the page is gone.');
        $this->assertSame($first, $line->fresh()->damage_id, 'The estimate line still knows its damage.');
    }

    public function test_the_edit_page_sends_each_damages_record(): void
    {
        $survey = $this->saveSurvey([['measure_unit' => 'lft', 'size' => 1]], '0');

        $this->get(route('surveys.edit', $survey))->assertOk()
            ->assertSee('name="damages[0][id]" value="' . $survey->damages()->value('id') . '"', false);
    }

    public function test_an_approved_damage_cannot_be_removed_so_it_is_never_charged_twice(): void
    {
        $survey = $this->saveSurvey([['measure_unit' => 'lft', 'size' => 1], ['measure_unit' => 'lft', 'size' => 2]], '0');
        [$approved, $open] = $survey->damages()->orderBy('id')->pluck('id')->all();
        $this->makeEstimate($survey, 'approved', $approved);
        $this->assertSame([$approved], EstimateLineItem::approvedDamageIds([$approved, $open]), 'Precondition.');

        // Removed, or sent without its record (a page opened before this change).
        $this->updateSurvey($survey, [['id' => $open, 'measure_unit' => 'lft', 'size' => 2]])->assertSessionHasErrors('damages');
        $this->updateSurvey($survey, [['measure_unit' => 'lft', 'size' => 1], ['id' => $open, 'measure_unit' => 'lft', 'size' => 2]])
            ->assertSessionHasErrors('damages');
        $this->assertSame([$approved, $open], $survey->damages()->orderBy('id')->pluck('id')->all(), 'Nothing changed.');

        // An ordinary edit goes through, and the import still leaves it out.
        $this->updateSurvey($survey, [['id' => $approved, 'measure_unit' => 'lft', 'size' => 1]])->assertSessionHasNoErrors();
        $import = $this->getJson(route('estimates.import-damages', $survey) . '?currency=USD&exchange_rate=1')->assertOk();
        $this->assertSame([], $import->json('lines'));
        $this->assertSame(1, $import->json('already_approved'));
    }

    public function test_a_damage_of_another_survey_cannot_be_taken_over(): void
    {
        $mine  = $this->saveSurvey([['measure_unit' => 'lft', 'size' => 1]], '0');
        $other = $this->saveSurvey([['measure_unit' => 'lft', 'size' => 2]], '0');

        $this->updateSurvey($mine, [['id' => $other->damages()->value('id'), 'measure_unit' => 'lft', 'size' => 9]])
            ->assertSessionHasErrors('damages.0.id');
        $this->assertSize([1, 2, 2], $other->damages()->firstOrFail());
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function postSurvey(array $rows, ?string $dimensions): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $this->container->id, 'customer_id' => $this->customer->id,
            'survey_type'  => 'damage_survey', 'priority' => 'normal', 'damages' => $this->withCodes($rows),
        ] + ($dimensions === null ? [] : ['dimensions_required' => $dimensions]));
    }

    private function saveSurvey(array $rows, ?string $dimensions): Survey
    {
        $this->postSurvey($rows, $dimensions)->assertSessionHasNoErrors()->assertSessionMissing('error');

        return Survey::where('container_id', $this->container->id)->latest('id')->firstOrFail();
    }

    private function updateSurvey(Survey $survey, array $rows, ?string $dimensions = null): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.edit', $survey))->put(route('surveys.update', $survey), [
            'priority' => 'normal', 'status' => 'open', 'damages' => $this->withCodes($rows),
        ] + ($dimensions === null ? [] : ['dimensions_required' => $dimensions]));
    }

    private function withCodes(array $rows): array
    {
        return array_map(fn ($row) => $row + [
            'component_code_id' => $this->code('component', 'PAA'), 'damage_code_id' => $this->code('damage', 'DT'),
            'repair_code_id'    => $this->code('repair', 'PT'), 'severity' => 'moderate',
        ], $rows);
    }

    private function makeEstimate(Survey $survey, string $status, ?int $damageId = null): Estimate
    {
        $estimate = Estimate::create([
            'estimate_no' => 'RE-D' . substr(uniqid(), -6), 'survey_id' => $survey->id,
            'container_id' => $survey->container_id, 'container_no' => $survey->container_no,
            'customer_id' => $this->customer->id, 'size' => '40', 'type_code' => 'HC',
            'estimate_date' => now()->toDateString(), 'valid_until' => now()->addDays(30)->toDateString(),
            'priority' => 'normal', 'status' => $status, 'currency' => 'USD', 'exchange_rate' => 1,
            'created_by' => auth()->id(),
        ]);
        $estimate->lineItems()->create([
            'component' => 'Panel', 'repair_type' => 'repair', 'qty' => 1, 'unit_price' => 10, 'line_amount' => 10,
            'damage_id' => $damageId, 'approval_status' => $status === 'approved' ? 'approved' : 'pending',
        ]);

        return $estimate;
    }

    private function importLine(Survey $survey): array
    {
        return $this->getJson(route('estimates.import-damages', $survey) . '?currency=USD&exchange_rate=1')
            ->assertOk()->json('lines.0');
    }

    private function defaultDimensions(bool $on): void
    {
        CompanySetting::current()->update(['mr_dimensions_required' => $on]);
        CompanySetting::flushCache();
    }

    /** @param array{0: int, 1: float|int|null, 2: float|int} $expected repeats, size of one, total */
    private function assertSize(array $expected, Damage $damage): void
    {
        $this->assertEquals($expected, [
            $damage->repeats, $damage->size === null ? null : (float) $damage->size, (float) $damage->quantity,
        ]);
    }

    private function assertChoice(\Illuminate\Testing\TestResponse $page, string $expected): void
    {
        $page->assertOk();
        $value = $expected === 'Yes' ? '1' : '0';
        $this->assertMatchesRegularExpression('/id="dimensionsRequired' . $value . '"[^>]*\schecked/', $page->getContent());
        $this->assertDoesNotMatchRegularExpression('/id="dimensionsRequired' . (1 - (int) $value) . '"[^>]*\schecked/', $page->getContent());
    }

    private function code(string $type, string $code): int
    {
        return (int) MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
