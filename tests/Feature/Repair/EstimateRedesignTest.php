<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\MrCode;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Models\PortalToken;
use App\Models\RepairCategory;
use App\Models\Survey;
use App\Models\WashingTariff;
use App\Services\EstimateLifecycleService;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * The redesigned estimate (docs/estimate-iicl-plan.md, section 14): the server
 * sets every price, a changed one needs a reason, a draft can be incomplete
 * but an incomplete one cannot be sent, and each version sent is kept.
 * Decisions, work orders and invoices are in EstimateSafeguardsTest.
 */
class EstimateRedesignTest extends FeatureTestCase
{
    private Customer $customer;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        Mail::fake();
        Bus::fake([\App\Jobs\SendEstimateEmailJob::class]);
        $this->customer  = Customer::factory()->create(['email' => 'line@example.com']);
        $this->container = $this->makeBox();
    }

    // ── The server sets the price ───────────────────────────────────────────

    /** Cross member, straighten, 1 ft: 1 h x 3.50 + 3.00 = 6.50. */
    public function test_prices_from_the_browser_are_ignored(): void
    {
        $line = $this->saveOne($this->crossMember(2) + [
            'std_labor_hours' => 99, 'labor_rate' => 99, 'labor_amount' => 999, 'material_amount' => 999,
            'line_amount' => 5000, 'unit_price' => 5000, 'qty' => 50, 'tariff_material' => 1,
        ]);

        $this->assertAmounts([2, 3.5, 7, 6, 13], $line);
        $this->assertSame(['tariff', false, 2], [$line->price_source, $line->is_override, $line->repeats]);
        $this->assertEqualsWithDelta(2, (float) $line->qty, 0.001);
        $this->assertSame('GS-01-01', $line->tariffItem->tariff_code);
        $this->assertSame('RB23/CMA/DT/GS', $line->cedex_code);
        $this->assertSame('straighten', $line->repair_type, 'Worked out from the repair code.');
        $this->assertEqualsWithDelta(13, (float) $line->estimate->grand_total, 0.001);
    }

    public function test_the_preview_is_what_gets_saved(): void
    {
        $taxed = ['tax_code_id' => \App\Models\TaxCode::where('is_active', true)->where('tax2_rate', '>', 0)->value('id')];
        $rows  = [$this->crossMember(3) + $taxed, $this->typed(40) + $taxed];
        $this->assertNotNull($taxed['tax_code_id'], 'Precondition: a seeded tax code.');

        $preview = $this->preview($rows, ['currency' => 'LKR', 'exchange_rate' => 300, 'tax_applicable' => 1])->assertOk();
        $this->postEstimate($rows, ['currency' => 'LKR', 'exchange_rate' => 300, 'tax_applicable' => 1])->assertSessionHasNoErrors();

        $saved = $this->latestEstimate();
        $this->assertGreaterThan((float) $saved->subtotal, (float) $saved->grand_total);
        foreach (['subtotal', 'sscl_amount', 'vat_amount', 'grand_total'] as $total) {
            $this->assertEqualsWithDelta($preview->json("totals.{$total}"), (float) $saved->$total, 0.001, $total);
        }
        $this->assertEqualsWithDelta(3 * 1950 + 40, (float) $saved->subtotal, 0.001, 'Tariff in LKR; a typed price is already in it.');
    }

    public function test_the_estimate_date_chooses_the_tariff(): void
    {
        $general = MrTariffHeader::whereNull('customer_id')->where('is_active', true)->firstOrFail();
        $general->update(['valid_from' => today()->toDateString()]);

        $this->assertSame('tariff', $this->preview([$this->crossMember()])->json('lines.0.price_source'));
        $before = $this->preview([$this->crossMember()], ['estimate_date' => today()->subDay()->toDateString()]);
        $this->assertSame(['none', null], [$before->json('lines.0.price_source'), $before->json('tariff')]);
    }

    public function test_a_tariff_in_a_currency_without_a_rate_gives_no_price(): void
    {
        MrTariffHeader::query()->update(['currency' => 'EUR']);

        $line = $this->preview([$this->crossMember()])->json('lines.0');
        $this->assertSame('none', $line['price_source']);
        $this->assertStringContainsString('The tariff is in EUR', $line['price_note']);
    }

    // ── A change needs a reason ─────────────────────────────────────────────

    public function test_changing_a_tariff_price_needs_a_reason_and_keeps_both_figures(): void
    {
        $changed = ['price_typed' => 1, 'std_labor_hours' => 3, 'labor_rate' => 3.5, 'material_amount' => 3] + $this->crossMember();
        $this->postEstimate([$changed])->assertSessionHasErrors('line_items.0.override_reason');
        $this->assertSame(0, Estimate::where('customer_id', $this->customer->id)->count(), 'Nothing was saved.');

        $line = $this->saveOne(['override_reason' => 'Hard to reach'] + $changed);
        $this->assertAmounts([3, 3.5, 10.5, 3, 13.5], $line);
        $this->assertSame(['typed', true, 'Hard to reach', auth()->id()],
            [$line->price_source, $line->is_override, $line->override_reason, $line->override_by]);
        $this->assertSame(['1.00', '3.50', '3.00'], [$line->tariff_hours, $line->tariff_labor_rate, $line->tariff_material]);
        $this->assertTrue($line->is_default_rate, 'Only the hours changed: the rate is still the default.');
        $this->assertFalse($this->saveOne(['override_reason' => 'Agreed rate', 'labor_rate' => 4] + $changed)->is_default_rate);

        // The tariff's own figures typed in are not a change.
        $same = $this->saveOne(['std_labor_hours' => 1] + $changed);
        $this->assertSame(['tariff', false, null], [$same->price_source, $same->is_override, $same->override_reason]);
    }

    public function test_pricing_by_hand_what_the_tariff_cannot_needs_a_reason_only_to_charge_nothing(): void
    {
        $noItem = ['component_code_id' => $this->code('component', 'PAA'), 'repair_code_id' => $this->code('repair', 'SN')] + $this->crossMember();
        $this->assertSame('none', $this->saveOne($noItem)->price_source, 'Saved without a price, to complete later.');

        $typed = ['price_typed' => 1] + $noItem;
        $line  = $this->saveOne(['std_labor_hours' => 2, 'labor_rate' => 4, 'material_amount' => 1] + $typed);
        $this->assertAmounts([2, 4, 8, 1, 9], $line);
        $this->assertFalse($line->is_override);
        $this->assertNull($line->tariff_material);

        $this->postEstimate([['material_amount' => 0] + $typed])->assertSessionHasErrors('line_items.0.override_reason');
        $this->postEstimate([['std_labor_hours' => 2, 'labor_rate' => 0, 'material_amount' => 5] + $typed])
            ->assertSessionHasErrors('line_items.0.override_reason');
        $free = $this->saveOne(['material_amount' => 0, 'override_reason' => 'Goodwill'] + $typed);
        $this->assertSame([], $free->sendProblems());
    }

    public function test_typed_hours_and_material_are_for_the_whole_line(): void
    {
        $noItem = ['component_code_id' => $this->code('component', 'PAA'), 'repair_code_id' => $this->code('repair', 'SN')] + $this->crossMember();
        $typed  = ['price_typed' => 1, 'std_labor_hours' => 3, 'labor_rate' => 45, 'material_amount' => 3] + $noItem;

        foreach ([['repeats' => 1, 'size' => 2.2], ['repeats' => 2, 'size' => 2.2], ['repeats' => 2, 'size' => 4.4]] as $size) {
            $this->assertAmounts([3, 45, 135, 3, 138], $this->saveOne($size + $typed));
        }
        // A tariff price follows the number.
        $this->assertSame([6.5, 13.0], array_map(
            fn ($n) => (float) $this->saveOne($this->crossMember($n))->line_amount, [1, 2]));
    }

    public function test_the_labour_rate_is_offered_in_the_estimates_currency_and_stays_a_default(): void
    {
        $noItem = ['component_code_id' => $this->code('component', 'PAA'), 'repair_code_id' => $this->code('repair', 'SN')] + $this->crossMember();
        $this->assertEqualsWithDelta(3.5, $this->preview([$noItem])->json('labour_rate'), 0.001);
        $this->assertEqualsWithDelta(1050, $this->preview([$noItem], ['currency' => 'LKR', 'exchange_rate' => 300])->json('labour_rate'), 0.001);

        $typed = ['price_typed' => 1, 'std_labor_hours' => 2] + $noItem;
        $this->assertTrue($this->saveOne(['labor_rate' => 3.5] + $typed)->is_default_rate, 'Not agreed, whoever typed the hours.');
        $this->assertFalse($this->saveOne(['labor_rate' => 4] + $typed)->is_default_rate);
        $this->assertFalse($this->saveOne(['labor_rate' => 3.5, 'std_labor_hours' => 0, 'material_amount' => 5] + $typed)->is_default_rate);

        // Hours alone: the reason asked for names the missing rate.
        $this->assertSame('the hours have no labour rate',
            $this->preview([['labor_rate' => 0] + $typed])->json('lines.0.needs_reason'));
    }

    public function test_choosing_another_item_than_the_one_that_matches_needs_a_reason(): void
    {
        $other  = MrTariffItem::where('tariff_code', 'GS-64-03')->firstOrFail();   // top side rail, 1 ft = 7.50
        $chosen = ['mr_tariff_item_id' => $other->id, 'item_chosen' => 1] + $this->crossMember();

        $this->postEstimate([$chosen])->assertSessionHasErrors('line_items.0.override_reason');
        $line = $this->saveOne(['override_reason' => 'Agreed rate'] + $chosen);
        $this->assertSame([$other->id, true, true], [$line->mr_tariff_item_id, $line->item_chosen, $line->is_override]);
        $this->assertEqualsWithDelta(7.50, (float) $line->line_amount, 0.001);
        $this->assertStringContainsString('row H', $line->price_note, 'The line is on row B.');

        // Not marked as chosen, a posted item counts for nothing.
        $this->assertSame('GS-01-01', $this->saveOne(['item_chosen' => 0] + $chosen)->tariffItem->tariff_code);
    }

    /** The old Get Rate added a separate line without the damage, so it could be charged twice. */
    public function test_an_item_can_be_chosen_for_a_damage_the_tariff_could_not_price(): void
    {
        $survey = $this->makeSurvey();
        $damage = $this->makeDamage($survey, ['component_code_id' => $this->code('component', 'RLA'), 'location_cedex' => null]);
        $row    = $this->importRows($survey)[0];
        $this->assertSame('none', $row['price_source']);

        $item = MrTariffItem::where('tariff_code', 'GS-64-03')->firstOrFail();
        $this->postEstimate([['mr_tariff_item_id' => $item->id, 'item_chosen' => 1] + $this->submitted($row)], ['survey_id' => $survey->id])
            ->assertSessionHasNoErrors();

        $line = $this->latestEstimate()->lineItems()->sole();
        $this->assertSame([$damage->id, $item->id], [$line->damage_id, $line->mr_tariff_item_id]);
        $this->assertEqualsWithDelta(7.50, (float) $line->line_amount, 0.001);
        $this->assertFalse($line->is_override, 'Nothing else had matched.');
    }

    // ── Lines ───────────────────────────────────────────────────────────────

    public function test_the_sizes_and_sides_come_from_the_survey_until_the_size_changes(): void
    {
        $survey = $this->makeSurvey();
        $this->makeDamage($survey, [
            'measure_unit' => 'sqft', 'repeats' => 2, 'size' => 5, 'quantity' => 10,
            'dim_length' => 2.5, 'dim_width' => 2, 'dim_uom' => 'ft',
        ]);
        $row = $this->submitted($this->importRows($survey)[0]);

        $this->postEstimate([$row], ['survey_id' => $survey->id])->assertSessionHasNoErrors();
        $line = $this->latestEstimate()->lineItems()->sole();
        $this->assertSame('2 × 5 SQFT (2.5 × 2 ft) = 10 SQFT', $line->sizeLabel());

        $this->putLines($line->estimate, [['id' => $line->id, 'size' => 6] + $row])->assertSessionHasNoErrors();
        $this->assertSame('2 × 6 SQFT = 12 SQFT', $line->fresh()->sizeLabel());
    }

    public function test_washing_is_a_coded_line_priced_by_the_washing_tariff(): void
    {
        WashingTariff::query()->delete();
        WashingTariff::create(['wash_scope' => 'internal', 'wash_type' => 'steam', 'container_size' => '40',
            'rate' => 20, 'currency' => 'USD', 'is_active' => true]);
        $survey = $this->makeSurvey(['wash_required' => true, 'wash_scope' => 'both', 'wash_type' => 'steam']);

        [$internal, $external] = $this->importRows($survey);
        $this->assertSame(['washing', 'IXXX/MCO/DY/SC'], [$internal['price_source'], $internal['cedex_code']]);
        $this->assertSame(['none', 'EXXX/MCO/DY/SC'], [$external['price_source'], $external['cedex_code']]);
        $this->assertStringContainsString('No washing rate', $external['price_note']);

        $this->postEstimate([['responsibility_code_id' => $this->code('responsibility', 'U')] + $this->submitted($internal)], ['survey_id' => $survey->id, 'currency' => 'LKR', 'exchange_rate' => 300])
            ->assertSessionHasNoErrors();
        $line = $this->latestEstimate()->lineItems()->sole();
        $this->assertEqualsWithDelta(6000, (float) $line->line_amount, 0.001);
        $this->assertSame(['steam', 'clean_and_treat', []], [$line->wash_type, $line->repair_type, $line->sendProblems()]);

        $rows = $this->getJson(route('estimates.washing-rows', [
            'container_id' => $this->container->id, 'wash_type' => 'degas', 'scopes' => ['external'],
        ]))->assertOk()->json('lines');
        $this->assertSame(['EXXX', null], [$rows[0]['location_cedex'], $rows[0]['repair_code_id']], 'No clear IICL code: the estimator picks it.');
    }

    public function test_a_damage_is_this_surveys_and_charged_once(): void
    {
        $survey = $this->makeSurvey();
        $own    = ['damage_id' => $this->makeDamage($survey)->id] + $this->typed(10);
        $other  = ['damage_id' => $this->makeDamage($this->makeSurvey())->id] + $this->typed(10);

        $this->postEstimate([$own, $own], ['survey_id' => $survey->id])->assertSessionHasErrors('line_items.1.component');
        $this->postEstimate([$other], ['survey_id' => $survey->id])->assertSessionHasErrors('line_items.0.component');
        $this->postEstimate([$own])->assertSessionHasErrors('line_items.0.component');
        $wash = ['wash_scope' => 'internal'] + $this->typed(10);
        $this->postEstimate([$wash, $wash])->assertSessionHasErrors('line_items.1.component');
        $this->postEstimate([$own], ['survey_id' => $survey->id])->assertSessionHasNoErrors();
    }

    public function test_editing_keeps_each_lines_record_and_takes_only_its_own(): void
    {
        $this->postEstimate([$this->typed(10), $this->typed(20)])->assertSessionHasNoErrors();
        $estimate = $this->latestEstimate();
        [$first, $second] = $estimate->orderedLines()->get()->all();

        // Swapped, one added.
        $this->putLines($estimate, [['id' => $second->id] + $this->typed(25), ['id' => $first->id] + $this->typed(10), $this->typed(5)])
            ->assertSessionHasNoErrors();
        $this->assertSame([$second->id, $first->id], $estimate->orderedLines()->limit(2)->pluck('id')->all());
        $this->assertEqualsWithDelta(40, (float) $estimate->fresh()->grand_total, 0.001);

        $this->postEstimate([$this->typed(1)]);
        $stranger = $this->latestEstimate()->lineItems()->sole();
        $this->putLines($estimate, [['id' => $stranger->id] + $this->typed(9)])->assertSessionHasErrors('line_items.0.id');
        $this->assertSame($stranger->estimate_id, $stranger->fresh()->estimate_id);
    }

    public function test_a_refused_save_brings_back_what_was_entered(): void
    {
        $row = ['location_cedex' => 'R', 'component' => 'My own words', 'repeats' => 1.5] + $this->crossMember();
        $this->followingRedirects()->from(route('estimates.create', ['container_id' => $this->container->id]))
            ->post(route('estimates.store'), $this->payload([['repeats' => 1, 'measure_unit' => 'nos', 'price_typed' => 0], $row]))
            ->assertOk()->assertSee('["line_items.0.repeats"]', false)->assertDontSee('"measure_unit":"nos"', false)
            ->assertSee('The estimate was not saved')->assertSee('whole number')
            ->assertSee('My own words')->assertSee('"location":"R"', false);
    }

    /** How the form saves: in the background, so a refusal leaves the page as it is. */
    public function test_the_form_is_told_where_to_go_or_what_is_wrong(): void
    {
        $this->postJson(route('estimates.store'), $this->payload([['repeats' => 1], ['repeats' => 1.5] + $this->crossMember()]))
            ->assertStatus(422)->assertJsonValidationErrors('line_items.0.repeats');

        $response = $this->postJson(route('estimates.store'), $this->payload([$this->typed(10)]))->assertOk();
        $estimate = $this->latestEstimate();
        $response->assertExactJson(['redirect' => route('estimates.show', $estimate)])->assertSessionHas('success');

        $estimate->update(['status' => 'sent']);
        $this->putJson(route('estimates.update', $estimate), $this->payload([$this->typed(20)]))
            ->assertOk()->assertJson(['redirect' => route('estimates.show', $estimate)])->assertSessionHas('error');
        $this->assertEqualsWithDelta(10, (float) $estimate->fresh()->grand_total, 0.001);
    }

    public function test_the_survey_decides_the_customer(): void
    {
        $survey = $this->makeSurvey();
        $this->postEstimate([$this->typed(10)], ['survey_id' => $survey->id, 'customer_id' => Customer::factory()->create()->id])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->customer->id, Estimate::where('survey_id', $survey->id)->sole()->customer_id);
    }

    // ── Sending ─────────────────────────────────────────────────────────────

    public function test_an_incomplete_estimate_can_be_saved_but_not_sent(): void
    {
        $this->postEstimate([
            ['location_cedex' => null, 'damage_code_id' => null] + $this->crossMember(),
            ['component_code_id' => $this->code('component', 'PAA'), 'repair_code_id' => $this->code('repair', 'SN')] + $this->crossMember(),
        ])->assertSessionHasNoErrors();
        $estimate = $this->latestEstimate();

        $this->get(route('estimates.show', $estimate))->assertOk()
            ->assertSee('Line 1 (')->assertSee('add the location, damage')->assertSee('set a price');
        $this->send($estimate)->assertSessionHas('error');
        $this->assertSame(['draft', 0], [$estimate->fresh()->status, $estimate->versions()->count()]);
    }

    public function test_default_prices_have_to_be_confirmed_before_sending(): void
    {
        $this->postEstimate([['repair_category_id' => RepairCategory::value('id')] + $this->crossMember()])->assertSessionHasNoErrors();
        $estimate = $this->latestEstimate();
        $this->assertTrue($estimate->lineItems()->sole()->is_default_rate, 'Precondition: the imported labour rate is a default.');

        $this->get(route('estimates.show', $estimate))->assertSee('The yard has not agreed the labour rate of 1 line');
        $this->send($estimate, ['confirm_defaults' => 0])->assertSessionHas('error');
        $this->assertSame('draft', $estimate->fresh()->status);

        $this->send($estimate)->assertSessionHas('success');
        $this->assertSame('sent', $estimate->fresh()->status);
    }

    public function test_an_estimate_can_be_sent_without_an_email(): void
    {
        $estimate = $this->draft();
        $link     = PortalToken::where('tokenable_id', $estimate->id)->whereNull('revoked_at')->sole();
        $this->get(route('portal.estimate.show', $link->token))->assertOk()
            ->assertSee('is not ready yet')->assertDontSee('My line');

        $this->send($estimate, ['without_email' => 1, 'send_to_email' => ''])->assertSessionHas('success');

        Bus::assertNotDispatched(\App\Jobs\SendEstimateEmailJob::class);
        $this->assertSame(['sent', null], [$estimate->fresh()->status, $estimate->versions()->sole()->sent_to]);
        $this->get(route('portal.estimate.show', $link->token))->assertOk()->assertSee('My line');
        $this->post(route('portal.estimate.approve', $link->token), ['approver_name' => 'A', 'approver_designation' => 'B']);
        $this->assertSame('approved', $estimate->fresh()->status);
    }

    public function test_a_failed_email_leaves_the_draft_unsent(): void
    {
        $estimate = $this->draft();

        try {
            app(EstimateLifecycleService::class)->send($estimate, ['to' => 'line@example.com'],
                fn () => throw new \RuntimeException('Connection refused'));
            $this->fail('The failure must reach the screen.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Connection refused', $e->getMessage());
        }
        $this->assertSame(['draft', 0, null], [$estimate->fresh()->status, $estimate->versions()->count(), $estimate->fresh()->sent_at]);
    }

    // ── Versions ────────────────────────────────────────────────────────────

    public function test_a_sent_version_is_kept_as_it_was_and_changes_make_the_next(): void
    {
        $estimate = $this->draft(100);
        $this->send($estimate)->assertSessionHas('success');
        $line = $estimate->lineItems()->sole();

        $this->get(route('estimates.edit', $estimate))->assertRedirect(route('estimates.show', $estimate));
        $this->putLines($estimate, [['id' => $line->id] + $this->typed(1)])->assertSessionHas('error');
        $this->assertEqualsWithDelta(100, (float) $line->fresh()->line_amount, 0.001, 'Not changed behind the customer\'s back.');

        $this->post(route('estimates.revise', $estimate), [])->assertSessionHasErrors('revision_reason');
        $this->revise($estimate, 'Wrong panel')->assertRedirect(route('estimates.edit', $estimate));
        $this->assertSame([2, 'draft', 'Wrong panel'], [$estimate->fresh()->version_no, $estimate->fresh()->status, $estimate->fresh()->revision_reason]);

        // The customer sees neither the old version nor the one being written.
        $token = PortalToken::where('tokenable_id', $estimate->id)->whereNull('revoked_at')->latest('id')->firstOrFail()->token;
        foreach (['show', 'pdf', 'approval-form'] as $page) {
            $this->get(route("portal.estimate.{$page}", $token))->assertOk()->assertSee('We are revising this estimate')->assertDontSee('My line');
        }

        $this->putLines($estimate, [['id' => $line->id, 'component' => 'New words'] + $this->typed(80)])->assertSessionHasNoErrors();
        $this->send($estimate)->assertSessionHas('success');

        $this->assertSame([2 => null, 1 => 'replaced'], $estimate->versions()->pluck('outcome', 'version_no')->all());
        $second = $estimate->versions()->where('version_no', 2)->sole();
        $this->assertSame(['Wrong panel', '80.00'], [$second->reason, $second->grand_total]);

        // Version 1 still reads as it was sent.
        $this->get(route('estimates.version', [$estimate, 1]))->assertOk()
            ->assertSee('My line')->assertSee('USD 100.00')->assertDontSee('New words');
        $this->get(route('estimates.version', [$estimate, 2]))->assertOk()->assertSee('New words')->assertSee('USD 80.00');
        $this->get(route('estimates.version', [$estimate, 3]))->assertNotFound();
    }

    public function test_each_decision_belongs_to_its_version(): void
    {
        $estimate = $this->draft();
        $this->send($estimate);
        $line = $estimate->lineItems()->sole();
        $this->decide($estimate, 'amended', 'Too many hours');
        $this->assertSame('returned', $estimate->versions()->sole()->outcome);

        $this->revise($estimate);
        $this->assertSame('pending', $line->fresh()->approval_status);
        $this->get(route('estimates.edit', $estimate))->assertOk()->assertSee('Too many hours');

        $this->send($estimate);
        $this->decide($estimate, 'approved');

        $this->assertSame([2 => 'approved', 1 => 'returned'], $estimate->versions()->pluck('outcome', 'version_no')->all());
        $this->assertSame(['line_amended' => 1, 'line_approved' => 2],
            $estimate->approvalActions()->whereNotNull('line_snapshot')->pluck('version_no', 'action')->all());
        $this->get(route('estimates.version', [$estimate, 1]))->assertSee('Too many hours')->assertSee('Sent back');
        $this->get(route('estimates.version', [$estimate, 2]))->assertDontSee('Too many hours');
        $this->get(route('estimates.show', $estimate))->assertOk()->assertSee('Returned for changes');
    }

    public function test_sending_the_link_again_is_the_same_version(): void
    {
        $estimate = $this->draft();
        $this->send($estimate);
        $sentAt = $estimate->fresh()->sent_at;

        $this->travel(2)->days();
        $this->send($estimate, ['send_to_email' => 'other@example.com'])->assertSessionHas('success');

        $estimate->refresh();
        $this->assertSame([1, 'sent', 'other@example.com'], [$estimate->version_no, $estimate->status, $estimate->send_to_email]);
        $this->assertTrue($sentAt->equalTo($estimate->sent_at), 'The customer has had it since the first time.');
        $this->assertSame('line@example.com', $estimate->versions()->sole()->sent_to);
    }

    public function test_an_estimate_sent_before_versions_were_kept_gets_its_copy_first(): void
    {
        $estimate = $this->draft(100);
        $estimate->update(['status' => 'sent', 'sent_at' => now()->subDay(), 'send_to_email' => 'old@example.com']);

        $this->revise($estimate);
        $version = $estimate->versions()->sole();
        $this->assertSame([1, '100.00', 'old@example.com', 'replaced'],
            [$version->version_no, $version->grand_total, $version->sent_to, $version->outcome]);

        $rejected = $this->draft(100);
        $rejected->update(['status' => 'rejected', 'sent_at' => now()->subDay()]);
        $this->revise($rejected);
        $this->assertSame('rejected', $rejected->versions()->sole()->outcome, 'It had been decided.');
    }

    public function test_only_a_draft_never_sent_is_deleted_others_are_cancelled(): void
    {
        $unsent = $this->draft();
        $this->delete(route('estimates.destroy', $unsent))->assertRedirect(route('estimates.index'));
        $this->assertNull($unsent->fresh());

        $estimate = $this->draft();
        $this->send($estimate);
        $token = PortalToken::where('tokenable_id', $estimate->id)->whereNull('revoked_at')->sole()->token;
        $this->delete(route('estimates.destroy', $estimate))->assertSessionHas('error');
        $this->revise($estimate);
        $this->delete(route('estimates.destroy', $estimate))->assertSessionHas('error');

        $this->post(route('estimates.cancel', $estimate), [])->assertSessionHasErrors('cancel_reason');
        $this->post(route('estimates.cancel', $estimate), ['cancel_reason' => 'Box sold'])->assertSessionHas('success');
        $this->assertSame('cancelled', $estimate->fresh()->status);
        $this->get(route('portal.estimate.show', $token))->assertForbidden();
        $this->get(route('estimates.show', $estimate))->assertOk()->assertSee('Box sold');
        $this->send($estimate)->assertSessionHas('error');

        $approved = $this->draft();
        $this->send($approved);
        $this->decide($approved, 'approved');
        $this->post(route('estimates.cancel', $approved), ['cancel_reason' => 'x'])->assertSessionHas('error');
        $this->post(route('estimates.revise', $approved), ['revision_reason' => 'x'])->assertSessionHas('error');
        $this->assertSame('approved', $approved->fresh()->status);
    }

    // ── The survey and the box ──────────────────────────────────────────────

    public function test_the_surveys_status_follows_its_estimates(): void
    {
        $survey = $this->makeSurvey();
        $estimate = $this->draft(100, $survey);
        $this->assertSame('open', $survey->fresh()->status);

        $this->send($estimate);
        $this->assertSame('estimate_sent', $survey->fresh()->status);
        $this->decide($estimate, 'rejected');
        $this->assertSame('in_progress', $survey->fresh()->status);
        $this->revise($estimate);
        $this->send($estimate);
        $this->decide($estimate, 'approved');
        $this->assertSame('approved', $survey->fresh()->status);

        $survey->update(['status' => 'closed']);
        $this->send($this->draft(50, $survey));
        $this->assertSame('closed', $survey->fresh()->status, 'Closed by hand stays closed.');
    }

    /** Two drafts of one survey could both be sent, and both approved. */
    public function test_a_damage_cannot_be_approved_on_two_estimates(): void
    {
        $survey = $this->makeSurvey();
        $damage = $this->makeDamage($survey);
        [$one, $two, $three] = [$this->draft(100, $survey, $damage), $this->draft(90, $survey, $damage), $this->draft(80, $survey, $damage)];
        $this->send($one);
        $this->send($two);
        $this->decide($one, 'approved');

        $this->decide($two, 'approved')->assertSessionHas('error');
        $this->patch(route('estimates.approve', $two))->assertSessionHas('error');
        $this->assertSame(['sent', 'pending'], [$two->fresh()->status, $two->lineItems()->sole()->approval_status]);
        $this->decide($two, 'rejected')->assertSessionHas('success');

        $this->send($three)->assertSessionHas('error');
        $this->assertSame('draft', $three->fresh()->status);
    }

    /** It stayed in repair, where it cannot be gated out. */
    public function test_a_box_is_released_when_its_repair_is_refused(): void
    {
        $survey = $this->makeSurvey(['recommended_action' => 'repair']);
        $estimate = $this->draft(100, $survey);
        $second   = $this->draft(50, $survey);
        $this->container->update(['status' => 'in_repair']);

        $this->send($estimate);
        $this->decide($estimate, 'rejected');
        $this->assertSame('in_repair', $this->container->fresh()->status, 'The other estimate is still open.');

        $this->post(route('estimates.cancel', $second), ['cancel_reason' => 'Not needed']);
        $this->assertSame('in_yard', $this->container->fresh()->status);
    }

    public function test_a_box_stays_in_repair_while_approved_work_waits(): void
    {
        $approved = $this->draft(100);
        $refused  = $this->draft(50);
        $this->container->update(['status' => 'in_repair']);
        foreach ([[$approved, 'approved'], [$refused, 'rejected']] as [$estimate, $decision]) {
            $this->send($estimate);
            $this->decide($estimate, $decision);
        }

        $this->assertSame('in_repair', $this->container->fresh()->status, 'Its work order has still to be raised.');
    }

    public function test_a_box_is_released_when_its_only_survey_is_deleted(): void
    {
        $keep = $this->makeSurvey(['recommended_action' => 'repair']);
        $drop = $this->makeSurvey(['recommended_action' => 'repair']);
        $this->container->update(['status' => 'in_repair']);

        $this->delete(route('surveys.destroy', $drop));
        $this->assertSame('in_repair', $this->container->fresh()->status, 'The other survey is still to be priced.');
        $this->delete(route('surveys.destroy', $keep));
        $this->assertSame('in_yard', $this->container->fresh()->status);
    }

    // ── Screens ─────────────────────────────────────────────────────────────

    public function test_the_new_screen_asks_for_a_box_first(): void
    {
        $survey = $this->makeSurvey();

        $this->get(route('estimates.create'))->assertOk()->assertSee('From a survey')
            ->assertSee($survey->survey_no)->assertSee($this->container->container_no);
        $this->get(route('estimates.create', ['survey_id' => $survey->id]))->assertOk()->assertSee('id="lineTable"', false);
        $this->get(route('estimates.create', ['container_id' => $this->container->id]))->assertOk()->assertSee('id="lineTable"', false);
    }

    public function test_an_old_line_opens_with_its_whole_price(): void
    {
        $estimate = $this->draft();
        $line = $estimate->lineItems()->sole();
        $row  = fn (array $old) => app(\App\Services\EstimateDraftService::class)->lineRow($line->fill($old + [
            'std_labor_hours' => 0, 'labor_rate' => 0, 'labor_amount' => 0, 'material_amount' => 0, 'price_source' => 'typed',
        ]));

        // Only a unit price, and with an ancillary amount.
        $this->assertSame([true, 300.0], array_values(array_intersect_key(
            $row(['line_amount' => 300]), ['price_typed' => 1, 'material_amount' => 1])));
        $this->assertEqualsWithDelta(45, $row(['labor_amount' => 10, 'material_amount' => 40, 'ancillary_amount' => 5, 'line_amount' => 55])['material_amount'], 0.001);
    }

    public function test_viewing_alone_does_not_allow_changes(): void
    {
        $estimate = $this->draft();
        $this->send($estimate);
        $user = \App\Models\User::factory()->create();
        $user->givePermissionTo('estimates.view');
        $this->actingAs($user);

        $this->get(route('estimates.version', [$estimate, 1]))->assertOk();
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x'])->assertForbidden();
        $this->post(route('estimates.cancel', $estimate), ['cancel_reason' => 'x'])->assertForbidden();
        $this->assertSame('sent', $estimate->fresh()->status);
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function code(string $type, string $code): int
    {
        return (int) MrCode::where('type', $type)->where('code', $code)->valueOrFail('id');
    }

    private function makeBox(): Container
    {
        return Container::factory()->create([
            'customer_id' => $this->customer->id, 'status' => 'in_yard',
            'size' => '40', 'type_code' => 'HC', 'equipment_type_id' => null,
        ]);
    }

    /** Straighten a cross member, 1 ft: GS-01-01, 1 h + 3.00. */
    private function crossMember(int $repeats = 1): array
    {
        return [
            'location_cedex' => 'RB23', 'component_code_id' => $this->code('component', 'CMA'),
            'damage_code_id' => $this->code('damage', 'DT'), 'repair_code_id' => $this->code('repair', 'GS'),
            'responsibility_code_id' => $this->code('responsibility', 'U'),
            'repeats' => $repeats, 'size' => 1, 'measure_unit' => 'lft',
        ];
    }

    /** A complete line, priced by hand (the tariff has no panel sectioning). */
    private function typed(float $amount): array
    {
        return [
            'location_cedex' => 'RB23', 'component_code_id' => $this->code('component', 'PAA'),
            'damage_code_id' => $this->code('damage', 'DT'), 'repair_code_id' => $this->code('repair', 'SN'),
            'responsibility_code_id' => $this->code('responsibility', 'U'),
            'repeats' => 1, 'measure_unit' => 'nos', 'component' => 'My line',
            'price_typed' => 1, 'material_amount' => $amount,
            'repair_category_id' => RepairCategory::query()->value('id'),
        ];
    }

    private function payload(array $lines, array $over = []): array
    {
        return $over + [
            'container_id' => $this->container->id, 'customer_id' => $this->customer->id,
            'estimate_date' => today()->toDateString(), 'valid_until' => today()->addMonth()->toDateString(),
            'currency' => 'USD', 'exchange_rate' => 1, 'tax_applicable' => 0, 'priority' => 'normal',
            'line_items' => $lines,
        ];
    }

    private function postEstimate(array $lines, array $over = []): TestResponse
    {
        return $this->post(route('estimates.store'), $this->payload($lines, $over));
    }

    private function putLines(Estimate $estimate, array $lines): TestResponse
    {
        return $this->put(route('estimates.update', $estimate), $this->payload($lines));
    }

    private function preview(array $lines, array $over = []): TestResponse
    {
        return $this->postJson(route('estimates.price'), $this->payload($lines, $over));
    }

    private function latestEstimate(): Estimate
    {
        return Estimate::where('container_id', $this->container->id)->latest('id')->firstOrFail();
    }

    private function saveOne(array $line): \App\Models\EstimateLineItem
    {
        $this->postEstimate([$line])->assertSessionHasNoErrors();

        return $this->latestEstimate()->lineItems()->sole();
    }

    private function draft(float $amount = 100, ?Survey $survey = null, ?Damage $damage = null): Estimate
    {
        $this->postEstimate([['damage_id' => $damage?->id] + $this->typed($amount)], ['survey_id' => $survey?->id])
            ->assertSessionHasNoErrors();

        return $this->latestEstimate();
    }

    private function send(Estimate $estimate, array $over = []): TestResponse
    {
        return $this->post(route('estimates.send', $estimate), $over + ['send_to_email' => 'line@example.com', 'confirm_defaults' => 1]);
    }

    private function revise(Estimate $estimate, string $reason = 'Customer asked'): TestResponse
    {
        return $this->post(route('estimates.revise', $estimate), ['revision_reason' => $reason])->assertSessionHas('success');
    }

    /** The customer decides the estimate's only line on the portal. */
    private function decide(Estimate $estimate, string $decision, ?string $notes = null): TestResponse
    {
        $token = PortalToken::generate($estimate, 'line@example.com', 30)->token;

        return $this->post(route('portal.estimate.line-action', [$token, $estimate->lineItems()->sole()->id]), [
            'action' => $decision, 'notes' => $notes, 'approver_name' => 'Line Officer', 'approver_designation' => 'M&R Manager',
        ]);
    }

    private function makeSurvey(array $attributes = []): Survey
    {
        return Survey::create($attributes + [
            'survey_no' => 'SRV-R' . substr(uniqid(), -6), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->customer->id, 'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
    }

    private function makeDamage(Survey $survey, array $attributes = []): Damage
    {
        return Damage::create($attributes + ['survey_id' => $survey->id, 'severity' => 'moderate', 'quantity' => 1] + $this->crossMember());
    }

    private function importRows(Survey $survey): array
    {
        return $this->getJson(route('estimates.import-damages', $survey))->assertOk()->json('lines');
    }

    /** What the form would send for an imported line. */
    private function submitted(array $row): array
    {
        return array_filter(array_intersect_key($row, array_flip([
            'damage_id', 'location_cedex', 'component_code_id', 'damage_code_id', 'repair_code_id', 'component',
            'responsibility_code_id', 'repeats', 'size', 'measure_unit', 'wash_scope', 'wash_type', 'repair_category_id',
        ])), fn ($v) => $v !== null);
    }

    /** @param  array{0: float, 1: float, 2: float, 3: float, 4: float}  $expected  hours, rate, labour, material, total */
    private function assertAmounts(array $expected, \App\Models\EstimateLineItem $line): void
    {
        $this->assertEqualsWithDelta($expected, array_map('floatval', [
            $line->std_labor_hours, $line->labor_rate, $line->labor_amount, $line->material_amount, $line->line_amount,
        ]), 0.001);
    }
}
