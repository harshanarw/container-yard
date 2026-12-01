@extends('layouts.app')

@section('title', 'Job ' . $yardJob->job_no)

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('yard.jobs.index') }}">Yard Jobs</a></li>
    <li class="breadcrumb-item active">{{ $yardJob->job_no }}</li>
@endsection

@section('content')

<div class="d-flex justify-content-between align-items-center page-header mb-3">
    <div>
        <h4 class="mb-0">
            <i class="bi bi-briefcase me-2"></i>
            <span class="font-monospace">{{ $yardJob->job_no }}</span>
            <span class="badge {{ \App\Models\YardJob::statusBadgeClass($yardJob->status) }} ms-2" style="font-size:.75rem;vertical-align:middle;">
                {{ \App\Models\YardJob::statusLabel($yardJob->status) }}
            </span>
        </h4>
        <p class="text-muted mb-0 small">
            {{ $yardJob->jobType?->job_type_name }}
            &nbsp;·&nbsp; Created by {{ $yardJob->createdBy?->name }}
            &nbsp;·&nbsp; {{ $yardJob->created_at->format('d M Y H:i') }}
        </p>
        @if($yardJob->parentJob)
        <p class="mb-0 small mt-1" id="partOfJob">
            <span class="badge bg-secondary-subtle text-secondary border me-1">Sub job</span>
            of <a href="{{ route('yard.jobs.show', $yardJob->parentJob) }}" class="font-monospace fw-semibold">{{ $yardJob->parentJob->job_no }}</a>
            <span class="text-muted">· {{ $yardJob->parentJob->jobType?->job_type_name }}</span>
            <span class="badge {{ \App\Models\YardJob::statusBadgeClass($yardJob->parentJob->status) }} ms-1" style="font-size:.65rem;">{{ \App\Models\YardJob::statusLabel($yardJob->parentJob->status) }}</span>
        </p>
        @elseif($jobTree)
        <p class="mb-0 small mt-1"><span class="badge bg-primary-subtle text-primary border">Main job</span>
            <span class="text-muted">· {{ count($jobTree) - 1 }} sub {{ count($jobTree) - 1 === 1 ? 'job' : 'jobs' }}</span></p>
        @endif
    </div>
    <a href="{{ route('yard.jobs.index') }}" class="btn btn-sm btn-outline-secondary">
        <i class="bi bi-arrow-left me-1"></i>Back to Jobs
    </a>
</div>

@if(session('success'))
    <div class="alert alert-success alert-dismissible fade show"><i class="bi bi-check-circle me-1"></i>{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif
@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show"><i class="bi bi-exclamation-triangle me-1"></i>{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert"></button></div>
@endif

<div class="row g-3">

    {{-- ── Job Detail Card ──────────────────────────────────────────────── --}}
    <div class="col-lg-8">
        <div class="card content-card mb-3">
            <div class="card-header py-2">
                <span class="fw-semibold"><i class="bi bi-info-circle me-1 text-primary"></i>Job Details</span>
            </div>
            <div class="card-body">
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="text-muted small">Job Number</div>
                        <div class="fw-bold font-monospace fs-5">{{ $yardJob->job_no }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Job Type</div>
                        <div>
                            <span class="badge bg-primary-subtle text-primary border font-monospace me-1">{{ $yardJob->type_short_code }}</span>
                            <span class="fw-semibold small">{{ $yardJob->jobType?->job_type_name }}</span>
                        </div>
                        @if($yardJob->jobType?->description)
                        <div class="text-muted mt-1" style="font-size:.72rem;">{{ Str::limit($yardJob->jobType->description, 80) }}</div>
                        @endif
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Customer</div>
                        <div class="fw-semibold">{{ $yardJob->customer?->name }}</div>
                        <div class="text-muted" style="font-size:.72rem;">{{ $yardJob->customer?->code }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Started</div>
                        <div class="small">{{ $yardJob->started_at?->format('d M Y H:i') ?? '-' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Completed</div>
                        <div class="small">{{ $yardJob->completed_at?->format('d M Y H:i') ?? '-' }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Duration</div>
                        <div class="small">
                            @if($yardJob->started_at)
                                {{ $yardJob->started_at->diffForHumans($yardJob->completed_at ?? now(), true) }}
                            @else
                                -
                            @endif
                        </div>
                    </div>
                    @if($yardJob->return_reason)
                    <div class="col-12">
                        <div class="text-muted small">Return Reason</div>
                        <div class="small">
                            <span class="badge border fw-normal"
                                  style="font-size:.75rem;background:#fefce8;color:#854d0e;border-color:#fde047!important;">
                                <i class="bi bi-arrow-return-left me-1"></i>{{ $yardJob->returnReasonLabel() }}
                            </span>
                        </div>
                    </div>
                    @endif
                    @if($yardJob->remarks)
                    <div class="col-12">
                        <div class="text-muted small">Remarks</div>
                        <div class="small">{{ $yardJob->remarks }}</div>
                    </div>
                    @endif
                    @if($yardJob->closedBy)
                    <div class="col-12">
                        <div class="text-muted small">Closed By</div>
                        <div class="small">{{ $yardJob->closedBy->name }}</div>
                    </div>
                    @endif
                    @if($yardJob->closed_reason)
                    <div class="col-12">
                        <div class="text-muted small">How it closed</div>
                        <div class="small">{{ $yardJob->closed_reason }}</div>
                    </div>
                    @endif
                    @if($yardJob->status === \App\Models\YardJob::STATUS_AWAITING)
                    <div class="col-12">
                        <div class="alert alert-info py-1 px-2 small mb-0">
                            <i class="bi bi-hourglass-split me-1"></i>
                            The container has left. This job completes when its open sub jobs are closed.
                        </div>
                    </div>
                    @endif
                </div>
            </div>
        </div>

        {{-- ── Job tree: the main job and its sub jobs ─────────────────────── --}}
        @if($jobTree)
        <div class="card content-card mb-3" id="jobTree">
            <div class="card-header d-flex justify-content-between align-items-center py-2">
                <span class="fw-semibold"><i class="bi bi-diagram-3 me-1 text-primary"></i>Main Job &amp; Sub Jobs</span>
                @php
                    $openBelow = collect($jobTree)->filter(fn ($r) => $r['depth'] > 0 && $r['job']->isActive())->count();
                @endphp
                <span class="badge {{ $openBelow ? 'bg-warning text-dark' : 'bg-success-subtle text-success border' }}">
                    {{ $openBelow ? $openBelow . ' open' : 'All sub jobs closed' }}
                </span>
            </div>
            <div class="table-responsive">
                <table class="table table-sm table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Job</th>
                            <th>Purpose</th>
                            <th>Party</th>
                            <th>Opened</th>
                            <th class="pe-3">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($jobTree as $row)
                    @php
                        $j = $row['job'];
                    @endphp
                    <tr class="{{ $j->id === $yardJob->id ? 'table-primary' : '' }}">
                        <td class="ps-3 text-nowrap" style="padding-left: {{ 0.75 + $row['depth'] * 1.25 }}rem !important;">
                            @if($row['depth'] > 0)<span class="text-muted me-1">&#8627;</span>@endif
                            @if($j->id === $yardJob->id)
                                <span class="font-monospace fw-semibold small">{{ $j->job_no }}</span>
                                <span class="text-muted" style="font-size:.68rem;">(this job)</span>
                            @else
                                <a href="{{ route('yard.jobs.show', $j) }}" class="font-monospace fw-semibold small">{{ $j->job_no }}</a>
                            @endif
                            <div class="text-muted" style="font-size:.68rem;">{{ $row['depth'] === 0 ? 'Main job' : 'Sub job' }}</div>
                        </td>
                        <td class="small">
                            {{ $j->jobType?->job_type_name ?? $j->job_type_code }}
                            @if($row['depth'] > 0)
                            <span class="badge bg-light text-secondary border ms-1" style="font-size:.62rem;">{{ $j->billing_direction === 'ap' ? 'Yard pays' : 'Yard bills' }}</span>
                            @endif
                        </td>
                        <td class="small">
                            {{ $j->customer?->name ?? '—' }}
                            @if($j->heldBy && $j->held_by_customer_id !== $j->customer_id)
                            <div class="text-muted" style="font-size:.68rem;">held by {{ $j->heldBy->name }}</div>
                            @endif
                        </td>
                        <td class="small text-muted text-nowrap">{{ ($j->started_at ?? $j->created_at)?->format('d M Y') }}</td>
                        <td class="pe-3">
                            <span class="badge {{ \App\Models\YardJob::statusBadgeClass($j->status) }}" style="font-size:.68rem;">{{ \App\Models\YardJob::statusLabel($j->status) }}</span>
                            @if(! $j->isActive() && $j->completed_at)
                            <div class="text-muted" style="font-size:.68rem;">{{ $j->completed_at->format('d M Y') }}</div>
                            @endif
                        </td>
                    </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        @endif

        {{-- ── Linked Movements ─────────────────────────────────────────── --}}
        <div class="card content-card">
            <div class="card-header d-flex justify-content-between align-items-center py-2">
                <span class="fw-semibold"><i class="bi bi-arrow-left-right me-1 text-primary"></i>Gate Movements</span>
                <span class="badge bg-secondary-subtle text-secondary border">{{ $yardJob->movements->count() }}</span>
            </div>
            <div class="table-responsive">
                <table class="table table-hover align-middle mb-0">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3">Container</th>
                            <th>Movement</th>
                            <th>Equipment</th>
                            <th>Condition</th>
                            <th>Cargo</th>
                            <th>Date / Time</th>
                            <th class="pe-3">Officer</th>
                        </tr>
                    </thead>
                    <tbody>
                    @php
                        // In time order: an arrival by its gate-in, a departure by its gate-out.
                        $movementsInOrder = $yardJob->movements->sortBy(fn ($m) => [
                            ($m->movement_type === 'out' ? $m->gate_out_time : $m->gate_in_time)?->timestamp ?? PHP_INT_MAX,
                            $m->id,
                        ]);
                    @endphp
                    @forelse($movementsInOrder as $mv)
                    <tr>
                        <td class="ps-3">
                            <span class="font-monospace fw-semibold small">{{ $mv->container_no }}</span>
                            @if($mv->container?->location_zone)
                            <div class="text-muted" style="font-size:.7rem;">
                                {{ $mv->container->location_zone }}-{{ $mv->container->location_row }}{{ $mv->container->location_bay }}-T{{ $mv->container->location_tier }}
                            </div>
                            @endif
                        </td>
                        <td>
                            @if($mv->movement_type === 'out')
                            <span class="badge bg-warning-subtle text-warning-emphasis border" style="font-size:.68rem;"><i class="bi bi-box-arrow-right me-1"></i>Gate Out</span>
                            @else
                            <span class="badge bg-primary-subtle text-primary border" style="font-size:.68rem;"><i class="bi bi-box-arrow-in-left me-1"></i>Gate In</span>
                            @endif
                            @if($mv->eir_no)
                            <div class="text-muted font-monospace" style="font-size:.7rem;">{{ $mv->eir_no }}</div>
                            @endif
                        </td>
                        <td>
                            <span class="badge bg-secondary-subtle text-secondary border" style="font-size:.68rem;">
                                {{ $mv->size }}' {{ $mv->container_type }}
                            </span>
                        </td>
                        <td>
                            <span class="badge {{ match($mv->condition) { 'sound' => 'bg-success-subtle text-success', 'damaged' => 'bg-danger-subtle text-danger', default => 'bg-warning-subtle text-warning' } }} border" style="font-size:.68rem;">
                                {{ ucfirst(str_replace('_', ' ', $mv->condition)) }}
                            </span>
                        </td>
                        <td>
                            <span class="badge {{ $mv->cargo_status === 'laden' ? 'bg-info-subtle text-info' : 'bg-light text-secondary' }} border" style="font-size:.68rem;">
                                {{ ucfirst($mv->cargo_status) }}
                            </span>
                        </td>
                        <td class="small text-muted">{{ ($mv->movement_type === 'out' ? $mv->gate_out_time : $mv->gate_in_time)?->format('d M Y H:i') ?? '—' }}</td>
                        <td class="small text-muted pe-3">{{ $mv->createdBy?->name }}</td>
                    </tr>
                    @empty
                    <tr><td colspan="7" class="text-center text-muted py-4 ps-3">No movements linked to this job.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>

    {{-- ── Status & Actions sidebar ─────────────────────────────────────── --}}
    <div class="col-lg-4">

        {{-- Workflow flags --}}
        <div class="card content-card mb-3">
            <div class="card-header py-2">
                <span class="fw-semibold"><i class="bi bi-toggles me-1 text-primary"></i>Applicable Workflows</span>
            </div>
            <div class="card-body py-2">
                @php $wf = $yardJob->jobType?->activeFlags() ?? [] @endphp
                @if(count($wf))
                <div class="d-flex flex-wrap gap-1">
                    @foreach($wf as $label)
                    <span class="badge bg-primary-subtle text-primary border" style="font-size:.68rem;">{{ $label }}</span>
                    @endforeach
                    @if($yardJob->jobType?->approval_required)
                    <span class="badge bg-warning-subtle text-warning border" style="font-size:.68rem;"><i class="bi bi-shield-check me-1"></i>Approval</span>
                    @endif
                    @if($yardJob->jobType?->damage_capture_required)
                    <span class="badge bg-danger-subtle text-danger border" style="font-size:.68rem;"><i class="bi bi-exclamation-triangle me-1"></i>Damage Cap.</span>
                    @endif
                </div>
                @else
                <span class="text-muted small">No workflow flags set.</span>
                @endif
            </div>
        </div>

        {{-- Update status --}}
        @can('yard.jobs.edit')
        <div class="card content-card">
            <div class="card-header py-2">
                <span class="fw-semibold"><i class="bi bi-pencil me-1 text-primary"></i>Update Job</span>
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('yard.jobs.update', $yardJob) }}">
                    @csrf @method('PATCH')
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Status</label>
                        <select name="status" class="form-select form-select-sm">
                            @if($yardJob->status === \App\Models\YardJob::STATUS_AWAITING)
                            {{-- Set by the system at the final gate-out; not a choice. --}}
                            <option value="awaiting_sub_jobs" selected disabled>Awaiting Sub Jobs</option>
                            @endif
                            @foreach(['open' => 'Open', 'in_progress' => 'In Progress', 'completed' => 'Completed', 'cancelled' => 'Cancelled'] as $val => $label)
                            <option value="{{ $val }}" {{ $yardJob->status === $val ? 'selected' : '' }}>{{ $label }}</option>
                            @endforeach
                        </select>
                        @error('status')
                            <div class="alert alert-danger py-1 px-2 small mt-2 mb-0">{{ $message }}</div>
                        @enderror
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Remarks</label>
                        <textarea name="remarks" class="form-control form-control-sm" rows="3" placeholder="Optional notes…">{{ old('remarks', $yardJob->remarks) }}</textarea>
                    </div>
                    <div class="d-grid">
                        <button type="submit" class="btn btn-primary btn-sm">
                            <i class="bi bi-check-lg me-1"></i>Save Changes
                        </button>
                    </div>
                </form>
            </div>
        </div>
        @endcan

        {{-- ── Job Revenue (P&L) ─────────────────────────────────────────── --}}
        <div class="card content-card mt-3">
            <div class="card-header py-2 d-flex justify-content-between align-items-center">
                <span class="fw-semibold"><i class="bi bi-graph-up-arrow me-1 text-primary"></i>Job P&amp;L</span>
                <span class="text-muted" style="font-size:.7rem;">realized from posted ledger</span>
            </div>
            <div class="card-body py-2 px-3">

                {{-- The sub-jobs beneath this one, where there are any.

                     A lease-in is a cost and each re-let under it is revenue,
                     which is the whole reason they are separate jobs. Showing
                     the lease's own figures alone displays the cost with none
                     of the income it was incurred to earn — a pure loss on
                     screen, and the opposite of what the structure is for. --}}
                @if($rollUp ?? null)
                @php $c = $rollUp['combined']; @endphp
                <div class="mb-3 p-2 rounded" style="background:#f8fafc;border:1px solid #e2e8f0;">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <span class="fw-semibold" style="font-size:.72rem;">
                            <i class="bi bi-diagram-3 me-1 text-primary"></i>With sub-jobs
                        </span>
                        <span class="badge bg-secondary-subtle text-secondary border" style="font-size:.66rem;">
                            {{ $c['sub_job_count'] }} sub-job{{ $c['sub_job_count'] === 1 ? '' : 's' }}
                        </span>
                    </div>
                    <div class="d-flex justify-content-between py-1">
                        <span class="small text-muted">Combined revenue</span>
                        <span class="small font-monospace text-success">{{ number_format($c['realized_revenue'], 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between py-1">
                        <span class="small text-muted">Combined cost</span>
                        <span class="small font-monospace text-danger">({{ number_format($c['realized_cost'], 2) }})</span>
                    </div>
                    <div class="d-flex justify-content-between py-1 border-top">
                        @php $cm = $c['realized_margin']; @endphp
                        <span class="small fw-semibold">Combined margin</span>
                        <span class="small font-monospace fw-semibold {{ $cm < 0 ? 'text-danger' : 'text-success' }}">
                            {{ number_format($cm, 2) }}
                        </span>
                    </div>
                    <div class="text-muted mt-1" style="font-size:.66rem;">
                        This job netted against everything beneath it — for a lease, the fee paid to
                        the line against what each letting earned.
                    </div>
                </div>
                @endif

                @if(!$pnlData['has_data'])
                <div class="text-center text-muted py-3 small">
                    <i class="bi bi-inbox me-1"></i>No revenue data yet for this job.
                </div>
                @else

                {{-- Realized margin — Revenue − Cost from the posted ledger --}}
                <div class="mb-2">
                    <div class="text-muted fw-semibold mb-1" style="font-size:.68rem;letter-spacing:.04em;text-transform:uppercase;">Realized (posted to GL)</div>
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small"><i class="bi bi-arrow-down-left-circle me-1 text-success"></i>Revenue</div>
                        <span class="small font-monospace text-success">{{ number_format($pnlData['realized_revenue'], 2) }}</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small"><i class="bi bi-arrow-up-right-circle me-1 text-danger"></i>Cost</div>
                        <span class="small font-monospace text-danger">({{ number_format($pnlData['realized_cost'], 2) }})</span>
                    </div>
                    <div class="d-flex justify-content-between align-items-center py-1 border-top mt-1 pt-2">
                        <div class="fw-semibold small">Margin</div>
                        @php $m = $pnlData['realized_margin']; @endphp
                        <span class="fw-bold font-monospace {{ $m < 0 ? 'text-danger' : 'text-success' }}">{{ number_format($m, 2) }}</span>
                    </div>
                    @if($pnlData['pending_revenue'] > 0 || $pnlData['pending_cost'] > 0)
                    <div class="text-muted mt-1" style="font-size:.7rem;">
                        <i class="bi bi-hourglass-split me-1"></i>Pending (draft):
                        +{{ number_format($pnlData['pending_revenue'], 2) }} rev · −{{ number_format($pnlData['pending_cost'], 2) }} cost
                    </div>
                    @endif
                </div>

                <hr class="my-2">

                {{-- Accrued storage + hire cost / revenue from the hire terms (WIP, not yet invoiced) --}}
                <div class="mb-2">
                    <div class="text-muted fw-semibold mb-1" style="font-size:.68rem;letter-spacing:.04em;text-transform:uppercase;">Accrued</div>
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small">
                            <i class="bi bi-box-seam me-1 text-secondary"></i>Storage
                            @if($pnlData['storage_chargeable_days'] > 0)
                            <span class="text-muted ms-1" style="font-size:.7rem;">({{ $pnlData['storage_chargeable_days'] }} chargeable day{{ $pnlData['storage_chargeable_days'] == 1 ? '' : 's' }})</span>
                            @endif
                        </div>
                        <span class="fw-semibold small font-monospace">{{ number_format($pnlData['storage_accrued'], 2) }}</span>
                    </div>
                    @foreach([['lessor_accrual', 'Lessor hire cost', 'text-danger', true], ['hire_accrual', 'Rental revenue', 'text-success', false]] as [$key, $label, $tone, $isCost])
                    @if($a = ($pnlData[$key] ?? null))
                    <div class="py-1" id="{{ $key }}">
                        <div class="d-flex justify-content-between align-items-center">
                            <div class="small">
                                <i class="bi bi-arrow-left-right me-1 {{ $tone }}"></i>{{ $label }}
                                @if($a['describe'])
                                <span class="text-muted ms-1" style="font-size:.7rem;">({{ $a['describe'] }})</span>
                                @endif
                            </div>
                            <span class="fw-semibold small font-monospace {{ $tone }}">
                                {{ $isCost ? '(' : '' }}{{ $a['base'] }} {{ number_format($a['accrued_base'], 2) }}{{ $isCost ? ')' : '' }}
                            </span>
                        </div>
                        @if($a['currency'] !== $a['base'] && $a['accrued'] > 0)
                        <div class="text-end text-muted font-monospace" style="font-size:.7rem;">
                            {{ $a['currency'] }} {{ number_format($a['accrued'], 2) }}@if($a['rate_found']) @ {{ number_format($a['rate'], 2) }}@endif
                        </div>
                        @endif
                        @if($a['billed'] > 0)
                        <div class="text-end text-muted" style="font-size:.7rem;">{{ $a['currency'] }} {{ number_format($a['total'], 2) }} to date, {{ number_format($a['billed'], 2) }} already invoiced</div>
                        @endif
                        @foreach($a['warnings'] as $w)
                        <div class="text-warning-emphasis" style="font-size:.7rem;"><i class="bi bi-exclamation-triangle me-1"></i>{{ $w }}</div>
                        @endforeach
                    </div>
                    @endif
                    @endforeach
                    @if($pnlData['repair_unbilled'] > 0)
                    <div class="d-flex justify-content-between align-items-center py-1" id="repair_unbilled">
                        <div class="small"><i class="bi bi-wrench me-1 text-success"></i>Approved repairs, not invoiced</div>
                        <span class="fw-semibold small font-monospace text-success">{{ number_format($pnlData['repair_unbilled'], 2) }}</span>
                    </div>
                    @endif
                    @if($pnlData['repair_yard_cost'] > 0)
                    <div class="d-flex justify-content-between align-items-center py-1" id="repair_yard_cost">
                        <div class="small"><i class="bi bi-wrench me-1 text-secondary"></i>Repairs at the yard's own cost
                            <span class="text-muted ms-1" style="font-size:.7rem;">(at the estimate's price; not in the margin)</span>
                        </div>
                        <span class="fw-semibold small font-monospace">{{ number_format($pnlData['repair_yard_cost'], 2) }}</span>
                    </div>
                    @endif
                    @foreach($pnlData['repair_warnings'] as $w)
                    <div class="text-warning-emphasis" style="font-size:.7rem;"><i class="bi bi-exclamation-triangle me-1"></i>{{ $w }}</div>
                    @endforeach
                </div>

                <hr class="my-2">

                {{-- Invoiced breakdown --}}
                <div class="mb-1">
                    <div class="text-muted fw-semibold mb-1" style="font-size:.68rem;letter-spacing:.04em;text-transform:uppercase;">Invoiced</div>

                    @if($pnlData['storage_invoiced'] > 0)
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small"><i class="bi bi-box-seam me-1 text-secondary"></i>Storage</div>
                        <span class="small font-monospace">{{ number_format($pnlData['storage_invoiced'], 2) }}</span>
                    </div>
                    @endif

                    @if($pnlData['handling_invoiced'] > 0)
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small"><i class="bi bi-arrows-move me-1 text-secondary"></i>Handling</div>
                        <span class="small font-monospace">{{ number_format($pnlData['handling_invoiced'], 2) }}</span>
                    </div>
                    @endif

                    @if($pnlData['reefer_invoiced'] > 0)
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small"><i class="bi bi-thermometer-half me-1 text-secondary"></i>Reefer Electricity</div>
                        <span class="small font-monospace">{{ number_format($pnlData['reefer_invoiced'], 2) }}</span>
                    </div>
                    @endif

                    @if($pnlData['repair_invoiced'] > 0)
                    <div class="d-flex justify-content-between align-items-center py-1">
                        <div class="small"><i class="bi bi-wrench me-1 text-secondary"></i>Repair</div>
                        <span class="small font-monospace">{{ number_format($pnlData['repair_invoiced'], 2) }}</span>
                    </div>
                    @endif

                    @if($pnlData['storage_invoiced'] == 0 && $pnlData['handling_invoiced'] == 0 && $pnlData['reefer_invoiced'] == 0 && $pnlData['repair_invoiced'] == 0)
                    <div class="text-muted small py-1"><i class="bi bi-dash me-1"></i>No invoices raised yet.</div>
                    @endif
                </div>

                @if($pnlData['total_invoiced'] > 0)
                <div class="d-flex justify-content-between align-items-center pt-2 mt-1 border-top">
                    <span class="small fw-bold">Total Invoiced</span>
                    <span class="fw-bold font-monospace text-success">{{ number_format($pnlData['total_invoiced'], 2) }}</span>
                </div>
                @endif

                @endif
            </div>
            <div class="card-footer bg-transparent py-1 text-muted" style="font-size:.66rem;">
                Covers {{ $pnlData['container_count'] }} container(s) · excl. taxes
            </div>
        </div>

    </div>
</div>

@endsection
