<?php

namespace App\Services;

use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Models\MrTariffHeader;
use App\Models\MrTariffItem;
use App\Support\CedexLocation;
use App\Support\MeasureUnit;
use Illuminate\Support\Facades\DB;

/**
 * Builds the general M&R tariff from a CSV file, by default the yard's own
 * (database/data/mr-tariff/general-tariff.csv; its README explains the
 * columns). Used by mr-tariff:import and by the seeder of a new database.
 *
 * The import always makes a new tariff and switches the old ones off. It
 * deletes nothing, so old estimate lines keep their tariff link. A customer's
 * own tariff is switched off only when it has no items. Everything is checked
 * first: a file with any error is not imported.
 */
class MrTariffImporter
{
    /** Used, and marked as a default, when no labour rate is given. Four of the workbook's five rates are 3.50. */
    public const DEFAULT_LABOUR_RATE = 3.50;

    public const COLUMNS = [
        'tariff_code', 'operation', 'description', 'repair', 'component', 'unit', 'box_type', 'box_size',
        'faces', 'rows', 'status', 'note', 'price_for', 'quantity', 'hours', 'material',
    ];

    public static function defaultPath(): string
    {
        return database_path('data/mr-tariff/general-tariff.csv');
    }

    /** Identifies the content, whatever the line endings. */
    public static function hash(string $path): string
    {
        return sha1(str_replace("\r\n", "\n", (string) file_get_contents($path)));
    }

    /**
     * @return array{items: list<array>, errors: list<string>, warnings: list<string>}
     */
    public function read(string $path): array
    {
        $handle = is_file($path) ? fopen($path, 'r') : false;
        if (! $handle) {
            return ['items' => [], 'errors' => ["Cannot read {$path}."], 'warnings' => []];
        }

        $head = array_map(fn ($c) => strtolower(trim(preg_replace('/^\xEF\xBB\xBF/', '', (string) $c))), fgetcsv($handle, null, ',', '"', '') ?: []);
        if ($missing = array_diff(self::COLUMNS, $head)) {
            fclose($handle);

            return ['items' => [], 'errors' => ['Missing columns: ' . implode(', ', $missing) . '.'], 'warnings' => []];
        }

        $codes = MrCode::whereIn('type', ['component', 'repair'])->where('is_active', true)->get()
            ->groupBy('type')->map(fn ($c) => $c->pluck('id', 'code'));
        $pairs = MrCodeCombination::query()->select('component_code_id', 'repair_code_id')->distinct()->get()
            ->mapWithKeys(fn ($c) => ["{$c->component_code_id}-{$c->repair_code_id}" => true]);

        $items = $errors = $warnings = [];
        $line = 1;
        while (($cells = fgetcsv($handle, null, ',', '"', '')) !== false) {
            $line++;
            $row = array_combine($head, array_map(fn ($c) => trim((string) $c), array_slice(array_pad($cells, count($head), ''), 0, count($head))));
            if (implode('', $row) === '') {
                continue;
            }
            $fail = function (string $message) use (&$errors, $line) {
                $errors[] = "Line {$line}: {$message}";
            };

            if ($row['description'] !== '') {
                $items[] = $this->item($row, $codes, $fail) + ['steps' => []];
                $item = $items[array_key_last($items)];
                if ($item['component_code_id'] && $item['repair_code_id']
                    && ! isset($pairs["{$item['component_code_id']}-{$item['repair_code_id']}"])) {
                    $warnings[] = "{$row['tariff_code']} {$row['description']}: IICL does not list repair {$row['repair']} for {$row['component']}.";
                }
            } elseif (! $items) {
                $fail('the first row has no description.');
                continue;
            }

            $this->step($items[array_key_last($items)], $row, $fail);
        }
        fclose($handle);

        foreach ($items as $item) {
            if ($item['flat_price'] !== null ? $item['steps'] : ! collect($item['steps'])->contains('is_additional', false)) {
                $errors[] = "{$item['tariff_code']} {$item['description']}: " . ($item['steps'] ? 'a flat price cannot have sizes as well.' : 'no price.');
            }
        }
        foreach (collect($items)->pluck('tariff_code')->filter()->duplicates()->unique() as $code) {
            $errors[] = "Tariff code {$code} is used more than once.";
        }
        if (! $items) {
            $errors[] = 'The file has no items.';
        }

        return compact('items', 'errors', 'warnings');
    }

    /** The current general tariff made from this same file, if there is one. */
    public function alreadyImported(string $path): ?MrTariffHeader
    {
        return MrTariffHeader::whereNull('customer_id')->where('is_active', true)
            ->where('import_hash', self::hash($path))->first();
    }

    /** Tariffs the import switches off. */
    public function replaced()
    {
        return MrTariffHeader::where('is_active', true)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhereDoesntHave('items'))
            ->withCount(['items', 'rules'])->with('customer')->get();
    }

    /**
     * @param array{name: string, currency: string, valid_from: string, labour_rate?: ?float, charge_full_block?: bool} $header
     *   Without a labour_rate the default one is used and marked.
     */
    public function import(string $path, array $items, array $header, ?int $userId = null): MrTariffHeader
    {
        return DB::transaction(function () use ($path, $items, $header, $userId) {
            $this->replaced()->each(fn ($old) => $old->update(['is_active' => false, 'updated_by' => $userId ?? $old->updated_by]));

            if (! isset($header['labour_rate'])) {
                $header = ['labour_rate' => self::DEFAULT_LABOUR_RATE, 'labour_rate_is_default' => true] + $header;
            }

            $tariff = MrTariffHeader::create($header + [
                'customer_id' => null, 'is_active' => true, 'charge_full_block' => true,
                'import_hash' => self::hash($path), 'created_by' => $userId, 'updated_by' => $userId,
                'notes' => 'Imported from ' . basename($path) . '.',
            ]);

            foreach ($items as $sort => $item) {
                $steps = $item['steps'];
                unset($item['steps']);
                $created = $tariff->items()->create($item + ['sort_order' => $sort + 1]);
                foreach ($steps as $n => $step) {
                    $created->slabs()->create($step + ['sort_order' => $n + 1]);
                }
            }

            return $tariff;
        });
    }

    private function item(array $row, $codes, \Closure $fail): array
    {
        if (! in_array($row['operation'], MrTariffItem::OPERATION_TYPES, true)) {
            $fail("operation \"{$row['operation']}\" is not known.");
        }
        if (! in_array($row['unit'], MrTariffItem::UNIT_TYPES, true)) {
            $fail("unit \"{$row['unit']}\" is not one of " . implode(', ', MrTariffItem::UNIT_TYPES) . '.');
        }
        if (! in_array($row['status'], ['active', 'default', 'held'], true)) {
            $fail('status must be active, default or held.');
        }
        if (! in_array($row['box_size'], ['', '20', '40', '45'], true)) {
            $fail('box_size must be 20, 40, 45 or blank.');
        }
        foreach (MrTariffItem::codeList($row['faces']) as $face) {
            if (! isset(CedexLocation::FACES[$face])) {
                $fail("\"{$face}\" is not a face.");
            }
        }
        foreach (MrTariffItem::codeList($row['rows']) as $r) {
            if (! isset(CedexLocation::SIDE_ROWS[$r]) && ! isset(CedexLocation::PLAN_ROWS[$r])) {
                $fail("\"{$r}\" is not a row.");
            }
        }

        $id = function (string $type) use ($row, $codes, $fail) {
            if ($row[$type] === '') {
                return null;
            }
            $id = $codes->get($type)?->get(strtoupper($row[$type]));
            if (! $id) {
                $fail("{$type} code \"{$row[$type]}\" is not an active M&R code.");
            }

            return $id;
        };
        $list = fn (string $v) => implode(',', MrTariffItem::codeList($v)) ?: null;

        return [
            'tariff_code'       => $row['tariff_code'] ?: null,
            'operation_type'    => $row['operation'],
            'description'       => $row['description'],
            'component_code_id' => $id('component'),
            'repair_code_id'    => $id('repair'),
            'unit_type'         => $row['unit'],
            'box_types'         => $list($row['box_type']),
            'box_size'          => $row['box_size'] ?: null,
            'location_faces'    => $list($row['faces']),
            'location_rows'     => $list($row['rows']),
            'flat_price'        => null,
            'planned_hours'     => null,
            'is_default_price'  => $row['status'] === 'default',
            'is_active'         => $row['status'] !== 'held',
            'notes'             => $row['note'] ?: null,
        ];
    }

    private function step(array &$item, array $row, \Closure $fail): void
    {
        $extra = $row['price_for'] === 'each additional';
        if (! in_array($row['price_for'], ['size', 'each additional', 'flat'], true)) {
            $fail('price_for must be "size", "each additional" or "flat".');
        }
        foreach (['quantity', 'hours', 'material'] as $field) {
            if (! is_numeric($row[$field]) || (float) $row[$field] < 0) {
                $fail("{$field} \"{$row[$field]}\" is not a number.");

                return;
            }
        }
        $qty = (float) $row['quantity'];
        if ($qty <= 0) {
            $fail('the quantity must be more than zero.');
        }
        if ($row['price_for'] === 'flat') {
            if ($item['flat_price'] !== null) {
                $fail('a second flat price.');
            }
            $item['flat_price']    = (float) $row['material'];
            $item['planned_hours'] = (float) $row['hours'];

            return;
        }
        foreach ($item['steps'] as $step) {
            if ($step['is_additional'] && $extra) {
                $fail('a second "each additional".');
            }
            if (! $step['is_additional'] && ! $extra && abs($step['qty_from'] - $qty) < 0.0005) {
                $fail("the size {$row['quantity']} is listed twice.");
            }
        }

        $item['steps'][] = [
            'slab_label'    => $extra ? 'Each additional ' . MeasureUnit::format($qty, $item['unit_type']) : MeasureUnit::format($qty, $item['unit_type']),
            'qty_from'      => $qty,
            'is_additional' => $extra,
            'labor_hours'   => (float) $row['hours'],
            'material_cost' => (float) $row['material'],
        ];
    }
}
