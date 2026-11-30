<?php

namespace App\Services\MrCodes;

use App\Models\Container;
use App\Models\MrCode;
use App\Models\MrCodeCombination;
use App\Models\MrCodeFamily;
use App\Support\CedexLocation;
use App\Support\MeasureUnit;
use Illuminate\Support\Collection;

/**
 * The M&R code pickers (docs/mr-cedex-plan.md, Phase 4).
 *
 * - families(): which IICL equipment families a box's codes come from,
 *   decided from its equipment type (decision 10; the Equipment Types master
 *   is not changed): reefer RF / RH -> reefer box + machinery; open top ->
 *   dry van + OT (IICL's open-top list holds only the open-top parts: roof
 *   bows, tarpaulin, header; walls, floor and doors follow the dry van);
 *   general purpose / high cube -> DV. Flat racks and tanks have no IICL
 *   family: every code is offered.
 * - search(): codes by CEDEX code or name, in the family's own wording,
 *   narrowed by the component (damage) or component and damage (repair) to
 *   IICL's allowed combinations; the rest stay pickable, marked.
 * - outside(): whether a component / damage / repair is outside IICL's
 *   combinations for those families. Warn, never refuse (decision 3).
 * - parse(): one-line quick entry, "RB23 PAA DT GS 2 lft".
 */
class MrCodeCatalog
{
    private const CODED = [MrCode::TYPE_COMPONENT, MrCode::TYPE_DAMAGE, MrCode::TYPE_REPAIR];

    /** @return list<string> IICL families, [] = no family filter */
    public function families(?Container $container): array
    {
        $type = strtoupper((string) ($container?->equipmentType?->type_code ?: $container?->type_code));

        return match ($type) {
            'RF', 'RH'       => ['RB', 'RM'],
            'OT'             => ['DV', 'OT'],
            'GP', 'HC', 'DV' => ['DV'],
            default          => [],
        };
    }

    /** A plain label: "Dry van", "Reefer box + Reefer machinery", "all equipment". */
    public function familyLabel(array $families): string
    {
        return $families
            ? implode(' + ', array_map(fn ($f) => MrCodeFamily::FAMILIES[$f] ?? $f, $families))
            : 'all equipment';
    }

    /**
     * @return array{results: list<array>, narrowed: bool}
     *   Select2 results: each {id, text, code, name, group?, allowed}, or
     *   groups {text, children} when narrowing splits allowed from the rest.
     */
    public function search(string $type, array $families, ?string $q = null, ?int $componentId = null, ?int $damageId = null, int $limit = 60): array
    {
        $q = trim((string) $q);
        $coded = in_array($type, self::CODED, true);

        $query = MrCode::ofType($type)->active()
            ->with(['families' => fn ($f) => $families ? $f->whereIn('family', $families) : $f]);
        if ($coded && $families) {
            $query->whereHas('families', fn ($f) => $f->whereIn('family', $families));
        }
        if ($q !== '') {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $q) . '%';
            $query->where(fn ($w) => $w->where('code', 'like', $q . '%')
                ->orWhere('name', 'like', $like)
                ->orWhereHas('families', fn ($f) => $f->where('name', 'like', $like)
                    ->when($families, fn ($ff) => $ff->whereIn('family', $families))));
        }
        $codes = $query->orderByRaw('CASE WHEN code = ? THEN 0 WHEN code LIKE ? THEN 1 ELSE 2 END', [strtoupper($q), strtoupper($q) . '%'])
            ->orderBy('sort_order')->orderBy('code')->limit($limit)->get();

        $rows = $codes->map(fn (MrCode $c) => $this->row($c, $families));

        // Narrowing: damages allowed for the component; repairs for component (+ damage).
        $allowed = null;
        if ($coded && $componentId && $type !== MrCode::TYPE_COMPONENT) {
            $allowed = $this->allowedIds($type, $families, $componentId, $type === MrCode::TYPE_REPAIR ? $damageId : null);
        }
        if ($allowed === null || $allowed->isEmpty()) {
            return ['results' => $rows->values()->all(), 'narrowed' => false];
        }

        [$in, $out] = $rows->partition(fn ($r) => $allowed->contains($r['id']));
        $results = [];
        if ($in->isNotEmpty()) {
            $results[] = ['text' => 'Allowed by IICL', 'children' => $in->values()->all()];
        }
        if ($out->isNotEmpty()) {
            $results[] = ['text' => 'Other codes (not an IICL combination)', 'children' => $out->map(fn ($r) => ['allowed' => false] + $r)->values()->all()];
        }

        return ['results' => $results, 'narrowed' => true];
    }

    /**
     * Everything the pickers need for one box, loaded once by the screen:
     * the family's component, damage and repair codes (as search() rows, in
     * the family's wording) and IICL's combinations as [component, damage,
     * repair] id triples. The screen then searches, narrows and checks
     * without a request per keystroke.
     *
     * @return array{family: string, component: list<array>, damage: list<array>, repair: list<array>, combos: list<array{int,int,int}>}
     */
    public function catalog(array $families): array
    {
        $out = ['family' => $this->familyLabel($families)];
        foreach (self::CODED as $type) {
            $out[$type] = MrCode::ofType($type)->active()
                ->with(['families' => fn ($f) => $families ? $f->whereIn('family', $families) : $f])
                ->when($families, fn ($q) => $q->whereHas('families', fn ($f) => $f->whereIn('family', $families)))
                ->orderBy('sort_order')->orderBy('code')->get()
                ->map(fn (MrCode $c) => $this->row($c, $families))->values()->all();
        }
        $out['combos'] = MrCodeCombination::query()
            ->when($families, fn ($q) => $q->whereIn('family', $families))
            ->distinct()->get(['component_code_id', 'damage_code_id', 'repair_code_id'])
            ->map(fn ($c) => [(int) $c->component_code_id, (int) $c->damage_code_id, (int) $c->repair_code_id])
            ->all();

        return $out;
    }

    /** The codes behind ids, as picker rows (to show what a saved row holds). */
    public function rows(array $ids, array $families): Collection
    {
        return MrCode::with(['families' => fn ($f) => $families ? $f->whereIn('family', $families) : $f])
            ->whereIn('id', array_filter($ids))->get()
            ->mapWithKeys(fn (MrCode $c) => [$c->id => $this->row($c, $families)]);
    }

    /**
     * Is this component / damage / repair outside IICL's combinations for the
     * families? Null when the row is incomplete or IICL lists nothing for the
     * component (nothing to compare with).
     */
    public function outside(array $families, ?int $componentId, ?int $damageId, ?int $repairId): ?bool
    {
        if (! $componentId || ! $damageId || ! $repairId) {
            return null;
        }
        $base = MrCodeCombination::where('component_code_id', $componentId)
            ->when($families, fn ($q) => $q->whereIn('family', $families));
        if (! (clone $base)->exists()) {
            return null;
        }

        return ! $base->where('damage_code_id', $damageId)->where('repair_code_id', $repairId)->exists();
    }

    /**
     * "RB23 PAA DT GS 2 lft" -> location, component, damage, repair, quantity,
     * unit. The location is optional (four characters, or the face alone);
     * the three codes come in that order.
     *
     * @return array{location_cedex: ?string, component: ?array, damage: ?array, repair: ?array, repeats: ?int, size: ?float, measure_unit: ?string, errors: list<string>}
     */
    public function parse(string $line, array $families, ?string $size = null): array
    {
        $tokens = preg_split('/[\s,\/]+/', strtoupper(trim($line)), -1, PREG_SPLIT_NO_EMPTY);
        $out = ['location_cedex' => null, 'component' => null, 'damage' => null, 'repair' => null,
                'repeats' => null, 'size' => null, 'measure_unit' => null, 'errors' => []];

        // The location: four characters (RB23) or the face alone (R).
        if ($tokens && in_array(strlen($tokens[0]), [1, 4], true) && CedexLocation::face($tokens[0])) {
            $loc = array_shift($tokens);
            if ($e = CedexLocation::error($loc, $size)) {
                $out['errors'][] = "{$loc}: {$e}";
            } else {
                $out['location_cedex'] = $loc;
            }
        }

        foreach ([MrCode::TYPE_COMPONENT, MrCode::TYPE_DAMAGE, MrCode::TYPE_REPAIR] as $type) {
            $tok = array_shift($tokens);
            if ($tok === null) {
                break;
            }
            $code = MrCode::ofType($type)->active()->where('code', $tok)
                ->with(['families' => fn ($f) => $families ? $f->whereIn('family', $families) : $f])->first();
            if (! $code) {
                $out['errors'][] = "{$tok} is not an active {$type} code.";
                continue;
            }
            $out[$type] = $this->row($code, $families);
            if ($families && $code->families->isEmpty()) {
                $out['errors'][] = "{$tok} is not a {$type} code for " . $this->familyLabel($families) . '.';
            }
        }

        // "2" or "2 pcs": two pieces. "3 lft": one of 3 ft. "2x3 lft": two of 3 ft each.
        $rest = implode(' ', $tokens);
        if (preg_match('/^(?:(\d+)\s*[X*]\s*)?(\d+(?:\.\d+)?)\s*([A-Z]*)$/', $rest, $m)) {
            $unit = ['' => 'nos', 'NOS' => 'nos', 'PCS' => 'nos', 'PC' => 'nos', 'LFT' => 'lft', 'FT' => 'lft',
                     'IN' => 'inches', 'INCH' => 'inches', 'INCHES' => 'inches', 'SQFT' => 'sqft', 'SFT' => 'sqft'][$m[3]] ?? false;
            if ($unit === false) {
                $out['errors'][] = "{$m[3]} is not a measure (nos, lft, in, sqft).";
            } elseif ($unit === MeasureUnit::PIECES && $m[1] !== '') {
                $out['errors'][] = "\"{$rest}\" needs the unit of the size, e.g. 2x3 lft.";
            } else {
                $row = ['measure_unit' => $unit] + ($unit === MeasureUnit::PIECES
                    ? ['repeats' => $m[2]]
                    : ['repeats' => $m[1] ?: 1, 'size' => $m[2]]);
                array_push($out['errors'], ...array_values(\App\Support\DamageSize::errors($row, false)));
                $out['measure_unit'] = $unit;
                $out['repeats']      = (int) $row['repeats'];
                $out['size']         = isset($row['size']) ? (float) $row['size'] : null;
            }
        } elseif ($rest !== '') {
            $out['errors'][] = "\"{$rest}\" was not understood; expected a number, or a size and unit, e.g. 3 lft or 2x3 lft.";
        }

        return $out;
    }

    /** @return Collection<int, int> */
    private function allowedIds(string $type, array $families, int $componentId, ?int $damageId): Collection
    {
        $col = $type === MrCode::TYPE_DAMAGE ? 'damage_code_id' : 'repair_code_id';

        return MrCodeCombination::where('component_code_id', $componentId)
            ->when($families, fn ($q) => $q->whereIn('family', $families))
            ->when($damageId, fn ($q) => $q->where('damage_code_id', $damageId))
            ->distinct()->pluck($col);
    }

    private function row(MrCode $c, array $families): array
    {
        // The family's own wording ("Subfloor" on a reefer, "Panel Assembly" on a dry box).
        $fam  = $c->families->sortBy(fn ($f) => array_search($f->family, $families ?: array_keys(MrCodeFamily::FAMILIES)))->first();
        $name = $fam?->name ?: $c->name;
        $row  = ['id' => $c->id, 'text' => $c->code . ' ' . $name, 'code' => $c->code, 'name' => $name, 'allowed' => true];
        if (in_array('RM', $families, true) && $c->type === MrCode::TYPE_COMPONENT && $fam) {
            $row['group'] = $fam->family === 'RM' ? 'Machinery' : 'Box';
        }

        return $row;
    }
}
