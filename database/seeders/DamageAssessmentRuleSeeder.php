<?php

namespace Database\Seeders;

use App\Models\DamageAssessmentRule;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use Illuminate\Database\Seeder;

/**
 * Damage assessment rules: one for every component → damage → repair
 * combination the IICL Equipment Code Standards allow on a dry van
 * (docs/mr-cedex-plan.md), so every pre-defined rule is a standard one.
 *
 * - Location: the face a component belongs to when it has only one (floor
 *   boards on `B`, door parts on `D`, roof bows on `T`...). A component found
 *   on several faces (panels, corner posts, rails) has none: the surveyor
 *   gives it.
 * - Severity follows the repair: cleaning, cosmetic and adjustment work is
 *   minor; repair in place is moderate; replacement or sectioning is severe.
 *   Edit a rule on screen where your practice differs.
 *
 * Replaces every rule (destructive). Needs MrCodeSeeder (the IICL codes and
 * combinations) first. Reefer and open-top rules are not generated.
 */
class DamageAssessmentRuleSeeder extends Seeder
{
    /** Components that live on one face. */
    private const FACE = [
        'B' => ['FPP', 'FLB', 'FHS', 'FSA', 'FSP'],
        'U' => ['CMA', 'CMO', 'CFS', 'FLA', 'FLP', 'FLS', 'FLT', 'TUB', 'TUC', 'TUP', 'RTL'],
        'T' => ['RCG'],
        'D' => ['DAA', 'DAH', 'DFA', 'DHC', 'DHL', 'DHR', 'DPL', 'DRH', 'DRT', 'DSB', 'DSC', 'DSH', 'DST',
                'GRS', 'GTA', 'HEP', 'HGA', 'HGB', 'HGP', 'LBA', 'LBB', 'LBC', 'LBG', 'LBH', 'LBL', 'LBR', 'LHH', 'RCK'],
        'I' => ['LSB', 'LSR'],
        'E' => ['MCE', 'MCH', 'MCO', 'MCU', 'MHC', 'MHT', 'MMI', 'MOL', 'MPD', 'MSD', 'MSN', 'MST', 'MUI', 'STU'],
    ];

    /** Severity by repair code. Anything not listed is moderate. */
    private const MINOR  = ['CC', 'DO', 'GT', 'MC', 'MK', 'MV', 'PA', 'PS', 'SC', 'SD', 'WP', 'WW', 'FR', 'RE', 'RA'];
    private const SEVERE = ['RP', 'SN', 'RC', 'RD', 'RM'];

    public function run(): void
    {
        DamageAssessmentRule::query()->delete();

        $faceOf = [];
        foreach (self::FACE as $face => $components) {
            foreach ($components as $c) {
                $faceOf[$c] = $face;
            }
        }
        $faces = MrCode::where('type', 'location')->pluck('id', 'code');

        $combos = MrCodeCombination::where('family', 'DV')
            ->with(['componentCode:id,code,name,sort_order', 'damageCode:id,code,name,sort_order', 'repairCode:id,code,name'])
            ->get()
            ->sortBy(fn ($c) => sprintf('%05d-%05d-%s', $c->componentCode->sort_order, $c->damageCode->sort_order, $c->repairCode->code))
            ->values();

        if ($combos->isEmpty()) {
            $this->command?->warn('No IICL dry-van combinations found - run MrCodeSeeder first.');
            return;
        }

        $rows = [];
        foreach ($combos as $i => $c) {
            $cmp = $c->componentCode;
            $rep = $c->repairCode->code;

            $rows[] = [
                'name'              => mb_substr("{$cmp->name} - {$c->damageCode->name} / {$c->repairCode->name}", 0, 150),
                'location_code_id'  => isset($faceOf[$cmp->code]) ? ($faces[$faceOf[$cmp->code]] ?? null) : null,
                'component_code_id' => $cmp->id,
                'damage_code_id'    => $c->damage_code_id,
                'repair_code_id'    => $c->repair_code_id,
                'default_severity'  => in_array($rep, self::SEVERE, true) ? 'severe' : (in_array($rep, self::MINOR, true) ? 'minor' : 'moderate'),
                'description'       => "IICL {$cmp->code} {$c->damageCode->code} {$rep}",
                'sort_order'        => min($i + 1, 65535),
                'is_active'         => true,
                'created_at'        => now(),
                'updated_at'        => now(),
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DamageAssessmentRule::insert($chunk);
        }

        $this->command?->info('Seeded ' . count($rows) . ' damage assessment rules (IICL dry-van combinations).');
    }
}
