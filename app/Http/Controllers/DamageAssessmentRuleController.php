<?php

namespace App\Http\Controllers;

use App\Models\DamageAssessmentRule;
use App\Models\MrCode;
use App\Http\Requests\StoreDamageAssessmentRuleRequest;
use App\Http\Requests\UpdateDamageAssessmentRuleRequest;
use Illuminate\Http\Request;

class DamageAssessmentRuleController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:masters.damage-rules.view')->only(['index', 'show', 'search']);
        $this->middleware('can:masters.damage-rules.create')->only(['create', 'store']);
        $this->middleware('can:masters.damage-rules.edit')->only(['edit', 'update', 'toggleActive']);
        $this->middleware('can:masters.damage-rules.delete')->only(['destroy']);
    }

    private function codes(): array
    {
        return [
            'locations'  => MrCode::ofType('location')->active()->orderBy('sort_order')->get(),
            'components' => MrCode::ofType('component')->active()->orderBy('sort_order')->get(),
            'damages'    => MrCode::ofType('damage')->active()->orderBy('sort_order')->get(),
            'repairs'    => MrCode::ofType('repair')->active()->orderBy('sort_order')->get(),
        ];
    }

    public function index(Request $request)
    {
        $query = DamageAssessmentRule::with('locationCode', 'componentCode', 'damageCode', 'repairCode');

        if ($request->filled('search')) {
            $query->where('name', 'like', '%' . $request->search . '%');
        }
        if ($request->filled('location_code_id')) {
            $query->where('location_code_id', $request->location_code_id);
        }
        if ($request->filled('component_code_id')) {
            $query->where('component_code_id', $request->component_code_id);
        }
        if ($request->filled('damage_code_id')) {
            $query->where('damage_code_id', $request->damage_code_id);
        }
        if ($request->filled('active')) {
            $query->where('is_active', $request->active === '1');
        }

        $rules = $query->orderBy('sort_order')->orderBy('name')->paginate(30)->withQueryString();

        return view('damage-assessment-rules.index', array_merge($this->codes(), [
            'rules' => $rules,
        ]));
    }

    public function create()
    {
        return view('damage-assessment-rules.create', $this->codes());
    }

    public function store(StoreDamageAssessmentRuleRequest $request)
    {
        $data = $request->validated();
        $data['is_active']  = $request->boolean('is_active', true);
        $data['sort_order'] = $data['sort_order'] ?? 0;
        $data['created_by'] = auth()->id();

        DamageAssessmentRule::create($data);

        return redirect()->route('masters.damage-assessment-rules.index')
                         ->with('success', 'Assessment rule created successfully.');
    }

    public function edit(DamageAssessmentRule $damageAssessmentRule)
    {
        return view('damage-assessment-rules.edit', array_merge($this->codes(), [
            'rule' => $damageAssessmentRule,
        ]));
    }

    public function update(UpdateDamageAssessmentRuleRequest $request, DamageAssessmentRule $damageAssessmentRule)
    {
        $data = $request->validated();
        $data['is_active']  = $request->boolean('is_active', true);
        $data['sort_order'] = $data['sort_order'] ?? 0;

        $damageAssessmentRule->update($data);

        return redirect()->route('masters.damage-assessment-rules.index')
                         ->with('success', 'Assessment rule updated.');
    }

    public function destroy(DamageAssessmentRule $damageAssessmentRule)
    {
        $damageAssessmentRule->delete();

        return redirect()->route('masters.damage-assessment-rules.index')
                         ->with('success', 'Rule deleted.');
    }

    public function toggleActive(DamageAssessmentRule $damageAssessmentRule)
    {
        $damageAssessmentRule->update(['is_active' => !$damageAssessmentRule->is_active]);
        $state = $damageAssessmentRule->fresh()->is_active ? 'activated' : 'deactivated';

        return back()->with('success', "Rule {$state}.");
    }

    /**
     * Rules for the survey's Pull From Rules (JSON).
     *
     * With the surveyed box (container_id), only rules whose component /
     * damage / repair IICL lists for the box's equipment family are returned
     * ("fits"); show_all=1 adds the rest, marked. Names come in the family's
     * wording. Each search word must match the rule name or one of its codes
     * or code names, so "PAA DT" finds a dented panel.
     */
    public function search(Request $request)
    {
        $catalog  = app(\App\Services\MrCodes\MrCodeCatalog::class);
        $box      = $request->integer('container_id') ? \App\Models\Container::with('equipmentType')->find($request->integer('container_id')) : null;
        $families = $catalog->families($box);

        $query = DamageAssessmentRule::active()
            ->with('locationCode', 'componentCode', 'damageCode', 'repairCode');

        foreach (preg_split('/\s+/', trim((string) $request->q), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $word) . '%';
            $code = fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term)
                ->orWhereHas('families', fn ($f) => $f->where('name', 'like', $term));
            $query->where(function ($w) use ($term, $code) {
                $w->where('name', 'like', $term)
                    ->orWhereHas('damageCode', $code)
                    ->orWhereHas('componentCode', $code)
                    ->orWhereHas('repairCode', $code)
                    ->orWhereHas('locationCode', fn ($q) => $q->where('name', 'like', $term)->orWhere('code', 'like', $term));
            });
        }
        // CEDEX pattern, by position: [face or location] component damage repair;
        // "*" or "-" for any. "FLB BN RP", "* BN RP", "B FLB BN", "BXXX FLB".
        // A rule without a location applies anywhere, so it matches any face.
        $cedexError = null;
        if ($request->filled('cedex')) {
            $tokens = preg_split('/[\s,\/]+/', strtoupper(trim((string) $request->cedex)), -1, PREG_SPLIT_NO_EMPTY);
            if ($tokens && in_array(strlen($tokens[0]), [1, 4], true) && \App\Support\CedexLocation::face($tokens[0])) {
                $faceId = MrCode::ofType('location')->where('code', \App\Support\CedexLocation::face(array_shift($tokens)))->value('id');
                $query->where(fn ($w) => $w->where('location_code_id', $faceId)->orWhereNull('location_code_id'));
            }
            foreach (['component', 'damage', 'repair'] as $type) {
                $tok = array_shift($tokens);
                if ($tok === null) {
                    break;
                }
                if ($tok === '*' || $tok === '-') {
                    continue;
                }
                $id = MrCode::ofType($type)->where('code', $tok)->value('id');
                if (! $id) {
                    $cedexError = "{$tok} is not a {$type} code.";
                    $query->whereRaw('1 = 0');
                    break;
                }
                $query->where($type . '_code_id', $id);
            }
            if (! $cedexError && $tokens) {
                $cedexError = 'Only location, component, damage and repair are read: "' . implode(' ', $tokens) . '" was ignored.';
            }
        }
        if ($request->filled('location_code_id')) {
            $query->where('location_code_id', $request->location_code_id);
        }
        if ($request->filled('component_code_id')) {
            $query->where('component_code_id', $request->component_code_id);
        }
        if ($request->filled('damage_code_id')) {
            $query->where('damage_code_id', $request->damage_code_id);
        }

        // Rules that are an IICL combination for this box's equipment.
        $fits = fn ($q) => $q->whereExists(fn ($e) => $e->selectRaw('1')->from('mr_code_combinations as cc')
            ->whereColumn('cc.component_code_id', 'damage_assessment_rules.component_code_id')
            ->whereColumn('cc.damage_code_id', 'damage_assessment_rules.damage_code_id')
            ->whereColumn('cc.repair_code_id', 'damage_assessment_rules.repair_code_id')
            ->whereIn('cc.family', $families));

        $hidden  = 0;
        $fitting = collect();
        if ($families) {
            $fitting = (clone $query)->where($fits)->pluck('id')->flip();
            if (! $request->boolean('show_all')) {
                $hidden = (clone $query)->count() - $fitting->count();
                $query->where($fits);
            }
        }
        $total = (clone $query)->count();

        $rules = $query->orderBy('sort_order')->orderBy('name')->limit(200)->get();
        $names = $catalog->rows($rules->flatMap(fn ($r) => [$r->component_code_id, $r->damage_code_id, $r->repair_code_id])->unique()->all(), $families)
            ->map(fn ($row) => $row['name']);

        return response()->json([
            'family' => $families ? $catalog->familyLabel($families) : null,
            'total'  => $total,
            'shown'  => $rules->count(),
            'hidden' => $hidden,
            'cedex_error' => $cedexError,
            'rules'  => $rules->map(fn ($r) => [
                'id'               => $r->id,
                'name'             => $r->name,
                'location_code_id' => $r->location_code_id,
                'location_code'    => $r->locationCode?->code,
                'location_name'    => $r->locationCode?->name,
                'component_code_id'=> $r->component_code_id,
                'component_code'   => $r->componentCode?->code,
                'component_name'   => $names[$r->component_code_id] ?? $r->componentCode?->name,
                'damage_code_id'   => $r->damage_code_id,
                'damage_code'      => $r->damageCode?->code,
                'damage_name'      => $names[$r->damage_code_id] ?? $r->damageCode?->name,
                'repair_code_id'   => $r->repair_code_id,
                'repair_code'      => $r->repairCode?->code,
                'repair_name'      => $names[$r->repair_code_id] ?? $r->repairCode?->name,
                'default_severity' => $r->default_severity,
                'description'      => $r->description,
                'fits'             => $families ? isset($fitting[$r->id]) : null,
            ]),
        ]);
    }
}
