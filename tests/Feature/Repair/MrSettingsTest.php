<?php

namespace Tests\Feature\Repair;

use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\MrCode;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Survey;
use App\Support\MrSettings;
use Tests\Support\FeatureTestCase;

/**
 * Settings -> M&R Settings: "Show damage severity" (company_settings.
 * mr_show_severity, App\Support\MrSettings). Off: the survey's damage rows,
 * Pull From Rules, the survey view and PDF and the estimate leave severity out
 * and new damages are saved blank; graded damages keep their grade; the
 * assessment rules keep theirs.
 */
class MrSettingsTest extends FeatureTestCase
{
    protected function tearDown(): void
    {
        CompanySetting::flushCache();
        parent::tearDown();
    }

    // ── The setting ─────────────────────────────────────────────────────────

    public function test_an_admin_switches_severity_off_and_it_is_audited(): void
    {
        $this->actingAsSystemAdmin();
        $this->assertTrue(MrSettings::showSeverity(), 'On by default.');

        $this->get(route('settings.mr.index'))->assertOk()->assertSee('Show damage severity');
        $this->post(route('settings.mr.update'), ['mr_show_severity' => '0'])->assertSessionHas('success');

        $this->assertFalse(MrSettings::showSeverity());
        $this->assertTrue(AuditLog::where('description', 'like', 'M&R Settings: damage severity hidden%')->exists());
    }

    public function test_other_roles_need_the_permission_and_view_does_not_allow_saving(): void
    {
        $user = $this->actingAsRole('yard_supervisor');
        $this->get(route('settings.mr.index'))->assertForbidden();

        $perm = Permission::firstOrCreate(['name' => 'settings.mr.view'], ['module' => 'settings.mr', 'action' => 'view', 'display_name' => 'View M&R Settings']);
        Role::where('name', 'yard_supervisor')->firstOrFail()->permissions()->syncWithoutDetaching([$perm->id]);
        $user->flushPermissionCache();

        $this->get(route('settings.mr.index'))->assertOk();
        $this->post(route('settings.mr.update'), ['mr_show_severity' => '0'])->assertForbidden();
        $this->assertTrue(MrSettings::showSeverity());
    }

    // ── With severity off ───────────────────────────────────────────────────

    public function test_with_severity_off_a_damage_is_saved_blank_and_not_shown(): void
    {
        $this->actingAsSystemAdmin();
        $this->switchSeverity(false);
        [$box] = $this->box();

        $this->postSurvey($box, [])->assertSessionHasNoErrors();
        $dmg = Damage::latest('id')->firstOrFail();
        $this->assertNull($dmg->severity, 'Blank, not a made-up Minor.');

        $this->get(route('surveys.create'))->assertOk()->assertDontSee('name="damages[0][severity]"', false);
        $this->get(route('surveys.show', $dmg->survey_id))->assertOk()->assertDontSee('<th>Severity</th>', false);
        $this->get(route('surveys.pdf', $dmg->survey_id))->assertOk()->assertDontSee('Severity</th>', false);
    }

    public function test_with_severity_on_it_is_required_and_shown(): void
    {
        $this->actingAsSystemAdmin();
        [$box] = $this->box();

        $this->postSurvey($box, [])->assertSessionHasErrors('damages.0.severity');
        $this->postSurvey($box, ['severity' => 'severe'])->assertSessionHasNoErrors();
        $dmg = Damage::latest('id')->firstOrFail();
        $this->assertSame('severe', $dmg->severity);

        $this->get(route('surveys.create'))->assertSee('name="damages[0][severity]"', false);
        $this->get(route('surveys.show', $dmg->survey_id))->assertSee('<th>Severity</th>', false);
    }

    public function test_editing_while_off_keeps_a_damage_grade(): void
    {
        $this->actingAsSystemAdmin();
        [$box] = $this->box();
        $this->postSurvey($box, ['severity' => 'moderate'])->assertSessionHasNoErrors();
        $survey = Survey::latest('id')->firstOrFail();

        $this->switchSeverity(false);
        $this->get(route('surveys.edit', $survey))->assertOk()
            ->assertSee('<input type="hidden" name="damages[0][severity]" value="moderate">', false);
    }

    public function test_the_assessment_rules_keep_their_severity_when_off(): void
    {
        $this->actingAsSystemAdmin();
        $this->switchSeverity(false);

        $this->get(route('masters.damage-assessment-rules.index'))->assertOk()->assertSee('Severity');
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function switchSeverity(bool $on): void
    {
        CompanySetting::current()->update(['mr_show_severity' => $on]);
        CompanySetting::flushCache();
    }

    private function box(): array
    {
        $customer = Customer::factory()->create();

        return [Container::factory()->create(['customer_id' => $customer->id, 'status' => 'in_yard', 'size' => '40', 'type_code' => 'GP']), $customer];
    }

    private function postSurvey(Container $box, array $damage): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('surveys.create'))->post(route('surveys.store'), [
            'container_id' => $box->id, 'customer_id' => $box->customer_id,
            'survey_type' => 'damage_survey', 'priority' => 'normal',
            'damages' => [$damage + [
                'component_code_id' => MrCode::where('type', 'component')->where('code', 'PAA')->value('id'),
                'damage_code_id'    => MrCode::where('type', 'damage')->where('code', 'DT')->value('id'),
                'repair_code_id'    => MrCode::where('type', 'repair')->where('code', 'GS')->value('id'),
            ]],
        ]);
    }
}
