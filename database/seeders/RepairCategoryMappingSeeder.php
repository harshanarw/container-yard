<?php

namespace Database\Seeders;

use App\Models\MrCode;
use App\Models\RepairCategory;
use App\Models\RepairCategoryMapping;
use Illuminate\Database\Seeder;

/**
 * Repair category auto-suggest rules for the Survey → Estimate → Work Order
 * workflow, on the IICL component codes (docs/mr-cedex-plan.md).
 *
 * Three-tier priority system:
 *
 *   Tier A (priority 5, resolver score 3) — component + repair_type exact match
 *       Forces clean_and_treat and paint to CLN/PNT even when a component rule
 *       would otherwise win.
 *
 *   Tier B (priority 10, resolver score 2) — component-only (any repair type)
 *       Maps every IICL dry-van component to its category.
 *
 *   Tier C (priority 20, resolver score 1) — repair-type-only global fallback.
 *
 * Repair type enum: replace | repair | weld | straighten | clean_and_treat | paint
 *
 * Replaces every rule (destructive). Needs RepairCategorySeeder and
 * MrCodeSeeder first.
 */
class RepairCategoryMappingSeeder extends Seeder
{
    /** Category code => IICL components. */
    public const GROUPS = [
        // Structural — corner fittings and posts, panels, rails, lashing
        'STR' => ['CFG', 'CPA', 'CPI', 'CPJ', 'CPL', 'CPO', 'CPR', 'PAA', 'RLA', 'RLG', 'RCI', 'RDP',
                  'HWH', 'HWR', 'LSB', 'LSR'],
        // Doors — door assembly, frame, hardware, gaskets, hinges, locking gear
        'DR'  => ['DAA', 'DAH', 'DFA', 'DHC', 'DHL', 'DHR', 'DPL', 'DRH', 'DRT', 'DSB', 'DSC', 'DSH', 'DST',
                  'GRS', 'GTA', 'HEP', 'HGA', 'HGB', 'HGP', 'LBA', 'LBB', 'LBC', 'LBG', 'LBH', 'LBL', 'LBR',
                  'LHH', 'RCK'],
        // Floor — floorboards, floor supports, cross members
        'FL'  => ['FPP', 'FLB', 'FHS', 'FSA', 'FSP', 'CFS', 'CMA', 'CMO'],
        // Roof
        'RF'  => ['RCG'],
        // Mechanical — understructure, fork pockets, tunnel, vents, tracking
        'MCH' => ['FLA', 'FLP', 'FLS', 'FLT', 'TUB', 'TUC', 'TUP', 'RTL', 'VRA', 'STU'],
        // Painting — markings
        'PNT' => ['MCE', 'MCH', 'MCO', 'MCU', 'MHC', 'MHT', 'MMI', 'MOL', 'MPD', 'MSD', 'MSN', 'MST', 'MUI'],
    ];

    public function run(): void
    {
        $cat  = RepairCategory::pluck('id', 'code');
        $comp = MrCode::where('type', 'component')->pluck('id', 'code');

        if ($cat->isEmpty()) {
            $this->command?->warn('No repair categories found - run RepairCategorySeeder first.');
            return;
        }

        RepairCategoryMapping::query()->delete();

        $rules = [];
        $add = function (string $catCode, ?string $compCode, ?string $repairType, int $priority) use (&$rules, $cat, $comp) {
            $categoryId  = $cat[$catCode] ?? null;
            $componentId = $compCode ? ($comp[$compCode] ?? null) : null;
            if (! $categoryId || ($compCode && ! $componentId) || (! $componentId && ! $repairType)) {
                return;
            }
            $rules[] = [
                'repair_category_id' => $categoryId,
                'component_code_id'  => $componentId,
                'repair_type'        => $repairType,
                'priority'           => $priority,
                'is_active'          => true,
            ];
        };

        foreach (self::GROUPS as $category => $components) {
            foreach ($components as $c) {
                // Tier A: cleaning and painting win over the component's category.
                $add('CLN', $c, 'clean_and_treat', 5);
                if ($category !== 'PNT') {
                    $add('PNT', $c, 'paint', 5);
                }
                // Tier B: the component's own category.
                $add($category, $c, null, 10);
            }
        }

        // Tier C: global fallbacks.
        $add('CLN', null, 'clean_and_treat', 20);
        $add('PNT', null, 'paint', 20);

        foreach ($rules as $rule) {
            RepairCategoryMapping::create($rule);
        }

        $this->command?->info('Seeded ' . count($rules) . ' repair category mapping rules (IICL components).');
    }
}
