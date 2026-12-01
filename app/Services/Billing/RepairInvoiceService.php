<?php

namespace App\Services\Billing;

use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateAuthorisation;
use App\Models\EstimateLineItem;
use App\Models\RepairInvoice;
use App\Services\CurrencyService;
use App\Services\Finance\PaymentTermsHelper;
use App\Services\JobResolver;
use App\Services\NumberSequenceService;
use App\Support\MeasureUnit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Makes repair invoices (docs/estimate-iicl-plan.md, section 18), for one
 * estimate or consolidated. Both take their lines, tax, totals and records
 * from here, so they cannot disagree.
 *
 * An invoice is one billed customer's: only lines they approved, at the
 * amount they approved, with their own tax status and payment terms. The
 * yard's own cost is never invoiced. The estimates are locked and the lines
 * read again when it is saved, so a line cannot be invoiced twice, nor while
 * its estimate is being revised.
 */
class RepairInvoiceService
{
    /** What this customer can still be invoiced for ($exceptInvoiceId: one being edited). */
    public function billable(int $customerId, ?int $exceptInvoiceId = null): Builder
    {
        return EstimateLineItem::query()->billableTo($customerId)->notInvoiced($exceptInvoiceId);
    }

    /**
     * What is waiting to be invoiced: one row for each estimate and customer.
     *
     * @return Collection<int, array{key: string, estimate: Estimate, customer: Customer, lines: int, total: float}>
     */
    public function waiting(?Estimate $estimate = null): Collection
    {
        return EstimateLineItem::query()->clearedForRepair()->where('is_yard_cost', false)->notInvoiced()
            ->when($estimate, fn ($q) => $q->where('estimate_id', $estimate->id))
            ->with('estimate.customer', 'billTo', 'taxCode')->get()
            ->groupBy(fn (EstimateLineItem $line) => $line->estimate_id . ':' . $line->partyKey())
            ->map(function (Collection $lines, string $key) {
                $first    = $lines->first();
                $customer = $first->billTo ?? $first->estimate->customer;

                return [
                    'key'      => $key,
                    'estimate' => $first->estimate,
                    'customer' => $customer,
                    'lines'    => $lines->count(),
                    'total'    => $customer ? round($lines->sum(fn ($line) => $this->amounts($line, $customer)['gross']), 2) : 0.0,
                ];
            })
            // Lines charged at nothing are no invoice on their own.
            ->filter(fn (array $row) => $row['customer'] && $row['total'] > 0)
            ->sortByDesc(fn (array $row) => $row['estimate']->id)->values();
    }

    /**
     * One line's amounts: what the customer approved, with today's rates of
     * its tax code. SSCL is on the net amount and VAT on net + SSCL.
     *
     * @return array{amount: float, sscl: float, vat: float, gross: float, t1: float, t2: float}
     */
    public function amounts(EstimateLineItem $line, Customer $customer): array
    {
        $amount = $line->billableAmount();
        $taxed  = $this->taxed($line->estimate, $customer);
        $t1     = $taxed ? (float) ($line->taxCode?->tax1_rate ?? 0) : 0.0;
        $t2     = $taxed ? (float) ($line->taxCode?->tax2_rate ?? 0) : 0.0;
        $sscl   = round($amount * $t1 / 100, 2);
        $vat    = round(($amount + $sscl) * $t2 / 100, 2);

        return ['amount' => $amount, 'sscl' => $sscl, 'vat' => $vat, 'gross' => round($amount + $sscl + $vat, 2), 't1' => $t1, 't2' => $t2];
    }

    /** A tax-exempt customer is never charged tax, whoever else is billed on the estimate. */
    private function taxed(Estimate $estimate, Customer $customer): bool
    {
        return (bool) ($estimate->tax_applicable ?? true) && ! $customer->tax_exempt;
    }

    // ── Making and changing an invoice ──────────────────────────────────────

    /**
     * Everything one customer can still be invoiced for on one estimate.
     *
     * @return array{0: RepairInvoice, 1: list<string>} the invoice, and what to check
     */
    public function forEstimate(Estimate $estimate, Customer $customer, ?string $notes = null): array
    {
        return DB::transaction(function () use ($estimate, $customer, $notes) {
            $estimate = $this->lock([$estimate->id])->first();
            if (! $estimate || ! in_array($estimate->status, Estimate::REPAIRABLE_STATUSES, true)) {
                throw new RepairInvoiceException('Only approved estimates can generate repair invoices.');
            }

            $lines = $this->read($this->billable($customer->id)->where('estimate_id', $estimate->id));
            if ($lines->isEmpty()) {
                throw new RepairInvoiceException("This estimate has no approved line left to bill to {$customer->name}.");
            }

            // In the estimate's currency, at today's rate: never assumed to be 1.
            $currency = strtoupper((string) ($estimate->currency ?: CurrencyService::defaultCurrency()));
            $rate     = CurrencyService::resolveRateOrFail($currency, now()->toDateString());

            [$records, $totals] = $this->build($lines, $customer);
            if ($totals['grand_total'] <= 0) {
                throw new RepairInvoiceException("Nothing is charged to {$customer->name} on the lines left on this estimate, so there is nothing to invoice.");
            }

            $invoice = RepairInvoice::create($totals + [
                'invoice_no'     => app(NumberSequenceService::class)->generate('repair_invoice'),
                'billing_mode'   => 'estimate',
                'estimate_id'    => $estimate->id,
                'yard_job_id'    => $records[0]['yard_job_id'],
                'container_id'   => $estimate->container_id,
                'container_no'   => $estimate->container_no,
                'customer_id'    => $customer->id,
                'invoice_date'   => now()->toDateString(),
                'due_date'       => $this->dueDate($customer->id, now()),
                'currency'       => $currency,
                'exchange_rate'  => $rate,
                'tax_applicable' => $this->taxed($estimate, $customer),
                'status'         => 'draft',
                'amount_paid'    => 0,
                'notes'          => $notes,
                'created_by'     => auth()->id(),
            ]);
            $invoice->lines()->createMany($records);

            return [$invoice, $this->toCheck($lines, $customer, $totals, $currency)];
        });
    }

    /**
     * One customer's chosen lines from any number of estimates. Lines that
     * are not theirs to be billed, or are in another currency, are left out.
     */
    public function consolidated(Customer $customer, array $lineIds, string $currency, float $rate, array $header): RepairInvoice
    {
        return DB::transaction(function () use ($customer, $lineIds, $currency, $rate, $header) {
            [$records, $totals] = $this->chosen($customer, $lineIds, $currency);

            $invoice = RepairInvoice::create($totals + $header + [
                'invoice_no'     => app(NumberSequenceService::class)->generate('repair_invoice'),
                'billing_mode'   => 'periodic',
                'estimate_id'    => null,
                'customer_id'    => $customer->id,
                'due_date'       => $this->dueDate(($header['billing_party_id'] ?? null) ?: $customer->id, $header['invoice_date']),
                'currency'       => $currency,
                'exchange_rate'  => $rate,
                'tax_applicable' => $totals['tax_amount'] > 0,
                'status'         => 'draft',
                'created_by'     => auth()->id(),
            ]);
            $invoice->lines()->createMany($records);

            return $invoice;
        });
    }

    /** Replace a draft consolidated invoice's lines. Its own lines can be chosen again. */
    public function replaceLines(RepairInvoice $invoice, array $lineIds, array $header): RepairInvoice
    {
        return DB::transaction(function () use ($invoice, $lineIds, $header) {
            $this->lockEstimatesOf($lineIds);
            $invoice = RepairInvoice::with('customer')->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->status !== 'draft') {
                throw new RepairInvoiceException('Only draft invoices can be edited.');
            }
            [$records, $totals] = $this->chosen($invoice->customer, $lineIds, strtoupper((string) $invoice->currency), $invoice->id);

            $invoice->lines()->delete();
            $invoice->lines()->createMany($records);
            $invoice->update($totals + $header + [
                'due_date'       => $this->dueDate(($header['billing_party_id'] ?? null) ?: $invoice->customer_id, $header['invoice_date']),
                'tax_applicable' => $totals['tax_amount'] > 0,
            ]);

            return $invoice;
        });
    }

    /** The authorisation numbers as they are now: staff can correct one until the invoice is issued. */
    public function refreshAuthorisations(RepairInvoice $invoice): void
    {
        $lines   = $invoice->lines()->with('estimateLineItem.estimate')->get()->filter(fn ($line) => $line->estimateLineItem?->estimate);
        $numbers = $this->authorisations($lines->map(fn ($line) => $line->estimateLineItem->estimate), (int) $invoice->customer_id);
        foreach ($lines as $line) {
            $line->update(['authorisation_no' => $numbers[$line->estimateLineItem->estimate_id] ?? null]);
        }
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /** @return array{0: list<array>, 1: array} */
    private function chosen(Customer $customer, array $lineIds, string $currency, ?int $exceptInvoiceId = null): array
    {
        $this->lockEstimatesOf($lineIds);
        $lines = $this->read($this->billable($customer->id, $exceptInvoiceId)->whereIn('id', $lineIds))
            ->filter(fn ($line) => strtoupper((string) $line->estimate->currency) === $currency);
        if ($lines->isEmpty()) {
            throw new RepairInvoiceException('None of the selected lines are billable (already billed, or not matching the customer/currency).');
        }

        $charged = $lines->filter(fn ($line) => $line->billableAmount() > 0);
        if ($charged->isEmpty()) {
            throw new RepairInvoiceException('The selected lines have no billable amount.');
        }

        return $this->build($charged, $customer);
    }

    private function read(Builder $query): Collection
    {
        return $query->with('estimate', 'taxCode')->orderBy('estimate_id')->orderBy('line_no')->orderBy('id')->get();
    }

    /** The lock comes first in the transaction, so what is read after it is current. */
    private function lockEstimatesOf(array $lineIds): void
    {
        $this->lock(EstimateLineItem::whereIn('id', $lineIds)->lockForUpdate()->pluck('estimate_id')->unique()->all());
    }

    /** Always in the same order, so two invoices cannot wait for each other. */
    private function lock(array $estimateIds): Collection
    {
        return Estimate::whereIn('id', $estimateIds)->orderBy('id')->lockForUpdate()->get();
    }

    /** @return array{0: list<array>, 1: array} the line records and the header totals */
    private function build(Collection $lines, Customer $customer): array
    {
        $estimates = $lines->pluck('estimate')->unique('id');
        $numbers   = $this->authorisations($estimates, $customer->id);
        $jobs      = $estimates->mapWithKeys(fn (Estimate $e) => [$e->id => $e->yard_job_id ?: JobResolver::forEstimate($e->id)]);

        $records = $lines->map(function (EstimateLineItem $line) use ($customer, $numbers, $jobs) {
            $f = $this->amounts($line, $customer);

            return [
                'estimate_line_item_id' => $line->id,
                'yard_job_id'      => $jobs[$line->estimate_id],
                'container_id'     => $line->estimate->container_id,
                'container_no'     => $line->estimate->container_no,
                'description'      => $this->description($line),
                'authorisation_no' => $numbers[$line->estimate_id] ?? null,
                // The price is for the whole repair and its size is in the
                // description, so quantity x unit price is always the amount.
                'qty'              => 1,
                'measure_unit'     => null,
                'unit_price'       => $f['amount'],
                'line_amount'      => $f['amount'],
                'tax_percentage'   => $f['t1'] + $f['t2'],
                'tax1_rate'        => $f['t1'],
                'tax2_rate'        => $f['t2'],
                'tax1_amount'      => $f['sscl'],
                'tax2_amount'      => $f['vat'],
                'gross_amount'     => $f['gross'],
            ] + $line->only([
                'repair_category_id', 'location_code_id', 'location_cedex', 'component_code_id', 'damage_code_id',
                'repair_code_id', 'charge_code_id', 'tax_code_id', 'washing_tariff_id', 'wash_scope', 'cedex_code',
            ]);
        })->values()->all();

        $sum      = fn (string $key) => round(array_sum(array_column($records, $key)), 2);
        $subtotal = $sum('line_amount');
        $tax      = round($sum('tax1_amount') + $sum('tax2_amount'), 2);
        $total    = round($subtotal + $tax, 2);

        return [$records, [
            'subtotal'       => $subtotal,
            'sscl_total'     => $sum('tax1_amount'),
            'vat_total'      => $sum('tax2_amount'),
            'tax_percentage' => $subtotal > 0 ? round($tax / $subtotal * 100, 4) : 0,
            'tax_amount'     => $tax,
            'grand_total'    => $total,
            'balance_due'    => $total,
        ]];
    }

    /** What was repaired, with its size unless it is one piece. */
    private function description(EstimateLineItem $line): string
    {
        $onePiece = in_array($line->measure_unit, [null, '', MeasureUnit::PIECES], true) && (float) ($line->qty ?? 1) === 1.0;
        $size     = $onePiece ? '' : ' · ' . $line->sizeLabel();

        return mb_substr($line->component ?: ($line->cedex_code ?: 'Repair work item'), 0, 255 - mb_strlen($size)) . $size;
    }

    /** @return array<int, ?string> this customer's number for the approved version, by estimate id */
    private function authorisations(Collection $estimates, int $customerId): array
    {
        $versions = $estimates->pluck('version_no', 'id');

        return EstimateAuthorisation::whereIn('estimate_id', $versions->keys())->where('customer_id', $customerId)->get()
            ->filter(fn ($auth) => (int) $auth->version_no === (int) $versions[$auth->estimate_id])
            ->pluck('number', 'estimate_id')->all();
    }

    private function dueDate(int $customerId, $from): string
    {
        $terms = Customer::whereKey($customerId)->value('payment_terms') ?? 'net30';

        return PaymentTermsHelper::dueDate($terms, Carbon::parse($from))->toDateString();
    }

    /** @return list<string> */
    private function toCheck(Collection $lines, Customer $customer, array $totals, string $currency): array
    {
        $notes = [];
        $free  = $lines->filter(fn ($line) => $line->billableAmount() <= 0);
        if ($free->isNotEmpty()) {
            $notes[] = $free->count() . ' repair line(s) have a zero amount ('
                . $free->take(5)->map(fn ($line) => $line->cedex_code ?: ($line->component ?? 'item'))->implode(', ')
                . ($free->count() > 5 ? ' +' . ($free->count() - 5) . ' more' : '') . ').';
        }

        // Lines from before tax was kept on them have nothing to compare.
        $approved = round($lines->sum(fn ($line) => (float) $line->gross_amount), 2);
        $known    = $lines->every(fn ($line) => (float) $line->gross_amount > 0 || $line->billableAmount() <= 0);
        if ($known && abs($approved - $totals['grand_total']) > 0.005) {
            $notes[] = "{$customer->name} approved {$currency} " . number_format($approved, 2) . ' with tax, but this invoice is '
                . "{$currency} " . number_format($totals['grand_total'], 2) . ', '
                . ($customer->tax_exempt ? 'because they are tax-exempt.' : 'because the tax has changed since. Check it before issuing.');
        }

        return $notes;
    }
}
