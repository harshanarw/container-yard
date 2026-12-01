<?php

namespace Tests\Feature\Repair;

use App\Facades\Documents;
use App\Jobs\SendEstimateEmailJob;
use App\Mail\EstimateIssuedMail;
use App\Mail\EstimateReminderMail;
use App\Models\CompanySetting;
use App\Models\Container;
use App\Models\Customer;
use App\Models\CustomerEmailContact;
use App\Models\Damage;
use App\Models\Document;
use App\Models\Estimate;
use App\Models\EstimateAuthorisation;
use App\Models\EstimateLineItem;
use App\Models\MrCode;
use App\Models\PortalToken;
use App\Models\RepairCategory;
use App\Models\RepairInvoice;
use App\Models\Survey;
use App\Models\TaxCode;
use App\Models\WorkOrder;
use App\Models\YardJob;
use App\Services\EstimateDocument;
use App\Services\EstimateDraftService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * Responsible parties (docs/estimate-iicl-plan.md, section 17): who is billed
 * for each line, and each billed customer seeing, deciding and authorising
 * only their own part. Nothing of one customer's reaches another.
 */
class EstimatePartiesTest extends FeatureTestCase
{
    private Customer $renter;

    private Customer $owner;

    private Container $container;

    private Survey $survey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        Mail::fake();
        Bus::fake([SendEstimateEmailJob::class]);
        $this->renter = Customer::factory()->create(['name' => 'Renter Lanka', 'email' => 'renter@example.com', 'contact_person' => 'Rita Renter', 'tax_exempt' => false]);
        $this->owner  = Customer::factory()->create(['name' => 'Owner Lines', 'email' => 'owner@example.com', 'contact_person' => 'Otto Owner', 'tax_exempt' => false]);
        $this->container = Container::factory()->create([
            'customer_id' => $this->renter->id, 'owner_customer_id' => $this->owner->id, 'status' => 'in_yard',
            'size' => '40', 'type_code' => 'HC', 'equipment_type_id' => null,
        ]);
        $this->survey = Survey::create([
            'survey_no' => 'SRV-P' . substr(uniqid(), -6), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->renter->id, 'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
    }

    // ── The codes ───────────────────────────────────────────────────────────

    public function test_the_codes_are_iicls_then_the_three_the_yard_keeps(): void
    {
        $active = MrCode::ofType('responsibility')->active()->orderBy('sort_order')->get();
        $this->assertSame(['U', 'O', 'D', 'I', 'T', 'J', 'R', 'S', 'CRG', 'UNK', 'N/A'], $active->pluck('code')->all());
        $this->assertSame(['U', 'O', 'D', 'I', 'T', 'J', 'R', 'S'], $active->where('is_iicl', true)->pluck('code')->all());
        $this->assertSame(14, MrCode::ofType('material')->where('is_iicl', true)->count());
        $this->assertTrue(MrCode::ofType('material')->where('code', 'STP')->exists(), 'The yard keeps its materials.');
    }

    /** The migration's own steps, without its schema changes. */
    public function test_damages_move_to_the_iicl_codes(): void
    {
        $migration = require database_path('migrations/2024_01_01_000335_estimate_parties.php');
        $run    = fn (string $method) => (fn () => $this->{$method}())->call($migration);
        $damage = [];
        foreach (['OWN', 'LSE', 'OPR', '3PY', 'CRG'] as $code) {
            $old = MrCode::updateOrCreate(['type' => 'responsibility', 'code' => $code], ['name' => $code, 'is_active' => true]);
            $damage[$code] = Damage::create(['survey_id' => $this->survey->id, 'severity' => 'minor', 'responsibility_code_id' => $old->id]);
        }

        $run('moveDamages');
        $now = fn (string $code) => $damage[$code]->fresh()->responsibilityCode->code;
        $this->assertSame(['O', 'U', 'U', 'T', 'CRG'], array_map($now, array_keys($damage)));
        $this->assertSame(0, MrCode::ofType('responsibility')->active()->whereIn('code', ['OWN', 'LSE', 'OPR', '3PY'])->count());

        MrCode::ofType('responsibility')->where('code', 'S')->update(['is_iicl' => false]);
        $this->expectExceptionMessage('Nothing was changed');
        $run('checkCodes');
    }

    // ── Who is proposed ─────────────────────────────────────────────────────

    public function test_the_user_and_the_owner_are_proposed(): void
    {
        $lines = $this->draft([$this->line('U'), $this->line('O')])->orderedLines()->get();
        $this->assertSame([$this->renter->id, $this->owner->id], $lines->pluck('bill_to_customer_id')->all());
    }

    /** A rental return: the renter's survey, on the line's stay. */
    public function test_on_a_rental_return_the_renter_is_the_user_and_the_line_the_owner(): void
    {
        $this->container->update(['owner_customer_id' => null]);
        $line = Customer::factory()->create();
        $stay = $this->makeJob($line);
        $this->survey->update(['yard_job_id' => $this->makeJob($this->renter, $stay)->id]);

        $proposed = app(EstimateDraftService::class)->proposals(null, $this->survey->fresh(), $this->container, $this->renter, today()->toDateString());
        $this->assertSame([$this->renter->id, $line->id], [$proposed['U']['customer_id'], $proposed['O']['customer_id']]);
        $this->assertStringContainsString('no owner recorded', $proposed['O']['why']);
    }

    public function test_the_yard_itself_is_never_billed(): void
    {
        $yard = Customer::factory()->create(['name' => 'Our Yard']);
        CompanySetting::query()->update(['internal_customer_id' => $yard->id]);
        \Illuminate\Support\Facades\Cache::flush();
        $this->container->update(['owner_customer_id' => $yard->id]);

        $estimate = $this->draft([$this->line('O')]);
        $this->assertNull($estimate->lineItems()->sole()->bill_to_customer_id, 'Not proposed.');
        $this->save([$this->line('O')], ['parties' => [$this->code('responsibility', 'O') => $yard->id]])
            ->assertSessionHasErrors('parties.' . $this->code('responsibility', 'O'));
    }

    public function test_the_other_parties_need_a_customer_chosen_by_hand(): void
    {
        foreach (['I', 'T', 'J', 'R', 'S', 'CRG', 'UNK', 'N/A'] as $code) {
            $estimate = $this->draft([$this->line($code)]);
            $this->assertSame(["choose the customer to bill for {$code}"], $estimate->lineItems()->sole()->sendProblems());
            $this->send($estimate)->assertSessionHas('error');
            $this->assertSame('draft', $estimate->fresh()->status);
        }

        $chosen = $this->draft([$this->line('CRG')], ['parties' => [$this->code('responsibility', 'CRG') => $this->owner->id]]);
        $this->assertSame([], $chosen->lineItems()->sole()->sendProblems());

        $none = $this->draft([array_diff_key($this->line('U'), ['responsibility_code_id' => 1])]);
        $this->assertSame(['choose the responsible party'], $none->lineItems()->sole()->sendProblems());
    }

    public function test_a_party_has_one_customer_chosen_for_it_and_kept(): void
    {
        $u = $this->code('responsibility', 'U');
        $other = Customer::factory()->create();

        // What a line itself says about who pays is ignored.
        $estimate = $this->draft([
            ['bill_to_customer_id' => $other->id, 'is_yard_cost' => 1] + $this->line('U'), $this->line('U'),
        ]);
        $this->assertSame([[$this->renter->id, false]], $this->payers($estimate));

        $this->putLines($estimate, ['parties' => [$u => $this->owner->id]]);
        $this->assertSame([[$this->owner->id, false]], $this->payers($estimate));
        $this->putLines($estimate, []);
        $this->assertSame([[$this->owner->id, false]], $this->payers($estimate), 'The choice stays.');
        $this->putLines($estimate, ['parties' => [$u => '']]);
        $this->assertSame([[null, false]], $this->payers($estimate), 'Cleared on purpose.');
    }

    public function test_the_yards_own_cost_has_no_customer_and_no_tax(): void
    {
        $tax = ['tax_code_id' => TaxCode::where('is_active', true)->where('tax2_rate', '>', 0)->value('id')];
        $estimate = $this->draft([$tax + $this->line('D', 100), $tax + $this->line('U', 100)], [
            'tax_applicable' => 1, 'parties' => [$this->code('responsibility', 'D') => $this->owner->id],
        ]);

        [$depot, $user] = $estimate->orderedLines()->get()->all();
        $this->assertSame([true, null, 0.0, 100.0],
            [$depot->is_yard_cost, $depot->bill_to_customer_id, (float) $depot->tax2_amount, (float) $depot->gross_amount]);
        $this->assertGreaterThan(0, (float) $user->tax2_amount);
        $this->assertSame([], $depot->sendProblems());
        $this->assertSame([$this->renter->id, Estimate::YARD], $estimate->partyKeys());
    }

    public function test_the_screen_is_told_what_each_party_costs_and_about_tax(): void
    {
        $this->owner->update(['tax_exempt' => true]);
        $tax  = ['tax_code_id' => TaxCode::where('is_active', true)->where('tax2_rate', '>', 0)->value('id')];
        $rows = [$tax + $this->line('U', 100), $tax + $this->line('O', 50), $this->line('D', 30)];

        $priced  = $this->postJson(route('estimates.price'), $this->payload($rows, ['tax_applicable' => 1]))->assertOk();
        $this->assertSame([null, 'No tax: tax-exempt customer', "No tax: the yard's own cost"], array_column($priced->json('lines'), 'no_tax'));
        $parties = collect($priced->json('parties'))->keyBy('code');
        $this->assertSame(['U', 'O', 'D'], $parties->keys()->all());
        $this->assertEqualsWithDelta(100, $parties['U']['material'], 0.001);
        $this->assertSame("the survey's customer", $parties['U']['why']);
        // As on their invoice: no tax for a tax-exempt customer, beside one who pays it.
        $this->assertGreaterThan(0, $parties['U']['tax']);
        $this->assertEqualsWithDelta(0, $parties['O']['tax'], 0.001);
        $this->assertNull($parties['O']['warning']);
        $this->assertStringContainsString('Tax-exempt: no tax', $parties['O']['why']);
        $this->assertSame([true, null, 30], [$parties['D']['yard_cost'], $parties['D']['customer_id'], (int) $parties['D']['total']]);

        // Tax Applicable: No.
        $priced = $this->postJson(route('estimates.price'), $this->payload($rows))->assertOk();
        $this->assertSame(array_fill(0, 3, 'Tax is not applicable'), array_column($priced->json('lines'), 'no_tax'));
        $this->assertEqualsWithDelta(0, $priced->json('totals.tax_amount'), 0.001);
        $parties = collect($priced->json('parties'))->keyBy('code');
        $this->assertStringContainsString('Renter Lanka is not tax-exempt', $parties['U']['warning']);
        $this->assertNull($parties['O']['warning']);
    }

    // ── Each customer sees only their own ───────────────────────────────────

    public function test_nothing_of_one_customers_part_reaches_another(): void
    {
        $estimate = $this->threeParties();
        $this->decide($this->renter, $estimate, 'approved', ['approver_name' => 'RENTERSIGNER', 'authorisation_number' => 'PO-RENTER', 'notes' => 'RENTERNOTE']);

        $mine = [
            'renter' => ['RENTERLINE', '111.00', 'Renter Lanka'],
            'owner'  => ['OWNERLINE', '222.00', 'Owner Lines'],
            'yard'   => ['YARDLINE', '333.00'],
        ];
        $private = [
            'renter' => ['RENTERLINE', '111.00', 'Renter Lanka', 'Rita Renter', 'renter@example.com', 'RENTERSIGNER', 'PO-RENTER', 'RENTERNOTE'],
            'owner'  => ['OWNERLINE', '222.00', 'Owner Lines', 'Otto Owner', 'owner@example.com'],
            'yard'   => ['YARDLINE', '333.00', 'own cost'],
            'whole'  => ['666.00', '555.00', '444.00'],   // the estimate's total, and any two parties'
        ];

        foreach (['renter' => $this->renter, 'owner' => $this->owner] as $who => $customer) {
            foreach ($this->everyDocument($estimate->fresh(), $customer) as $name => $html) {
                foreach ($mine[$who] as $text) {
                    if (! ($name === 'reminder' && str_ends_with($text, 'LINE')) && ! (in_array($name, ['e-mail', 'reminder'], true) && $text === $customer->name)) {
                        $this->assertStringContainsString($text, $html, "The {$who}'s {$name} must show {$text}.");
                    }
                }
                foreach (array_diff_key($private, [$who => 1]) as $whose => $texts) {
                    foreach ($texts as $text) {
                        $this->assertStringNotContainsString($text, $html, "The {$who}'s {$name} must not show {$text} ({$whose}).");
                    }
                }
            }
        }
    }

    public function test_a_customers_lines_are_numbered_and_added_up_on_their_own(): void
    {
        $doc = app(EstimateDocument::class)->build($this->threeParties(), null, $this->owner->id);
        $this->assertSame([1, 222.0, 222.0], [$doc['lines'][0]['no'], $doc['totals']['subtotal'], $doc['totals']['grand_total']]);
        $this->assertArrayNotHasKey('billed_to', $doc['lines'][0]);
        $this->assertSame([['code' => 'O', 'total' => 222.0]], array_map(fn ($p) => ['code' => $p['code'], 'total' => $p['total']], $doc['parties']));
        $this->assertArrayNotHasKey('billed_to', $doc['parties'][0]);

        $whole = app(EstimateDocument::class)->build($this->latestEstimate());
        $this->assertSame([666.0, ['Renter Lanka', 'Owner Lines', "The yard's own cost"]],
            [$whole['totals']['grand_total'], array_column($whole['parties'], 'billed_to')]);
    }

    /** The customer comes from the link alone. */
    public function test_a_link_cannot_act_on_another_partys_lines(): void
    {
        $estimate = $this->threeParties();
        [$renterLine, $ownerLine, $yardLine] = $estimate->orderedLines()->get()->all();
        $token = $this->tokenOf($this->renter, $estimate);

        foreach ([$ownerLine, $yardLine] as $line) {
            $this->post(route('portal.estimate.line-action', [$token, $line->id]),
                $this->approver(['action' => 'approved', 'party' => $this->owner->id, 'customer_id' => $this->owner->id]))->assertForbidden();
        }
        $this->post(route('portal.estimate.approve', $token), $this->approver(['party' => $this->owner->id]))->assertSessionHas('success');
        $this->assertSame(['approved', 'pending', 'pending'], $this->decisions($estimate));
        $this->assertSame('under_review', $estimate->fresh()->status);

        $this->post(route('portal.estimate.reject', $this->tokenOf($this->owner, $estimate)), $this->approver(['notes' => 'No']))
            ->assertSessionHas('info');
        $this->assertSame(['approved', 'rejected', 'pending'], $this->decisions($estimate), "The renter's approval stays.");
    }

    public function test_a_party_decides_once_while_another_is_still_deciding(): void
    {
        $estimate = $this->threeParties();
        $this->decide($this->renter, $estimate, 'approved');

        $token = $this->tokenOf($this->renter, $estimate);
        $this->post(route('portal.estimate.reject', $token), $this->approver(['notes' => 'Changed my mind']))->assertSessionHas('error');
        $this->assertSame('approved', $this->decisions($estimate)[0]);
        $this->get(route('portal.estimate.show', $token))->assertOk()
            ->assertSee('Your decision on this estimate')->assertDontSee('id="decideModal"', false);
        $this->get(route('portal.estimate.show', $this->tokenOf($this->owner, $estimate)))->assertSee('0 of 1 decided');
    }

    public function test_repairs_wait_for_every_party_and_include_the_yards_own(): void
    {
        $estimate = $this->threeParties();
        $this->decide($this->renter, $estimate, 'approved');
        $this->decide($this->owner, $estimate, 'rejected');
        $this->assertSame(0, $estimate->lineItems()->clearedForRepair()->count(), 'The yard has still to approve its own.');

        $this->patch(route('estimates.approve', $estimate), ['party' => Estimate::YARD])->assertSessionHas('success');
        $this->assertSame('partially_approved', $estimate->fresh()->status);
        $this->post(route('work-orders.store'), [
            'estimate_id' => $estimate->id, 'priority' => 'normal', 'repair_category_id' => RepairCategory::query()->value('id'),
        ])->assertSessionHasNoErrors();
        $this->assertSame(['RENTERLINE', 'YARDLINE'], WorkOrder::where('estimate_id', $estimate->id)->sole()->lines()
            ->get()->map(fn ($l) => EstimateLineItem::find($l->estimate_line_item_id)->component)->sort()->values()->all());
    }

    public function test_signed_copies_belong_to_one_customer(): void
    {
        $estimate = $this->threeParties();
        $copy = fn (?Customer $c, string $name) => Document::create([
            'documentable_type' => Estimate::class, 'documentable_id' => $estimate->id, 'customer_id' => $c?->id,
            'provider' => 'local', 'path' => $name, 'disk' => 'local', 'original_name' => $name, 'mime_type' => 'application/pdf',
            'size' => 1, 'document_type' => 'signed_approval', 'uploaded_by' => auth()->id(),
        ]);
        [$renters, $owners, $older] = [$copy($this->renter, 'renter-copy.pdf'), $copy($this->owner, 'owner-copy.pdf'), $copy(null, 'older-copy.pdf')];
        $token = $this->tokenOf($this->owner, $estimate);

        $this->get(route('portal.estimate.show', $token))->assertSee('owner-copy.pdf')
            ->assertDontSee('renter-copy.pdf')->assertDontSee('older-copy.pdf');
        foreach ([$renters, $older] as $document) {
            $this->get(route('portal.estimate.signed-doc.view', [$token, $document->id]))->assertForbidden();
        }

        // A new one replaces only their own, and is kept as theirs.
        Documents::shouldReceive('delete')->once()->withArgs(fn ($document) => $document->id === $owners->id);
        Documents::shouldReceive('uploadFor')->once()->withArgs(fn ($model, $file, $folder, $extra) => $extra['customer_id'] === $this->owner->id);
        $this->post(route('portal.estimate.upload-signed', $token), [
            'signed_document' => UploadedFile::fake()->create('new.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
    }

    public function test_the_photos_open_only_when_the_estimate_includes_them(): void
    {
        $estimate = $this->threeParties();
        $token = $this->tokenOf($this->owner, $estimate);
        foreach (['photos', 'photos.download-all'] as $page) {
            $this->get(route("portal.estimate.{$page}", $token))->assertNotFound();
        }
        $estimate->update(['attach_photos' => true]);
        $this->get(route('portal.estimate.photos', $token))->assertOk();
    }

    public function test_someone_no_longer_billed_loses_their_link(): void
    {
        $estimate = $this->threeParties();
        $token = $this->tokenOf($this->owner, $estimate);
        $this->get(route('portal.estimate.show', $token))->assertOk();

        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x']);
        $this->putLines($estimate, ['line_items' => [$this->line('U', 111, 'RENTERLINE')]]);
        $this->send($estimate)->assertSessionHas('success');

        foreach (['show', 'pdf', 'approval-form'] as $page) {
            $this->get(route("portal.estimate.{$page}", $token))->assertForbidden();
        }
        // Even a link that was never revoked.
        $this->get(route('portal.estimate.show', $this->tokenOf($this->owner, $estimate)))->assertForbidden();
        $this->get(route('portal.estimate.show', $this->tokenOf($this->renter, $estimate)))->assertOk()->assertSee('RENTERLINE');
    }

    public function test_links_and_lines_from_before_parties_are_the_estimates_customers(): void
    {
        $estimate = $this->threeParties();
        $estimate->lineItems()->where('component', 'RENTERLINE')->update(['bill_to_customer_id' => null, 'responsibility_code_id' => null]);
        $old = PortalToken::generate($estimate, 'renter@example.com')->token;

        $this->assertSame([$this->renter->id, $this->owner->id, Estimate::YARD], $estimate->fresh()->partyKeys());
        $this->get(route('portal.estimate.show', $old))->assertOk()->assertSee('RENTERLINE')
            ->assertDontSee('OWNERLINE')->assertDontSee('YARDLINE');
        $this->post(route('portal.estimate.approve', $old), $this->approver())->assertSessionHas('success');
        $this->assertSame(['approved', 'pending', 'pending'], $this->decisions($estimate));
    }

    /** Before R0, rejecting an estimate did not decide its lines. */
    public function test_an_older_rejected_estimate_does_not_ask_its_customer_again(): void
    {
        $estimate = $this->draft([$this->line('U')]);
        $estimate->update(['status' => 'rejected', 'sent_at' => now()]);
        $this->assertSame(['pending'], $this->decisions($estimate), 'Precondition.');

        $this->get(route('portal.estimate.show', $this->tokenOf($this->renter, $estimate)))->assertOk()
            ->assertSee('Rejected')->assertDontSee('Awaiting your decision')->assertDontSee('id="decideModal"', false);
    }

    public function test_the_qr_code_shows_only_that_customers_copy(): void
    {
        $estimate = $this->threeParties();
        $qr = app(EstimateDocument::class)->build($estimate, null, $this->owner->id)['verify_url'];

        $this->get($qr)->assertOk()->assertSee('Owner Lines')->assertSee('USD 222.00')
            ->assertDontSee('Renter Lanka')->assertDontSee('666.00');
        $this->get(str_replace("party={$this->owner->id}", "party={$this->renter->id}", $qr))->assertForbidden();
        $this->get(preg_replace('/&?party=\d+/', '', $qr))->assertForbidden();
        $this->get(EstimateDocument::verifyUrl($estimate, 1, Customer::factory()->create()->id))->assertNotFound();
    }

    // ── Staff ───────────────────────────────────────────────────────────────

    public function test_staff_say_whose_decision_they_are_recording(): void
    {
        $estimate = $this->threeParties();

        $this->patch(route('estimates.approve', $estimate))->assertSessionHas('error');
        $this->patch(route('estimates.reject', $estimate), ['rejected_reason' => 'x'])->assertSessionHas('error');
        $this->patch(route('estimates.approve', $estimate), ['party' => Customer::factory()->create()->id])->assertSessionHas('error');
        $this->assertSame(['pending', 'pending', 'pending'], $this->decisions($estimate));

        $this->get(route('estimates.show', $estimate))->assertOk()
            ->assertSee('id="partyDecideModal"', false)->assertDontSee('Mark Approved')->assertDontSee('id="rejectModal"', false);
        $this->patch(route('estimates.reject', $estimate), ['rejected_reason' => 'Too dear', 'party' => $this->owner->id])->assertSessionHas('success');
        $this->assertSame(['pending', 'rejected', 'pending'], $this->decisions($estimate));
    }

    public function test_one_partys_pdf_for_staff(): void
    {
        $estimate = $this->threeParties();
        $this->get(route('estimates.pdf', ['estimate' => $estimate, 'party' => $this->owner->id]))->assertOk();
        $this->get(route('estimates.pdf', ['estimate' => $estimate, 'party' => Estimate::YARD]))->assertOk();
        $this->get(route('estimates.pdf', ['estimate' => $estimate, 'party' => Customer::factory()->create()->id]))->assertNotFound();
        $this->get(route('estimates.version', [$estimate, 1]))->assertOk()->assertSee('Billed to')->assertSee('Owner Lines')->assertSee('666.00');
    }

    // ── Authorisation ───────────────────────────────────────────────────────

    public function test_an_approval_records_the_customers_authorisation(): void
    {
        $tax = ['tax_code_id' => TaxCode::where('is_active', true)->where('tax2_rate', '>', 0)->value('id')];
        $estimate = $this->draft([$tax + $this->line('U', 100), $tax + $this->line('U', 50), $this->line('O', 70)], ['tax_applicable' => 1]);
        $this->send($estimate);
        [$first, $second] = $estimate->orderedLines()->get()->all();
        $token = $this->tokenOf($this->renter, $estimate);
        $auth  = fn (Customer $c) => EstimateAuthorisation::where('estimate_id', $estimate->id)->where('customer_id', $c->id)->first();

        $this->post(route('portal.estimate.line-action', [$token, $first->id]), $this->approver(['action' => 'approved', 'authorisation_number' => 'PO-77']));
        $this->assertSame(['PO-77', $first->gross_amount, 'Line Officer', 1],
            [$auth($this->renter)->number, $auth($this->renter)->amount, $auth($this->renter)->authorised_by, $auth($this->renter)->version_no]);
        $this->assertNull($auth($this->owner));

        // The next line adds to it, and a blank number keeps the first.
        $this->post(route('portal.estimate.line-action', [$token, $second->id]), $this->approver(['action' => 'approved']));
        $this->assertEqualsWithDelta((float) $first->gross_amount + (float) $second->gross_amount, (float) $auth($this->renter)->amount, 0.001);
        $this->assertSame('PO-77', $auth($this->renter)->number);
        $this->get(route('portal.estimate.show', $token))->assertSee('No. PO-77');

        $this->patch(route('estimates.approve', $estimate), ['party' => $this->owner->id, 'authorisation_number' => 'REF-9']);
        $this->assertSame(['REF-9', '70.00', auth()->id()],
            [$auth($this->owner)->number, $auth($this->owner)->amount, $auth($this->owner)->recorded_by]);
        $this->assertSame('approved', $estimate->fresh()->status);
    }

    public function test_rejecting_everything_takes_the_authorisation_back(): void
    {
        $estimate = $this->draft([$this->line('U', 100), $this->line('U', 50)]);
        $this->send($estimate);
        $token = $this->tokenOf($this->renter, $estimate);
        $this->post(route('portal.estimate.line-action', [$token, $estimate->orderedLines()->value('id')]), $this->approver(['action' => 'approved']));
        $this->assertSame(1, $estimate->authorisations()->count());

        $this->post(route('portal.estimate.reject', $token), $this->approver(['notes' => 'No']));
        $this->assertSame(0, $estimate->authorisations()->count());
    }

    public function test_staff_can_correct_the_reference_but_not_the_amount(): void
    {
        $estimate = $this->threeParties();
        $this->decide($this->renter, $estimate, 'approved');
        $auth = $estimate->authorisations()->sole();
        $data = ['number' => 'PO-1', 'authorised_by' => 'Head Office', 'authorised_on' => today()->subDay()->toDateString(), 'amount' => 9999];

        $this->patch(route('estimates.authorisation', [$estimate, $auth]), $data)->assertSessionHas('success');
        $this->assertSame(['PO-1', 'Head Office', '111.00'], array_values($auth->fresh()->only(['number', 'authorised_by', 'amount'])));
        $this->assertDatabaseHas('audit_logs', ['reference' => $estimate->estimate_no, 'event' => 'updated']);

        $other = $this->draft([$this->line('U')]);
        $this->patch(route('estimates.authorisation', [$other, $auth]), $data)->assertNotFound();
        $this->patch(route('estimates.authorisation', [$estimate, $auth]), ['authorised_on' => today()->addDay()->toDateString()] + $data)
            ->assertSessionHasErrors('authorised_on');

        $viewer = \App\Models\User::factory()->create();
        $viewer->givePermissionTo('estimates.view');
        $this->actingAs($viewer)->patch(route('estimates.authorisation', [$estimate, $auth]), $data)->assertForbidden();
    }

    public function test_each_version_has_its_own_authorisation(): void
    {
        $estimate = $this->draft([$this->line('U', 100), $this->line('O', 50)]);
        $this->send($estimate);
        $this->decide($this->renter, $estimate, 'amended');
        $this->decide($this->owner, $estimate, 'amended');
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x']);
        $this->send($estimate);
        $this->decide($this->renter, $estimate, 'approved', ['authorisation_number' => 'V2']);

        $this->assertSame([[2, 'V2']], $estimate->authorisations()->get()->map(fn ($a) => [$a->version_no, $a->number])->all());
        $v1 = app(EstimateDocument::class)->build($estimate->fresh(), $estimate->versions()->where('version_no', 1)->sole(), $this->renter->id);
        $this->assertSame([], $v1['authorisations']);
    }

    // ── Sending ─────────────────────────────────────────────────────────────

    public function test_each_customer_is_sent_their_own_link(): void
    {
        $estimate = $this->threeParties(send: false);
        $this->send($estimate, [
            'send_to_email' => 'a@renter.test, b@renter.test', 'send_cc_email' => 'cc@renter.test',
            'recipients' => [$this->owner->id => ['to' => 'a@owner.test', 'cc' => 'cc@owner.test']],
        ])->assertSessionHas('success');

        $jobs = Bus::dispatchedSync(SendEstimateEmailJob::class)->keyBy(fn ($job) => $job->portalToken->customer_id);
        $this->assertSame([$this->renter->id, $this->owner->id], $jobs->keys()->all(), 'Nothing for the yard.');
        $this->assertSame(['a@renter.test', ['b@renter.test', 'cc@renter.test']], [$jobs[$this->renter->id]->portalToken->email, $jobs[$this->renter->id]->cc]);
        $this->assertSame(['a@owner.test', ['cc@owner.test']], [$jobs[$this->owner->id]->portalToken->email, $jobs[$this->owner->id]->cc]);
        $this->assertSame('Renter Lanka: a@renter.test, b@renter.test; Owner Lines: a@owner.test', $estimate->versions()->sole()->sent_to);
        $this->assertSame('a@renter.test, b@renter.test', $estimate->fresh()->send_to_email, 'Only the estimate customer\'s.');
    }

    /** The estimate customer's saved contacts must not be copied in on another's e-mail. */
    public function test_only_that_customers_contacts_are_copied_in(): void
    {
        foreach ([[$this->renter, 'saved@renter.test'], [$this->owner, 'saved@owner.test']] as [$customer, $email]) {
            CustomerEmailContact::create(['customer_id' => $customer->id, 'category' => 'estimate', 'email' => $email,
                'address_type' => 'cc', 'is_active' => true]);
        }
        $estimate = $this->threeParties();
        // Nothing is sent: the mailer only notes who it was asked to write to.
        $sent    = [];
        $pending = \Mockery::mock(\Illuminate\Mail\PendingMail::class);
        $pending->shouldReceive('cc')->andReturnUsing(function ($cc) use (&$sent, $pending) {
            $sent['cc'] = $cc;

            return $pending;
        });
        $pending->shouldReceive('send')->once();
        $mailer = \Mockery::mock(\Illuminate\Mail\Mailer::class);
        $mailer->shouldReceive('to')->once()->andReturnUsing(function ($to) use (&$sent, $pending) {
            $sent['to'] = $to;

            return $pending;
        });
        Mail::swap(\Mockery::mock(\Illuminate\Mail\MailManager::class, ['forgetMailers' => null, 'mailer' => $mailer]));
        $token = PortalToken::generate($estimate, 'a@owner.test', 30, $this->owner->id);

        (new SendEstimateEmailJob($estimate, $token, null, ['typed@owner.test']))->handle();

        $this->assertSame(['a@owner.test'], $sent['to']);
        $this->assertContains('saved@owner.test', $sent['cc']);
        $this->assertContains('typed@owner.test', $sent['cc']);
        $this->assertNotContains('saved@renter.test', $sent['cc']);
    }

    public function test_a_customer_left_blank_gets_a_link_to_share(): void
    {
        $estimate = $this->threeParties(send: false);
        $this->send($estimate, ['send_to_email' => '', 'recipients' => [$this->owner->id => ['to' => 'a@owner.test']]])->assertSessionHas('success');

        $this->assertCount(1, Bus::dispatchedSync(SendEstimateEmailJob::class));
        $this->assertSame(1, PortalToken::where('tokenable_id', $estimate->id)->where('customer_id', $this->renter->id)->whereNull('revoked_at')->count());
        $this->assertSame('Owner Lines: a@owner.test', $estimate->versions()->sole()->sent_to);
        $this->get(route('estimates.show', $estimate))->assertSee('To: Owner Lines: a@owner.test');

        $shared = $this->threeParties(send: false);
        $this->send($shared, ['without_email' => 1]);
        $this->get(route('estimates.show', $shared))->assertSee('Link shared without an e-mail')
            ->assertSee('customer&#039;s portal link', false)->assertDontSee('customer\\&#039;s', false);

        // A reminder is an e-mail: a link with no address has no button for it.
        $buttons = fn () => substr_count($this->get(route('estimates.show', $shared))->getContent(), 'Send Reminder');
        $this->assertSame(2, $buttons());
        PortalToken::where('tokenable_id', $shared->id)->where('customer_id', $this->owner->id)->update(['email' => '']);
        $this->assertSame(1, $buttons());

        $another = $this->threeParties(send: false);
        $this->send($another, ['send_to_email' => ''])->assertSessionHas('error');
        $this->assertSame('draft', $another->fresh()->status);
    }

    public function test_a_second_email_that_fails_does_not_undo_the_first(): void
    {
        $estimate = $this->threeParties(send: false);
        $calls = 0;
        $this->mock(\Illuminate\Contracts\Bus\Dispatcher::class)->shouldReceive('dispatchSync')->twice()
            ->andReturnUsing(function () use (&$calls) {
                if (++$calls === 2) {
                    throw new \RuntimeException('Connection refused');
                }
            });

        $this->send($estimate, ['recipients' => [$this->owner->id => ['to' => 'a@owner.test']]])
            ->assertSessionHas('success')->assertSessionHas('error', fn ($m) => str_contains($m, 'Owner Lines'));
        $this->assertSame(['sent', 1], [$estimate->fresh()->status, $estimate->versions()->count()]);
        foreach ([$this->renter, $this->owner] as $customer) {
            $this->assertSame(1, PortalToken::where('tokenable_id', $estimate->id)->where('customer_id', $customer->id)->whereNull('revoked_at')->count());
        }
    }

    public function test_revoking_and_reminding_are_for_one_customer(): void
    {
        $estimate = $this->threeParties();
        $this->decide($this->renter, $estimate, 'approved');
        $this->post(route('estimates.send-reminder', $estimate), ['party' => $this->renter->id])->assertSessionHas('error');
        $this->get(route('estimates.show', $estimate))->assertSee('Send Reminder');

        $this->patch(route('estimates.revoke-token', $estimate), ['party' => $this->owner->id]);
        $active = fn (Customer $c) => PortalToken::where('tokenable_id', $estimate->id)->where('customer_id', $c->id)->whereNull('revoked_at')->exists();
        $this->assertSame([true, false], [$active($this->renter), $active($this->owner)]);
    }

    public function test_an_estimate_with_only_the_yards_cost_needs_no_email(): void
    {
        $estimate = $this->draft([$this->line('D', 40)]);
        $this->assertSame([Estimate::YARD], $estimate->partyKeys());
        $this->get(route('estimates.show', $estimate))->assertOk()->assertSee('No customer is billed')->assertDontSee('/portal/estimate/');

        $this->send($estimate)->assertSessionHas('error');
        $this->send($estimate, ['without_email' => 1])->assertSessionHas('success');
        $this->patch(route('estimates.approve', $estimate))->assertSessionHas('success');
        $this->assertSame(['approved', 0], [$estimate->fresh()->status, PortalToken::where('tokenable_id', $estimate->id)->count()]);
        $this->assertSame(0, $estimate->authorisations()->count(), 'The yard needs none for its own cost.');
    }

    // ── Invoices (RepairInvoicePartiesTest has the rest) ────────────────────

    public function test_a_customer_is_never_invoiced_for_another_partys_lines(): void
    {
        $estimate = $this->threeParties();
        foreach ([$this->renter->id, $this->owner->id, Estimate::YARD] as $party) {
            $this->patch(route('estimates.approve', $estimate), ['party' => $party]);
        }
        $this->assertSame('approved', $estimate->fresh()->status);
        $this->openAccountingPeriodForToday();
        DB::table('exchange_rates')->updateOrInsert(
            ['rate_date' => today()->toDateString(), 'from_currency_code' => 'USD', 'to_currency_code' => 'LKR'],
            ['rate' => 300, 'created_at' => now(), 'updated_at' => now()]);
        [$renterLine, $ownerLine, $yardLine] = $estimate->orderedLines()->pluck('id')->all();

        $preview = $this->postJson(route('billing.repair.preview'), [
            'customer_id' => $this->renter->id, 'invoice_currency' => 'USD', 'period_basis' => 'approved',
            'period_from' => today()->toDateString(), 'period_to' => today()->toDateString(),
        ])->assertOk();
        $this->assertSame([$renterLine], collect($preview->json('estimates.0.lines'))->pluck('estimate_line_item_id')->all());
        $this->post(route('billing.repair.store'), [
            'customer_id' => $this->renter->id, 'invoice_currency' => 'USD', 'invoice_date' => today()->toDateString(),
            'line_item_ids' => [$ownerLine, $yardLine],
        ])->assertSessionHas('error');

        $this->post(route('repair-invoices.store'), ['estimate_id' => $estimate->id])->assertSessionHasNoErrors()->assertSessionMissing('error');
        $invoice = RepairInvoice::where('estimate_id', $estimate->id)->sole();
        $this->assertSame([$this->renter->id, [$renterLine]],
            [$invoice->customer_id, $invoice->lines()->pluck('estimate_line_item_id')->all()]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function code(string $type, string $code): int
    {
        return (int) MrCode::where('type', $type)->where('code', $code)->valueOrFail('id');
    }

    /** A complete line, priced by hand. */
    private function line(string $party, float $amount = 10, string $name = 'My line'): array
    {
        return [
            'location_cedex' => 'RB23', 'component_code_id' => $this->code('component', 'PAA'),
            'damage_code_id' => $this->code('damage', 'DT'), 'repair_code_id' => $this->code('repair', 'SN'),
            'responsibility_code_id' => $this->code('responsibility', $party),
            'repeats' => 1, 'measure_unit' => 'nos', 'component' => $name,
            'price_typed' => 1, 'material_amount' => $amount, 'override_reason' => 'Agreed',
            'repair_category_id' => RepairCategory::query()->value('id'),
        ];
    }

    private function payload(array $lines, array $over = []): array
    {
        return $over + [
            'survey_id' => $this->survey->id, 'container_id' => $this->container->id, 'customer_id' => $this->renter->id,
            'estimate_date' => today()->toDateString(), 'valid_until' => today()->addMonth()->toDateString(),
            'currency' => 'USD', 'exchange_rate' => 1, 'tax_applicable' => 0, 'priority' => 'normal',
            'attach_pdf' => 0, 'attach_photos' => 0, 'line_items' => $lines,
        ];
    }

    private function save(array $lines, array $over = []): TestResponse
    {
        return $this->post(route('estimates.store'), $this->payload($lines, $over));
    }

    private function draft(array $lines, array $over = []): Estimate
    {
        $this->save($lines, $over)->assertSessionHasNoErrors();

        return $this->latestEstimate();
    }

    private function latestEstimate(): Estimate
    {
        return Estimate::where('container_id', $this->container->id)->latest('id')->firstOrFail();
    }

    private function putLines(Estimate $estimate, array $over): void
    {
        $this->put(route('estimates.update', $estimate), $this->payload([$this->line('U')], $over))
            ->assertSessionHasNoErrors()->assertSessionMissing('error');
    }

    /** The renter 111.00, the owner 222.00 and the yard 333.00. */
    private function threeParties(bool $send = true): Estimate
    {
        $estimate = $this->draft([
            $this->line('U', 111, 'RENTERLINE'), $this->line('O', 222, 'OWNERLINE'), $this->line('D', 333, 'YARDLINE'),
        ]);
        if ($send) {
            $this->send($estimate)->assertSessionHas('success');
        }

        return $estimate->fresh();
    }

    private function send(Estimate $estimate, array $over = []): TestResponse
    {
        return $this->post(route('estimates.send', $estimate), $over + [
            'send_to_email' => 'renter@example.com', 'recipients' => [], 'confirm_defaults' => 1,
        ]);
    }

    private function tokenOf(Customer $customer, Estimate $estimate): string
    {
        return PortalToken::generate($estimate, $customer->email, 30, $customer->id)->token;
    }

    private function approver(array $over = []): array
    {
        return $over + ['approver_name' => 'Line Officer', 'approver_designation' => 'M&R Manager'];
    }

    /** A customer decides their only line. */
    private function decide(Customer $customer, Estimate $estimate, string $decision, array $over = []): void
    {
        $line = $estimate->lineItems()->forParty($customer->id)->sole();
        $this->post(route('portal.estimate.line-action', [$this->tokenOf($customer, $estimate), $line->id]),
            $this->approver($over + ['action' => $decision]))->assertSessionHas('success');
    }

    /** @return list<string> */
    private function decisions(Estimate $estimate): array
    {
        return $estimate->orderedLines()->pluck('approval_status')->all();
    }

    /** @return list<array{0: ?int, 1: bool}> */
    private function payers(Estimate $estimate): array
    {
        return $estimate->lineItems()->get()->map(fn ($l) => [$l->bill_to_customer_id, $l->is_yard_cost])->unique()->values()->all();
    }

    private function makeJob(Customer $customer, ?YardJob $parent = null): YardJob
    {
        $type = \App\Models\YardJobType::query()->firstOrFail();
        [$no, $seq] = ['JOB-' . uniqid(), random_int(10000, 99999)];

        return YardJob::create([
            'job_no' => $no, 'job_seq' => $seq, 'job_type_id' => $type->id, 'job_type_code' => $type->job_type_code,
            'type_short_code' => $type->type_short_code, 'customer_id' => $customer->id, 'parent_job_id' => $parent?->id,
            'status' => 'open', 'started_at' => now(), 'created_by' => auth()->id(),
        ]);
    }

    /** @return array<string, string> everything this customer is sent or shown */
    private function everyDocument(Estimate $estimate, Customer $customer): array
    {
        $token = PortalToken::generate($estimate, $customer->email, 30, $customer->id)->refresh();

        return [
            'PDF'           => view('estimates.pdf', [
                'doc' => app(EstimateDocument::class)->build($estimate, null, $customer->id), 'company' => CompanySetting::current(),
            ])->render(),
            'page'          => $this->get(route('portal.estimate.show', $token->token))->assertOk()->getContent(),
            'approval form' => $this->get(route('portal.estimate.approval-form', $token->token))->assertOk()->getContent(),
            'e-mail'        => (new EstimateIssuedMail($estimate, $token))->render(),
            'reminder'      => (new EstimateReminderMail($estimate, $token))->render(),
        ];
    }
}
