<?php

namespace App\Services;

use App\Models\Container;
use App\Models\Customer;
use App\Models\GateMovement;
use App\Models\Survey;
use App\Models\YardJob;
use App\Support\ContainerVisitState;
use App\Support\DaysInYard;
use App\Support\MrStatusCatalogue;
use Carbon\Carbon;
use Illuminate\Support\Collection;

/**
 * A survey inspects one gate-in movement (surveys.gate_movement_id) and
 * belongs to that movement's job: the stay's main job on an ordinary
 * arrival, the rental sub job when a renter brings the box back.
 *
 * - options(): the survey screen's container list. Each in-yard box's
 *   current gate-in, and any earlier gate-in of the same visit that has no
 *   survey yet (a box rented out and returned arrives twice under one main
 *   job). Each with its job, party and the surveys it already has.
 * - window(): the dates a gate-in can be inspected on: from the gate-in to
 *   the box's next gate-out (an earlier gate-in), or to today (the current
 *   one). Damage seen after the box left again is not that arrival's.
 * - inspect(): what the screen shows for the chosen movement, and the
 *   checks the save repeats. Blockers stop the survey; warnings are shown
 *   and the surveyor may go on.
 * - customerFor(): the party a survey bills: the movement's holding party,
 *   so the renter on a rental return (GateMovement::holdingParty()).
 */
class SurveyVisitService
{
    /** Labels of surveys.survey_type (the form's choices). */
    public const TYPES = [
        'damage_survey'           => 'Damage Survey',
        'pre_trip_inspection'     => 'Pre-trip Inspection',
        'repair_assessment'       => 'Repair Assessment',
        'condition_survey'        => 'Condition Survey',
        'pre_delivery_inspection' => 'Pre-delivery Inspection',
    ];

    /** A survey in these statuses can still be edited from the picker. */
    public const EDITABLE = ['open', 'in_progress'];

    /** @return Collection<int, GateMovement> gate-ins that can be surveyed, with option fields set */
    public function options(): Collection
    {
        $containers = Container::with('equipmentType:id,eqt_code,description')
            ->whereIn('status', Container::IN_YARD_STATUSES)
            ->orderBy('container_no')
            ->get(['id', 'container_no', 'size', 'type_code', 'equipment_type_id', 'status', 'mr_status', 'mr_lane']);

        // Every gate-in of those boxes, newest first, in one query.
        $byBox = GateMovement::with(['yardJob.jobType:id,job_type_name,type_short_code', 'yardJob.heldBy:id,name', 'yardJob.customer:id,name', 'customer:id,name'])
            ->where('movement_type', 'in')
            ->whereIn('container_id', $containers->pluck('id'))
            ->whereNotNull('gate_in_time')
            ->orderBy('container_id')->orderByDesc('gate_in_time')->orderByDesc('id')
            ->get()
            ->groupBy('container_id');

        $surveys = Survey::whereIn('gate_movement_id', $byBox->flatten()->pluck('id'))
            ->where('status', '!=', 'cancelled')
            ->orderBy('id')->get(['id', 'gate_movement_id', 'survey_no', 'survey_type', 'status'])
            ->groupBy('gate_movement_id');

        $options = collect();
        foreach ($containers as $c) {
            $ins = $byBox[$c->id] ?? collect();
            if ($ins->isEmpty()) {
                continue;
            }
            $current = $ins->first();
            $picks   = [$current];

            // Earlier gate-ins of the same visit (same main job, still open), not yet surveyed.
            if ($ins->count() > 1 && $current->yardJob) {
                $root = $current->yardJob->rootJob();
                foreach ($ins->slice(1) as $earlier) {
                    if ($root->isActive() && ! isset($surveys[$earlier->id])
                        && $earlier->yardJob && $earlier->yardJob->rootJob()->id === $root->id) {
                        $picks[] = $earlier;
                    }
                }
            }

            foreach (array_reverse($picks) as $m) {   // oldest first
                $m->setRelation('container', $c);
                $job = $m->yardJob;
                $m->option_eqt     = $c->equipmentType?->eqt_code ?: trim($c->size . ' ' . $c->type_code);
                $m->option_days    = DaysInYard::between($m->gate_in_time);
                $m->option_mr      = $c->mr_status ? MrStatusCatalogue::label($c->mr_status, $c->mr_lane) : '';
                $m->option_job     = $job?->job_no;
                $m->option_purpose = $job ? ($job->jobType?->job_type_name ?? $job->job_type_code) : null;
                $m->option_sub     = (bool) $job?->parent_job_id;
                $m->option_party   = $this->party($m)?->name;
                $m->option_date    = $m->gate_in_time->format('d M Y');
                $m->option_earlier = $m !== $current;
                $m->option_until   = $m !== $current ? $this->window($m)['to']?->format('d M Y') : null;
                $m->option_surveys = ($surveys[$m->id] ?? collect())->pluck('survey_no')->implode(', ');
                $options->push($m);
            }
        }

        return $options;
    }

    /**
     * The dates this gate-in can be inspected on: from its gate-in to the
     * box's next gate-out (else its next gate-in), or open-ended (today, the
     * form's limit) for the current arrival.
     *
     * @return array{from: ?Carbon, to: ?Carbon}
     */
    public function window(GateMovement $movement): array
    {
        $at = $movement->gate_in_time;
        if (! $at) {
            return ['from' => null, 'to' => null];
        }

        $after = fn (string $type, string $col) => GateMovement::where('container_id', $movement->container_id)
            ->where('movement_type', $type)->where('id', '!=', $movement->id)
            ->where($col, '>', $at)->orderBy($col)->value($col);

        $next = $after('out', 'gate_out_time') ?? $after('in', 'gate_in_time');

        return [
            'from' => $at->copy()->startOfDay(),
            'to'   => $next ? Carbon::parse($next)->startOfDay() : null,
        ];
    }

    /** The party the survey (and so its estimate) belongs to. */
    public function customerFor(GateMovement $movement): ?Customer
    {
        return $this->party($movement);
    }

    public function inspect(GateMovement $movement): array
    {
        $movement->loadMissing(['container.equipmentType', 'yardJob.jobType', 'yardJob.heldBy', 'yardJob.customer', 'customer']);
        $container = $movement->container;
        $job       = $movement->yardJob;
        $main      = $job?->rootJob();
        $main?->loadMissing(['jobType', 'customer']);
        $party     = $this->party($movement);

        $blockers = [];
        $warnings = [];

        $latest = GateMovement::with('yardJob')->where('container_id', $container->id)->where('movement_type', 'in')
            ->orderByDesc('gate_in_time')->orderByDesc('id')->first();
        $earlier = $latest && (int) $latest->id !== (int) $movement->id;
        $window  = $this->window($movement);
        if (! in_array($container->status, Container::IN_YARD_STATUSES, true)) {
            $blockers[] = "Container {$container->container_no} is not in the yard (status: {$container->status}).";
        } elseif ($earlier && ! ($main && $latest->yardJob && $latest->yardJob->rootJob()->id === $main->id)) {
            $blockers[] = 'This gate-in belongs to an earlier visit of the box. Survey a gate-in of its current visit.';
        }
        if ($main && ! $main->isActive()) {
            $blockers[] = "Its main job {$main->job_no} is " . strtolower(YardJob::statusLabel($main->status)) . '. A survey can only be raised inside an open job.';
        }

        // Warnings (the yard's decisions, 25 Nov: warn only).
        if ($earlier && $window['to']) {
            $warnings[] = 'An earlier gate-in: the box left the yard on ' . $window['to']->format('d M Y') . ' and came back. '
                . 'Record only an inspection made before it left; the inspection date must be on or before ' . $window['to']->format('d M Y') . '.';
        }
        $open = Survey::where('gate_movement_id', $movement->id)->whereNotIn('status', ['closed', 'cancelled'])->get(['survey_no', 'status']);
        if ($open->isNotEmpty()) {
            $warnings[] = 'This gate-in already has ' . $open->count() . ' survey(s): '
                . $open->map(fn ($s) => $s->survey_no . ' (' . str_replace('_', ' ', $s->status) . ')')->implode(', ')
                . '. Go on only if another survey is really needed.';
        }
        if ($job && $job->jobType && ! $job->jobType->survey_applicable) {
            $warnings[] = 'A survey is not expected for this job type (' . ($job->jobType->job_type_name ?? $job->job_type_code) . ').';
        }
        $visit = ContainerVisitState::for($container);
        if ($visit->isLaden()) {
            $warnings[] = 'The box is laden on this visit.';
        }
        if (! $job) {
            $warnings[] = 'This gate-in has no job (recorded before jobs existed). The survey will not be linked to a job.';
        }

        $rental = $job && $job->parent_job_id;

        return [
            'movement' => [
                'id'        => $movement->id,
                'eir_no'    => $movement->eir_no,
                'gate_in'   => $movement->gate_in_time?->format('d M Y H:i'),
                'days'      => DaysInYard::between($movement->gate_in_time),
                'ref'       => $this->gateRef($movement),
            ],
            'container' => [
                'id'           => $container->id,
                'container_no' => $container->container_no,
                'size'         => $container->size,
                'size_type'    => trim($container->size . "' " . $container->type_code),
                'eqt'          => $container->equipmentType?->eqt_code,
                'cargo_status' => ucfirst($visit->cargoStatus),
                'condition'    => $container->condition ? ucfirst(str_replace('_', ' ', $container->condition)) : null,
                'mr_status'    => $container->mr_status ? MrStatusCatalogue::label($container->mr_status, $container->mr_lane) : null,
            ],
            'job'      => $job ? $this->jobRow($job) : null,
            'main_job' => ($main && $job && $main->id !== $job->id) ? $this->jobRow($main) : null,
            'is_sub_job' => (bool) $rental,
            'party'    => $party ? ['id' => $party->id, 'name' => $party->name] : null,
            'party_note' => $movement->heldByAnotherParty()
                ? 'On hire from ' . ($movement->customer?->name ?? 'the owner') . ': the survey and its estimate are the renter\'s.'
                : null,
            // Existing surveys: the screen offers Open, and Continue editing while editable.
            'surveys'  => Survey::where('gate_movement_id', $movement->id)->where('status', '!=', 'cancelled')->latest('id')
                ->get(['id', 'survey_no', 'survey_type', 'status', 'inspection_date'])
                ->map(fn ($s) => [
                    'survey_no'  => $s->survey_no,
                    'type'       => $s->survey_type,
                    'type_label' => self::TYPES[$s->survey_type] ?? $s->survey_type,
                    'status'     => str_replace('_', ' ', $s->status),
                    'date'       => $s->inspection_date ? Carbon::parse($s->inspection_date)->format('d M Y') : null,
                    'url'        => route('surveys.show', $s),
                    'edit_url'   => in_array($s->status, self::EDITABLE, true) && auth()->user()?->can('surveys.edit')
                                    ? route('surveys.edit', $s) : null,
                ])->all(),
            'is_earlier'    => $earlier,
            'earliest_date' => $window['from']?->toDateString(),
            'latest_date'   => $window['to']?->toDateString(),
            'blockers' => $blockers,
            'warnings' => $warnings,
        ];
    }

    /** Why this inspection date cannot be used, or null. Future dates are refused by the form. */
    public function dateError(GateMovement $movement, ?string $date): ?string
    {
        if (! $date) {
            return null;
        }
        $w = $this->window($movement);
        $d = Carbon::parse($date)->startOfDay();
        if ($w['from'] && $d->lt($w['from'])) {
            return 'The inspection date cannot be before the gate-in (' . $w['from']->format('d M Y') . ').';
        }
        if ($w['to'] && $d->gt($w['to'])) {
            return 'The box left the yard on ' . $w['to']->format('d M Y') . ' after this gate-in. '
                . 'An inspection of this arrival must be dated on or before then.';
        }

        return null;
    }

    /** The reference printed on the survey: the EIR number, else GI-00123. */
    public function gateRef(GateMovement $movement): string
    {
        return $movement->eir_no ?: 'GI-' . str_pad((string) $movement->id, 5, '0', STR_PAD_LEFT);
    }

    private function party(GateMovement $movement): ?Customer
    {
        return $movement->holdingParty();
    }

    private function jobRow(YardJob $job): array
    {
        return [
            'job_no'  => $job->job_no,
            'purpose' => $job->jobType?->job_type_name ?? $job->job_type_code,
            'party'   => $job->holder()?->name,
            'status'  => YardJob::statusLabel($job->status),
            'badge'   => YardJob::statusBadgeClass($job->status),
            'url'     => route('yard.jobs.show', $job),
        ];
    }
}
