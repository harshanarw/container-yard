<?php

namespace App\Console\Commands;

use App\Services\MrTariffImporter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Replace the general M&R tariff with the yard's own, from
 * database/data/mr-tariff/general-tariff.csv (docs/estimate-iicl-plan.md,
 * section 12). Reports by default; `--fix` writes.
 *
 * Makes a new tariff and switches the old ones off; deletes nothing.
 */
class MrTariffImportCommand extends Command
{
    protected $signature = 'mr-tariff:import
        {file? : CSV file (default: the yard\'s tariff in database/data/mr-tariff)}
        {--name=General M&R Tariff : name of the new tariff}
        {--currency=USD : currency of its prices and labour rate}
        {--from= : valid from (default today)}
        {--labour-rate= : general labour rate per hour, agreed with the yard (left out: 3.50, marked as a default)}
        {--details : list every item}
        {--fix : write the changes (otherwise report only)}';

    protected $description = 'Replace the general M&R tariff from a CSV file (report; --fix to write)';

    public function handle(MrTariffImporter $importer): int
    {
        $path = $this->argument('file') ?: MrTariffImporter::defaultPath();
        $fix  = (bool) $this->option('fix');
        $rate = $this->option('labour-rate');

        if ($rate !== null && (! is_numeric($rate) || (float) $rate <= 0)) {
            $this->error('--labour-rate must be a number more than 0.');

            return self::FAILURE;
        }
        if (! preg_match('/^[A-Z]{3}$/', (string) $this->option('currency'))) {
            $this->error('--currency must be a three-letter code, e.g. USD.');

            return self::FAILURE;
        }
        $from = $this->option('from') ?: today()->toDateString();
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || ! checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4))) {
            $this->error('--from must be a date, e.g. 2026-12-01.');

            return self::FAILURE;
        }

        $this->info(($fix ? 'Importing' : 'Report only (add --fix to write)') . ': ' . basename($path) . ' into ' . DB::getDatabaseName());

        if (! Schema::hasColumn('mr_tariff_items', 'is_default_price')) {
            $this->error('Run the migrations first (000332 and 000333 add the tariff columns).');

            return self::FAILURE;
        }

        ['items' => $items, 'errors' => $errors, 'warnings' => $warnings] = $importer->read($path);
        if ($errors) {
            $this->error(count($errors) . ' problem(s); nothing can be imported:');
            collect($errors)->take(30)->each(fn ($e) => $this->line("  {$e}"));

            return self::FAILURE;
        }
        if ($same = $importer->alreadyImported($path)) {
            $this->info("Already imported as \"{$same->name}\" (#{$same->id}). Nothing to do.");

            return self::SUCCESS;
        }

        $this->report($items, $warnings);

        $this->newLine();
        $this->line('Switched off (kept, not deleted):');
        $importer->replaced()->each(fn ($t) => $this->line("  #{$t->id} {$t->name}"
            . ($t->customer ? " ({$t->customer->name})" : '') . ": {$t->items_count} items, {$t->rules_count} simple rules"));

        $this->newLine();
        $this->line("New tariff: {$this->option('name')}, {$this->option('currency')}, from {$from}");
        $rate === null
            ? $this->warn('Labour rate: ' . number_format(MrTariffImporter::DEFAULT_LABOUR_RATE, 2) . ' per hour, marked as a default until the yard confirms or changes it.')
            : $this->line("Labour rate: {$rate} per hour");

        if ($fix) {
            $tariff = $importer->import($path, $items, [
                'name' => $this->option('name'), 'currency' => $this->option('currency'),
                'valid_from' => $from, 'labour_rate' => $rate === null ? null : (float) $rate,
            ]);
            $this->info("Imported as tariff #{$tariff->id}.");
        }

        return self::SUCCESS;
    }

    private function report(array $items, array $warnings): void
    {
        $all   = collect($items);
        $inUse = $all->where('is_active', true);
        $auto  = $inUse->filter(fn ($i) => $i['component_code_id'] && $i['repair_code_id']);

        $this->table(['', 'Items'], [
            ['In the file', $all->count() . ' (' . $all->sum(fn ($i) => max(1, count($i['steps']))) . ' prices)'],
            ['Price survey damages by themselves', $auto->count()],
            ['Picked by hand (no component or repair matched)', $inUse->count() - $auto->count()],
            ['Off', $all->count() - $inUse->count()],
            ['In use with a default price, to confirm', $all->where('is_default_price', true)->count()],
        ]);

        $name = fn ($i) => trim("{$i['tariff_code']} {$i['description']}");
        $this->line('Off:');
        $all->where('is_active', false)->each(fn ($i) => $this->line("  {$name($i)}: {$i['notes']}"));

        $defaults = $all->where('is_default_price', true);
        $this->newLine();
        $this->line('Default prices settled from the workbook:');
        $defaults->whereNull('flat_price')->each(fn ($i) => $this->line("  {$name($i)}: {$i['notes']}"));
        $this->line('Default flat prices (not from the workbook): ' . $defaults->whereNotNull('flat_price')->count() . '; list them with --details.');

        if ($warnings) {
            $this->newLine();
            $this->line('Not an IICL combination (still priced):');
            collect($warnings)->each(fn ($w) => $this->line("  {$w}"));
        }
        if ($this->option('details')) {
            $this->newLine();
            $codes = DB::table('mr_codes')->pluck('code', 'id');
            $this->table(['Item', 'Component', 'Repair', 'Unit', 'Only for', 'Prices', 'Status'], $all->map(fn ($i) => [
                $name($i), $codes[$i['component_code_id']] ?? '-', $codes[$i['repair_code_id']] ?? '-', $i['unit_type'],
                implode(' ', array_filter([$i['box_types'], $i['box_size'], $i['location_faces'], $i['location_rows']])),
                $i['flat_price'] !== null ? "flat {$i['flat_price']} ({$i['planned_hours']} h planned)" : collect($i['steps'])->map(fn ($s) => ($s['is_additional'] ? '+' : '') . "{$s['qty_from']}: {$s['labor_hours']} h + {$s['material_cost']}")->implode('; '),
                $i['is_default_price'] ? 'default' : ($i['is_active'] ? 'active' : 'off'),
            ])->all());
        }
    }
}
