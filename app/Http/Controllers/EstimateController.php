<?php

namespace App\Http\Controllers;

use App\Exceptions\EstimateRefused;
use App\Http\Requests\SaveEstimateRequest;
use App\Jobs\SendEstimateEmailJob;
use App\Mail\EstimateReminderMail;
use App\Models\ChargeCode;
use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\RepairInvoice;
use App\Models\EstimateAuthorisation;
use App\Models\EstimateLineItem;
use App\Models\EstimateVersion;
use App\Models\ExchangeRate;
use App\Models\MrCode;
use App\Models\PortalToken;
use App\Models\RepairCategory;
use App\Models\Survey;
use App\Models\TaxCode;
use App\Models\WashingTariff;
use App\Models\CustomerEmailContact;
use App\Services\AuditService;
use App\Services\CurrencyService;
use App\Services\EstimateApprovalService;
use App\Services\EstimateDocument;
use App\Services\EstimateDraftService;
use App\Services\EstimateLifecycleService;
use App\Services\EstimateMailService;
use App\Services\EstimateParties;
use App\Services\Billing\RepairInvoiceService;
use App\Services\EstimatePricing;
use App\Services\ExternalRecipientResolver;
use App\Services\InternalPartyService;
use App\Services\MrCodes\MrCodeCatalog;
use App\Services\MrTariffMatcher;
use App\Services\NotificationService;
use App\Support\CedexLocationInput;
use App\Support\MeasureUnit;
use Illuminate\Http\Request;

/**
 * Repair estimates (docs/estimate-iicl-plan.md, section 14). Saving is
 * EstimateDraftService's, every price EstimatePricing's, and every change of
 * status EstimateLifecycleService's or EstimateApprovalService's.
 */
class EstimateController extends Controller
{
    private const CURRENCIES = ['USD', 'LKR', 'EUR', 'GBP', 'SGD', 'AUD'];

    private const TERMS = "1. This estimate is valid for 30 days from the date of issue.\n"
        . "2. Prices are subject to change based on actual damage found during repair.\n"
        . "3. Additional damages discovered during repair will be notified and re-estimated.\n"
        . '4. Payment is due within 30 days of invoice.';

    public function __construct()
    {
        $this->middleware('can:estimates.view')->only(['index', 'show', 'version', 'exchangeRateLookup', 'pdf',
            'importDamages', 'price', 'tariffItems', 'washingRows']);
        $this->middleware('can:estimates.create')->only(['create', 'store']);
        $this->middleware('can:estimates.edit')->only(['edit', 'update', 'send', 'revise', 'sendReminder', 'revokeToken']);
        $this->middleware('can:estimates.delete')->only(['destroy', 'cancel']);
        $this->middleware('can:estimates.approve')->only(['approve', 'reject', 'updateAuthorisation']);
    }

    public function index(Request $request)
    {
        $estimates = Estimate::with(['container', 'customer', 'createdBy', 'yardJob.jobType'])
            ->when($request->search, fn ($q, $s) =>
                $q->where('estimate_no', 'like', "%{$s}%")
                  ->orWhere('container_no', 'like', "%{$s}%")
            )
            ->when($request->status && $request->status !== 'all', fn ($q, $v) => $q->where('status', $v))
            ->when($request->customer_id, fn ($q, $v) => $q->where('customer_id', $v))
            ->when($request->date_from,   fn ($q, $v) => $q->whereDate('estimate_date', '>=', $v))
            ->when($request->date_to,     fn ($q, $v) => $q->whereDate('estimate_date', '<=', $v))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $customers = Customer::selectable()->where('status', 'active')->orderBy('name')->get();

        $pendingApprovalCount = Estimate::whereIn('status', ['sent', 'under_review'])->count();

        return view('estimates.index', compact('estimates', 'customers', 'pendingApprovalCount'));
    }

    // ── The form ────────────────────────────────────────────────────────────

    public function create(Request $request)
    {
        $survey    = $request->survey_id ? Survey::with('container.equipmentType', 'customer', 'yardJob.jobType')->find($request->survey_id) : null;
        $container = $survey?->container ?? ($request->container_id ? Container::with('equipmentType', 'customer')->find($request->container_id) : null);

        // An estimate is always for a box, so that is chosen first.
        if (! $container) {
            return view('estimates.choose', [
                'surveys' => Survey::with('customer')->withCount('damages')
                    ->where('status', '!=', 'closed')
                    ->whereHas('container', fn ($q) => $q->whereIn('status', Container::IN_YARD_STATUSES))
                    ->latest('id')->limit(300)->get(),
                'containers' => Container::with('customer')->whereIn('status', Container::IN_YARD_STATUSES)
                    ->orderBy('container_no')->get(),
            ]);
        }

        return $this->form(null, $survey, $container, $survey?->customer ?? $container->customer);
    }

    public function store(SaveEstimateRequest $request, EstimateDraftService $drafts)
    {
        $estimate = $drafts->save(null, $request->validated());

        // The customer's link exists from the start; it opens once the estimate is sent.
        foreach ($estimate->payerIds() as $customerId) {
            $this->ensurePortalToken($estimate, $customerId);
        }

        return $this->toEstimate($request, $estimate, 'success', "Estimate {$estimate->estimate_no} created successfully.");
    }

    /** The form saves in the background and follows `redirect`; a plain post is redirected. */
    private function toEstimate(Request $request, Estimate $estimate, string $type, string $message)
    {
        $request->session()->flash($type, $message);
        $url = route('estimates.show', $estimate);

        return $request->expectsJson() ? response()->json(['redirect' => $url]) : redirect($url);
    }

    public function edit(Estimate $estimate, EstimateLifecycleService $life)
    {
        if ($reason = $life->editBlocker($estimate)) {
            return redirect()->route('estimates.show', $estimate)->with('error', $reason);
        }
        $estimate->load('survey', 'container.equipmentType', 'customer', 'yardJob.jobType');

        return $this->form($estimate, $estimate->survey, $estimate->container, $estimate->customer);
    }

    public function update(SaveEstimateRequest $request, Estimate $estimate, EstimateDraftService $drafts)
    {
        try {
            $drafts->save($estimate, $request->validated());
        } catch (EstimateRefused $e) {
            return $this->toEstimate($request, $estimate, 'error', $e->getMessage());
        }

        return $this->toEstimate($request, $estimate, 'success', 'Estimate updated successfully.');
    }

    private function form(?Estimate $estimate, ?Survey $survey, Container $container, ?Customer $customer)
    {
        $drafts = app(EstimateDraftService::class);
        // After a refused save, what was entered comes back.
        $rows = old('line_items') !== null
            ? SaveEstimateRequest::filledRows(old('line_items'))
            : ($estimate ? $estimate->orderedLines()->get()->map(fn ($line) => $drafts->lineRow($line))->all() : []);

        $local    = CurrencyService::defaultCurrency();
        $date     = old('estimate_date', $estimate?->estimate_date?->toDateString() ?? today()->toDateString());
        $currency = old('currency', $estimate?->currency ?? $customer?->currency ?? 'USD');
        $rate     = old('exchange_rate', $estimate
            ? (float) $estimate->exchange_rate
            : ($currency === 'USD' ? 1 : ExchangeRate::getRate('USD', $currency, $date)));

        return view('estimates.form', [
            'estimate'   => $estimate,
            'survey'     => $survey,
            'container'  => $container,
            'customer'   => $customer,
            'rows'       => $this->screenRows($rows, $container, $estimate),
            'date'       => $date,
            'currency'   => $currency,
            'currencies' => array_values(array_unique(['USD', $local, ...self::CURRENCIES])),
            'rate'       => $rate,
            'taxable'    => (bool) old('tax_applicable', $estimate ? $estimate->tax_applicable : ! $customer?->tax_exempt),
            'terms'      => old('terms', $estimate ? $estimate->terms : self::TERMS),
            'toImport'   => $survey ? count($drafts->surveyRows($survey, $estimate?->id)['rows']) : 0,
            'otherEstimates' => $survey
                ? Estimate::where('survey_id', $survey->id)->whereKeyNot($estimate?->id ?? 0)->where('status', '!=', 'cancelled')->get(['id', 'estimate_no', 'status'])
                : collect(),
            'chargeCodes' => ChargeCode::where('is_active', true)->whereIn('category', ['repair', 'labour'])
                ->orderBy('sort_order')->orderBy('code')->get(['id', 'code', 'description', 'tax_code_id']),
            'taxCodes'    => TaxCode::where('is_active', true)->orderBy('sort_order')->get(['id', 'code', 'tax1_rate', 'tax2_rate']),
            'responsibilities' => MrCode::ofType(MrCode::TYPE_RESPONSIBILITY)
                ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', array_filter(array_column($rows, 'responsibility_code_id'))))
                ->orderBy('sort_order')->get(['id', 'code', 'name']),
            'payers'      => Customer::selectable()->where(fn ($q) => $q->where('status', 'active')
                    ->orWhereIn('id', $estimate?->payerIds() ?? []))
                ->orderBy('name')->get()->reject(fn ($c) => InternalPartyService::isInternal($c))
                ->map->only(['id', 'name'])->values(),
            'chosenPayers' => old('parties') !== null ? (array) old('parties') : app(EstimateParties::class)->chosenOn($estimate),
            'categories'  => RepairCategory::active()->orderBy('sort_order')->get(['id', 'name']),
        ]);
    }

    /**
     * Lines as the screen shows them: with each code's text, the surveyed
     * size, and what the customer said about the line on the last version.
     */
    private function screenRows(array $rows, Container $container, ?Estimate $estimate = null): array
    {
        $catalog  = app(MrCodeCatalog::class);
        $types    = ['location', 'component', 'damage', 'repair'];
        $ids      = collect($rows)->flatMap(fn ($row) => array_map(fn ($t) => $row["{$t}_code_id"] ?? null, $types))->filter()->unique()->all();
        $codes    = $catalog->rows($ids, $catalog->families($container));
        $damages  = Damage::whereIn('id', collect($rows)->pluck('damage_id')->filter())->get()->keyBy('id');
        $answers  = $estimate && $estimate->version_no > 1
            ? $estimate->approvalActions()->where('version_no', $estimate->version_no - 1)
                ->whereNotNull('estimate_line_item_id')->get()->keyBy('estimate_line_item_id')
            : collect();

        return array_map(function (array $row) use ($types, $codes, $damages, $answers) {
            $answer = $answers->get($row['id'] ?? 0);

            return [
                'location' => ($row['location_cedex'] ?? null) ?: ($codes->get($row['location_code_id'] ?? 0)['code'] ?? ''),
                '_codes'   => collect($types)->mapWithKeys(fn ($t) => [$t => $codes->get($row["{$t}_code_id"] ?? 0)])->all(),
                '_survey'  => $damages->get($row['damage_id'] ?? 0)?->sizeLabel(),
                '_answer'  => $answer ? ucfirst(str_replace(['line_', 'amended'], ['', 'sent back for changes'], $answer->action))
                    . ($answer->notes ? ": {$answer->notes}" : '') : null,
            ] + $row;
        }, $rows);
    }

    // ── What the form asks for ──────────────────────────────────────────────

    /** Price the lines on the screen. Nothing is saved; the save prices them again. */
    public function price(Request $request, EstimateDraftService $drafts, EstimatePricing $pricing, EstimateParties $parties)
    {
        $request->validate([
            'container_id'   => ['required', 'exists:containers,id'],
            'customer_id'    => ['nullable', 'exists:customers,id'],
            'survey_id'      => ['nullable', 'exists:surveys,id'],
            'estimate_id'    => ['nullable', 'exists:estimates,id'],
            'parties'        => ['nullable', 'array', 'max:50'],
            'parties.*'      => ['nullable', 'integer'],
            'estimate_date'  => ['required', 'date'],
            'currency'       => ['required', 'in:' . implode(',', self::CURRENCIES)],
            'exchange_rate'  => ['nullable', 'numeric'],
            'line_items'     => ['present', 'array', 'max:500'],
            'line_items.*'   => ['array'],
            'line_items.*.*' => ['nullable', fn ($attribute, $value, $fail) => is_array($value) ? $fail('Invalid line.') : null],
            'line_items.*.wash_scope' => ['nullable', 'in:internal,external'],
        ]);

        $container = Container::with('equipmentType')->findOrFail($request->container_id);
        $basis     = $drafts->basis($container, $request->integer('customer_id') ?: null, $request->all());
        $estimate  = Estimate::find($request->estimate_id);
        $proposals = $drafts->proposals($estimate, $estimate?->survey ?? Survey::find($request->survey_id),
            $container, Customer::find($request->customer_id), $basis->date);
        $rows   = $parties->assign(CedexLocationInput::tidy(array_values($request->input('line_items'))),
            (array) $request->input('parties', []) + $parties->chosenOn($estimate), $proposals);
        $priced = $pricing->price($basis, $rows);

        return response()->json([
            'lines'   => array_map(fn ($line) => $line['attributes'] + $line['meta'], $priced['lines']),
            'parties' => $parties->summary(array_column($priced['lines'], 'attributes'), $proposals, $basis->taxApplicable),
        ] + $priced);
    }

    /** A survey's open damages and washing as lines, with their prices. */
    public function importDamages(Request $request, Survey $survey, EstimateDraftService $drafts, EstimatePricing $pricing)
    {
        $survey->load('container.equipmentType');
        $found  = $drafts->surveyRows($survey, $request->integer('estimate_id') ?: null);
        $priced = $pricing->price($drafts->basis($survey->container, $survey->customer_id, $request->all()), $found['rows']);

        $lines = [];
        foreach ($this->screenRows($found['rows'], $survey->container) as $i => $row) {
            $lines[] = $row + $priced['lines'][$i]['attributes'] + $priced['lines'][$i]['meta'];
        }

        return response()->json([
            'lines'               => $lines,
            'tariff_name'         => $priced['tariff'],
            'default_labour_rate' => $priced['default_labour_rate'],
            'already_approved'    => $found['already_approved'],
        ]);
    }

    /** Washing lines for the chosen scopes and type. */
    public function washingRows(Request $request, EstimateDraftService $drafts)
    {
        $data = $request->validate([
            'container_id' => ['required', 'exists:containers,id'],
            'customer_id'  => ['nullable', 'exists:customers,id'],
            'date'         => ['nullable', 'date'],
            'wash_type'    => ['required', 'in:' . implode(',', array_keys(WashingTariff::TYPES))],
            'scopes'       => ['required', 'array'],
            'scopes.*'     => ['in:internal,external'],
        ]);
        $container = Container::with('equipmentType')->findOrFail($data['container_id']);
        $basis     = $drafts->basis($container, (int) ($data['customer_id'] ?? 0) ?: null, ['estimate_date' => $data['date'] ?? null]);

        return response()->json(['lines' => $this->screenRows(CedexLocationInput::tidy(array_map(
            fn ($scope) => $drafts->washRow($scope, $data['wash_type'], $basis->customerId, $basis->boxSize, $basis->date),
            array_values(array_unique($data['scopes']))
        )), $container)]);
    }

    /** The tariff's items to choose from for a line: those for its component and repair first. */
    public function tariffItems(Request $request, EstimateDraftService $drafts, MrTariffMatcher $matcher)
    {
        $request->validate(['container_id' => ['required', 'exists:containers,id'], 'date' => ['nullable', 'date']]);
        $container = Container::with('equipmentType')->findOrFail($request->container_id);
        $basis     = $drafts->basis($container, $request->integer('customer_id') ?: null, ['estimate_date' => $request->date]);
        $header    = $matcher->header($basis->customerId, $basis->boxSize, $basis->date);
        $header?->items->load('componentCode', 'repairCode', 'damageCode');

        $words = preg_split('/\s+/', mb_strtolower(trim((string) $request->q)), -1, PREG_SPLIT_NO_EMPTY);
        $score = fn ($item) => ($request->integer('component_code_id') && $item->component_code_id === $request->integer('component_code_id') ? 2 : 0)
            + ($request->integer('repair_code_id') && $item->repair_code_id === $request->integer('repair_code_id') ? 1 : 0);

        $items = ($header?->items ?? collect())
            // Another box's items would be a mistake; ones for other locations can be right.
            ->filter(fn ($item) => $matcher->suitsBox($item, $basis->boxType, $basis->boxSize))
            ->filter(function ($item) use ($words) {
                $text = mb_strtolower("{$item->tariff_code} {$item->description} {$item->componentCode?->code} {$item->repairCode?->code} {$item->operation_type}");

                return collect($words)->every(fn ($word) => str_contains($text, $word));
            })
            ->sortByDesc($score)->values();

        return response()->json([
            'tariff' => $header?->name,
            'total'  => $items->count(),
            'items'  => $items->take(60)->map(fn ($item) => [
                'id'          => $item->id,
                'tariff_code' => $item->tariff_code,
                'description' => $item->description,
                'unit'        => MeasureUnit::short($item->unit_type),
                'unit_type'   => $item->unit_type === 'lift' ? MeasureUnit::PIECES : $item->unit_type,
                'for'         => $item->narrowingLabel(),
                'prices'      => $item->priceLabel(),
                'default'     => $item->is_default_price,
                'suggested'   => $score($item) === 3,
                'component'   => $item->componentCode?->only('id', 'code', 'name'),
                'repair'      => $item->repairCode?->only('id', 'code', 'name'),
            ]),
        ]);
    }

    /**
     * AJAX: look up the USD → target-currency exchange rate for a given date.
     * Used by the estimate create/edit form to auto-populate the rate field.
     */
    public function exchangeRateLookup(Request $request)
    {
        $from   = strtoupper($request->get('currency', 'USD'));
        $to     = strtoupper($request->get('target', CurrencyService::defaultCurrency()));
        $date   = $request->get('date', today()->toDateString());

        if ($from === $to) {
            return response()->json(['rate' => 1.0, 'found' => true, 'from' => $from, 'to' => $to]);
        }

        $rate = ExchangeRate::getRate($from, $to, $date);
        return response()->json(['rate' => $rate, 'found' => $rate !== null, 'from' => $from, 'to' => $to]);
    }

    // ── The estimate and its versions ───────────────────────────────────────

    public function show(Estimate $estimate, EstimateLifecycleService $life)
    {
        $estimate->load([
            'container', 'customer', 'survey', 'yardJob.jobType',
            'createdBy', 'updatedBy', 'approvedBy', 'versions.sentBy',
            'approvalActions.lineItem', 'approvalActions.actionedBy',
            'documents.customer', 'workOrders.repairCategory', 'workOrders.assignedTo',
        ]);
        $lines = $estimate->orderedLines()->with(EstimateLineItem::SNAPSHOT_RELATIONS)->get()
            ->map(fn ($line) => ['approval_status' => $line->approval_status] + $line->snapshot())->all();

        return view('estimates.show', [
            'estimate' => $estimate,
            'lines'    => $lines,
            // What can be done now (the actions check it again).
            'can' => [
                'edit'   => $life->editBlocker($estimate) === null,
                'send'   => $life->sendBlocker($estimate) === null,
                'revise' => $life->reviseBlocker($estimate) === null,
                'cancel' => $life->cancelBlocker($estimate) === null,
                'delete' => $life->deleteBlocker($estimate) === null,
            ],
            'problems' => $estimate->status === 'draft' ? $life->sendProblems($estimate) : [],
            'defaults' => $estimate->status === 'draft' ? $life->defaultsUsed($estimate) : null,
            'hasUnassignedLines' => $estimate->lineItems()->clearedForRepair()->awaitingWorkOrder()->exists(),
            'parties' => $this->partyCards($estimate),
            // By line, so consolidated invoices are included.
            'invoices' => RepairInvoice::with('customer')
                ->whereHas('lines.estimateLineItem', fn ($q) => $q->where('estimate_id', $estimate->id))->orderBy('id')->get(),
            'toInvoice' => app(RepairInvoiceService::class)->waiting($estimate),
        ]);
    }

    /**
     * Each party: what it is billed, what it has decided, its authorisation
     * and its link (made on first view, unless it was revoked).
     */
    private function partyCards(Estimate $estimate): array
    {
        $documents = app(EstimateDocument::class);
        $customers = Customer::whereIn('id', $estimate->payerIds())->get()->keyBy('id');
        $open      = in_array($estimate->status, Estimate::WITH_CUSTOMER_STATUSES, true);

        return array_map(function (int $party) use ($estimate, $documents, $customers, $open) {
            $doc      = $documents->build($estimate, null, $party);
            $customer = $customers->get($party);
            $contact  = $customer ? CustomerEmailContact::forCustomerCategory($customer->id, 'estimate')
                ->where('address_type', 'to')->first()?->email : null;

            return [
                'key'      => $party,
                'name'     => $party === Estimate::YARD ? "Yard's own cost" : ($customer?->name ?? '-'),
                'doc'      => $doc,
                'pending'  => $open ? ($doc['decisions']['counts']['pending'] ?? 0) : 0,
                'email'    => $party === (int) $estimate->customer_id && $estimate->send_to_email
                    ? $estimate->send_to_email : ($contact ?? $customer?->email),
                'token'    => $customer && $estimate->status !== 'cancelled' ? $this->ensurePortalToken($estimate, $party) : null,
                'authorisation' => $customer ? $estimate->authorisations()->where('version_no', $estimate->version_no)
                    ->where('customer_id', $party)->first() : null,
            ];
        }, $estimate->partyKeys());
    }

    /** A version exactly as it was sent, with what was decided about it. */
    public function version(Estimate $estimate, int $versionNo)
    {
        $version = EstimateVersion::with('sentBy')->where('estimate_id', $estimate->id)->where('version_no', $versionNo)->firstOrFail();
        $actions = $estimate->approvalActions()->with('actionedBy')->where('version_no', $versionNo)->orderBy('id')->get();
        $decided = $actions->whereNotNull('line_snapshot')->keyBy('estimate_line_item_id');

        return view('estimates.version', [
            'estimate' => $estimate,
            'version'  => $version,
            'sent'     => $version->content['estimate'],
            'doc'      => app(EstimateDocument::class)->build($estimate, $version),
            'lines'    => array_map(fn ($line) => [
                'approval_status' => $decided->has($line['id']) ? str_replace('line_', '', $decided[$line['id']]->action) : null,
            ] + $line, $version->content['lines']),
            'actions'  => $actions,
        ]);
    }

    public function destroy(Estimate $estimate, EstimateLifecycleService $life)
    {
        try {
            $life->delete($estimate);
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('estimates.index')->with('success', 'Estimate deleted successfully.');
    }

    public function revise(Request $request, Estimate $estimate, EstimateLifecycleService $life)
    {
        $data = $request->validate(['revision_reason' => ['required', 'string', 'max:500']]);

        try {
            $estimate = $life->revise($estimate, $data['revision_reason']);
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return redirect()->route('estimates.edit', $estimate)->with('success',
            "Version {$estimate->version_no} is open for changes. The customer's link shows nothing until you send it.");
    }

    public function cancel(Request $request, Estimate $estimate, EstimateLifecycleService $life)
    {
        $data = $request->validate(['cancel_reason' => ['required', 'string', 'max:500']]);

        try {
            $life->cancel($estimate, $data['cancel_reason']);
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Estimate cancelled. The customer\'s link no longer works.');
    }

    /**
     * Send the draft, or the same version's link again. Each billed customer
     * has a link of their own, e-mailed to the addresses given for them. One
     * left blank (or all, without an e-mail) is shared another way.
     */
    public function send(Request $request, Estimate $estimate, EstimateLifecycleService $life)
    {
        $byEmail = ! $request->boolean('without_email');
        $request->validate([
            'send_to_email'   => ['nullable', 'string', 'max:255'],
            'send_cc_email'   => ['nullable', 'string', 'max:255'],
            'recipients'      => ['nullable', 'array', 'max:50'],
            'recipients.*'    => ['array'],
            'recipients.*.to' => ['nullable', 'string', 'max:255'],
            'recipients.*.cc' => ['nullable', 'string', 'max:255'],
            'email_message'   => ['nullable', 'string'],
            'expiry_days'     => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);

        $main   = (int) $estimate->customer_id;
        $payers = $estimate->payerIds();
        $names  = Customer::whereIn('id', $payers)->pluck('name', 'id');
        $mail   = [];
        foreach ($byEmail ? $payers : [] as $id) {
            $to = $this->parseEmails($id === $main ? $request->send_to_email : $request->input("recipients.{$id}.to"));
            if ($to) {
                $mail[$id] = ['to' => $to, 'cc' => $this->parseEmails(
                    $id === $main ? $request->send_cc_email : $request->input("recipients.{$id}.cc"))];
            }
        }
        if ($byEmail && ! $mail) {
            return back()->withInput()->with('error', 'Please enter at least one valid To email address.');
        }

        $first  = $estimate->status === 'draft';
        $days   = (int) ($request->expiry_days ?? 30);
        $failed = [];
        $sentTo = implode('; ', array_map(
            fn ($id, $m) => (count($payers) > 1 ? "{$names[$id]}: " : '') . implode(', ', $m['to']), array_keys($mail), $mail));

        try {
            $estimate = $life->send($estimate, [
                'to'      => isset($mail[$main]) ? implode(', ', $mail[$main]['to']) : null,
                'cc'      => ! empty($mail[$main]['cc']) ? implode(', ', $mail[$main]['cc']) : null,
                'message' => $request->email_message,
                'sent_to' => $sentTo ?: null,
                'confirm_defaults' => $request->boolean('confirm_defaults'),
            ], function (Estimate $sent) use ($payers, $mail, $days, $request, $names, &$failed) {
                // Someone no longer billed keeps no link.
                $this->portalTokens($sent)->whereNull('revoked_at')
                    ->where(fn ($q) => $q->whereNotIn('customer_id', $payers)
                        ->when(! in_array((int) $sent->customer_id, $payers, true), fn ($own) => $own->orWhereNull('customer_id')))
                    ->update(['revoked_at' => now()]);

                $delivered = false;
                foreach ($payers as $id) {
                    if (! isset($mail[$id])) {
                        // Not e-mailed: a link already shared keeps working.
                        if (! $this->activePortalToken($sent, $id)) {
                            PortalToken::generate($sent, (string) Customer::find($id)?->email, $days, $id);
                        }
                        continue;
                    }
                    $this->portalTokens($sent, $id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
                    $token = PortalToken::generate($sent, $mail[$id]['to'][0], $days, $id);
                    try {
                        SendEstimateEmailJob::dispatchSync($sent, $token, $request->email_message,
                            array_merge(array_slice($mail[$id]['to'], 1), $mail[$id]['cc']));
                        $delivered = true;
                    } catch (\Throwable $e) {
                        // Once one customer has their e-mail, the estimate is
                        // sent: taking it back would break their link.
                        if (! $delivered) {
                            throw $e;
                        }
                        report($e);
                        $failed[] = $names[$id];
                    }
                }
            });
        } catch (EstimateRefused $e) {
            return back()->withInput()->with('error', $e->getMessage());
        } catch (\Throwable $e) {
            return back()->withInput()->with('error', $this->friendlyMailError($e));
        }

        $version = $estimate->version_no > 1 ? " (v{$estimate->version_no})" : '';
        if (! $byEmail) {
            return back()->with('success', $first
                ? "Estimate marked as sent{$version}. Copy " . (count($payers) > 1 ? "each customer's portal link and share it with them."
                    : 'the portal link and share it with the customer.')
                : 'The portal link is ready to copy.');
        }

        $done    = array_diff_key($mail, array_flip($names->only($payers)->filter(fn ($n) => in_array($n, $failed, true))->keys()->all()));
        $all     = array_merge(...array_column($done, 'to'));
        $summary = $all[0] . (count($all) > 1 ? ' +' . (count($all) - 1) . ' more' : '');
        NotificationService::notifyAll(
            'Estimate Sent - ' . $estimate->estimate_no,
            ($names->only(array_keys($done))->implode(', ') ?: 'Unknown') . ' · Sent to ' . $summary . $version,
            'info',
            route('estimates.show', $estimate)
        );

        $back = back()->with('success', $first ? "Estimate sent to {$summary}{$version}." : "The link was sent again to {$summary}{$version}.");

        return $failed ? $back->with('error', 'The e-mail could not be sent to ' . implode(', ', $failed)
            . '. Their link is ready: copy it, or send it again.') : $back;
    }

    /**
     * Ensure this customer has a link, so it shows on the estimate straight
     * after saving, with no e-mail needed. Never makes one again after the
     * operator revoked it (or it expired).
     */
    private function ensurePortalToken(Estimate $estimate, int $customerId): ?PortalToken
    {
        if ($active = $this->activePortalToken($estimate, $customerId)) {
            return $active;
        }
        if ($this->portalTokens($estimate, $customerId)->exists()) {
            return null;
        }

        return PortalToken::generate($estimate, (string) Customer::find($customerId)?->email, 30, $customerId);
    }

    private function activePortalToken(Estimate $estimate, int $customerId): ?PortalToken
    {
        return $this->portalTokens($estimate, $customerId)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->latest('id')
            ->first();
    }

    /** One customer's links. A link from before parties is the estimate's customer's. */
    private function portalTokens(Estimate $estimate, ?int $customerId = null)
    {
        return PortalToken::where('tokenable_type', Estimate::class)
            ->where('tokenable_id', $estimate->id)
            ->when($customerId, fn ($q) => $q->where(fn ($own) => $own->where('customer_id', $customerId)
                ->when($customerId === (int) $estimate->customer_id, fn ($legacy) => $legacy->orWhereNull('customer_id'))));
    }

    /**
     * Parse a comma/semicolon/newline-separated string into a clean array of
     * valid, de-duplicated email addresses.
     *
     * @return string[]
     */
    private function parseEmails(?string $raw): array
    {
        if (blank($raw)) {
            return [];
        }

        $parts  = preg_split('/[\r\n,;]+/', $raw) ?: [];
        $parts  = array_map('trim', $parts);
        $parts  = array_filter($parts, fn ($e) => $e !== '' && filter_var($e, FILTER_VALIDATE_EMAIL));

        return array_values(array_unique($parts));
    }

    private function friendlyMailError(\Throwable $e): string
    {
        $msg = $e->getMessage() . ' ' . ($e->getPrevious()?->getMessage() ?? '');

        if (str_contains($msg, 'getaddrinfo') || str_contains($msg, 'No such host') || str_contains($msg, 'Name or service not known') || str_contains($msg, 'nodename nor servname')) {
            return 'Email could not be sent: the mail server hostname could not be resolved. Please check the server address in Settings → Email Config.';
        }

        if (str_contains($msg, 'Connection refused') || str_contains($msg, 'Connection timed out') || str_contains($msg, 'connect()') || str_contains($msg, 'Network is unreachable')) {
            return 'Email could not be sent: unable to connect to the mail server. Please verify the server address and port in Settings → Email Config.';
        }

        if (str_contains($msg, '535') || str_contains($msg, 'Authentication') || str_contains($msg, 'Invalid credentials') || str_contains($msg, 'Username and Password not accepted')) {
            return 'Email could not be sent: authentication failed. Please check the email username and password in Settings → Email Config.';
        }

        if (str_contains($msg, '550') || str_contains($msg, 'Relay access denied') || str_contains($msg, 'Sender address rejected')) {
            return 'Email could not be sent: the mail server rejected the message. Please verify the sender address in Settings → Email Config.';
        }

        return 'Email could not be sent: ' . rtrim($e->getMessage(), '.') . '. Please check Settings → Email Config.';
    }

    public function sendReminder(Request $request, Estimate $estimate)
    {
        $request->validate(['party' => ['nullable', 'integer']]);
        $customerId = $request->integer('party') ?: ($estimate->payerIds()[0] ?? 0);
        $token      = $customerId ? $this->activePortalToken($estimate, $customerId) : null;

        if (! in_array($estimate->status, Estimate::WITH_CUSTOMER_STATUSES, true)
            || ! $estimate->lineItems()->forParty($customerId)->where('approval_status', 'pending')->exists()) {
            return back()->with('error', 'A reminder can be sent only while the estimate is waiting for the customer.');
        }
        if (! $token || $token->email === '') {
            return back()->with('error', 'There is no link with an e-mail address. Send the estimate by e-mail first.');
        }

        try {
            $recipients = ExternalRecipientResolver::resolve(
                category: 'estimate',
                customerId: $customerId,
                primaryTo: $token->email,
            );

            $pending = EstimateMailService::resolveMailer()->to($recipients['to']);

            if (!empty($recipients['cc'])) {
                $pending->cc($recipients['cc']);
            }

            $pending->send(new EstimateReminderMail($estimate, $token));
            return back()->with('success', "Reminder sent to {$token->email}.");
        } catch (\Throwable $e) {
            return back()->with('error', 'Failed to send reminder: ' . $e->getMessage());
        }
    }

    public function revokeToken(Request $request, Estimate $estimate)
    {
        $request->validate(['party' => ['nullable', 'integer']]);
        $this->portalTokens($estimate, $request->integer('party') ?: null)
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now()]);

        return back()->with('success', 'Portal link revoked. It no longer works.');
    }

    /**
     * Whose decision staff are recording. With more than one party it has to
     * be said: one customer's answer is not another's.
     */
    private function decidingParty(Request $request, Estimate $estimate): ?int
    {
        $data    = $request->validate(['party' => ['nullable', 'integer', 'min:0']]);
        $parties = $estimate->partyKeys();
        $party   = isset($data['party']) ? (int) $data['party'] : null;

        if ($party === null && count($parties) > 1) {
            throw new EstimateRefused('More than one party decides this estimate. Open it and record each party\'s decision.');
        }
        if ($party !== null && ! in_array($party, $parties, true)) {
            throw new EstimateRefused('That party has no lines on this estimate.');
        }

        return $party;
    }

    /** Staff record the customer's approval: every line still waiting. */
    public function approve(Request $request, Estimate $estimate)
    {
        try {
            $party    = $this->decidingParty($request, $estimate);
            $data     = $request->validate([
                'authorisation_number' => ['nullable', 'string', 'max:35'],
                'notes'                => ['nullable', 'string', 'max:1000'],
            ]);
            $estimate = app(EstimateApprovalService::class)->approveRemaining($estimate, ['actioned_by' => auth()->id()],
                $data['notes'] ?? null, $party, $data['authorisation_number'] ?? null);
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($estimate->status === 'under_review') {
            return back()->with('success', 'Decision recorded. Another party has still to decide.');
        }
        $partly = $estimate->status === 'partially_approved';
        NotificationService::notifyAll(
            'Estimate ' . ($partly ? 'Partially Approved' : 'Approved') . ' - ' . $estimate->estimate_no,
            ($estimate->customer->name ?? 'Unknown') . ' · ' . $estimate->container_no,
            'success',
            route('estimates.show', $estimate)
        );

        return back()->with('success', $partly
            ? 'Estimate partially approved: the lines the customer refused stay out of work orders and invoices.'
            : 'Estimate approved successfully.');
    }

    public function reject(Request $request, Estimate $estimate)
    {
        $request->validate([
            'rejected_reason' => ['required', 'string', 'max:500'],
        ]);

        try {
            $estimate = app(EstimateApprovalService::class)
                ->rejectAll($estimate, ['actioned_by' => auth()->id()], $request->rejected_reason,
                    $this->decidingParty($request, $estimate));
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        if ($estimate->status !== 'rejected') {
            return back()->with('success', $estimate->status === 'under_review'
                ? 'Decision recorded. Another party has still to decide.'
                : 'Decision recorded. The lines other parties approved can be repaired.');
        }

        NotificationService::notifyAll(
            'Estimate Rejected - ' . $estimate->estimate_no,
            ($estimate->customer->name ?? 'Unknown') . ' · ' . $estimate->container_no,
            'warning',
            route('estimates.show', $estimate)
        );

        return back()->with('success', 'Estimate rejected.');
    }

    /** Their reference, who authorised it and when. The amount follows the approved lines. */
    public function updateAuthorisation(Request $request, Estimate $estimate, EstimateAuthorisation $authorisation)
    {
        abort_unless($authorisation->estimate_id === $estimate->id, 404);
        $data = $request->validate([
            'number'        => ['nullable', 'string', 'max:35'],
            'authorised_by' => ['nullable', 'string', 'max:150'],
            'authorised_on' => ['required', 'date', 'before_or_equal:today'],
        ]);

        $old = $authorisation->only(array_keys($data));
        $authorisation->update($data + ['recorded_by' => auth()->id()]);
        AuditService::log('updated', 'estimates', "Authorisation changed on estimate {$estimate->estimate_no}"
            . " for {$authorisation->customer?->name}", $estimate->estimate_no, $estimate, ['old' => $old, 'new' => $data]);

        return back()->with('success', 'Authorisation saved.');
    }

    /** The estimate as it stands, or a version as it was sent; with ?party=, that party's copy. */
    public function pdf(Request $request, Estimate $estimate, EstimateDocument $documents, ?int $versionNo = null)
    {
        $version = $versionNo ? $estimate->versions()->where('version_no', $versionNo)->firstOrFail() : null;
        $doc     = $documents->build($estimate, $version, $request->filled('party') ? $request->integer('party') : null);
        abort_if($doc['lines'] === [] && $doc['party'] !== null, 404);

        return $documents->pdf($doc)->stream($documents->filename($doc));
    }
}
