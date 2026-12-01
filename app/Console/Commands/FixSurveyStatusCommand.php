<?php

namespace App\Console\Commands;

use App\Models\Container;
use App\Models\Estimate;
use App\Models\Survey;
use App\Services\ContainerMrStatusService;
use App\Services\SurveyStatusService;
use App\Support\MrStatusCatalogue as Cat;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Surveys whose status does not match their estimates, and the boxes whose
 * saved M&R status changes with the same rules (docs/estimate-iicl-plan.md,
 * section 19).
 *
 * An estimate used to set Estimate Sent on its survey when it was created, not
 * when it was sent. A closed survey is never changed. One that says Estimate
 * Sent or Approved with no estimate, or only cancelled ones, is only listed.
 *
 *   php artisan surveys:fix-status                      # report only
 *   php artisan surveys:fix-status --fix                # apply
 *   php artisan surveys:fix-status --survey=CCD-SRV-0010
 */
class FixSurveyStatusCommand extends Command
{
    protected $signature = 'surveys:fix-status
        {--survey= : one survey number, and its box}
        {--fix : write the changes (otherwise report only)}';

    protected $description = 'Correct survey statuses that do not match their estimates, and the M&R status of their boxes (report first).';

    /** A saved M&R status is compared only where an estimate decides it, before or after. */
    private const ESTIMATE_CODES = [Cat::ESTIMATE_PENDING, Cat::ESTIMATE_SENT, Cat::ESTIMATE_APPROVED, Cat::ESTIMATE_REJECTED];

    public function handle(SurveyStatusService $statuses, ContainerMrStatusService $mr): int
    {
        $fix = (bool) $this->option('fix');
        $no  = $this->option('survey');
        $this->line(($fix ? 'Applying' : 'Report only (add --fix to apply)') . ' - database: ' . DB::getDatabaseName());

        if ($no && ! Survey::where('survey_no', $no)->exists()) {
            $this->error("No survey found with number {$no}.");

            return self::FAILURE;
        }

        $wrong = $check = [];
        Survey::with('estimates')->when($no, fn ($q) => $q->where('survey_no', $no))
            ->where('status', '!=', 'closed')->chunkById(200, function (Collection $surveys) use ($statuses, &$wrong, &$check) {
                foreach ($surveys as $survey) {
                    if ($statuses->needsChecking($survey)) {
                        $check[] = $survey;
                    } elseif ($statuses->correct($survey) !== $survey->status) {
                        $wrong[] = $survey;
                    }
                }
            });

        $this->newLine();
        if ($wrong) {
            $this->warn(count($wrong) . ' survey(s) whose status does not match their estimates:');
            $this->table(['Survey', 'Container', 'Estimates', 'Status now', 'Should be'], array_map(
                fn ($s) => [...$this->row($s), SurveyStatusService::LABELS[$statuses->correct($s)]], $wrong));
        } else {
            $this->info('Every survey status matches its estimates.');
        }
        if ($check) {
            $this->warn(count($check) . ' survey(s) to check by hand. No estimate, or only cancelled ones, so nothing is changed:');
            $this->table(['Survey', 'Container', 'Estimates', 'Status now'], array_map(fn ($s) => $this->row($s), $check));
        }

        if ($fix) {
            foreach ($wrong as $survey) {
                // Read again: it may have changed since the report.
                DB::transaction(function () use ($survey, $statuses) {
                    $now = Survey::whereKey($survey->id)->lockForUpdate()->first();
                    if ($now && ($status = $statuses->correct($now)) !== $now->status) {
                        $now->update(['status' => $status]);
                    }
                });
            }
        }

        $boxes = $this->boxes($mr, $no, $fix);

        $this->newLine();
        $total = count($wrong) + $boxes;
        if (! $total) {
            $this->info('Nothing to change.');
        } elseif ($fix) {
            $this->info('Done. Run it again without --fix: it should find nothing to change.');
        } else {
            $this->line('Report only: nothing was changed. Check whether any link was shared outside the system, then add --fix.');
        }

        return self::SUCCESS;
    }

    /** Boxes whose saved M&R status is not what the rules now give. */
    private function boxes(ContainerMrStatusService $mr, ?string $surveyNo, bool $fix): int
    {
        $rows = [];
        Container::whereIn('id', Survey::when($surveyNo, fn ($q) => $q->where('survey_no', $surveyNo))->select('container_id'))
            ->when(! $surveyNo, fn ($q) => $q->orWhereIn('id', Estimate::select('container_id')))
            ->chunkById(200, function (Collection $boxes) use ($mr, $fix, &$rows) {
                foreach ($boxes as $box) {
                    // Correcting a survey above has already updated its box in the database.
                    $now = $mr->forContainer($box)->code;
                    if ($now === $box->mr_status || ! array_intersect([$now, $box->mr_status], self::ESTIMATE_CODES)) {
                        continue;
                    }
                    $rows[] = [$box->container_no, Cat::label($box->mr_status ?? '') ?: '-', Cat::label($now)];
                    if ($fix) {
                        $mr->refresh($box);
                    }
                }
            });

        if ($rows) {
            $this->warn(count($rows) . ($fix ? ' more box(es) with their M&R status updated:' : ' box(es) whose M&R status changes:'));
            $this->table(['Container', 'M&R status now', 'Should be'], $rows);
        } else {
            $this->info($fix ? 'No other box M&R status to update.' : 'Every box M&R status matches.');
        }

        return count($rows);
    }

    private function row(Survey $survey): array
    {
        return [
            $survey->survey_no, $survey->container_no,
            $survey->estimates->map(fn ($e) => "{$e->estimate_no} (" . str_replace('_', ' ', $e->status) . ')')->implode(', ') ?: 'none',
            SurveyStatusService::LABELS[$survey->status] ?? $survey->status,
        ];
    }
}
