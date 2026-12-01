<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\EstimateApprovalAction;
use App\Models\EstimateLineItem;
use App\Models\MrCode;
use App\Models\PortalToken;
use App\Models\RepairCategory;
use App\Models\RepairInvoice;
use App\Models\Survey;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FeatureTestCase;

/**
 * Estimate safeguards (docs/estimate-iicl-plan.md, R0): only what the
 * customer agreed to is repaired and invoiced, at the amount they agreed to;
 * an estimate is decided only while it is with the customer; and no edit,
 * resend or delete loses a decision.
 */
class EstimateSafeguardsTest extends FeatureTestCase
{
    private const APPROVER = ['approver_name' => 'Line Officer', 'approver_designation' => 'M&R Manager'];

    private Customer $customer;

    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        Mail::fake();
        $this->customer  = Customer::factory()->create(['email' => 'line@example.com']);
        $this->container = Container::factory()->create(['customer_id' => $this->customer->id, 'status' => 'in_yard']);
    }

    // ── Only approved lines are repaired and invoiced ───────────────────────

    public function test_a_rejected_line_never_reaches_a_work_order_or_an_invoice(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();

        $this->portalLine($estimate, $b, 'rejected');
        $this->assertSame('under_review', $estimate->fresh()->status, 'Line A is still waiting.');
        $this->portalApprove($estimate);

        $this->assertSame('partially_approved', $estimate->fresh()->status);
        $this->assertSame(['approved', 'rejected'], [$a->fresh()->approval_status, $b->fresh()->approval_status]);
        $this->assertNotNull($estimate->fresh()->approved_date, 'Periodic billing dates the estimate by it.');

        $this->getJson(route('work-orders.available-categories', $estimate))->assertJsonPath('categories.0.line_count', 1);
        $this->makeWorkOrder($estimate)->assertSessionHasNoErrors();
        $this->assertSame([$a->id], WorkOrder::where('estimate_id', $estimate->id)->firstOrFail()
            ->lines()->pluck('estimate_line_item_id')->all());

        $this->assertSame([$a->id], $this->invoice($estimate)->lines()->pluck('estimate_line_item_id')->all());
    }

    public function test_deciding_the_last_line_settles_a_part_approval(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();

        $this->portalLine($estimate, $a, 'approved');
        $this->portalLine($estimate, $b, 'rejected');

        $this->assertSame('partially_approved', $estimate->fresh()->status, 'It stayed under review for good.');
        $this->makeWorkOrder($estimate)->assertSessionHasNoErrors();
        $this->assertSame(1, WorkOrder::where('estimate_id', $estimate->id)->count());
    }

    public function test_periodic_billing_offers_and_saves_only_approved_lines(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $this->portalLine($estimate, $a, 'approved');
        $this->portalLine($estimate, $b, 'rejected');
        $this->usdRate();

        $preview = $this->postJson(route('billing.repair.preview'), [
            'customer_id' => $this->customer->id, 'invoice_currency' => 'USD', 'period_basis' => 'approved',
            'period_from' => now()->toDateString(), 'period_to' => now()->toDateString(),
        ])->assertOk();
        $this->assertSame([$a->id], collect($preview->json('estimates.0.lines'))->pluck('estimate_line_item_id')->all());

        // A rejected line put into the request by hand is dropped too.
        $this->post(route('billing.repair.store'), [
            'customer_id' => $this->customer->id, 'invoice_currency' => 'USD', 'invoice_date' => now()->toDateString(),
            'line_item_ids' => [$a->id, $b->id],
        ])->assertSessionHasNoErrors();
        $invoice = RepairInvoice::where('customer_id', $this->customer->id)->latest('id')->firstOrFail();
        $this->assertSame([$a->id], $invoice->lines()->pluck('estimate_line_item_id')->all());

        // ... and cannot be added when the draft is edited.
        $this->put(route('billing.repair.update', $invoice), [
            'invoice_date' => now()->toDateString(), 'line_item_ids' => [$a->id, $b->id],
        ])->assertSessionHasNoErrors();
        $this->assertSame([$a->id], $invoice->lines()->pluck('estimate_line_item_id')->all());
    }

    public function test_an_estimate_approved_before_lines_kept_their_decision_still_works(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $estimate->update(['status' => 'approved']);
        $this->assertSame('pending', $a->fresh()->approval_status, 'Precondition: the old internal approval left lines pending.');

        $this->makeWorkOrder($estimate)->assertSessionHasNoErrors();
        $this->assertSame(2, WorkOrder::where('estimate_id', $estimate->id)->firstOrFail()->lines()->count());

        // The same pending lines on an estimate that is not approved are not cleared.
        $estimate->update(['status' => 'under_review']);
        $this->assertSame(0, $estimate->lineItems()->clearedForRepair()->count());
    }

    // ── The invoice is the approved amount ──────────────────────────────────

    public function test_the_invoice_bills_the_amount_the_customer_approved(): void
    {
        [$estimate, $a] = $this->sentEstimate();
        // Saved before the check existed: approved at 300, breakdown 100.
        $a->update(['qty' => 2, 'unit_price' => 150, 'line_amount' => 300, 'labor_amount' => 60, 'material_amount' => 40]);
        $this->portalApprove($estimate);

        $this->assertEqualsWithDelta(400.00, (float) $this->invoice($estimate)->subtotal, 0.001, '300 approved + 100 for line B.');
    }

    // ── Decisions only while the estimate is with the customer ──────────────

    public function test_staff_can_only_decide_an_estimate_that_is_with_the_customer(): void
    {
        foreach (['draft', 'rejected', 'approved', 'partially_approved', 'returned'] as $status) {
            [$estimate] = $this->sentEstimate();
            $estimate->update(['status' => $status]);

            $this->patch(route('estimates.approve', $estimate))->assertSessionHas('error');
            $this->patch(route('estimates.reject', $estimate), ['rejected_reason' => 'No'])->assertSessionHas('error');
            $this->assertSame($status, $estimate->fresh()->status);
        }
    }

    public function test_a_staff_approval_records_each_line_and_who_did_it(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();

        $this->patch(route('estimates.approve', $estimate))->assertSessionHas('success');

        $this->assertSame('approved', $estimate->fresh()->status);
        $this->assertSame(auth()->id(), $estimate->fresh()->approved_by);
        $this->assertSame(['approved', 'approved'], [$a->fresh()->approval_status, $b->fresh()->approval_status]);
        $this->assertSame(
            ['fully_approved' => 1, 'line_approved' => 2],
            EstimateApprovalAction::where('estimate_id', $estimate->id)->where('actioned_by', auth()->id())
                ->pluck('action')->countBy()->sortKeys()->all()
        );
    }

    public function test_the_portal_link_cannot_change_a_decided_estimate(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $this->portalApprove($estimate);
        $this->makeWorkOrder($estimate);

        $this->portalLine($estimate, $a, 'rejected')->assertSessionHas('error');
        $this->post(route('portal.estimate.reject', $this->token($estimate)), self::APPROVER + ['notes' => 'No'])
            ->assertSessionHas('error');

        $this->assertSame('approved', $estimate->fresh()->status);
        $this->assertSame('approved', $a->fresh()->approval_status);
    }

    public function test_the_portal_link_cannot_approve_a_draft(): void
    {
        [$estimate, $a] = $this->sentEstimate();
        $estimate->update(['status' => 'draft']);

        $this->portalApprove($estimate)->assertSessionHas('error');
        $this->assertSame(['draft', 'pending'], [$estimate->fresh()->status, $a->fresh()->approval_status]);
    }

    public function test_approving_is_refused_when_every_line_was_turned_down(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        EstimateLineItem::whereKey([$a->id, $b->id])->update(['approval_status' => 'rejected']);

        $this->patch(route('estimates.approve', $estimate))->assertSessionHas('error');
        $this->assertSame('sent', $estimate->fresh()->status);
    }

    public function test_rejecting_everything_leaves_nothing_to_repair(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $this->portalLine($estimate, $a, 'approved');

        $this->post(route('portal.estimate.reject', $this->token($estimate)), self::APPROVER + ['notes' => 'Too expensive']);

        $this->assertSame(['rejected', 'Too expensive'], [$estimate->fresh()->status, $estimate->fresh()->rejected_reason]);
        $this->assertSame(['rejected', 'rejected'], [$a->fresh()->approval_status, $b->fresh()->approval_status]);
        $this->makeWorkOrder($estimate)->assertSessionHasErrors('estimate_id');
    }

    // ── No edit, resend or delete loses a decision ──────────────────────────

    public function test_an_estimate_is_not_edited_or_deleted_while_the_customer_decides(): void
    {
        [$estimate, $a] = $this->sentEstimate();
        $this->portalLine($estimate, $a, 'approved');

        $this->put(route('estimates.update', $estimate), $this->payload())->assertSessionHas('error');
        $this->get(route('estimates.edit', $estimate))->assertRedirect(route('estimates.show', $estimate));
        $this->delete(route('estimates.destroy', $estimate))->assertSessionHas('error');

        $this->assertSame('approved', $a->fresh()?->approval_status, 'The decided line is untouched.');
    }

    public function test_the_record_of_a_decision_outlives_the_line_it_was_about(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $this->portalLine($estimate, $a, 'rejected');
        $this->portalLine($estimate, $b, 'amended');
        $this->assertSame('returned', $estimate->fresh()->status, 'Nothing approved and one line to change.');

        $this->revise($estimate);
        $this->put(route('estimates.update', $estimate), $this->payload(['line_items' => [
            ['id' => $b->id] + $this->typedLine('Line B, cheaper', 80),
        ]]))->assertSessionHasNoErrors()->assertSessionMissing('error');

        $this->assertNull($a->fresh(), 'Precondition: line A was removed.');
        $this->assertSame('Line B, cheaper', $b->fresh()?->component, 'A changed line keeps its record.');
        $record = EstimateApprovalAction::where('estimate_id', $estimate->id)->where('action', 'line_rejected')->firstOrFail();
        $this->assertNull($record->estimate_line_item_id);
        $this->assertSame('Line A', $record->line_snapshot['component']);
        $this->assertEqualsWithDelta(100, $record->line_snapshot['line_amount'], 0.001);
        $this->get(route('estimates.show', $estimate))->assertOk()->assertSee('Line A')->assertSee('USD 100.00');
    }

    public function test_sending_again_keeps_decisions_mid_review_and_a_return_needs_a_new_version(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $this->portalLine($estimate, $a, 'rejected');

        $this->send($estimate)->assertSessionHas('success');
        $this->assertSame(['under_review', 'rejected', 'pending'],
            [$estimate->fresh()->status, $a->fresh()->approval_status, $b->fresh()->approval_status], 'Only a new link.');

        $this->portalLine($estimate, $b, 'amended');
        $this->assertSame('returned', $estimate->fresh()->status);
        $this->send($estimate)->assertSessionHas('error');
        $this->assertSame('returned', $estimate->fresh()->status, 'The same version is not asked about twice.');

        $this->revise($estimate);
        $this->send($estimate)->assertSessionHas('success');
        $this->assertSame(['sent', 2, 'pending', 'pending'], [$estimate->fresh()->status, $estimate->fresh()->version_no,
            $a->fresh()->approval_status, $b->fresh()->approval_status], 'A new round, about version 2.');
    }

    public function test_an_approved_estimate_cannot_be_sent_again(): void
    {
        [$estimate, $a, $b] = $this->sentEstimate();
        $this->portalLine($estimate, $a, 'approved');
        $this->portalLine($estimate, $b, 'rejected');

        $this->send($estimate)->assertSessionHas('error');
        $this->assertSame(['partially_approved', 'approved'], [$estimate->fresh()->status, $a->fresh()->approval_status]);
    }

    // ── The survey, the box and the currency ────────────────────────────────

    public function test_the_survey_is_marked_only_when_the_estimate_is_sent(): void
    {
        $survey = $this->makeSurvey();
        $this->postEstimate(['survey_id' => $survey->id])->assertSessionHasNoErrors();
        $this->assertSame('open', $survey->fresh()->status, 'A draft has not gone anywhere.');

        $this->send($this->latestEstimate())->assertSessionHas('success');
        $this->assertSame('estimate_sent', $survey->fresh()->status);
    }

    public function test_the_estimate_is_for_the_surveys_container(): void
    {
        $survey = $this->makeSurvey();
        $other  = Container::factory()->create(['customer_id' => $this->customer->id, 'status' => 'in_yard']);

        $this->postEstimate(['survey_id' => $survey->id, 'container_id' => $other->id])->assertSessionHasErrors('container_id');
        $this->assertSame(0, Estimate::where('survey_id', $survey->id)->count());
    }

    public function test_every_currency_the_screen_offers_can_be_saved(): void
    {
        foreach (['EUR' => 0.9, 'GBP' => 0.8, 'AUD' => 1.5, 'SGD' => 1.3, 'LKR' => 300] as $currency => $rate) {
            $this->postEstimate(['currency' => $currency, 'exchange_rate' => $rate])->assertSessionHasNoErrors();
            $this->assertSame($currency, $this->latestEstimate()->currency);
        }
    }

    // ── A second estimate of the same survey ────────────────────────────────

    public function test_what_one_estimate_has_approved_cannot_go_on_another(): void
    {
        $survey = $this->makeSurvey(['wash_required' => true, 'wash_scope' => 'internal', 'wash_type' => 'standard']);
        [$one, $two] = [$this->makeDamage($survey, 'PAA'), $this->makeDamage($survey, 'GTA')];
        $line = fn (Damage $d, string $name) => ['damage_id' => $d->id] + $this->typedLine($name);
        $wash = ['wash_scope' => 'internal', 'wash_type' => 'standard'] + $this->typedLine('Internal wash', 35);

        $this->postEstimate(['survey_id' => $survey->id, 'line_items' => [$line($one, 'One'), $line($two, 'Two'), $wash]])
            ->assertSessionHasNoErrors();
        $first = $this->latestEstimate();
        $first->update(['status' => 'sent']);
        [$a, $b, $w] = $first->lineItems()->orderBy('id')->get()->all();
        $this->portalLine($first, $b, 'rejected');
        $this->portalApprove($first);

        // The import offers only what is still open ...
        $import = $this->getJson(route('estimates.import-damages', $survey) . '?currency=USD&exchange_rate=1')->assertOk();
        $this->assertSame([$two->id], collect($import->json('lines'))->pluck('damage_id')->filter()->values()->all());
        $this->assertSame([], collect($import->json('lines'))->pluck('wash_scope')->filter()->values()->all());
        $this->assertSame(2, $import->json('already_approved'), 'One damage and the wash.');

        // ... and the save refuses the rest, however it got there.
        $this->postEstimate(['survey_id' => $survey->id, 'line_items' => [$line($one, 'One'), $wash]])
            ->assertSessionHasErrors(['line_items.0.component', 'line_items.1.component']);
        $this->postEstimate(['survey_id' => $survey->id, 'line_items' => [$line($two, 'Two')]])->assertSessionHasNoErrors();

        // Adding it by editing the second estimate is refused as well.
        $this->put(route('estimates.update', $this->latestEstimate()), $this->payload(['line_items' => [$line($one, 'One')]]))
            ->assertSessionHasErrors('line_items.0.component');
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    /** @return array{0: Estimate, 1: EstimateLineItem, 2: EstimateLineItem} two lines of USD 100, with the customer */
    private function sentEstimate(): array
    {
        $this->postEstimate()->assertSessionHasNoErrors();
        $estimate = $this->latestEstimate();
        $estimate->update(['status' => 'sent', 'sent_at' => now()]);

        return [$estimate, ...$estimate->lineItems()->orderBy('id')->get()->all()];
    }

    private function payload(array $over = []): array
    {
        return $over + [
            'container_id' => $this->container->id, 'customer_id' => $this->customer->id,
            'estimate_date' => now()->toDateString(), 'valid_until' => now()->addDays(30)->toDateString(),
            'currency' => 'USD', 'exchange_rate' => 1, 'tax_applicable' => 0, 'priority' => 'normal',
            'attach_pdf' => 0, 'attach_photos' => 0,
            'line_items' => [$this->typedLine('Line A'), $this->typedLine('Line B')],
        ];
    }

    /** A complete line at a price the estimator typed. */
    private function typedLine(string $name, float $amount = 100): array
    {
        $code = fn (string $type, string $code) => MrCode::where('type', $type)->where('code', $code)->value('id');

        return [
            'component' => $name, 'location_cedex' => 'RB23',
            'component_code_id' => $code('component', 'PAA'), 'damage_code_id' => $code('damage', 'DT'),
            'repair_code_id' => $code('repair', 'GS'), 'responsibility_code_id' => $code('responsibility', 'U'),
            'repeats' => 1, 'measure_unit' => 'nos',
            'price_typed' => 1, 'material_amount' => $amount, 'override_reason' => 'Agreed with the customer',
            'repair_category_id' => RepairCategory::query()->value('id'),
        ];
    }

    private function revise(Estimate $estimate): void
    {
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'Customer asked for changes'])
            ->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    private function postEstimate(array $over = []): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('estimates.create'))->post(route('estimates.store'), $this->payload($over));
    }

    private function latestEstimate(): Estimate
    {
        return Estimate::where('customer_id', $this->customer->id)->latest('id')->firstOrFail();
    }

    private function token(Estimate $estimate): string
    {
        return PortalToken::generate($estimate, 'line@example.com', 30)->token;
    }

    private function portalLine(Estimate $estimate, EstimateLineItem $line, string $action): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('portal.estimate.line-action', [$this->token($estimate), $line->id]),
            self::APPROVER + ['action' => $action]);
    }

    private function portalApprove(Estimate $estimate): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('portal.estimate.approve', $this->token($estimate)), self::APPROVER);
    }

    /** Send through the screen, with the e-mail job itself replaced. */
    private function send(Estimate $estimate): \Illuminate\Testing\TestResponse
    {
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SendEstimateEmailJob::class]);

        return $this->post(route('estimates.send', $estimate), ['send_to_email' => 'line@example.com']);
    }

    private function makeWorkOrder(Estimate $estimate): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('work-orders.store'), [
            'estimate_id' => $estimate->id, 'priority' => 'normal',
            'repair_category_id' => RepairCategory::query()->value('id'),
        ]);
    }

    private function invoice(Estimate $estimate): RepairInvoice
    {
        $this->openAccountingPeriodForToday();
        $this->usdRate();
        $this->post(route('repair-invoices.store'), ['estimate_id' => $estimate->id])
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        return RepairInvoice::where('estimate_id', $estimate->id)->latest('id')->firstOrFail();
    }

    private function usdRate(): void
    {
        DB::table('exchange_rates')->updateOrInsert(
            ['rate_date' => now()->toDateString(), 'from_currency_code' => 'USD', 'to_currency_code' => 'LKR'],
            ['rate' => 300, 'created_at' => now(), 'updated_at' => now()],
        );
    }

    private function makeSurvey(array $attributes = []): Survey
    {
        return Survey::create($attributes + [
            'survey_no' => 'SRV-S' . substr(uniqid(), -6), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->customer->id, 'survey_type' => 'damage_survey',
            'status' => 'open', 'priority' => 'normal',
        ]);
    }

    private function makeDamage(Survey $survey, string $component): Damage
    {
        return Damage::create([
            'survey_id' => $survey->id, 'severity' => 'moderate', 'measure_unit' => 'nos', 'quantity' => 1,
            'component_code_id' => MrCode::where('type', 'component')->where('code', $component)->value('id'),
        ]);
    }
}
