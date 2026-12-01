<?php

namespace App\Http\Requests;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\Survey;
use App\Services\InternalPartyService;
use App\Support\CedexLocation;
use App\Support\CedexLocationInput;
use App\Support\DamageSize;
use App\Support\MeasureUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * Saving a new draft estimate or changing one (docs/estimate-iicl-plan.md,
 * section 14). A draft may be incomplete; EstimateLineItem::sendProblems()
 * is checked when it is sent. Prices are set by EstimatePricing: hours, rate
 * and material count only on a line marked `price_typed`.
 */
class SaveEstimateRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** Drop lines nothing was entered on, and tidy each location. */
    protected function prepareForValidation(): void
    {
        $this->merge(['line_items' => CedexLocationInput::tidy(self::filledRows($this->input('line_items')))]);
    }

    /**
     * The lines something was entered on. A refused save brings back what was
     * submitted, blank lines included, so the form uses this too: errors are
     * numbered without them.
     *
     * @return list<array>
     */
    public static function filledRows(mixed $rows): array
    {
        return array_values(array_filter((array) $rows, fn ($row) => is_array($row)
            && (! empty($row['price_typed']) || collect(['location_cedex', 'component_code_id', 'damage_code_id',
                'repair_code_id', 'component', 'mr_tariff_item_id', 'damage_id', 'wash_scope', 'id'])
                ->contains(fn ($key) => filled($row[$key] ?? null)))));
    }

    public function rules(): array
    {
        $creating = ! $this->estimate();
        $size     = $this->container()?->size;
        $code     = fn (string $type) => ['nullable', Rule::exists('mr_codes', 'id')->where('type', $type)];

        return [
            'survey_id'      => ['nullable', 'exists:surveys,id'],
            'container_id'   => [$creating ? 'required_without:survey_id' : 'nullable', 'nullable', 'exists:containers,id'],
            'customer_id'    => [$creating ? 'required_without:survey_id' : 'nullable', 'nullable', 'exists:customers,id'],
            'estimate_date'  => ['required', 'date'],
            'valid_until'    => ['required', 'date', 'after_or_equal:estimate_date'],
            'currency'       => ['required', 'in:LKR,USD,EUR,GBP,SGD,AUD'],
            'exchange_rate'  => ['required', 'numeric', 'min:0.000001', 'max:9999'],
            'tax_applicable' => ['nullable', 'boolean'],
            'priority'       => ['required', 'in:normal,urgent,critical'],
            'scope_of_work'  => ['nullable', 'string'],
            'terms'          => ['nullable', 'string'],
            'send_to_email'  => ['nullable', 'string', 'max:255'],
            'send_cc_email'  => ['nullable', 'string', 'max:255'],
            'email_message'  => ['nullable', 'string'],
            'attach_pdf'     => ['nullable', 'boolean'],
            'attach_photos'  => ['nullable', 'boolean'],

            // The customer billed for each responsibility code.
            'parties'        => ['nullable', 'array', 'max:50'],
            'parties.*'      => ['nullable', 'integer', function ($attribute, $value, \Closure $fail) {
                $customer = Customer::find($value);
                if (! $customer) {
                    $fail('Choose a customer to bill from the list.');
                } elseif (InternalPartyService::isInternal($customer)) {
                    $fail("{$customer->name} is the yard itself and cannot be billed. For the yard's own cost, set the line's party to D (Depot).");
                }
            }],

            'line_items'                      => ['required', 'array', 'min:1', 'max:500'],
            'line_items.*.id'                 => ['nullable', 'integer', Rule::exists('estimate_line_items', 'id')
                ->where('estimate_id', $this->estimate()?->id ?? 0)],
            'line_items.*.damage_id'          => ['nullable', 'integer'],
            'line_items.*.location_code_id'   => $code('location'),
            'line_items.*.location_cedex'     => ['nullable', 'string', function ($attribute, $value, \Closure $fail) use ($size) {
                if ($error = CedexLocation::error($value, $size)) {
                    $fail("{$value}: {$error}");
                }
            }],
            'line_items.*.component_code_id'  => $code('component'),
            'line_items.*.damage_code_id'     => $code('damage'),
            'line_items.*.repair_code_id'     => $code('repair'),
            'line_items.*.material_code_id'   => $code('material'),
            'line_items.*.responsibility_code_id' => $code('responsibility'),
            'line_items.*.component'          => ['nullable', 'string', 'max:255'],
            'line_items.*.measure_unit'       => ['nullable', Rule::in(MeasureUnit::codes())],
            'line_items.*.repeats'            => ['nullable'],
            'line_items.*.size'               => ['nullable'],
            'line_items.*.mr_tariff_item_id'  => ['nullable', 'exists:mr_tariff_items,id'],
            'line_items.*.item_chosen'        => ['nullable', 'boolean'],
            'line_items.*.price_typed'        => ['nullable', 'boolean'],
            'line_items.*.std_labor_hours'    => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'line_items.*.labor_rate'         => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'line_items.*.material_amount'    => ['nullable', 'numeric', 'min:0', 'max:99999999'],
            'line_items.*.override_reason'    => ['nullable', 'string', 'max:255'],
            'line_items.*.repair_category_id' => ['nullable', 'exists:repair_categories,id'],
            'line_items.*.charge_code_id'     => ['nullable', 'exists:charge_codes,id'],
            'line_items.*.tax_code_id'        => ['nullable', 'exists:tax_codes,id'],
            'line_items.*.wash_scope'         => ['nullable', 'in:internal,external'],
            'line_items.*.wash_type'          => ['nullable', Rule::in(array_keys(\App\Models\WashingTariff::TYPES))],
        ];
    }

    public function messages(): array
    {
        return ['line_items.required' => 'Add at least one line.'];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $this->checkSizes($validator);
            $this->checkSources($validator);
            $this->checkExchangeRate($validator);
        });
    }

    private function checkSizes(Validator $validator): void
    {
        foreach ($this->lineRows() as $i => $row) {
            foreach (DamageSize::errors($row, false) as $field => $message) {
                $validator->errors()->add("line_items.{$i}.{$field}", 'Line ' . ($i + 1) . ": {$message}");
            }
        }
    }

    /**
     * A damage must be this survey's, and each damage or wash is charged once:
     * on one line, and not if another estimate already has it approved.
     */
    private function checkSources(Validator $validator): void
    {
        $estimate = $this->estimate();
        $survey   = $estimate ? $estimate->survey : $this->survey();

        if (! $estimate && $survey && $this->filled('container_id') && $survey->container_id !== $this->integer('container_id')) {
            $validator->errors()->add('container_id',
                "Survey {$survey->survey_no} is for container {$survey->container_no}. The estimate must be for the same container.");
        }

        $rows     = $this->lineRows();
        $ids      = array_map('intval', array_filter(array_column($rows, 'damage_id'), 'is_numeric'));
        $own      = $survey ? Damage::where('survey_id', $survey->id)->whereIn('id', $ids)->pluck('id')->all() : [];
        $approved = EstimateLineItem::approvedDamageIds($ids, $estimate?->id);
        $washed   = $survey ? EstimateLineItem::approvedWashScopes($survey->id, $estimate?->id) : [];
        $seen     = [];

        foreach ($rows as $i => $row) {
            $damage = (int) ($row['damage_id'] ?? 0);
            $wash   = $row['wash_scope'] ?? null;
            $key    = $damage ? "damage-{$damage}" : ($wash ? "wash-{$wash}" : null);

            $error = match (true) {
                $damage > 0 && ! in_array($damage, $own, true) => 'is for a damage that is not on this survey.',
                $key !== null && isset($seen[$key]) => "charges the same " . ($damage ? 'damage' : 'wash') . ' as line ' . ($seen[$key] + 1) . '.',
                ($damage > 0 && in_array($damage, $approved, true)) || ($wash && in_array($wash, $washed, true))
                    => 'is already approved on another estimate for this survey. Remove it.',
                default => null,
            };
            if ($error) {
                $validator->errors()->add("line_items.{$i}.component",
                    'Line ' . ($i + 1) . (filled($row['component'] ?? null) ? " ({$row['component']})" : '') . " {$error}");
            }
            if ($key !== null) {
                $seen[$key] ??= $i;
            }
        }
    }

    /** Tariffs are in USD, so any other currency needs a real rate: 1.0 would save USD figures under its name. */
    private function checkExchangeRate(Validator $validator): void
    {
        $currency = strtoupper((string) $this->input('currency'));
        $rate     = (float) $this->input('exchange_rate', 0);

        if ($currency !== '' && $currency !== 'USD' && ($rate <= 0 || abs($rate - 1.0) < 1e-7)) {
            $validator->errors()->add('exchange_rate',
                "A {$currency} estimate needs a real USD to {$currency} exchange rate. "
                . 'Enter it, or add one under Finance > Exchange Rates, before saving.');
        }
    }

    private function estimate(): ?Estimate
    {
        return $this->route('estimate');
    }

    private function survey(): ?Survey
    {
        return $this->filled('survey_id') ? Survey::find($this->input('survey_id')) : null;
    }

    private function container(): ?Container
    {
        return $this->estimate()?->container ?? $this->survey()?->container ?? Container::find($this->input('container_id'));
    }

    /** @return list<array> */
    private function lineRows(): array
    {
        return array_values(array_filter((array) $this->input('line_items', []), 'is_array'));
    }
}
