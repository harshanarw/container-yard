<?php

namespace Tests\Feature\Billing;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\GateMovement;
use App\Models\GlEntry;
use App\Models\MrCode;
use App\Models\RepairCategory;
use App\Models\RepairInvoice;
use App\Models\Survey;
use App\Models\TaxCode;
use App\Models\WorkOrder;
use App\Models\YardJob;
use App\Models\YardJobType;
use App\Services\Billing\RepairInvoiceService;
use App\Services\ContainerInquiryService;
use App\Services\CycleBilling;
use App\Services\JobLifecycleService;
use App\Services\JobPnlService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\FeatureTestCase;

/**
 * Repair invoices by billed customer (docs/estimate-iicl-plan.md, section
 * 18): each has their own, with their own tax status and terms; no line is
 * invoiced twice; and consolidated invoices reach the right jobs.
 */
class RepairInvoicePartiesTest extends FeatureTestCase
{
    private Customer $renter;

    private Customer $owner;

    private Container $container;

    private YardJob $job;

    private TaxCode $taxCode;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        $this->openAccountingPeriodForToday();
        DB::table('exchange_rates')->updateOrInsert(
            ['rate_date' => today()->toDateString(), 'from_currency_code' => 'USD', 'to_currency_code' => 'LKR'],
            ['rate' => 300, 'created_at' => now(), 'updated_at' => now()]);

        $this->renter    = Customer::factory()->create(['name' => 'Renter Lanka', 'tax_exempt' => false, 'payment_terms' => 'net30']);
        $this->owner     = Customer::factory()->create(['name' => 'Owner Lines', 'tax_exempt' => false, 'payment_terms' => 'net60']);
        $this->container = Container::factory()->create(['customer_id' => $this->renter->id, 'status' => 'in_yard', 'size' => '40']);
        $this->job       = $this->makeJob();
        $this->taxCode   = TaxCode::where('is_active', true)->where('tax2_rate', '>', 0)->firstOrFail();
    }

    // ── One invoice for each customer ───────────────────────────────────────

    public function test_each_customer_has_their_own_invoice_and_the_yard_none(): void
    {
        $estimate = $this->approvedEstimate();
        [$renterLine, $ownerLine] = $this->lineIds($estimate);

        $this->assertEqualsCanonicalizing(
            [[$this->renter->id, 1], [$this->owner->id, 1]],
            $this->waiting($estimate)->map(fn ($row) => [$row['customer']->id, $row['lines']])->all());

        $this->bill($estimate, $this->renter)->assertSessionHas('success');
        $this->assertSame([$this->owner->id], $this->waiting($estimate)->pluck('customer.id')->all(), 'The owner is still to be invoiced.');
        $this->bill($estimate, $this->owner)->assertSessionHas('success');

        $invoices = RepairInvoice::where('estimate_id', $estimate->id)->get()->keyBy('customer_id');
        $this->assertSame([$renterLine], $invoices[$this->renter->id]->lines->pluck('estimate_line_item_id')->all());
        $this->assertSame([$ownerLine], $invoices[$this->owner->id]->lines->pluck('estimate_line_item_id')->all());
        $this->assertSame([100.0, 200.0], [(float) $invoices[$this->renter->id]->subtotal, (float) $invoices[$this->owner->id]->subtotal]);
        // Each on their own terms.
        $this->assertSame([30, 60], [$this->daysToPay($invoices[$this->renter->id]), $this->daysToPay($invoices[$this->owner->id])]);

        $this->assertCount(0, $this->waiting($estimate), "The yard's own cost is never invoiced.");
        $this->bill($estimate, $this->owner)->assertSessionHas('error');
        $this->assertSame(2, RepairInvoice::where('estimate_id', $estimate->id)->count());
    }

    public function test_a_customer_not_on_the_estimate_cannot_be_invoiced(): void
    {
        $estimate = $this->approvedEstimate();
        $stranger = Customer::factory()->create();

        $this->bill($estimate, $stranger)->assertSessionHas('error');
        $this->post(route('repair-invoices.store'), ['bill' => 'nonsense'])->assertSessionHasErrors('estimate_id');
        $this->assertSame(0, RepairInvoice::where('estimate_id', $estimate->id)->count());
    }

    public function test_nothing_is_invoiced_until_the_estimate_is_decided(): void
    {
        $estimate = $this->approvedEstimate();
        $estimate->update(['status' => 'under_review']);   // one party has not decided yet
        $this->assertSame('approved', $estimate->lineItems()->first()->approval_status, 'Precondition: this party already has.');

        $this->assertCount(0, $this->waiting($estimate));
        $this->bill($estimate, $this->renter)->assertSessionHasErrors('estimate_id');
        $this->consolidate($this->renter, $this->lineIds($estimate))->assertSessionHas('error');
    }

    public function test_a_tax_exempt_customer_is_not_taxed_beside_one_who_is(): void
    {
        $estimate = $this->approvedEstimate();
        $this->owner->update(['tax_exempt' => true]);

        $this->bill($estimate, $this->renter)->assertSessionMissing('warning');
        // Exempt only since they approved it, so the user is told why it is less.
        $this->bill($estimate, $this->owner)->assertSessionHas('warning', fn ($w) => str_contains($w, 'tax-exempt'));

        $invoices = RepairInvoice::where('estimate_id', $estimate->id)->get()->keyBy('customer_id');
        $taxed    = $invoices[$this->renter->id];
        $this->assertGreaterThan(0, (float) $taxed->vat_total);
        $this->assertEqualsWithDelta($estimate->lineItems()->first()->gross_amount, $taxed->grand_total, 0.001, 'What they approved.');
        $this->assertSame([0.0, 200.0, false], [(float) $invoices[$this->owner->id]->tax_amount,
            (float) $invoices[$this->owner->id]->grand_total, $invoices[$this->owner->id]->tax_applicable]);

        // The consolidated preview and invoice agree.
        $another = $this->approvedEstimate();
        $this->assertEqualsWithDelta(200, $this->preview($this->owner)->json('totals.grand_total'), 0.001);
        $this->consolidate($this->owner, $this->lineIds($another))->assertSessionHas('success');
        $this->assertSame(0.0, (float) RepairInvoice::periodic()->latest('id')->first()->tax_amount);
    }

    public function test_a_changed_tax_rate_is_pointed_out(): void
    {
        $estimate = $this->approvedEstimate();
        $this->taxCode->update(['tax2_rate' => (float) $this->taxCode->tax2_rate + 2]);

        $this->bill($estimate, $this->renter)->assertSessionHas('warning', fn ($w) => str_contains($w, 'tax has changed'));
    }

    // ── Never twice ─────────────────────────────────────────────────────────

    public function test_a_cancelled_invoice_lets_the_lines_be_invoiced_again(): void
    {
        $estimate = $this->approvedEstimate();
        $this->bill($estimate, $this->renter);
        $first = RepairInvoice::where('estimate_id', $estimate->id)->sole();
        $this->get(route('repair-invoices.create'))->assertDontSee("value=\"{$estimate->id}:{$this->renter->id}\"", false);

        $this->patch(route('repair-invoices.cancel', $first));
        $this->get(route('repair-invoices.create'))->assertSee("value=\"{$estimate->id}:{$this->renter->id}\"", false);
        $this->bill($estimate, $this->renter)->assertSessionHas('success');
        $this->assertSame(2, RepairInvoice::where('estimate_id', $estimate->id)->count());
    }

    public function test_a_line_is_invoiced_once_by_either_route(): void
    {
        $estimate = $this->approvedEstimate();
        $ids      = $this->lineIds($estimate);

        // Asked for every line, it takes only the owner's.
        $this->consolidate($this->owner, $ids)->assertSessionHas('success');
        $consolidated = RepairInvoice::periodic()->latest('id')->firstOrFail();
        $this->assertSame([$ids[1]], $consolidated->lines->pluck('estimate_line_item_id')->all());

        $this->bill($estimate, $this->owner)->assertSessionHas('error');
        $this->consolidate($this->owner, $ids)->assertSessionHas('error');

        // Editing the draft can keep its own line, and not take another customer's.
        $this->put(route('billing.repair.update', $consolidated), [
            'invoice_date' => today()->toDateString(), 'line_item_ids' => $ids,
        ])->assertSessionHas('success');
        $this->assertSame([$ids[1]], $consolidated->lines()->pluck('estimate_line_item_id')->all());
    }

    public function test_free_lines_alone_make_no_invoice(): void
    {
        $estimate = $this->approvedEstimate([['U', $this->renter, 0]]);

        $this->assertCount(0, $this->waiting($estimate));
        $this->bill($estimate, $this->renter)->assertSessionHas('error');
    }

    // ── What the invoice says ───────────────────────────────────────────────

    public function test_quantity_times_price_is_the_amount_and_the_size_is_described(): void
    {
        $estimate = $this->approvedEstimate();
        $estimate->lineItems()->first()->update(['repeats' => 2, 'size' => 3, 'qty' => 6, 'measure_unit' => 'lft']);
        $this->bill($estimate, $this->renter);

        $line = RepairInvoice::where('estimate_id', $estimate->id)->sole()->lines->sole();
        $this->assertSame([1.0, 100.0, 100.0], [(float) $line->qty, (float) $line->unit_price, (float) $line->line_amount]);
        $this->assertSame('Line for U · ' . $estimate->lineItems()->first()->sizeLabel(), $line->description);
        $this->assertStringContainsString('6 LFT', $line->description);
    }

    public function test_the_invoice_has_that_customers_authorisation_as_it_was_when_issued(): void
    {
        $estimate = $this->approvedEstimate();
        foreach ([[$this->renter, 'PO-RENTER'], [$this->owner, 'PO-OWNER']] as [$customer, $number]) {
            $estimate->authorisations()->create([
                'version_no' => $estimate->version_no, 'customer_id' => $customer->id, 'number' => $number,
                'amount' => 1, 'currency' => 'USD', 'authorised_on' => today(), 'recorded_by' => auth()->id(),
            ]);
        }
        $this->bill($estimate, $this->renter);
        $invoice = RepairInvoice::where('estimate_id', $estimate->id)->sole();
        $this->assertSame(['PO-RENTER'], $invoice->lines()->pluck('authorisation_no')->all());

        $renters = $estimate->authorisations()->where('customer_id', $this->renter->id);
        $renters->update(['number' => 'PO-CORRECTED']);
        $this->patch(route('repair-invoices.issue', $invoice))->assertSessionHas('success');
        $renters->update(['number' => 'PO-TOO-LATE']);

        $this->get(route('repair-invoices.show', $invoice))->assertSee('PO-CORRECTED')->assertDontSee('PO-OWNER')->assertDontSee('PO-TOO-LATE');
        $this->get(route('repair-invoices.show', $invoice))->assertDontSee('LKR ' . number_format($invoice->grand_total, 2));
        $this->get(route('repair-invoices.ird-print', $invoice))->assertOk()->assertHeader('content-type', 'application/pdf');
    }

    public function test_the_estimate_shows_its_invoices_and_what_is_left(): void
    {
        $estimate = $this->approvedEstimate();
        $this->consolidate($this->owner, $this->lineIds($estimate));
        $invoice = RepairInvoice::periodic()->latest('id')->firstOrFail();

        $this->get(route('estimates.show', $estimate))->assertOk()
            ->assertSee($invoice->invoice_no)->assertSee('consolidated')
            ->assertSee('data-to-invoice="' . $this->renter->id . '"', false)
            ->assertDontSee('data-to-invoice="' . $this->owner->id . '"', false);
    }

    // ── Consolidated billing ────────────────────────────────────────────────

    public function test_the_preview_finds_a_customer_billed_on_anothers_estimate(): void
    {
        $estimate = $this->approvedEstimate();
        $this->assertNotSame($this->owner->id, $estimate->customer_id, 'Precondition: the estimate is the renter\'s.');

        $found = $this->preview($this->owner)->json('estimates');
        $this->assertSame([$estimate->id, 'Renter Lanka'], [$found[0]['estimate_id'], $found[0]['estimate_customer']]);
        $this->assertSame([$this->lineIds($estimate)[1]], array_column($found[0]['lines'], 'estimate_line_item_id'));
        $this->assertNull($this->preview($this->renter)->json('estimates.0.estimate_customer'));
    }

    public function test_only_this_customers_work_decides_if_it_is_ready(): void
    {
        $estimate = $this->approvedEstimate();
        [$renterLine, $ownerLine] = $this->lineIds($estimate);
        $this->makeWorkOrder($estimate, [$renterLine], 'cancelled');   // a cancelled one counts for nothing
        $this->makeWorkOrder($estimate, [$renterLine], 'closed');
        $this->makeWorkOrder($estimate, [$ownerLine], 'in_progress');

        $ready = fn (Customer $c) => count($this->preview($c, ['only_completed_wo' => true])->json('estimates'));
        $this->assertSame([1, 0], [$ready($this->renter), $ready($this->owner)]);
        $this->assertSame('In progress', $this->preview($this->owner)->json('estimates.0.wo_status'));
    }

    public function test_a_line_with_no_work_order_is_not_ready(): void
    {
        $estimate = $this->approvedEstimate([['U', $this->renter, 10], ['U', $this->renter, 20]]);
        $this->makeWorkOrder($estimate, [$this->lineIds($estimate)[0]], 'closed');

        $this->assertSame([], $this->preview($this->renter, ['only_completed_wo' => true])->json('estimates'));
        $this->assertSame('Some lines have no work order', $this->preview($this->renter)->json('estimates.0.wo_status'));
    }

    // ── Work orders ─────────────────────────────────────────────────────────

    public function test_a_cancelled_work_order_gives_its_lines_back(): void
    {
        $estimate = $this->approvedEstimate();
        $new = fn () => $this->post(route('work-orders.store'), [
            'estimate_id' => $estimate->id, 'priority' => 'normal', 'repair_category_id' => RepairCategory::query()->value('id'),
        ]);
        $new()->assertSessionHasNoErrors();
        $first = WorkOrder::where('estimate_id', $estimate->id)->sole();
        $this->assertSame(3, $first->lines()->count(), "The yard's own cost is repaired too.");
        $new()->assertSessionHasErrors('repair_category_id');

        $this->patch(route('work-orders.update-status', $first), ['status' => 'cancelled'])->assertSessionHas('success');
        $this->get(route('work-orders.create'))->assertSee($estimate->estimate_no);
        $new()->assertSessionHasNoErrors();
        $this->assertSame(3, WorkOrder::where('estimate_id', $estimate->id)->latest('id')->first()->lines()->count());
    }

    public function test_the_work_order_shows_the_size_of_each_repair(): void
    {
        $estimate = $this->approvedEstimate([['U', $this->renter, 10]]);
        $line = $estimate->lineItems()->sole();
        $line->update(['repeats' => 2, 'size' => 3, 'qty' => 6, 'measure_unit' => 'lft']);
        $order = $this->makeWorkOrder($estimate, [$line->id], 'pending');

        $this->get(route('work-orders.show', $order))->assertOk()->assertSee($line->fresh()->sizeLabel());
        $this->getJson(route('work-orders.preview-lines', [$estimate, RepairCategory::query()->value('id')]))->assertJsonPath('lines', []);
    }

    public function test_the_edit_screen_never_changes_the_status(): void
    {
        $estimate = $this->approvedEstimate([['U', $this->renter, 10]]);
        $order    = $this->makeWorkOrder($estimate, $this->lineIds($estimate), 'in_progress');
        $this->get(route('work-orders.edit', $order))->assertOk()->assertDontSee('name="status"', false);

        foreach (['closed', 'completed', 'cancelled'] as $status) {
            $this->put(route('work-orders.update', $order), ['priority' => 'urgent', 'status' => $status])->assertSessionHas('success');
            $this->assertSame(['in_progress', 'urgent'], [$order->fresh()->status, $order->fresh()->priority]);
        }
        $this->patch(route('work-orders.update-status', $order), ['status' => 'closed'])->assertSessionHas('error');
        $this->assertNull($order->fresh()->closed_by);

        // Through its steps, then QC.
        $this->patch(route('work-orders.update-status', $order), ['status' => 'completed'])->assertSessionHas('success');
        $this->post(route('work-orders.submit-qc', $order), ['line_results' => [$order->lines()->value('id') => 'passed']])
            ->assertSessionHas('success');
        $this->assertSame(['closed', auth()->id()], [$order->fresh()->status, $order->fresh()->qc_by]);
        $this->assertNotNull($order->fresh()->completed_date);
    }

    // ── Jobs, the ledger and P&L ────────────────────────────────────────────

    public function test_a_consolidated_invoice_posts_each_line_to_its_own_job(): void
    {
        $first     = $this->approvedEstimate([['U', $this->renter, 100]]);
        $secondJob = $this->makeJob();
        $secondBox = Container::factory()->create(['customer_id' => $this->renter->id]);
        $second    = $this->approvedEstimate([['U', $this->renter, 40]], $secondJob, $secondBox);

        $this->consolidate($this->renter, [...$this->lineIds($first), ...$this->lineIds($second)])->assertSessionHas('success');
        $invoice = RepairInvoice::periodic()->latest('id')->firstOrFail();
        $this->assertNull($invoice->yard_job_id, 'Precondition: the invoice itself has no job.');

        $pnl = app(JobPnlService::class);
        $sscl = fn (float $net) => round($net * (float) $this->taxCode->tax1_rate / 100, 2);
        $this->assertEqualsWithDelta(100 * 300, $pnl->compute($this->job)['pending_revenue'], 0.01, 'A draft, in the base currency.');
        $row = $pnl->summary(['include_empty' => true])['rows']->first(fn ($r) => $r['job']->id === $secondJob->id);
        $this->assertEqualsWithDelta(40 * 300, $row['pending_revenue'], 0.01);

        $this->patch(route('repair-invoices.issue', $invoice))->assertSessionHas('success')->assertSessionMissing('warning');
        $posted = fn (YardJob $job) => (float) GlEntry::where('yard_job_id', $job->id)->sum('credit');
        $this->assertEqualsWithDelta((100 + $sscl(100)) * 300, $posted($this->job), 0.01);
        $this->assertEqualsWithDelta((40 + $sscl(40)) * 300, $posted($secondJob), 0.01);
        $this->assertTrue(GlEntry::where('yard_job_id', $secondJob->id)->where('container_id', $secondBox->id)->exists());

        $after = $pnl->compute($this->job);
        $this->assertEqualsWithDelta((100 + $sscl(100)) * 300, $after['realized_revenue'], 0.01);
        $this->assertSame([0.0, 0.0], [$after['pending_revenue'], $after['repair_unbilled']]);
    }

    public function test_the_job_shows_approved_repairs_not_invoiced_and_the_yards_own(): void
    {
        $estimate = $this->approvedEstimate();
        $pnl = fn () => app(JobPnlService::class)->compute($this->job);

        $this->assertSame([300 * 300.0, 50 * 300.0, 0.0], [$pnl()['repair_unbilled'], $pnl()['repair_yard_cost'], $pnl()['realized_margin']]);
        $this->get(route('yard.jobs.show', $this->job))->assertOk()
            ->assertSee('id="repair_unbilled"', false)->assertSee('id="repair_yard_cost"', false);

        $this->bill($estimate, $this->renter);
        $this->assertSame([200 * 300.0, 100 * 300.0], [$pnl()['repair_unbilled'], $pnl()['pending_revenue']]);

        // With no rate it says so: never counted at 1.
        $estimate->update(['currency' => 'XAF']);
        $this->assertSame(0.0, $pnl()['repair_unbilled']);
        $this->assertStringContainsString('there is no XAF rate', $pnl()['repair_warnings'][0]);
    }

    public function test_a_job_billed_on_a_consolidated_invoice_counts_as_billed(): void
    {
        [$estimate, $arrival] = $this->surveyedEstimate();
        $jobs = app(JobLifecycleService::class);
        $this->assertSame([[], false], [$jobs->billing($this->job), array_key_exists('repair', CycleBilling::for($arrival))]);

        $this->consolidate($this->owner, $this->lineIds($estimate))->assertSessionHas('success');
        $invoice = RepairInvoice::periodic()->latest('id')->firstOrFail();
        $this->assertContains('Repair', $jobs->billing($this->job));
        $this->assertArrayHasKey('repair', CycleBilling::for($arrival));

        // Part paid is still billed; cancelled is not.
        $invoice->update(['status' => 'partially_paid']);
        $this->assertArrayHasKey('repair', CycleBilling::for($arrival));
        $invoice->update(['status' => 'cancelled']);
        $this->assertSame([[], false], [$jobs->billing($this->job), array_key_exists('repair', CycleBilling::for($arrival))]);
    }

    public function test_the_container_history_counts_only_its_own_lines_in_lkr(): void
    {
        $this->taxCode->update(['tax1_rate' => 0, 'tax2_rate' => 0]);
        $first  = $this->approvedEstimate([['U', $this->renter, 100]]);
        $second = $this->approvedEstimate([['U', $this->renter, 40]], null, Container::factory()->create(['customer_id' => $this->renter->id]));
        $this->consolidate($this->renter, [...$this->lineIds($first), ...$this->lineIds($second)])->assertSessionHas('success');

        $money = fn () => app(ContainerInquiryService::class)->getContainerHistory($this->container->container_no)['financials'];
        $this->assertCount(1, $money()['repair_invoices']);
        $this->assertSame([100.0, 100 * 300.0], [$money()['repair_billed'], $money()['repair_billed_lkr']]);
        $this->assertSame(100 * 300.0, app(JobPnlService::class)->compute($this->surveyedJob())['repair_invoiced']);

        RepairInvoice::periodic()->latest('id')->first()->update(['status' => 'cancelled']);
        $this->assertSame(0.0, $money()['repair_billed_lkr']);
    }

    /** The migration's own step, without its schema changes. */
    public function test_older_lines_take_their_job_from_the_invoice_or_the_estimate(): void
    {
        $single = $this->approvedEstimate([['U', $this->renter, 10]]);
        $this->bill($single, $this->renter);
        $other = $this->approvedEstimate([['U', $this->renter, 20]], $otherJob = $this->makeJob());
        $this->consolidate($this->renter, $this->lineIds($other));
        DB::table('repair_invoice_lines')->update(['yard_job_id' => null]);

        $source = file_get_contents(database_path('migrations/2024_01_01_000336_repair_invoice_line_job.php'));
        $this->assertSame(1, preg_match("/DB::statement\\('(.+?)'\\)/s", $source, $sql));
        DB::statement($sql[1]);

        $jobOf = fn (Estimate $e) => DB::table('repair_invoice_lines')->whereIn('estimate_line_item_id', $this->lineIds($e))->value('yard_job_id');
        $this->assertSame([$this->job->id, $otherJob->id], [$jobOf($single), $jobOf($other)]);
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    /**
     * Approved by everyone. By default: 100 for the renter (whose estimate it
     * is), 200 for the owner and 50 at the yard's own cost.
     *
     * @param  ?list<array{0: string, 1: ?Customer, 2: float}>  $lines
     */
    private function approvedEstimate(?array $lines = null, ?YardJob $job = null, ?Container $box = null): Estimate
    {
        $box ??= $this->container;
        $estimate = Estimate::create([
            'estimate_no' => 'EST-' . substr(uniqid(), -8), 'version_no' => 1, 'yard_job_id' => ($job ?? $this->job)->id,
            'container_id' => $box->id, 'container_no' => $box->container_no, 'customer_id' => $this->renter->id,
            'size' => '40', 'type_code' => 'HC', 'estimate_date' => today(), 'valid_until' => today()->addDays(30),
            'currency' => 'USD', 'exchange_rate' => 1, 'tax_applicable' => true, 'priority' => 'normal',
            'status' => 'approved', 'approved_date' => now(), 'grand_total' => 350, 'created_by' => auth()->id(),
        ]);

        foreach ($lines ?? [['U', $this->renter, 100], ['O', $this->owner, 200], ['D', null, 50]] as $i => [$party, $payer, $amount]) {
            $sscl = $payer ? round($amount * $this->taxCode->tax1_rate / 100, 2) : 0;
            $vat  = $payer ? round(($amount + $sscl) * $this->taxCode->tax2_rate / 100, 2) : 0;
            $estimate->lineItems()->create([
                'line_no' => $i + 1, 'component' => "Line for {$party}", 'repair_type' => 'repair',
                'responsibility_code_id' => MrCode::where('type', 'responsibility')->where('code', $party)->valueOrFail('id'),
                'bill_to_customer_id' => $payer?->id, 'is_yard_cost' => $payer === null,
                'repair_category_id' => RepairCategory::query()->value('id'),
                'repeats' => 1, 'qty' => 1, 'measure_unit' => 'nos', 'unit_price' => $amount, 'material_amount' => $amount,
                'line_amount' => $amount, 'tax_code_id' => $this->taxCode->id,
                'tax1_amount' => $sscl, 'tax2_amount' => $vat, 'gross_amount' => $amount + $sscl + $vat,
                'approval_status' => 'approved',
            ]);
        }

        return $estimate->fresh();
    }

    /** @return array{0: Estimate, 1: GateMovement} from a survey of an arrival on the job */
    private function surveyedEstimate(): array
    {
        $arrival = $this->arriveOnJob();
        $survey  = Survey::create([
            'survey_no' => 'SRV-I' . substr(uniqid(), -6), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->renter->id, 'gate_movement_id' => $arrival->id, 'yard_job_id' => $this->job->id,
            'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
        $estimate = $this->approvedEstimate();
        $estimate->update(['survey_id' => $survey->id]);

        return [$estimate, $arrival];
    }

    private function surveyedJob(): YardJob
    {
        $this->arriveOnJob();

        return $this->job;
    }

    private function arriveOnJob(): GateMovement
    {
        return GateMovement::create([
            'container_id' => $this->container->id, 'container_no' => $this->container->container_no,
            'customer_id' => $this->renter->id, 'movement_type' => 'in', 'size' => '40', 'container_type' => 'HC',
            'yard_job_id' => $this->job->id, 'gate_in_time' => now()->subDay(), 'created_by' => auth()->id(),
        ]);
    }

    private function makeJob(): YardJob
    {
        $type = YardJobType::query()->firstOrFail();
        [$no, $seq] = ['JOB-' . uniqid(), random_int(10000, 99999)];

        return YardJob::create([
            'job_no' => $no, 'job_seq' => $seq, 'job_type_id' => $type->id, 'job_type_code' => $type->job_type_code,
            'type_short_code' => $type->type_short_code, 'customer_id' => $this->renter->id,
            'status' => 'open', 'started_at' => now(), 'created_by' => auth()->id(),
        ]);
    }

    private function makeWorkOrder(Estimate $estimate, array $lineIds, string $status): WorkOrder
    {
        $order = WorkOrder::create([
            'wo_no' => 'WO-' . substr(uniqid(), -8), 'estimate_id' => $estimate->id, 'container_id' => $estimate->container_id,
            'container_no' => $estimate->container_no, 'customer_id' => $estimate->customer_id,
            'repair_category_id' => RepairCategory::query()->value('id'), 'status' => $status, 'priority' => 'normal',
            'completed_date' => $status === 'closed' ? today() : null, 'created_by' => auth()->id(),
        ]);
        foreach ($lineIds as $id) {
            $order->lines()->create(['estimate_line_item_id' => $id, 'qty' => 1, 'status' => 'pending']);
        }

        return $order;
    }

    /** @return list<int> */
    private function lineIds(Estimate $estimate): array
    {
        return EstimateLineItem::where('estimate_id', $estimate->id)->orderBy('line_no')->pluck('id')->all();
    }

    private function waiting(Estimate $estimate)
    {
        return app(RepairInvoiceService::class)->waiting($estimate);
    }

    private function bill(Estimate $estimate, Customer $customer): TestResponse
    {
        return $this->post(route('repair-invoices.store'), ['bill' => "{$estimate->id}:{$customer->id}"]);
    }

    private function consolidate(Customer $customer, array $lineIds): TestResponse
    {
        return $this->post(route('billing.repair.store'), [
            'customer_id' => $customer->id, 'invoice_currency' => 'USD', 'invoice_date' => today()->toDateString(),
            'line_item_ids' => $lineIds,
        ]);
    }

    private function preview(Customer $customer, array $over = []): TestResponse
    {
        return $this->postJson(route('billing.repair.preview'), $over + [
            'customer_id' => $customer->id, 'invoice_currency' => 'USD', 'period_basis' => 'approved',
            'period_from' => today()->toDateString(), 'period_to' => today()->toDateString(),
        ])->assertOk();
    }

    private function daysToPay(RepairInvoice $invoice): int
    {
        return (int) $invoice->invoice_date->diffInDays($invoice->due_date);
    }
}
