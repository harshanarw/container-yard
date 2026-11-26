<?php

namespace App\Console\Commands;

use App\Models\MrCodeFamily;
use App\Services\MrCodes\IiclCodeImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Load the IICL Equipment Code Standards (database/data/iicl/*.json, made by
 * `mr-codes:iicl-extract`) into the M&R code masters. See
 * docs/mr-cedex-plan.md and IiclCodeImporter for the rules.
 *
 * Reports by default; `--fix` writes. Re-runnable: a new IICL revision is
 * extracted, reviewed as a diff, and imported again.
 *
 * New codes arrive **inactive while the yard's old codes are still in use**
 * (Phase 1), and active once `mr-codes:align-cedex` has retired them.
 */
class MrCodesImportIiclCommand extends Command
{
    protected $signature = 'mr-codes:import-iicl
        {--fix : write the changes (otherwise report only)}
        {--path= : folder holding dry.json / reefer.json (default database/data/iicl)}';

    protected $description = 'Import the IICL Equipment Code Standards into the M&R code masters (report; --fix to write)';

    public function handle(): int
    {
        $fix      = (bool) $this->option('fix');
        $importer = new IiclCodeImporter($this->option('path') ?: null);

        try {
            $files = $importer->files();
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $activate = ! IiclCodeImporter::legacyCodesRemain();

        $this->info(($fix ? 'Importing' : 'Report only (add --fix to write)') . ': IICL dry ' . $files['dry']['revision']
            . ', reefer ' . $files['reefer']['revision']);

        // The report is the import run inside a transaction that is rolled
        // back, so it shows exactly what --fix would do.
        DB::beginTransaction();
        try {
            $report = $importer->import($activate);
            $fix ? DB::commit() : DB::rollBack();
        } catch (\Throwable $e) {
            DB::rollBack();
            throw $e;
        }

        $this->printReport($report, $activate);

        return self::SUCCESS;
    }

    private function printReport(array $r, bool $activate): void
    {
        $this->line('');
        $this->line('Codes created (' . ($activate ? 'active' : 'inactive until the old codes are retired') . '): '
            . (collect($r['created'])->map(fn ($n, $t) => "{$t} {$n}")->implode(', ') ?: 'none'));
        $this->line('Codes updated: ' . count($r['updated']) . ($r['updated'] ? ' (' . implode(', ', array_slice($r['updated'], 0, 20)) . (count($r['updated']) > 20 ? ', …' : '') . ')' : ''));
        $this->line('Codes unchanged: ' . $r['unchanged']);

        $this->line('');
        $this->table(['Family', 'Combinations before', 'After', 'Skipped (code not imported)'],
            collect($r['combinations'])->map(fn ($c, $f) => [$f . ' ' . MrCodeFamily::FAMILIES[$f], $c['before'], $c['after'], $c['skipped']])->values()->all());

        if ($r['collisions']) {
            $this->warn('Left alone, a code of yours with the same code (mr-codes:align-cedex retires it, then re-import):');
            foreach ($r['collisions'] as $line) $this->line('  ' . $line);
        }
        if ($r['family_dropped']) {
            $this->warn('No longer listed by IICL:');
            foreach ($r['family_dropped'] as $line) $this->line('  ' . $line);
        }
    }
}
