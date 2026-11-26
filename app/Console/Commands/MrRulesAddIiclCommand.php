<?php

namespace App\Console\Commands;

use App\Models\DamageAssessmentRule;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Services\MrCodes\AssessmentRuleGenerator;
use Illuminate\Console\Command;

/**
 * Add damage assessment rules for IICL combinations that have none yet
 * (docs/mr-cedex-plan.md, Phase 6: reefer box and reefer machinery).
 *
 * Additive: existing rules, including hand-edited ones, are never changed or
 * deleted, and a combination that already has a rule (active or not) is
 * skipped, so a second run adds nothing. Reports by default; `--fix` adds.
 */
class MrRulesAddIiclCommand extends Command
{
    protected $signature = 'mr-rules:add-iicl
        {--family=RB,RM : IICL families, comma separated (DV, RB, RM)}
        {--fix : add the rules (otherwise report only)}';

    protected $description = 'Add damage assessment rules for IICL combinations without one, e.g. reefer (report; --fix)';

    public function handle(AssessmentRuleGenerator $generator): int
    {
        $families = array_values(array_filter(array_map('trim', explode(',', strtoupper((string) $this->option('family'))))));
        $unknown = array_diff($families, AssessmentRuleGenerator::FAMILIES);
        if (! $families || $unknown) {
            $this->error('Families: ' . implode(', ', AssessmentRuleGenerator::FAMILIES) . '. Not known: ' . implode(', ', $unknown));
            return self::FAILURE;
        }

        $fix = (bool) $this->option('fix');
        $this->info(($fix ? 'Applying' : 'Report only (add --fix to apply)') . ' - database: ' . config('database.connections.' . config('database.default') . '.database'));

        if (! MrCodeCombination::whereIn('family', $families)->exists()) {
            $this->error('No IICL combinations for ' . implode(', ', $families) . '. Run mr-codes:import-iicl first.');
            return self::FAILURE;
        }

        $plan = $generator->plan($families);
        $faces = MrCode::where('type', 'location')->pluck('code', 'id');

        $this->line('Rules now: ' . DamageAssessmentRule::count() . ' (kept as they are).');
        $rows = [];
        foreach ($families as $f) {
            $mine = $plan->where('family', $f);
            $combos = MrCodeCombination::where('family', $f)->count();
            $rows[] = [$f, $combos, $combos - $mine->count(), $mine->count(),
                $mine->where('default_severity', 'minor')->count() . ' / ' . $mine->where('default_severity', 'moderate')->count() . ' / ' . $mine->where('default_severity', 'severe')->count(),
                $mine->countBy(fn ($r) => $faces[$r['location_code_id']] ?? 'any')->sortKeys()->map(fn ($n, $k) => "{$k} {$n}")->implode(', ')];
        }
        $this->table(['Family', 'IICL combinations', 'Already a rule', 'To add', 'Minor / moderate / severe', 'Faces'], $rows);

        if ($plan->isEmpty()) {
            $this->info('Nothing to add.');
            return self::SUCCESS;
        }

        $this->line('Examples:');
        foreach ($plan->groupBy('family') as $f => $list) {
            foreach ($list->take(3) as $r) {
                $this->line("  {$r['description']}  {$r['name']}  [" . ($faces[$r['location_code_id']] ?? 'any face') . ", {$r['default_severity']}]");
            }
        }

        if (! $fix) {
            $this->warn('Nothing written. Run again with --fix to add ' . $plan->count() . ' rules.');
            return self::SUCCESS;
        }

        $added = $generator->create($plan);
        $this->info("Added {$added} rules. Rules now: " . DamageAssessmentRule::count() . '.');

        return self::SUCCESS;
    }
}
