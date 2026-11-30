<?php

namespace App\Http\Controllers;

use App\Models\Container;
use App\Models\MrCode;
use App\Services\MrCodes\MrCodeCatalog;
use Illuminate\Http\Request;

/**
 * JSON for the M&R code pickers on the survey damage rows (MrCodeCatalog,
 * docs/mr-cedex-plan.md Phase 4). Each call names the box (container_id):
 * its equipment type decides the IICL family the codes come from.
 */
class MrCodePickerController extends Controller
{
    public function __construct(private MrCodeCatalog $catalog)
    {
    }

    /** Select2 search: ?type=component|damage|repair|responsibility&q=&container_id=&component_id=&damage_id= */
    public function search(Request $request)
    {
        $this->authorizePicker($request);
        $type = $request->string('type')->toString();
        abort_unless(in_array($type, [MrCode::TYPE_COMPONENT, MrCode::TYPE_DAMAGE, MrCode::TYPE_REPAIR, MrCode::TYPE_RESPONSIBILITY, MrCode::TYPE_MATERIAL], true), 422);

        $families = $this->families($request);
        $found = $this->catalog->search($type, $families, $request->input('q'),
            $request->integer('component_id') ?: null, $request->integer('damage_id') ?: null);

        return response()->json($found + ['family' => $this->catalog->familyLabel($families)]);
    }

    /** The box's codes and IICL combinations in one go (the screen searches locally). */
    public function catalog(Request $request)
    {
        $this->authorizePicker($request);

        return response()->json($this->catalog->catalog($this->families($request)))
            ->header('Cache-Control', 'private, max-age=600');
    }

    /**
     * Every active assessment rule, compact, for Pull From Rules to filter in
     * the browser (no request per keystroke): rows [id, name, location id,
     * component id, damage id, repair id, severity, description, fits], the
     * codes they use (in the box's family wording) and the location faces.
     * "fits": the rule is an IICL combination for the box's families (null
     * without a box).
     */
    public function rules(Request $request)
    {
        $this->authorizePicker($request);
        $families = $this->families($request);

        $rules = \App\Models\DamageAssessmentRule::active()->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'location_code_id', 'component_code_id', 'damage_code_id', 'repair_code_id', 'default_severity', 'description']);

        $fits = $families
            ? \App\Models\MrCodeCombination::whereIn('family', $families)->distinct()
                ->get(['component_code_id', 'damage_code_id', 'repair_code_id'])
                ->mapWithKeys(fn ($c) => [$c->component_code_id . '-' . $c->damage_code_id . '-' . $c->repair_code_id => true])
            : null;

        $ids   = $rules->flatMap(fn ($r) => [$r->component_code_id, $r->damage_code_id, $r->repair_code_id])->unique()->values()->all();
        $codes = MrCode::whereIn('id', $ids)->get(['id', 'type', 'code', 'name'])->keyBy('id');
        $names = $this->catalog->rows($ids, $families)->map(fn ($row) => $row['name']);

        return response()->json([
            'family'    => $families ? $this->catalog->familyLabel($families) : null,
            'rules'     => $rules->map(fn ($r) => [
                $r->id, $r->name, $r->location_code_id, $r->component_code_id, $r->damage_code_id, $r->repair_code_id,
                $r->default_severity, $r->description,
                $fits === null ? null : isset($fits[$r->component_code_id . '-' . $r->damage_code_id . '-' . $r->repair_code_id]),
            ])->all(),
            'codes'     => $codes->map(fn ($c) => [$c->type, $c->code, $names[$c->id] ?? $c->name])->all(),
            'locations' => MrCode::ofType('location')->get(['id', 'code', 'name'])->mapWithKeys(fn ($l) => [$l->id => [$l->code, $l->name]])->all(),
        ])->header('Cache-Control', 'private, max-age=600');
    }

    /** Is the row's component / damage / repair outside IICL's combinations? */
    public function check(Request $request)
    {
        $this->authorizePicker($request);
        $families = $this->families($request);
        $outside = $this->catalog->outside($families, $request->integer('component_id') ?: null,
            $request->integer('damage_id') ?: null, $request->integer('repair_id') ?: null);

        return response()->json([
            'outside' => $outside,
            'message' => $outside ? 'Not an IICL combination for ' . $this->catalog->familyLabel($families) . '. Check the codes; it can still be saved.' : null,
        ]);
    }

    /** Quick entry: ?line=RB23 PAA DT GS 2 lft */
    public function quick(Request $request)
    {
        $this->authorizePicker($request);
        $families = $this->families($request);
        $box = $request->integer('container_id') ? Container::find($request->integer('container_id')) : null;
        $row = $this->catalog->parse((string) $request->input('line'), $families, $box?->size);

        if ($row['component'] && $row['damage'] && $row['repair']) {
            $row['outside'] = $this->catalog->outside($families, $row['component']['id'], $row['damage']['id'], $row['repair']['id']);
        }

        return response()->json($row);
    }

    /** @return list<string> */
    private function families(Request $request): array
    {
        $box = $request->integer('container_id') ? Container::with('equipmentType')->find($request->integer('container_id')) : null;

        return $this->catalog->families($box);
    }

    private function authorizePicker(Request $request): void
    {
        $u = $request->user();
        abort_unless($u && collect(['surveys.create', 'surveys.edit', 'estimates.create', 'estimates.edit'])
            ->contains(fn ($permission) => $u->can($permission)), 403);
    }
}
