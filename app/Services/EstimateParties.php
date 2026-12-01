<?php

namespace App\Services;

use App\Models\Container;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\MrCode;
use App\Models\Survey;
use App\Models\YardJob;
use Illuminate\Support\Collection;

/**
 * Who is billed for each responsible party on an estimate
 * (docs/estimate-iicl-plan.md, decision 5 and section 17).
 *
 *   D (depot)   the yard's own cost: no customer, no tax
 *   U (user)    proposed: the estimate's customer, so the renter on a
 *               rental return (GateMovement::holdingParty())
 *   O (owner)   proposed: the owner on the container profile (Rule 8), else
 *               the visit's customer (Rule 1)
 *   the rest    chosen by hand, the yard's own codes (Cargo Damage, Unknown,
 *               Not Applicable) included
 *
 * A proposal can always be changed. A code never decides by itself who pays:
 * the customer is kept on each line (bill_to_customer_id), one per party.
 */
class EstimateParties
{
    public const DEPOT = 'D';

    /**
     * @return array<string, array{customer_id: int, why: string}> by responsibility code
     */
    public function proposals(Container $container, ?Customer $customer, ?Survey $survey, ?YardJob $job = null): array
    {
        $out = [];
        if ($customer && ! InternalPartyService::isInternal($customer)) {
            $out['U'] = ['customer_id' => $customer->id, 'why' => $survey ? "the survey's customer" : "the estimate's customer"];
        }

        $visit = ($job ?? $survey?->yardJob)?->rootJob()?->customer_id;
        [$owner, $why] = $container->owner_customer_id
            ? [$container->owner_customer_id, 'the owner on the container profile']
            : [$visit ?? $customer?->id, $visit ? "the visit's customer: the container has no owner recorded" : "the estimate's customer: the container has no owner recorded"];
        // A box the yard owns: the yard is never billed (use D).
        if ($owner && ! InternalPartyService::isInternal(Customer::find($owner))) {
            $out['O'] = ['customer_id' => (int) $owner, 'why' => $why];
        }

        return $out;
    }

    /** The customers already chosen on an estimate, by responsibility code id. */
    public function chosenOn(?Estimate $estimate): array
    {
        return $estimate
            ? $estimate->lineItems()->whereNotNull('responsibility_code_id')->where('is_yard_cost', false)
                ->whereNotNull('bill_to_customer_id')->pluck('bill_to_customer_id', 'responsibility_code_id')->all()
            : [];
    }

    /**
     * Put the billed customer on each row. Anything the row itself says is
     * ignored: the customer is chosen once for each party.
     *
     * @param  list<array>  $rows
     * @param  array<int|string, int|string|null>  $chosen  by responsibility code id; a blank means none
     * @return list<array>
     */
    public function assign(array $rows, array $chosen, array $proposals): array
    {
        $codes = $this->codes($rows);

        return array_map(function (array $row) use ($chosen, $proposals, $codes) {
            $id   = (int) ($row['responsibility_code_id'] ?? 0);
            $code = $codes->get($id)?->code;
            $yard = $code === self::DEPOT;
            $payer = match (true) {
                $yard || ! $code => null,
                array_key_exists($id, $chosen) => (int) $chosen[$id] ?: null,
                default => $proposals[$code]['customer_id'] ?? null,
            };

            return ['is_yard_cost' => $yard, 'bill_to_customer_id' => $payer] + $row;
        }, $rows);
    }

    /**
     * Each party on the lines, with who is billed and how much, for the
     * estimator.
     *
     * @param  list<array>  $lines  priced line attributes (EstimatePricing)
     * @return list<array>
     */
    public function summary(array $lines, array $proposals, bool $taxable): array
    {
        $codes     = $this->codes($lines);
        $customers = Customer::whereIn('id', array_filter(array_column($lines, 'bill_to_customer_id')))
            ->get(['id', 'name', 'tax_exempt'])->keyBy('id');
        $sum = fn (Collection $group, string $key) => round($group->sum(fn ($line) => (float) $line[$key]), 2);

        return collect($lines)->filter(fn ($line) => $codes->has($line['responsibility_code_id'] ?? 0))
            ->groupBy('responsibility_code_id')
            ->map(function (Collection $group, $id) use ($codes, $customers, $proposals, $taxable, $sum) {
                $code  = $codes[$id];
                $first = $group->first();
                $payer = $customers->get($first['bill_to_customer_id'] ?? 0);
                $proposed = $proposals[$code->code] ?? null;
                $tax = $sum($group, 'tax1_amount') + $sum($group, 'tax2_amount');

                return [
                    'id'          => $code->id,
                    'code'        => $code->code,
                    'name'        => $code->name,
                    'sort'        => $code->sort_order,
                    'yard_cost'   => (bool) $first['is_yard_cost'],
                    'customer_id' => $payer?->id,
                    'customer'    => $payer?->name,
                    'why'         => implode(' · ', array_filter([
                        $payer && $proposed && $proposed['customer_id'] === $payer->id ? $proposed['why'] : null,
                        $payer?->tax_exempt ? 'Tax-exempt: no tax' : null,
                    ])) ?: null,
                    'lines'       => $group->count(),
                    'labour'      => $sum($group, 'labor_amount'),
                    'material'    => $sum($group, 'material_amount'),
                    'tax'         => round($tax, 2),
                    'total'       => $sum($group, 'gross_amount'),
                    'warning'     => match (true) {
                        ! $payer => null,
                        ! $payer->tax_exempt && ! $taxable => "{$payer->name} is not tax-exempt. Set Tax Applicable to Yes: tax-exempt customers are still not charged any.",
                        default => null,
                    },
                ];
            })->sortBy('sort')->values()->all();
    }

    private function codes(array $rows): Collection
    {
        return MrCode::ofType(MrCode::TYPE_RESPONSIBILITY)
            ->whereIn('id', array_unique(array_filter(array_column($rows, 'responsibility_code_id'))))->get()->keyBy('id');
    }
}
