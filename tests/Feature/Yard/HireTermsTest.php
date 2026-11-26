<?php

namespace Tests\Feature\Yard;

use App\Models\Container;
use App\Models\ContainerHire;
use App\Models\Currency;
use App\Models\Customer;
use App\Models\ExchangeRate;
use App\Models\GateMovement;
use App\Models\LessorOnHire;
use App\Models\SupplierInvoice;
use App\Models\SupplierInvoiceLine;
use App\Models\YardJob;
use App\Models\YardJobType;
use App\Models\YardStorage;
use App\Services\ContainerHireService;
use App\Services\JobPnlService;
use App\Services\LessorOnHireService;
use Illuminate\Support\Carbon;
use Tests\Support\FeatureTestCase;

/**
 * Hire terms (Rule 6.5 – 6.7): currency, rate tiers and the part-month rule,
 * entered on the screens, used by the job P&L, and kept separately for the
 * lessor and for each customer.
 *
 * Before this the tiers existed only in the database: no screen wrote them, so
 * Container Hire Charges could price nothing, and the only rate a user could
 * enter was a per-diem with no currency that billing never read.
 */
class HireTermsTest extends FeatureTestCase
{
    private Customer $line;
    private Customer $renter;
    private Container $container;

    /** 1 month at 150, then 6 a day: the worked example. */
    private const TERMS = [
        'hire_currency'     => 'USD',
        'partial_tier_rule' => 'daily_fallback',
        'tiers'             => [
            ['unit' => 'monthly', 'rate' => '150', 'max_units' => '1'],
            ['unit' => 'daily',   'rate' => '6',   'max_units' => ''],
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-30 10:00:00');
        $this->actingAsSystemAdmin();

        Currency::firstOrCreate(['code' => 'USD'], ['name' => 'US Dollar', 'symbol' => '$', 'is_active' => true]);

        $this->line      = Customer::factory()->create(['name' => 'Maersk Line']);
        $this->renter    = Customer::factory()->create(['name' => 'ABC Traders']);
        $this->container = Container::factory()->create(['customer_id' => $this->line->id, 'status' => 'in_yard']);

        $this->arrive();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Entering terms ──────────────────────────────────────────────────────

    public function test_terms_given_with_the_lease_are_saved(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm() + self::TERMS)
            ->assertSessionHasNoErrors()->assertSessionMissing('error');

        $lease = LessorOnHire::firstOrFail();
        $this->assertSame('USD', $lease->hire_currency);
        $this->assertSame(['monthly', 'daily'], $lease->rateTiers->pluck('unit')->all());
        $this->assertSame([1, null], $lease->rateTiers->pluck('max_units')->all());
    }

    /** Rates are often agreed later: the lease saves, and says it has none. */
    public function test_a_lease_without_terms_saves_and_warns(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm())->assertSessionHasNoErrors();

        $lease = LessorOnHire::firstOrFail();
        $this->assertFalse($lease->hasRates());

        $this->get(route('yard.lessor-hires.show', $lease))->assertOk()
            ->assertSee('No hire terms yet');
    }

    public function test_terms_can_be_added_later_from_the_lease(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm());
        $lease = LessorOnHire::firstOrFail();

        $this->put(route('yard.lessor-hires.terms', $lease), self::TERMS)->assertSessionHasNoErrors();

        $this->assertSame(2, $lease->fresh()->rateTiers()->count());
        $this->get(route('yard.lessor-hires.show', $lease))->assertOk()
            ->assertDontSee('No hire terms yet')
            ->assertSee('1 month(s) @ 150.00');
    }

    public function test_only_the_last_rate_may_be_open_ended(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm());
        $lease = LessorOnHire::firstOrFail();

        $this->from(route('yard.lessor-hires.show', $lease))->put(route('yard.lessor-hires.terms', $lease), [
            'hire_currency' => 'USD',
            'tiers' => [
                ['unit' => 'daily', 'rate' => '6', 'max_units' => ''],
                ['unit' => 'monthly', 'rate' => '150', 'max_units' => '1'],
            ],
        ])->assertSessionHasErrors('tiers.0.max_units');

        $this->assertSame(0, $lease->fresh()->rateTiers()->count());
    }

    public function test_bad_terms_on_the_form_create_no_lease(): void
    {
        $this->from(route('yard.lessor-hires.create'))->post(route('yard.lessor-hires.store'), $this->leaseForm() + [
            'tiers' => [['unit' => 'daily', 'rate' => '0', 'max_units' => '']],
        ])->assertSessionHasErrors('tiers.0.rate');

        $this->assertSame(0, LessorOnHire::count());
    }

    /** The invoiced days were priced on these terms: they cannot change under them. */
    public function test_a_billed_lease_has_its_terms_locked(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm() + self::TERMS);
        $lease = LessorOnHire::firstOrFail();

        $invoice = SupplierInvoice::create([
            'invoice_no' => 'SI-TERMS-1', 'customer_id' => $this->line->id, 'invoice_date' => '2026-09-30',
            'currency' => 'USD', 'exchange_rate' => 300, 'subtotal' => 150, 'total_amount' => 150,
            'status' => 'draft', 'created_by' => auth()->id(),
        ]);
        SupplierInvoiceLine::create([
            'supplier_invoice_id' => $invoice->id, 'yard_job_id' => $lease->yard_job_id,
            'lessor_on_hire_id' => $lease->id, 'billed_from' => '2026-09-10', 'billed_to' => '2026-09-30',
            'description' => 'Hire', 'expense_account_id' => \App\Models\Account::where('is_posting', true)->value('id'),
            'amount' => 150, 'gross_amount' => 150,
        ]);

        $this->from(route('yard.lessor-hires.show', $lease))
            ->put(route('yard.lessor-hires.terms', $lease), ['tiers' => [['unit' => 'daily', 'rate' => '1', 'max_units' => '']]])
            ->assertSessionHasErrors('tiers');

        $this->assertSame(2, $lease->fresh()->rateTiers()->count());
    }

    // ── The P&L: base currency, original beside it ─────────────────────────

    public function test_usd_terms_show_on_the_job_pnl_in_lkr_with_the_usd_amount(): void
    {
        ExchangeRate::create(['rate_date' => '2026-09-01', 'from_currency_code' => 'USD', 'to_currency_code' => 'LKR', 'rate' => 300]);

        // On hire 10 Sep, today 30 Sep: 21 days, under the 30-day month, so
        // daily_fallback passes them to the daily rate: 21 x 6 = 126 USD.
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm() + self::TERMS);
        $lease = LessorOnHire::firstOrFail();

        $a = app(JobPnlService::class)->compute($lease->yardJob)['lessor_accrual'];
        $this->assertSame(21, $a['days']);
        $this->assertSame('USD', $a['currency']);
        $this->assertEqualsWithDelta(126.0, $a['accrued'], 0.01);
        $this->assertEqualsWithDelta(37800.0, $a['accrued_base'], 0.01);

        $this->get(route('yard.jobs.show', $lease->yardJob))->assertOk()
            ->assertSee('LKR 37,800.00')
            ->assertSee('USD 126.00 @ 300.00');
    }

    /** A missing rate is said, never treated as 1. */
    public function test_a_missing_exchange_rate_is_flagged_not_assumed(): void
    {
        ExchangeRate::where('from_currency_code', 'USD')->delete();

        $this->post(route('yard.lessor-hires.store'), $this->leaseForm() + self::TERMS);
        $a = LessorOnHire::firstOrFail()->costAccrual();

        $this->assertFalse($a['rate_found']);
        $this->assertSame(0.0, $a['accrued_base']);
        $this->assertNotEmpty(collect($a['warnings'])->filter(fn ($w) => str_contains($w, 'No exchange rate')));
    }

    // ── The customer's terms are their own (Rule 6.6) ──────────────────────

    public function test_a_rental_has_its_own_terms_and_none_are_copied_from_the_lease(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm() + self::TERMS);

        $this->post(route('yard.hires.store'), [
            'container_id'     => $this->container->id,
            'on_hire_date'     => '2026-09-20',
            'hire_customer_id' => $this->renter->id,
            'hire_currency'    => 'LKR',
            'tiers'            => [['unit' => 'daily', 'rate' => '2500', 'max_units' => '']],
        ])->assertSessionHasNoErrors()->assertSessionMissing('error');

        $rental = ContainerHire::firstOrFail();
        $this->assertSame('LKR', $rental->hire_currency);
        $this->assertSame([2500.0], $rental->rateTiers->pluck('rate')->map(fn ($r) => (float) $r)->all(),
            'The rental carries the rate agreed with its customer, not the lessor\'s.');

        // 20 to 30 Sep: 11 days x 2,500 = 27,500 LKR of rent earned to date.
        $pnl = app(JobPnlService::class)->compute($rental->yardJob);
        $this->assertEqualsWithDelta(27500.0, $pnl['hire_accrued_revenue'], 0.01);
    }

    public function test_a_rental_without_terms_saves_and_can_take_them_later(): void
    {
        $this->post(route('yard.lessor-hires.store'), $this->leaseForm());
        $hire = app(ContainerHireService::class)->onHire(
            $this->container->fresh(),
            ['on_hire_date' => '2026-09-20', 'hire_customer_id' => $this->renter->id],
            auth()->id(),
        );

        $this->get(route('yard.hires.show', $hire))->assertOk()->assertSee('No hire terms yet');

        $this->put(route('yard.hires.terms', $hire), [
            'tiers' => [['unit' => 'daily', 'rate' => '2500', 'max_units' => '']],
        ])->assertSessionHasNoErrors();

        $this->assertTrue($hire->fresh()->hasRates());
    }

    // ── Preview = billing ───────────────────────────────────────────────────

    public function test_the_preview_prices_like_billing(): void
    {
        // 37 days: one month at 150 + 7 days at 6 = 192.
        $d = $this->postJson(route('yard.hire-terms.preview'), self::TERMS + ['days' => 37])->assertOk()->json();

        $this->assertTrue($d['ok']);
        $this->assertSame('USD', $d['currency']);
        $this->assertEqualsWithDelta(192.0, $d['total'], 0.01);
        $this->assertStringContainsString('1 month', $d['describe']);
    }

    // ── The old per-diem ────────────────────────────────────────────────────

    public function test_the_old_per_diem_still_accrues_until_converted_then_becomes_a_tier(): void
    {
        $lease = app(LessorOnHireService::class)->onHireInYard(
            $this->container->fresh(),
            ['lessor_id' => $this->line->id, 'on_hire_date' => '2026-09-21', 'per_diem_rate' => 10],
            auth()->id(),
        );

        // 21 to 30 Sep: 10 days x 10.
        $this->assertEqualsWithDelta(100.0, $lease->fresh()->accruedCost(), 0.01);

        $this->artisan('leases:per-diem-to-tiers')->expectsOutputToContain('Report only')->assertSuccessful();
        $this->assertFalse($lease->fresh()->hasRates(), 'The report must not change anything.');

        $this->artisan('leases:per-diem-to-tiers', ['--fix' => true])->assertSuccessful();

        $tier = $lease->fresh()->rateTiers()->firstOrFail();
        $this->assertSame('daily', $tier->unit);
        $this->assertEqualsWithDelta(10.0, (float) $tier->rate, 0.001);
        $this->assertNull($tier->max_units);
        $this->assertEqualsWithDelta(100.0, $lease->fresh()->accruedCost(), 0.01, 'Same cost before and after.');
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function leaseForm(): array
    {
        return [
            'container_id' => $this->container->id,
            'lessor_id'    => $this->line->id,
            'on_hire_date' => '2026-09-10',
        ];
    }

    private function arrive(): void
    {
        $type = YardJobType::where('job_type_code', 'LADEN_IN')->firstOrFail();
        ['job_no' => $no, 'job_seq' => $seq] = YardJob::generateJobNo($type);

        $job = YardJob::create([
            'job_no' => $no, 'job_seq' => $seq, 'job_type_id' => $type->id,
            'job_type_code' => $type->job_type_code, 'type_short_code' => $type->type_short_code,
            'customer_id' => $this->line->id, 'status' => 'open',
            'started_at' => '2026-09-01 08:00:00', 'created_by' => auth()->id(),
        ]);

        GateMovement::create([
            'container_id' => $this->container->id, 'container_no' => $this->container->container_no,
            'customer_id' => $this->line->id, 'yard_job_id' => $job->id, 'movement_type' => 'in',
            'size' => '40', 'container_type' => 'HC', 'condition' => 'sound', 'cargo_status' => 'empty',
            'gate_in_time' => '2026-09-01 08:00:00', 'movement_status' => 'done', 'created_by' => auth()->id(),
        ]);

        YardStorage::create([
            'container_id' => $this->container->id, 'customer_id' => $this->line->id,
            'gate_in_date' => '2026-09-01', 'gate_out_date' => null,
            'free_days' => 5, 'daily_rate' => 750, 'hire_type' => 'normal',
        ]);
    }
}
