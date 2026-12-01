<?php

namespace App\Http\Controllers;

use App\Facades\Documents;
use App\Http\Requests\StoreSurveyRequest;
use App\Http\Requests\UpdateSurveyRequest;
use App\Models\ChecklistMasterItem;
use App\Models\Container;
use App\Models\Customer;
use App\Models\EquipmentType;
use App\Models\GateMovement;
use App\Models\Survey;
use App\Models\SurveyChecklist;
use App\Models\SurveyPhoto;
use App\Models\MrCode;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

class SurveyController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:surveys.view')->only(['index', 'show', 'pdf']);
        $this->middleware('can:surveys.create')->only(['create', 'store']);
        $this->middleware('can:surveys.edit')->only(['edit', 'update']);
        $this->middleware('can:surveys.delete')->only(['destroy', 'destroyPhoto']);
    }

    public function index(Request $request)
    {
        $surveys = Survey::with(['container', 'customer', 'inspector', 'estimates', 'yardJob.jobType'])
            ->when($request->search, fn ($q, $s) =>
                $q->where(fn ($sub) =>
                    $sub->where('survey_no', 'like', "%{$s}%")
                        ->orWhere('container_no', 'like', "%{$s}%")
                        ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%"))
                )
            )
            ->when($request->status,       fn ($q, $v) => $q->where('status', $v))
            ->when($request->priority,     fn ($q, $v) => $q->where('priority', $v))
            ->when($request->customer_id,  fn ($q, $v) => $q->where('customer_id', $v))
            ->when($request->inspector_id, fn ($q, $v) => $q->where('inspector_id', $v))
            ->when($request->survey_type, fn ($q, $v) => $q->where('survey_type', $v))
            ->when($request->date_from,    fn ($q, $v) => $q->whereDate('inspection_date', '>=', $v))
            ->when($request->date_to,      fn ($q, $v) => $q->whereDate('inspection_date', '<=', $v))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $customers = Customer::selectable()->where('status', 'active')->orderBy('name')->get();

        return view('surveys.index', compact('surveys', 'customers'));
    }

    public function create(Request $request)
    {
        $customers      = Customer::selectable()->where('status', 'active')->orderBy('name')->get();
        $inspectors     = User::where('role', 'inspector')->where('status', 'active')->get();
        $checklistItems = ChecklistMasterItem::active()->get();
        $equipmentTypes = EquipmentType::active()->get();

        // Each in-yard box's current gate-in, plus earlier gate-ins of the same
        // visit not yet surveyed, with the movement's job (the stay's, or a
        // rental's on a hire return) and the party at the gate
        // (SurveyVisitService::options()).
        $movements = app(\App\Services\SurveyVisitService::class)->options();

        // Pre-select from the yard / container screens.
        $selectedMovementId = old('gate_movement_id')
            ?? ($request->container_id
                ? $movements->first(fn ($m) => $m->container_id === (int) $request->container_id && ! $m->option_earlier)?->id
                : null);

        $mrLocationCodes       = MrCode::ofType('location')->active()->orderBy('sort_order')->get();
        $mrComponentCodes      = MrCode::ofType('component')->active()->orderBy('sort_order')->get();
        $mrDamageCodes         = MrCode::ofType('damage')->active()->orderBy('sort_order')->get();
        $mrRepairCodes         = MrCode::ofType('repair')->active()->orderBy('sort_order')->get();
        $mrResponsibilityCodes = MrCode::ofType('responsibility')->active()->orderBy('sort_order')->get();

        $dimUom = \App\Models\CompanySetting::current()->mr_dimension_uom ?? 'cm';

        return view('surveys.create', compact(
            'customers', 'inspectors', 'movements', 'selectedMovementId',
            'checklistItems', 'equipmentTypes',
            'mrLocationCodes', 'mrComponentCodes', 'mrDamageCodes',
            'mrRepairCodes', 'mrResponsibilityCodes',
            'dimUom'
        ));
    }

    public function store(StoreSurveyRequest $request)
    {
        \Log::debug('[StoreSurvey] store() reached - validation passed', [
            'wants_json'   => $request->wantsJson(),
            'accept'       => $request->header('Accept'),
            'container_id' => $request->container_id,
            'survey_type' => $request->survey_type,
            'priority'     => $request->priority,
        ]);

        // The gate-in this survey inspects: the one picked, else the container's
        // current arrival (a link from the yard screens passes only the box).
        $visit    = app(\App\Services\SurveyVisitService::class);
        $movement = $request->filled('gate_movement_id')
            ? GateMovement::where('movement_type', 'in')->findOrFail($request->integer('gate_movement_id'))
            : GateMovement::where('container_id', $request->container_id)->where('movement_type', 'in')
                ->orderByDesc('gate_in_time')->orderByDesc('id')->first();

        if ($movement) {
            $inspection = $visit->inspect($movement);
            $error = $inspection['blockers'][0] ?? $visit->dateError($movement, $request->inspection_date);
            if ($error) {
                return back()->withInput()->with('error', $error);
            }
        }

        try {
            $container = $movement?->container ?? Container::findOrFail($request->container_id);
            \Log::debug('[StoreSurvey] Container found: ' . $container->container_no);

            $survey = DB::transaction(function () use ($container, $request, $movement, $visit) {
                $_survey = Survey::create([
                    'survey_no'            => $this->generateSurveyNo(),
                    'container_id'          => $container->id,
                    'gate_movement_id'      => $movement?->id,
                    // The movement's own job: the stay's, or the rental sub job
                    // when a renter brought the box back.
                    'yard_job_id'           => $movement?->yard_job_id
                                               ?? \App\Services\JobResolver::forContainerVisit($container->id, $request->inspection_date),
                    'container_no'          => $container->container_no,
                    'equipment_type_id'     => $container->equipment_type_id,
                    'size'                  => $container->size,
                    'type_code'             => $container->type_code,
                    // The party at the gate: the renter on a rental return.
                    'customer_id'           => ($movement ? $visit->customerFor($movement)?->id : null) ?? $request->customer_id,
                    'survey_type'          => $request->survey_type,
                    'inspector_id'          => $request->inspector_id,
                    'inspection_date'       => $request->inspection_date,
                    'gate_in_ref'           => $movement ? $visit->gateRef($movement) : $request->gate_in_ref,
                    'priority'              => $request->priority,
                    'overall_condition'     => $request->overall_condition,
                    'findings'              => $request->findings,
                    'recommended_action'    => $request->recommended_action,
                    'estimated_repair_cost' => $request->estimated_repair_cost,
                    'wash_required'         => $request->boolean('wash_required'),
                    'wash_scope'            => $request->boolean('wash_required') ? $request->wash_scope : null,
                    'wash_type'             => $request->boolean('wash_required') ? ($request->wash_type ?: 'standard') : null,
                    'dimensions_required'   => $request->dimensionsRequired(),
                    'status'                => 'open',
                ]);
                \Log::debug('[StoreSurvey] Survey created: id=' . $_survey->id . ' no=' . $_survey->survey_no);

                // Save damages: how many, the size of one and the total.
                if ($request->damages) {
                    foreach ($request->damages as $damage) {
                        $dmg   = $_survey->damages()->create($this->damageAttributes($damage, $_survey->dimensions_required));
                        $cedex = $dmg->buildCedexCode();
                        if ($cedex) $dmg->update(['cedex_code' => $cedex]);
                    }
                }
                \Log::debug('[StoreSurvey] Damages saved');

                // Save checklist from master items
                $masterItems = ChecklistMasterItem::active()->get();
                $checked     = $request->checklist ?? [];
                foreach ($masterItems as $master) {
                    $_survey->checklists()->create([
                        'checklist_item' => $master->code,
                        'is_checked'     => in_array($master->code, $checked),
                    ]);
                }
                \Log::debug('[StoreSurvey] Checklist saved');

                // Save photos via DocumentManager
                $photoCount = $request->hasFile('photos') ? count($request->file('photos')) : 0;
                \Log::debug('[StoreSurvey] Photos count=' . $photoCount);
                if ($request->hasFile('photos')) {
                    foreach ($request->file('photos') as $photo) {
                        Documents::uploadFor($_survey, $photo, "surveys/{$_survey->id}", ['document_type' => 'photo']);
                    }
                }

                // Survey outcome drives the container disposition (empty-depot
                // lifecycle): sound → available pool, damaged → repair.
                $svc = app(\App\Services\ContainerStatusService::class);
                if ($request->recommended_action === 'repair') {
                    $svc->markInRepair($container);
                } elseif (in_array($request->recommended_action, ['no_action', 'monitor'], true)
                          && !$svc->hasOpenWorkOrder($container)) {
                    // Sound survey → available, but never short-circuit an open repair.
                    $svc->markAvailable($container);
                }

                return $_survey;
            });

            $redirectUrl = route('surveys.show', $survey);
            \Log::debug('[StoreSurvey] Success - redirect=' . $redirectUrl . ' wants_json=' . ($request->wantsJson() ? 'yes' : 'no'));

            NotificationService::notifyAll(
                'Survey Created - ' . $survey->survey_no,
                ($container->customer->name ?? $survey->customer->name ?? 'Unknown') . ' · ' . $container->container_no . ' · ' . ucfirst($request->survey_type ?? 'survey'),
                'info',
                route('surveys.show', $survey)
            );

            $this->flashCombinationWarning($survey);

            if ($request->wantsJson()) {
                return response()->json(['redirect' => $redirectUrl]);
            }
            return redirect()->route('surveys.show', $survey)
                ->with('success', "Survey {$survey->survey_no} created successfully.");

        } catch (\Exception $e) {
            \Log::error('[StoreSurvey] EXCEPTION: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function show(Survey $survey)
    {
        $survey->load([
            'container', 'customer', 'inspector', 'checklists', 'estimate', 'yardJob.jobType',
            'damages.locationCode', 'damages.componentCode', 'damages.damageCode',
            'damages.repairCode', 'damages.responsibilityCode', 'damages.estimateLineItem.estimate',
        ]);

        $dimUom = \App\Models\CompanySetting::current()->mr_dimension_uom ?? 'cm';

        return view('surveys.show', ['survey' => $survey, 'dimUom' => $dimUom]);
    }

    public function edit(Survey $survey)
    {
        $survey->load(['damages.locationCode', 'damages.componentCode', 'damages.damageCode',
                       'damages.repairCode', 'damages.responsibilityCode', 'checklists', 'yardJob.jobType']);
        $inspectors     = User::where('role', 'inspector')->where('status', 'active')->get();
        $checklistItems = ChecklistMasterItem::active()->get();

        $mrLocationCodes       = MrCode::ofType('location')->active()->orderBy('sort_order')->get();
        $mrComponentCodes      = MrCode::ofType('component')->active()->orderBy('sort_order')->get();
        $mrDamageCodes         = MrCode::ofType('damage')->active()->orderBy('sort_order')->get();
        $mrRepairCodes         = MrCode::ofType('repair')->active()->orderBy('sort_order')->get();
        $mrResponsibilityCodes = MrCode::ofType('responsibility')->active()->orderBy('sort_order')->get();

        $dimUom = \App\Models\CompanySetting::current()->mr_dimension_uom ?? 'cm';

        // Saved codes in the box's family wording ("Subfloor" on a reefer).
        $catalog   = app(\App\Services\MrCodes\MrCodeCatalog::class);
        $codeNames = $catalog->rows(
            $survey->damages->flatMap(fn ($d) => [$d->component_code_id, $d->damage_code_id, $d->repair_code_id])->all(),
            $catalog->families($survey->container()->with('equipmentType')->first()),
        )->map(fn ($r) => $r['name'])->all();

        $statuses = app(\App\Services\SurveyStatusService::class);

        return view('surveys.edit', [
            'survey'              => $survey,
            'statusChoices'        => $statuses->choices($survey),
            'surveyStatus'         => $statuses->correct($survey),
            'codeNames'            => $codeNames,
            'inspectors'           => $inspectors,
            'checklistItems'       => $checklistItems,
            'mrLocationCodes'      => $mrLocationCodes,
            'mrComponentCodes'     => $mrComponentCodes,
            'mrDamageCodes'        => $mrDamageCodes,
            'mrRepairCodes'        => $mrRepairCodes,
            'mrResponsibilityCodes'=> $mrResponsibilityCodes,
            'dimUom'               => $dimUom,
        ]);
    }

    public function update(UpdateSurveyRequest $request, Survey $survey)
    {
        \Log::debug('[UpdateSurvey] update() reached - validation passed', [
            'survey_id'  => $survey->id,
            'wants_json' => $request->wantsJson(),
            'accept'     => $request->header('Accept'),
            'method'     => $request->method(),
            '_method'    => $request->input('_method'),
            'priority'   => $request->priority,
            'status'     => $request->status,
        ]);

        try {
            // Read before anything is saved, as the checks did.
            $dimensions = $request->dimensionsRequired();

            DB::transaction(function () use ($request, $survey, $dimensions) {
            // Locked and decided again: an estimate may have been sent since the checks.
            $now = Survey::whereKey($survey->id)->lockForUpdate()->firstOrFail();
            $survey->setRawAttributes($now->getAttributes(), true);
            $survey->update($request->only([
                'inspector_id', 'inspection_date', 'priority',
                'overall_condition', 'findings', 'recommended_action',
                'estimated_repair_cost',
            ]) + [
                'status' => $request->surveyStatus($now)
                    ?? app(\App\Services\SurveyStatusService::class)->correct($now),
                'wash_required' => $request->boolean('wash_required'),
                'wash_scope'    => $request->boolean('wash_required') ? $request->wash_scope : null,
                'wash_type'     => $request->boolean('wash_required') ? ($request->wash_type ?: 'standard') : null,
                'dimensions_required' => $dimensions,
            ]);
            \Log::debug('[UpdateSurvey] Survey fields updated');

            // A damage keeps its record: estimate lines point at it, and the
            // database blanks that link when the record is deleted.
            if ($request->has('damages')) {
                $saved = $survey->damages()->get()->keyBy('id');
                $kept  = [];
                foreach ($request->damages as $damage) {
                    $attributes = $this->damageAttributes($damage, $dimensions);
                    $dmg = $saved->get((int) ($damage['id'] ?? 0));
                    $dmg ? $dmg->update($attributes) : $dmg = $survey->damages()->create($attributes);
                    $dmg->unsetRelations();   // the codes may have changed
                    $dmg->update(['cedex_code' => $dmg->buildCedexCode() ?: null]);
                    $kept[] = $dmg->id;
                }
                $survey->damages()->whereNotIn('id', $kept)->delete();
            }
            \Log::debug('[UpdateSurvey] Damages saved');

            // Rebuild checklist from current master items so additions/removals are reflected
            $masterItems = ChecklistMasterItem::active()->get();
            $checked     = $request->checklist ?? [];
            $survey->checklists()->delete();
            foreach ($masterItems as $master) {
                $survey->checklists()->create([
                    'checklist_item' => $master->code,
                    'is_checked'     => in_array($master->code, $checked),
                ]);
            }
            \Log::debug('[UpdateSurvey] Checklist rebuilt');
            });

            $redirectUrl = route('surveys.show', $survey);
            \Log::debug('[UpdateSurvey] Success - redirect=' . $redirectUrl . ' wants_json=' . ($request->wantsJson() ? 'yes' : 'no'));

            $this->flashCombinationWarning($survey);

            if ($request->wantsJson()) {
                return response()->json(['redirect' => $redirectUrl]);
            }
            return redirect()->route('surveys.show', $survey)
                ->with('success', 'Survey updated successfully.');

        } catch (\Exception $e) {
            \Log::error('[UpdateSurvey] EXCEPTION: ' . $e->getMessage(), [
                'file'  => $e->getFile(),
                'line'  => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function pdf(Survey $survey)
    {
        $survey->load([
            'container', 'customer', 'inspector', 'checklists', 'estimate', 'equipmentType',
            'damages.locationCode', 'damages.componentCode', 'damages.damageCode',
            'damages.repairCode', 'damages.responsibilityCode',
        ]);

        $dimUom = \App\Models\CompanySetting::current()->mr_dimension_uom ?? 'cm';

        return view('surveys.pdf', ['survey' => $survey, 'dimUom' => $dimUom]);
    }

    /**
     * A damage row as posted, with its measure (App\Support\MeasureUnit).
     * The old length × width fields are not written any more.
     */
    /**
     * Damage rows whose component / damage / repair IICL does not list for
     * this box's equipment: saved, and named in a warning (warn, never refuse).
     */
    private function flashCombinationWarning(Survey $survey): void
    {
        $catalog  = app(\App\Services\MrCodes\MrCodeCatalog::class);
        $families = $catalog->families($survey->container()->with('equipmentType')->first());
        $outside  = $survey->damages()->get()
            ->filter(fn ($d) => $catalog->outside($families, $d->component_code_id, $d->damage_code_id, $d->repair_code_id))
            ->map(fn ($d) => $d->cedex_code ?: '#' . $d->id);

        if ($outside->isNotEmpty()) {
            session()->flash('warning', 'Not an IICL combination for ' . $catalog->familyLabel($families) . ': '
                . $outside->implode(', ') . '. Saved; check the codes.');
        }
    }

    /** A submitted row with its size worked out here, whatever the page sent. */
    private function damageAttributes(array $damage, bool $dimensionsRequired): array
    {
        $size = \App\Support\DamageSize::attributes($damage, $dimensionsRequired);
        unset($damage['id'], $damage['survey_id'], $damage['dim_depth'], $damage['dim_area']);

        return array_merge($damage, $size);
    }

    /**
     * The gate-in just picked: its job (main or sub), party, visit and what
     * would stop a survey (JSON for the create form). The save repeats the checks.
     */
    public function lookup(Request $request)
    {
        abort_unless($request->user()?->can('surveys.create'), 403);

        $movement = GateMovement::where('movement_type', 'in')->findOrFail($request->integer('gate_movement_id'));

        return response()->json(app(\App\Services\SurveyVisitService::class)->inspect($movement));
    }

    /**
     * The unit the M&R tariff prices a component and repair in, to suggest on
     * the survey row (JSON). Null when no tariff covers them.
     */
    public function measureHint(Request $request)
    {
        abort_unless($request->user()?->can('surveys.create') || $request->user()?->can('surveys.edit'), 403);

        $unit = app(\App\Services\MrTariffMatcher::class)->suggestedUnit(
            $request->integer('customer_id') ?: null,
            $request->integer('component_code_id') ?: null,
            $request->integer('repair_code_id') ?: null,
        );

        return response()->json(['unit' => $unit]);
    }

    public function destroyPhoto(Survey $survey, SurveyPhoto $photo)
    {
        // Legacy local photos still use public_path
        if ($photo->photo_path && file_exists(public_path($photo->photo_path))) {
            @unlink(public_path($photo->photo_path));
        }
        $photo->delete();

        if (request()->wantsJson()) {
            return response()->json(['success' => true]);
        }

        return back()->with('success', 'Photo removed successfully.');
    }

    public function destroy(Survey $survey)
    {
        if ($survey->estimate()->exists()) {
            return back()->with('error', 'Cannot delete survey with an associated estimate.');
        }

        // Delete all stored photo files
        foreach ($survey->photos as $photo) {
            @unlink(public_path($photo->photo_path));
        }

        $container = $survey->container;
        $survey->delete();
        // A survey that recommended repair holds its box in repair.
        $freed = app(\App\Services\EstimateLifecycleService::class)->releaseBox($container);

        return redirect()->route('surveys.index')
            ->with('success', 'Survey deleted successfully.' . ($freed ? " {$container->container_no} returned to In Yard." : ''));
    }

    // saveSurveyPhoto removed — uploads now handled by DocumentManager

    private function generateSurveyNo(): string
    {
        return app(\App\Services\NumberSequenceService::class)->generate('survey');
    }
}
