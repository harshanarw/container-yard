<?php

namespace App\Services;

use App\Models\Estimate;
use App\Models\Survey;
use Illuminate\Support\Collection;

/**
 * A survey's status and its estimates, in one place (docs/estimate-iicl-plan.md,
 * section 19). EstimateLifecycleService calls sync() on every change; the
 * Edit screen and surveys:fix-status use the same rule.
 *
 *   an estimate is with the customer   Estimate Sent
 *   else one is (partly) approved      Approved
 *   else                               Open, In Progress or Closed, by hand
 *
 * Estimate Sent and Approved are never chosen by hand. A closed survey stays
 * closed until someone reopens it.
 */
class SurveyStatusService
{
    public const LABELS = [
        'open' => 'Open', 'in_progress' => 'In Progress', 'estimate_sent' => 'Estimate Sent',
        'approved' => 'Approved', 'closed' => 'Closed',
    ];

    public const BY_HAND = ['open', 'in_progress', 'closed'];

    private const FROM_ESTIMATES = ['estimate_sent', 'approved'];

    /** What its estimates make it, or null when none is with the customer or approved. */
    public function fromEstimates(Survey $survey): ?string
    {
        $statuses = $this->estimateStatuses($survey);

        return match (true) {
            $statuses->intersect(Estimate::WITH_CUSTOMER_STATUSES)->isNotEmpty() => 'estimate_sent',
            $statuses->intersect(Estimate::REPAIRABLE_STATUSES)->isNotEmpty()    => 'approved',
            default                                                              => null,
        };
    }

    /** One of its estimates has just changed or been deleted. */
    public function sync(?int $surveyId): void
    {
        $survey = $surveyId ? Survey::find($surveyId) : null;
        if (! $survey || $survey->status === 'closed') {
            return;
        }

        $status = $this->fromEstimates($survey) ?? $this->withoutEstimates($survey);
        if ($survey->status !== $status) {
            $survey->update(['status' => $status]);
        }
    }

    /**
     * The status it should have. Unlike sync(), nothing has just happened: one
     * that says Estimate Sent or Approved with no estimate left to go by is
     * kept (needsChecking()), because how it got there is not known.
     */
    public function correct(Survey $survey): string
    {
        if ($survey->status === 'closed' || $this->needsChecking($survey)) {
            return $survey->status;
        }

        return $this->fromEstimates($survey) ?? $this->withoutEstimates($survey);
    }

    /** Says Estimate Sent or Approved, but has no estimate, or only cancelled ones. */
    public function needsChecking(Survey $survey): bool
    {
        return in_array($survey->status, self::FROM_ESTIMATES, true)
            && $this->estimateStatuses($survey)->reject(fn ($s) => $s === 'cancelled')->isEmpty();
    }

    /** @return array<string, string> what the Edit screen offers: value => label */
    public function choices(Survey $survey): array
    {
        $automatic = $this->fromEstimates($survey);
        $allowed   = $automatic ? [$automatic, 'closed'] : self::BY_HAND;
        if (! $automatic && $this->needsChecking($survey)) {
            $allowed[] = $survey->status;
        }

        return array_intersect_key(self::LABELS, array_flip($allowed));
    }

    /**
     * The status to save, or null when what was chosen is not allowed.
     *
     * @param  ?string  $shown  what the screen showed when it was opened. When
     *                          nobody changed it, the survey's own status now
     *                          counts: an estimate may have been sent since.
     */
    public function chosen(Survey $survey, string $submitted, ?string $shown = null): ?string
    {
        if ($submitted === ($shown ?: $survey->status)) {
            return $this->correct($survey);
        }
        if ($submitted === 'closed') {
            return 'closed';
        }

        $automatic = $this->fromEstimates($survey);
        $byHand    = in_array($submitted, self::BY_HAND, true);

        return match (true) {
            // Reopened: its estimates decide, whichever open status was chosen.
            $survey->status === 'closed' && $byHand => $automatic ?? $submitted,
            $automatic !== null                     => $submitted === $automatic ? $automatic : null,
            default                                 => $byHand ? $submitted : null,
        };
    }

    /** Nothing is sent or approved: what was is being worked on again. */
    private function withoutEstimates(Survey $survey): string
    {
        return in_array($survey->status, self::FROM_ESTIMATES, true) ? 'in_progress' : $survey->status;
    }

    private function estimateStatuses(Survey $survey): Collection
    {
        return Estimate::where('survey_id', $survey->id)->pluck('status');
    }
}
