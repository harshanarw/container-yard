<?php

namespace App\Services;

use App\Models\Container;
use App\Models\Estimate;
use App\Models\GateMovement;
use App\Models\Survey;
use App\Models\ReeferElectricityInvoice;
use App\Models\ReeferElectricityInvoiceLine;
use App\Models\ReeferPlugSession;
use App\Models\RepairInvoice;
use App\Models\RepairInvoiceLine;
use App\Models\StorageHandlingInvoice;
use App\Models\StorageHandlingInvoiceLine;
use App\Models\StorageInvoice;
use App\Models\StorageInvoiceDetail;
use App\Models\WorkOrder;
use App\Models\YardStorage;
use App\Support\ContainerNumbers;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

class ContainerInquiryService
{
    /**
     * Movement types the date window may be measured against.
     *
     * `either` is the default because "movements between these dates" means any
     * movement in the window. The other two stay reachable: "which boxes
     * arrived in August" is still a real question, and it was the only one this
     * screen could answer before.
     */
    public const MOVEMENT_SCOPES = [
        'either' => 'Arrived or departed',
        'in'     => 'Arrived only',
        'out'    => 'Departed only',
    ];

    /**
     * Constrain on the departure that closes *this* visit.
     *
     * The pairing rule, expressed in SQL: a departure belongs to this arrival
     * when it falls between this arrival and the container's next one. Without
     * that upper bound a later visit's gate-out would answer for an earlier,
     * already-closed one.
     *
     * The lower bound used to be an *alternative* to a shared-job match rather
     * than a condition on it — "same job, or after this arrival". That let a
     * departure close an arrival that had not happened yet, which a rental
     * round trip produces routinely: the return carries the same job as the
     * departure it is returning from, so a box sitting in the yard reported as
     * having departed. The time bound now applies to every candidate.
     *
     * **This deliberately does not mirror the matcher's third pass**, which
     * pairs a departure recorded *before* its arrival so that Gate Data Check
     * can report the error. SQL cannot reproduce that pass, because it turns on
     * a departure being left over once the real visits have taken theirs, and
     * nothing here knows what another row already claimed. Including the job
     * clause to approximate it would bring back the rental bug above — the
     * common case — to catch a broken one. A backwards visit is still found by
     * its arrival; only "departed between these dates" passes it over.
     *
     * This decides only *whether* a qualifying departure exists, which is all a
     * filter needs. Choosing *which* one closes a visit stays with
     * {@see \App\Support\VisitPairing}, which is authoritative for display and
     * can do the one thing SQL cannot: use each departure once.
     *
     * Extracted because two filters need it -- the date window and the gate-side
     * text filters -- and a second copy of a correlated subquery is a second
     * place for the pairing rule to drift.
     *
     * @param callable $constrain receives the subquery to add its own conditions
     */
    private function whereDeparture($query, callable $constrain): void
    {
        $query->whereExists(function ($sub) use ($constrain) {
            $sub->selectRaw('1')
                ->from('gate_movements as departure')
                ->whereColumn('departure.container_id', 'gate_movements.container_id')
                ->where('departure.movement_type', 'out')
                ->whereNotNull('departure.gate_out_time')
                ->whereColumn('departure.gate_out_time', '>=', 'gate_movements.gate_in_time')
                ->whereRaw('departure.gate_out_time < COALESCE((
                    SELECT MIN(nextIn.gate_in_time)
                      FROM gate_movements as nextIn
                     WHERE nextIn.container_id = gate_movements.container_id
                       AND nextIn.movement_type = ?
                       AND nextIn.gate_in_time > gate_movements.gate_in_time
                ), ?)', ['in', '9999-12-31 23:59:59']);

            $constrain($sub);
        });
    }

    /**
     * A column recorded at the gate, matched against **either** gate.
     *
     * The truck that delivered a box and the truck that collected it are
     * different vehicles, and either may be the one being searched for -- after
     * a gate dispute or a damage claim, "which boxes did ABC-1234 move last
     * week" is not a question about arrivals only.
     *
     * `$prefix` decides how the value is matched, and it is not a style choice.
     * A plate is typed from the front and the column is indexed, so a prefix
     * match uses that index; a leading wildcard could not, whatever index
     * existed. A name has to stay a "contains" match to be useful at all, and
     * therefore scans -- which is why only the plate is indexed.
     */
    private function applyGateTextFilter($query, string $column, string $value, bool $prefix): void
    {
        $needle = ($prefix ? '' : '%') . trim($value) . '%';

        $query->where(function ($q) use ($column, $needle) {
            $q->where($column, 'LIKE', $needle)
              ->orWhere(fn ($w) => $this->whereDeparture(
                  $w,
                  fn ($sub) => $sub->where('departure.' . $column, 'LIKE', $needle),
              ));
        });
    }

    /**
     * The date window, measured against whichever gate the operator means.
     *
     * Both bounds used to test `gate_in_time`, so a search for August returned
     * containers that *arrived* in August. A box that arrived in June and left
     * in August -- whose gate-out is the very event being looked for -- was
     * absent, and nothing said so. The same mistake as the reefer bill
     * excluding sessions that crossed a period boundary: a period filter
     * applied to one end of a two-ended thing.
     *
     * The gate-out half is expressed as the pairing rule in SQL -- see
     * {@see self::whereDeparture()}. {@see \App\Support\VisitPairing} still
     * does the authoritative pairing for display; this only decides which rows
     * are selected.
     *
     * The one thing SQL cannot mirror is "earliest *unused* gate-out": with two
     * departures inside one window either will satisfy the predicate. The visit
     * genuinely has a departure in the window either way, so the row belongs in
     * the result; only which gate-out is shown is decided in PHP, and that stays
     * with the matcher.
     */
    private function applyMovementWindow($query, array $filters): void
    {
        $from  = $filters['date_from'] ?? null;
        $to    = $filters['date_to']   ?? null;
        $scope = $filters['movement_scope'] ?? 'either';

        if (! $from && ! $to) {
            return;
        }

        if (! array_key_exists($scope, self::MOVEMENT_SCOPES)) {
            $scope = 'either';
        }

        $arrivedInWindow = function ($q) use ($from, $to) {
            $q->when($from, fn ($w) => $w->whereDate('gate_in_time', '>=', $from))
              ->when($to,   fn ($w) => $w->whereDate('gate_in_time', '<=', $to));
        };

        $departedInWindow = fn ($q) => $this->whereDeparture($q, function ($sub) use ($from, $to) {
            $sub->when($from, fn ($w) => $w->whereDate('departure.gate_out_time', '>=', $from))
                ->when($to,   fn ($w) => $w->whereDate('departure.gate_out_time', '<=', $to));
        });

        match ($scope) {
            'in'  => $query->where($arrivedInWindow),
            'out' => $query->where($departedInWindow),
            // Either end inside the window puts the visit in the result.
            default => $query->where(fn ($q) => $q
                ->where($arrivedInWindow)
                ->orWhere($departedInWindow)),
        };
    }

    /**
     * The search itself, without the eager loads, so the screen and the export
     * select the same rows.
     *
     * They did not. The export carried its own copy of this chain, and when the
     * date window changed from containment to overlap only the screen's copy was
     * updated -- so an operator who searched August, saw a box that arrived in
     * June and left in August, and pressed Export got a file without it. Silent,
     * and exactly the drift that argued against building a second report in the
     * first place; it had simply already happened inside this one.
     *
     * Eager loads stay with the callers, because the two want different sets --
     * the screen needs `createdBy` and the container number for its links, the
     * export needs neither -- and hoisting the union here would make each pay
     * for the other's relations on every row.
     */
    public function query(array $filters): Builder
    {
        return GateMovement::query()
            ->where('movement_type', 'in')
            // Basic filters
            ->when(!empty($filters['container_no']), function ($q) use ($filters) {
                $q->where('container_no', 'LIKE', strtoupper(trim($filters['container_no'])) . '%');
            })
            ->when(!empty($filters['customer_id']), fn ($q) => $q->where('customer_id', $filters['customer_id']))
            ->when(!empty($filters['job_type_code']), fn ($q) => $q->where('job_type_code', $filters['job_type_code']))
            ->when(!empty($filters['job_no']), function ($q) use ($filters) {
                $q->whereHas('yardJob', fn ($sub) => $sub->where('job_no', 'LIKE', '%' . trim($filters['job_no']) . '%'));
            })
            ->tap(fn ($q) => $this->applyMovementWindow($q, $filters))
            ->when(!empty($filters['status']), function ($q) use ($filters) {
                $q->whereHas('yardJob', fn ($sub) => $sub->where('status', $filters['status']));
            })
            // Advanced filters
            ->when(!empty($filters['vessel_name']), fn ($q) => $q->where('vessel_name', 'LIKE', '%' . trim($filters['vessel_name']) . '%'))
            ->when(!empty($filters['voyage_no']),   fn ($q) => $q->where('voyage_no',   'LIKE', '%' . trim($filters['voyage_no'])   . '%'))
            ->when(!empty($filters['bl_number']),   fn ($q) => $q->where('bl_number',   'LIKE', '%' . trim($filters['bl_number'])   . '%'))
            ->when(!empty($filters['seal_no']),     fn ($q) => $q->where('seal_no',     'LIKE', '%' . trim($filters['seal_no'])     . '%'))
            ->when(!empty($filters['eir_ref']),     fn ($q) => $q->where('id', (int) $filters['eir_ref']))
            // Both recorded at each gate, so both are matched against each gate.
            ->when(!empty($filters['vehicle_plate']), fn ($q) => $this->applyGateTextFilter(
                $q, 'vehicle_plate', strtoupper($filters['vehicle_plate']), prefix: true,
            ))
            ->when(!empty($filters['driver_name']), fn ($q) => $this->applyGateTextFilter(
                $q, 'driver_name', $filters['driver_name'], prefix: false,
            ))
            // ── M&R status ───────────────────────────────────────────────────
            // Plain indexed WHEREs on the table already being paginated. This is
            // what the second projection bought: deriving the status live would
            // have needed a whereHas chain across four tables, per status, on
            // every page.
            ->when(!empty($filters['mr_status']),       fn ($q) => $q->where('mr_status', $filters['mr_status']))
            ->when(!empty($filters['mr_status_group']), fn ($q) => $q->where('mr_status_group', $filters['mr_status_group']))
            // These two describe the container as it stands *now*, not what that
            // visit was doing, so they cannot live on the movement row — a 2024
            // cycle has no meaningful export readiness. Scoped through the
            // container instead.
            ->when(!empty($filters['export_ready']), fn ($q) => $q->whereHas('container', fn ($sub) => $sub->exportReady()))
            ->when(!empty($filters['on_hold']),      fn ($q) => $q->whereHas('container', fn ($sub) => $sub->held()))
            ->orderBy('gate_in_time', 'desc');
    }

    /**
     * Search gate-in movements with optional filters, one row per movement.
     */
    public function search(array $filters, int $perPage = 20): LengthAwarePaginator
    {
        return $this->query($filters)
            ->with([
                'yardJob.jobType', 'customer', 'createdBy',
                // The M&R status itself is a column on this row, so the badge
                // costs nothing. The container is loaded for the hold chip and
                // export-ready marker — two queries for the whole page, not per
                // row.
                'container:id,container_no,status,export_ready,mr_status_expires_at',
                'container.activeHolds:id,container_id,hold_type',
            ])
            ->paginate($perPage);
    }

    /**
     * Build gate-out map for a page of search results (index view).
     *
     * One batch query for all gate-outs on the page; pairs by yard_job_id
     * first, then chronological proximity for older orphan records.
     *
     * @return array<int, GateMovement>  keyed by gate_in.id
     */
    public function matchGateOutsForPage(Collection $gateIns): array
    {
        if ($gateIns->isEmpty()) {
            return [];
        }

        // By container, not by number text (Rule 7.1): a box renumbered
        // mid-visit arrives under one number and leaves under another, and
        // grouping by the text would split its visit in two.
        $containers = Container::whereIn('id', $gateIns->pluck('container_id')->filter()->unique())
            ->get(['id', 'container_no']);

        // The job comes with them: a rental departure carries the re-let's job,
        // which is how the gate log names the renting party without a query per
        // row.
        $allGateOuts = ContainerNumbers::groupByContainer(
            ContainerNumbers::whereBelongsTo(
                GateMovement::with(['yardJob.heldBy'])->where('movement_type', 'out'),
                $containers,
            )->orderBy('gate_out_time', 'asc')->get(),
            $containers,
        );

        $map = [];
        foreach (ContainerNumbers::groupByContainer($gateIns, $containers) as $containerId => $cGateIns) {
            $cGateOuts = $allGateOuts->get($containerId, collect());
            $map += $this->buildGateOutMap($cGateIns, $cGateOuts);
        }

        return $map;
    }

    /**
     * Build the full history for a container number.
     *
     * Returns:
     *   container, container_no, cycles, total_visits,
     *   stats, financials, timeline
     */
    public function getContainerHistory(string $containerNo): array
    {
        $containerNo = ContainerNumbers::normalise($containerNo);

        $container = ContainerNumbers::find($containerNo)?->load(['customer', 'equipmentType', 'grade']);

        // Every record of the box, found through the box (Rule 7.1): by
        // container_id, so records made under a former number stay in its
        // history. With no master on file (a number seen only on old
        // movements), fall back to matching the number as typed.
        $ofBox = fn (Builder $q) => $container
            ? ContainerNumbers::whereBelongsTo($q, $container)
            : $q->where('container_no', $containerNo);

        $gateIns = $ofBox(GateMovement::with(['yardJob.jobType', 'customer', 'grade', 'createdBy']))
            ->where('movement_type', 'in')
            ->orderBy('gate_in_time', 'desc')
            ->get();

        $allGateOuts = $ofBox(GateMovement::with(['customer', 'createdBy']))
            ->where('movement_type', 'out')
            ->orderBy('gate_out_time', 'asc')
            ->get();

        $gateOutMap = $this->buildGateOutMap($gateIns, $allGateOuts);

        $inquiries = $ofBox(Survey::query())
            ->orderBy('created_at', 'desc')
            ->get();

        $estimates = $ofBox(Estimate::query())
            ->with(['createdBy'])
            ->orderBy('estimate_date', 'desc')
            ->get();

        $workOrders = $ofBox(WorkOrder::query())
            ->with(['createdBy'])
            ->orderBy('created_at', 'desc')
            ->get();

        $storageRecords = YardStorage::where('container_id', optional($container)->id)
            ->orderBy('gate_in_date', 'desc')
            ->get();

        $reeferSessions = ReeferPlugSession::where('container_id', optional($container)->id)
            ->orderBy('plug_in_at', 'desc')
            ->get();

        $cycles = $gateIns->map(function (GateMovement $gateIn) use (
            $gateOutMap, $inquiries, $estimates, $workOrders, $storageRecords, $reeferSessions
        ) {
            $gateOut = $gateOutMap[$gateIn->id] ?? null;
            $yardJob = $gateIn->yardJob;

            $cycleInquiries = $inquiries->filter(function ($inq) use ($gateIn, $gateOut) {
                return $this->withinCycle($inq->created_at, $gateIn->gate_in_time, optional($gateOut)->gate_out_time);
            })->values();

            $inquiryIds = $cycleInquiries->pluck('id');

            $cycleEstimates = $estimates->filter(function ($est) use ($inquiryIds, $gateIn, $gateOut) {
                return $inquiryIds->contains($est->survey_id)
                    || $this->withinCycle($est->estimate_date, $gateIn->gate_in_time, optional($gateOut)->gate_out_time);
            })->values();

            $estimateIds = $cycleEstimates->pluck('id');

            $cycleWorkOrders = $workOrders->filter(function ($wo) use ($estimateIds, $gateIn, $gateOut) {
                return $estimateIds->contains($wo->estimate_id)
                    || $this->withinCycle($wo->created_at, $gateIn->gate_in_time, optional($gateOut)->gate_out_time);
            })->values();

            $cycleStorage = $storageRecords->filter(function ($sr) use ($gateIn, $gateOut) {
                return $this->withinCycle($sr->gate_in_date, $gateIn->gate_in_time, optional($gateOut)->gate_out_time);
            })->values();

            $cycleReefer = $reeferSessions->filter(function ($rs) use ($gateIn, $gateOut) {
                return $this->withinCycle($rs->plug_in_at, $gateIn->gate_in_time, optional($gateOut)->gate_out_time);
            })->values();

            return [
                'gate_in'     => $gateIn,
                'gate_out'    => $gateOut,
                'yard_job'    => $yardJob,
                'inquiries'   => $cycleInquiries,
                'estimates'   => $cycleEstimates,
                'work_orders' => $cycleWorkOrders,
                'storage'     => $cycleStorage,
                'reefer'      => $cycleReefer,
            ];
        });

        // ── Stats ─────────────────────────────────────────────────────────────
        $cycleDays = $cycles->map(function ($cycle) {
            $gi = $cycle['gate_in'];
            $go = $cycle['gate_out'];
            // Summed and averaged below, so a phantom figure from a reversed
            // pair would inflate a container's whole history rather than one row.
            return \App\Support\DaysInYard::between($gi->gate_in_time, $go?->gate_out_time) ?? 0;
        });

        $stats = [
            'total_visits'      => $gateIns->count(),
            'total_days'        => $cycleDays->sum(),
            'avg_days'          => $gateIns->count() > 0 ? (int) round($cycleDays->avg()) : 0,
            'longest_stay_days' => $cycleDays->max() ?? 0,
        ];

        // ── Financials ────────────────────────────────────────────────────────
        $estimatesByStatus = $estimates->groupBy('status')->map(fn ($g) => [
            'count' => $g->count(),
            'total' => (float) $g->sum('grand_total'),
        ]);

        // Storage-only invoices (via line items)
        $storageInvoiceIds = $ofBox(StorageInvoiceDetail::query())
            ->distinct()->pluck('storage_invoice_id');
        $storageInvoices = StorageInvoice::whereIn('id', $storageInvoiceIds)
            ->orderBy('invoice_date', 'desc')->get();

        // Storage + Handling invoices (via line items)
        $handlingInvoiceIds = $ofBox(StorageHandlingInvoiceLine::query())
            ->distinct()->pluck('invoice_id');
        $handlingInvoices = StorageHandlingInvoice::whereIn('id', $handlingInvoiceIds)
            ->orderBy('invoice_date', 'desc')->get();

        // Repair invoices, by line: a consolidated one covers many boxes, so
        // only this box's lines count. They keep their own currency.
        $repairInvoices = RepairInvoice::whereIn('id', $ofBox(RepairInvoiceLine::query())->distinct()->pluck('repair_invoice_id')
                ->merge($ofBox(RepairInvoice::query())->pluck('id'))->unique())
            ->orderBy('invoice_date', 'desc')->get();
        $repairShares = $ofBox(RepairInvoiceLine::query())->selectRaw('repair_invoice_id, SUM(gross_amount) as t')
            ->groupBy('repair_invoice_id')->pluck('t', 'repair_invoice_id');
        $repairShare = fn ($i) => in_array($i->status, ['cancelled', 'void'], true) ? 0.0
            : (float) ($i->billing_mode === 'periodic' ? ($repairShares[$i->id] ?? 0) : $i->grand_total);
        $repairBilled    = round($repairInvoices->sum($repairShare), 2);
        $repairBilledLkr = round($repairInvoices->sum(fn ($i) => $repairShare($i) * ((float) $i->exchange_rate ?: 1.0)), 2);

        // Reefer electricity invoices (via line items)
        $reeferInvoiceIds = $ofBox(ReeferElectricityInvoiceLine::query())
            ->distinct()->pluck('reefer_electricity_invoice_id');
        $reeferInvoices = ReeferElectricityInvoice::whereIn('id', $reeferInvoiceIds)
            ->orderBy('invoice_date', 'desc')->get();

        $financials = [
            // Estimate & WO summary (planned/approved work)
            'estimates_by_status'      => $estimatesByStatus,
            'approved_estimate'        => (float) ($estimatesByStatus->get('approved')['total'] ?? 0),
            'work_order_counts'        => $workOrders->groupBy('status')->map->count(),
            'total_work_orders'        => $workOrders->count(),
            // Storage ledger (raw YardStorage records, not yet invoiced view)
            'storage_ledger_total'     => (float) $storageRecords->sum('total_charge'),
            // Formal invoices per category
            'storage_invoices'         => $storageInvoices,
            'handling_invoices'        => $handlingInvoices,
            'repair_invoices'          => $repairInvoices,
            'reefer_invoices'          => $reeferInvoices,
            // Billed totals — invoice currency amount
            'storage_billed'           => (float) $storageInvoices->sum('total_amount'),
            'handling_billed'          => (float) $handlingInvoices->sum('total_amount'),
            'repair_billed'            => $repairBilled,
            'reefer_billed'            => (float) $reeferInvoices->sum('total_amount'),
            // Billed totals — LKR (total_value = amount converted to default currency)
            'storage_billed_lkr'       => (float) $storageInvoices->sum('total_value'),
            'handling_billed_lkr'      => (float) $handlingInvoices->sum('total_value'),
            'repair_billed_lkr'        => $repairBilledLkr,
            'reefer_billed_lkr'        => (float) $reeferInvoices->sum('total_value'),
            // Grand total in LKR across all invoice categories
            'total_billed'             => (float) (
                $storageInvoices->sum('total_amount') +
                $handlingInvoices->sum('total_amount') +
                $repairBilled +
                $reeferInvoices->sum('total_amount')
            ),
            'total_billed_lkr'         => (float) (
                $storageInvoices->sum('total_value') +
                $handlingInvoices->sum('total_value') +
                $repairBilledLkr +
                $reeferInvoices->sum('total_value')
            ),
        ];

        // ── Timeline ──────────────────────────────────────────────────────────
        $timeline = $this->buildTimeline($cycles);

        return [
            'container'    => $container,
            'container_no' => $container?->container_no ?? $containerNo,
            'cycles'       => $cycles,
            'total_visits' => $gateIns->count(),
            'stats'        => $stats,
            'financials'   => $financials,
            'timeline'     => $timeline,
        ];
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Pair each gate-in movement to its gate-out.
     *
     * The rule itself is {@see \App\Support\VisitPairing}, which
     * ContainerMrStatusService also calls. It used to be written out here and
     * again there, each with a comment saying it mirrored the other — and two
     * copies of a rule this subtle is a promise nobody can keep, because
     * getting them different puts a cycle's status on one row of this very
     * screen and its dates on another.
     *
     * @return array<int, GateMovement>  keyed by gate_in.id
     */
    private function buildGateOutMap(Collection $gateIns, Collection $gateOuts): array
    {
        return \App\Support\VisitPairing::pair($gateIns, $gateOuts);
    }

    /**
     * Build a flat, chronologically sorted timeline of all events across
     * all cycles for a container.  Newest events appear first.
     *
     * @return array<int, array>
     */
    private function buildTimeline(Collection $cycles): array
    {
        $events   = [];
        $total    = $cycles->count();

        foreach ($cycles as $idx => $cycle) {
            $gateIn  = $cycle['gate_in'];
            $gateOut = $cycle['gate_out'];
            $yardJob = $cycle['yard_job'];
            $visitNo = $total - $idx; // #1 = oldest, #N = newest

            if ($gateIn->gate_in_time) {
                $events[] = [
                    'ts'      => $gateIn->gate_in_time,
                    'type'    => 'gate_in',
                    'icon'    => 'bi-box-arrow-in-right',
                    'color'   => 'success',
                    'title'   => 'Gate In',
                    'sub'     => $yardJob
                        ? 'Job ' . $yardJob->job_no . ($yardJob->jobType ? ' · ' . $yardJob->jobType->type_short_code : '')
                        : null,
                    'meta'    => implode(' · ', array_filter([
                        optional($gateIn->customer)->name,
                        $gateIn->condition ? ucfirst(str_replace('_', ' ', $gateIn->condition)) : null,
                        $gateIn->size ? $gateIn->size . 'ft' : null,
                    ])),
                    'badge'   => null,
                    'visit'   => $visitNo,
                    'eir_ref' => $gateIn->id,
                ];
            }

            foreach ($cycle['inquiries'] as $inq) {
                $events[] = [
                    'ts'    => $inq->created_at,
                    'type'  => 'survey',
                    'icon'  => 'bi-clipboard-check',
                    'color' => 'warning',
                    'title' => 'Survey - ' . ($inq->survey_no ?? ('INQ-' . $inq->id)),
                    'sub'   => $inq->survey_type ? ucfirst(str_replace('_', ' ', $inq->survey_type)) : null,
                    'meta'  => null,
                    'badge' => $inq->status ? ucfirst($inq->status) : null,
                    'visit' => $visitNo,
                ];
            }

            foreach ($cycle['estimates'] as $est) {
                $amount = $est->grand_total ? number_format((float) $est->grand_total, 2) : null;
                $events[] = [
                    'ts'    => $est->estimate_date ?? $est->created_at,
                    'type'  => 'estimate',
                    'icon'  => 'bi-calculator',
                    'color' => 'info',
                    'title' => 'Estimate - ' . $est->estimate_no,
                    'sub'   => $amount ? ($est->currency ? $est->currency . ' ' . $amount : $amount) : null,
                    'meta'  => null,
                    'badge' => $est->status ? ucfirst($est->status) : null,
                    'visit' => $visitNo,
                ];
            }

            foreach ($cycle['work_orders'] as $wo) {
                $events[] = [
                    'ts'    => $wo->created_at,
                    'type'  => 'work_order',
                    'icon'  => 'bi-tools',
                    'color' => 'primary',
                    'title' => 'Work Order - ' . $wo->wo_no,
                    'sub'   => null,
                    'meta'  => null,
                    'badge' => $wo->status ? ucfirst(str_replace('_', ' ', $wo->status)) : null,
                    'visit' => $visitNo,
                ];
            }

            foreach ($cycle['storage'] as $sr) {
                if ($sr->gate_in_date) {
                    $events[] = [
                        'ts'    => $sr->gate_in_date,
                        'type'  => 'storage',
                        'icon'  => 'bi-archive',
                        'color' => 'secondary',
                        'title' => 'Storage Period',
                        'sub'   => $sr->gate_out_date
                            ? 'Until ' . $sr->gate_out_date->format('d M Y') . ' · ' . ($sr->total_days ?? '?') . ' days'
                            : 'Ongoing',
                        'meta'  => $sr->total_charge ? number_format((float) $sr->total_charge, 2) : null,
                        'badge' => $sr->billing_status ? ucfirst($sr->billing_status) : null,
                        'visit' => $visitNo,
                    ];
                }
            }

            foreach ($cycle['reefer'] as $rs) {
                if ($rs->plug_in_at) {
                    $events[] = [
                        'ts'    => $rs->plug_in_at,
                        'type'  => 'reefer',
                        'icon'  => 'bi-thermometer-snow',
                        'color' => 'info',
                        'title' => 'Reefer Plug In',
                        'sub'   => $rs->set_temp_c !== null ? 'Set temp: ' . $rs->set_temp_c . '°C' : null,
                        'meta'  => null,
                        'badge' => $rs->status ?? null,
                        'visit' => $visitNo,
                    ];
                }
            }

            if ($gateOut?->gate_out_time) {
                $events[] = [
                    'ts'    => $gateOut->gate_out_time,
                    'type'  => 'gate_out',
                    'icon'  => 'bi-box-arrow-right',
                    'color' => 'danger',
                    'title' => 'Gate Out',
                    'sub'   => $yardJob ? 'Job ' . $yardJob->job_no . ' closed' : null,
                    'meta'  => implode(' · ', array_filter([
                        $gateOut->vehicle_plate,
                        $gateOut->driver_name,
                    ])),
                    'badge' => null,
                    'visit' => $visitNo,
                ];
            }
        }

        // Sort newest first
        usort($events, fn ($a, $b) => $b['ts']->timestamp <=> $a['ts']->timestamp);

        return $events;
    }

    private function withinCycle(mixed $date, mixed $from, mixed $until): bool
    {
        if (!$date || !$from) {
            return false;
        }
        $ts      = is_string($date) ? strtotime($date) : $date->timestamp;
        $fromTs  = is_string($from) ? strtotime($from) : $from->timestamp;
        $untilTs = $until
            ? (is_string($until) ? strtotime($until) : $until->timestamp)
            : PHP_INT_MAX;

        return $ts >= $fromTs && $ts <= $untilTs;
    }
}
