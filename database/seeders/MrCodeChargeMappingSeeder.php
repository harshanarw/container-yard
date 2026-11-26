<?php

namespace Database\Seeders;

use App\Models\ChargeCode;
use App\Models\MrCode;
use App\Models\MrCodeChargeMapping;
use Illuminate\Database\Seeder;

/**
 * M&R code → charge code rules, on the IICL component and repair codes
 * (docs/mr-cedex-plan.md).
 *
 * Rules are evaluated by specificity score (higher wins):
 *   component + repair  = 3   → priority 10
 *   repair only         = 1   → priority 20
 *   wildcard (null+null)= 0   → priority 50
 *
 * Idempotent (updateOrCreate on component + repair).
 */
class MrCodeChargeMappingSeeder extends Seeder
{
    /** Repair-only fallbacks: IICL repair => [charge, note]. */
    private const BY_REPAIR = [
        'WW' => ['WSH',   'Water wash → washing / interior cleaning'],
        'SC' => ['WSH',   'Steam clean → washing'],
        'CC' => ['WSH',   'Chemical clean → washing'],
        'MC' => ['WSH',   'Mechanical clean → washing'],
        'WP' => ['WSH',   'Sweep → washing'],
        'DO' => ['WSH',   'Deodorise → washing'],
        'GT' => ['WSH',   'Remove glue and tape → washing'],
        'IP' => ['SRV',   'Inspect and report → survey / inspection fee'],
        'PI' => ['SRV',   'Pre-trip inspection → survey / inspection fee'],
        'PA' => ['PAINT', 'Paint → painting'],
        'PS' => ['PAINT', 'Surface prep and paint → painting / anti-corrosion treatment'],
        'MK' => ['PAINT', 'Remark → painting'],
        'MV' => ['PAINT', 'Remove markings → painting'],
        'PT' => ['PTCH',  'Patch → patching / sealing charge'],
        'WD' => ['WLD',   'Weld → welding repair charge'],
        'GW' => ['WLD',   'Straighten and weld → welding repair charge'],
        'SN' => ['WLD',   'Section → welding repair charge'],
        'IT' => ['WLD',   'Insert → welding repair charge'],
        'SE' => ['DOOR',  'Seal / reseal → door / gasket charge'],
        'GS' => ['DMR',   'Straighten → general damage repair'],
        'RS' => ['DMR',   'Straighten and resecure → general damage repair'],
        'SD' => ['DMR',   'Sand / grind → general damage repair'],
        'RE' => ['DMR',   'Resecure → general damage repair'],
        'RR' => ['DMR',   'Remove and refit → general damage repair'],
        'RA' => ['DMR',   'Realign → general damage repair'],
        'FR' => ['DMR',   'Free-up / lubricate → general damage repair'],
        'RC' => ['DMR',   'Recondition → general damage repair'],
        'RP' => ['DMR',   'Replace (generic) → general damage repair'],
    ];

    /** Component-specific: charge => [components, repairs]. */
    private const BY_COMPONENT = [
        'FLOR' => [['FPP', 'FLB'],               ['RP', 'SN', 'PT', 'IT', 'WD', 'SD']],
        'DOOR' => [['DAA', 'DAH', 'DFA', 'GTA', 'HGA', 'HGB', 'HGP', 'LBA', 'LBR', 'LBH', 'LBC', 'DHL'],
                   ['RP', 'GS', 'PT', 'RE', 'RS', 'SE', 'RR']],
        'WALL' => [['PAA'],                      ['RP', 'GS', 'SD', 'SN', 'IT']],
        'ROOF' => [['RLA', 'RCG'],               ['RP', 'GS', 'WD', 'SN']],
        'CORN' => [['CFG', 'CPA', 'CPI', 'CPO', 'CPJ', 'CPR'], ['RP', 'WD', 'GS', 'SN', 'IT']],
        'UND'  => [['CMA', 'CMO', 'FLA', 'FLP', 'FLS', 'FLT', 'TUB', 'TUC', 'TUP', 'RTL'], ['RP', 'WD', 'GS', 'SN', 'IT']],
    ];

    public function run(): void
    {
        $charges = ChargeCode::pluck('id', 'code');
        $comps   = MrCode::where('type', 'component')->pluck('id', 'code');
        $repairs = MrCode::where('type', 'repair')->pluck('id', 'code');

        if ($charges->isEmpty()) {
            $this->command?->warn('No charge codes found - run ChargeCodeSeeder first.');
            return;
        }
        if ($comps->isEmpty() || $repairs->isEmpty()) {
            $this->command?->warn('No M&R codes found - run MrCodeSeeder first.');
            return;
        }

        $rules = [['comp' => null, 'rep' => null, 'charge' => 'DMR', 'priority' => 50,
            'notes' => 'Default: any unmatched damage → general repair charge']];

        foreach (self::BY_REPAIR as $rep => [$charge, $note]) {
            $rules[] = ['comp' => null, 'rep' => $rep, 'charge' => $charge, 'priority' => 20, 'notes' => $note];
        }
        foreach (self::BY_COMPONENT as $charge => [$components, $reps]) {
            foreach ($components as $c) {
                foreach ($reps as $rep) {
                    // A weld on a door, a panel or a roof rail is still welding.
                    $chargeFor = ($rep === 'WD' && in_array($charge, ['DOOR', 'WALL'], true)) ? 'WLD' : $charge;
                    $rules[] = ['comp' => $c, 'rep' => $rep, 'charge' => $chargeFor, 'priority' => 10,
                        'notes' => "{$c} {$rep} → {$chargeFor}"];
                }
            }
        }

        $created = 0;
        $skipped = 0;
        foreach ($rules as $rule) {
            $compId   = $rule['comp'] ? ($comps[$rule['comp']] ?? null) : null;
            $repId    = $rule['rep'] ? ($repairs[$rule['rep']] ?? null) : null;
            $chargeId = $charges[$rule['charge']] ?? null;

            if (! $chargeId || ($rule['comp'] && ! $compId) || ($rule['rep'] && ! $repId)) {
                $skipped++;
                continue;
            }

            MrCodeChargeMapping::updateOrCreate(
                ['component_code_id' => $compId, 'repair_code_id' => $repId],
                ['charge_code_id' => $chargeId, 'priority' => $rule['priority'], 'is_active' => true, 'notes' => $rule['notes']],
            );
            $created++;
        }

        $this->command?->info("Seeded {$created} M&R code → charge code mapping rules ({$skipped} skipped: charge or code not found).");
    }
}
