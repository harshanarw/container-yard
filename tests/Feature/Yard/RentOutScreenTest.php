<?php

namespace Tests\Feature\Yard;

use App\Models\CompanySetting;
use App\Models\Container;
use App\Models\ContainerHire;
use App\Models\Customer;
use App\Models\GateMovement;
use App\Models\LessorOnHire;
use App\Models\YardJob;
use App\Models\YardStorage;
use App\Services\ContainerHireService;
use App\Services\LessorOnHireService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Tests\Support\FeatureTestCase;

/**
 * Rent Out: only a box the yard may let can be rented out (Rule 6.4).
 *
 *   - leased in on an On-Hire In, or
 *   - yard-owned: the master's owner is the Company Settings internal customer.
 *
 * A shipping line's box on an ordinary stay is not the yard's to let. A laden
 * box is refused, every rental has a customer (and so a sub job), and the
 * on-hire date is never in the future nor before the lease or the stay.
 */
class RentOutScreenTest extends FeatureTestCase
{
    private Customer $line;
    private Customer $renter;
    private Customer $yard;
    private Container $container;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-30 10:00:00');

        // Before any fixture that stamps created_by.
        $this->actingAsSystemAdmin();

        $this->line   = Customer::factory()->create(['name' => 'Maersk Line']);
        $this->renter = Customer::factory()->create(['name' => 'ABC Traders']);
        $this->yard   = Customer::factory()->create(['name' => 'Our Yard']);

        CompanySetting::current()->update(['internal_customer_id' => $this->yard->id]);
        Cache::flush();

        $this->container = Container::factory()->create([
            'customer_id' => $this->line->id,
            'status'      => 'in_yard',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── Which boxes are offered ─────────────────────────────────────────────

    public function test_the_list_offers_leased_and_yard_owned_boxes_only(): void
    {
        $this->arrive($this->container, $this->line);
        $this->lease();

        $own = $this->yardOwnedBox();
        $lineBox = Container::factory()->create(['customer_id' => $this->line->id, 'status' => 'in_yard']);
        $this->arrive($lineBox, $this->line);

        $offered = $this->get(route('yard.hires.create'))->assertOk()->viewData('inYardContainers')->pluck('id');

        $this->assertTrue($offered->contains($this->container->id), 'The leased-in box is offered.');
        $this->assertTrue($offered->contains($own->id), 'The yard-owned box is offered.');
        $this->assertFalse($offered->contains($lineBox->id), "A line's own box is not the yard's to let.");
    }

    public function test_the_yard_is_not_offered_as_the_renter(): void
    {
        $renters = $this->get(route('yard.hires.create'))->viewData('customers')->pluck('id');

        $this->assertFalse($renters->contains($this->yard->id));
        $this->assertTrue($renters->contains($this->renter->id));
    }

    // ── What the save refuses ───────────────────────────────────────────────

    public function test_a_line_box_on_an_ordinary_stay_is_refused(): void
    {
        $this->arrive($this->container, $this->line);
        $this->storage($this->container, $this->line);

        $d = $this->getJson(route('yard.hires.lookup', ['container_id' => $this->container->id]))->json();
        $this->assertNull($d['source']);
        $this->assertNotEmpty(collect($d['blockers'])->filter(fn ($b) => str_contains($b, 'not on hire to the yard')));

        $this->from(route('yard.hires.create'))->rentOut()->assertSessionHas('error');
        $this->assertSame(0, ContainerHire::count());
    }

    public function test_a_laden_box_is_refused(): void
    {
        $this->arrive($this->container, $this->line, 'laden');
        $this->lease();

        $d = $this->getJson(route('yard.hires.lookup', ['container_id' => $this->container->id]))->json();
        $this->assertSame('lease', $d['source'], 'The premise: a box the yard may let.');
        $this->assertNotEmpty(collect($d['blockers'])->filter(fn ($b) => str_contains($b, 'laden')));

        $this->from(route('yard.hires.create'))->rentOut()->assertSessionHas('error');
        $this->assertSame(0, ContainerHire::count());
    }

    public function test_a_customer_is_required(): void
    {
        $this->arrive($this->container, $this->line);
        $this->lease();

        $this->from(route('yard.hires.create'))
            ->rentOut('2026-09-25', ['hire_customer_id' => ''])
            ->assertSessionHasErrors('hire_customer_id');
        $this->assertSame(0, ContainerHire::count());
    }

    public function test_a_future_on_hire_date_is_refused(): void
    {
        $this->arrive($this->container, $this->line);
        $this->lease();

        $this->from(route('yard.hires.create'))->rentOut('2026-10-01')->assertSessionHasErrors('on_hire_date');
    }

    public function test_an_on_hire_before_the_lease_is_refused(): void
    {
        $this->arrive($this->container, $this->line);
        $this->lease('2026-09-20');

        $this->from(route('yard.hires.create'))->rentOut('2026-09-19')->assertSessionHas('error');
        $this->assertSame(0, ContainerHire::count());

        $this->rentOut('2026-09-20')->assertSessionMissing('error');
        $this->assertSame(1, ContainerHire::count());
    }

    // ── What the screen shows and the save does ─────────────────────────────

    public function test_a_leased_box_shows_its_lease_and_the_job_it_will_sit_under(): void
    {
        $this->arrive($this->container, $this->line);
        $lease = $this->lease('2026-09-20');

        $d = $this->getJson(route('yard.hires.lookup', ['container_id' => $this->container->id]))->json();

        $this->assertSame([], $d['blockers']);
        $this->assertSame('lease', $d['source']);
        $this->assertSame($lease->yardJob->job_no, $d['lease']['job_no']);
        $this->assertSame($lease->yardJob->job_no, $d['parent_job']['job_no']);
        // Sub jobs number off the root: <stay job>/RL1, not <lease job>/RL1.
        $stayNo = GateMovement::where('container_id', $this->container->id)->firstOrFail()->yardJob->job_no;
        $this->assertSame($stayNo . '/RL1', $d['next_job_no']);
        $this->assertSame('2026-09-20', $d['earliest_on_hire']);

        $this->rentOut('2026-09-25')->assertSessionMissing('error');
        $hire = ContainerHire::firstOrFail();
        $this->assertSame($d['next_job_no'], $hire->yardJob->job_no);
        $this->assertSame($lease->id, $hire->lessor_on_hire_id);
    }

    public function test_a_yard_owned_box_rents_out_under_its_stay(): void
    {
        $own   = $this->yardOwnedBox();
        $stay  = GateMovement::where('container_id', $own->id)->firstOrFail()->yardJob;

        $d = $this->getJson(route('yard.hires.lookup', ['container_id' => $own->id]))->json();
        $this->assertSame([], $d['blockers']);
        $this->assertSame('yard_owned', $d['source']);
        $this->assertSame($stay->job_no, $d['parent_job']['job_no']);

        $this->rentOut('2026-09-25', ['container_id' => $own->id])->assertSessionMissing('error');

        $hire = ContainerHire::firstOrFail();
        $this->assertSame($stay->id, $hire->yardJob->parent_job_id);
        $this->assertSame($this->yard->id, $hire->original_customer_id);
        $this->assertDatabaseHas('yard_storage', ['container_id' => $own->id, 'hire_type' => 'on_hire', 'gate_out_date' => null]);
    }

    public function test_a_yard_owned_box_never_gated_in_is_refused(): void
    {
        $own = Container::factory()->create(['customer_id' => $this->yard->id, 'status' => 'in_yard']);

        $d = $this->getJson(route('yard.hires.lookup', ['container_id' => $own->id]))->json();
        $this->assertSame('yard_owned', $d['source']);
        $this->assertNotEmpty(collect($d['blockers'])->filter(fn ($b) => str_contains($b, 'no open stay')));
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function rentOut(string $on = '2026-09-25', array $override = []): \Illuminate\Testing\TestResponse
    {
        return $this->post(route('yard.hires.store'), array_merge([
            'container_id'     => $this->container->id,
            'on_hire_date'     => $on,
            'hire_customer_id' => $this->renter->id,
        ], $override));
    }

    private function lease(string $on = '2026-09-20'): LessorOnHire
    {
        $this->storage($this->container, $this->line);

        return app(LessorOnHireService::class)->onHireInYard(
            $this->container->fresh(),
            ['lessor_id' => $this->line->id, 'on_hire_date' => $on],
            auth()->id(),
        );
    }

    private function yardOwnedBox(): Container
    {
        $own = Container::factory()->create(['customer_id' => $this->yard->id, 'status' => 'in_yard']);
        $this->arrive($own, $this->yard);
        $this->storage($own, $this->yard);

        return $own;
    }

    private function arrive(Container $box, Customer $party, string $cargo = 'empty'): GateMovement
    {
        $type = \App\Models\YardJobType::where('movement_direction', 'gate_in')
            ->where('is_active', true)->firstOrFail();

        ['job_no' => $no, 'job_seq' => $seq] = YardJob::generateJobNo($type);

        $job = YardJob::create([
            'job_no'          => $no,
            'job_seq'         => $seq,
            'job_type_id'     => $type->id,
            'job_type_code'   => $type->job_type_code,
            'type_short_code' => $type->type_short_code,
            'customer_id'     => $party->id,
            'status'          => 'open',
            'started_at'      => '2026-09-01 08:00:00',
            'created_by'      => auth()->id(),
        ]);

        return GateMovement::create([
            'container_id'    => $box->id,
            'container_no'    => $box->container_no,
            'customer_id'     => $party->id,
            'yard_job_id'     => $job->id,
            'movement_type'   => 'in',
            'size'            => '40',
            'container_type'  => 'HC',
            'condition'       => 'sound',
            'cargo_status'    => $cargo,
            'gate_in_time'    => '2026-09-01 08:00:00',
            'movement_status' => 'done',
            'created_by'      => auth()->id(),
        ]);
    }

    private function storage(Container $box, Customer $party): YardStorage
    {
        return YardStorage::create([
            'container_id'  => $box->id,
            'customer_id'   => $party->id,
            'gate_in_date'  => '2026-09-01',
            'gate_out_date' => null,
            'free_days'     => 5,
            'daily_rate'    => 750,
            'hire_type'     => 'normal',
        ]);
    }
}
