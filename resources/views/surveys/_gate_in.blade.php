{{-- The gate-in a survey inspects, and whether its job is a sub job
     (SurveyVisitService). $survey: the survey. --}}
@php
    $gm   = $survey->gateMovement;
    $job  = $survey->yardJob;
    $main = $job?->parent_job_id ? $job->rootJob() : null;
@endphp
<div class="font-monospace fw-semibold">{{ $survey->gate_in_ref ?? '-' }}</div>
@if($gm?->gate_in_time)
    <div class="text-muted small">Gate-in {{ $gm->gate_in_time->format('d M Y H:i') }}</div>
@endif
@if($main)
    <div class="small text-primary" title="The survey belongs to this sub job, not the original gate-in job">
        <i class="bi bi-diagram-3 me-1"></i>Sub job {{ $job->job_no }} of
        <a href="{{ route('yard.jobs.show', $main) }}" class="font-monospace">{{ $main->job_no }}</a>
    </div>
@endif
