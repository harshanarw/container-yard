<?php

namespace App\Services;

use App\Models\CompanySetting;
use App\Models\Estimate;
use App\Models\EstimateVersion;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\URL;

/**
 * What a customer may see of an estimate (docs/estimate-iicl-plan.md,
 * section 15). The PDF, the customer page, the approval form and the e-mails
 * are all drawn from here, so they show the same figures.
 *
 * - A sent estimate is read from its version as it was sent
 *   (estimate_versions), never from the survey, the tariff or the live lines.
 *   Only the decisions are current.
 * - Only what is listed here is passed on. Reasons for changing a price, the
 *   tariff's own figures, notes about pricing, default marks, charge codes
 *   and why a version was made are the yard's own.
 */
class EstimateDocument
{
    /** status => [what the customer reads, Bootstrap colour] */
    public const STATUSES = [
        'draft'              => ['Draft', 'secondary'],
        'sent'               => ['Awaiting your decision', 'info'],
        'under_review'       => ['Awaiting your decision', 'primary'],
        'approved'           => ['Approved', 'success'],
        'partially_approved' => ['Partly approved', 'warning'],
        'returned'           => ['Changes requested', 'dark'],
        'rejected'           => ['Rejected', 'danger'],
        'replaced'           => ['Replaced', 'secondary'],
        'cancelled'          => ['Cancelled', 'secondary'],
        'completed'          => ['Completed', 'success'],
    ];

    /** decision => [label, Bootstrap colour] */
    public const DECISIONS = [
        'approved' => ['Approved', 'success'],
        'rejected' => ['Rejected', 'danger'],
        'amended'  => ['Change requested', 'warning'],
        'pending'  => ['Not decided', 'secondary'],
    ];

    public function __construct(private EstimateLifecycleService $lifecycle)
    {
    }

    /**
     * @param  ?EstimateVersion  $version  null: the current one (a draft as it stands now, for staff)
     */
    public function build(Estimate $estimate, ?EstimateVersion $version = null): array
    {
        if (! $version && $estimate->status !== 'draft') {
            $version = $estimate->versions()->where('version_no', $estimate->version_no)->first();
        }
        // An estimate sent before versions were kept has no copy yet.
        $content   = $version?->content ?? $this->lifecycle->content($estimate);
        $head      = $content['estimate'];
        $versionNo = (int) ($version?->version_no ?? $estimate->version_no ?? 1);
        $isCurrent = $versionNo === (int) ($estimate->version_no ?? 1);
        $status    = $isCurrent ? $estimate->status : ($version?->outcome ?? 'replaced');

        $isDraft   = $isCurrent && $estimate->status === 'draft';
        $newer     = $this->newerVersion($estimate, $versionNo);

        $lines = $this->lines($estimate, $content['lines'], $versionNo, $isCurrent);

        return [
            'estimate_no'    => $head['estimate_no'],
            'version_no'     => $versionNo,
            'is_draft'       => $isDraft,
            // Why this is no longer the estimate to act on.
            'notice'         => match (true) {
                $estimate->status === 'cancelled' => 'This estimate was cancelled.',
                $newer !== null => "This version was replaced by version {$newer}.",
                ! $isCurrent    => 'This version was withdrawn. A new one is being prepared.',
                default         => null,
            },
            'status'         => $status,
            'status_label'   => (self::STATUSES[$status] ?? [ucfirst($status)])[0],
            'status_colour'  => self::STATUSES[$status][1] ?? 'secondary',
            'can_decide'     => $isCurrent && in_array($status, Estimate::WITH_CUSTOMER_STATUSES, true),

            'container_no'   => $head['container_no'],
            'equipment'      => trim("{$head['size']}' {$head['type_code']}"),
            'iso_code'       => $head['iso_code'] ?? null,
            'customer'       => $head['customer'],
            'contact'        => $head['contact'] ?? null,
            'customer_email' => $head['customer_email'] ?? null,
            'survey_no'      => $head['survey_no'] ?? null,
            'job_no'         => $head['job_no'] ?? null,
            'job_type'       => $head['job_type'] ?? null,
            'prepared_by'    => $head['prepared_by'] ?? null,
            'estimate_date'  => Carbon::parse($head['estimate_date']),
            'original_date'  => $this->originalDate($estimate, $versionNo),
            'valid_until'    => Carbon::parse($head['valid_until']),
            'expired'        => Carbon::parse($head['valid_until'])->endOfDay()->isPast(),
            'currency'       => $head['currency'],
            // Tariffs are in USD; only another currency needs its rate.
            'usd_rate'       => $head['currency'] === 'USD' ? null : (float) $head['exchange_rate'],
            'taxable'        => (bool) $head['tax_applicable'],
            'scope_of_work'  => $head['scope_of_work'] ?? null,
            'terms'          => $head['terms'] ?? null,

            'lines'          => $lines->all(),
            'totals'         => $this->totals($lines, $head),
            'decisions'      => $this->decisions($lines, $head),
            // Only what was sent can be verified: a draft was never issued,
            // nor was a revision cancelled before it was sent.
            'verify_url'     => $version || (! $isDraft && self::sentBeforeVersions($estimate))
                ? self::verifyUrl($estimate, $versionNo) : null,
        ];
    }

    /** The QR code's link: it checks the version it is printed on. */
    public static function verifyUrl(Estimate $estimate, int $versionNo): string
    {
        return URL::signedRoute('documents.verify', ['type' => 'estimate', 'id' => $estimate->id, 'version' => $versionNo]);
    }

    /** Sent before versions were kept: its current version is the one that was sent. */
    public static function sentBeforeVersions(Estimate $estimate): bool
    {
        return $estimate->sent_at !== null && $estimate->status !== 'draft' && ! $estimate->versions()->exists();
    }

    /** The PDF file, for downloads and for the e-mail. */
    public function pdf(array $doc): \Barryvdh\DomPDF\PDF
    {
        $pdf = Pdf::loadView('estimates.pdf', ['doc' => $doc, 'company' => CompanySetting::current()])
            ->setPaper('a4')
            ->setOption(['isRemoteEnabled' => false, 'isFontSubsettingEnabled' => true, 'defaultFont' => 'DejaVu Sans']);
        $pdf->render();

        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $canvas->page_text($canvas->get_width() - 76, $canvas->get_height() - 27, 'Page {PAGE_NUM} of {PAGE_COUNT}',
            $dompdf->getFontMetrics()->getFont('DejaVu Sans'), 5, [0.45, 0.45, 0.45]);

        return $pdf;
    }

    public function filename(array $doc): string
    {
        $name = $doc['estimate_no'] . ($doc['version_no'] > 1 ? "-v{$doc['version_no']}" : '') . ($doc['is_draft'] ? '-DRAFT' : '');

        return preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) . '.pdf';
    }

    /** Photos of the survey the customer is offered, when the estimate includes them. */
    public static function photoCount(Estimate $estimate): int
    {
        $survey = $estimate->attach_photos ? $estimate->survey : null;

        return $survey
            ? $survey->documents()->where('mime_type', 'like', 'image/%')->count() + $survey->photos()->count()
            : 0;
    }

    /** A moment in the yard's time, naming the time zone: customers are often in another one. */
    public static function moment(?\DateTimeInterface $at): string
    {
        return $at ? Carbon::instance($at)->format('d M Y, H:i') . ' (' . config('app.timezone') . ' time)' : '-';
    }

    // ── Lines ───────────────────────────────────────────────────────────────

    private function lines(Estimate $estimate, array $lines, int $versionNo, bool $isCurrent): Collection
    {
        $live    = $isCurrent ? $estimate->lineItems()->pluck('approval_status', 'id') : collect();
        $actions = $estimate->approvalActions()->where('version_no', $versionNo)
            ->whereNotNull('estimate_line_item_id')->orderBy('id')->get()->keyBy('estimate_line_item_id');

        return collect($lines)->values()->map(function (array $line, int $i) use ($estimate, $live, $actions, $isCurrent) {
            $action   = $actions->get($line['id']);
            $decision = $isCurrent ? ($live[$line['id']] ?? 'pending')
                : ($action ? str_replace('line_', '', $action->action) : 'pending');
            // Approved before each line recorded its own decision (EstimateLineItem::clearedForRepair).
            if ($isCurrent && $estimate->status === 'approved' && $decision === 'pending') {
                $decision = 'approved';
            }

            $name  = fn (string $key) => $line[$key]['name'] ?? null;
            $flat  = (bool) ($line['price_is_flat'] ?? false);
            $hours = (float) $line['std_labor_hours'];

            return [
                'id'             => $line['id'],
                'no'             => $i + 1,
                'location'       => $line['location'] ?? null,
                'location_label' => $line['location_label'] ?? null,
                'component'      => $line['component_code']['code'] ?? null,
                'damage'         => $line['damage_code']['code'] ?? null,
                'repair'         => $line['repair_code']['code'] ?? null,
                'description'    => $line['component'],
                'work'           => implode(' · ', array_filter([$name('damage_code'), $name('repair_code')])) ?: null,
                'note'           => $line['damage_note'] ?? null,
                'size'           => $line['size_label'],
                'flat'           => $flat,
                // A flat price's hours are only planned: nothing is charged for them.
                'hours'          => $flat ? 0.0 : $hours,
                'rate'           => $flat ? 0.0 : (float) $line['labor_rate'],
                'labour'         => (float) $line['labor_amount'],
                'material'       => (float) $line['material_amount'],
                'other'          => (float) ($line['ancillary_amount'] ?? 0),
                'amount'         => (float) $line['line_amount'],
                'sscl'           => (float) $line['tax1_amount'],
                'vat'            => (float) $line['tax2_amount'],
                'decision'       => $decision,
                'decision_label' => self::DECISIONS[$decision][0] ?? ucfirst($decision),
                'decision_colour' => self::DECISIONS[$decision][1] ?? 'secondary',
                'decision_note'  => $action?->notes,
            ];
        });
    }

    // ── Totals ──────────────────────────────────────────────────────────────

    private function totals(Collection $lines, array $head): array
    {
        $sscl = (float) $head['sscl_amount'];
        $vat  = (float) $head['vat_amount'];

        return [
            'hours'       => round($lines->sum('hours'), 2),
            'labour'      => round($lines->sum('labour'), 2),
            'material'    => round($lines->sum('material'), 2),
            'other'       => round($lines->sum('other'), 2),
            'subtotal'    => (float) $head['subtotal'],
            'sscl'        => $sscl,
            'vat'         => $vat,
            // Estimates from before SSCL and VAT were kept apart.
            'other_tax'   => max(0, round((float) $head['tax_amount'] - $sscl - $vat, 2)),
            'grand_total' => (float) $head['grand_total'],
        ];
    }

    /**
     * What was decided, and what the approved lines come to. Their tax is
     * their own: lines can have different tax codes, so it is not a share of
     * the estimate's.
     *
     * @return array{counts: array<string, int>, amounts: array<string, float>, approved: array{subtotal: float, sscl: float, vat: float, other_tax: float, total: float}}
     */
    private function decisions(Collection $lines, array $head): array
    {
        $by       = $lines->groupBy('decision');
        $approved = $by->get('approved', collect());
        $subtotal = round($approved->sum('amount'), 2);
        $sscl     = round($approved->sum('sscl'), 2);
        $vat      = round($approved->sum('vat'), 2);
        $otherTax = 0.0;

        $tax      = (float) $head['tax_amount'];
        $lineTax  = $lines->sum('sscl') + $lines->sum('vat');
        if (abs($tax - $lineTax) > 0.05 && (float) $head['subtotal'] > 0) {
            // Older estimates kept their tax only as a total: a share is all there is.
            $share = $subtotal / (float) $head['subtotal'];
            [$sscl, $vat] = [round((float) $head['sscl_amount'] * $share, 2), round((float) $head['vat_amount'] * $share, 2)];
            $otherTax = max(0, round($tax * $share - $sscl - $vat, 2));
        }

        return [
            'counts'   => $by->map->count()->all(),
            'amounts'  => $by->map(fn ($group) => round($group->sum('amount'), 2))->all(),
            'approved' => [
                'subtotal' => $subtotal, 'sscl' => $sscl, 'vat' => $vat, 'other_tax' => $otherTax,
                'total' => round($subtotal + $sscl + $vat + $otherTax, 2),
            ],
        ];
    }

    // ── Versions ────────────────────────────────────────────────────────────

    /** The latest version sent after this one, if any. A newer draft is not mentioned. */
    private function newerVersion(Estimate $estimate, int $versionNo): ?int
    {
        $latest = (int) $estimate->versions()->max('version_no');

        return $latest > $versionNo ? $latest : null;
    }

    /** The first version's date, on a later version. */
    private function originalDate(Estimate $estimate, int $versionNo): ?Carbon
    {
        $first = $versionNo > 1 ? $estimate->versions()->reorder('version_no')->first() : null;

        return $first && $first->version_no < $versionNo ? Carbon::parse($first->content['estimate']['estimate_date']) : null;
    }
}
