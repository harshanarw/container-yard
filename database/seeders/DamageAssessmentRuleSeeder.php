<?php

namespace Database\Seeders;

use App\Models\DamageAssessmentRule;
use App\Models\MrCodeCombination;
use App\Services\MrCodes\AssessmentRuleGenerator;
use Illuminate\Database\Seeder;

/**
 * Damage assessment rules: one for every component → damage → repair
 * combination the IICL Equipment Code Standards allow on a dry van, a reefer
 * box or reefer machinery (docs/mr-cedex-plan.md, Phases 5 and 6). Faces,
 * severities and names: App\Services\MrCodes\AssessmentRuleGenerator.
 *
 * Replaces every rule (destructive: hand edits are lost). Needs MrCodeSeeder
 * (the IICL codes and combinations) first. On live, add a family's rules with
 * `php artisan mr-rules:add-iicl` instead, which keeps the rules there.
 */
class DamageAssessmentRuleSeeder extends Seeder
{
    public function run(): void
    {
        DamageAssessmentRule::query()->delete();

        if (! MrCodeCombination::where('family', 'DV')->exists()) {
            $this->command?->warn('No IICL combinations found - run MrCodeSeeder first.');
            return;
        }

        $generator = app(AssessmentRuleGenerator::class);
        $plan = $generator->plan();
        $generator->create($plan);

        $by = $plan->countBy('family');
        $this->command?->info('Seeded ' . $plan->count() . ' damage assessment rules (IICL: dry van ' . ($by['DV'] ?? 0)
            . ', reefer box ' . ($by['RB'] ?? 0) . ', reefer machinery ' . ($by['RM'] ?? 0) . ').');
    }
}
