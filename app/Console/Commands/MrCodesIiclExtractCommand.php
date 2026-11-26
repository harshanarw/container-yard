<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Turn an IICL Equipment Code Standards workbook into the JSON data file the
 * import reads (database/data/iicl/). Phase 1 of docs/mr-cedex-plan.md.
 *
 * Two layouts, from https://www.iicl.org/technical-documents/iso-cedex-codes-css-ecs/:
 *
 *   --kind=dry     "IICL ECS - Dry Van, Palletwide & Open Top": component,
 *                  damage and repair lists, and one combination sheet whose
 *                  first column says DV / OT / PW.
 *   --kind=reefer  "IICL Refrigerated Container ECS": box and machinery
 *                  component lists, damage and repair lists, and a
 *                  combination sheet each for box (RB) and machinery (RM).
 *
 * The output is committed, so a new IICL revision is a reviewable diff. It
 * writes nothing to the database; `mr-codes:import-iicl` does that.
 */
class MrCodesIiclExtractCommand extends Command
{
    protected $signature = 'mr-codes:iicl-extract
        {file : the IICL .xlsx}
        {--kind= : dry or reefer}
        {--revision= : the revision date printed on the workbook, YYYY-MM-DD}
        {--out= : output path (default database/data/iicl/<kind>.json)}';

    protected $description = 'Extract an IICL Equipment Code Standards workbook to the JSON the M&R code import reads';

    /** @var array<string, array<int, array<int, string>>> sheet name (normalised) => rows */
    private array $sheets = [];

    private array $warnings = [];

    public function handle(): int
    {
        $kind = $this->option('kind');
        if (! in_array($kind, ['dry', 'reefer'], true)) {
            $this->error('--kind must be dry or reefer.');
            return self::FAILURE;
        }
        $revision = (string) $this->option('revision');
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $revision)) {
            $this->error('--revision is required, as YYYY-MM-DD (the date printed on the workbook).');
            return self::FAILURE;
        }
        $file = $this->argument('file');
        if (! is_file($file)) {
            $this->error("No such file: {$file}");
            return self::FAILURE;
        }

        $this->readWorkbook($file);

        $data = $kind === 'dry' ? $this->extractDry() : $this->extractReefer();
        $data = ['kind' => $kind, 'revision' => $revision, 'source_file' => basename($file)] + $data
            + ['warnings' => array_values(array_unique($this->warnings))];

        $out = $this->option('out') ?: database_path("data/iicl/{$kind}.json");
        if (! is_dir(dirname($out))) {
            mkdir(dirname($out), 0775, true);
        }
        file_put_contents($out, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

        foreach (['component', 'damage', 'repair'] as $type) {
            $this->line(sprintf('%-10s %d codes', $type, count($data['codes'][$type])));
        }
        foreach ($data['combinations'] as $family => $rows) {
            $this->line(sprintf('%-10s %d component/damage rows', $family, count($rows)));
        }
        foreach ($data['warnings'] as $w) {
            $this->warn($w);
        }
        $this->info("Written: {$out}");

        return self::SUCCESS;
    }

    // ── Dry van / open top / palletwide ─────────────────────────────────────

    private function extractDry(): array
    {
        $families = ['DV', 'OT', 'PW'];

        // Columns: code, name, Dry Van Standard, Dry Van Palletwide, Open Top.
        $components = [];
        foreach (array_slice($this->sheet('list of component codes'), 1) as $r) {
            $code = $this->code($r[0] ?? '', 3);
            if (! $code) continue;
            $applies = array_filter(['DV' => $r[2] ?? '', 'PW' => $r[3] ?? '', 'OT' => $r[4] ?? ''], fn ($x) => strtoupper($x) === 'X');
            $components[$code] = $this->entry($code, $r[1] ?? '', null, array_keys($applies) ?: $families);
        }

        $damage = $this->simpleList('list of damage codes', 2, $families, null);
        $repair = $this->simpleList('list of repair codes', 2, $families, null);

        // Combination sheet: family, component, name, location (unused), damage, damage name, repairs...
        $combos = array_fill_keys($families, []);
        foreach ($this->sheet('iicl ecs') as $r) {
            $family = strtoupper($r[0] ?? '');
            if (! in_array($family, $families, true)) continue;
            $this->addCombination($combos, $family, $r[1] ?? '', $r[4] ?? '', array_slice($r, 6), $components, $damage, $repair, $r[2] ?? '');
        }

        return $this->package($components, $damage, $repair, $combos);
    }

    // ── Reefer box and machinery ────────────────────────────────────────────

    private function extractReefer(): array
    {
        $components = [];
        foreach (['box components' => 'RB', 'machinery components' => 'RM'] as $sheet => $family) {
            foreach (array_slice($this->sheet($sheet), 1) as $r) {
                $code = $this->code($r[0] ?? '', 3);
                if (! $code) continue;
                if (isset($components[$code])) {
                    $components[$code]['families'][$family] = $this->familyWording($r[1] ?? '', $r[2] ?? '');
                    continue;
                }
                $components[$code] = $this->entry($code, $r[1] ?? '', $r[2] ?? '', [$family]);
            }
        }

        // Damage: code, name, description. Repair: code, name, "XX, name", description.
        $damage = $this->simpleList('damage codes', 2, ['RB', 'RM'], 2);
        $repair = $this->simpleList('repair codes', 2, ['RB', 'RM'], 3);

        // Box: component, name, description, damage, damage name, repairs...
        // Machinery adds a damage description before the repairs; repairs are
        // recognised by their "XX, name" shape from column 5 on, in both.
        $combos = ['RB' => [], 'RM' => []];
        foreach (['box ecs codes' => 'RB', 'machinery ecs codes' => 'RM'] as $sheet => $family) {
            foreach ($this->sheet($sheet) as $r) {
                $this->addCombination($combos, $family, $r[0] ?? '', $r[3] ?? '', array_slice($r, 5), $components, $damage, $repair, $r[1] ?? '');
            }
        }

        return $this->package($components, $damage, $repair, $combos);
    }

    // ── Shared pieces ───────────────────────────────────────────────────────

    private function simpleList(string $sheet, int $length, array $families, ?int $descriptionColumn): array
    {
        $out = [];
        foreach (array_slice($this->sheet($sheet), 1) as $r) {
            $code = $this->code($r[0] ?? '', $length);
            if (! $code) continue;
            $desc = $descriptionColumn !== null ? ($r[$descriptionColumn] ?? '') : '';
            $out[$code] = $this->entry($code, $r[1] ?? '', $desc, $families);
        }
        return $out;
    }

    private function addCombination(array &$combos, string $family, string $comp, string $dmg, array $repairCells,
        array &$components, array $damage, array $repair, string $compName): void
    {
        $comp = $this->code($comp, 3);
        $dmg  = $this->code($dmg, 2);
        if (! $comp || ! $dmg) return;

        if (! isset($components[$comp])) {
            $this->warnings[] = "Component {$comp} is used in the {$family} combinations but missing from the component list; added from the combination sheet.";
            $components[$comp] = $this->entry($comp, $compName, null, [$family]);
        } elseif (! isset($components[$comp]['families'][$family])) {
            $components[$comp]['families'][$family] = $this->familyWording($components[$comp]['name'], null);
        }
        if (! isset($damage[$dmg])) {
            $this->warnings[] = "Damage {$dmg} on {$comp} ({$family}) is not in the damage list; combination skipped.";
            return;
        }

        $reps = [];
        foreach ($repairCells as $cell) {
            if (! preg_match('/^([A-Z]{2})\s*[,.]/', $cell, $m)) continue;
            if (! isset($repair[$m[1]])) {
                $this->warnings[] = "Repair {$m[1]} on {$comp}/{$dmg} ({$family}) is not in the repair list; skipped.";
                continue;
            }
            $reps[] = $m[1];
        }
        if (! $reps) return;

        $key = "{$comp}|{$dmg}";
        $combos[$family][$key] = array_values(array_unique(array_merge($combos[$family][$key] ?? [], $reps)));
    }

    private function package(array $components, array $damage, array $repair, array $combos): array
    {
        $flat = [];
        foreach ($combos as $family => $rows) {
            ksort($rows);
            $flat[$family] = [];
            foreach ($rows as $key => $reps) {
                [$c, $d] = explode('|', $key);
                sort($reps);
                $flat[$family][] = [$c, $d, $reps];
            }
        }

        return [
            'codes' => [
                'component' => array_values($components),
                'damage'    => array_values($damage),
                'repair'    => array_values($repair),
            ],
            'combinations' => $flat,
        ];
    }

    private function entry(string $code, string $name, ?string $description, array $families): array
    {
        $name = $this->name($name);
        $description = $description !== null && $description !== '' ? $this->trimTo($description, 255) : null;

        return [
            'code'        => $code,
            'name'        => $name,
            'description' => $description,
            'families'    => array_fill_keys($families, $this->familyWording($name, $description)),
        ];
    }

    private function familyWording(string $name, ?string $description): array
    {
        return ['name' => $this->name($name), 'description' => $description ? $this->trimTo($description, 255) : null];
    }

    /** "FR, Free-up / includ. lubricate" → "Free-up / includ. lubricate"; trimmed to the column. */
    private function name(string $name): string
    {
        return $this->trimTo(preg_replace('/^[A-Z]{2}\s*,\s*/', '', $name), 100);
    }

    private function trimTo(string $text, int $length): string
    {
        return mb_substr(trim($text), 0, $length);
    }

    private function code(string $raw, int $length): ?string
    {
        $code = strtoupper(trim($raw));
        return preg_match('/^[A-Z]{' . $length . '}$/', $code) ? $code : null;
    }

    private function readWorkbook(string $file): void
    {
        $reader = new Reader();
        $reader->open($file);
        foreach ($reader->getSheetIterator() as $sheet) {
            $rows = [];
            foreach ($sheet->getRowIterator() as $row) {
                $cells = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : $this->clean($v), $row->toArray());
                if (array_filter($cells, fn ($v) => $v !== '')) {
                    $rows[] = $cells;
                }
            }
            $this->sheets[$this->normalise($sheet->getName())] = $rows;
        }
        $reader->close();
    }

    private function sheet(string $name): array
    {
        if (! array_key_exists($name, $this->sheets)) {
            throw new \RuntimeException("Sheet \"{$name}\" not found. Sheets: " . implode(', ', array_keys($this->sheets)));
        }
        return $this->sheets[$name];
    }

    private function clean(mixed $v): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $v));
    }

    private function normalise(string $name): string
    {
        return strtolower($this->clean($name));
    }
}
