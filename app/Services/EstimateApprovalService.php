<?php

namespace App\Services;

use App\Exceptions\EstimateRefused;
use App\Models\Estimate;
use App\Models\EstimateApprovalAction;
use App\Models\EstimateAuthorisation;
use App\Models\EstimateLineItem;
use App\Models\Survey;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The one place an estimate is decided, for the customer portal and for staff
 * recording the customer's answer (docs/estimate-iicl-plan.md, R0). Every
 * other change of status is EstimateLifecycleService's.
 *
 * - Only an estimate that is with the customer (sent, under review) can be
 *   decided, and a line is decided once.
 * - The estimate's status follows from its lines (see settle()).
 * - Every decision is logged with its version and a copy of its line, so the
 *   record outlives a later edit.
 * - Each party decides only its own lines ($party); repairs start once every
 *   party has decided. A customer's approval is also their authorisation.
 * - A damage or wash approved on one estimate cannot be approved on another.
 *
 * $by says who decided: `actioned_by` for staff, or the portal's approver
 * name, designation, e-mail, IP address and browser.
 */
class EstimateApprovalService
{
    public function __construct(private EstimateLifecycleService $lifecycle)
    {
    }

    /**
     * Approve every line still waiting. A line already refused stays refused.
     *
     * @param  ?int  $party  only this party's lines: a customer's id or Estimate::YARD
     */
    public function approveRemaining(Estimate $estimate, array $by, ?string $notes = null, ?int $party = null, ?string $number = null): Estimate
    {
        return $this->decide($estimate, $party, $by, $number, function (Estimate $e, Collection $lines) use ($by, $notes) {
            if (! $lines->contains(fn ($l) => in_array($l->approval_status, ['pending', 'approved'], true))) {
                throw new EstimateRefused('There is no line left to approve: each one was rejected or sent back for changes.');
            }
            foreach ($lines->where('approval_status', 'pending') as $line) {
                $this->setLine($e, $line, 'approved', $by, $notes);
            }
            $this->settle($e, $by, $notes);
        });
    }

    /** Decline every line, including any approved a moment ago; with $party, only that party's. */
    public function rejectAll(Estimate $estimate, array $by, string $reason, ?int $party = null): Estimate
    {
        return $this->decide($estimate, $party, $by, null, function (Estimate $e, Collection $lines) use ($by, $reason) {
            foreach ($lines->where('approval_status', '!=', 'rejected') as $line) {
                $this->setLine($e, $line, 'rejected', $by, $reason);
            }
            $this->settle($e, $by, $reason);
        });
    }

    /** @param 'approved'|'rejected'|'amended' $decision */
    public function decideLine(Estimate $estimate, int $lineId, string $decision, array $by, ?string $notes = null, ?int $party = null, ?string $number = null): Estimate
    {
        return $this->decide($estimate, $party, $by, $number, function (Estimate $e, Collection $lines) use ($lineId, $decision, $by, $notes) {
            $line = $lines->firstWhere('id', $lineId);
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

    /**
     * The status a set of line decisions adds up to: any waiting → under
     * review; all approved → approved; some approved → partially approved
     * (those can be repaired); none approved but some sent back → returned;
     * otherwise rejected.
     *
     * @param  iterable<string>  $decisions
     */
    public static function statusOf(iterable $decisions): string
    {
        $decisions = collect($decisions);
        $approved  = $decisions->filter(fn ($d) => $d === 'approved')->count();

        return match (true) {
            $decisions->contains('pending')   => 'under_review',
            $approved === $decisions->count() => 'approved',
            $approved > 0                     => 'partially_approved',
            $decisions->contains('amended')   => 'returned',
            default                           => 'rejected',
        };
    }

    // ── Internals ───────────────────────────────────────────────────────────

    private function decide(Estimate $estimate, ?int $party, array $by, ?string $number, \Closure $step): Estimate
    {
        return DB::transaction(function () use ($estimate, $party, $by, $number, $step) {
            // Locked, so two people deciding at once cannot both act on the old state.
            $locked = Estimate::whereKey($estimate->getKey())->lockForUpdate()->firstOrFail();
            // The survey too: two of its estimates could approve the same damage at once.
            Survey::whereKey($locked->survey_id)->lockForUpdate()->first();
            $locked->load('lineItems');

            if (! in_array($locked->status, Estimate::WITH_CUSTOMER_STATUSES, true)) {
                throw new EstimateRefused('This estimate is ' . $this->lifecycle->label($locked)
                    . '. Only an estimate that is with the customer can be approved or rejected.');
            }
            if ($locked->lineItems->isEmpty()) {
                throw new EstimateRefused('This estimate has no lines to decide.');
            }
            if ($reason = $this->lifecycle->workBlocker($locked, 'decided again')) {
                throw new EstimateRefused($reason);
            }
            $this->lifecycle->keepVersion($locked, $locked->send_to_email);

            $locked->lineItems->each(fn (EstimateLineItem $line) => $line->setRelation('estimate', $locked));
            $lines = $party === null ? $locked->lineItems
                : $locked->lineItems->filter(fn (EstimateLineItem $line) => $line->partyKey() === $party);
            if ($lines->isEmpty()) {
                throw new EstimateRefused('That line is no longer on the estimate. Open the estimate again.');
            }
            // A party decides once, even while another is still deciding.
            if ($party !== null && ! $lines->contains('approval_status', 'pending')) {
                throw new EstimateRefused('Every line here is already decided.');
            }

            $step($locked, $lines);
            $this->recordAuthorisations($locked, $party, $by, $number);

            return $locked->refresh();
        });
    }

    private function setLine(Estimate $e, EstimateLineItem $line, string $status, array $by, ?string $notes): void
    {
        if ($status === 'approved' && $this->approvedElsewhere($e, $line)) {
            throw new EstimateRefused("{$line->component} is already approved on another estimate for this survey. Reject it here.");
        }
        $line->update(['approval_status' => $status]);

        EstimateApprovalAction::create($by + [
            'estimate_id'           => $e->id,
            'version_no'            => $e->version_no ?? 1,
            'estimate_line_item_id' => $line->id,
            'line_snapshot'         => [
                'version_no'   => $e->version_no ?? 1,
                'component'    => $line->component,
                'cedex_code'   => $line->cedex_code,
                'size'         => $line->sizeLabel(),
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

    private function settle(Estimate $e, array $by, ?string $notes): void
    {
        $status = self::statusOf($e->lineItems()->pluck('approval_status'));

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
            EstimateApprovalAction::create($by + [
                'estimate_id' => $e->id, 'version_no' => $e->version_no ?? 1, 'action' => $action, 'notes' => $notes,
            ]);
            $this->lifecycle->decided($e);
        }
    }

    /**
     * Each customer's authorisation is what they have approved so far. With
     * nothing approved there is none. The yard needs none for its own cost.
     */
    private function recordAuthorisations(Estimate $e, ?int $party, array $by, ?string $number): void
    {
        $number = trim((string) $number) ?: null;

        foreach ($party === null ? $e->payerIds() : array_filter([$party]) as $payer) {
            $approved = $e->lineItems()->forParty($payer)->where('approval_status', 'approved')->get()
                // Older lines did not keep their amount with tax.
                ->sum(fn ($line) => (float) $line->gross_amount ?: $line->billableAmount());
            $key = ['estimate_id' => $e->id, 'version_no' => $e->version_no ?? 1, 'customer_id' => $payer];

            if ($approved <= 0) {
                EstimateAuthorisation::where($key)->delete();
                continue;
            }
            $record = EstimateAuthorisation::firstOrNew($key, ['authorised_on' => today()]);
            $record->fill([
                'amount' => round($approved, 2), 'currency' => $e->currency,
                'number' => $number ?? $record->number,
                'authorised_by' => $by['approver_name'] ?? $record->authorised_by,
                'recorded_by' => $by['actioned_by'] ?? $record->recorded_by,
            ])->save();
        }
    }

    private function approvedElsewhere(Estimate $e, EstimateLineItem $line): bool
    {
        return ($line->damage_id && EstimateLineItem::approvedDamageIds([$line->damage_id], $e->id) !== [])
            || ($line->wash_scope && $e->survey_id
                && in_array($line->wash_scope, EstimateLineItem::approvedWashScopes($e->survey_id, $e->id), true));
    }
}
