<?php

namespace App\Http\Controllers\Portal;

use App\Facades\Documents;
use App\Http\Controllers\Controller;
use App\Mail\EstimateApprovalReceivedMail;
use App\Models\CompanySetting;
use App\Models\Document;
use App\Exceptions\EstimateRefused;
use App\Models\Estimate;
use App\Models\EstimateLineItem;
use App\Models\Survey;
use App\Models\InternalNotificationEmail;
use App\Models\PortalToken;
use App\Services\ConfiguredMailer;
use App\Services\EstimateApprovalService;
use App\Services\EstimateDocument;
use App\Services\NotificationService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;

class PortalEstimateController extends Controller
{
    private function resolveToken(string $token): PortalToken
    {
        $pt = PortalToken::where('token', $token)->first();

        if (!$pt || !$pt->isValid()) {
            abort(403, 'This link has expired or is no longer valid.');
        }

        // A draft is still being written (or revised), so it is not shown. A
        // decision on one is refused by EstimateApprovalService.
        $estimate = $pt->tokenable;
        if ($estimate instanceof Estimate && $estimate->status === 'draft'
            && (request()->isMethod('GET') || request()->routeIs('portal.estimate.upload-signed'))) {
            throw new HttpResponseException(response()->view('portal.estimate.unavailable', [
                'estimate' => $estimate,
                'company'  => CompanySetting::current(),
            ]));
        }

        // Someone who is no longer billed sees nothing.
        if ($estimate instanceof Estimate && $estimate->status !== 'draft'
            && ! in_array($this->party($pt), $estimate->payerIds(), true)) {
            abort(403, 'This link has expired or is no longer valid.');
        }

        $pt->markAccessed();
        return $pt;
    }

    /**
     * Whose link it is. Everything on these pages is limited to this
     * customer, and it comes only from the link, never from the request. A
     * link from before parties is the estimate's customer's.
     */
    private function party(PortalToken $token): int
    {
        return (int) ($token->customer_id ?? $token->tokenable?->customer_id);
    }

    /** This customer's signed copies: never another's. */
    private function signedCopies(Estimate $estimate, int $party)
    {
        return $estimate->documents()->where('document_type', 'signed_approval')
            ->where(fn ($q) => $q->where('customer_id', $party)
                ->when($party === (int) $estimate->customer_id, fn ($own) => $own->orWhereNull('customer_id')));
    }

    public function show(string $token)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404, 'Estimate not found.');
        }

        return view('portal.estimate.show', [
            'doc'         => app(EstimateDocument::class)->build($estimate, null, $this->party($portalToken)),
            'estimate'    => $estimate,
            'portalToken' => $portalToken,
            'company'     => CompanySetting::current(),
            'token'       => $token,
            'photoCount'  => EstimateDocument::photoCount($estimate),
            'signedDoc'   => $this->signedCopies($estimate, $this->party($portalToken))->latest('id')->first(),
        ]);
    }

    public function bulkApprove(Request $request, string $token)
    {
        $request->validate([
            'approver_name'        => ['required', 'string', 'max:150'],
            'approver_designation' => ['required', 'string', 'max:150'],
            'notes'                => ['nullable', 'string', 'max:1000'],
            'authorisation_number' => ['nullable', 'string', 'max:35'],
        ]);

        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404);
        }

        try {
            $estimate = app(EstimateApprovalService::class)
                ->approveRemaining($estimate, $this->approver($request, $portalToken), $request->notes,
                    $this->party($portalToken), $request->authorisation_number);
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        $answer = $this->notifyWhenDecided($estimate, $portalToken, $request->notes);

        return back()->with('success', $answer === 'approved'
            ? 'Estimate approved successfully. The depot has been notified.'
            : 'The remaining lines are approved. Lines you rejected or sent back will not be repaired. The depot has been notified.');
    }

        public function bulkReject(Request $request, string $token)
    {
        $request->validate([
            'approver_name'        => ['required', 'string', 'max:150'],
            'approver_designation' => ['required', 'string', 'max:150'],
            'notes'                => ['required', 'string', 'max:1000'],
        ]);

        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404);
        }

        try {
            $estimate = app(EstimateApprovalService::class)
                ->rejectAll($estimate, $this->approver($request, $portalToken), $request->notes, $this->party($portalToken));
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->notifyWhenDecided($estimate, $portalToken, $request->notes);

        return back()->with('info', 'Estimate rejected. The depot has been notified.');
    }

        public function lineAction(Request $request, string $token, EstimateLineItem $lineItem)
    {
        $request->validate([
            'action'               => ['required', 'in:approved,rejected,amended'],
            'approver_name'        => ['required', 'string', 'max:150'],
            'approver_designation' => ['required', 'string', 'max:150'],
            'notes'                => ['nullable', 'string', 'max:1000'],
            'authorisation_number' => ['nullable', 'string', 'max:35'],
        ]);

        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate || $lineItem->estimate_id !== $estimate->id
            || $lineItem->partyKey() !== $this->party($portalToken)) {
            abort(403);
        }

        try {
            $estimate = app(EstimateApprovalService::class)
                ->decideLine($estimate, $lineItem->id, $request->action, $this->approver($request, $portalToken), $request->notes,
                    $this->party($portalToken), $request->authorisation_number);
        } catch (EstimateRefused $e) {
            return back()->with('error', $e->getMessage());
        }

        $this->notifyWhenDecided($estimate, $portalToken, $request->notes);

        return back()->with('success', 'Line item ' . $request->action . '.');
    }

    /** Tell the depot once, when this customer has decided their last line. @return string their answer */
    private function notifyWhenDecided(Estimate $estimate, PortalToken $portalToken, ?string $notes): string
    {
        $party  = $this->party($portalToken);
        $answer = EstimateApprovalService::statusOf($estimate->lineItems()->forParty($party)->pluck('approval_status'));
        if ($answer !== 'under_review') {
            $this->notifyDepot($estimate, $answer, $notes, $party);
        }

        return $answer;
    }

    /** Who decided, kept with each decision as evidence. */
    private function approver(Request $request, PortalToken $portalToken): array
    {
        return [
            'approver_name'        => $request->approver_name,
            'approver_designation' => $request->approver_designation,
            'ip_address'           => $request->ip(),
            'user_agent'           => $request->userAgent(),
            'performed_by_email'   => $portalToken->email,
        ];
    }

        public function pdf(string $token)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404, 'Estimate not found.');
        }

        $documents = app(EstimateDocument::class);
        $doc       = $documents->build($estimate, null, $this->party($portalToken));

        return $documents->pdf($doc)->stream($documents->filename($doc));
    }

    public function approvalForm(string $token)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404, 'Estimate not found.');
        }

        return view('portal.estimate.approval-form', [
            'doc'     => app(EstimateDocument::class)->build($estimate, null, $this->party($portalToken)),
            'company' => CompanySetting::current(),
            'backUrl' => route('portal.estimate.show', $token),
            // Who last decided this customer's lines, to fill in the signature block.
            'latestApprover' => $estimate->approvalActions()->where('version_no', $estimate->version_no)
                ->whereIn('estimate_line_item_id', $estimate->lineItems()->forParty($this->party($portalToken))->select('id'))
                ->whereNotNull('approver_name')->latest('id')->first(),
        ]);
    }

    public function uploadSignedApproval(Request $request, string $token)
    {
        $request->validate([
            'signed_document' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ]);

        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404, 'Estimate not found.');
        }

        // A new copy replaces this customer's own, never another's.
        $party    = $this->party($portalToken);
        $existing = $this->signedCopies($estimate, $party)->get();
        foreach ($existing as $doc) {
            Documents::delete($doc);
        }

        Documents::uploadFor(
            $estimate,
            $request->file('signed_document'),
            'estimates/signed-approvals/' . $estimate->id,
            [
                'customer_id'   => $party,
                'document_type' => 'signed_approval',
                'label'         => 'Signed Approval - ' . $estimate->estimate_no,
            ]
        );

        return back()->with('success', 'Signed approval document uploaded successfully. The depot will be notified.');
    }

    public function viewSignedDoc(string $token, Document $document)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        abort_unless($estimate, 404);
        abort_unless($this->signedCopies($estimate, $this->party($portalToken))->whereKey($document->id)->exists(), 403);

        return Documents::stream($document, true);
    }

    public function photos(string $token)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;

        if (!$estimate) {
            abort(404, 'Estimate not found.');
        }

        $company = CompanySetting::current();
        abort_unless($estimate->attach_photos, 404);
        $survey = $estimate->survey;

        // New document-manager photos (polymorphic Document records)
        $documents    = $survey
            ? $survey->documents()->where('mime_type', 'like', 'image/%')->latest()->get()
            : collect();

        // Legacy SurveyPhoto records
        $legacyPhotos = $survey ? $survey->photos : collect();

        $totalCount = $documents->count() + $legacyPhotos->count();

        return view('portal.estimate.photos',
            compact('estimate', 'portalToken', 'company', 'token', 'documents', 'legacyPhotos', 'totalCount'));
    }

    public function viewPhoto(string $token, Document $document)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;
        $survey     = $estimate?->attach_photos ? $estimate->survey : null;

        abort_unless($survey, 404);
        abort_unless(
            $document->documentable_type === Survey::class
            && $document->documentable_id === $survey->id
            && $document->isImage(),
            403
        );

        return Documents::stream($document, true);
    }

    public function downloadPhoto(string $token, Document $document)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;
        $survey     = $estimate?->attach_photos ? $estimate->survey : null;

        abort_unless($survey, 404);
        abort_unless(
            $document->documentable_type === Survey::class
            && $document->documentable_id === $survey->id
            && $document->isImage(),
            403
        );

        return Documents::stream($document, false); // false = attachment (download)
    }

    public function downloadAllPhotos(string $token)
    {
        $portalToken = $this->resolveToken($token);
        $estimate    = $portalToken->tokenable;
        $survey     = $estimate?->attach_photos ? $estimate->survey : null;

        abort_unless($survey, 404);

        $documents    = $survey->documents()->where('mime_type', 'like', 'image/%')->get();
        $legacyPhotos = $survey->photos;

        abort_if($documents->isEmpty() && $legacyPhotos->isEmpty(), 404, 'No photos available.');

        $tempDir  = storage_path('app/temp');
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $baseName  = 'survey-' . $estimate->estimate_no . '-' . time();
        $usedNames = [];
        $idx       = 1;

        if (class_exists('ZipArchive')) {
            // ZIP (preferred when extension is available)
            $archivePath  = $tempDir . '/' . $baseName . '.zip';
            $downloadName = 'survey-photos-' . $estimate->estimate_no . '-' . $survey->survey_no . '.zip';

            $zip = new \ZipArchive();
            abort_unless($zip->open($archivePath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true, 500);

            foreach ($documents as $doc) {
                try {
                    $content = Documents::get($doc);
                    $name    = $doc->original_name ?: ('photo-' . $idx . '.jpg');
                    if (isset($usedNames[$name])) {
                        $info = pathinfo($name);
                        $name = ($info['filename'] ?? 'photo') . '-' . $idx . '.' . ($info['extension'] ?? 'jpg');
                    }
                    $usedNames[$name] = true;
                    $zip->addFromString($name, $content);
                    $idx++;
                } catch (\Throwable $e) {
                    \Log::warning('Portal ZIP: skipped document ' . $doc->id . ': ' . $e->getMessage());
                }
            }

            foreach ($legacyPhotos as $photo) {
                try {
                    $fullPath = public_path('storage/' . $photo->photo_path);
                    if (file_exists($fullPath)) {
                        $ext  = pathinfo($photo->photo_path, PATHINFO_EXTENSION) ?: 'jpg';
                        $name = 'photo-' . $idx . '.' . $ext;
                        $zip->addFile($fullPath, $name);
                        $idx++;
                    }
                } catch (\Throwable $e) {
                    \Log::warning('Portal ZIP: skipped legacy photo ' . $photo->id . ': ' . $e->getMessage());
                }
            }

            $zip->close();

        } else {
            // Fallback: tar.gz (no php-zip extension required)
            $tarPath      = $tempDir . '/' . $baseName . '.tar';
            $archivePath  = $tarPath . '.gz';
            $downloadName = 'survey-photos-' . $estimate->estimate_no . '-' . $survey->survey_no . '.tar.gz';

            $phar = new \PharData($tarPath);

            foreach ($documents as $doc) {
                try {
                    $content = Documents::get($doc);
                    $name    = $doc->original_name ?: ('photo-' . $idx . '.jpg');
                    if (isset($usedNames[$name])) {
                        $info = pathinfo($name);
                        $name = ($info['filename'] ?? 'photo') . '-' . $idx . '.' . ($info['extension'] ?? 'jpg');
                    }
                    $usedNames[$name] = true;
                    $phar->addFromString($name, $content);
                    $idx++;
                } catch (\Throwable $e) {
                    \Log::warning('Portal archive: skipped document ' . $doc->id . ': ' . $e->getMessage());
                }
            }

            foreach ($legacyPhotos as $photo) {
                try {
                    $fullPath = public_path('storage/' . $photo->photo_path);
                    if (file_exists($fullPath)) {
                        $ext  = pathinfo($photo->photo_path, PATHINFO_EXTENSION) ?: 'jpg';
                        $name = 'photo-' . $idx . '.' . $ext;
                        $phar->addFile($fullPath, $name);
                        $idx++;
                    }
                } catch (\Throwable $e) {
                    \Log::warning('Portal archive: skipped legacy photo ' . $photo->id . ': ' . $e->getMessage());
                }
            }

            $phar->compress(\Phar::GZ);
            unset($phar);
            @unlink($tarPath);
        }

        return response()->download($archivePath, $downloadName)->deleteFileAfterSend(true);
    }

    private function notifyDepot(Estimate $estimate, string $action, ?string $notes, int $party): void
    {
        $customer = \App\Models\Customer::find($party)?->name ?? 'The customer';
        // In-app push notification to all active yard users
        $label = match ($action) {
            'approved'           => 'Approved',
            'rejected'           => 'Rejected',
            'partially_approved' => 'Partially Approved',
            default              => ucfirst($action),
        };
        $notifType = match ($action) {
            'approved'           => 'success',
            'rejected'           => 'danger',
            'partially_approved' => 'warning',
            default              => 'info',
        };

        NotificationService::notifyAll(
            title: "Estimate {$label} - {$estimate->estimate_no}",
            body:  "{$customer}: {$label}, container {$estimate->container_no}."
                . ($estimate->status === 'under_review' ? ' Another party has still to decide.' : ''),
            type:  $notifType,
            url:   route('estimates.show', $estimate),
        );

        // Email — createdBy + all active internal recipients for estimate_approval
        try {
            $estimate->load('createdBy');
            $internalList = InternalNotificationEmail::forCategory('estimate_approval');

            $toEmails = collect([$estimate->createdBy?->email])
                ->merge($internalList->where('address_type', 'to')->pluck('email'))
                ->filter()
                ->unique()
                ->values();

            $ccEmails = $internalList->where('address_type', 'cc')
                ->pluck('email')
                ->filter()
                ->values();

            if ($toEmails->isEmpty()) {
                return;
            }

            // Route through the dedicated internal sender when configured;
            // otherwise this falls back to the external 'general' config and,
            // failing that, the default mailer.
            $mail = ConfiguredMailer::forCategory('estimate_approval', 'internal')->to($toEmails->first());

            $allCC = $toEmails->slice(1)->merge($ccEmails)->values()->toArray();
            if (!empty($allCC)) {
                $mail->cc($allCC);
            }

            $mail->send(new EstimateApprovalReceivedMail($estimate, $action, $notes, $party));

        } catch (\Throwable $e) {
            \Log::error('Failed to send depot notification email: ' . $e->getMessage());
        }
    }
}
