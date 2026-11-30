<?php

namespace App\Http\Requests\Concerns;

use App\Models\EstimateLineItem;
use Illuminate\Validation\Validator;

/** Checks shared by saving a new estimate and editing one (docs/estimate-iicl-plan.md, R0). */
trait ChecksEstimateLines
{
    /**
     * A line priced by a breakdown must add up: labour + material + ancillary
     * is the line total, and so is qty × unit price. They were saved side by
     * side unchecked, so an estimate could be approved at one amount and
     * invoiced at the other.
     */
    protected function checkBreakdowns(Validator $validator): void
    {
        foreach ($this->lineRows() as $i => $line) {
            $breakdown = round((float) ($line['labor_amount'] ?? 0) + (float) ($line['material_amount'] ?? 0)
                + (float) ($line['ancillary_amount'] ?? 0), 2);
            if (abs($breakdown) < 0.005) {
                continue;   // priced by hand: there is no breakdown to agree with
            }

            $qty   = (float) ($line['qty'] ?? 0);
            $total = round($qty * (float) ($line['unit_price'] ?? 0), 2);
            // The unit price is total ÷ qty kept to 4 decimals; allow for that rounding.
            if (abs($total - $breakdown) > 0.011 + $qty * 0.00005) {
                $validator->errors()->add("line_items.{$i}.unit_price", sprintf(
                    '%s: quantity x unit price is %s but its breakdown adds up to %s. Change the price in the breakdown.',
                    ($line['component'] ?? null) ?: 'Line ' . ((int) $i + 1),
                    number_format($total, 2), number_format($breakdown, 2)
                ));
            }
        }
    }

    /**
     * A damage (or a survey's wash) approved on another estimate cannot be
     * charged again. After a part approval the other lines go on a new
     * estimate of the same survey, which would otherwise offer all of them.
     */
    protected function checkNotAlreadyApproved(Validator $validator, ?int $surveyId, ?int $exceptEstimateId = null): void
    {
        $rows    = $this->lineRows();
        $damages = EstimateLineItem::approvedDamageIds(array_filter(array_column($rows, 'damage_id')), $exceptEstimateId);
        $washes  = $surveyId ? EstimateLineItem::approvedWashScopes($surveyId, $exceptEstimateId) : [];

        foreach ($rows as $i => $line) {
            $taken = (! empty($line['damage_id']) && in_array((int) $line['damage_id'], $damages, true))
                || (! empty($line['wash_scope']) && in_array($line['wash_scope'], $washes, true));
            if ($taken) {
                $validator->errors()->add("line_items.{$i}.component", sprintf(
                    '%s is already approved on another estimate for this survey. Remove the line.',
                    ($line['component'] ?? null) ?: 'Line ' . ((int) $i + 1)
                ));
            }
        }
    }

    /** @return array<int|string, array<string, mixed>> */
    private function lineRows(): array
    {
        return array_filter((array) $this->input('line_items', []), 'is_array');
    }
}
