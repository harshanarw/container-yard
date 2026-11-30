<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\StripsBlankDamages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;

class StoreSurveyRequest extends FormRequest
{
    use StripsBlankDamages;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->stripBlankDamages();

        \Log::debug('[StoreSurvey-REQ] Incoming request', [
            'wants_json'   => $this->wantsJson(),
            'accept'       => $this->header('Accept'),
            'content_type' => $this->header('Content-Type'),
            'method'       => $this->method(),
            'container_id' => $this->container_id,
            'customer_id'  => $this->customer_id,
            'survey_type' => $this->survey_type,
            'priority'     => $this->priority,
        ]);
    }

    protected function failedValidation(Validator $validator): void
    {
        \Log::debug('[StoreSurvey-REQ] Validation FAILED', [
            'errors'     => $validator->errors()->all(),
            'wants_json' => $this->wantsJson(),
            'accept'     => $this->header('Accept'),
        ]);
        parent::failedValidation($validator);
    }

    /** The surveyed box's size: from the gate-in picked, else the container. */
    /** The survey's own choice; the M&R Settings default when the page does not send one. */
    public function dimensionsRequired(): bool
    {
        return $this->has('dimensions_required')
            ? $this->boolean('dimensions_required')
            : \App\Support\MrSettings::dimensionsRequiredByDefault();
    }

    public function withValidator($validator): void
    {
        $validator->after(fn ($v) => $this->checkDamageSizes($v, $this->dimensionsRequired()));
    }

    private function boxSize(): ?string
    {
        $containerId = $this->filled('gate_movement_id')
            ? \App\Models\GateMovement::whereKey($this->integer('gate_movement_id'))->value('container_id')
            : $this->integer('container_id');

        return $containerId ? \App\Models\Container::whereKey($containerId)->value('size') : null;
    }

    public function rules(): array
    {
        return [
            // The gate-in the survey inspects; or the container, whose current
            // gate-in is then used (links from the yard screens).
            'gate_movement_id'    => ['nullable', 'exists:gate_movements,id'],
            'container_id'        => ['required_without:gate_movement_id', 'nullable', 'exists:containers,id'],
            // Set from the movement's party on save (the renter on a rental return).
            'customer_id'         => ['nullable', 'exists:customers,id'],
            'survey_type'        => ['required', 'in:damage_survey,pre_trip_inspection,repair_assessment,condition_survey,pre_delivery_inspection'],
            'inspector_id'        => ['nullable', 'exists:users,id'],
            'inspection_date'     => ['nullable', 'date', 'before_or_equal:today'],
            'gate_in_ref'         => ['nullable', 'string', 'max:50'],
            'priority'            => ['required', 'in:normal,urgent,critical'],
            'overall_condition'   => ['nullable', 'in:excellent,good,fair,poor,condemned'],
            'findings'            => ['nullable', 'string'],
            'recommended_action'  => ['nullable', 'in:repair,monitor,scrap,no_action'],
            'estimated_repair_cost' => ['nullable', 'numeric', 'min:0'],

            'dimensions_required' => ['nullable', 'boolean'],

            // Washing (flows to the estimate like a repair category)
            'wash_required'       => ['nullable', 'boolean'],
            'wash_scope'          => ['nullable', 'required_if:wash_required,1', 'in:internal,external,both'],
            'wash_type'           => ['nullable', 'in:standard,chemical,steam,food_grade,degas'],

            // Damages
            'damages'                          => ['nullable', 'array'],
            'damages.*.location_code_id'       => ['nullable', 'exists:mr_codes,id'],
            // ISO 9897 location (RB23), checked against the box's length.
            'damages.*.location_cedex'         => $this->locationRule($this->boxSize()),
            'damages.*.component_code_id'      => ['nullable', 'exists:mr_codes,id'],
            'damages.*.damage_code_id'         => ['nullable', 'exists:mr_codes,id'],
            'damages.*.repair_code_id'         => ['nullable', 'exists:mr_codes,id'],
            'damages.*.responsibility_code_id' => ['nullable', 'exists:mr_codes,id'],
            // Required while the yard grades damages (M&R Settings); else saved blank.
            'damages.*.severity'               => [\App\Support\MrSettings::showSeverity() ? 'required' : 'nullable', 'in:minor,moderate,severe'],
            // How many, how big and in what unit: checked together in withValidator.
            'damages.*.measure_unit'           => ['nullable', 'in:' . implode(',', \App\Support\MeasureUnit::codes())],
            'damages.*.repeats'                => ['nullable'],
            'damages.*.size'                   => ['nullable'],
            'damages.*.dim_length'             => ['nullable'],
            'damages.*.dim_width'              => ['nullable'],
            'damages.*.description'            => ['nullable', 'string'],

            // Checklist
            'checklist'                => ['nullable', 'array'],
            'checklist.*'              => ['in:exterior_panels_inspected,floor_board_condition_checked,door_mechanism_tested,door_seals_gaskets_checked,roof_integrity_verified,corner_castings_inspected,base_rails_cross_members,forklift_pockets_checked,csc_plate_visible_valid,photos_documented'],

            // Photos
            'photos'                   => ['nullable', 'array', 'max:30'],
            'photos.*'                 => ['image', 'max:20480'],
        ];
    }
}
