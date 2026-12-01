@extends('layouts.app')

{{-- A version of an estimate exactly as it was sent (App\Models\EstimateVersion). --}}

@section('title', $estimate->estimate_no . ' version ' . $version->version_no)

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('estimates.index') }}">Repair Estimates</a></li>
    <li class="breadcrumb-item"><a href="{{ route('estimates.show', $estimate) }}">{{ $estimate->estimate_no }}</a></li>
    <li class="breadcrumb-item active">Version {{ $version->version_no }}</li>
@endsection

@section('content')
@php [$label, $colour] = $version->outcomeBadge(); @endphp
<div class="page-header d-flex align-items-center justify-content-between mb-3">
    <div>
        <h4><i class="bi bi-clock-history me-2 text-primary"></i>{{ $estimate->estimate_no }}
            <span class="badge bg-secondary ms-1">v{{ $version->version_no }}</span></h4>
        <p class="text-muted mb-0 small">
            <span class="badge bg-{{ $colour }}">{{ $label }}</span>
            &nbsp;·&nbsp; As sent on {{ $version->sent_at?->format('d M Y H:i') }}{{ $version->sentBy ? ' by ' . $version->sentBy->name : '' }}
        </p>
    </div>
    <div class="d-flex gap-2">
        <a href="{{ route('estimates.version-pdf', [$estimate, $version->version_no]) }}" class="btn btn-outline-secondary btn-sm" target="_blank"><i class="bi bi-file-pdf me-1"></i>PDF</a>
        <a href="{{ route('estimates.show', $estimate) }}" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-left me-1"></i>Back</a>
    </div>
</div>

<div class="card content-card mb-3">
    <div class="card-body small">
        <div class="row g-3">
            @foreach([
                'Container' => $sent['container_no'] . ' (' . ($sent['equipment_type'] ?? $sent['size'] . ' ' . $sent['type_code']) . ')',
                'Customer' => $sent['customer'],
                'Survey' => $sent['survey_no'] ?? '-',
                'Estimate date' => \Illuminate\Support\Carbon::parse($sent['estimate_date'])->format('d M Y'),
                'Valid until' => \Illuminate\Support\Carbon::parse($sent['valid_until'])->format('d M Y'),
                'Currency' => $sent['currency'] . ($sent['currency'] === 'USD' ? '' : ' (1 USD = ' . (float) $sent['exchange_rate'] . ')'),
                'Sent to' => $version->sent_to ?? 'Link shared without an e-mail',
            ] as $name => $value)
            <div class="col-6 col-md-3"><div class="text-muted">{{ $name }}</div><div class="fw-semibold text-break">{{ $value }}</div></div>
            @endforeach
            @if($version->reason)
            <div class="col-12"><div class="text-muted">Why this version</div><div>{{ $version->reason }}</div></div>
            @endif
        </div>
    </div>
</div>

<div class="card content-card mb-3">
    <div class="card-header"><i class="bi bi-list-ul me-2 text-primary"></i>Lines</div>
    <div class="card-body p-0">
        @include('estimates._lines', ['totals' => $sent, 'currency' => $sent['currency'], 'taxable' => $sent['tax_applicable']])
    </div>
</div>

@if($actions->isNotEmpty())
<div class="card content-card mb-3">
    <div class="card-header"><i class="bi bi-list-check me-2 text-primary"></i>Decisions</div>
    <ul class="list-group list-group-flush small">
        @foreach($actions as $action)
        <li class="list-group-item">
            <span class="fw-semibold">{{ ucfirst(str_replace(['line_amended', '_'], ['line sent back', ' '], $action->action)) }}</span>
            @if($action->line_snapshot) - {{ $action->line_snapshot['component'] ?? '' }} @endif
            <div class="text-muted">
                {{ $action->approver_name ?? $action->actionedBy?->name ?? '-' }} · {{ $action->created_at->format('d M Y H:i') }}
                @if($action->notes)<br>{{ $action->notes }}@endif
            </div>
        </li>
        @endforeach
    </ul>
</div>
@endif

@if($sent['scope_of_work'] || $sent['terms'])
<div class="card content-card mb-3">
    <div class="card-header"><i class="bi bi-file-text me-2 text-primary"></i>Scope &amp; Terms</div>
    <div class="card-body small" style="white-space:pre-line">{{ trim($sent['scope_of_work'] . "\n\n" . $sent['terms']) }}</div>
</div>
@endif
@endsection
