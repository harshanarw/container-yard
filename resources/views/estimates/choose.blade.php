@extends('layouts.app')

{{-- New Repair Estimate without a survey or container in the link: an
     estimate is always for one box, so it is chosen first. --}}

@section('title', 'New Repair Estimate')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('estimates.index') }}">Repair Estimates</a></li>
    <li class="breadcrumb-item active">New Estimate</li>
@endsection

@section('content')
<div class="page-header mb-3">
    <h4><i class="bi bi-tools me-2 text-primary"></i>New Repair Estimate</h4>
    <p class="text-muted mb-0 small">Choose the survey to price, or a container that has none.</p>
</div>

<div class="row g-3">
    <div class="col-lg-6">
        <form method="GET" action="{{ route('estimates.create') }}" class="card content-card h-100">
            <div class="card-header"><i class="bi bi-clipboard-check me-2 text-primary"></i>From a survey</div>
            <div class="card-body">
                <label class="form-label fw-semibold small" for="chooseSurvey">Survey</label>
                <select name="survey_id" id="chooseSurvey" class="form-select select2" required>
                    <option value="">- Select a survey -</option>
                    @foreach($surveys as $survey)
                    <option value="{{ $survey->id }}">{{ $survey->survey_no }} - {{ $survey->container_no }} - {{ $survey->customer?->name }} ({{ $survey->damages_count }} {{ Str::plural('damage', $survey->damages_count) }}{{ $survey->wash_required ? ', washing' : '' }})</option>
                    @endforeach
                </select>
                <div class="form-text">Surveys that are not closed, for boxes in the yard.</div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-primary btn-sm">Continue</button></div>
        </form>
    </div>
    <div class="col-lg-6">
        <form method="GET" action="{{ route('estimates.create') }}" class="card content-card h-100">
            <div class="card-header"><i class="bi bi-box-seam me-2 text-primary"></i>Without a survey</div>
            <div class="card-body">
                <label class="form-label fw-semibold small" for="chooseContainer">Container</label>
                <select name="container_id" id="chooseContainer" class="form-select select2" required>
                    <option value="">- Select a container -</option>
                    @foreach($containers as $container)
                    <option value="{{ $container->id }}">{{ $container->container_no }} - {{ $container->customer?->name }}</option>
                    @endforeach
                </select>
                <div class="form-text">Containers in the yard. You enter each line yourself.</div>
            </div>
            <div class="card-footer bg-white"><button type="submit" class="btn btn-outline-primary btn-sm">Continue</button></div>
        </form>
    </div>
</div>
@endsection
