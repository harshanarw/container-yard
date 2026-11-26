<?php

namespace App\Http\Controllers;

use App\Models\Container;
use App\Models\ContainerHire;
use App\Models\Customer;
use App\Services\ContainerHireService;
use Illuminate\Http\Request;

class ContainerHireController extends Controller
{
    public function __construct(private ContainerHireService $service) {}

    // ── List ──────────────────────────────────────────────────────────────────

    public function index(Request $request)
    {
        $this->authorize('yard.hire.view');

        $query = ContainerHire::with(['container', 'originalCustomer', 'hireCustomer'])
            ->latest('on_hire_date')
            ->latest('id');

        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        if ($request->filled('container_no')) {
            $query->whereHas('container', fn ($q) =>
                $q->where('container_no', 'like', '%' . $request->input('container_no') . '%')
            );
        }

        if ($request->filled('customer_id')) {
            $query->where(fn ($q) =>
                $q->where('original_customer_id', $request->input('customer_id'))
                  ->orWhere('hire_customer_id', $request->input('customer_id'))
            );
        }

        if ($request->filled('from')) {
            $query->whereDate('on_hire_date', '>=', $request->input('from'));
        }

        if ($request->filled('to')) {
            $query->whereDate('on_hire_date', '<=', $request->input('to'));
        }

        $hires     = $query->paginate(25)->withQueryString();
        $customers = Customer::selectable()->where('status', 'active')->orderBy('name')->get(['id', 'name']);

        return view('yard.hires.index', compact('hires', 'customers'));
    }

    // ── On Hire form ──────────────────────────────────────────────────────────

    public function create(Request $request)
    {
        $this->authorize('yard.hire.create');

        // Only boxes the yard may let (Rule 6.4): held under an active On-Hire
        // In, or owned by the yard (the master's owner is the Company Settings
        // internal customer). A line's box on an ordinary stay is not offered.
        // The save repeats the check in ContainerHireService::inspect().
        $yardOwners = ContainerHireService::yardOwnerIds();

        $inYardContainers = Container::with('equipmentType:id,eqt_code')
            ->whereIn('status', ContainerHireService::RENTABLE_STATUSES)
            ->whereDoesntHave('activeHire')
            ->where(fn ($q) => $q
                ->whereIn('id', \App\Models\LessorOnHire::where('status', 'active')->select('container_id'))
                ->when($yardOwners, fn ($q) => $q->orWhereIn('customer_id', $yardOwners)))
            ->orderBy('container_no')
            ->get(['id', 'container_no', 'customer_id', 'size', 'type_code', 'equipment_type_id', 'cargo_status',
                   'mr_status', 'mr_lane', 'export_ready', 'mr_status_expires_at']);

        // Option badges: where the box comes from, and days in yard.
        $leases = \App\Models\LessorOnHire::with(['lessor:id,name', 'yardJob:id,job_no'])
            ->whereIn('container_id', $inYardContainers->pluck('id'))->where('status', 'active')
            ->get()->keyBy('container_id');
        $visits = \App\Services\Reporting\ContainerVisitDates::forCollection($inYardContainers);
        foreach ($inYardContainers as $c) {
            $lease = $leases[$c->id] ?? null;
            $c->option_source = $lease
                ? 'Leased from ' . ($lease->lessor?->name ?? 'lessor') . ($lease->yardJob ? ' · ' . $lease->yardJob->job_no : '')
                : 'Yard-owned';
            $c->option_days = \App\Support\DaysInYard::between($visits[$c->id]['gate_in'] ?? null, $visits[$c->id]['gate_out'] ?? null);
        }

        // Pre-fill from the container's page, only if it is on the list.
        $container = $request->filled('container_id')
            ? $inYardContainers->firstWhere('id', $request->integer('container_id'))
            : null;

        // The renter: anyone but the yard itself.
        $customers = Customer::selectable()->where('status', 'active')
            ->when($yardOwners, fn ($q) => $q->whereNotIn('id', $yardOwners))
            ->orderBy('name')->get(['id', 'name']);

        $currencies = \App\Models\Currency::where('is_active', true)->orderBy('sort_order')->orderBy('code')->get(['code', 'name']);

        return view('yard.hires.create', compact('container', 'inYardContainers', 'customers', 'currencies'));
    }

    /**
     * The box just picked: where it comes from, the job the rental will sit
     * under, and what would stop it (JSON for the create form). The save
     * repeats every check.
     */
    public function lookup(Request $request)
    {
        $this->authorize('yard.hire.create');

        $container = Container::findOrFail($request->integer('container_id'));

        return response()->json($this->service->inspect($container));
    }

    // ── Store (Rent Out) ──────────────────────────────────────────────────────

    public function store(Request $request)
    {
        $this->authorize('yard.hire.create');

        $validated = $request->validate([
            'container_id'    => ['required', 'exists:containers,id'],
            // Backdating is allowed; the future is not (record it on the day).
            'on_hire_date'    => ['required', 'date', 'before_or_equal:today'],
            // Every rental has a customer and so a sub job (Rule 3). The yard
            // using its own box is a Cargo Transfer, not a rental.
            'hire_customer_id' => ['required', 'exists:customers,id'],
            'hire_reference'  => ['nullable', 'string', 'max:100'],
            'on_hire_notes'   => ['nullable', 'string', 'max:1000'],
        ]);

        $container = Container::findOrFail($validated['container_id']);

        // This customer's own terms (Rule 6.6): optional now, checked first.
        $terms = app(\App\Services\HireTermsService::class)->normalise($request->only(['hire_currency', 'partial_tier_rule', 'tiers']));

        try {
            $hire = $this->service->onHire($container, $validated, auth()->id());
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }

        app(\App\Services\HireTermsService::class)->save($hire, $terms, auth()->id());

        return redirect()
            ->route('yard.hires.show', $hire)
            ->with('success', "Container {$container->container_no} placed on hire successfully."
                . ($terms['tiers'] ? '' : ' No hire terms yet: add them below when the rates are agreed.'));
    }

    /** Enter or change this rental's hire terms with its customer (Rule 6.6). */
    public function updateTerms(Request $request, ContainerHire $hire)
    {
        $this->authorize('yard.hire.create');

        app(\App\Services\HireTermsService::class)->save(
            $hire,
            $request->only(['hire_currency', 'partial_tier_rule', 'tiers']),
            auth()->id(),
        );

        return redirect()->route('yard.hires.show', $hire)->with('success', 'Hire terms saved.');
    }

    // ── Detail ────────────────────────────────────────────────────────────────

    public function show(ContainerHire $hire)
    {
        $this->authorize('yard.hire.view');

        $hire->load([
            'container.customer',
            'originalCustomer',
            'hireCustomer',
            'originalYardStorage',
            'hireYardStorage',
            'resumedYardStorage',
            'createdBy',
            'updatedBy',
            'rateTiers',
        ]);

        // The hire's own job, since migration 000317 gave it one.
        //
        // This used to resolve the *stay's* job by container and date and label
        // it "the on-hire job" — a best-effort guess, and the comment said so,
        // because there was nothing better to read. There is now: a re-let
        // carries `yard_job_id`, and that job is the one holding this hire's
        // revenue. The guess would name the shipping line's job instead, which
        // is the party the box is being let out *from*, not to.
        $hireJob = $hire->yard_job_id
            ? \App\Models\YardJob::with(['jobType', 'customer', 'parentJob.jobType'])->find($hire->yard_job_id)
            : null;

        $currencies = \App\Models\Currency::where('is_active', true)->orderBy('sort_order')->orderBy('code')->get(['code', 'name']);
        $termsLock  = app(\App\Services\HireTermsService::class)->lockReason($hire);
        $accrual    = $hire->revenueAccrual();

        return view('yard.hires.show', compact('hire', 'hireJob', 'currencies', 'termsLock', 'accrual'));
    }

    // ── Off Hire form ─────────────────────────────────────────────────────────

    public function offHireForm(ContainerHire $hire)
    {
        $this->authorize('yard.hire.off_hire');

        if (! $hire->isActive()) {
            return redirect()
                ->route('yard.hires.show', $hire)
                ->with('error', 'Only active hires can be off-hired.');
        }

        $hire->load(['container', 'originalCustomer', 'hireCustomer']);

        return view('yard.hires.off-hire', compact('hire'));
    }

    // ── Process Off Hire ──────────────────────────────────────────────────────

    public function processOffHire(Request $request, ContainerHire $hire)
    {
        $this->authorize('yard.hire.off_hire');

        $validated = $request->validate([
            'off_hire_date'  => ['required', 'date', 'after:' . $hire->on_hire_date->toDateString()],
            'off_hire_notes' => ['nullable', 'string', 'max:1000'],
        ]);

        try {
            $this->service->offHire($hire, $validated, auth()->id());
            $hire->loadMissing('container');
            return redirect()
                ->route('yard.hires.show', $hire)
                ->with('success', "Container {$hire->container->container_no} off-hired successfully.");
        } catch (\RuntimeException $e) {
            return back()->withInput()->with('error', $e->getMessage());
        }
    }

    // ── Cancel ────────────────────────────────────────────────────────────────

    public function cancel(ContainerHire $hire)
    {
        $this->authorize('yard.hire.cancel');

        try {
            $this->service->cancelHire($hire, auth()->id());
            $hire->loadMissing('container');
            return redirect()
                ->route('yard.hires.show', $hire)
                ->with('success', "Hire for container {$hire->container->container_no} has been cancelled.");
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }
    }
}
