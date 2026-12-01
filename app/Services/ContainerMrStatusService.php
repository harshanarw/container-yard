<?php

namespace App\Services;

use App\Models\CargoTransfer;
use App\Models\Container;
use App\Models\ContainerHire;
use App\Models\ContainerHold;
use App\Models\Estimate;
use App\Models\GateMovement;
use App\Models\Survey;
use App\Models\RepairCategory;
use App\Models\WorkOrder;
use App\Support\MrStatus;
use App\Support\MrStatusCatalogue as Cat;
use App\Support\MrStatusContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The single source of truth for "what is this container waiting on?".
 *
 * `containers.status` answers *where* a container is (in the yard, in repair,
 * released). This answers *what stage of work* it is at, in the vocabulary of
 * the job type that brought it in — which is the question the yard actually
 * asks and the one no existing field could answer.
 *
 * resolve() runs no queries. It decides purely from an MrStatusContext that a
 * caller assembled, which is what makes the ladder testable as a table of
 * plain cases and lets a paginated page resolve from a handful of queries
 * rather than a handful per row.
 */
class ContainerMrStatusService
{
    /**
     * Memoised — unlike the age thresholds, this is a query rather than a
     * cached settings read, and the backfill resolves it once per container.
     *
     * The same singleton caveat applies: editing a repair category will not be
     * seen until the container is rebuilt (every request under PHP-FPM; a
     * worker restart under Octane). Accepted because repair categories are
     * master data that changes about never, where thresholds are a setting
     * operators are expected to tune.
     */
    private ?array $washCategoryIds = null;


    // ─────────────────────────────────────────────────────────────────────────
    // Resolution
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Decide the status for one gate-in cycle.
     *
     * First match wins. The order is the design: later stages override the
     * earlier ones they grew out of, so an open work order beats the survey
     * that produced it.
     */
    public function resolve(MrStatusContext $ctx): MrStatus
    {
        [$code, $lane, $since] = $this->ladder($ctx);

        $otherLanes = array_values(array_diff($ctx->activeLanes(), [$lane]));

        return new MrStatus(
            code:        $code,
            lane:        $lane,
            since:       $since ? Carbon::parse($since) : null,
            modifiers:   $this->modifiersFor($ctx, $code, $since),
            exportReady: $this->isExportReady($ctx, $code),
            otherLanes:  $otherLanes,
            expiresAt:   $this->expiresAt($ctx),
        );
    }

    /**
     * The date this verdict stops being true on its own.
     *
     * Every other rung of the ladder moves because a row was saved, so an
     * observer catches it. A reefer's PTI is the exception: it lapses because a
     * date passed, and nothing saves. Recording the boundary lets a query ask
     * "is this still true?" at read time — which is exact — instead of a
     * nightly job re-deciding it, which is stale for up to a day.
     *
     * Null means the stored verdict cannot age out by itself.
     */
    private function expiresAt(MrStatusContext $ctx): ?Carbon
    {
        if (! $ctx->isReefer() || ! $ctx->ptiValidUntil) {
            return null;
        }

        // Normalised to the start of the day so an unchanged PTI never looks
        // like a change and churns the row on every refresh.
        return $ctx->ptiValidUntil->copy()->startOfDay();
    }

    /**
     * The ladder. Returns [code, lane, since].
     *
     * @return array{0:string,1:?string,2:mixed}
     */
    private function ladder(MrStatusContext $ctx): array
    {
        // 0 — Committed elsewhere, and not the yard's to work on. Three states,
        //     because a shipping line's stock statement has to say which:
        //
        //       leased in + re-let — the yard took it from the line and has
        //                            since put it out with a renter, so it is
        //                            not even on the ground
        //       leased in          — the yard has it, on hire from the line
        //       on hire            — the yard gave it to a customer
        //
        //     The first two are tested before the third because a leased-in box
        //     that is also re-let is both, and "On hire" alone would not tell
        //     the line their container has left the yard.
        //
        //     This sits above the closed-cycle rung, which is otherwise the
        //     first thing tested, because the two questions a shipping line
        //     asks about its container — "is it on your ground?" and "is it
        //     still with you?" — have different answers during a rental. The
        //     yard holds the box on hire from the line, re-lets it to a
        //     customer, and the customer drives it away: there is a real
        //     gate-out, so the cycle is closed, and yet the container is very
        //     much still the yard's responsibility and must keep appearing on
        //     the line's stock with storage suspended and the reason showing.
        //
        //     Before the gate allowed a rented container out this could not
        //     arise — the release was refused — so the closed rung was reached
        //     first and read GATED_OUT, which for a box the yard is paying rent
        //     on would drop it off the line's statement mid-lease.
        //
        //     Only an *active* agreement reaches here. Once the lease is
        //     off-hired and the letting closed, an ordinary gate-out falls
        //     straight through to rung 1 exactly as it always did.
        if ($ctx->isLeasedIn()) {
            return $ctx->isOnHire()
                ? [Cat::LEASED_IN_RENTED_OUT, null, $ctx->activeHire?->on_hire_date]
                : [Cat::LEASED_IN, null, $ctx->activeLeaseIn?->on_hire_date];
        }

        if ($ctx->isOnHire()) {
            return [Cat::ON_HIRE, null, $ctx->activeHire?->on_hire_date];
        }

        // 1 — The cycle is over. Whatever happened during it is now history.
        //     Two ways to be over. A recorded gate-out is the ordinary one. The
        //     other is a container the master calls released with no movement
        //     history at all — an imported or legacy row — which otherwise falls
        //     past every rung below and reads "In yard — awaiting disposition".
        //     It keeps its own code so those rows stay countable and fixable
        //     rather than merging into real gate-outs; `since` is deliberately
        //     null, because nothing here knows when the box actually left.
        if ($ctx->isClosed()) {
            return [Cat::GATED_OUT, null, $ctx->gateOut?->gate_out_time];
        }

        if ($ctx->isReleasedWithoutMovements()) {
            return [Cat::RELEASED_NO_MOVEMENT, null, null];
        }

        // 2 — Written off. Beats any repair still nominally in flight, because
        //     a scrapped box must never read as work-in-progress.
        if ($ctx->surveyRecommends('scrap')) {
            $inq = $ctx->latestSurvey();

            return [Cat::CONDEMNED, null, $inq?->inspection_date ?? $inq?->created_at];
        }

        // 3 — (The commitment tests were here and now run as rung 0, above the
        //     closed-cycle test. See the note there.)

        // 4 — QC rejected it. The one state where a container looks finished and
        //     is not, so it outranks every completed-work branch below.
        if ($wo = $ctx->workOrderWithStatus('rejected')) {
            return [Cat::QC_FAILED, $ctx->laneForWorkOrder($wo), $wo->qc_at];
        }

        // 5 — Work started then stopped.
        if ($wo = $ctx->workOrderWithStatus('on_hold')) {
            return [Cat::REPAIR_ON_HOLD, $ctx->laneForWorkOrder($wo), $wo->started_date ?? $wo->updated_at];
        }

        // 6 — Work happening right now.
        if ($wo = $ctx->workOrderWithStatus('in_progress')) {
            $lane = $ctx->laneForWorkOrder($wo);

            return [
                $lane === Cat::LANE_WASH ? Cat::WASH_IN_PROGRESS : Cat::REPAIR_IN_PROGRESS,
                $lane,
                $wo->started_date ?? $wo->created_at,
            ];
        }

        // 7 — Work finished, waiting on the supervisor to sign it off.
        if ($wo = $ctx->workOrderWithStatus('completed')) {
            return [Cat::AWAITING_QC, $ctx->laneForWorkOrder($wo), $wo->completed_date ?? $wo->updated_at];
        }

        // 8 — Raised but not started.
        if ($wo = $ctx->workOrderWithStatus('pending')) {
            $lane = $ctx->laneForWorkOrder($wo);

            return [
                $lane === Cat::LANE_WASH ? Cat::WASH_SCHEDULED : Cat::REPAIR_SCHEDULED,
                $lane,
                $wo->created_at,
            ];
        }

        // 9 — Approved, but no work order has actually run. This is the gap
        //     where jobs quietly stall, so it gets its own status.
        //
        //     The guard is "nothing has run", not "nothing is live": a closed
        //     work order means the repair finished, and that belongs to rung 14
        //     below. Testing only for a live work order would leave every
        //     repaired container reading "awaiting work order" forever. Work
        //     orders that were all cancelled still land here — the work was
        //     approved and still needs raising.
        if (! $ctx->hasOpenWorkOrder()
            && $ctx->closedWorkOrders()->isEmpty()
            && ($est = $ctx->estimateWithStatus('approved', 'partially_approved'))) {
            return [Cat::ESTIMATE_APPROVED, Cat::LANE_REPAIR, $est->approved_date ?? $est->estimate_date];
        }

        // 10 — The customer said no.
        if ($ctx->latestEstimate()?->status === 'rejected') {
            $est = $ctx->latestEstimate();

            return [Cat::ESTIMATE_REJECTED, Cat::LANE_REPAIR, $est->updated_at ?? $est->estimate_date];
        }

        // 10b — The customer asked for changes: it is being priced again. Before
        //       rung 11, so an older estimate still with them does not hide it.
        if ($ctx->latestEstimate()?->status === 'returned') {
            $est = $ctx->latestEstimate();

            return [Cat::ESTIMATE_PENDING, Cat::LANE_REPAIR, $est->updated_at ?? $est->estimate_date];
        }

        // 11 — With the customer, awaiting a decision. Only an estimate says so,
        //      never the survey's status: that could say "estimate sent" for a
        //      draft nobody had sent.
        if ($est = $ctx->estimateWithStatus('sent', 'under_review')) {
            return [Cat::ESTIMATE_SENT, Cat::LANE_REPAIR, $est->sent_at ?? $est->estimate_date];
        }
        // 12 — Being priced, or needing to be.
        if ($est = $ctx->estimateWithStatus('draft')) {
            return [Cat::ESTIMATE_PENDING, Cat::LANE_REPAIR, $est->estimate_date ?? $est->created_at];
        }
        if ($ctx->surveyRecommends('repair') && $ctx->estimates->isEmpty()) {
            $inq = $ctx->latestSurvey();

            return [Cat::ESTIMATE_PENDING, Cat::LANE_REPAIR, $inq?->inspection_date ?? $inq?->created_at];
        }

        // 13 — Survey underway.
        if ($ctx->hasOpenSurvey()) {
            $inq = $ctx->surveys->first(
                fn ($i) => in_array($i->status, ['open', 'in_progress'], true)
            );

            return [Cat::SURVEY_IN_PROGRESS, Cat::LANE_REPAIR, $inq?->inspection_date ?? $inq?->created_at];
        }

        // 14 — Everything raised this cycle ran to a QC pass.
        $closed = $ctx->closedWorkOrders();
        if ($closed->isNotEmpty() && ! $ctx->hasOpenWorkOrder()) {
            $last = $closed->first();
            $lane = $ctx->laneForWorkOrder($last);

            return [
                $lane === Cat::LANE_WASH ? Cat::WASHED : Cat::REPAIRED_AVAILABLE,
                $lane,
                $last->qc_at ?? $last->completed_date,
            ];
        }

        // 15 — Surveyed and found not to need work.
        if ($ctx->surveyRecommends('no_action', 'monitor') && $ctx->workOrders->isEmpty()) {
            $inq = $ctx->latestSurvey();

            return [Cat::SOUND_AVAILABLE, null, $inq?->inspection_date ?? $inq?->created_at];
        }

        // 16 — Allocated to a booking. Committed stock, not free stock.
        if ($ctx->container->status === 'reserved') {
            return [Cat::RESERVED, null, $ctx->container->reserved_at ?? $ctx->container->status_changed_at];
        }

        // 17 — Standing in for another box while its cargo is cross-stuffed.
        if ($ctx->activeTransfer !== null) {
            return [Cat::TRANSFER_IN_PROGRESS, Cat::LANE_TRANSFER, $ctx->activeTransfer->transfer_date];
        }

        // 18 — Reefer with no live PTI. Ranked below repair deliberately: a
        //      reefer mid-repair should read "repair in progress", not "PTI due".
        //      An expired PTI still suppresses export readiness and still shows
        //      as a chip, so ranking it low loses nothing.
        if (($ctx->isReefer() || $ctx->jobTypeAllows('reefer_applicable'))
            && $ctx->ptiApplies()
            && ! $ctx->ptiValid) {
            return $ctx->container->pti_status === 'failed'
                ? [Cat::PTI_FAILED, Cat::LANE_REEFER, $ctx->container->pti_at]
                : [Cat::PTI_DUE, Cat::LANE_REEFER, $ctx->container->pti_at ?? $ctx->gateIn?->gate_in_time];
        }

        // 19 — The job type says it should be surveyed and nothing has been.
        if ($ctx->jobTypeAllows('survey_applicable') && ! $ctx->hasSurvey()) {
            return [Cat::AWAITING_SURVEY, Cat::LANE_REPAIR, $ctx->gateIn?->gate_in_time];
        }

        // 20 — Here purely to sit.
        if ($ctx->isStorageOnly()) {
            return [Cat::IN_STORAGE, Cat::LANE_STORAGE, $ctx->gateIn?->gate_in_time];
        }

        // 21 — In the yard with no chain attached to it. Never a confident
        //      wrong answer: an incomplete history lands here by design.
        return [Cat::AWAITING_DISPOSITION, Cat::LANE_HANDLING, $ctx->gateIn?->gate_in_time];
    }

    /**
     * Facts that are true alongside the status rather than instead of it.
     *
     * A container can be under repair *and* under customs hold; collapsing the
     * two into one value loses the half that matters at the gate.
     */
    private function modifiersFor(MrStatusContext $ctx, string $code, mixed $since): array
    {
        $modifiers = [];

        if ($ctx->isHeld()) {
            $modifiers[] = Cat::MODIFIER_HELD;
            foreach ($ctx->holdTypes() as $type) {
                $modifiers[] = 'hold_' . $type;
            }
        }

        if ($ctx->isReefer() && $ctx->ptiApplies() && ! $ctx->ptiValid
            && ! in_array($code, [Cat::PTI_DUE, Cat::PTI_FAILED], true)) {
            $modifiers[] = Cat::MODIFIER_PTI_EXPIRED;
        }

        $threshold = $ctx->ageThresholds[$code] ?? null;
        if ($threshold !== null && $since) {
            if ((int) Carbon::parse($since)->diffInDays(Carbon::now()) > $threshold) {
                $modifiers[] = Cat::MODIFIER_OVERDUE;
            }
        }

        return $modifiers;
    }

    /**
     * Free to leave on an export booking.
     *
     * 'reserved' is deliberately excluded — allocated stock is committed, not
     * free. Screens that want *allocatable* stock want export-ready plus their
     * own reservations, which stays a screen-level concern.
     */
    private function isExportReady(MrStatusContext $ctx, string $code): bool
    {
        if (Cat::group($code) !== Cat::GROUP_READY) {
            return false;
        }

        // Belt and braces alongside the group check above: a committed box
        // never resolves to a READY code today, but if a future rung moved
        // above the commitment rungs this would still be the right answer.
        // Leased in counts -- the box is the yard's to use, not to release.
        if ($ctx->isHeld() || $ctx->isOnHire() || $ctx->isLeasedIn()) {
            return false;
        }

        if (! in_array($ctx->container->status, ['available', 'in_yard'], true)) {
            return false;
        }

        return ! $ctx->isReefer() || $ctx->ptiValid;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Projection — the ONLY writer of the mr_status columns
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Recompute a container's status and write both projections.
     *
     * Idempotent: writes nothing when the stored values already match, so hooks
     * can call it freely and the reconcile can run daily without churn.
     *
     * Saves quietly on purpose. These columns are derived, not user actions —
     * auditing them would bury the real edits, and firing model events here
     * would have the projection observer re-enter this method.
     *
     * @return bool true when something actually changed.
     */
    public function refresh(Container $container): bool
    {
        $this->resolveAndSync($container, $changed);

        return (bool) $changed;
    }

    /**
     * Resolve for display *and* correct the stored projection, in one pass.
     *
     * For callers that need the result as well as the write — the survey
     * detail view re-derives live so the screen an operator opens to check a
     * specific box is never stale, and it wants the MrStatus to render. Doing
     * both from a single resolution keeps that page at one derivation rather
     * than two.
     *
     * @param bool|null $changed set to whether anything was actually written
     */
    public function resolveAndSync(Container $container, ?bool &$changed = null): MrStatus
    {
        $ctx    = $this->contextForContainer($container);
        $status = $this->resolve($ctx);

        $changed = $this->writeContainerProjection($container, $status);

        // While a cycle is open the two projections agree by construction: the
        // open gate-in row IS the current cycle.
        if ($ctx->gateIn && $this->writeGateInProjection($ctx->gateIn, $status)) {
            $changed = true;
        }

        return $status;
    }

    /**
     * Write the cycle projection for a batch of gate-in rows, history included.
     *
     * refresh() only covers a container's *current* cycle. Container Inquiry
     * lists closed cycles too, and each must show what that visit ended as — so
     * the backfill and the reconcile drive historical rows through here.
     *
     * @param  Collection<int,GateMovement> $gateIns
     * @return int number of rows changed
     */
    public function refreshGateIns(Collection $gateIns): int
    {
        $resolved = $this->forGateIns($gateIns);
        $changed  = 0;

        foreach ($gateIns as $gateIn) {
            $status = $resolved[$gateIn->id] ?? null;

            if ($status && $this->writeGateInProjection($gateIn, $status)) {
                $changed++;
            }
        }

        return $changed;
    }

    private function writeContainerProjection(Container $container, MrStatus $status): bool
    {
        $new = $status->toProjection();

        if (! $this->differs($container, $new)) {
            return false;
        }

        $container->forceFill($new)->saveQuietly();

        return true;
    }

    private function writeGateInProjection(GateMovement $gateIn, MrStatus $status): bool
    {
        $new = [
            'mr_status'       => $status->code,
            'mr_status_group' => $status->group(),
            // Carried so the list can word a shared code by its lane — without
            // it, a wash on hold reads "Repair on hold".
            'mr_lane'         => $status->lane,
            'mr_status_at'    => $status->since,
        ];

        if (! $this->differs($gateIn, $new)) {
            return false;
        }

        $gateIn->forceFill($new)->saveQuietly();

        return true;
    }

    /** Would writing $new change anything? Keeps refresh() idempotent. */
    private function differs($model, array $new): bool
    {
        foreach ($new as $key => $value) {
            $current = $model->getAttribute($key);

            if ($value instanceof Carbon || $current instanceof Carbon) {
                $a = $current instanceof Carbon ? $current->toDateTimeString() : (string) $current;
                $b = $value instanceof Carbon ? $value->toDateTimeString() : (string) $value;

                if ($a !== $b) {
                    return true;
                }

                continue;
            }

            if (is_bool($value)) {
                if ((bool) $current !== $value) {
                    return true;
                }

                continue;
            }

            if ($current !== $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Why repair is holding this container, in terms an operator can act on.
     *
     * The gate-out block used to say only "it is under repair — complete or
     * close the work order first", which tells someone standing at the gate
     * nothing about *what* to chase. This names the work order and the stage it
     * is stuck at.
     *
     * Returns null when no open work order explains it — the container is then
     * stranded at in_repair with nothing to close, which is what
     * containers:fix-repair-status exists for, and the caller should keep its
     * existing wording.
     */
    public function repairBlockDetail(Container $container): ?string
    {
        $wo = WorkOrder::where('container_id', $container->id)
            ->whereNotIn('status', ['closed', 'cancelled'])
            ->orderByRaw("FIELD(status, 'rejected', 'on_hold', 'in_progress', 'completed', 'pending')")
            ->orderByDesc('id')
            ->first();

        if (! $wo) {
            return null;
        }

        $status = $this->forContainer($container);

        return "{$wo->wo_no} - {$status->label()}";
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Query predicates — so filters and the resolver never drift apart
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Filter by status code. Works on either projection, because both columns
     * are named the same — pass a containers query or a gate_movements one.
     */
    public function scopeFor($query, string $code)
    {
        return $query->where('mr_status', $code);
    }

    /** Filter by status group (pending / in_progress / ready / blocked / …). */
    public function scopeForGroup($query, string $group)
    {
        return $query->where('mr_status_group', $group);
    }

    /**
     * Containers free to leave on an export booking. Containers query only.
     *
     * Delegates to Container::scopeExportReady rather than restating the
     * predicate: two copies of "what counts as ready" is precisely the drift
     * this projection exists to avoid.
     */
    public function scopeExportReady($query)
    {
        return $query->exportReady();
    }

    /**
     * Containers whose stored status rested on something dated that has since
     * passed — today, a reefer with a lapsed PTI. Containers query only.
     */
    public function scopeStatusExpired($query)
    {
        return $query->statusExpired();
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Loading
    // ─────────────────────────────────────────────────────────────────────────

    /** Current status for one container, from its open cycle. */
    public function forContainer(Container $container): MrStatus
    {
        return $this->resolve($this->contextForContainer($container));
    }

    /**
     * Assemble the context for a container's current (open) cycle.
     *
     * The open cycle is the latest gate-in with no matching gate-out. A
     * container that is not in the yard has no open cycle, and resolves against
     * its last gate-out.
     */
    public function contextForContainer(Container $container): MrStatusContext
    {
        $movements = GateMovement::where('container_id', $container->id)
            ->with('yardJob.jobType')
            ->get();

        $gateIns  = $movements->where('movement_type', 'in')->values();
        $gateOuts = $movements->where('movement_type', 'out')->values();

        // The current cycle is the newest gate-in; pairing needs all of them,
        // because which gate-out belongs to which visit depends on the ones
        // around it.
        $gateIn = $gateIns->sortByDesc(fn ($g) => [$g->gate_in_time?->timestamp ?? 0, $g->id])->first();

        $gateOut = $gateIn
            ? ($this->pairGateOuts($gateIns, $gateOuts)[$gateIn->id] ?? null)
            : null;

        $from  = $gateIn?->gate_in_time;
        $until = $gateOut?->gate_out_time;

        // Both PTI facts from one lookup — the same path the batch loader uses,
        // so a single container and a whole page cannot disagree.
        $pti = $this->ptiStateFor(collect([$container->id => $container]))[$container->id] ?? null;

        $surveys   = $this->cycleScoped(Survey::where('container_id', $container->id), 'created_at', $from, $until)->get();
        $estimates = Estimate::where('container_id', $container->id)->where('status', '!=', 'cancelled')->get();

        return new MrStatusContext(
            container:       $container,
            gateIn:          $gateIn,
            gateOut:         $gateOut,
            jobType:         $this->jobTypeFor($gateIn),
            surveys:         $surveys,
            estimates:       $from || $until ? $this->estimatesWithin($estimates, $surveys, $from, $until) : $estimates,
            workOrders:      $this->cycleScoped(WorkOrder::where('container_id', $container->id), 'created_at', $from, $until)->get(),
            activeHolds:     ContainerHold::where('container_id', $container->id)->whereNull('cleared_at')->get(),
            activeHire:      ContainerHire::where('container_id', $container->id)->where('status', 'active')->first(),
            activeLeaseIn:   \App\Models\LessorOnHire::where('container_id', $container->id)
                                 ->where('status', 'active')->first(),
            activeTransfer:  $this->activeTransferFor($container),
            ptiValid:        $pti['valid'] ?? false,
            washCategoryIds: $this->washCategoryIds(),
            ptiValidUntil:   $pti['until'] ?? null,
            ageThresholds:   $this->ageThresholds(),
        );
    }

    /**
     * Resolve a whole page of gate-in movements at once.
     *
     * One query per chain for the entire page rather than one per row — the
     * Container Inquiry list paginates gate-in movements, so a per-row derivation would
     * be four or five extra queries every page.
     *
     * @param  Collection<int,GateMovement> $gateIns
     * @return array<int,MrStatus>          keyed by gate-in id
     */
    public function forGateIns(Collection $gateIns): array
    {
        if ($gateIns->isEmpty()) {
            return [];
        }

        $containerIds = $gateIns->pluck('container_id')->filter()->unique()->values();

        $containers = Container::whereIn('id', $containerIds)->get()->keyBy('id');

        // Everything below is found and grouped by container, not by number
        // text (Rule 7.1), so a box renumbered mid-visit is still one box.
        $ofBoxes = fn (string $model) => \App\Support\ContainerNumbers::groupByContainer(
            \App\Support\ContainerNumbers::whereBelongsTo($model::query(), $containers)->get(),
            $containers,
        );

        // Every movement for these containers, not just the page's gate-ins:
        // which gate-out closed a visit depends on the visits around it, so a
        // page-local view would mis-pair the first and last rows on the page.
        $movements = $ofBoxes(GateMovement::class);

        $gateOutMap = [];
        foreach ($movements as $perContainer) {
            $gateOutMap += $this->pairGateOuts(
                $perContainer->where('movement_type', 'in')->values(),
                $perContainer->where('movement_type', 'out')->values(),
            );
        }

        $surveys  = $ofBoxes(Survey::class);
        $estimates  = $ofBoxes(Estimate::class)->map(fn ($rows) => $rows->where('status', '!=', 'cancelled')->values());
        $workOrders = $ofBoxes(WorkOrder::class);

        $holds = ContainerHold::whereIn('container_id', $containerIds)
            ->whereNull('cleared_at')->get()->groupBy('container_id');

        $hires = ContainerHire::whereIn('container_id', $containerIds)
            ->where('status', 'active')->get()->keyBy('container_id');

        // One query for the page, like the hires above. A container can carry
        // both at once -- leased in from the line and re-let onward -- and the
        // ladder needs both to tell those two states apart.
        $leases = \App\Models\LessorOnHire::whereIn('container_id', $containerIds)
            ->where('status', 'active')->get()->keyBy('container_id');

        $transfers = CargoTransfer::where('status', 'active')
            ->where(fn ($q) => $q->whereIn('source_container_id', $containerIds)
                                 ->orWhereIn('substitute_container_id', $containerIds))
            ->get();

        $ptiState   = $this->ptiStateFor($containers);
        $washIds    = $this->washCategoryIds();
        $thresholds = $this->ageThresholds();

        $out = [];

        foreach ($gateIns as $gateIn) {
            $container = $containers->get($gateIn->container_id);
            if (! $container) {
                continue;
            }

            $from    = $gateIn->gate_in_time;
            $gateOut = $gateOutMap[$gateIn->id] ?? null;
            $until   = $gateOut?->gate_out_time;
            $visitSurveys = $this->within($surveys->get($container->id), 'created_at', $from, $until);

            $out[$gateIn->id] = $this->resolve(new MrStatusContext(
                container:       $container,
                gateIn:          $gateIn,
                gateOut:         $gateOut,
                jobType:         $this->jobTypeFor($gateIn),
                surveys:         $visitSurveys,
                estimates:       $this->estimatesWithin($estimates->get($container->id), $visitSurveys, $from, $until),
                workOrders:      $this->within($workOrders->get($container->id), 'created_at', $from, $until),
                activeHolds:     $holds->get($container->id) ?? collect(),
                activeHire:      $hires->get($container->id),
                activeLeaseIn:   $leases->get($container->id),
                activeTransfer:  $transfers->first(fn ($t) => (int) $t->source_container_id === (int) $container->id
                                                          || (int) $t->substitute_container_id === (int) $container->id),
                ptiValid:        $ptiState[$container->id]['valid'] ?? false,
                washCategoryIds: $washIds,
                ptiValidUntil:   $ptiState[$container->id]['until'] ?? null,
                ageThresholds:   $thresholds,
            ));
        }

        return $out;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Pair each gate-in with the gate-out that closed its visit.
     *
     * The rule itself is {@see \App\Support\VisitPairing}, which Container
     * Inquiry also calls. It used to be written out here and again there, each
     * with a comment saying it mirrored the other — and two copies of a rule
     * this subtle is a promise nobody can keep, because getting them different
     * puts a cycle's status on one row and its dates on another.
     *
     * Kept as a method because it is part of this service's public surface and
     * its tests exercise the pairing through it.
     *
     * @param  Collection<int,GateMovement> $gateIns
     * @param  Collection<int,GateMovement> $gateOuts
     * @return array<int,GateMovement>      keyed by gate-in id
     */
    public function pairGateOuts(Collection $gateIns, Collection $gateOuts): array
    {
        return \App\Support\VisitPairing::pair($gateIns, $gateOuts);
    }

    /** The job type behind a gate-in, without lazy-loading during resolution. */
    private function jobTypeFor(?GateMovement $gateIn)
    {
        if (! $gateIn) {
            return null;
        }

        if ($gateIn->relationLoaded('yardJob') && $gateIn->yardJob?->relationLoaded('jobType')) {
            return $gateIn->yardJob->jobType;
        }

        return $gateIn->job_type_id
            ? \App\Models\YardJobType::find($gateIn->job_type_id)
            : $gateIn->yardJob?->jobType;
    }

    /** Window a query to one gate-in cycle. */
    private function cycleScoped($query, string $column, $from, $until)
    {
        return $query
            ->when($from, fn ($q) => $q->where($column, '>=', $from))
            ->when($until, fn ($q) => $q->where($column, '<=', $until));
    }

    /**
     * One visit's estimates: those of its surveys, whatever their date, and
     * those dated in it.
     *
     * The estimate date has no time, so on the day the box arrived it reads as
     * midnight, before the gate-in. On that day the time the estimate was made
     * decides, which also keeps two visits on one day apart.
     */
    private function estimatesWithin(?Collection $estimates, Collection $surveys, $from, $until): Collection
    {
        if (! $estimates || ! $from) {
            return collect();
        }

        $surveyIds = $surveys->pluck('id');
        $from      = Carbon::parse($from);
        $until     = $until ? Carbon::parse($until) : null;

        return $estimates->filter(function ($e) use ($surveyIds, $from, $until) {
            if ($e->survey_id && $surveyIds->contains($e->survey_id)) {
                return true;
            }
            if (! $e->estimate_date) {
                return false;
            }
            $at = $e->estimate_date->isSameDay($from) && $e->created_at ? $e->created_at : $e->estimate_date;

            return $at->gte($from) && (! $until || $at->lte($until));
        })->values();
    }

    /** Window an already-loaded collection to one gate-in cycle. */
    private function within(?Collection $records, string $column, $from, $until): Collection
    {
        if (! $records || ! $from) {
            return collect();
        }

        $fromTs  = $from instanceof Carbon ? $from->timestamp : Carbon::parse($from)->timestamp;
        $untilTs = $until
            ? ($until instanceof Carbon ? $until->timestamp : Carbon::parse($until)->timestamp)
            : PHP_INT_MAX;

        return $records->filter(function ($r) use ($column, $fromTs, $untilTs) {
            $value = $r->{$column};
            if (! $value) {
                return false;
            }
            $ts = $value instanceof Carbon ? $value->timestamp : Carbon::parse($value)->timestamp;

            return $ts >= $fromTs && $ts <= $untilTs;
        })->values();
    }

    /**
     * PTI state for a set of containers, in one query rather than one each.
     *
     * Returns both facts together because they are read together: whether the
     * PTI is live *now*, and the date it lapses. The second is what gets stored
     * so a query can re-decide the first at read time.
     *
     * @return array<int,array{valid:bool,until:?Carbon}> keyed by container id
     */
    private function ptiStateFor(Collection $containers): array
    {
        $reefers = $containers->filter(fn (Container $c) => $c->isReefer());

        if ($reefers->isEmpty()) {
            return [];
        }

        $latest = \App\Models\ReeferPtiInspection::whereIn('container_id', $reefers->keys())
            ->where('result', 'pass')
            ->orderByDesc('inspected_at')
            ->get()
            ->groupBy('container_id');

        $out = [];
        foreach ($reefers as $id => $container) {
            $pti = $latest->get($id)?->first();

            // valid_until is inclusive — the PTI stays valid through that whole
            // day, matching Container::hasValidPti().
            $out[$id] = [
                'valid' => $container->pti_status === 'passed'
                    && $pti
                    && (! $pti->valid_until || ! $pti->valid_until->lt(Carbon::today())),
                'until' => $pti?->valid_until,
            ];
        }

        return $out;
    }

    private function activeTransferFor(Container $container): ?CargoTransfer
    {
        return CargoTransfer::where('status', 'active')
            ->where(fn ($q) => $q->where('source_container_id', $container->id)
                                 ->orWhere('substitute_container_id', $container->id))
            ->first();
    }

    /**
     * The effective overdue thresholds: operator settings over shipped defaults.
     *
     * Merged key by key, so a yard that tunes two stages keeps the defaults for
     * the rest, and a stage added to the catalogue later works immediately
     * without anyone revisiting the settings screen.
     *
     * Non-positive values are dropped rather than stored as zero — "0 days"
     * would flag everything the moment it entered the stage, which is never
     * what an operator means. Clearing the box means "don't flag this stage".
     *
     * @return array<string,int>
     */
    public function ageThresholds(): array
    {
        // Deliberately not memoised on the instance. This service is bound as a
        // singleton, so an instance memo would freeze the thresholds for the
        // life of the container — an operator saving new ones would not see
        // them apply, and under Octane, where singletons outlive a request,
        // that would persist until the worker restarted.
        //
        // Re-reading is cheap: CompanySetting::current() is itself cached, so
        // this costs a cache hit and a merge of a sixteen-key array. forGateIns
        // resolves it once per batch rather than once per row.
        return array_merge(
            Cat::AGE_THRESHOLD_DAYS,
            collect(\App\Models\CompanySetting::current()->mr_age_thresholds ?? [])
                ->filter(fn ($days, $code) => is_numeric($days) && (int) $days > 0
                    && array_key_exists($code, Cat::CATALOGUE))
                ->map(fn ($days) => (int) $days)
                ->all()
        );
    }

    /** Repair categories that mean wash rather than structural repair. */
    public function washCategoryIds(): array
    {
        return $this->washCategoryIds ??= RepairCategory::whereIn('code', Cat::WASH_CATEGORY_CODES)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
