<?php

namespace Tests\Feature\Repair;

use App\Models\DamageAssessmentRule;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Models\MrCodeFamily;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\FeatureTestCase;

/**
 * The IICL import (docs/mr-cedex-plan.md). The test database is seeded by
 * MrCodeSeeder, which loads the committed IICL data files, so these tests
 * exercise the real IICL lists.
 */
class MrCodeIiclImportTest extends FeatureTestCase
{
    public function test_the_seeded_codes_carry_their_equipment_and_combinations(): void
    {
        $dt = MrCode::where('type', 'damage')->where('code', 'DT')->firstOrFail();
        $this->assertTrue($dt->is_iicl);
        $this->assertTrue($dt->is_active);
        $this->assertEqualsCanonicalizing(['DV', 'OT', 'PW', 'RB', 'RM'], $dt->families->pluck('family')->all());

        $er = MrCode::where('type', 'repair')->where('code', 'ER')->firstOrFail();
        $this->assertEqualsCanonicalizing(['RB', 'RM'], $er->families->pluck('family')->all(), 'A reefer-only code applies to reefers only.');

        // IICL: corner fitting, broken → replace, on a dry van.
        $this->assertTrue(MrCodeCombination::where('family', 'DV')
            ->where('component_code_id', $this->id('component', 'CFG'))
            ->where('damage_code_id', $this->id('damage', 'BR'))
            ->where('repair_code_id', $this->id('repair', 'RP'))->exists());

        foreach (array_keys(MrCodeFamily::FAMILIES) as $family) {
            $this->assertGreaterThan(0, MrCodeCombination::where('family', $family)->count(), "{$family} has combinations");
        }
        // Nothing skipped any more: IICL's FLB is in, so all 1,749 dry-van combinations are.
        $this->assertSame(1749, MrCodeCombination::where('family', 'DV')->count());
    }

    /** IICL's PAA is "Panel Assembly" on a dry box and "Subfloor" on a reefer. */
    public function test_a_code_keeps_its_wording_per_equipment(): void
    {
        $paa = MrCode::where('type', 'component')->where('code', 'PAA')->firstOrFail();

        $this->assertSame('Panel Assembly', $paa->name);
        $this->assertSame('Panel Assembly', $paa->families->firstWhere('family', 'DV')->name);
        $this->assertSame('Subfloor', $paa->families->firstWhere('family', 'RB')->name);
    }

    public function test_the_report_writes_nothing(): void
    {
        DamageAssessmentRule::query()->delete(); // they point at the code
        MrCode::where('type', 'damage')->where('code', 'DT')->delete();
        $codes  = MrCode::count();
        $combos = MrCodeCombination::count();

        $this->artisan('mr-codes:import-iicl')->expectsOutputToContain('damage 1')->assertSuccessful();

        $this->assertSame($codes, MrCode::count());
        $this->assertSame($combos, MrCodeCombination::count());
    }

    public function test_a_second_import_changes_nothing(): void
    {
        $codes  = MrCode::count();
        $combos = MrCodeCombination::count();

        $this->artisan('mr-codes:import-iicl', ['--fix' => true])
            ->expectsOutputToContain('Codes created (active): none')
            ->assertSuccessful();

        $this->assertSame($codes, MrCode::count());
        $this->assertSame($combos, MrCodeCombination::count());
    }

    /** While any of the yard's own codes remain (Phase 1), new IICL codes arrive switched off. */
    public function test_new_codes_arrive_inactive_while_old_codes_remain(): void
    {
        DamageAssessmentRule::query()->delete(); // they point at the code
        MrCode::where('type', 'damage')->where('code', 'DT')->delete();
        MrCode::create(['type' => 'damage', 'code' => 'DEN', 'name' => 'Dent', 'is_active' => true]);

        $this->artisan('mr-codes:import-iicl', ['--fix' => true])
            ->expectsOutputToContain('inactive until the old codes are retired')
            ->assertSuccessful();

        $this->assertFalse(MrCode::where('type', 'damage')->where('code', 'DT')->value('is_active'));
    }

    /** A yard code with an IICL code's code is never overwritten. */
    public function test_a_yard_code_with_the_same_code_is_left_alone(): void
    {
        DamageAssessmentRule::query()->delete(); // they point at the code
        MrCode::where('type', 'component')->where('code', 'FLB')->delete();
        $ours = MrCode::create(['type' => 'component', 'code' => 'FLB', 'name' => 'Floor Board', 'is_active' => true]);

        $this->artisan('mr-codes:import-iicl', ['--fix' => true])
            ->expectsOutputToContain('component FLB: yours "Floor Board", IICL "Laminated planks"')
            ->assertSuccessful();

        $ours->refresh();
        $this->assertSame('Floor Board', $ours->name);
        $this->assertFalse($ours->is_iicl);
        $this->assertSame(0, MrCodeCombination::where('component_code_id', $ours->id)->count());
    }

    // ── The masters screen ──────────────────────────────────────────────────

    public function test_the_masters_screen_filters_iicl_codes(): void
    {
        $this->actingAsSystemAdmin();

        $iicl = $this->get(route('masters.mr-codes.index', ['damage', 'standard' => 'iicl']))->assertOk()->viewData('items');
        $this->assertTrue($iicl->contains('code', 'DT'));

        $own = $this->get(route('masters.mr-codes.index', ['material', 'standard' => 'own']))->viewData('items');
        $this->assertTrue($own->contains('code', 'STP'));

        $dry = $this->get(route('masters.mr-codes.index', ['repair', 'family' => 'DV']))->viewData('items');
        $this->assertTrue($dry->contains('code', 'GS'));
        $this->assertFalse($dry->contains('code', 'PI'), 'Pre-trip inspection is a reefer code.');

        $found = $this->get(route('masters.mr-codes.index', ['component', 'q' => 'Corner fitting']))->viewData('items');
        $this->assertTrue($found->contains('code', 'CFG'));
    }

    public function test_an_iicl_code_cannot_be_recoded_or_deleted(): void
    {
        $this->actingAsSystemAdmin();
        $dt = MrCode::where('type', 'damage')->where('code', 'DT')->firstOrFail();

        $this->patch(route('masters.mr-codes.update', ['damage', $dt]), ['code' => 'DX', 'name' => 'Dent'])->assertSessionHas('error');
        $this->assertSame('DT', $dt->fresh()->code);

        $this->patch(route('masters.mr-codes.update', ['damage', $dt]), ['code' => 'DT', 'name' => 'Dent / Bent (local wording)'])
            ->assertSessionHas('success');

        $this->delete(route('masters.mr-codes.destroy', ['damage', $dt]))->assertSessionHas('error');
        $this->assertNotNull($dt->fresh());

        // A location face is protected the same way.
        $b = MrCode::where('type', 'location')->where('code', 'B')->firstOrFail();
        $this->delete(route('masters.mr-codes.destroy', ['location', $b]))->assertSessionHas('error');
    }

    // ── The extractor ───────────────────────────────────────────────────────

    public function test_the_extractor_reads_the_dry_van_layout(): void
    {
        $xlsx = tempnam(sys_get_temp_dir(), 'ecs') . '.xlsx';
        $json = tempnam(sys_get_temp_dir(), 'ecs') . '.json';

        $w = new Writer();
        $w->openToFile($xlsx);
        $w->getCurrentSheet()->setName('IICL  ECS  ');
        $w->addRows([
            Row::fromValues(['IICL - Equipment Code Standards', 'Revised: November 14, 2025']),
            Row::fromValues(['#', 'Component Code', 'Description', 'Location', 'Damage Code', 'Damage', 'Repair Codes']),
            Row::fromValues(['DV', 'CFG', 'Corner fitting', ' ', 'BR', 'Broken', "\tRP, Replace"]),
            Row::fromValues(['DV', 'CFG', 'Corner fitting', ' ', 'BR', 'Broken', 'RP, Replace', 'WD, Weld']),
            Row::fromValues(['OT', 'TNA', 'Tarpaulin assembly', ' ', 'CU', 'Cut', 'PT, Patch']),
            Row::fromValues(['', 'Count of Code Combinations.', '', '', '', '', 4]),
        ]);
        $w->addNewSheetAndMakeItCurrent()->setName('List of Component Codes');
        $w->addRows([Row::fromValues(['Component Codes', 'Description', 'Dry Van Standard', 'Dry Van Palletwide', 'Open Top']),
            Row::fromValues(['CFG', 'Corner fitting  ', 'X', 'X', 'X']), Row::fromValues(['TNA', 'Tarpaulin Assembly', '', '', 'X'])]);
        $w->addNewSheetAndMakeItCurrent()->setName('List of Damage Codes');
        $w->addRows([Row::fromValues(['Damage Codes', 'Description']), Row::fromValues(['BR', 'Broken /Split']), Row::fromValues(['CU', 'Cut'])]);
        $w->addNewSheetAndMakeItCurrent()->setName(' List of Repair Codes');
        $w->addRows([Row::fromValues(['Repair Codes', 'Description']), Row::fromValues(['RP', 'Replace']),
            Row::fromValues(['WD', 'Weld']), Row::fromValues(['PT', 'Patch'])]);
        $w->close();

        $this->artisan('mr-codes:iicl-extract', ['file' => $xlsx, '--kind' => 'dry', '--revision' => '2025-11-14', '--out' => $json])
            ->assertSuccessful();

        $d = json_decode(file_get_contents($json), true);
        @unlink($xlsx);
        @unlink($json);

        $this->assertSame('2025-11-14', $d['revision']);
        $this->assertSame(['CFG', 'TNA'], array_column($d['codes']['component'], 'code'));
        $this->assertSame(['OT'], array_keys($d['codes']['component'][1]['families']), 'TNA is open top only.');
        $this->assertSame('Broken /Split', $d['codes']['damage'][0]['name']);
        // The duplicate CFG/BR row is merged, the tab before "RP" ignored, the count row skipped.
        $this->assertSame([['CFG', 'BR', ['RP', 'WD']]], $d['combinations']['DV']);
        $this->assertSame([['TNA', 'CU', ['PT']]], $d['combinations']['OT']);
        $this->assertSame([], $d['combinations']['PW']);
    }

    private function id(string $type, string $code): int
    {
        return MrCode::where('type', $type)->where('code', $code)->value('id');
    }
}
