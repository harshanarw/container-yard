<?php

namespace App\Services\MrCodes;

use App\Models\DamageAssessmentRule;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Models\MrCodeFamily;
use Illuminate\Support\Collection;

/**
 * Damage assessment rules from IICL's combinations (docs/mr-cedex-plan.md,
 * Phases 5 and 6): one rule for each component → damage → repair that IICL
 * allows on an equipment family, so every pre-defined rule is a standard one.
 *
 * - Families: dry van (DV), reefer box (RB) and reefer machinery (RM). A
 *   combination found in several families gives one rule, for the first of
 *   them in that order. The screens decide which rules fit a box from the
 *   combinations, not from the rule (MrCodePickerController::rules()).
 * - Location: the face a component belongs to when it has only one (floor
 *   boards on B, door parts on D, markings on E...). Reefer machinery sits in
 *   the front end: F. A component found on several faces (panels, posts,
 *   rails, claddings) has none: the surveyor gives it.
 * - Severity follows the repair: cleaning, cosmetic, adjustment, inspection
 *   and test work is minor; repair in place is moderate; replacement,
 *   sectioning and rebuilding are severe. A rule of thumb, not IICL: edit a
 *   rule on screen where the yard's practice differs.
 * - Names: in the family's own IICL wording (PAA is "Subfloor" on a reefer).
 *
 * plan() never proposes a rule for a combination that already has one
 * (active or not), so adding a family leaves hand-edited rules alone.
 */
final class AssessmentRuleGenerator
{
    /** The families rules are generated for, in priority order. */
    public const FAMILIES = ['DV', 'RB', 'RM'];

    /** Components that live on one face. */
    private const FACE = [
        'B' => ['FPP', 'FLB', 'FHS', 'FSA', 'FSP',
                // reefer T-floor
                'TFA', 'TFB', 'TFD', 'TFF', 'TFH', 'TFI', 'TFS'],
        'U' => ['CMA', 'CMO', 'CFS', 'FLA', 'FLP', 'FLS', 'FLT', 'TUB', 'TUC', 'TUP', 'RTL'],
        'T' => ['RCG'],
        'D' => ['DAA', 'DAH', 'DFA', 'DHC', 'DHL', 'DHR', 'DPL', 'DRH', 'DRT', 'DSB', 'DSC', 'DSH', 'DST',
                'GRS', 'GTA', 'HEP', 'HGA', 'HGB', 'HGP', 'LBA', 'LBB', 'LBC', 'LBG', 'LBH', 'LBL', 'LBR', 'LHH', 'RCK',
                // reefer door gaskets
                'GIN', 'GTO'],
        'I' => ['LSB', 'LSR'],
        'E' => ['MCE', 'MCH', 'MCO', 'MCU', 'MHC', 'MHT', 'MMI', 'MOL', 'MPD', 'MSD', 'MSN', 'MST', 'MUI', 'STU',
                // reefer markings
                'LLD', 'MCA', 'MCW', 'MRU'],
        'F' => ['BPS', 'COS'],
    ];

    /** Reefer machinery is mounted in the front end. */
    private const MACHINERY_FACE = 'F';

    /** Severity by repair code. Anything not listed is moderate. */
    private const MINOR  = ['CC', 'DO', 'GT', 'MC', 'MK', 'MV', 'PA', 'PS', 'SC', 'SD', 'WP', 'WW', 'FR', 'RE', 'RA',
                            // reefer: air clean, inspect, running test, pre-trip, pickle, test / calibrate
                            'AC', 'IP', 'MR', 'PI', 'PP', 'TC'];
    private const SEVERE = ['RP', 'SN', 'RC', 'RD', 'RM', 'RB'];

    public static function severity(string $repairCode): string
    {
        return in_array($repairCode, self::SEVERE, true) ? 'severe'
            : (in_array($repairCode, self::MINOR, true) ? 'minor' : 'moderate');
    }

    /**
     * The rules to create for these families: one per combination not yet
     * ruled, in family order, then component, damage and repair order.
     *
     * @param  list<string>  $families
     * @return Collection<int, array<string, mixed>> rows for damage_assessment_rules, plus 'family'
     */
    public function plan(array $families = self::FAMILIES): Collection
    {
        $families = array_values(array_intersect(self::FAMILIES, $families));
        $key = fn ($c, $d, $r) => "{$c}-{$d}-{$r}";

        $ruled = DamageAssessmentRule::query()
            ->get(['component_code_id', 'damage_code_id', 'repair_code_id'])
            ->mapWithKeys(fn ($r) => [$key($r->component_code_id, $r->damage_code_id, $r->repair_code_id) => true])
            ->all();

        $combos = MrCodeCombination::whereIn('family', $families)
            ->get(['family', 'component_code_id', 'damage_code_id', 'repair_code_id']);
        $codes = MrCode::whereIn('id', $combos->flatMap(fn ($c) => [$c->component_code_id, $c->damage_code_id, $c->repair_code_id])->unique())
            ->get(['id', 'code', 'name', 'sort_order'])->keyBy('id');
        $wording = MrCodeFamily::whereIn('mr_code_id', $codes->keys())->whereIn('family', $families)
            ->get(['mr_code_id', 'family', 'name'])
            ->mapWithKeys(fn ($w) => [$w->mr_code_id . '-' . $w->family => $w->name]);
        $faces = MrCode::where('type', 'location')->pluck('id', 'code');

        $faceOf = [];
        foreach (self::FACE as $face => $components) {
            foreach ($components as $c) {
                $faceOf[$c] = $face;
            }
        }

        $order = array_flip(self::FAMILIES);
        $combos = $combos
            ->filter(fn ($c) => isset($codes[$c->component_code_id], $codes[$c->damage_code_id], $codes[$c->repair_code_id]))
            ->sortBy(fn ($c) => sprintf('%d-%05d-%05d-%s', $order[$c->family],
                $codes[$c->component_code_id]->sort_order, $codes[$c->damage_code_id]->sort_order, $codes[$c->repair_code_id]->code));

        $rows = collect();
        foreach ($combos as $c) {
            $k = $key($c->component_code_id, $c->damage_code_id, $c->repair_code_id);
            if (isset($ruled[$k])) {
                continue;
            }
            $ruled[$k] = true;

            [$cmp, $dmg, $rep] = [$codes[$c->component_code_id], $codes[$c->damage_code_id], $codes[$c->repair_code_id]];
            // Dry van keeps the codes' own names (as seeded since Phase 5).
            $name = fn ($code) => $c->family === 'DV' ? $code->name : ($wording[$code->id . '-' . $c->family] ?? $code->name);
            $face = $c->family === 'RM' ? self::MACHINERY_FACE : ($faceOf[$cmp->code] ?? null);

            $rows->push([
                'family'            => $c->family,
                'name'              => mb_substr("{$name($cmp)} - {$name($dmg)} / {$name($rep)}", 0, 150),
                'location_code_id'  => $face ? ($faces[$face] ?? null) : null,
                'component_code_id' => $cmp->id,
                'damage_code_id'    => $dmg->id,
                'repair_code_id'    => $rep->id,
                'default_severity'  => self::severity($rep->code),
                'description'       => 'IICL ' . ($c->family === 'DV' ? '' : $c->family . ' ') . "{$cmp->code} {$dmg->code} {$rep->code}",
            ]);
        }

        return $rows->values();
    }

    /** Insert the planned rules after the existing ones. Returns how many. */
    public function create(Collection $plan): int
    {
        $next = (int) DamageAssessmentRule::max('sort_order');
        $now  = now();

        $rows = $plan->values()->map(fn ($r, $i) => array_diff_key($r, ['family' => 1]) + [
            'sort_order' => min($next + $i + 1, 65535),
            'is_active'  => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach ($rows->chunk(500) as $chunk) {
            DamageAssessmentRule::insert($chunk->values()->all());
        }

        return $rows->count();
    }
}
