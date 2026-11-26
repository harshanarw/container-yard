@extends('layouts.app')

@section('title', 'M&R Settings')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('settings.index') }}" class="text-decoration-none">Settings</a></li>
    <li class="breadcrumb-item active">M&amp;R Settings</li>
@endsection

@section('content')

<div class="page-header d-flex align-items-center justify-content-between">
    <div>
        <h4><i class="bi bi-wrench-adjustable me-2 text-primary"></i>M&amp;R Settings</h4>
        <p class="text-muted mb-0 small">How this yard records surveys, estimates and repairs.</p>
    </div>
</div>

<form method="POST" action="{{ route('settings.mr.update') }}">
    @csrf

    <div class="card content-card mb-4" style="max-width: 860px;">
        <div class="card-header py-2">
            <i class="bi bi-clipboard-pulse me-2 text-primary"></i>Damage assessment
        </div>
        <div class="card-body">
            <div class="d-flex align-items-start gap-3">
                <div class="form-check form-switch mt-1">
                    <input type="hidden" name="mr_show_severity" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="mrShowSeverity"
                           name="mr_show_severity" value="1" style="transform: scale(1.25);"
                           @checked($settings->mr_show_severity) @disabled(! $canEdit)>
                </div>
                <div>
                    <label for="mrShowSeverity" class="form-label fw-semibold mb-1">Show damage severity</label>
                    <div class="small text-muted">
                        On: each damage is graded <span class="badge bg-light text-dark border">Minor</span>
                        <span class="badge bg-warning text-dark">Moderate</span> or <span class="badge bg-danger">Severe</span>
                        on the survey, and the grade shows on the survey view, the survey PDF and the estimate.
                    </div>
                    <div class="small text-muted mt-1">
                        Off: the Severity column is not shown on the survey's damage rows or Pull From Rules, nor on the
                        survey view, PDF or estimate, and new damages are saved without a grade. Damages already graded
                        keep their grade (shown again if this is switched back on). The assessment rules keep their
                        default severity either way.
                    </div>
                </div>
            </div>
        </div>
        @if($canEdit)
        <div class="card-footer bg-transparent d-flex justify-content-end">
            <button type="submit" class="btn btn-primary btn-sm"><i class="bi bi-check2 me-1"></i>Save</button>
        </div>
        @endif
    </div>
</form>

@endsection
