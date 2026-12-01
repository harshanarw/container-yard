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

    /** The submitted choice; the survey's own when it has an estimate or the page sends none. */
    public function dimensionsRequired(): bool
    {
        $survey = $this->route('survey');

        return $this->has('dimensions_required') && ! $survey->dimensionsLocked()
            ? $this->boolean('dimensions_required')
            : (bool) $survey->dimensions_required;
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            $this->checkDamageSizes($v, $this->dimensionsRequired());
            $this->checkApprovedDamagesKept($v);
            if (! $v->errors()->has('status') && $this->surveyStatus($this->route('survey')) === null) {
                $v->errors()->add('status', 'Estimate Sent and Approved are set from the survey\'s estimates. '
                    . 'While one is sent or approved, the survey can only be closed. Reload the page to see its status now.');
            }
        });
    }

    /** The status to save, or null when the choice is not allowed (SurveyStatusService::chosen()). */
    public function surveyStatus(\App\Models\Survey $survey): ?string
    {
        return app(\App\Services\SurveyStatusService::class)
            ->chosen($survey, (string) $this->input('status'), $this->input('status_shown'));
    }

    /**
     * A damage the customer has approved stays on the survey: estimates know
     * it by its record, and that is what stops it being charged twice.
     */
    private function checkApprovedDamagesKept($validator): void
    {
        if (! $this->has('damages')) {
            return;
        }
        $kept    = array_map('intval', array_filter(array_column((array) $this->input('damages'), 'id')));
        $removed = $this->route('survey')->damages()->whereNotIn('id', $kept)->get();
        $approved = \App\Models\EstimateLineItem::approvedDamageIds($removed->modelKeys());

        if ($approved) {
            $names = $removed->whereIn('id', $approved)->map(fn ($d) => $d->cedex_code ?: '#' . $d->id)->implode(', ');
            $validator->errors()->add('damages',
                "Already approved on an estimate, so it cannot be removed: {$names}. If you did not remove it, reload the page and try again.");
        }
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
            // What the page showed when it was opened.
            'status_shown'          => ['nullable', 'in:open,in_progress,estimate_sent,approved,closed'],
            'estimated_repair_cost' => ['nullable', 'numeric', 'min:0'],

            'dimensions_required'   => ['nullable', 'boolean'],

            // Washing (flows to the estimate like a repair category)
            'wash_required'         => ['nullable', 'boolean'],
            'wash_scope'            => ['nullable', 'required_if:wash_required,1', 'in:internal,external,both'],
            'wash_type'             => ['nullable', 'in:standard,chemical,steam,food_grade,degas'],

            'damages'                          => ['nullable', 'array'],
            'damages.*.id'                     => ['nullable', 'integer', 'distinct',
                \Illuminate\Validation\Rule::exists('damages', 'id')->where('survey_id', $this->route('survey')?->id)],
            'damages.*.location_code_id'       => ['nullable', 'exists:mr_codes,id'],
            // ISO 9897 location (RB23), checked against the survey's box length.
            'damages.*.location_cedex'         => $this->locationRule($this->route('survey')?->size),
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

            'checklist'             => ['nullable', 'array'],
            'photos'                => ['nullable', 'array', 'max:30'],
            'photos.*'              => ['image', 'max:20480'],
        ];
    }
}
