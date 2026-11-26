<?php

namespace App\Services;

use App\Models\ContainerHire;
use App\Models\Currency;
use App\Models\LessorOnHire;
use App\Services\Billing\HirePriorBilling;
use App\Services\Billing\HireTierPricing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The hire terms of one agreement (Rule 6.5): currency, rate tiers and the
 * part-period rule, written to the columns and the `hire_rate_tiers` table
 * that billing and the job P&L already read.
 *
 * One writer for both directions, because the two must be priced the same way
 * for the margin to mean anything: the lessor's terms on a lease-in, and each
 * customer's own terms on a rental sub job (Rule 6.6). The lessor's terms are
 * never copied to a rental.
 *
 * Terms may be entered with the agreement or later (D: rates are often agreed
 * after the box goes on hire). A lease's terms are locked once the lessor has
 * billed against it: the invoiced days were priced on them, and changing them
 * afterwards would silently change what those days cost.
 */
class HireTermsService
{
    /**
     * Normalise and validate submitted terms.
     *
     * Tiers are ordered as given. Each is monthly or daily with a rate above
     * zero; a count limits it, and only the last may be left open ("everything
     * after"). Blank rows are dropped.
     *
     * @param  array $data hire_currency?, partial_tier_rule?, tiers?: list<array{unit,rate,max_units}>
     * @return array{hire_currency: ?string, partial_tier_rule: string, tiers: list<array{unit:string,rate:float,max_units:?int}>}
     *
     * @throws ValidationException
     */
    public function normalise(array $data): array
    {
        $tiers = collect($data['tiers'] ?? [])
            ->filter(fn ($t) => is_array($t) && trim((string) ($t['rate'] ?? '')) !== '')
            ->values();

        $errors = [];

        foreach ($tiers as $i => $t) {
            $n = $i + 1;
            if (! in_array($t['unit'] ?? null, [HireTierPricing::UNIT_MONTHLY, HireTierPricing::UNIT_DAILY], true)) {
                $errors["tiers.{$i}.unit"] = "Rate {$n}: choose Monthly or Daily.";
            }
            if (! is_numeric($t['rate']) || (float) $t['rate'] <= 0) {
                $errors["tiers.{$i}.rate"] = "Rate {$n}: enter an amount above zero.";
            }
            $max = trim((string) ($t['max_units'] ?? ''));
            if ($max !== '' && (! ctype_digit($max) || (int) $max < 1)) {
                $errors["tiers.{$i}.max_units"] = "Rate {$n}: the count must be a whole number of 1 or more, or blank.";
            }
            if ($max === '' && $i < $tiers->count() - 1) {
                $errors["tiers.{$i}.max_units"] = "Rate {$n}: only the last rate can run open-ended. Give it a count.";
            }
        }

        $currency = strtoupper(trim((string) ($data['hire_currency'] ?? '')));
        if ($currency !== '' && ! Currency::where('code', $currency)->exists()) {
            $errors['hire_currency'] = "Unknown currency {$currency}.";
        }

        $rule = $data['partial_tier_rule'] ?? HireTierPricing::PARTIAL_DAILY_FALLBACK;
        if (! array_key_exists($rule, HireTierPricing::PARTIAL_RULES)) {
            $errors['partial_tier_rule'] = 'Choose how a part month is charged.';
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'hire_currency'     => $currency !== '' ? $currency : null,
            'partial_tier_rule' => $rule,
            'tiers'             => $tiers->map(fn ($t) => [
                'unit'      => $t['unit'],
                'rate'      => round((float) $t['rate'], 2),
                'max_units' => trim((string) ($t['max_units'] ?? '')) === '' ? null : (int) $t['max_units'],
            ])->all(),
        ];
    }

    /**
     * Why this agreement's terms cannot be changed now, or null.
     */
    public function lockReason(Model $hire): ?string
    {
        if ($hire instanceof LessorOnHire
            && HirePriorBilling::for([$hire->id])->amountBilled($hire->id) > 0) {
            return 'The lessor has already billed against this lease, so its terms are fixed. '
                . 'Correct them through a credit note and a new agreement if they were wrong.';
        }

        return null;
    }

    /**
     * Replace the agreement's terms.
     *
     * @param  LessorOnHire|ContainerHire $hire
     * @throws ValidationException
     */
    public function save(Model $hire, array $data, int $userId): void
    {
        if ($reason = $this->lockReason($hire)) {
            throw ValidationException::withMessages(['tiers' => $reason]);
        }

        $terms = $this->normalise($data);

        DB::transaction(function () use ($hire, $terms, $userId) {
            $hire->update([
                'hire_currency'     => $terms['hire_currency'],
                'partial_tier_rule' => $terms['partial_tier_rule'],
            ]);

            $hire->rateTiers()->delete();

            foreach ($terms['tiers'] as $i => $t) {
                $hire->rateTiers()->create($t + [
                    'sequence'   => $i + 1,
                    'created_by' => $userId,
                    'updated_by' => $userId,
                ]);
            }
        });

        $hire->unsetRelation('rateTiers');
    }

    /**
     * What a number of days would cost on these terms: the preview on the
     * form, through the same pricing billing uses.
     */
    public function preview(array $data, int $days): array
    {
        $terms  = $this->normalise($data);
        $result = HireTierPricing::price(
            $days,
            $terms['tiers'],
            $terms['partial_tier_rule'],
            ContainerHire::hireMonthDays(),
        );

        return [
            'days'     => $days,
            'currency' => $terms['hire_currency'] ?? CurrencyService::defaultCurrency(),
            'total'    => round($result['total'], 2),
            'describe' => HireTierPricing::describe($result),
            'unpriced' => $result['unpriced_days'],
            'warnings' => $result['warnings'],
        ];
    }
}
