<?php

namespace App\Services\MrCodes;

use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Models\MrCodeFamily;

/**
 * Loads the IICL Equipment Code Standards (database/data/iicl/*.json, made by
 * `mr-codes:iicl-extract`) into the M&R code masters. Used by the import
 * command, the switch-over command and MrCodeSeeder. See docs/mr-cedex-plan.md.
 *
 * - A new code is created flagged IICL; active or not as the caller says
 *   (inactive while the yard's old codes are still in use, Phase 1).
 * - An IICL code already imported is updated (name, wording, revision).
 * - **A yard code with the same type and code is left alone** and reported.
 * - Equipment families and combinations are replaced for the families each
 *   file covers (dry: DV, OT, PW; reefer: RB, RM). A code IICL no longer lists
 *   for a family loses that family, and is reported; rows are never deleted,
 *   because old records may point at them.
 *
 * Writes as it goes: callers wrap it in a transaction (and roll back for a
 * report).
 */
class IiclCodeImporter
{
    public const FILES = ['dry' => ['DV', 'OT', 'PW'], 'reefer' => ['RB', 'RM']];

    /** Component, damage and repair: the types IICL defines. */
    public const TYPES = ['component', 'damage', 'repair'];

    private array $files = [];

    public function __construct(private ?string $path = null)
    {
        $this->path ??= database_path('data/iicl');
    }

    /** @return array<string, array> kind => decoded file */
    public function files(): array
    {
        if ($this->files) {
            return $this->files;
        }
        foreach (array_keys(self::FILES) as $kind) {
            $file = "{$this->path}/{$kind}.json";
            if (! is_file($file)) {
                throw new \RuntimeException("Missing {$file}. Run mr-codes:iicl-extract first.");
            }
            $this->files[$kind] = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
        }
        return $this->files;
    }

    /** True while any of the yard's own component / damage / repair codes remain. */
    public static function legacyCodesRemain(): bool
    {
        return MrCode::whereIn('type', self::TYPES)->where('is_iicl', false)->exists();
    }

    /**
     * Import codes, families and combinations.
     *
     * @return array{created: array, updated: array, unchanged: int, collisions: array, family_dropped: array, combinations: array}
     */
    public function import(bool $activateNew): array
    {
        $report = $this->importCodes($this->merge($this->files()), $activateNew);
        $report['combinations'] = $this->importCombinations($this->files());

        return $report;
    }

    /**
     * One entry per type/code across both files: the dry-van wording wins for
     * the code's own name, each family keeps its own.
     */
    private function merge(array $files): array
    {
        $codes = [];
        foreach ($files as $data) {
            foreach ($data['codes'] as $type => $entries) {
                foreach ($entries as $e) {
                    $key = "{$type}|{$e['code']}";
                    if (! isset($codes[$key])) {
                        $codes[$key] = ['type' => $type, 'code' => $e['code'], 'name' => $e['name'],
                            'description' => $e['description'], 'sort' => count($codes) + 1,
                            'revision' => $data['revision'], 'families' => []];
                    } elseif (! $codes[$key]['description'] && $e['description']) {
                        $codes[$key]['description'] = $e['description'];
                    }
                    $codes[$key]['revision'] = max($codes[$key]['revision'], $data['revision']);
                    foreach ($e['families'] as $family => $wording) {
                        $codes[$key]['families'][$family] = $wording + ['revision' => $data['revision']];
                    }
                }
            }
        }
        return $codes;
    }

    private function importCodes(array $codes, bool $activateNew): array
    {
        $r = ['created' => [], 'updated' => [], 'unchanged' => 0, 'collisions' => [], 'family_dropped' => []];
        $managed = array_merge(...array_values(self::FILES));

        foreach ($codes as $c) {
            $row = MrCode::where('type', $c['type'])->where('code', $c['code'])->first();

            if ($row && ! $row->is_iicl) {
                $r['collisions'][] = "{$c['type']} {$c['code']}: yours \"{$row->name}\", IICL \"{$c['name']}\"";
                continue;
            }

            $attrs = ['name' => $c['name'], 'description' => $c['description'], 'iicl_revision' => $c['revision']];

            if (! $row) {
                $r['created'][$c['type']] = ($r['created'][$c['type']] ?? 0) + 1;
                $row = MrCode::create($attrs + ['type' => $c['type'], 'code' => $c['code'], 'is_iicl' => true,
                    'is_active' => $activateNew, 'sort_order' => $c['sort']]);
            } else {
                $row->fill($attrs);
                if ($row->isDirty()) {
                    $r['updated'][] = "{$c['type']} {$c['code']}";
                    $row->save();
                } else {
                    $r['unchanged']++;
                }
            }

            foreach ($c['families'] as $family => $w) {
                MrCodeFamily::updateOrCreate(
                    ['mr_code_id' => $row->id, 'family' => $family],
                    ['name' => $w['name'], 'description' => $w['description'], 'iicl_revision' => $w['revision']],
                );
            }
            $gone = MrCodeFamily::where('mr_code_id', $row->id)->whereIn('family', $managed)
                ->whereNotIn('family', array_keys($c['families']))->pluck('family');
            if ($gone->isNotEmpty()) {
                $r['family_dropped'][] = "{$c['type']} {$c['code']}: no longer listed for " . $gone->implode(', ');
                MrCodeFamily::where('mr_code_id', $row->id)->whereIn('family', $gone)->delete();
            }
        }

        // An IICL code that has vanished from every file keeps its row (old
        // records may point at it) but loses its families; reported.
        $listed = array_map(fn ($c) => "{$c['type']}|{$c['code']}", $codes);
        foreach (MrCode::where('is_iicl', true)->get(['id', 'type', 'code']) as $row) {
            if (! in_array("{$row->type}|{$row->code}", $listed, true) && $row->families()->exists()) {
                $r['family_dropped'][] = "{$row->type} {$row->code}: no longer in any IICL file";
                $row->families()->delete();
            }
        }

        return $r;
    }

    private function importCombinations(array $files): array
    {
        $ids = [];
        foreach (MrCode::where('is_iicl', true)->whereIn('type', self::TYPES)->get(['id', 'type', 'code']) as $c) {
            $ids[$c->type][$c->code] = $c->id;
        }

        $out = [];
        foreach ($files as $data) {
            foreach ($data['combinations'] as $family => $rows) {
                $insert = [];
                $skipped = 0;
                foreach ($rows as [$comp, $dmg, $reps]) {
                    foreach ($reps as $rep) {
                        $c = $ids['component'][$comp] ?? null;
                        $d = $ids['damage'][$dmg] ?? null;
                        $p = $ids['repair'][$rep] ?? null;
                        if (! $c || ! $d || ! $p) { $skipped++; continue; }
                        $insert[] = ['family' => $family, 'component_code_id' => $c, 'damage_code_id' => $d,
                            'repair_code_id' => $p, 'created_at' => now(), 'updated_at' => now()];
                    }
                }
                $before = MrCodeCombination::where('family', $family)->count();
                MrCodeCombination::where('family', $family)->delete();
                foreach (array_chunk($insert, 500) as $chunk) {
                    MrCodeCombination::insert($chunk);
                }
                $out[$family] = ['before' => $before, 'after' => count($insert), 'skipped' => $skipped];
            }
        }

        return $out;
    }
}
