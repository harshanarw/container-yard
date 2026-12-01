<?php

namespace App\Http\Controllers;

use App\Models\CompanySetting;
use App\Models\RepairInvoice;
use App\Services\Billing\RepairInvoiceException;
use App\Services\Billing\RepairInvoiceService;
use App\Services\IrdInvoiceNumberService;
use App\Services\NotificationService;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class RepairInvoiceController extends Controller
{
    public function __construct()
    {
        $this->middleware('can:billing.repair.view')->only(['index', 'show']);
        $this->middleware('can:billing.repair.create')->only(['create', 'store']);
        $this->middleware('can:billing.repair.edit')->only(['edit', 'update']);
        $this->middleware('can:billing.repair.delete')->only(['destroy', 'cancel']);
        $this->middleware('can:billing.repair.approve')->only(['issue', 'recordPayment']);
        $this->middleware('can:billing.repair.pdf')->only(['pdf', 'irdPrint']);
    }

    public function index(Request $request)
    {
        $query = RepairInvoice::with('estimate', 'container', 'customer', 'yardJob.jobType');

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('invoice_no', 'like', "%{$search}%")
                  ->orWhere('container_no', 'like', "%{$search}%")
                  ->orWhereHas('customer', fn($sq) => $sq->where('name', 'like', "%{$search}%"));
            });
        }

        $invoices = $query->orderByDesc('invoice_date')->paginate(20);

        return view('repair-invoices.index', [
            'invoices' => $invoices,
            'statuses' => ['draft', 'issued', 'paid', 'partially_paid', 'overdue', 'cancelled', 'void'],
        ]);
    }

    /** One invoice for each estimate and billed customer still to be invoiced. */
    public function create(Request $request, RepairInvoiceService $invoices)
    {
        $chosen = $request->filled('estimate_id') && $request->filled('customer_id')
            ? $request->integer('estimate_id') . ':' . $request->integer('customer_id') : null;

        return view('repair-invoices.create', ['waiting' => $invoices->waiting(), 'chosen' => $chosen]);
    }

    public function store(Request $request, RepairInvoiceService $invoices)
    {
        // The screen sends both together; without a customer it is the estimate's own.
        if (preg_match('/^(\d+):(\d+)$/', (string) $request->input('bill'), $m)) {
            $request->merge(['estimate_id' => $m[1], 'customer_id' => $m[2]]);
        }
        $data = $request->validate([
            'estimate_id' => 'required|exists:estimates,id',
            'customer_id' => 'nullable|exists:customers,id',
            'notes'       => 'nullable|string|max:500',
        ]);

        $estimate = \App\Models\Estimate::findOrFail($data['estimate_id']);
        if (! in_array($estimate->status, \App\Models\Estimate::REPAIRABLE_STATUSES, true)) {
            return back()->withErrors(['estimate_id' => 'Only approved estimates can generate repair invoices.'])->withInput();
        }

        try {
            [$invoice, $toCheck] = $invoices->forEstimate(
                $estimate,
                \App\Models\Customer::findOrFail($data['customer_id'] ?? $estimate->customer_id),
                $data['notes'] ?? null,
            );
        } catch (RepairInvoiceException | \InvalidArgumentException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        $redirect = redirect()->route('repair-invoices.show', $invoice)
            ->with('success', "Repair invoice {$invoice->invoice_no} created for {$invoice->customer->name}.");

        return $toCheck ? $redirect->with('warning', implode(' ', $toCheck)) : $redirect;
    }

    public function show(RepairInvoice $invoice)
    {
        $invoice->load([
            'estimate', 'workOrder', 'container', 'customer',
            'lines.estimateLineItem', 'lines.chargeCode', 'lines.taxCode',
            'createdBy', 'issuedBy',
        ]);

        return view('repair-invoices.show', [
            'invoice'      => $invoice,
            'canEdit'      => $invoice->status === 'draft',
            'canIssue'     => $invoice->status === 'draft',
            'canMarkPaid'  => in_array($invoice->status, ['issued', 'overdue', 'partially_paid']),
            'canCancel'    => in_array($invoice->status, ['draft', 'issued']),
            'canDelete'    => $invoice->status === 'draft',
        ]);
    }

    public function edit(RepairInvoice $invoice)
    {
        if ($invoice->status !== 'draft') {
            return redirect()->route('repair-invoices.show', $invoice)->with('error', 'Only draft invoices can be edited.');
        }

        // Periodic (consolidated) invoices span many estimates — they use the
        // dedicated line-selection editor.
        if ($invoice->billing_mode === 'periodic') {
            return redirect()->route('billing.repair.edit', $invoice);
        }

        return view('repair-invoices.edit', ['invoice' => $invoice]);
    }

    public function update(Request $request, RepairInvoice $invoice)
    {
        if ($invoice->status !== 'draft') {
            return redirect()->route('repair-invoices.show', $invoice)->with('error', 'Only draft invoices can be edited.');
        }

        $validated = $request->validate([
            'amount_paid'  => 'nullable|numeric|min:0|max:' . ($invoice->grand_total + 1000), // Allow overpayment
            'notes'        => 'nullable|string|max:500',
        ]);

        $invoice->update($validated);

        return redirect()->route('repair-invoices.show', $invoice)->with('success', 'Invoice updated.');
    }

    public function destroy(RepairInvoice $invoice)
    {
        if ($invoice->status !== 'draft') {
            return redirect()->route('repair-invoices.show', $invoice)->with('error', 'Only draft invoices can be deleted.');
        }

        $invoice_no = $invoice->invoice_no;
        $invoice->delete();

        return redirect()->route('repair-invoices.index')->with('success', "Invoice $invoice_no deleted.");
    }

    public function issue(Request $request, RepairInvoice $invoice, \App\Services\Finance\CreditService $credit, RepairInvoiceService $invoices)
    {
        if ($invoice->status !== 'draft') {
            return back()->with('error', 'Only draft invoices can be issued.');
        }

        $invoices->refreshAuthorisations($invoice);
        $irdNo = $invoice->ird_invoice_no
            ?? app(IrdInvoiceNumberService::class)->generate('repair', $invoice->invoice_date);

        $invoice->update([
            'status'         => 'issued',
            'issued_by'      => auth()->id(),
            'issued_at'      => now(),
            'ird_invoice_no' => $irdNo,
        ]);

        NotificationService::notifyAll(
            'Repair Invoice Issued - ' . $invoice->invoice_no,
            ($invoice->customer->name ?? 'Unknown') . ' · ' . $invoice->container_no . ' · ' . $invoice->currency . ' ' . number_format($invoice->grand_total, 2),
            'success',
            route('repair-invoices.show', $invoice)
        );

        $redirect = redirect()->route('repair-invoices.show', $invoice)->with('success', 'Invoice issued successfully.');
        if ($invoice->customer && ($warning = $credit->arOverLimitWarning($invoice->customer))) {
            $redirect->with('warning', $warning);
        }
        // Surface an auto-post failure last so it isn't lost — an unposted issued
        // invoice is the more important thing to flag than an AR-limit notice.
        if ($err = \App\Services\Finance\InvoicePostingService::lastFailure()) {
            $redirect->with('warning', 'Issued, but not yet posted to the ledger - ' . $err . ' Use “Retry posting” on the invoice once the cause is resolved.');
        }

        return $redirect;
    }

    public function recordPayment(Request $request, RepairInvoice $invoice)
    {
        if (!in_array($invoice->status, ['issued', 'overdue', 'partially_paid'])) {
            return back()->with('error', 'Cannot record payment for ' . $invoice->status . ' invoices.');
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:0.01|max:' . ($invoice->grand_total + 1000),
        ]);

        $newAmountPaid = $invoice->amount_paid + $validated['amount'];

        // Include AR allocations (receipts / credit notes applied to this invoice)
        // so the balance and status reflect every settlement source, not just
        // manual payments.
        $allocated = app(\App\Services\Finance\ArAllocationService::class)
            ->getAllocatedTotal('repair', $invoice->id);
        $settled    = $newAmountPaid + $allocated;
        $balanceDue = max(0, $invoice->grand_total - $settled);

        $newStatus = $settled >= round($invoice->grand_total - 0.005, 2) ? 'paid' : 'partially_paid';

        $invoice->update([
            'amount_paid'  => $newAmountPaid,
            'balance_due'  => $balanceDue,
            'status'       => $newStatus,
        ]);

        $paymentType = $newAmountPaid >= $invoice->grand_total ? 'success' : 'info';

        NotificationService::notifyAll(
            'Repair Invoice Payment - ' . $invoice->invoice_no,
            ($invoice->customer->name ?? 'Unknown') . ' · Paid ' . $invoice->currency . ' ' . number_format($validated['amount'], 2) . ' · Balance: ' . number_format(max(0, $balanceDue), 2),
            $paymentType,
            route('repair-invoices.show', $invoice)
        );

        return back()->with('success', sprintf('Payment of %s %.2f recorded. Balance due: %.2f', $invoice->currency, $validated['amount'], max(0, $balanceDue)));
    }

    public function cancel(Request $request, RepairInvoice $invoice)
    {
        if (!in_array($invoice->status, ['draft', 'issued'])) {
            return back()->with('error', 'Cannot cancel ' . $invoice->status . ' invoices.');
        }

        $invoice->update(['status' => 'cancelled']);

        return redirect()->route('repair-invoices.show', $invoice)->with('success', 'Invoice cancelled.');
    }

    public function irdPrint(RepairInvoice $invoice)
    {
        $invoice->load(['customer', 'lines.estimateLineItem.estimate', 'container', 'estimate', 'workOrder', 'createdBy', 'issuedBy']);
        $company = CompanySetting::current();
        $isPeriodic = $invoice->billing_mode === 'periodic';

        // IRD tax invoices are issued in the local currency (LKR) as standard.
        // Repair invoices store their amounts in the invoice/customer currency
        // (USD for USD customers). Convert every figure to LKR via the stored
        // exchange rate before passing it to the LKR-only IRD template, otherwise
        // the figures show as USD while labelled "Rs." (mirrors the reefer fix).
        $default = \App\Services\CurrencyService::defaultCurrency();
        $invCur  = strtoupper($invoice->currency ?: $default);
        $rate    = (float) ($invoice->exchange_rate ?: 1);
        $toLkr   = $invCur === $default ? 1.0 : $rate;   // invoice currency → LKR

        // For a periodic (consolidated) invoice the line list doubles as the
        // repair schedule/annexure: each row is prefixed with its container and
        // references its EOR (estimate) number.
        $lines = $invoice->lines->map(function ($l) use ($toLkr, $isPeriodic) {
            $estimateNo = $l->estimateLineItem?->estimate?->estimate_no;

            return [
                'reference'       => $isPeriodic ? ($estimateNo ?: $l->container_no) : $l->cedex_code,
                'description'     => $isPeriodic && $l->container_no
                    ? $l->container_no . ' · ' . ($l->description ?? 'Repair Work')
                        . ($l->authorisation_no ? " · Auth. {$l->authorisation_no}" : '')
                    : ($l->description ?? 'Repair Work'),
                'quantity'        => $l->qty ?? 1,
                'unit_price'      => round((float) ($l->unit_price ?? $l->line_amount ?? 0) * $toLkr, 2),
                'amount_excl_vat' => round((float) ($l->line_amount ?? 0) * $toLkr, 2),
            ];
        });

        // Invoice-level totals converted to LKR (kept internally consistent so the
        // shown subtotal + SSCL + VAT add up to the grand total).
        $subtotalLkr = round((float) $invoice->subtotal * $toLkr, 2);
        $ssclLkr     = round((float) ($invoice->sscl_total ?? 0) * $toLkr, 2);
        $vatLkr      = round((float) ($invoice->vat_total ?? 0) * $toLkr, 2);
        $totalLkr    = round($subtotalLkr + $ssclLkr + $vatLkr, 2);

        $ssclRates = $invoice->lines->map(fn ($l) => ($l->tax1_rate ?? 0) > 0 ? round((float) $l->tax1_rate, 4) : null)
            ->filter()->unique()->sort()->values();
        $vatRates  = $invoice->lines->map(fn ($l) => ($l->tax2_rate ?? 0) > 0 ? round((float) $l->tax2_rate, 4) : null)
            ->filter()->unique()->sort()->values();

        $ssclLabel = $ssclRates->count() > 1
            ? $ssclRates->map(fn ($r) => number_format($r, 2) . '%')->implode(' / ')
            : null;
        $vatLabel  = $vatRates->count() > 1
            ? $vatRates->map(fn ($r) => number_format($r, 2) . '%')->implode(' / ')
            : null;

        $data = [
            'ird_invoice_no'        => $invoice->ird_invoice_no ?? '-',
            'invoice_date'          => $invoice->invoice_date,
            'company'               => $company,
            'verifyUrl'             => \Illuminate\Support\Facades\URL::signedRoute('documents.verify', ['type' => 'repair', 'id' => $invoice->id]),
            'customer'              => $invoice->customer,
            'lines'                 => $lines,
            'subtotal'              => $subtotalLkr,
            'sscl_amount'           => $ssclLkr,
            'sscl_percentage'       => (float) ($ssclRates->first() ?? 0),
            'sscl_percentage_label' => $ssclLabel,
            'vat_amount'            => $vatLkr,
            'vat_percentage'        => (float) ($vatRates->first() ?? $invoice->tax_percentage ?? 0),
            'vat_percentage_label'  => $vatLabel,
            'total_incl_vat'        => $totalLkr,
            'invoice_currency'      => $invoice->currency,
            'exchange_rate'         => $invoice->exchange_rate,
            'invoice_no'            => $invoice->invoice_no,
            'category_info'         => $isPeriodic
                ? array_filter([
                    'Category'       => 'Consolidated Container Repair',
                    'Payment Due'    => $invoice->due_date?->format('d M Y'),
                    'Billing Period' => $invoice->billing_period_from && $invoice->billing_period_to
                        ? $invoice->billing_period_from->format('d M Y') . ' – ' . $invoice->billing_period_to->format('d M Y')
                        : null,
                    'Containers'     => $invoice->lines->pluck('container_no')->filter()->unique()->count() ?: null,
                    'Estimates'      => $invoice->lines->map(fn ($l) => $l->estimateLineItem?->estimate_id)->filter()->unique()->count() ?: null,
                ])
                : array_filter([
                    'Category'      => 'Container Repair',
                    'Payment Due'   => $invoice->due_date?->format('d M Y'),
                    'Container No.' => $invoice->container_no,
                    'Work Order'    => $invoice->workOrder?->wo_no ?? ($invoice->work_order_id ? "WO-{$invoice->work_order_id}" : null),
                    'Estimate No.'  => $invoice->estimate?->estimate_no ?? ($invoice->estimate_id ? "EST-{$invoice->estimate_id}" : null),
                    'Authorisation No.' => $invoice->lines->pluck('authorisation_no')->filter()->unique()->implode(', ') ?: null,
                ]),
        ];

        $filename = 'TAX_INVOICE_' . preg_replace('/[^A-Za-z0-9_\-]/', '_', $data['ird_invoice_no']) . '.pdf';

        return Pdf::loadView('billing.ird-tax-invoice-pdf', $data)
            ->setPaper('a4', 'portrait')
            ->set_option('defaultFont', 'Courier')
            ->set_option('isHtml5ParserEnabled', true)
            ->set_option('isRemoteEnabled', false)
            ->stream($filename);
    }
}
