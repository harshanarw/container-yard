<?php

namespace App\Services;

use App\Exceptions\EstimateRefused;
use App\Models\Estimate;
use App\Models\EstimateApprovalAction;
use App\Models\EstimateLineItem;
use Illuminate\Support\Facades\DB;

/**
 * The one place an estimate is decided, for the customer portal and for staff
 * recording the customer's answer (docs/estimate-iicl-plan.md, R0).
 *
 * - Only an estimate that is with the customer (sent, under review) can be
 *   decided, and a line is decided once.
 * - The estimate's status follows from its lines (see settle()).
 * - Every decision is logged with a copy of the line it was about, so the
 *   record outlives a later edit.
 *
 * $by says who decided: `actioned_by` for staff, or the portal's approver
 * name, designation, e-mail, IP address and browser.
 */
class EstimateApprovalService
{
    /** Approve every line still waiting. A line already refused stays refused. */
    public function approveRemaining(Estimate $estimate, array $by, ?string $notes = null): Estimate
    {
        return $this->decide($estimate, function (Estimate $e) use ($by, $notes) {
            if (! $e->lineItems->contains(fn ($l) => in_array($l->approval_status, ['pending', 'approved'], true))) {
                throw new EstimateRefused('There is no line left to approve: each one was rejected or sent back for changes.');
            }
            foreach ($e->lineItems->where('approval_status', 'pending') as $line) {
                $this->setLine($e, $line, 'approved', $by, $notes);
            }
            $this->settle($e, $by, $notes);
        });
    }

    /** Decline the whole estimate, including lines approved a moment ago. */
    public function rejectAll(Estimate $estimate, array $by, string $reason): Estimate
    {
        return $this->decide($estimate, function (Estimate $e) use ($by, $reason) {
            foreach ($e->lineItems->where('approval_status', '!=', 'rejected') as $line) {
                $this->setLine($e, $line, 'rejected', $by, $reason);
            }
            $this->settle($e, $by, $reason);
        });
    }

    /** @param 'approved'|'rejected'|'amended' $decision */
    public function decideLine(Estimate $estimate, int $lineId, string $decision, array $by, ?string $notes = null): Estimate
    {
        return $this->decide($estimate, function (Estimate $e) use ($lineId, $decision, $by, $notes) {
            $line = $e->lineItems->firstWhere('id', $lineId);
            if (! $line) {
                throw new EstimateRefused('That line is no longer on the estimate. Open the estimate again.');
            }
            if ($line->approval_status !== 'pending') {
                throw new EstimateRefused("That line is already {$line->approval_status}.");
            }
            $this->setLine($e, $line, $decision, $by, $notes);
            $this->settle($e, $by, $notes);
        });
    }

    // ── What the decisions allow afterwards ─────────────────────────────────

    /** Why the estimate cannot be edited, or null. */
    public function editBlocker(Estimate $estimate): ?string
    {
        if (in_array($estimate->status, ['approved', 'partially_approved', 'completed', 'cancelled'], true)) {
            return 'This estimate is ' . $this->label($estimate) . ' and cannot be changed. '
                . 'Raise a new estimate for any other work.';
        }
        if ($estimate->status === 'under_review') {
            return 'The customer has started deciding this estimate. Wait until every line is decided, or mark it rejected first.';
        }

        return $this->workBlocker($estimate, 'changed');
    }

    /** Why the estimate cannot be sent (again), or null. Sending again is allowed mid-review: it keeps the decisions. */
    public function sendBlocker(Estimate $estimate): ?string
    {
        return in_array($estimate->status, ['draft', 'sent', 'under_review', 'returned', 'rejected'], true)
            ? $this->workBlocker($estimate, 'sent again')
            : 'This estimate is ' . $this->label($estimate) . ' and cannot be sent again.';
    }

    /** Why the estimate cannot be deleted, or null. */
    public function deleteBlocker(Estimate $estimate): ?string
    {
        if (in_array($estimate->status, ['approved', 'partially_approved', 'completed'], true)) {
            return 'This estimate is ' . $this->label($estimate) . ' and cannot be deleted.';
        }
        if ($estimate->approvalActions()->exists()) {
            return 'This estimate holds the customer\'s decisions and cannot be deleted.';
        }

        return $this->workBlocker($estimate, 'deleted');
    }

    /**
     * A rejected or returned estimate sent again starts a new round: every
     * line waits for the customer. Otherwise the decisions so far are kept.
     */
    public function startRound(Estimate $estimate): void
    {
        if (in_array($estimate->status, ['returned', 'rejected'], true)) {
            $estimate->lineItems()->update(['approval_status' => 'pending']);
        }
    }

    // ── Internals ───────────────────────────────────────────────────────────

    private function decide(Estimate $estimate, \Closure $step): Estimate
    {
        return DB::transaction(function () use ($estimate, $step) {
            // Locked, so two people deciding at once cannot both act on the old state.
            $locked = Estimate::whereKey($estimate->getKey())->lockForUpdate()->firstOrFail();
            $locked->load('lineItems');

            if (! in_array($locked->status, Estimate::WITH_CUSTOMER_STATUSES, true)) {
                throw new EstimateRefused('This estimate is ' . $this->label($locked)
                    . '. Only an estimate that is with the customer can be approved or rejected.');
            }
            if ($locked->lineItems->isEmpty()) {
                throw new EstimateRefused('This estimate has no lines to decide.');
            }
            if ($reason = $this->workBlocker($locked, 'decided again')) {
                throw new EstimateRefused($reason);
            }

            $step($locked);

            return $locked->refresh();
        });
    }

    private function setLine(Estimate $e, EstimateLineItem $line, string $status, array $by, ?string $notes): void
    {
        $line->update(['approval_status' => $status]);

        EstimateApprovalAction::create($by + [
            'estimate_id'           => $e->id,
            'estimate_line_item_id' => $line->id,
            'line_snapshot'         => [
                'version_no'   => $e->version_no ?? 1,
                'component'    => $line->component,
                'cedex_code'   => $line->cedex_code,
                'qty'          => (float) $line->qty,
                'measure_unit' => $line->measure_unit,
                'unit_price'   => (float) $line->unit_price,
                'line_amount'  => (float) $line->line_amount,
                'currency'     => $e->currency,
            ],
            'action'                => 'line_' . $status,
            'notes'                 => $notes,
        ]);
    }

    /**
     * The status the lines add up to: any waiting → under review; all approved
     * → approved; some approved → partially approved (those can be repaired);
     * none approved but some sent back → returned; otherwise rejected.
     */
    private function settle(Estimate $e, array $by, ?string $notes): void
    {
        $lines    = $e->lineItems()->pluck('approval_status');
        $approved = $lines->filter(fn ($s) => $s === 'approved')->count();

        $status = match (true) {
            $lines->contains('pending')    => 'under_review',
            $approved === $lines->count()  => 'approved',
            $approved > 0                  => 'partially_approved',
            $lines->contains('amended')    => 'returned',
            default                        => 'rejected',
        };

        $set = ['status' => $status];
        if (in_array($status, Estimate::REPAIRABLE_STATUSES, true)) {
            // Periodic billing dates an estimate by this, whoever approved it.
            $set += ['approved_by' => $by['actioned_by'] ?? null, 'approved_date' => now()];
        } elseif ($status === 'rejected') {
            $set['rejected_reason'] = $notes;
        }
        $e->update($set);

        $action = ['approved' => 'fully_approved', 'partially_approved' => 'partially_approved',
                   'returned' => 'returned', 'rejected' => 'returned'][$status] ?? null;
        if ($action) {
            EstimateApprovalAction::create($by + ['estimate_id' => $e->id, 'action' => $action, 'notes' => $notes]);
        }
    }

    /** Work orders and live invoices point at the lines, so they must stay as they are. */
    private function workBlocker(Estimate $estimate, string $verb): ?string
    {
        if ($estimate->workOrders()->where('status', '!=', 'cancelled')->exists()) {
            return "This estimate has a work order, so it cannot be {$verb}.";
        }
        if (\App\Models\RepairInvoiceLine::whereIn('estimate_line_item_id', $estimate->lineItems()->select('id'))
            ->whereHas('invoice', fn ($q) => $q->whereNotIn('status', ['cancelled', 'void']))->exists()) {
            return "This estimate has been invoiced, so it cannot be {$verb}.";
        }

        return null;
    }

    private function label(Estimate $estimate): string
    {
        return str_replace('_', ' ', $estimate->status);
    }
}
