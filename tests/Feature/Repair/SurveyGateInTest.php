<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\GateMovement;
use App\Models\Survey;
use App\Models\YardJob;
use App\Models\YardJobType;
use App\Services\SurveyVisitService;
use Illuminate\Support\Carbon;
use Tests\Support\FeatureTestCase;

/**
 * A survey inspects one gate-in movement (surveys.gate_movement_id) and
 * belongs to that movement's job and party (SurveyVisitService).
 *
 * The box: arrived for Maersk Line under the stay's main job, was rented to
 * ABC Traders (a rental sub job), and came back: a second gate-in under the
 * sub job. A survey now is the renter's, on the sub job, not the line's.
 */
class SurveyGateInTest extends FeatureTestCase
{
    private Customer $line;
    private Customer $renter;
    private Container $container;
    private YardJob $main;
    private YardJob $rental;
    private GateMovement $arrival;
    private GateMovement $return;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-09-30 10:00:00');
        $this->actingAsSystemAdmin();

        $this->line      = Customer::factory()->create(['name' => 'Maersk Line']);
        $this->renter    = Customer::factory()->create(['name' => 'ABC Traders']);
        $this->container = Container::factory()->create(['customer_id' => $this->line->id, 'status' => 'in_yard']);

        $this->main   = $this->job('EMPTY_RETURN', $this->line, null);
        $this->rental = $this->job('CONTAINER_RELET', $this->renter, $this->main, $this->renter);

        $this->arrival = $this->gateIn($this->main, '2026-09-01 08:00:00');
        $this->return  = $this->gateIn($this->rental, '2026-09-20 09:00:00', 'HIRE_RETURN_IN');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ── The picker ──────────────────────────────────────────────────────────

    public function test_the_picker_offers_the_current_gate_in_with_its_job_and_party(): void
    {
        $option = app(SurveyVisitService::class)->options()
            ->first(fn ($m) => $m->container_id === $this->container->id && ! $m->option_earlier);

        $this->assertSame($this->return->id, $option->id, 'The current gate-in is the return, not the first arrival.');
        $this->assertSame($this->rental->job_no, $option->option_job);
        $this->assertTrue($option->option_sub);
        $this->assertSame('ABC Traders', $option->option_party);
    }

    public function test_the_lookup_says_the_survey_is_for_the_sub_job(): void
    {
        $d = $this->getJson(route('surveys.lookup', ['gate_movement_id' => $this->return->id]))->assertOk()->json();

        $this->assertTrue($d['is_sub_job']);
        $this->assertSame($this->rental->job_no, $d['job']['job_no']);
        $this->assertSame($this->main->job_no, $d['main_job']['job_no']);
        $this->assertSame('ABC Traders', $d['party']['name']);
        $this->assertStringContainsString('renter', $d['party_note']);
        $this->assertSame([], $d['blockers']);
    }

    // ── The save ────────────────────────────────────────────────────────────

    public function test_a_survey_of_a_rental_return_is_the_renters_on_the_sub_job(): void
    {
        $this->postSurvey($this->return)->assertSessionHasNoErrors()->assertSessionMissing('error');

        $survey = Survey::latest('id')->firstOrFail();
        $this->assertSame($this->return->id, $survey->gate_movement_id);
        $this->assertSame($this->rental->id, $survey->yard_job_id);
        $this->assertSame($this->renter->id, $survey->customer_id, 'The renter, not the line.');
        $this->assertSame($this->return->eir_no, $survey->gate_in_ref);
        $this->assertTrue($this->return->surveys()->whereKey($survey->id)->exists());
    }

    /** Before 000327 nothing linked them, so a surveyed gate-in could be deleted. */
    public function test_a_surveyed_gate_in_cannot_be_deleted(): void
    {
        $this->assertTrue($this->getJson(route('yard.movements.delete-check', $this->return))->json('safe') ?? true,
            'The premise: nothing else blocks the delete.');

        $this->postSurvey($this->return)->assertSessionMissing('error');

        $check = $this->getJson(route('yard.movements.delete-check', $this->return))->assertOk()->json();
        $this->assertFalse($check['safe']);
        $this->assertNotEmpty(collect($check['blocks'])->filter(fn ($b) => str_contains($b['message'], 'is linked to this movement')));
    }

    public function test_a_link_with_only_the_container_uses_its_current_gate_in(): void
    {
        $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $this->container->id, 'survey_type' => 'damage_survey', 'priority' => 'normal',
        ])->assertSessionHasNoErrors();

        $this->assertSame($this->return->id, Survey::latest('id')->value('gate_movement_id'));
    }

    // ── Earlier gate-ins of the same visit ──────────────────────────────────

    public function test_the_picker_also_offers_an_unsurveyed_earlier_gate_in_of_the_visit(): void
    {
        $this->gateOut('2026-09-12 14:00:00');
        $opts = app(SurveyVisitService::class)->options()->where('container_id', $this->container->id)->values();

        $this->assertSame([$this->arrival->id, $this->return->id], $opts->pluck('id')->all(), 'Oldest first.');
        $this->assertTrue($opts[0]->option_earlier);
        $this->assertSame('12 Sep 2026', $opts[0]->option_until, 'Until the box left on the rental.');
        $this->assertFalse($opts[1]->option_earlier);
    }

    public function test_an_earlier_gate_in_is_the_lines_survey_dated_before_the_box_left(): void
    {
        $this->gateOut('2026-09-12 14:00:00');

        $d = $this->getJson(route('surveys.lookup', ['gate_movement_id' => $this->arrival->id]))->json();
        $this->assertSame([], $d['blockers']);
        $this->assertTrue($d['is_earlier']);
        $this->assertSame('2026-09-12', $d['latest_date']);
        $this->assertNotEmpty(collect($d['warnings'])->filter(fn ($w) => str_contains($w, 'earlier gate-in')));

        $this->postSurvey($this->arrival, '2026-09-13')->assertSessionHas('error');   // after it left
        $this->assertSame(0, Survey::where('gate_movement_id', $this->arrival->id)->count());

        $this->postSurvey($this->arrival, '2026-09-10')->assertSessionMissing('error');
        $survey = Survey::where('gate_movement_id', $this->arrival->id)->firstOrFail();
        $this->assertSame($this->main->id, $survey->yard_job_id);
        $this->assertSame($this->line->id, $survey->customer_id, 'The line, not the renter.');

        $this->assertFalse(app(SurveyVisitService::class)->options()->contains('id', $this->arrival->id),
            'Surveyed, so no longer offered.');
    }

    public function test_a_gate_in_of_an_earlier_visit_is_refused(): void
    {
        $old  = $this->job('EMPTY_RETURN', $this->line, null);
        $prev = $this->gateIn($old, '2026-08-01 08:00:00');

        $this->assertFalse(app(SurveyVisitService::class)->options()->contains('id', $prev->id));
        $this->postSurvey($prev, '2026-08-05')->assertSessionHas('error');
        $this->assertSame(0, Survey::where('gate_movement_id', $prev->id)->count());
    }

    public function test_a_surveyed_gate_in_offers_open_and_continue(): void
    {
        $this->postSurvey($this->return)->assertSessionMissing('error');
        $survey = Survey::latest('id')->firstOrFail();

        $opt = app(SurveyVisitService::class)->options()->firstWhere('id', $this->return->id);
        $this->assertSame($survey->survey_no, $opt->option_surveys, 'The current gate-in stays listed, marked.');

        $s = $this->getJson(route('surveys.lookup', ['gate_movement_id' => $this->return->id]))->json('surveys.0');
        $this->assertSame('damage_survey', $s['type']);
        $this->assertSame(route('surveys.show', $survey), $s['url']);
        $this->assertSame(route('surveys.edit', $survey), $s['edit_url']);
    }

    public function test_a_link_from_the_yard_preselects_the_current_gate_in(): void
    {
        $this->gateOut('2026-09-12 14:00:00');
        $this->get(route('surveys.create', ['container_id' => $this->container->id]))
            ->assertOk()->assertViewHas('selectedMovementId', $this->return->id);
    }

    public function test_the_inspection_date_runs_from_the_gate_in_to_today(): void
    {
        $this->postSurvey($this->return, '2026-09-19')->assertSessionHas('error');
        $this->postSurvey($this->return, '2026-10-01')->assertSessionHasErrors('inspection_date');
        $this->postSurvey($this->return, '2026-09-20')->assertSessionMissing('error');
    }

    // ── Warnings (warn only) ────────────────────────────────────────────────

    public function test_a_second_survey_of_the_same_gate_in_is_warned_not_refused(): void
    {
        $this->postSurvey($this->return)->assertSessionMissing('error');

        $d = $this->getJson(route('surveys.lookup', ['gate_movement_id' => $this->return->id]))->json();
        $this->assertNotEmpty(collect($d['warnings'])->filter(fn ($w) => str_contains($w, 'already has 1 survey')));

        $this->postSurvey($this->return)->assertSessionMissing('error');
        $this->assertSame(2, Survey::where('gate_movement_id', $this->return->id)->count());
    }

    public function test_a_job_type_without_surveys_and_a_laden_box_are_warned(): void
    {
        $box  = Container::factory()->create(['customer_id' => $this->line->id, 'status' => 'in_yard']);
        $job  = $this->job('LADEN_IN', $this->line, null);
        $move = $this->gateIn($job, '2026-09-10 08:00:00', null, $box, 'laden');

        $d = $this->getJson(route('surveys.lookup', ['gate_movement_id' => $move->id]))->json();

        $this->assertSame([], $d['blockers']);
        $this->assertFalse($d['is_sub_job']);
        $this->assertNotEmpty(collect($d['warnings'])->filter(fn ($w) => str_contains($w, 'not expected for this job type')));
        $this->assertNotEmpty(collect($d['warnings'])->filter(fn ($w) => str_contains($w, 'laden')));
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function postSurvey(GateMovement $movement, string $date = '2026-09-25'): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'gate_movement_id' => $movement->id,
            'survey_type'      => 'damage_survey',
            'priority'         => 'normal',
            'inspection_date'  => $date,
        ]);
    }

    /** The renter collecting the box: the rental gate-out between the two arrivals. */
    private function gateOut(string $at): GateMovement
    {
        return GateMovement::create([
            'container_id'    => $this->container->id,
            'container_no'    => $this->container->container_no,
            'customer_id'     => $this->line->id,
            'yard_job_id'     => $this->rental->id,
            'movement_type'   => 'out',
            'eir_no'          => 'EIR-' . substr(uniqid(), -6),
            'size'            => '40',
            'container_type'  => 'HC',
            'condition'       => 'sound',
            'cargo_status'    => 'empty',
            'gate_out_time'   => $at,
            'movement_status' => 'done',
            'created_by'      => auth()->id(),
        ]);
    }

    private function job(string $code, Customer $customer, ?YardJob $parent, ?Customer $holder = null): YardJob
    {
        $type = YardJobType::where('job_type_code', $code)->firstOrFail();
        ['job_no' => $no, 'job_seq' => $seq] = YardJob::generateJobNo($type, $parent);

        return YardJob::create([
            'parent_job_id'       => $parent?->id,
            'job_no'              => $no,
            'job_seq'             => $seq,
            'job_type_id'         => $type->id,
            'job_type_code'       => $type->job_type_code,
            'type_short_code'     => $type->type_short_code,
            'customer_id'         => $customer->id,
            'held_by_customer_id' => $holder?->id,
            'status'              => 'open',
            'started_at'          => '2026-09-01 08:00:00',
            'created_by'          => auth()->id(),
        ]);
    }

    private function gateIn(YardJob $job, string $at, ?string $typeCode = null, ?Container $box = null, string $cargo = 'empty'): GateMovement
    {
        $box ??= $this->container;
        $type = YardJobType::where('job_type_code', $typeCode ?? $job->job_type_code)->first();

        return GateMovement::create([
            'container_id'    => $box->id,
            'container_no'    => $box->container_no,
            'customer_id'     => $this->line->id,
            'yard_job_id'     => $job->id,
            'job_type_id'     => $type?->id,
            'job_type_code'   => $type?->job_type_code,
            'movement_type'   => 'in',
            'eir_no'          => 'EIR-' . substr(uniqid(), -6),
            'size'            => '40',
            'container_type'  => 'HC',
            'condition'       => 'sound',
            'cargo_status'    => $cargo,
            'gate_in_time'    => $at,
            'movement_status' => 'done',
            'created_by'      => auth()->id(),
        ]);
    }
}
