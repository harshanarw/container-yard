<?php

namespace App\Services;

use App\Exceptions\EstimateRefused;
use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\Survey;
use App\Support\EstimateBasis;
use App\Support\MeasureUnit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Builds and saves draft estimates (docs/estimate-iicl-plan.md, section 14).
 * EstimatePricing sets the prices; nothing the browser worked out is saved.
 */
class EstimateDraftService
{
    public function __construct(
        private EstimatePricing $pricing,
        private EstimateLifecycleService $lifecycle,
        private EstimateParties $parties,
    )
    {
    }

    /**
     * What to price on. The box's size and type come from the container
     * master, so correcting it re-prices a draft.
     */
    public function basis(Container $container, ?int $customerId, array $data): EstimateBasis
    {
        $currency = strtoupper((string) ($data['currency'] ?? 'USD')) ?: 'USD';
        $type     = $container->equipmentType;

        return new EstimateBasis(
            customerId: $customerId,
            boxType: strtoupper((string) ($type?->type_code ?: $container->type_code)) ?: null,
            boxSize: (string) ($type?->size ?: $container->size) ?: null,
            date: (string) ($data['estimate_date'] ?? null) ?: today()->toDateString(),
            currency: $currency,
            // The rate is USD to the estimate currency, so a USD estimate never has one.
            exchangeRate: $currency === 'USD' ? 1.0 : max(0.000001, (float) ($data['exchange_rate'] ?? 1)),
            taxApplicable: filter_var($data['tax_applicable'] ?? true, FILTER_VALIDATE_BOOL),
        );
    }

    /**
     * Save a new draft, or the changes to one. Lines keep their records, so a
     * revised estimate's earlier decisions still point at them.
     *
     * @param  array  $data  validated (SaveEstimateRequest); locations already tidied
     */
    public function save(?Estimate $estimate, array $data): Estimate
    {
        return DB::transaction(function () use ($estimate, $data) {
            if ($estimate) {
                $estimate = Estimate::whereKey($estimate->id)->lockForUpdate()->firstOrFail();
                if ($reason = $this->lifecycle->editBlocker($estimate)) {
                    throw new EstimateRefused($reason);
                }
            }

            $survey    = $estimate ? $estimate->survey : Survey::find($data['survey_id'] ?? null);
            $container = $estimate ? $estimate->container : ($survey?->container ?? Container::findOrFail($data['container_id']));
            $customer  = $estimate?->customer ?? $survey?->customer ?? Customer::findOrFail($data['customer_id']);

            $data['tax_applicable'] ??= $estimate?->tax_applicable ?? ! $customer->tax_exempt;
            $basis  = $this->basis($container, $customer->id, $data);
            $rows   = $this->parties->assign(
                array_values($data['line_items']),
                ($data['parties'] ?? []) + $this->parties->chosenOn($estimate),
                $this->proposals($estimate, $survey, $container, $customer, $basis->date),
            );
            $priced = $this->pricing->price($basis, $rows);
            $this->requireReasons($priced['lines'], $rows);

            $header = [
                'equipment_type_id' => $container->equipment_type_id,
                'size'           => $container->size,
                'type_code'      => $container->type_code,
                'estimate_date'  => $basis->date,
                'valid_until'    => $data['valid_until'],
                'currency'       => $basis->currency,
                'exchange_rate'  => $basis->exchangeRate,
                'tax_applicable' => $basis->taxApplicable,
                'priority'       => $data['priority'],
                'scope_of_work'  => $data['scope_of_work'] ?? null,
                'terms'          => $data['terms'] ?? null,
                'send_to_email'  => $data['send_to_email'] ?? null,
                'send_cc_email'  => $data['send_cc_email'] ?? null,
                'email_message'  => $data['email_message'] ?? null,
                'attach_pdf'     => (bool) ($data['attach_pdf'] ?? false),
                'attach_photos'  => (bool) ($data['attach_photos'] ?? false),
            ] + $priced['totals'];

            if ($estimate) {
                $estimate->update($header + ['updated_by' => auth()->id()]);
            } else {
                $estimate = Estimate::create($header + [
                    'estimate_no'  => app(NumberSequenceService::class)->generate('estimate'),
                    'survey_id'    => $survey?->id,
                    'yard_job_id'  => JobResolver::forSurvey($survey?->id)
                                        ?: JobResolver::forContainerVisit($container->id, $basis->date),
                    'container_id' => $container->id,
                    'container_no' => $container->container_no,
                    'customer_id'  => $customer->id,
                    'status'       => 'draft',
                    'created_by'   => auth()->id(),
                ]);
            }

            $this->saveLines($estimate, $rows, $priced['lines']);

            return $estimate->refresh();
        });
    }

    /** Who would be billed for each party, until the estimator chooses (EstimateParties). */
    public function proposals(?Estimate $estimate, ?Survey $survey, Container $container, ?Customer $customer, string $date): array
    {
        $job = $estimate?->yardJob ?? $survey?->yardJob
            ?? \App\Models\YardJob::find(JobResolver::forContainerVisit($container->id, $date));

        return $this->parties->proposals($container, $customer, $survey, $job);
    }

    /** A change that needs a reason and has none is refused, whatever the screen allowed. */
    private function requireReasons(array $lines, array $rows): void
    {
        $errors = [];
        foreach ($lines as $i => $line) {
            $why = $line['meta']['needs_reason'];
            if ($why && blank($line['attributes']['override_reason'])) {
                $errors["line_items.{$i}.override_reason"] = 'Line ' . ($i + 1) . " ({$line['attributes']['component']}): {$why}, so enter the reason.";
            }
        }
        if ($errors) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function saveLines(Estimate $estimate, array $rows, array $lines): void
    {
        $existing = $estimate->lineItems()->get()->keyBy('id');
        $damages  = Damage::whereIn('id', array_filter(array_column($rows, 'damage_id')))->get()->keyBy('id');
        $kept     = [];

        foreach ($lines as $i => $line) {
            $attributes = $line['attributes'] + $this->sides($damages->get($rows[$i]['damage_id'] ?? 0), $line['attributes']);
            $record     = $existing->get($rows[$i]['id'] ?? 0) ?? new EstimateLineItem(['estimate_id' => $estimate->id]);

            $record->fill($attributes);
            if (blank($record->override_reason) && ! $record->is_override) {
                $record->fill(['override_by' => null, 'override_at' => null]);
            } elseif (! $record->override_by || $record->isDirty(['std_labor_hours', 'labor_rate', 'material_amount', 'mr_tariff_item_id', 'override_reason'])) {
                $record->fill(['override_by' => auth()->id(), 'override_at' => now()]);
            }
            $record->save();
            $kept[] = $record->id;
        }

        $estimate->lineItems()->whereNotIn('id', $kept)->delete();
    }

    /** The damage's length and width, while the line still has the damage's size. */
    private function sides(?Damage $damage, array $line): array
    {
        $same = $damage && $damage->dim_length !== null && $damage->measure_unit === $line['measure_unit']
            && abs((float) $damage->size - (float) $line['size']) < 0.005;

        return [
            'dim_length' => $same ? $damage->dim_length : null,
            'dim_width'  => $same ? $damage->dim_width : null,
            'dim_uom'    => $same ? $damage->dim_uom : null,
        ];
    }

    // ── Lines for the screen ────────────────────────────────────────────────

    /**
     * A survey's damages and washing as unpriced lines, without those already
     * approved on another of its estimates.
     *
     * @return array{rows: list<array>, already_approved: int}
     */
    public function surveyRows(Survey $survey, ?int $exceptEstimateId = null): array
    {
        $survey->loadMissing('damages.locationCode', 'damages.componentCode');
        $approved = EstimateLineItem::approvedDamageIds($survey->damages->modelKeys(), $exceptEstimateId);
        $washed   = EstimateLineItem::approvedWashScopes($survey->id, $exceptEstimateId);

        $rows = $survey->damages->whereNotIn('id', $approved)->map(function (Damage $damage) {
            $mapping = \App\Models\MrCodeChargeMapping::resolve($damage->component_code_id, $damage->repair_code_id);

            return [
                'damage_id' => $damage->id,
                'component' => $damage->componentCode?->name ?? '',
                'charge_code_id' => $mapping?->charge_code_id,
                'tax_code_id'    => $mapping?->chargeCode?->tax_code_id,
            ] + $this->sizeRow($damage->measure_unit, $damage->repeats, $damage->size, $damage->quantity)
              + $damage->only(['location_code_id', 'location_cedex', 'component_code_id', 'damage_code_id', 'repair_code_id', 'material_code_id', 'responsibility_code_id']);
        })->values()->all();

        $scopes = match (true) {
            ! $survey->wash_required       => [],
            $survey->wash_scope === 'both' => ['internal', 'external'],
            default                        => array_filter([$survey->wash_scope]),
        };
        foreach (array_diff($scopes, $washed) as $scope) {
            $rows[] = $this->washRow($scope, $survey->wash_type ?: 'standard', $survey->customer_id, $survey->container?->size);
        }

        return ['rows' => $rows, 'already_approved' => count($approved) + count(array_intersect($scopes, $washed))];
    }

    /** A new washing line, with the washing tariff's charge and tax codes. */
    public function washRow(string $scope, string $type, ?int $customerId, ?string $size, ?string $date = null): array
    {
        $tariff = \App\Models\WashingTariff::resolve($customerId, $scope, $type, $size, $date);

        return EstimatePricing::washCodes($scope, $type) + [
            'wash_scope' => $scope, 'wash_type' => $type,
            'repeats' => 1, 'size' => null, 'measure_unit' => MeasureUnit::PIECES,
            'charge_code_id' => $tariff?->charge_code_id,
            'tax_code_id'    => $tariff?->tax_code_id ?? $tariff?->chargeCode?->tax_code_id,
        ];
    }

    /** A saved line as the screen edits it. */
    public function lineRow(EstimateLineItem $line): array
    {
        // Lines from before R2 may hold only a unit price, or an ancillary
        // amount the line no longer has: both are part of the material figure.
        $charged  = (float) $line->labor_amount + (float) $line->material_amount + (float) $line->ancillary_amount;
        $material = $charged > 0
            ? (float) $line->material_amount + (float) $line->ancillary_amount
            : (float) $line->line_amount;

        return [
            'price_typed'     => $line->price_source === 'typed',
            'material_amount' => round($material, 2),
            'std_labor_hours' => (float) $line->std_labor_hours,
            'labor_rate'      => (float) $line->labor_rate,
            'saved_amount'    => (float) $line->line_amount,
        ] + $this->sizeRow($line->measure_unit, $line->repeats, $line->size, $line->qty)
          + $line->only([
              'id', 'damage_id', 'location_code_id', 'location_cedex', 'component_code_id', 'damage_code_id',
              'repair_code_id', 'material_code_id', 'responsibility_code_id', 'component', 'mr_tariff_item_id', 'item_chosen',
              'override_reason', 'charge_code_id', 'tax_code_id', 'repair_category_id', 'wash_scope', 'wash_type',
          ]);
    }

    /** How many and the size of one; a record from before sizes holds one figure. */
    private function sizeRow(?string $unit, ?int $repeats, $size, $quantity): array
    {
        $unit   = MeasureUnit::convert(1, $unit, MeasureUnit::PIECES) !== null ? MeasureUnit::PIECES : $unit;
        $pieces = $unit === MeasureUnit::PIECES;

        return [
            'measure_unit' => $unit,
            'repeats' => $pieces && $quantity !== null ? max(1, (int) round((float) $quantity)) : ($size === null ? 1 : max(1, (int) $repeats)),
            'size'    => $pieces ? null : (float) ($size ?? $quantity),
        ];
    }
}
