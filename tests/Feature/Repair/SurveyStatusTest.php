<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\GateMovement;
use App\Models\Survey;
use App\Services\ContainerMrStatusService;
use App\Services\EstimateLifecycleService;
use App\Support\MrStatusCatalogue as Cat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FeatureTestCase;

/**
 * A survey's status follows its estimates, and a box's M&R status follows the
 * estimates themselves (docs/estimate-iicl-plan.md, section 19). What sending,
 * deciding and revising do to a survey is in EstimateRedesignTest.
 */
class SurveyStatusTest extends FeatureTestCase
{
    private Customer $customer;

    private Container $container;

    private GateMovement $arrival;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        $this->customer  = Customer::factory()->create();
        $this->container = Container::factory()->create([
            'customer_id' => $this->customer->id, 'status' => 'in_yard', 'size' => '40', 'type_code' => 'HC', 'equipment_type_id' => null,
        ]);
        $this->arrival = $this->arrive(now()->subDays(3));
    }

    // ── Deleting a draft ────────────────────────────────────────────────────

    #[DataProvider('afterDeleting')]
    public function test_deleting_a_draft_updates_its_survey(string $before, array $others, string $after): void
    {
        $survey = $this->makeSurvey($before);
        foreach ($others as $status) {
            $this->makeEstimate($survey, $status);
        }
        $draft = $this->makeEstimate($survey, 'draft');

        $this->delete(route('estimates.destroy', $draft))->assertSessionHas('success');

        $this->assertModelMissing($draft);
        $this->assertSame($after, $survey->fresh()->status);
    }

    public static function afterDeleting(): array
    {
        return [
            'the only one'                        => ['estimate_sent', [], 'in_progress'],
            'one still with the customer'         => ['in_progress', ['approved', 'under_review'], 'estimate_sent'],
            'one partly approved'                 => ['in_progress', ['partially_approved'], 'approved'],
            'only a rejected one'                 => ['estimate_sent', ['rejected'], 'in_progress'],
            'open stays open'                     => ['open', [], 'open'],
            'closed stays closed'                 => ['closed', ['sent'], 'closed'],
        ];
    }

    // ── The Edit screen ─────────────────────────────────────────────────────

    public function test_estimate_sent_and_approved_cannot_be_chosen_by_hand(): void
    {
        $survey = $this->makeSurvey('open');
        $this->assertSame(['open', 'in_progress', 'closed'], $this->offered($survey));

        foreach (['estimate_sent', 'approved'] as $status) {
            $this->saveSurvey($survey, $status, 'open')->assertSessionHasErrors('status');
        }
        $this->assertSame('open', $survey->fresh()->status);

        $this->saveSurvey($survey, 'in_progress', 'open')->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $survey->fresh()->status);
    }

    public function test_while_one_is_sent_or_approved_it_can_only_be_closed(): void
    {
        foreach (['sent' => 'estimate_sent', 'approved' => 'approved'] as $estimate => $status) {
            $survey = $this->makeSurvey($status);
            $this->makeEstimate($survey, $estimate);
            $this->assertSame([$status, 'closed'], $this->offered($survey));

            foreach (['open', 'in_progress'] as $byHand) {
                $this->saveSurvey($survey, $byHand, $status)->assertSessionHasErrors('status');
            }
            $this->saveSurvey($survey, $status, $status)->assertSessionHasNoErrors();
            $this->assertSame($status, $survey->fresh()->status);
            $this->saveSurvey($survey, 'closed', $status)->assertSessionHasNoErrors();
            $this->assertSame('closed', $survey->fresh()->status);

            // Reopened: the estimates decide, not the choice.
            $this->saveSurvey($survey, 'open', 'closed')->assertSessionHasNoErrors();
            $this->assertSame($status, $survey->fresh()->status);
        }
    }

    public function test_a_closed_survey_without_estimates_is_reopened_as_chosen(): void
    {
        $survey = $this->makeSurvey('closed');
        $this->saveSurvey($survey, 'estimate_sent', 'closed')->assertSessionHasErrors('status');
        $this->saveSurvey($survey, 'in_progress', 'closed')->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $survey->fresh()->status);
    }

    public function test_saving_other_changes_never_puts_an_old_status_back(): void
    {
        // Opened while Open; an estimate is then sent, or a colleague closes it.
        $survey = $this->makeSurvey('estimate_sent');
        $this->makeEstimate($survey, 'sent');
        $this->saveSurvey($survey, 'open', 'open', ['findings' => 'Checked again'])->assertSessionHasNoErrors();
        $this->assertSame(['estimate_sent', 'Checked again'], [$survey->fresh()->status, $survey->fresh()->findings]);

        $survey->update(['status' => 'closed']);
        $this->saveSurvey($survey, 'estimate_sent', 'estimate_sent', ['findings' => 'Once more'])->assertSessionHasNoErrors();
        $this->assertSame(['closed', 'Once more'], [$survey->fresh()->status, $survey->fresh()->findings]);

        // A page opened before this release sends no status_shown.
        $open = $this->makeSurvey('open');
        $this->saveSurvey($open, 'open')->assertSessionHasNoErrors();
        $this->assertSame('open', $open->fresh()->status);
    }

    public function test_a_wrong_status_opens_corrected_and_an_unexplained_one_is_kept(): void
    {
        $draft = $this->makeSurvey('estimate_sent');
        $this->makeEstimate($draft, 'draft');
        $this->assertSame(['open', 'in_progress', 'closed'], $this->offered($draft));
        $this->get(route('surveys.edit', $draft))->assertOk()
            ->assertSee('name="status_shown" value="in_progress"', false);
        $this->saveSurvey($draft, 'in_progress', 'in_progress')->assertSessionHasNoErrors();
        $this->assertSame('in_progress', $draft->fresh()->status);

        // Nothing left to go by: not changed by saving something else.
        $unknown = $this->makeSurvey('approved');
        $this->makeEstimate($unknown, 'cancelled');
        $this->assertSame(['open', 'in_progress', 'approved', 'closed'], $this->offered($unknown));
        $this->saveSurvey($unknown, 'approved', 'approved')->assertSessionHasNoErrors();
        $this->assertSame('approved', $unknown->fresh()->status);
        $this->saveSurvey($unknown, 'open', 'approved')->assertSessionHasNoErrors();
        $this->assertSame('open', $unknown->fresh()->status);
    }

    // ── The box's M&R status ────────────────────────────────────────────────

    public function test_the_box_follows_its_estimate_not_its_survey(): void
    {
        $survey   = $this->makeSurvey('estimate_sent');
        $estimate = $this->makeEstimate($survey, 'draft');
        $this->assertSame(Cat::ESTIMATE_PENDING, $this->boxStatus());

        foreach (['sent' => Cat::ESTIMATE_SENT, 'under_review' => Cat::ESTIMATE_SENT, 'returned' => Cat::ESTIMATE_PENDING,
                  'approved' => Cat::ESTIMATE_APPROVED, 'partially_approved' => Cat::ESTIMATE_APPROVED] as $status => $code) {
            $estimate->update(['status' => $status]);
            $this->assertSame($code, $this->boxStatus(), $status);
        }
    }

    public function test_an_estimate_made_on_the_day_the_box_arrived_counts(): void
    {
        $this->arrival->update(['gate_in_time' => today()->setTime(8, 0)]);
        $this->travelTo(today()->setTime(11, 0));
        // Without a survey, so only its date and time place it in the visit.
        $estimate = $this->makeEstimate(null, 'sent');
        $this->assertTrue($estimate->estimate_date->lt($this->arrival->fresh()->gate_in_time), 'The date alone reads as midnight.');
        $this->assertSame(Cat::ESTIMATE_SENT, $this->boxStatus());
    }

    public function test_an_estimate_from_an_earlier_visit_the_same_day_does_not(): void
    {
        $this->arrival->update(['gate_in_time' => today()->setTime(6, 0)]);
        $this->travelTo(today()->setTime(7, 0));
        $this->makeEstimate(null, 'sent');
        GateMovement::create($this->movement(['movement_type' => 'out', 'gate_out_time' => today()->setTime(9, 0)]));
        $this->arrive(today()->setTime(10, 0));
        $this->travelTo(today()->setTime(11, 0));

        $this->assertNotSame(Cat::ESTIMATE_SENT, $this->boxStatus());
    }

    public function test_an_estimate_of_this_visits_survey_counts_whatever_its_date(): void
    {
        $this->makeEstimate($this->makeSurvey('in_progress'), 'sent', ['estimate_date' => today()->subDays(10)]);
        $this->assertSame(Cat::ESTIMATE_SENT, $this->boxStatus());
    }

    // ── The list ────────────────────────────────────────────────────────────

    public function test_the_list_shows_each_estimate_with_its_own_status(): void
    {
        $survey    = $this->makeSurvey('estimate_sent');
        $cancelled = $this->makeEstimate($survey, 'cancelled');
        $draft     = $this->makeEstimate($survey, 'draft');
        $partly    = $this->makeEstimate($survey, 'partially_approved');

        $html = $this->get(route('surveys.index', ['search' => $survey->survey_no]))->assertOk()
            ->assertSeeInOrder([$cancelled->estimate_no, 'Cancelled', $draft->estimate_no, 'Draft', $partly->estimate_no, 'Partially Approved'])
            ->getContent();
        $this->assertStringContainsString("View Estimate ({$partly->estimate_no})", $html);
    }

    // ── surveys:fix-status ──────────────────────────────────────────────────

    public function test_the_command_reports_first_and_then_corrects_survey_and_box(): void
    {
        [$draft, $approved, $closed, $unknown, $right] = array_map(fn ($s) => $this->makeSurvey($s),
            ['estimate_sent', 'estimate_sent', 'closed', 'estimate_sent', 'in_progress']);
        $this->makeEstimate($draft, 'draft');
        $this->makeEstimate($approved, 'approved');
        $this->makeEstimate($closed, 'sent');
        $this->makeEstimate($unknown, 'cancelled');
        $this->makeEstimate($right, 'rejected');
        // As saved by the old rules, which no change since has updated.
        $this->storeBoxStatus(Cat::ESTIMATE_SENT);
        $expected = app(ContainerMrStatusService::class)->forContainer($this->container->fresh())->code;
        $surveys  = fn () => array_map(fn ($s) => $s->fresh()->status, [$draft, $approved, $closed, $unknown, $right]);

        // The seeded surveys are in the report too, so each of these is looked for.
        Artisan::call('surveys:fix-status');
        $report = Artisan::output();
        $this->assertStringContainsString('nothing was changed', $report);
        [$wrong, $check, $boxes] = [strpos($report, 'does not match'), strpos($report, 'to check by hand'), strpos($report, 'M&R status changes')];
        foreach ([$draft, $approved] as $survey) {
            $at = strpos($report, $survey->survey_no);
            $this->assertTrue($at > $wrong && $at < $check, $survey->survey_no . ' is listed as wrong.');
        }
        $at = strpos($report, $unknown->survey_no);
        $this->assertTrue($at > $check && $at < $boxes, 'Only listed to check.');
        $this->assertStringContainsString($this->container->container_no, substr($report, $boxes));
        foreach ([$closed, $right] as $survey) {
            $this->assertStringNotContainsString($survey->survey_no, $report);
        }
        $this->assertSame(['estimate_sent', 'estimate_sent', 'closed', 'estimate_sent', 'in_progress'], $surveys());
        $this->assertSame(Cat::ESTIMATE_SENT, $this->container->fresh()->mr_status);

        $this->artisan('surveys:fix-status', ['--fix' => true])->assertSuccessful();
        $this->assertSame(['in_progress', 'approved', 'closed', 'estimate_sent', 'in_progress'], $surveys());
        $this->assertSame($expected, $this->container->fresh()->mr_status);

        $this->artisan('surveys:fix-status')->expectsOutputToContain('Nothing to change.')->assertSuccessful();
    }

    public function test_the_command_updates_a_box_even_when_no_survey_is_wrong(): void
    {
        $this->makeEstimate($survey = $this->makeSurvey('in_progress'), 'draft');
        $this->storeBoxStatus(Cat::ESTIMATE_SENT);

        $this->artisan('surveys:fix-status', ['--survey' => $survey->survey_no, '--fix' => true])
            ->expectsOutputToContain('Every survey status matches')->assertSuccessful();
        $this->assertSame(Cat::ESTIMATE_PENDING, $this->container->fresh()->mr_status);
        $this->assertSame(Cat::ESTIMATE_PENDING, $this->arrival->fresh()->mr_status);
        $this->assertSame('in_yard', $this->container->fresh()->status, 'Where the box is does not change.');
    }

    public function test_the_command_can_be_limited_to_one_survey(): void
    {
        [$one, $other] = [$this->makeSurvey('estimate_sent'), $this->makeSurvey('estimate_sent')];
        $this->makeEstimate($one, 'draft');
        $this->makeEstimate($other, 'draft');

        $this->artisan('surveys:fix-status', ['--survey' => $one->survey_no, '--fix' => true])->assertSuccessful();
        $this->assertSame(['in_progress', 'estimate_sent'], [$one->fresh()->status, $other->fresh()->status]);

        $this->artisan('surveys:fix-status', ['--survey' => 'NO-SUCH'])->assertFailed();
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function arrive(\DateTimeInterface $at): GateMovement
    {
        return GateMovement::create($this->movement(['movement_type' => 'in', 'gate_in_time' => $at]));
    }

    private function movement(array $attributes): array
    {
        return $attributes + [
            'container_id' => $this->container->id, 'container_no' => $this->container->container_no,
            'customer_id' => $this->customer->id, 'size' => '40', 'container_type' => 'HC',
            'condition' => 'sound', 'cargo_status' => 'empty', 'created_by' => auth()->id(),
        ];
    }

    private function makeSurvey(string $status): Survey
    {
        return Survey::create([
            'survey_no' => 'SRV-S' . substr(uniqid(), -7), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->customer->id, 'survey_type' => 'damage_survey', 'status' => $status, 'priority' => 'normal',
        ]);
    }

    private function makeEstimate(?Survey $survey, string $status, array $attributes = []): Estimate
    {
        return Estimate::create($attributes + [
            'estimate_no' => 'EST-S' . substr(uniqid(), -7), 'version_no' => 1, 'survey_id' => $survey?->id,
            'container_id' => $this->container->id, 'container_no' => $this->container->container_no,
            'customer_id' => $this->customer->id, 'size' => '40', 'type_code' => 'HC',
            'estimate_date' => today(), 'valid_until' => today()->addDays(30), 'currency' => 'USD', 'exchange_rate' => 1,
            'tax_applicable' => false, 'priority' => 'normal', 'status' => $status, 'grand_total' => 10, 'created_by' => auth()->id(),
        ]);
    }

    /** @return list<string> the statuses the Edit screen offers */
    private function offered(Survey $survey): array
    {
        return array_keys($this->get(route('surveys.edit', $survey))->assertOk()->viewData('statusChoices'));
    }

    private function saveSurvey(Survey $survey, string $status, ?string $shown = null, array $over = []): TestResponse
    {
        return $this->from(route('surveys.edit', $survey))->put(route('surveys.update', $survey),
            $over + ['priority' => 'normal', 'status' => $status] + ($shown ? ['status_shown' => $shown] : []));
    }

    /** Resolved for the box and for its visit, which must agree; and as saved. */
    private function boxStatus(): string
    {
        $service = app(ContainerMrStatusService::class);
        $box     = $this->container->fresh();
        $code    = $service->forContainer($box)->code;
        $visit   = GateMovement::where('container_id', $box->id)->where('movement_type', 'in')->latest('gate_in_time')->first();
        $this->assertSame($code, $service->forGateIns(collect([$visit]))[$visit->id]->code, 'The box and its visit agree.');

        return $code;
    }

    private function storeBoxStatus(string $code): void
    {
        DB::table('containers')->where('id', $this->container->id)->update(['mr_status' => $code]);
        DB::table('gate_movements')->where('id', $this->arrival->id)->update(['mr_status' => $code]);
    }
}
