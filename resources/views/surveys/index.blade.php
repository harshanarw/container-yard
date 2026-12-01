@extends('layouts.app')

@section('title', 'Container Surveys')

@section('breadcrumb')
    <li class="breadcrumb-item active">Container Surveys</li>
@endsection

@section('content')

<div class="page-header d-flex align-items-center justify-content-between">
    <div>
        <h4><i class="bi bi-card-checklist me-2 text-primary"></i>Container Surveys</h4>
        <p class="text-muted mb-0 small">Process damage surveys and pre-trip inspections</p>
    </div>
    @can('surveys.create')
    <a href="{{ route('surveys.create') }}" class="btn btn-primary btn-sm">
        <i class="bi bi-plus-circle me-1"></i>New Survey
    </a>
    @endcan
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show" role="alert">
        <i class="bi bi-check-circle me-2"></i>{{ session('success') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        <i class="bi bi-exclamation-circle me-2"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif

<!-- Status Tabs -->
@php
    $statuses = ['all' => 'All', 'open' => 'Open', 'in_progress' => 'In Progress',
                 'estimate_sent' => 'Estimate Sent', 'approved' => 'Approved', 'closed' => 'Closed'];
    $tabColors = ['all'=>'secondary','open'=>'warning','in_progress'=>'primary',
                  'estimate_sent'=>'info','approved'=>'success','closed'=>'dark'];
    $currentStatus = request('status', 'all');
@endphp
<ul class="nav nav-tabs mb-0">
    @foreach($statuses as $key => $label)
    <li class="nav-item">
        <a class="nav-link {{ $currentStatus === $key ? 'active' : '' }}"
           href="{{ route('surveys.index', array_merge(request()->except('status','page'), $key === 'all' ? [] : ['status' => $key])) }}">
            {{ $label }}
        </a>
    </li>
    @endforeach
</ul>

<!-- Filters -->
<form method="GET" action="{{ route('surveys.index') }}">
    @if(request('status'))<input type="hidden" name="status" value="{{ request('status') }}">@endif
    <div class="card content-card filter-panel mb-3">
        <div class="card-body py-2">
            <div class="row g-2 align-items-center">
                <div class="col-12 col-md-3">
                    <div class="input-group input-group-sm">
                        <span class="input-group-text"><i class="bi bi-search"></i></span>
                        <input type="text" name="search" class="form-control"
                               placeholder="Survey no., container, customer…"
                               value="{{ request('search') }}">
                    </div>
                </div>
                <div class="col-6 col-md-2">
                    <select name="customer_id" class="form-select form-select-sm s2-code" data-s2-sel="name">
                        <option value="">All Customers</option>
                        @foreach($customers as $customer)
                            <option value="{{ $customer->id }}" data-code="{{ $customer->code }}" data-name="{{ $customer->name }}" {{ request('customer_id') == $customer->id ? 'selected' : '' }}>
                                {{ $customer->code }} - {{ $customer->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <select name="survey_type" class="form-select form-select-sm">
                        <option value="">All Types</option>
                        <option value="damage_survey"           {{ request('survey_type') === 'damage_survey'           ? 'selected' : '' }}>Damage Survey</option>
                        <option value="pre_trip_inspection"     {{ request('survey_type') === 'pre_trip_inspection'     ? 'selected' : '' }}>Pre-trip Inspection</option>
                        <option value="repair_assessment"       {{ request('survey_type') === 'repair_assessment'       ? 'selected' : '' }}>Repair Assessment</option>
                        <option value="condition_survey"        {{ request('survey_type') === 'condition_survey'        ? 'selected' : '' }}>Condition Survey</option>
                        <option value="pre_delivery_inspection" {{ request('survey_type') === 'pre_delivery_inspection' ? 'selected' : '' }}>Pre-delivery Inspection</option>
                    </select>
                </div>
                <div class="col-6 col-md-1">
                    <select name="priority" class="form-select form-select-sm">
                        <option value="">All Priority</option>
                        <option value="normal"   {{ request('priority') === 'normal'   ? 'selected' : '' }}>Normal</option>
                        <option value="urgent"   {{ request('priority') === 'urgent'   ? 'selected' : '' }}>Urgent</option>
                        <option value="critical" {{ request('priority') === 'critical' ? 'selected' : '' }}>Critical</option>
                    </select>
                </div>
                <div class="col-6 col-md-2">
                    <div class="input-group input-group-sm">
                        <input type="date" name="date_from" class="form-control form-control-sm"
                               value="{{ request('date_from') }}" title="From date">
                        <span class="input-group-text px-1 text-muted" style="font-size:.75rem;">–</span>
                        <input type="date" name="date_to" class="form-control form-control-sm"
                               value="{{ request('date_to') }}" title="To date">
                    </div>
                </div>
                <div class="col-auto ms-auto d-flex gap-2">
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-funnel me-1"></i>Filter
                    </button>
                    <a href="{{ route('surveys.index') }}" class="btn btn-sm btn-outline-secondary">
                        <i class="bi bi-x-circle me-1"></i>Clear
                    </a>
                </div>
            </div>
        </div>
    </div>
</form>

<!-- Survey Table -->
<div class="card content-card">
    <div class="card-body p-0">
        <div class="table-responsive">
            <table class="table table-hover align-middle mb-0">
                <thead class="table-light">
                    <tr>
                        <th class="ps-3">Survey No.</th>
                        <th>Container No.</th>
                        <th>Job</th>
                        <th>Size/Type</th>
                        <th>Customer</th>
                        <th>Survey Type</th>
                        <th>Inspector</th>
                        <th>Date</th>
                        <th>Estimate</th>
                        <th>Status</th>
                        <th class="text-end pe-3">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($surveys as $survey)
                    @php
                        $statusColors = [
                            'open'          => 'warning text-dark',
                            'in_progress'   => 'primary',
                            'estimate_sent' => 'info',
                            'approved'      => 'success',
                            'closed'        => 'dark',
                        ];
                        $estimateColors = [
                            'draft' => 'secondary', 'sent' => 'info', 'under_review' => 'primary',
                            'approved' => 'success', 'partially_approved' => 'warning', 'returned' => 'dark',
                            'rejected' => 'danger', 'cancelled' => 'secondary', 'completed' => 'dark',
                        ];
                        $typeLabels = [
                            'damage_survey'          => 'Damage Survey',
                            'pre_trip_inspection'    => 'Pre-trip Inspection',
                            'repair_assessment'      => 'Repair Assessment',
                            'condition_survey'       => 'Condition Survey',
                            'pre_delivery_inspection'=> 'Pre-delivery Inspection',
                        ];
                        $statusLabel = ucwords(str_replace('_', ' ', $survey->status));
                        $color = $statusColors[$survey->status] ?? 'secondary';
                        // Opened by the button: the latest that was not cancelled.
                        $estimate = $survey->estimates->where('status', '!=', 'cancelled')->last() ?? $survey->estimates->last();
                    @endphp
                    <tr>
                        <td class="ps-3 fw-semibold small">{{ $survey->survey_no }}</td>
                        <td class="font-monospace fw-semibold small">{{ $survey->container_no }}</td>
                        <td>@include('partials.job-badge', ['job' => $survey->yardJob, 'mode' => 'cell'])</td>
                        <td>
                            <span class="badge {{ in_array($survey->type_code, ['RF','RH']) ? 'badge-reefer' : 'bg-secondary-subtle text-secondary' }}">
                                {{ $survey->size }} {{ $survey->type_code }}
                            </span>
                        </td>
                        <td class="small">{{ $survey->customer?->name ?? '-' }}</td>
                        <td>
                            <span class="badge bg-light border text-dark">
                                {{ $typeLabels[$survey->survey_type] ?? $survey->survey_type }}
                            </span>
                        </td>
                        <td class="small">{{ $survey->inspector?->name ?? '-' }}</td>
                        <td class="small text-muted">
                            {{ $survey->inspection_date ? \Carbon\Carbon::parse($survey->inspection_date)->format('d M Y') : '-' }}
                        </td>
                        <td class="small">
                            @forelse($survey->estimates as $est)
                                <div class="text-nowrap {{ $loop->first ? '' : 'mt-1' }}">
                                    <a href="{{ route('estimates.show', $est) }}"
                                       class="badge bg-primary-subtle text-primary text-decoration-none">{{ $est->estimate_no }}</a>
                                    <span class="badge border bg-{{ $estimateColors[$est->status] ?? 'secondary' }}-subtle text-{{ $estimateColors[$est->status] ?? 'secondary' }}-emphasis">{{ ucwords(str_replace('_', ' ', $est->status)) }}</span>
                                </div>
                            @empty
                                <span class="text-muted">-</span>
                            @endforelse
                        </td>
                        <td>
                            <span class="badge rounded-pill bg-{{ $color }}">{{ $statusLabel }}</span>
                        </td>
                        <td class="text-end pe-3">
                            <div class="d-flex flex-wrap justify-content-end gap-1">
                                <a href="{{ route('surveys.show', $survey) }}"
                                   class="btn btn-outline-info btn-sm" title="View">
                                    <i class="bi bi-eye"></i>
                                </a>
                                @if($estimate)
                                <a href="{{ route('estimates.show', $estimate) }}"
                                   class="btn btn-outline-warning btn-sm" title="View Estimate ({{ $estimate->estimate_no }})">
                                    <i class="bi bi-receipt"></i>
                                </a>
                                @else
                                <a href="{{ route('estimates.create', ['survey_id' => $survey->id]) }}"
                                   class="btn btn-outline-warning btn-sm" title="Create Estimate">
                                    <i class="bi bi-tools"></i>
                                </a>
                                @endif
                                @can('surveys.edit')
                                <a href="{{ route('surveys.edit', $survey) }}"
                                   class="btn btn-outline-primary btn-sm" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                @endcan
                                @can('surveys.delete')
                                @if(! $estimate)
                                <button type="button" class="btn btn-outline-danger btn-sm" title="Delete"
                                        data-bs-toggle="modal" data-bs-target="#modalDelete"
                                        data-url="{{ route('surveys.destroy', $survey) }}"
                                        data-no="{{ $survey->survey_no }}">
                                    <i class="bi bi-trash"></i>
                                </button>
                                @endif
                                @endcan
                            </div>
                        </td>
                    </tr>
                    @empty
                    <tr>
                        <td colspan="11" class="text-center py-4 text-muted">
                            <i class="bi bi-inbox fs-4 d-block mb-1"></i>
                            No surveys found.
                            <a href="{{ route('surveys.create') }}">Create the first one</a>.
                        </td>
                    </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
    <div class="card-footer bg-white d-flex justify-content-between align-items-center py-2">
        <span class="text-muted small">
            Showing {{ $surveys->firstItem() ?? 0 }}–{{ $surveys->lastItem() ?? 0 }}
            of {{ $surveys->total() }} surveys
        </span>
        {{ $surveys->withQueryString()->links() }}
    </div>
</div>

<!-- Delete Confirmation Modal -->
<div class="modal fade" id="modalDelete" tabindex="-1">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h6 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-1"></i>Delete Survey</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-1">
                <p class="small mb-0">Delete survey <strong id="deleteSrvNo"></strong>? This cannot be undone.</p>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <form id="formDelete" method="POST">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                </form>
            </div>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<script>
document.getElementById('modalDelete').addEventListener('show.bs.modal', function (e) {
    const btn = e.relatedTarget;
    document.getElementById('deleteSrvNo').textContent = btn.dataset.no;
    document.getElementById('formDelete').action = btn.dataset.url;
});
</script>
@endpush
