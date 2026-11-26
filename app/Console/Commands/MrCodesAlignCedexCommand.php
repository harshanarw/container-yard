<?php

namespace App\Console\Commands;

use App\Models\MrCode;
use App\Services\MrCodes\IiclCodeImporter;
use Database\Seeders\MrCodeSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Switch the M&R code masters to IICL / CEDEX (Phase 2 of
 * docs/mr-cedex-plan.md):
 *
 *   1. clear the rules built on the old codes: damage assessment rules,
 *      M&R tariff rules (the tariff headers stay), code → charge mappings and
 *      repair category mappings;
 *   2. delete the yard's own location, component, damage and repair codes;
 *   3. create the ten ISO 9897 location faces (L R F D T B U I E X);
 *   4. import the IICL codes again (the old `FLB` no longer blocks IICL `FLB`)
 *      and switch every IICL code on.
 *
 * Material and responsibility codes are not touched.
 *
 * Reports by default; `--fix` applies. **Refuses** while a survey, estimate,
 * work order or repair invoice line still uses an old code: deleting the code
 * would blank it on that record. Run `mr:purge-transactions --fix` first.
 *
 * Then re-create the rules on the new codes, with the seeders named in the
 * report.
 */
class MrCodesAlignCedexCommand extends Command
{
    protected $signature = 'mr-codes:align-cedex {--fix : apply (otherwise report only)}';

    protected $description = 'Retire the old M&R codes and rules, switch to IICL / CEDEX codes and ISO location faces (report; --fix)';

    private const OLD_TYPES = ['location', 'component', 'damage', 'repair'];

    private const RULE_TABLES = ['damage_assessment_rules', 'mr_tariff_rules', 'mr_code_charge_mappings', 'repair_category_mappings'];

    /** table => code columns that can hold an old code. */
    private const USERS = [
        'damages'              => ['location_code_id', 'component_code_id', 'damage_code_id', 'repair_code_id'],
        'estimate_line_items'  => ['location_code_id', 'component_code_id', 'damage_code_id', 'repair_code_id'],
        'work_order_lines'     => ['location_code_id', 'component_code_id', 'damage_code_id', 'repair_code_id'],
        'repair_invoice_lines' => ['location_code_id', 'component_code_id', 'damage_code_id', 'repair_code_id'],
    ];

    public function handle(): int
    {
        $fix   = (bool) $this->option('fix');
        $faces = array_column(MrCodeSeeder::LOCATION_FACES, 'code');

        $old = MrCode::whereIn('type', self::OLD_TYPES)->where('is_iicl', false)
            ->where(fn ($q) => $q->where('type', '!=', 'location')->orWhereNotIn('code', $faces))
            ->get(['id', 'type', 'code']);
        $oldIds = $old->pluck('id')->all();

        $this->info(($fix ? 'Applying' : 'Report only (add --fix to apply)') . ' - database: '
            . config('database.connections.' . config('database.default') . '.database'));

        // ── Records still using an old code ────────────────────────────────
        $inUse = [];
        foreach (self::USERS as $table => $cols) {
            $n = $oldIds ? DB::table($table)->where(function ($q) use ($cols, $oldIds) {
                foreach ($cols as $col) {
                    $q->orWhereIn($col, $oldIds);
                }
            })->count() : 0;
            if ($n) {
                $inUse[] = [$table, $n];
            }
        }

        $this->table(['Old codes to delete', 'Count'], collect(self::OLD_TYPES)
            ->map(fn ($t) => [$t, $old->where('type', $t)->count() . ($old->where('type', $t)->isNotEmpty() ? ' (' . $old->where('type', $t)->pluck('code')->implode(' ') . ')' : '')])->all());
        $this->table(['Rules to clear', 'Rows'], collect(self::RULE_TABLES)->map(fn ($t) => [$t, DB::table($t)->count()])->all());
        $this->line('Location faces to create or keep: ' . implode(' ', $faces));
        $this->line('IICL codes: ' . MrCode::where('is_iicl', true)->count() . ' now (' . MrCode::where('is_iicl', true)->where('is_active', false)->count() . ' inactive); all are switched on.');

        if ($inUse) {
            $this->error('Refused: these records still use an old code, and deleting the code would blank it on them:');
            $this->table(['Table', 'Records'], $inUse);
            $this->line('Run php artisan mr:purge-transactions (report, then --fix) first.');
            return self::FAILURE;
        }

        if (! $fix) {
            $this->line('');
            $this->line('Take a database backup, then run with --fix.');
            return self::SUCCESS;
        }

        $report = DB::transaction(function () use ($oldIds) {
            foreach (self::RULE_TABLES as $t) {
                DB::table($t)->delete();
            }
            MrCode::whereIn('id', $oldIds)->delete();
            MrCodeSeeder::seedLocationFaces();

            $report = (new IiclCodeImporter())->import(activateNew: true);
            MrCode::where('is_iicl', true)->update(['is_active' => true]);

            return $report;
        });

        $this->info('Done. ' . count($oldIds) . ' old codes deleted, rules cleared, '
            . MrCode::where('is_iicl', true)->where('is_active', true)->count() . ' IICL codes active.');
        if ($report['collisions']) {
            $this->warn('Still colliding: ' . implode('; ', $report['collisions']));
        }
        $this->line('');
        $this->warn('Next: re-create the rules on the new codes:');
        foreach (['MrCodeChargeMappingSeeder', 'RepairCategoryMappingSeeder', 'DamageAssessmentRuleSeeder'] as $s) {
            $this->line("  php artisan db:seed --class={$s} --force");
        }
        $this->line('  (and MrTariffSeeder only if you want the sample tariff rules; otherwise enter real ones on screen)');

        return self::SUCCESS;
    }
}
