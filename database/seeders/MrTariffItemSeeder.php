<?php

namespace Database\Seeders;

use App\Models\MrTariffHeader;
use App\Services\MrTariffImporter;
use Illuminate\Database\Seeder;

/**
 * The yard's general M&R tariff, on a NEW database only: it does nothing when
 * any tariff exists. Its labour rate is the default one, marked as such.
 *
 * On an existing database use `mr-tariff:import` (report, then --fix).
 */
class MrTariffItemSeeder extends Seeder
{
    public function run(): void
    {
        if (MrTariffHeader::exists()) {
            $this->command?->info('  M&R tariff: one exists already; nothing changed.');

            return;
        }

        $importer = app(MrTariffImporter::class);
        $path     = MrTariffImporter::defaultPath();
        $read     = $importer->read($path);
        if ($read['errors']) {
            throw new \RuntimeException("M&R tariff file:\n" . implode("\n", $read['errors']));
        }

        $importer->import($path, $read['items'], [
            'name' => 'General M&R Tariff', 'currency' => 'USD', 'valid_from' => '2024-01-01',
        ]);
        $this->command?->info('  M&R tariff: ' . count($read['items']) . ' items.');
    }
}
