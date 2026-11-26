<?php

namespace Tests\Feature\Repair;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\DamageAssessmentRule;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\Survey;
use App\Models\MrCode;
use App\Models\MrCodeChargeMapping;
use App\Models\MrCodeCombination;
use App\Models\MrTariffRule;
use App\Models\RepairCategoryMapping;
use App\Services\RepairCategoryResolver;
use Illuminate\Support\Facades\DB;
use Tests\Support\FeatureTestCase;

/**
 * Phase 2 of docs/mr-cedex-plan.md: the M&R test data is purged, the yard's
 * old codes and the rules built on them are retired, and the rules are
 * re-created on the IICL codes by the seeders.
 */
class MrCedexSwitchTest extends FeatureTestCase
{
    // ── mr:purge-transactions ───────────────────────────────────────────────

    public function test_the_purge_report_deletes_nothing(): void
    {
        $this->actingAsSystemAdmin();
        $this->surveyAndEstimate();
        [$surveys, $estimates] = [Survey::count(), Estimate::count()];
        $this->assertGreaterThan(0, $surveys);

        $this->artisan('mr:purge-transactions')->expectsOutputToContain('Report only')->assertSuccessful();

        $this->assertSame($surveys, Survey::count());
        $this->assertSame($estimates, Estimate::count());
    }

    public function test_the_purge_deletes_surveys_and_estimates_and_keeps_the_rest(): void
    {
        $this->actingAsSystemAdmin();
        [$survey, $estimate] = $this->surveyAndEstimate();
        $container = $survey->container_id;
        DB::table('portal_tokens')->insert([
            'tokenable_type' => Estimate::class, 'tokenable_id' => $estimate->id,
            'token' => str_repeat('a', 64), 'email' => 'client@example.com',
            'expires_at' => now()->addDay(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->artisan('mr:purge-transactions', ['--fix' => true])->assertSuccessful();

        $this->assertSame(0, Survey::count());
        $this->assertSame(0, Damage::count());
        $this->assertSame(0, Estimate::count());
        $this->assertSame(0, EstimateLineItem::count());
        $this->assertSame(0, DB::table('portal_tokens')->where('tokenable_type', Estimate::class)->count());
        $this->assertNotNull(Container::find($container), 'Containers are kept.');
        $this->assertGreaterThan(0, MrCode::count(), 'Masters are kept.');
        $this->assertGreaterThan(0, MrTariffRule::count(), 'Tariff rules are kept.');
    }

    public function test_the_purge_refuses_over_an_issued_repair_invoice(): void
    {
        $this->actingAsSystemAdmin();
        [$survey] = $this->surveyAndEstimate();

        DB::table('repair_invoices')->insert([
            'invoice_no' => 'RI-T001', 'container_id' => $survey->container_id, 'container_no' => $survey->container_no,
            'customer_id' => $survey->customer_id, 'invoice_date' => now()->toDateString(), 'status' => 'issued',
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $surveys = Survey::count();

        $this->artisan('mr:purge-transactions', ['--fix' => true])
            ->expectsOutputToContain('Refused')
            ->assertFailed();

        $this->assertSame($surveys, Survey::count());
    }

    // ── mr-codes:align-cedex ────────────────────────────────────────────────

    public function test_align_refuses_while_a_record_uses_an_old_code(): void
    {
        $this->actingAsSystemAdmin();
        $old = MrCode::create(['type' => 'component', 'code' => 'PNL', 'name' => 'Panel', 'is_active' => true]);
        [$survey] = $this->surveyAndEstimate();
        Damage::first()->update(['component_code_id' => $old->id]);

        $this->artisan('mr-codes:align-cedex', ['--fix' => true])
            ->expectsOutputToContain('Refused')
            ->assertFailed();

        $this->assertNotNull($old->fresh(), 'Nothing deleted.');
    }

    public function test_align_retires_old_codes_and_rules_and_switches_iicl_on(): void
    {
        $old = [
            MrCode::create(['type' => 'location',  'code' => 'SWL', 'name' => 'Side Wall Left', 'is_active' => true]),
            MrCode::create(['type' => 'component', 'code' => 'PNL', 'name' => 'Panel', 'is_active' => true]),
            MrCode::create(['type' => 'damage',    'code' => 'DEN', 'name' => 'Dent', 'is_active' => true]),
            MrCode::create(['type' => 'repair',    'code' => 'STR', 'name' => 'Straighten', 'is_active' => true]),
        ];
        MrCode::where('type', 'damage')->where('code', 'DT')->update(['is_active' => false]);
        $material = MrCode::where('type', 'material')->count();

        $this->artisan('mr-codes:align-cedex')->expectsOutputToContain('Report only')->assertSuccessful();
        $this->assertNotNull($old[1]->fresh(), 'The report deletes nothing.');

        $this->artisan('mr-codes:align-cedex', ['--fix' => true])->assertSuccessful();

        foreach ($old as $code) {
            $this->assertNull($code->fresh(), "{$code->code} deleted");
        }
        $this->assertTrue((bool) MrCode::where('type', 'damage')->where('code', 'DT')->value('is_active'));
        $this->assertSame(10, MrCode::where('type', 'location')->count());
        $this->assertSame($material, MrCode::where('type', 'material')->count(), 'Material untouched.');
        foreach ([DamageAssessmentRule::class, MrTariffRule::class, MrCodeChargeMapping::class, RepairCategoryMapping::class] as $rules) {
            $this->assertSame(0, $rules::count(), class_basename($rules) . ' cleared');
        }
    }

    // ── The rules seeded on the IICL codes ──────────────────────────────────

    public function test_every_assessment_rule_is_an_iicl_combination(): void
    {
        $distinct = MrCodeCombination::whereIn('family', ['DV', 'RB', 'RM'])
            ->distinct()->count(DB::raw("CONCAT(component_code_id, '-', damage_code_id, '-', repair_code_id)"));
        $this->assertSame($distinct, DamageAssessmentRule::count(), 'One rule per dry-van, reefer-box or machinery combination.');

        $offStandard = DamageAssessmentRule::query()
            ->whereNotExists(fn ($q) => $q->from('mr_code_combinations as c')
                ->whereIn('c.family', ['DV', 'RB', 'RM'])
                ->whereColumn('c.component_code_id', 'damage_assessment_rules.component_code_id')
                ->whereColumn('c.damage_code_id', 'damage_assessment_rules.damage_code_id')
                ->whereColumn('c.repair_code_id', 'damage_assessment_rules.repair_code_id'))
            ->count();
        $this->assertSame(0, $offStandard);

        // A floorboard rule sits on the floor face, and replacing it is severe.
        $rule = DamageAssessmentRule::with('locationCode')
            ->where('component_code_id', $this->id('component', 'FPP'))
            ->where('damage_code_id', $this->id('damage', 'BR'))
            ->where('repair_code_id', $this->id('repair', 'RP'))->firstOrFail();
        $this->assertSame('B', $rule->locationCode->code);
        $this->assertSame('severe', $rule->default_severity);
    }

    public function test_charge_and_category_mappings_use_iicl_codes(): void
    {
        $floor = MrCodeChargeMapping::with('chargeCode')
            ->where('component_code_id', $this->id('component', 'FPP'))
            ->where('repair_code_id', $this->id('repair', 'RP'))->first();
        $this->assertSame('FLOR', $floor?->chargeCode?->code);

        $category = app(RepairCategoryResolver::class)->resolve($this->id('component', 'GTA'), 'replace');
        $this->assertSame('DR', $category?->code, 'A door gasket is door work.');
    }

    public function test_every_tariff_rule_uses_iicl_codes(): void
    {
        $this->assertGreaterThan(0, MrTariffRule::count());

        $ids = MrTariffRule::get(['component_code_id', 'damage_code_id', 'repair_code_id'])
            ->flatMap(fn ($r) => [$r->component_code_id, $r->damage_code_id, $r->repair_code_id])
            ->filter()->unique();

        $this->assertSame(0, MrCode::whereIn('id', $ids)->where('is_iicl', false)->count());
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    /** @return array{0: Survey, 1: Estimate} */
    private function surveyAndEstimate(): array
    {
        $customer  = Customer::factory()->create();
        $container = Container::factory()->create(['customer_id' => $customer->id, 'size' => '40', 'type_code' => 'HC']);

        $survey = Survey::create([
            'survey_no' => 'INQ-PRG1', 'container_id' => $container->id, 'container_no' => $container->container_no,
            'size' => '40', 'type_code' => 'HC', 'customer_id' => $customer->id,
            'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
        $damage = Damage::create([
            'survey_id' => $survey->id,
            'component_code_id' => $this->id('component', 'PAA'),
            'damage_code_id'    => $this->id('damage', 'DT'),
            'repair_code_id'    => $this->id('repair', 'GS'),
            'severity' => 'minor', 'quantity' => 1,
        ]);

        $estimate = Estimate::create([
            'estimate_no' => 'RE-PRG1', 'survey_id' => $survey->id,
            'container_id' => $container->id, 'container_no' => $container->container_no,
            'customer_id' => $customer->id, 'size' => '40', 'type_code' => 'HC',
            'estimate_date' => now()->toDateString(), 'valid_until' => now()->addDays(30)->toDateString(),
            'priority' => 'normal', 'status' => 'draft', 'currency' => 'USD', 'exchange_rate' => 1,
            'created_by' => auth()->id(),
        ]);
        EstimateLineItem::create([
            'estimate_id' => $estimate->id, 'damage_id' => $damage->id, 'component' => 'Panel',
            'repair_type' => 'straighten', 'qty' => 1, 'unit_price' => 30,
        ]);

        return [$survey, $estimate];
    }

    private function id(string $type, string $code): ?int
    {
        return MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
