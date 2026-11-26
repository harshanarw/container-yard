<?php

namespace Tests\Feature\Repair;

use App\Models\DamageAssessmentRule;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Services\MrCodes\AssessmentRuleGenerator;
use Tests\Support\FeatureTestCase;

/**
 * Reefer assessment rules from IICL's reefer-box (RB) and reefer-machinery
 * (RM) combinations (docs/mr-cedex-plan.md, Phase 6): seeded, and added on
 * live by `mr-rules:add-iicl`, which never touches the rules already there.
 */
class ReeferAssessmentRulesTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
    }

    public function test_machinery_rules_sit_in_the_front_end_in_machinery_wording(): void
    {
        $combo = $this->rmOnlyCombo();
        $rule = $this->ruleFor($combo);

        $this->assertNotNull($rule, 'Every machinery combination has a rule.');
        $this->assertSame('F', $rule->locationCode?->code, 'Machinery is mounted in the front end.');
        $this->assertStringStartsWith('IICL RM ' . $combo->componentCode->code . ' ', $rule->description);
        $this->assertStringStartsWith($combo->componentCode->families()->where('family', 'RM')->value('name') ?? $combo->componentCode->name, $rule->name);
    }

    public function test_reefer_box_parts_get_their_face_and_severity_follows_the_repair(): void
    {
        $tfloor = MrCodeCombination::where('family', 'RB')->where('component_code_id', $this->id('component', 'TFF'))
            ->where('repair_code_id', $this->id('repair', 'RP'))->firstOrFail();
        $rule = $this->ruleFor($tfloor);
        $this->assertSame('B', $rule->locationCode?->code, 'The T-floor is on the floor.');
        $this->assertSame('severe', $rule->default_severity, 'Replacing is severe.');

        $this->assertSame('minor', AssessmentRuleGenerator::severity('PI'), 'A pre-trip inspection is minor.');
        $this->assertSame('severe', AssessmentRuleGenerator::severity('RB'), 'A rebuild is severe.');
        $this->assertSame('moderate', AssessmentRuleGenerator::severity('CH'), 'A recharge is moderate.');
    }

    public function test_a_combination_in_several_families_has_one_rule(): void
    {
        $rb = MrCodeCombination::where('family', 'RB')->get(['component_code_id', 'damage_code_id', 'repair_code_id']);
        $both = MrCodeCombination::where('family', 'DV')->get()->first(fn ($dv) => $rb->contains(fn ($r) => $r->component_code_id === $dv->component_code_id
            && $r->damage_code_id === $dv->damage_code_id && $r->repair_code_id === $dv->repair_code_id));
        $this->assertNotNull($both, 'Some combinations are both dry-van and reefer-box.');

        $rules = DamageAssessmentRule::where('component_code_id', $both->component_code_id)
            ->where('damage_code_id', $both->damage_code_id)->where('repair_code_id', $both->repair_code_id)->get();
        $this->assertCount(1, $rules);
        $this->assertStringStartsNotWith('IICL RB', $rules->first()->description, 'The dry-van rule, first in order.');
    }

    public function test_the_command_reports_then_adds_only_what_is_missing(): void
    {
        // Live before Phase 6: only the dry-van rules, one of them edited by hand.
        $reeferOnly = DamageAssessmentRule::where(fn ($q) => $this->reefer($q));
        $removed = (clone $reeferOnly)->count();
        $this->assertGreaterThan(1000, $removed);
        $reeferOnly->delete();
        $dry = DamageAssessmentRule::count();
        $edited = DamageAssessmentRule::orderBy('id')->firstOrFail();
        $edited->update(['name' => 'Yard wording', 'default_severity' => 'severe', 'is_active' => false]);

        $this->artisan('mr-rules:add-iicl')->expectsOutputToContain("Run again with --fix to add {$removed} rules")->assertSuccessful();
        $this->assertSame($dry, DamageAssessmentRule::count(), 'The report writes nothing.');

        $this->artisan('mr-rules:add-iicl --fix')->expectsOutputToContain("Added {$removed} rules")->assertSuccessful();
        $this->assertSame($dry + $removed, DamageAssessmentRule::count());
        $edited->refresh();
        $this->assertSame(['Yard wording', 'severe', false], [$edited->name, $edited->default_severity, $edited->is_active], 'A hand-edited rule is kept.');
        $this->assertGreaterThan(DamageAssessmentRule::whereNot(fn ($q) => $this->reefer($q))->max('sort_order'),
            DamageAssessmentRule::where(fn ($q) => $this->reefer($q))->min('sort_order'), 'Added after the existing rules.');

        $this->artisan('mr-rules:add-iicl --fix')->expectsOutputToContain('Nothing to add')->assertSuccessful();
        $this->artisan('mr-rules:add-iicl --family=ZZ')->assertFailed();
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    /** Rules generated for a reefer family ("IICL RB ...", "IICL RM ..."). */
    private function reefer($q)
    {
        return $q->where('description', 'like', 'IICL RB %')->orWhere('description', 'like', 'IICL RM %');
    }

    private function rmOnlyCombo(): MrCodeCombination
    {
        return MrCodeCombination::where('family', 'RM')
            ->whereNotIn('component_code_id', MrCodeCombination::whereIn('family', ['DV', 'RB'])->select('component_code_id'))
            ->with('componentCode')->orderBy('id')->firstOrFail();
    }

    private function ruleFor(MrCodeCombination $c): ?DamageAssessmentRule
    {
        return DamageAssessmentRule::with('locationCode')->where('component_code_id', $c->component_code_id)
            ->where('damage_code_id', $c->damage_code_id)->where('repair_code_id', $c->repair_code_id)->first();
    }

    private function id(string $type, string $code): int
    {
        return (int) MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
