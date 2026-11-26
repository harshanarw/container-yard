<?php

namespace App\Traits;

use App\Models\CompanySetting;
use App\Models\HireRateTier;
use App\Services\Billing\HireTierPricing;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A hire agreement that is priced in tiers.
 *
 * Shared by both directions deliberately. What the shipping line charges the
 * yard ({@see \App\Models\LessorOnHire}, AP) and what the yard charges its
 * customer ({@see \App\Models\ContainerHire}, AR) have the same shape, so the
 * margin is one `priceFor()` minus the other. Two separate implementations
 * would eventually price the same 37 days two different ways, and the margin
 * would be the difference between two bugs.
 */
trait HasHireRateTiers
{
    public function rateTiers(): MorphMany
    {
        return $this->morphMany(HireRateTier::class, 'hireable')->orderBy('sequence');
    }

    /**
     * What this agreement charges for a given number of days.
     *
     * Days in, money out. Deliberately takes a day count rather than two dates:
     * *which* days are being billed is a separate question — an interim bill
     * covers part of a hire, and {@see \App\Services\Billing\DateWindow} and the
     * prior-billing check decide that. Mixing the two would make this untestable
     * as arithmetic.
     *
     * @return array{segments: array, total: float, priced_days: int, unpriced_days: int, warnings: array}
     */
    public function priceFor(int $days): array
    {
        return HireTierPricing::price(
            $days,
            $this->rateTiers->map->toPricingArray()->all(),
            $this->partial_tier_rule ?? HireTierPricing::PARTIAL_DAILY_FALLBACK,
            static::hireMonthDays(),
        );
    }

    /** The currency this agreement is written in. */
    public function hireCurrency(): string
    {
        return $this->hire_currency ?: CompanySetting::baseCurrency();
    }

    /** True once the agreement can actually produce a bill. */
    public function hasRates(): bool
    {
        return $this->rateTiers()->exists();
    }

    /**
     * Days on hire as of a date, counting the on-hire day. An active hire runs
     * to $asOf (today); a closed one stops at its off-hire date; a cancelled
     * one has none.
     */
    public function hireDays(?\Carbon\Carbon $asOf = null): int
    {
        if ($this->status === 'cancelled' || ! $this->on_hire_date) {
            return 0;
        }

        $asOf  = ($asOf ?? \Carbon\Carbon::today())->copy()->startOfDay();
        $start = $this->on_hire_date->copy()->startOfDay();
        $end   = ($this->off_hire_date ?? $asOf)->copy()->startOfDay();

        // Never into the future (guards a future-dated off-hire too).
        if ($end->gt($asOf)) {
            $end = $asOf;
        }

        return $end->lt($start) ? 0 : (int) $start->diffInDays($end) + 1;
    }

    /**
     * What this agreement has run up so far and not yet been invoiced, from its
     * hire terms: the price of the days to date, through the same tiers billing
     * uses, less what has already been billed. Stated in the hire currency and
     * converted to the base currency at today's exchange rate, because the P&L
     * is kept in the base currency and an estimate is what this is.
     *
     * @param  float $billed  already invoiced on this agreement, in its currency
     * @return array{has_terms: bool, days: int, currency: string, base: string,
     *               total: float, billed: float, accrued: float,
     *               rate: ?float, rate_found: bool, accrued_base: float,
     *               describe: string, warnings: list<string>}
     */
    public function termsAccrual(?\Carbon\Carbon $asOf = null, float $billed = 0.0): array
    {
        $days     = $this->hireDays($asOf);
        $currency = $this->hireCurrency();
        $base     = CompanySetting::baseCurrency();
        $hasTerms = $this->rateTiers->isNotEmpty();
        $priced   = $hasTerms && $days > 0 ? $this->priceFor($days) : null;

        $total   = round((float) ($priced['total'] ?? 0), 2);
        $accrued = max(0.0, round($total - $billed, 2));

        $fx = \App\Services\CurrencyService::rateFor($currency);
        $rateFound = $currency === $base || (bool) $fx['found'];
        $rate      = $currency === $base ? 1.0 : ($fx['rate'] !== null ? (float) $fx['rate'] : null);

        $warnings = $priced['warnings'] ?? [];
        if (! $hasTerms) {
            $warnings[] = 'No hire terms: nothing can be priced until rates are entered.';
        }
        if (! $rateFound) {
            $warnings[] = "No exchange rate {$currency} → {$base}: the amount is not counted in {$base}. "
                . 'Add one under Finance → Exchange Rates.';
        }

        return [
            'has_terms'    => $hasTerms,
            'days'         => $days,
            'currency'     => $currency,
            'base'         => $base,
            'total'        => $total,
            'billed'       => round($billed, 2),
            'accrued'      => $accrued,
            'rate'         => $rate,
            'rate_found'   => $rateFound,
            'accrued_base' => $rateFound ? round($accrued * $rate, 2) : 0.0,
            'describe'     => $priced ? \App\Services\Billing\HireTierPricing::describe($priced) : '',
            'warnings'     => $warnings,
        ];
    }

    /** The terms in one line: "USD · 1 month(s) @ 150.00, then Daily @ 6.00". */
    public function termsSummary(): string
    {
        if ($this->rateTiers->isEmpty()) {
            return '';
        }

        return $this->hireCurrency() . ' · ' . $this->rateTiers->map->label()->implode(', then ');
    }

    /**
     * Days in a "month" for a monthly tier.
     *
     * A setting, not a constant: 30 days flat is the common convention and the
     * one the worked example implies, but a calendar month from the 15th runs
     * 31 days and some lessors count it that way.
     */
    public static function hireMonthDays(): int
    {
        return (int) (CompanySetting::current()->hire_month_days ?? 30) ?: 30;
    }
}
