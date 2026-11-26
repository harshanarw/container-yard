<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\StripsBlankDamages;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Contracts\Validation\Validator;

class UpdateSurveyRequest extends FormRequest
{
    use StripsBlankDamages;

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->stripBlankDamages();

        \Log::debug('[UpdateSurvey-REQ] Incoming request', [
            'wants_json'   => $this->wantsJson(),
            'accept'       => $this->header('Accept'),
            'method'       => $this->method(),
            '_method'      => $this->input('_method'),
            'survey_id'    => $this->route('survey')?->id,
            'priority'     => $this->priority,
            'status'       => $this->status,
        ]);
    }

    protected function failedValidation(Validator $validator): void
    {
        \Log::debug('[UpdateSurvey-REQ] Validation FAILED', [
            'errors'     => $validator->errors()->all(),
            'wants_json' => $this->wantsJson(),
            'accept'     => $this->header('Accept'),
        ]);
        parent::failedValidation($validator);
    }

    public function rules(): array
    {
        return [
            'inspector_id'          => ['nullable', 'exists:users,id'],
            'inspection_date'       => ['nullable', 'date'],
            'priority'              => ['required', 'in:normal,urgent,critical'],
            'overall_condition'     => ['nullable', 'in:excellent,good,fair,poor,condemned'],
            'findings'              => ['nullable', 'string'],
            'recommended_action'    => ['nullable', 'in:repair,monitor,scrap,no_action'],
            'status'                => ['required', 'in:open,in_progress,estimate_sent,approved,closed'],
            'estimated_repair_cost' => ['nullable', 'numeric', 'min:0'],

            // Washing (flows to the estimate like a repair category)
            'wash_required'         => ['nullable', 'boolean'],
            'wash_scope'            => ['nullable', 'required_if:wash_required,1', 'in:internal,external,both'],
            'wash_type'             => ['nullable', 'in:standard,chemical,steam,food_grade,degas'],

            'damages'                          => ['nullable', 'array'],
            'damages.*.id'                     => ['nullable', 'exists:damages,id'],
            'damages.*.location_code_id'       => ['nullable', 'exists:mr_codes,id'],
            // ISO 9897 location (RB23), checked against the survey's box length.
            'damages.*.location_cedex'         => $this->locationRule($this->route('survey')?->size),
            'damages.*.component_code_id'      => ['nullable', 'exists:mr_codes,id'],
            'damages.*.damage_code_id'         => ['nullable', 'exists:mr_codes,id'],
            'damages.*.repair_code_id'         => ['nullable', 'exists:mr_codes,id'],
            'damages.*.responsibility_code_id' => ['nullable', 'exists:mr_codes,id'],
            // Required while the yard grades damages (M&R Settings); else saved blank.
            'damages.*.severity'               => [\App\Support\MrSettings::showSeverity() ? 'required' : 'nullable', 'in:minor,moderate,severe'],
            // How the damage is measured and how much (App\Support\MeasureUnit):
            // whole pieces, whole or half inches, any positive feet or square feet.
            'damages.*.measure_unit'           => ['nullable', 'in:' . implode(',', \App\Support\MeasureUnit::codes())],
            'damages.*.quantity'               => ['nullable', 'numeric', function (string $attribute, $value, \Closure $fail) {
                $unit = $this->input(str_replace('.quantity', '.measure_unit', $attribute));
                if ($error = \App\Support\MeasureUnit::quantityError($unit, $value)) {
                    $fail($error);
                }
            }],
            'damages.*.description'            => ['nullable', 'string'],

            'checklist'             => ['nullable', 'array'],
            'photos'                => ['nullable', 'array', 'max:30'],
            'photos.*'              => ['image', 'max:20480'],
        ];
    }
}
