@extends('layouts.app')

@section('title', 'Estimate - ' . $estimate->estimate_no)

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('estimates.index') }}">Repair Estimates</a></li>
    <li class="breadcrumb-item active">{{ $estimate->estimate_no }}</li>
@endsection

@section('content')

@php
    $statusColors = [
        'draft'              => 'secondary',
        'sent'               => 'info',
        'approved'           => 'success',
        'rejected'           => 'danger',
        'completed'          => 'dark',
        'partially_approved' => 'warning',
        'under_review'       => 'primary',
        'returned'           => 'dark',
        'cancelled'          => 'secondary',
    ];
    $priorityLabels = [
        'normal'   => 'Normal (7–14 days)',
        'urgent'   => 'Urgent (3–5 days)',
        'critical' => 'Critical (Next day)',
    ];
    $actionLabels = [
        'submitted'          => ['label' => 'Submitted to owner',    'icon' => 'bi-send',           'color' => 'info'],
        'line_approved'      => ['label' => 'Line approved',         'icon' => 'bi-check',          'color' => 'success'],
        'line_rejected'      => ['label' => 'Line rejected',         'icon' => 'bi-x',              'color' => 'danger'],
        'line_amended'       => ['label' => 'Line sent back',          'icon' => 'bi-pencil',         'color' => 'warning'],
        'partially_approved' => ['label' => 'Partially approved',    'icon' => 'bi-check-all',      'color' => 'warning'],
        'fully_approved'     => ['label' => 'Fully approved',        'icon' => 'bi-check-circle',   'color' => 'success'],
        'returned'           => ['label' => 'Returned for amendment','icon' => 'bi-arrow-return-left','color' => 'dark'],
    ];
    $canSend = $can['send'];
    // One party: its decision is the estimate's. More: each is recorded on its own.
    $single = count($parties) === 1;
    $isResend = $estimate->status !== 'draft';
@endphp

<div class="page-header d-flex align-items-center justify-content-between">
    <div>
        <h4><i class="bi bi-tools me-2 text-primary"></i>{{ $estimate->estimate_no }}
            @if(($estimate->version_no ?? 1) > 1)
                <span class="badge bg-secondary ms-1 small">v{{ $estimate->version_no }}</span>
            @endif
        </h4>
        <p class="text-muted mb-0 small">
            <span class="badge bg-{{ $statusColors[$estimate->status] ?? 'secondary' }}">{{ ucfirst(str_replace('_',' ',$estimate->status)) }}</span>
            &nbsp;·&nbsp; {{ $estimate->customer->name ?? '-' }}
            &nbsp;·&nbsp; {{ $estimate->container_no }}
            &nbsp;·&nbsp; @include('partials.job-badge', ['job' => $estimate->yardJob, 'mode' => 'inline'])
        </p>
    </div>
    <div class="d-flex gap-2 flex-wrap">
        <a href="{{ route('estimates.pdf', $estimate) }}" class="btn btn-outline-secondary btn-sm" target="_blank">
            <i class="bi bi-file-pdf me-1"></i>PDF
        </a>
        @can('estimates.edit')
        @if($can['edit'])
        <a href="{{ route('estimates.edit', $estimate) }}" class="btn btn-primary btn-sm">
            <i class="bi bi-pencil me-1"></i>Edit
        </a>
        @endif
        @endcan
        @can('estimates.edit')
        @if($can['revise'])
        <button type="button" class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#reviseModal">
            <i class="bi bi-arrow-repeat me-1"></i>Revise
        </button>
        @endif
        @endcan
        @if($hasUnassignedLines)
        <a href="{{ route('work-orders.create', ['estimate_id' => $estimate->id]) }}" class="btn btn-success btn-sm">
            <i class="bi bi-hammer me-1"></i>Create Work Order
        </a>
        @endif
        @can('estimates.approve')
        @if($single && in_array($estimate->status, \App\Models\Estimate::WITH_CUSTOMER_STATUSES, true))
        <form method="POST" action="{{ route('estimates.approve', $estimate) }}" class="d-inline">
            @csrf @method('PATCH')
            <button type="submit" class="btn btn-success btn-sm"
                    data-confirm="Record the customer's approval? Every line still waiting is approved. Lines already rejected or sent back stay out."
                    data-confirm-title="Approve Estimate"
                    data-confirm-class="btn-success"
                    data-confirm-label="Approve">
                <i class="bi bi-check-circle me-1"></i>Mark Approved
            </button>
        </form>
        <button type="button" class="btn btn-danger btn-sm"
                data-bs-toggle="modal" data-bs-target="#rejectModal">
            <i class="bi bi-x-circle me-1"></i>Mark Rejected
        </button>
        @endif
        @endcan
        <a href="{{ route('estimates.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back
        </a>
    </div>
</div>

@if($estimate->status === 'rejected' && $estimate->rejected_reason)
<div class="alert alert-danger py-2 small">
    <i class="bi bi-x-circle me-1"></i><strong>Rejection Reason:</strong> {{ $estimate->rejected_reason }}
</div>
@endif

@if($estimate->status === 'cancelled')
<div class="alert alert-secondary py-2 small">
    <i class="bi bi-slash-circle me-1"></i><strong>Cancelled:</strong> {{ $estimate->cancel_reason ?? '-' }}
</div>
@endif
@if($estimate->status === 'draft' && $estimate->version_no > 1)
<div class="alert alert-info py-2 small">
    <i class="bi bi-arrow-repeat me-1"></i>Version {{ $estimate->version_no }} is being prepared, and the customer cannot see it yet.
    <strong>Why:</strong> {{ $estimate->revision_reason }}
</div>
@endif
@if($problems)
<div class="alert alert-warning py-2 small">
    <div class="fw-semibold"><i class="bi bi-exclamation-triangle me-1"></i>To complete before sending:</div>
    <ul class="mb-0">@foreach($problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>
</div>
@endif

<div class="row g-3">

    <!-- Left Column -->
    <div class="col-lg-8">

        <!-- Header Info -->
        <div class="card content-card mb-3">
            <div class="card-header d-flex justify-content-between align-items-center">
                <span><i class="bi bi-info-circle me-2 text-primary"></i>Estimate Details</span>
                <span class="badge bg-{{ $statusColors[$estimate->status] ?? 'secondary' }} rounded-pill">
                    {{ ucfirst(str_replace('_',' ',$estimate->status)) }}
                </span>
            </div>
            <div class="card-body">
                @include('partials.job-badge', ['job' => $estimate->yardJob, 'mode' => 'card'])
                <hr class="my-3">
                <div class="row g-3">
                    <div class="col-md-4">
                        <div class="text-muted small">Estimate No.</div>
                        <div class="fw-semibold font-monospace">{{ $estimate->estimate_no }}
                            @if(($estimate->version_no ?? 1) > 1)
                                <span class="badge bg-secondary small">v{{ $estimate->version_no }}</span>
                            @endif
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Issue Date</div>
                        <div>{{ $estimate->estimate_date->format('d M Y') }}</div>
                    </div>
                    <div class="col-md-4">
                        <div class="text-muted small">Valid Until</div>
                        <div class="{{ $estimate->isExpired() && !in_array($estimate->status, ['approved','completed']) ? 'text-danger fw-semibold' : '' }}">
                            {{ $estimate->valid_until->format('d M Y') }}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted small">Container No.</div>
                        <div class="fw-semibold font-monospace">{{ $estimate->container_no }}</div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted small">Size / Type</div>
                        <div>{{ $estimate->size }}' <span class="badge {{ in_array($estimate->type_code, ['RF','RH']) ? 'badge-reefer' : 'bg-info-subtle text-info' }}">{{ $estimate->type_code }}</span></div>
                    </div>
                    <div class="col-md-6">
                        <div class="text-muted small">Customer</div>
                        <div class="fw-semibold">{{ $estimate->customer->name ?? '-' }}</div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted small">Currency</div>
                        <div>
                            {{ $estimate->currency }}
                            @unless($estimate->tax_applicable)
                            <span class="badge bg-secondary-subtle text-secondary border ms-1">Tax Exempt</span>
                            @endunless
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="text-muted small">Priority</div>
                        <div>{{ $priorityLabels[$estimate->priority] ?? ucfirst($estimate->priority) }}</div>
                    </div>
                    @if($estimate->survey)
                    <div class="col-md-6">
                        <div class="text-muted small">Linked Survey</div>
                        <a href="{{ route('surveys.show', $estimate->survey) }}"
                           class="badge bg-primary-subtle text-primary text-decoration-none fs-6">
                            {{ $estimate->survey->survey_no }}
                        </a>
                    </div>
                    @endif
                </div>
            </div>
        </div>

        <!-- Line Items -->
        <div class="card content-card mb-3">
            <div class="card-header">
                <i class="bi bi-list-ul me-2 text-primary"></i>Repair Line Items
            </div>
            <div class="card-body p-0">
                @include('estimates._lines', [
                    'totals' => $estimate->only(['subtotal', 'sscl_amount', 'vat_amount', 'grand_total']),
                    'currency' => $estimate->currency, 'taxable' => $estimate->tax_applicable,
                ])
            </div>
        </div>

        <!-- Work Orders -->
        @if(in_array($estimate->status, \App\Models\Estimate::REPAIRABLE_STATUSES, true))
        @php
            $woStatusColors = ['pending'=>'secondary','in_progress'=>'primary','on_hold'=>'warning','completed'=>'info','closed'=>'success','cancelled'=>'danger'];
        @endphp
        <div class="card content-card mb-3">
            <div class="card-header d-flex align-items-center justify-content-between">
                <span><i class="bi bi-hammer me-2 text-primary"></i>Work Orders</span>
                @if($estimate->workOrders->count())
                <span class="badge bg-primary rounded-pill">{{ $estimate->workOrders->count() }}</span>
                @endif
            </div>
            @if($estimate->workOrders->count())
            <div class="card-body p-0">
                <div class="list-group list-group-flush">
                    @foreach($estimate->workOrders as $wo)
                    <div class="list-group-item py-2 px-3">
                        <div class="d-flex align-items-center justify-content-between">
                            <div class="d-flex align-items-center gap-2">
                                <a href="{{ route('work-orders.show', $wo) }}"
                                   class="fw-semibold text-decoration-none font-monospace small">{{ $wo->wo_no }}</a>
                                @if($wo->repairCategory)
                                <span class="badge bg-{{ $wo->repairCategory->color }}">{{ $wo->repairCategory->code }}</span>
                                @endif
                            </div>
                            <span class="badge bg-{{ $woStatusColors[$wo->status] ?? 'secondary' }}">
                                {{ ucfirst(str_replace('_', ' ', $wo->status)) }}
                            </span>
                        </div>
                        @if($wo->assignedTo || $wo->target_date)
                        <div class="text-muted small mt-1">
                            @if($wo->assignedTo)
                                <i class="bi bi-person me-1"></i>{{ $wo->assignedTo->name }}
                            @endif
                            @if($wo->target_date)
                                <span class="{{ $wo->assignedTo ? 'ms-2' : '' }}">
                                    <i class="bi bi-calendar me-1"></i>Due {{ $wo->target_date->format('d M Y') }}
                                </span>
                            @endif
                        </div>
                        @endif
                    </div>
                    @endforeach
                </div>
            </div>
            @if($hasUnassignedLines)
            <div class="card-footer bg-white py-2">
                <a href="{{ route('work-orders.create', ['estimate_id' => $estimate->id]) }}"
                   class="btn btn-outline-success btn-sm">
                    <i class="bi bi-plus-circle me-1"></i>Create Another Work Order
                </a>
            </div>
            @endif
            @else
            <div class="card-body py-3">
                <p class="text-muted small mb-2">No work orders have been created from this estimate yet.</p>
                @if($hasUnassignedLines)
                <a href="{{ route('work-orders.create', ['estimate_id' => $estimate->id]) }}"
                   class="btn btn-success btn-sm">
                    <i class="bi bi-hammer me-1"></i>Create Work Order
                </a>
                @endif
            </div>
            @endif
        </div>
        @endif

        {{-- Invoices: each billed customer has their own. --}}
        @can('billing.repair.view')
        @if($invoices->isNotEmpty() || $toInvoice->isNotEmpty())
        <div class="card content-card mb-3" id="estimateInvoices">
            <div class="card-header"><i class="bi bi-receipt me-2 text-primary"></i>Invoices</div>
            <div class="list-group list-group-flush small">
                @foreach($invoices as $inv)
                <div class="list-group-item d-flex justify-content-between align-items-center gap-2">
                    <div>
                        <a href="{{ route('repair-invoices.show', $inv) }}" class="fw-semibold font-monospace text-decoration-none">{{ $inv->invoice_no }}</a>
                        {{ $inv->customer?->name }}
                        @if($inv->billing_mode === 'periodic')<span class="text-muted">(consolidated, with other estimates)</span>@endif
                    </div>
                    <div class="text-nowrap">{{ $inv->currency }} {{ number_format($inv->grand_total, 2) }}
                        <span class="badge bg-{{ in_array($inv->status, ['cancelled', 'void'], true) ? 'danger' : ($inv->status === 'draft' ? 'secondary' : 'success') }}">{{ ucfirst(str_replace('_', ' ', $inv->status)) }}</span>
                    </div>
                </div>
                @endforeach
                @foreach($toInvoice as $row)
                <div class="list-group-item d-flex justify-content-between align-items-center gap-2" data-to-invoice="{{ $row['customer']->id }}">
                    <div><span class="fw-semibold">{{ $row['customer']->name }}</span>
                        <span class="text-muted">{{ $row['lines'] }} {{ Str::plural('line', $row['lines']) }} not invoiced</span></div>
                    <div class="text-nowrap">{{ $estimate->currency }} {{ number_format($row['total'], 2) }}
                        @can('billing.repair.create')
                        <a href="{{ route('repair-invoices.create', ['estimate_id' => $estimate->id, 'customer_id' => $row['customer']->id]) }}"
                           class="btn btn-outline-primary btn-sm ms-1">Invoice</a>
                        @endcan
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endif
        @endcan

        <!-- Scope & Terms -->
        @if($estimate->scope_of_work || $estimate->terms)
        <div class="card content-card mb-3">
            <div class="card-header">
                <i class="bi bi-file-text me-2 text-primary"></i>Scope & Terms
            </div>
            <div class="card-body">
                @if($estimate->scope_of_work)
                <div class="mb-3">
                    <div class="text-muted small mb-1">Scope of Work</div>
                    <div class="small" style="white-space:pre-line">{{ $estimate->scope_of_work }}</div>
                </div>
                @endif
                @if($estimate->terms)
                <div>
                    <div class="text-muted small mb-1">Terms &amp; Conditions</div>
                    <div class="small" style="white-space:pre-line">{{ $estimate->terms }}</div>
                </div>
                @endif
            </div>
        </div>
        @endif

        <!-- Approval Timeline -->
        @if($estimate->approvalActions && $estimate->approvalActions->count())
        <div class="card content-card mb-3">
            <div class="card-header">
                <i class="bi bi-list-check me-2 text-primary"></i>Approval Timeline
            </div>
            <div class="card-body py-2">
                @foreach($estimate->approvalActions->sortBy('created_at') as $action)
                @php $am = $actionLabels[$action->action] ?? ['label' => $action->action, 'icon' => 'bi-dot', 'color' => 'secondary']; @endphp
                <div class="d-flex align-items-start gap-3 py-2 {{ !$loop->last ? 'border-bottom' : '' }}">
                    <div class="mt-1 flex-shrink-0">
                        <span class="badge bg-{{ $am['color'] }} rounded-circle p-1"
                              style="width:26px;height:26px;display:inline-flex;align-items:center;justify-content:center;">
                            <i class="bi {{ $am['icon'] }}"></i>
                        </span>
                    </div>
                    <div class="flex-grow-1 small">
                        <div class="fw-semibold">@if($estimate->version_no > 1 && $action->version_no)<span class="badge bg-secondary">v{{ $action->version_no }}</span> @endif{{ $am['label'] }}
                            @if($action->line_snapshot)
                                {{-- As decided: the line itself may have been replaced since. --}}
                                <span class="text-muted">- {{ $action->line_snapshot['component'] ?? '' }}
                                    ({{ $action->line_snapshot['currency'] ?? '' }} {{ number_format((float) ($action->line_snapshot['line_amount'] ?? 0), 2) }})</span>
                            @elseif($action->lineItem)
                                <span class="text-muted">- {{ $action->lineItem->component }}</span>
                            @endif
                        </div>
                        @if($action->notes)
                            <div class="text-muted" style="white-space:pre-line">{{ $action->notes }}</div>
                        @endif
                        {{-- Approver identity (portal-submitted actions) --}}
                        @if($action->approver_name)
                        <div class="mt-1">
                            <span class="fw-semibold text-dark">{{ $action->approver_name }}</span>
                            @if($action->approver_designation)
                                <span class="text-muted"> · {{ $action->approver_designation }}</span>
                            @endif
                        </div>
                        @endif
                        <div class="text-muted mt-1 d-flex flex-wrap align-items-center gap-2">
                            <span>{{ $action->performed_by_email ?? $action->actionedBy?->name ?? '-' }}</span>
                            <span>·</span>
                            <span>{{ $action->created_at->format('d M Y H:i') }}</span>
                            @if($action->ip_address)
                                <span class="badge bg-light text-secondary border" style="font-size:.7rem;font-weight:500;">
                                    <i class="bi bi-geo me-1"></i>{{ $action->ip_address }}
                                </span>
                            @endif
                        </div>
                    </div>
                </div>
                @endforeach
            </div>
        </div>
        @endif

        {{-- Signed Approval Documents --}}
        @php $signedDocs = $estimate->documents->where('document_type', 'signed_approval')->sortByDesc('created_at'); @endphp
        @if($signedDocs->count())
        <div class="card content-card mb-3 border-success">
            <div class="card-header bg-success-subtle">
                <i class="bi bi-pen me-2 text-success"></i><span class="fw-semibold">Signed Approval Document</span>
            </div>
            <div class="card-body py-2">
                @foreach($signedDocs as $doc)
                <div class="d-flex align-items-center gap-2 py-2 {{ !$loop->last ? 'border-bottom' : '' }}">
                    <i class="bi bi-file-earmark-check text-success flex-shrink-0" style="font-size:1.4rem;"></i>
                    <div class="flex-grow-1 min-w-0 small">
                        <div class="fw-semibold text-truncate">{{ $doc->original_name }}</div>
                        @if(! $single)<div class="text-muted">{{ $doc->customer?->name ?? $estimate->customer?->name }}</div>@endif
                        <div class="text-muted" style="font-size:.72rem;">
                            Uploaded {{ $doc->created_at->format('d M Y H:i') }}
                            @if($doc->uploadedBy) &nbsp;·&nbsp; {{ $doc->uploadedBy->name }} @endif
                        </div>
                    </div>
                    <a href="{{ route('documents.preview', $doc) }}" target="_blank"
                       class="btn btn-sm btn-outline-success flex-shrink-0" title="View">
                        <i class="bi bi-eye"></i>
                    </a>
                    <a href="{{ route('documents.download', $doc) }}"
                       class="btn btn-sm btn-outline-secondary flex-shrink-0" title="Download">
                        <i class="bi bi-download"></i>
                    </a>
                </div>
                @endforeach
            </div>
        </div>
        @endif

    </div>

    <!-- Right Column -->
    <div class="col-lg-4">

        {{-- With several parties, what each has decided comes first. --}}
        @includeWhen(! $single, 'estimates._parties')

        <!-- Send to Customers -->
        @can('estimates.edit')
        @if($canSend)
        @php
            $customers = array_values(array_filter($parties, fn ($p) => $p['key'] !== \App\Models\Estimate::YARD));
        @endphp
        <div class="card content-card mb-3 {{ $isResend ? 'border-warning' : 'border-primary' }}">
            <div class="card-header {{ $isResend ? 'bg-warning-subtle' : 'bg-primary-subtle' }}">
                <i class="bi bi-send me-2 text-primary"></i>
                {{ $isResend ? 'Send the Link Again' : 'Send to ' . Str::plural('Customer', max(1, count($customers))) }}
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('estimates.send', $estimate) }}">
                    @csrf
                    @if($isResend)
                    <p class="small text-muted">This is the same version with a new link. Any decisions already made are kept. To change the estimate, use Revise.</p>
                    @endif
                    @foreach($customers as $party)
                    @php
                        $isMain = $party['key'] === (int) $estimate->customer_id;
                        $toName = $isMain ? 'send_to_email' : "recipients[{$party['key']}][to]";
                        $ccName = $isMain ? 'send_cc_email' : "recipients[{$party['key']}][cc]";
                        $toOld  = $isMain ? 'send_to_email' : "recipients.{$party['key']}.to";
                        $ccOld  = $isMain ? 'send_cc_email' : "recipients.{$party['key']}.cc";
                        // Sending again: only to customers still deciding, unless an address is typed.
                        $address = ! $isResend || $party['pending'] > 0 ? $party['email'] : '';
                    @endphp
                    <fieldset class="mb-3 {{ count($customers) > 1 ? 'border rounded p-2' : '' }}">
                        @if(count($customers) > 1)<legend class="fs-6 fw-semibold mb-1">{{ $party['name'] }}</legend>@endif
                        <label class="form-label fw-semibold small mb-1" for="to{{ $party['key'] }}">To @if(count($customers) === 1)<span class="text-danger">*</span>@endif</label>
                        <textarea name="{{ $toName }}" id="to{{ $party['key'] }}" class="form-control form-control-sm mail-to" rows="2" maxlength="255"
                                  @required(count($customers) === 1)>{{ old($toOld, $address) }}</textarea>
                        <label class="form-label fw-semibold small mt-2 mb-1" for="cc{{ $party['key'] }}">CC <span class="text-muted fw-normal">(optional)</span></label>
                        <textarea name="{{ $ccName }}" id="cc{{ $party['key'] }}" class="form-control form-control-sm" rows="1" maxlength="255">{{ old($ccOld, $isMain ? $estimate->send_cc_email : '') }}</textarea>
                    </fieldset>
                    @endforeach
                    @if($customers)
                    <div class="form-text mb-3">
                        Separate addresses with a comma, semicolon or new line. Saved contacts of each customer are copied in on their own e-mail only.
                        @if(count($customers) > 1) Leave a customer blank to share their link yourself. @endif
                    </div>
                    @else
                    <p class="small text-muted">No customer is billed, so there is nobody to e-mail. Use <strong>Mark as Sent</strong>.</p>
                    @endif
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Custom Message{{ count($customers) > 1 ? ' (to every customer)' : '' }}</label>
                        <textarea name="email_message" class="form-control form-control-sm" rows="3"
                                  placeholder="Optional message">{{ old('email_message', $estimate->email_message) }}</textarea>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Portal Link Expiry (days)</label>
                        <input type="number" name="expiry_days" class="form-control form-control-sm"
                               value="30" min="1" max="365">
                    </div>
                    @if($defaults)
                    <div class="alert alert-warning py-2 px-2 small mb-3">
                        <div class="mb-1"><i class="bi bi-exclamation-triangle me-1"></i>The yard has not agreed {{ $defaults }}. Only the tariff's default is used.</div>
                        <div class="form-check mb-0">
                            <input class="form-check-input" type="checkbox" name="confirm_defaults" id="confirmDefaults" value="1" required>
                            <label class="form-check-label" for="confirmDefaults">I have checked them and want to send this estimate.</label>
                        </div>
                    </div>
                    @endif
                    <button type="submit" class="btn btn-{{ $isResend ? 'warning' : 'primary' }} btn-sm w-100" @disabled($problems || ! $customers)>
                        <i class="bi bi-send me-1"></i>
                        {{ $isResend ? 'Send the Link Again' : 'Send Estimate' }}
                    </button>
                    @unless($isResend)
                    {{-- No e-mail: the To address is not needed for this button. --}}
                    <button type="submit" name="without_email" value="1" class="btn btn-outline-secondary btn-sm w-100 mt-2" @disabled($problems)
                            onclick="this.form.querySelectorAll('.mail-to').forEach(el => { el.required = false; })"
                            title="Marks the estimate as sent. You then copy each customer's link below and share it yourself.">
                        <i class="bi bi-link-45deg me-1"></i>Mark as Sent (no e-mail)
                    </button>
                    @endunless
                    @if($problems)<div class="form-text">Complete the points at the top of the page first.</div>@endif
                </form>

                {{-- Inline customer recipient shortcut (Phase 4) --}}
                <div class="mt-3">
                    @foreach($customers as $party)
                    @include('partials._customer-contacts-inline', [
                        'customer'        => \App\Models\Customer::find($party['key']),
                        'category'        => 'estimate',
                        'title'           => count($customers) > 1 ? $party['name'] : 'Saved Estimate Recipients',
                        'showPortalHint'  => $loop->first,
                    ])
                    @endforeach
                </div>
            </div>
        </div>
        @endif
        @endcan

        @includeWhen($single, 'estimates._parties')

        <!-- Audit Trail -->
        <div class="card content-card mb-3">
            <div class="card-header">
                <i class="bi bi-clock-history me-2 text-primary"></i>Audit Trail
            </div>
            <div class="card-body small p-0">
                <ul class="list-group list-group-flush">
                    <li class="list-group-item py-2 px-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-plus-circle-fill text-success mt-1" style="font-size:.8rem;"></i>
                            <div>
                                <div class="fw-semibold">Created</div>
                                <div class="text-muted">{{ $estimate->createdBy->name ?? '-' }}</div>
                                <div class="text-muted" style="font-size:.75rem;">{{ $estimate->created_at->format('d M Y, H:i') }}</div>
                            </div>
                        </div>
                    </li>
                    @if($estimate->updated_by && $estimate->updated_at > $estimate->created_at)
                    <li class="list-group-item py-2 px-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-pencil-fill text-primary mt-1" style="font-size:.8rem;"></i>
                            <div>
                                <div class="fw-semibold">Last Updated</div>
                                <div class="text-muted">{{ $estimate->updatedBy->name ?? '-' }}</div>
                                <div class="text-muted" style="font-size:.75rem;">{{ $estimate->updated_at->format('d M Y, H:i') }}</div>
                            </div>
                        </div>
                    </li>
                    @endif
                    @if($estimate->sent_at)
                    <li class="list-group-item py-2 px-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-send-fill text-info mt-1" style="font-size:.8rem;"></i>
                            <div>
                                <div class="fw-semibold">Sent</div>
                                {{-- Who it went to, from the version: the estimate's own address may never have been used. --}}
                                @php $sentVersion = $estimate->versions->firstWhere('version_no', $estimate->version_no); @endphp
                                <div class="text-muted">{{ $sentVersion && ! $sentVersion->sent_to ? 'Link shared without an e-mail' : 'To: ' . ($sentVersion?->sent_to ?? $estimate->send_to_email ?? '-') }}</div>
                                @if(($estimate->version_no ?? 1) > 1)
                                <div class="text-muted">Version v{{ $estimate->version_no }}</div>
                                @endif
                                <div class="text-muted" style="font-size:.75rem;">{{ $estimate->sent_at->format('d M Y, H:i') }}</div>
                            </div>
                        </div>
                    </li>
                    @endif
                    @if($estimate->approved_date)
                    <li class="list-group-item py-2 px-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-check-circle-fill text-success mt-1" style="font-size:.8rem;"></i>
                            <div>
                                <div class="fw-semibold">Approved</div>
                                <div class="text-muted">{{ $estimate->approvedBy->name ?? 'Owner' }}</div>
                                <div class="text-muted" style="font-size:.75rem;">{{ \Carbon\Carbon::parse($estimate->approved_date)->format('d M Y, H:i') }}</div>
                            </div>
                        </div>
                    </li>
                    @endif
                    @if($estimate->status === 'rejected' && $estimate->rejected_reason)
                    <li class="list-group-item py-2 px-3">
                        <div class="d-flex align-items-start gap-2">
                            <i class="bi bi-x-circle-fill text-danger mt-1" style="font-size:.8rem;"></i>
                            <div>
                                <div class="fw-semibold">Rejected</div>
                                <div class="text-muted">{{ $estimate->rejected_reason }}</div>
                            </div>
                        </div>
                    </li>
                    @endif
                </ul>
            </div>
        </div>

        <!-- Versions: each one as it was sent -->
        @if($estimate->versions->isNotEmpty())
        <div class="card content-card mb-3">
            <div class="card-header"><i class="bi bi-arrow-repeat me-2 text-primary"></i>Versions Sent</div>
            <ul class="list-group list-group-flush">
                @foreach($estimate->versions as $version)
                @php [$outcome, $outcomeColour] = $version->outcomeBadge(); @endphp
                <li class="list-group-item py-2 small">
                    <div class="d-flex justify-content-between align-items-center gap-2">
                        <a href="{{ route('estimates.version', [$estimate, $version->version_no]) }}" class="fw-semibold text-decoration-none">
                            Version {{ $version->version_no }}</a>
                        <span class="badge bg-{{ $outcomeColour }}">{{ $outcome }}</span>
                    </div>
                    <div class="text-muted">
                        {{ $version->currency }} {{ number_format($version->grand_total, 2) }} · sent {{ $version->sent_at?->format('d M Y H:i') }}
                    </div>
                    @if($version->reason)<div class="text-muted">{{ $version->reason }}</div>@endif
                </li>
                @endforeach
            </ul>
        </div>
        @endif

        <!-- Delete -->
        @can('estimates.delete')
        @if($can['delete'])
        <form method="POST" action="{{ route('estimates.destroy', $estimate) }}"
              data-confirm="Delete estimate {{ $estimate->estimate_no }}? This cannot be undone."
              data-confirm-title="Delete Estimate"
              data-confirm-class="btn-danger"
              data-confirm-label="Delete">
            @csrf
            @method('DELETE')
            <button type="submit" class="btn btn-outline-danger btn-sm w-100">
                <i class="bi bi-trash me-1"></i>Delete Estimate
            </button>
        </form>
        @elseif($can['cancel'])
        <button type="button" class="btn btn-outline-danger btn-sm w-100" data-bs-toggle="modal" data-bs-target="#cancelModal">
            <i class="bi bi-slash-circle me-1"></i>Cancel Estimate
        </button>
        @endif
        @endcan

    </div>
</div>

@foreach([
    ['revise', 'estimates.edit', 'revision_reason', 'Revise', 'btn-primary', 'Make version ' . ($estimate->version_no + 1),
     'Version ' . $estimate->version_no . ' is kept as it was sent, with any decisions. Until you send the new version, the customer\'s link only says it is being revised.',
     'Why is it being changed?'],
    ['cancel', 'estimates.delete', 'cancel_reason', 'Cancel', 'btn-danger', 'Cancel Estimate',
     'The customer\'s link stops working. Versions already sent can still be viewed here.', 'Why is it cancelled?'],
] as [$action, $permission, $name, $heading, $button, $submit, $explain, $ask])
@can($permission)
@if($can[$action])
<div class="modal fade" id="{{ $action }}Modal" tabindex="-1" aria-labelledby="{{ $action }}ModalTitle">
    <div class="modal-dialog">
        <form method="POST" action="{{ route('estimates.' . $action, $estimate) }}" class="modal-content">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="{{ $action }}ModalTitle">{{ $heading }} {{ $estimate->estimate_no }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">{{ $explain }}</p>
                <label class="form-label fw-semibold" for="{{ $name }}">{{ $ask }} <span class="text-danger">*</span></label>
                <textarea name="{{ $name }}" id="{{ $name }}" class="form-control" rows="3" maxlength="500" required></textarea>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn {{ $button }}">{{ $submit }}</button>
            </div>
        </form>
    </div>
</div>
@endif
@endcan
@endforeach

{{-- One party's decision, when the estimate has more than one --}}
@can('estimates.approve')
@if(! $single && in_array($estimate->status, \App\Models\Estimate::WITH_CUSTOMER_STATUSES, true))
<div class="modal fade" id="partyDecideModal" tabindex="-1" aria-labelledby="partyDecideTitle">
    <div class="modal-dialog">
        <form method="POST" id="partyDecideForm" class="modal-content">
            @csrf @method('PATCH')
            <input type="hidden" name="party" id="partyDecideKey">
            <div class="modal-header">
                <h5 class="modal-title" id="partyDecideTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted" id="partyDecideText"></p>
                <div id="partyNumberWrap">
                    <label class="form-label fw-semibold" for="partyNumber">Authorisation or PO number <span class="text-muted fw-normal">(optional)</span></label>
                    <input type="text" name="authorisation_number" id="partyNumber" class="form-control" maxlength="35">
                </div>
                <div id="partyReasonWrap">
                    <label class="form-label fw-semibold" for="partyReason">Reason <span class="text-danger">*</span></label>
                    <textarea name="rejected_reason" id="partyReason" class="form-control" rows="3" maxlength="500"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                <button type="submit" class="btn" id="partyDecideSubmit"></button>
            </div>
        </form>
    </div>
</div>
@push('scripts')
<script>
document.getElementById('partyDecideModal').addEventListener('show.bs.modal', e => {
    const d = e.relatedTarget.dataset, $ = id => document.getElementById(id), approve = d.kind === 'approve';
    $('partyDecideForm').action = approve ? @json(route('estimates.approve', $estimate)) : @json(route('estimates.reject', $estimate));
    $('partyDecideKey').value = d.party;
    $('partyDecideTitle').textContent = (approve ? 'Approve: ' : 'Reject: ') + d.name;
    $('partyDecideText').textContent = approve
        ? `Approves the ${d.pending} undecided line(s) of this party only. Lines already rejected or sent back stay out.`
        : 'Rejects every line of this party, including any already approved. Other parties are not affected.';
    $('partyNumberWrap').classList.toggle('d-none', !approve || d.party === '0');
    $('partyReasonWrap').classList.toggle('d-none', approve);
    $('partyReason').required = !approve;
    $('partyNumber').value = $('partyReason').value = '';
    $('partyDecideSubmit').textContent = approve ? 'Approve' : 'Reject';
    $('partyDecideSubmit').className = 'btn ' + (approve ? 'btn-success' : 'btn-danger');
});
</script>
@endpush
@endif
@endcan

{{-- Reject Modal --}}
@can('estimates.approve')
@if($single && in_array($estimate->status, \App\Models\Estimate::WITH_CUSTOMER_STATUSES, true))
<div class="modal fade" id="rejectModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ route('estimates.reject', $estimate) }}">
                @csrf
                @method('PATCH')
                <div class="modal-header">
                    <h5 class="modal-title">Reject Estimate {{ $estimate->estimate_no }}</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <label class="form-label fw-semibold">Rejection Reason <span class="text-danger">*</span></label>
                    <textarea name="rejected_reason" class="form-control" rows="3" required
                              placeholder="Enter the reason for rejection…"></textarea>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger">Reject Estimate</button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@endcan

@endsection
