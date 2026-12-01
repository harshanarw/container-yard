<?php

namespace App\Services;

use App\Exceptions\EstimateRefused;
use App\Models\Container;
use App\Models\Customer;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\EstimateVersion;
use App\Models\GateMovement;
use App\Models\PortalToken;
use App\Models\RepairInvoiceLine;
use App\Models\Survey;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * An estimate's life (docs/estimate-iicl-plan.md, section 14). Status is
 * written here and, for the customer's decisions, in EstimateApprovalService,
 * and nowhere else.
 *
 *   draft --send--> sent --decisions--> approved / partially approved /
 *                                       returned / rejected
 *   sent, returned, rejected --revise (reason)--> draft, the next version
 *   draft, sent, returned, rejected --cancel (reason)--> cancelled
 *
 * Only a draft can be edited. Sending keeps a copy of the whole estimate
 * (estimate_versions), so what the customer saw stays readable. Sending a
 * sent estimate again is only a new link: the version is the same.
 */
class EstimateLifecycleService
{
    /** Can be changed only by making the next version. */
    private const REVISABLE = ['sent', 'returned', 'rejected'];

    /**
     * Send the draft, or give the customer the same version's link again.
     *
     * @param  array{to?: ?string, cc?: ?string, message?: ?string, sent_to?: ?string, confirm_defaults?: bool}  $options
     *         `to`, `cc`: the estimate's customer; `sent_to`: everyone, for the version (null: shared another way)
     * @param  \Closure(Estimate): void  $deliver  makes the link and e-mails it; if it fails, nothing is sent
     */
    public function send(Estimate $estimate, array $options, \Closure $deliver): Estimate
    {
        return $this->locked($estimate, function (Estimate $e) use ($options, $deliver) {
            $this->refuseIf($this->sendBlocker($e));

            if ($e->status === 'draft') {
                if ($problems = $this->sendProblems($e)) {
                    throw new EstimateRefused('This estimate is not ready to send. ' . implode(' ', $problems));
                }
                if ($this->defaultsUsed($e) && empty($options['confirm_defaults'])) {
                    throw new EstimateRefused('This estimate uses default prices the yard has not agreed. Check them and tick the confirmation before sending.');
                }
                $e->update(['status' => 'sent', 'sent_at' => now()]);
                $this->keepVersion($e, $options['sent_to'] ?? $options['to'] ?? null);
            } else {
                $this->keepVersion($e, $e->send_to_email);
            }

            if (! empty($options['to'])) {
                $e->update([
                    'send_to_email' => $options['to'],
                    'send_cc_email' => $options['cc'] ?? null,
                    'email_message' => $options['message'] ?? null,
                ]);
            }
            $this->syncSurvey($e);
            $deliver($e);
        });
    }

    /** Open the next version for editing. The one the customer has stays readable. */
    public function revise(Estimate $estimate, string $reason): Estimate
    {
        return $this->locked($estimate, function (Estimate $e) use ($reason) {
            $this->refuseIf($this->reviseBlocker($e));

            $this->keepVersion($e, $e->send_to_email);
            $this->closeVersion($e, 'replaced');
            $e->lineItems()->update(['approval_status' => 'pending']);
            $e->update([
                'version_no' => $e->version_no + 1, 'revision_reason' => $reason, 'status' => 'draft',
                'sent_at' => null, 'rejected_reason' => null, 'approved_by' => null, 'approved_date' => null,
                'updated_by' => auth()->id(),
            ]);
            $this->syncSurvey($e);
        });
    }

    /** Withdraw an estimate that is no longer wanted. Its versions stay. */
    public function cancel(Estimate $estimate, string $reason): Estimate
    {
        return $this->locked($estimate, function (Estimate $e) use ($reason) {
            $this->refuseIf($this->cancelBlocker($e));

            if ($e->status !== 'draft') {
                $this->keepVersion($e, $e->send_to_email);
                $this->closeVersion($e, 'cancelled');
            }
            $e->update(['status' => 'cancelled', 'cancel_reason' => $reason, 'updated_by' => auth()->id()]);
            PortalToken::where('tokenable_type', Estimate::class)->where('tokenable_id', $e->id)
                ->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->syncSurvey($e);
            $this->releaseBox($e->container);
        });
    }

    /** Delete a draft that was never sent. */
    public function delete(Estimate $estimate): void
    {
        DB::transaction(function () use ($estimate) {
            $e = Estimate::whereKey($estimate->getKey())->lockForUpdate()->firstOrFail();
            $this->refuseIf($this->deleteBlocker($e));

            $container = $e->container;
            PortalToken::where('tokenable_type', Estimate::class)->where('tokenable_id', $e->id)->delete();
            $e->lineItems()->delete();
            $e->delete();
            $this->releaseBox($container);
        });
    }

    /** The customer has decided every line (EstimateApprovalService). */
    public function decided(Estimate $e): void
    {
        $this->closeVersion($e, $e->status);
        $this->syncSurvey($e);
        if ($e->status === 'rejected') {
            $this->releaseBox($e->container);
        }
    }

    // ── What is allowed ─────────────────────────────────────────────────────

    /** Why the estimate cannot be edited, or null. */
    public function editBlocker(Estimate $e): ?string
    {
        return match (true) {
            $e->status === 'draft' => $this->workBlocker($e, 'changed'),
            in_array($e->status, self::REVISABLE, true) => 'Version ' . $e->version_no . ' was sent and is kept as it is. Use Revise to make the next version.',
            $e->status === 'under_review' => $this->decidingReason(),
            default => "This estimate is {$this->label($e)} and cannot be changed. Raise a new estimate for any other work.",
        };
    }

    /** Why it cannot be sent (or its link sent again), or null. */
    public function sendBlocker(Estimate $e): ?string
    {
        return match (true) {
            in_array($e->status, ['draft', ...Estimate::WITH_CUSTOMER_STATUSES], true) => $this->workBlocker($e, 'sent'),
            in_array($e->status, self::REVISABLE, true) => "This version was {$this->label($e)}. Use Revise to make the next version, then send it.",
            default => "This estimate is {$this->label($e)} and cannot be sent again.",
        };
    }

    public function reviseBlocker(Estimate $e): ?string
    {
        return match (true) {
            in_array($e->status, self::REVISABLE, true) => $this->workBlocker($e, 'revised'),
            $e->status === 'under_review' => $this->decidingReason(),
            $e->status === 'draft' => 'This version has not been sent yet. Edit it instead.',
            default => "This estimate is {$this->label($e)} and cannot be revised. Raise a new estimate for any other work.",
        };
    }

    public function cancelBlocker(Estimate $e): ?string
    {
        return match (true) {
            in_array($e->status, ['draft', ...self::REVISABLE], true) => $this->workBlocker($e, 'cancelled'),
            $e->status === 'under_review' => $this->decidingReason(),
            default => "This estimate is {$this->label($e)} and cannot be cancelled.",
        };
    }

    public function deleteBlocker(Estimate $e): ?string
    {
        if ($e->status !== 'draft' || $e->versions()->exists() || $e->approvalActions()->exists()) {
            return 'Only a draft that was never sent can be deleted.'
                . ($this->cancelBlocker($e) === null ? ' Cancel this estimate instead.' : '');
        }

        return $this->workBlocker($e, 'deleted');
    }

    /** @return list<string> what has to be completed before it can be sent */
    public function sendProblems(Estimate $e): array
    {
        $lines = $e->orderedLines()->get();
        if ($lines->isEmpty()) {
            return ['It has no lines.'];
        }

        $problems = $lines->map(fn (EstimateLineItem $line, $i) => [$i + 1, $line->component, $line->sendProblems()])
            ->filter(fn ($p) => $p[2] !== [])
            ->map(fn ($p) => "Line {$p[0]} ({$p[1]}): " . implode('; ', $p[2]) . '.')->values()->all();

        $damages = EstimateLineItem::approvedDamageIds($lines->pluck('damage_id')->filter()->all(), $e->id);
        $washes  = $e->survey_id ? EstimateLineItem::approvedWashScopes($e->survey_id, $e->id) : [];
        foreach ($lines as $i => $line) {
            if (in_array((int) $line->damage_id, $damages, true) || ($line->wash_scope && in_array($line->wash_scope, $washes, true))) {
                $problems[] = 'Line ' . ($i + 1) . " ({$line->component}): already approved on another estimate. Remove it.";
            }
        }

        return $problems;
    }

    /** @return ?string what is only a default, in words, or null */
    public function defaultsUsed(Estimate $e): ?string
    {
        $prices = $e->lineItems()->where('is_default_price', true)->count();
        $rates  = $e->lineItems()->where('is_default_rate', true)->count();

        return implode(' and ', array_filter([
            $prices ? 'the prices of ' . $prices . ' ' . ($prices === 1 ? 'line' : 'lines') : null,
            $rates ? 'the labour rate of ' . $rates . ' ' . ($rates === 1 ? 'line' : 'lines') : null,
        ])) ?: null;
    }

    /** Work orders and live invoices point at the lines, so those must stay as they are. */
    public function workBlocker(Estimate $e, string $verb): ?string
    {
        if ($e->workOrders()->where('status', '!=', 'cancelled')->exists()) {
            return "This estimate has a work order, so it cannot be {$verb}.";
        }
        if (RepairInvoiceLine::whereIn('estimate_line_item_id', $e->lineItems()->select('id'))
            ->whereHas('invoice', fn ($q) => $q->whereNotIn('status', ['cancelled', 'void']))->exists()) {
            return "This estimate has been invoiced, so it cannot be {$verb}.";
        }

        return null;
    }

    public function label(Estimate $e): string
    {
        return str_replace('_', ' ', $e->status);
    }

    // ── Versions ────────────────────────────────────────────────────────────

    /**
     * Keep the current version as it stands, once. An estimate sent before
     * versions were kept gets its copy the first time anything happens to it,
     * before that change.
     */
    public function keepVersion(Estimate $e, ?string $sentTo): EstimateVersion
    {
        $kept = $e->versions()->where('version_no', $e->version_no)->first();

        return $kept ?? EstimateVersion::create([
            'estimate_id' => $e->id,
            'version_no'  => $e->version_no,
            'content'     => $this->content($e),
            'currency'    => $e->currency,
            'grand_total' => $e->grand_total,
            'reason'      => $e->version_no > 1 ? $e->revision_reason : null,
            'sent_at'     => $e->sent_at ?? now(),
            'sent_by'     => auth()->id(),
            'sent_to'     => $sentTo,
        ]);
    }

    private function closeVersion(Estimate $e, string $outcome): void
    {
        // Decided before versions were kept: the decision is still the outcome.
        if (in_array($e->status, ['returned', 'rejected'], true)) {
            $outcome = $e->status;
        }
        $e->versions()->where('version_no', $e->version_no)->whereNull('outcome')
            ->update(['outcome' => $outcome, 'decided_at' => now()]);
    }

    /**
     * The whole estimate as it stands, in words as well as ids, so nothing
     * changed later (a survey, a name, the tariff) changes what was sent.
     * EstimateDocument picks out what the customer may see.
     */
    public function content(Estimate $e): array
    {
        $e->loadMissing('customer', 'survey', 'equipmentType', 'yardJob.jobType', 'createdBy');

        return [
            'estimate' => [
                'customer'       => $e->customer?->name,
                'survey_no'      => $e->survey?->survey_no,
                'contact'        => $e->customer?->contact_person,
                'customer_email' => $e->customer?->email,
                'job_no'         => $e->yardJob?->job_no,
                'job_type'       => $e->yardJob?->jobType?->job_type_name ?? $e->yardJob?->job_type_code,
                'prepared_by'    => $e->createdBy?->name,
                'equipment_type' => $e->equipmentType?->eqt_code,
                'iso_code'       => $e->equipmentType?->iso_code,
                'estimate_date'  => $e->estimate_date?->toDateString(),
                'valid_until'    => $e->valid_until?->toDateString(),
            ] + $e->only([
                'estimate_no', 'version_no', 'customer_id', 'survey_id', 'container_id', 'container_no', 'size', 'type_code',
                'currency', 'exchange_rate', 'tax_applicable', 'priority', 'scope_of_work', 'terms',
                'subtotal', 'sscl_amount', 'vat_amount', 'tax_amount', 'grand_total',
            ]),
            // Each billed customer as they were, for their own copy.
            'payers' => Customer::whereIn('id', $e->payerIds())->get()->mapWithKeys(fn (Customer $c) => [$c->id => [
                'name' => $c->name, 'contact' => $c->contact_person, 'email' => $c->email,
            ]])->all(),
            'lines' => $e->orderedLines()->with(EstimateLineItem::SNAPSHOT_RELATIONS)->get()
                ->map(fn (EstimateLineItem $line) => $line->snapshot())->all(),
        ];
    }

    // ── The survey and the box ──────────────────────────────────────────────

    /** The survey's status follows its estimates. A closed survey stays closed. */
    private function syncSurvey(Estimate $e): void
    {
        $survey = $e->survey_id ? Survey::find($e->survey_id) : null;
        if (! $survey || $survey->status === 'closed') {
            return;
        }

        $statuses = Estimate::where('survey_id', $survey->id)->pluck('status');
        $status = match (true) {
            $statuses->intersect(Estimate::WITH_CUSTOMER_STATUSES)->isNotEmpty() => 'estimate_sent',
            $statuses->intersect(Estimate::REPAIRABLE_STATUSES)->isNotEmpty()    => 'approved',
            in_array($survey->status, ['estimate_sent', 'approved'], true)       => 'in_progress',
            default                                                              => $survey->status,
        };
        if ($survey->status !== $status) {
            $survey->update(['status' => $status]);
        }
    }

    /**
     * A survey that recommends repair puts its box in repair. When the
     * customer refuses the repair (or the survey is deleted) and nothing else
     * is waiting on it, the box goes back to the yard. It used to stay in
     * repair, where it cannot be gated out.
     */
    public function releaseBox(?Container $container): bool
    {
        $container = $container?->fresh();

        return $container && ! $this->waitingForRepair($container)
            && app(ContainerStatusService::class)->releaseFromRepairIfNoOpenWorkOrder($container);
    }

    /** Anything on this visit still to be priced, decided or repaired. */
    private function waitingForRepair(Container $container): bool
    {
        $arrived = GateMovement::whereBelongsTo($container)->where('movement_type', 'in')->max('gate_in_time');
        $since   = $arrived ? Carbon::parse($arrived)->startOfDay() : null;

        $estimates = fn () => Estimate::where('container_id', $container->id)
            ->when($since, fn ($q) => $q->where('estimate_date', '>=', $since->toDateString()));

        if ($estimates()->whereIn('status', ['draft', 'returned', ...Estimate::WITH_CUSTOMER_STATUSES])->exists()) {
            return true;
        }
        if (EstimateLineItem::clearedForRepair()->whereDoesntHave('workOrderLine')
            ->whereIn('estimate_id', $estimates()->select('id'))->exists()) {
            return true;
        }

        // A survey whose repairs nobody has priced yet.
        return Survey::where('container_id', $container->id)
            ->where('recommended_action', 'repair')->where('status', '!=', 'closed')
            ->when($since, fn ($q) => $q->where('created_at', '>=', $since))
            ->whereNotExists(fn ($q) => $q->from('estimates')
                ->whereColumn('estimates.survey_id', 'surveys.id')->where('estimates.status', '!=', 'cancelled'))
            ->exists();
    }

    // ── Internals ───────────────────────────────────────────────────────────

    /** Locked, so a decision and a change cannot both act on the old state. */
    private function locked(Estimate $estimate, \Closure $step): Estimate
    {
        return DB::transaction(function () use ($estimate, $step) {
            $e = Estimate::whereKey($estimate->getKey())->lockForUpdate()->firstOrFail();
            $step($e);

            return $e->refresh();
        });
    }

    private function refuseIf(?string $reason): void
    {
        if ($reason !== null) {
            throw new EstimateRefused($reason);
        }
    }

    private function decidingReason(): string
    {
        return 'The customer has started deciding this estimate. Wait until every line is decided, or mark it rejected first.';
    }
}
