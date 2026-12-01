<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\RepairCategory;
use App\Models\RepairInvoice;
use App\Services\Billing\RepairInvoiceException;
use App\Services\Billing\RepairInvoiceService;
use App\Services\CurrencyService;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Periodic (consolidated) repair billing — collect a customer's approved,
 * not-yet-billed repair lines over a date range into one invoice, optionally
 * filtered by repair category. Produces RepairInvoice records (shared with the
 * estimate-based path), so posting / IRD / numbering / screens are reused.
 *
 * The lines, tax and totals are RepairInvoiceService's, as on a single invoice.
 */
class RepairBillingController extends Controller
{
    public function __construct(private RepairInvoiceService $invoices)
    {
        $this->middleware('can:billing.repair.view')->only(['index', 'preview']);
        $this->middleware('can:billing.repair.create')->only(['create', 'store']);
        $this->middleware('can:billing.repair.edit')->only(['edit', 'update']);
    }

    /** List periodic (consolidated) repair invoices. */
    public function index(Request $request)
    {
        $query = RepairInvoice::periodic()->with('customer', 'billingParty');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }
        if ($request->filled('search')) {
            $s = $request->search;
            $query->where(fn ($q) => $q->where('invoice_no', 'like', "%{$s}%")
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$s}%")));
        }

        return view('billing.repair.index', [
            'invoices' => $query->orderByDesc('invoice_date')->orderByDesc('id')->paginate(20)->withQueryString(),
            'statuses' => ['draft', 'issued', 'paid', 'partially_paid', 'overdue', 'cancelled', 'void'],
        ]);
    }

    /** The periodic-billing selection form (parameters + AJAX preview). */
    public function create()
    {
        return view('billing.repair.create', [
            'customers'    => \App\Models\Customer::orderBy('name')->get(['id', 'name', 'code', 'billing_party_id', 'payment_terms']),
            'categories'   => RepairCategory::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'code']),
            'currencies'   => CurrencyService::activeCurrencyNames(),
            'baseCurrency' => CurrencyService::defaultCurrency(),
        ]);
    }

    /**
     * Resolve the eligible, unbilled repair lines for a customer in a period and
     * return them grouped by estimate (with work-order status) as JSON — the data
     * behind the periodic-billing selection screen.
     */
    public function preview(Request $request)
    {
        $v = $request->validate([
            'customer_id'       => 'required|exists:customers,id',
            'period_from'       => 'required|date',
            'period_to'         => 'required|date|after_or_equal:period_from',
            'period_basis'      => 'nullable|in:wo_completed,approved,estimate',
            'categories'        => 'nullable|array',
            'categories.*'      => 'integer',
            'only_completed_wo' => 'nullable|boolean',
            'invoice_currency'  => 'nullable|string|size:3',
            'exchange_rate'     => 'nullable|numeric|min:0.0001',
        ]);

        $basis    = $v['period_basis'] ?? 'wo_completed';
        $from     = Carbon::parse($v['period_from'])->startOfDay();
        $to       = Carbon::parse($v['period_to'])->endOfDay();
        $cats     = array_values(array_filter($v['categories'] ?? []));
        $onlyDone = (bool) ($v['only_completed_wo'] ?? false);
        $currency = strtoupper($v['invoice_currency'] ?? CurrencyService::defaultCurrency());

        // Rate shown in the preview (informational — line amounts are already in
        // the single invoice currency). Prefers the rate supplied by the form.
        $rate = $this->resolveExchangeRate($currency, $v['exchange_rate'] ?? null, null) ?? 0.0;

        $catNames  = RepairCategory::pluck('name', 'id');
        $customer  = Customer::findOrFail($v['customer_id']);

        // By the billed customer: the estimate itself can be another's.
        $estimates = Estimate::with([
                'customer:id,name',
                'lineItems' => fn ($q) => $q->billableTo($customer->id)->notInvoiced()
                    ->with('taxCode', 'workOrderLines.workOrder')->orderBy('line_no')->orderBy('id'),
            ])
            ->whereIn('id', $this->invoices->billable($customer->id)->select('estimate_id'))
            ->where('currency', $currency)   // single-currency invoices
            ->orderBy('id')
            ->get();

        $out = [];
        $gSub = $gSscl = $gVat = $gTotal = 0.0;

        foreach ($estimates as $est) {
            $due = $cats ? $est->lineItems->whereIn('repair_category_id', $cats) : $est->lineItems;

            // Only this customer's lines count: another's unfinished work is not theirs.
            $wo        = $this->workOrderSummary($due);
            $basisDate = $this->basisDate($est, $due, $basis);
            if (! $basisDate || $basisDate->lt($from) || $basisDate->gt($to) || ($onlyDone && ! $wo['ready'])) {
                continue;
            }

            $lines = [];
            $eSub = $eSscl = $eVat = 0.0;

            foreach ($due as $line) {
                $line->setRelation('estimate', $est);
                $f = $this->invoices->amounts($line, $customer);
                if ($f['amount'] <= 0) {
                    continue; // nothing to bill on this line
                }

                $eSub  += $f['amount'];
                $eSscl += $f['sscl'];
                $eVat  += $f['vat'];

                $lines[] = [
                    'estimate_line_item_id' => $line->id,
                    'repair_category_id'    => $line->repair_category_id,
                    'category'              => $catNames[$line->repair_category_id] ?? null,
                    'container_no'          => $est->container_no,
                    'description'           => $line->component ?: ($line->cedex_code ?: 'Repair item'),
                    'qty'                   => (float) ($line->qty ?? 1),
                    'unit_price'            => $f['amount'],
                    'line_amount'           => $f['amount'],
                    'sscl'                  => $f['sscl'],
                    'vat'                   => $f['vat'],
                    'gross'                 => $f['gross'],
                ];
            }

            if (empty($lines)) {
                continue; // fully billed or filtered out
            }

            $eGrand = round($eSub + $eSscl + $eVat, 2);
            $gSub += $eSub;
            $gSscl += $eSscl;
            $gVat += $eVat;
            $gTotal += $eGrand;

            $out[] = [
                'estimate_id'  => $est->id,
                'estimate_no'  => $est->estimate_no,
                'container_no' => $est->container_no,
                'estimate_customer' => (int) $est->customer_id === $customer->id ? null : $est->customer?->name,
                'wo_status'    => $wo['label'],
                'ready'        => $wo['ready'],
                'basis_date'   => $basisDate->toDateString(),
                'lines'        => $lines,
                'subtotal'     => round($eSub, 2),
                'sscl'         => round($eSscl, 2),
                'vat'          => round($eVat, 2),
                'grand_total'  => $eGrand,
            ];
        }

        return response()->json([
            'currency'      => $currency,
            'exchange_rate' => $rate,
            'estimates'     => $out,
            'totals'        => [
                'estimates'   => count($out),
                'subtotal'    => round($gSub, 2),
                'sscl'        => round($gSscl, 2),
                'vat'         => round($gVat, 2),
                'grand_total' => round($gTotal, 2),
            ],
        ]);
    }

    /** Edit screen for a draft periodic invoice — adjust its lines + header. */
    public function edit(RepairInvoice $invoice)
    {
        abort_unless($invoice->billing_mode === 'periodic', 404);
        if ($invoice->status !== 'draft') {
            return redirect()->route('repair-invoices.show', $invoice)->with('error', 'Only draft invoices can be edited.');
        }

        $invoice->load(['customer', 'billingParty', 'lines.repairCategory', 'lines.estimateLineItem.estimate']);

        return view('billing.repair.edit', [
            'invoice'    => $invoice,
            'customers'  => \App\Models\Customer::orderBy('name')->get(['id', 'name', 'code']),
            'categories' => RepairCategory::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get(['id', 'name', 'code']),
        ]);
    }

    /**
     * Rebuild a draft periodic invoice from the final selected line set (kept +
     * newly added) and update its header. Lines billed on OTHER live invoices are
     * rejected; this invoice's own lines are re-selectable.
     */
    public function update(Request $request, RepairInvoice $invoice)
    {
        abort_unless($invoice->billing_mode === 'periodic', 404);
        if ($invoice->status !== 'draft') {
            return redirect()->route('repair-invoices.show', $invoice)->with('error', 'Only draft invoices can be edited.');
        }

        $v = $request->validate([
            'invoice_date'      => 'required|date',
            'billing_party_id'  => 'nullable|exists:customers,id',
            'period_from'       => 'nullable|date',
            'period_to'         => 'nullable|date',
            'notes'             => 'nullable|string|max:500',
            'line_item_ids'     => 'required|array|min:1',
            'line_item_ids.*'   => 'integer',
        ]);

        try {
            $invoice = $this->invoices->replaceLines($invoice, $v['line_item_ids'], [
                'invoice_date'        => $v['invoice_date'],
                'billing_party_id'    => $v['billing_party_id'] ?? null,
                'billing_period_from' => $v['period_from'] ?? $invoice->billing_period_from,
                'billing_period_to'   => $v['period_to'] ?? $invoice->billing_period_to,
                'notes'               => $v['notes'] ?? null,
            ]);
        } catch (RepairInvoiceException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('repair-invoices.show', $invoice)
            ->with('success', "Periodic repair invoice {$invoice->invoice_no} updated (" . $invoice->lines()->count() . ' line(s)).');
    }

    /**
     * Persist the selected estimate lines as a draft periodic RepairInvoice.
     * Re-fetches every line from the DB (never trusts client amounts), re-checks
     * it is still unbilled and matches the customer/currency, and re-derives all
     * totals server-side.
     */
    public function store(Request $request)
    {
        $v = $request->validate([
            'customer_id'       => 'required|exists:customers,id',
            'billing_party_id'  => 'nullable|exists:customers,id',
            'invoice_date'      => 'required|date',
            'invoice_currency'  => 'required|string|size:3',
            'exchange_rate'     => 'nullable|numeric|min:0.0001',
            'period_basis'      => 'nullable|in:wo_completed,approved,estimate',
            'period_from'       => 'nullable|date',
            'period_to'         => 'nullable|date',
            'bill_categories'   => 'nullable|array',
            'bill_categories.*' => 'integer',
            'line_item_ids'     => 'required|array|min:1',
            'line_item_ids.*'   => 'integer',
        ]);

        $currency = strtoupper($v['invoice_currency']);

        // Honor the rate shown/entered on the form (auto-loaded from the FX master,
        // overridable). Base currency is always 1; a foreign currency needs a
        // positive rate — fall back to the configured rate at the invoice date.
        $rate = $this->resolveExchangeRate($currency, $v['exchange_rate'] ?? null, $v['invoice_date']);
        if ($rate === null) {
            return back()->withInput()->with('error',
                "A valid {$currency} → " . CurrencyService::defaultCurrency() . ' exchange rate is required.');
        }

        try {
            $invoice = $this->invoices->consolidated(Customer::findOrFail($v['customer_id']), $v['line_item_ids'], $currency, $rate, [
                'billing_party_id'    => $v['billing_party_id'] ?? null,
                'invoice_date'        => $v['invoice_date'],
                'period_basis'        => $v['period_basis'] ?? null,
                'billing_period_from' => $v['period_from'] ?? null,
                'billing_period_to'   => $v['period_to'] ?? null,
                'bill_categories'     => $v['bill_categories'] ?? null,
            ]);
        } catch (RepairInvoiceException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        return redirect()->route('repair-invoices.show', $invoice)
            ->with('success', "Periodic repair invoice {$invoice->invoice_no} created with " . $invoice->lines()->count() . ' line(s).');
    }

    /** The date that places these lines in the billing period, per the basis. */
    private function basisDate(Estimate $est, Collection $lines, string $basis): ?Carbon
    {
        $estDate = $est->estimate_date ? Carbon::parse($est->estimate_date) : null;
        $appDate = $est->approved_date ? Carbon::parse($est->approved_date) : null;
        $woDate  = fn () => $this->liveWorkOrders($lines)->pluck('completed_date')->filter()->max();

        return match ($basis) {
            'estimate' => $estDate,
            'approved' => $appDate ?? $estDate,
            default    => ($done = $woDate()) ? Carbon::parse($done) : ($appDate ?? $estDate),
        };
    }

    private function liveWorkOrders(Collection $lines): Collection
    {
        return $lines->flatMap->workOrderLines->pluck('workOrder')->filter()->where('status', '!=', 'cancelled');
    }

    /** A short work-order status summary of these lines + a "ready to bill" flag. */
    private function workOrderSummary(Collection $lines): array
    {
        $statuses = $this->liveWorkOrders($lines)->pluck('status');
        if ($statuses->isEmpty()) {
            return ['label' => 'No work order', 'ready' => false];
        }

        $covered = $lines->every(fn ($line) => $this->liveWorkOrders(collect([$line]))->isNotEmpty());
        $done    = $statuses->every(fn ($s) => in_array($s, ['completed', 'closed'], true));
        $label   = match (true) {
            $covered && $done                   => 'Completed',
            $done                               => 'Some lines have no work order',
            $statuses->contains('in_progress')  => 'In progress',
            $statuses->contains('on_hold')      => 'On hold',
            default                             => 'Pending',
        };

        return ['label' => $label, 'ready' => $covered && $done];
    }

    /**
     * Resolve the invoice→base exchange rate. Base currency is always 1; a foreign
     * currency uses the supplied rate when positive, else the configured rate at
     * the given date. Returns null when a foreign currency has no usable rate.
     */
    private function resolveExchangeRate(string $currency, $supplied, ?string $date): ?float
    {
        if (strtoupper($currency) === strtoupper((string) CurrencyService::defaultCurrency())) {
            return 1.0;
        }

        $rate = (float) ($supplied ?? 0);
        if ($rate > 0) {
            return $rate;
        }

        try {
            return CurrencyService::resolveRateOrFail($currency, $date ?: now()->toDateString());
        } catch (\InvalidArgumentException $e) {
            return null;
        }
    }
}
