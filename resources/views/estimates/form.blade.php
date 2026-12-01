@extends('layouts.app')

{{-- New and Edit Repair Estimate (docs/estimate-iicl-plan.md, section 14).
     Each line is one IICL repair. The server sets every price
     (App\Services\EstimatePricing): estimates/_form_js sends the lines to
     estimates.price and shows what comes back; nothing is worked out here. --}}

@php
    $title = $estimate ? 'Edit ' . $estimate->estimate_no : 'New Repair Estimate';
    $type  = $container->equipmentType;
@endphp

@section('title', $title)

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('estimates.index') }}">Repair Estimates</a></li>
    @if($estimate)
    <li class="breadcrumb-item"><a href="{{ route('estimates.show', $estimate) }}">{{ $estimate->estimate_no }}</a></li>
    @endif
    <li class="breadcrumb-item active">{{ $estimate ? 'Edit' : 'New Estimate' }}</li>
@endsection

@push('styles')
<style>
    @include('surveys._codes_css')
    @include('estimates._form_css')
</style>
@endpush

@section('content')
<div class="page-header d-flex align-items-center justify-content-between mb-3">
    <div>
        <h4><i class="bi bi-tools me-2 text-primary"></i>{{ $title }}
            @if($estimate && $estimate->version_no > 1)<span class="badge bg-secondary ms-1">v{{ $estimate->version_no }}</span>@endif
        </h4>
        <p class="text-muted mb-0 small">
            <span class="font-monospace fw-semibold text-body">{{ $container->container_no }}</span>
            &nbsp;·&nbsp; {{ $type?->eqt_code ?? $container->size . ' ' . $container->type_code }}
            &nbsp;·&nbsp; {{ $customer?->name ?? '-' }}
            @if($survey)
            &nbsp;·&nbsp; Survey <a href="{{ route('surveys.show', $survey) }}">{{ $survey->survey_no }}</a>
            @endif
            @if($job = $estimate?->yardJob ?? $survey?->yardJob)
            &nbsp;·&nbsp; @include('partials.job-badge', ['job' => $job, 'mode' => 'inline'])
            @endif
        </p>
    </div>
</div>

<div class="alert alert-danger py-2 small{{ $errors->any() ? '' : ' d-none' }}" id="saveErrors" role="alert" tabindex="-1">
    <div class="fw-semibold mb-1">The estimate was not saved.</div>
    <ul class="mb-0">@foreach(array_unique($errors->all()) as $e)<li>{{ $e }}</li>@endforeach</ul>
</div>
@if($estimate?->revision_reason && $estimate->version_no > 1)
<div class="alert alert-secondary py-2 small">
    <i class="bi bi-arrow-repeat me-1"></i><strong>Why version {{ $estimate->version_no }}:</strong> {{ $estimate->revision_reason }}
    <a class="ms-1" href="{{ route('estimates.version', [$estimate, $estimate->version_no - 1]) }}" target="_blank">See version {{ $estimate->version_no - 1 }}</a>
</div>
@endif
@if($otherEstimates->isNotEmpty())
<div class="alert alert-info py-2 small">
    <i class="bi bi-info-circle me-1"></i>This survey has {{ $otherEstimates->count() === 1 ? 'another estimate' : 'other estimates' }}:
    @foreach($otherEstimates as $other)
    <a href="{{ route('estimates.show', $other) }}">{{ $other->estimate_no }}</a> ({{ str_replace('_', ' ', $other->status) }}){{ $loop->last ? '.' : ',' }}
    @endforeach
    What one estimate has approved cannot be charged on another.
</div>
@endif

<form method="POST" id="estimateForm" action="{{ $estimate ? route('estimates.update', $estimate) : route('estimates.store') }}">
    @csrf
    @if($estimate) @method('PUT') @endif
    <input type="hidden" name="survey_id" value="{{ $survey?->id }}">
    <input type="hidden" name="container_id" value="{{ $container->id }}">
    <input type="hidden" name="customer_id" value="{{ $customer?->id }}">

    <div class="card content-card mb-3">
        <div class="card-body py-3">
            <div class="row g-3">
                <div class="col-6 col-lg-2">
                    <label class="form-label fw-semibold small" for="estimateDate">Estimate Date <span class="text-danger">*</span></label>
                    <input type="date" name="estimate_date" id="estimateDate" class="form-control form-control-sm" value="{{ $date }}" required>
                </div>
                <div class="col-6 col-lg-2">
                    <label class="form-label fw-semibold small" for="validUntil">Valid Until <span class="text-danger">*</span></label>
                    <input type="date" name="valid_until" id="validUntil" class="form-control form-control-sm" required
                           value="{{ old('valid_until', $estimate?->valid_until?->toDateString() ?? today()->addDays(30)->toDateString()) }}">
                </div>
                <div class="col-6 col-lg-2">
                    <label class="form-label fw-semibold small" for="estimateCurrency">Currency <span class="text-danger">*</span></label>
                    <select name="currency" id="estimateCurrency" class="form-select form-select-sm" required>
                        @foreach($currencies as $code)
                        <option value="{{ $code }}" @selected($currency === $code)>{{ $code }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-6 col-lg-2">
                    <label class="form-label fw-semibold small" for="estimateExchangeRate">Rate (1 USD =)</label>
                    <input type="number" name="exchange_rate" id="estimateExchangeRate" class="form-control form-control-sm"
                           value="{{ $rate }}" min="0.000001" step="any" required>
                    <div class="form-text" id="rateNote" style="font-size:.7rem;"></div>
                </div>
                <div class="col-6 col-lg-2">
                    <label class="form-label fw-semibold small" for="taxApplicable">Tax Applicable</label>
                    <select name="tax_applicable" id="taxApplicable" class="form-select form-select-sm">
                        <option value="1" @selected($taxable)>Yes</option>
                        <option value="0" @selected(! $taxable)>No - Tax Exempt</option>
                    </select>
                    @if($customer?->tax_exempt)<div class="form-text" style="font-size:.7rem;">The customer is tax-exempt: no tax is added for them</div>@endif
                </div>
                <div class="col-6 col-lg-2">
                    <label class="form-label fw-semibold small" for="priority">Priority</label>
                    <select name="priority" id="priority" class="form-select form-select-sm">
                        @foreach(['normal', 'urgent', 'critical'] as $p)
                        <option value="{{ $p }}" @selected(old('priority', $estimate?->priority ?? $survey?->priority ?? 'normal') === $p)>{{ ucfirst($p) }}</option>
                        @endforeach
                    </select>
                </div>
            </div>
        </div>
    </div>

    <div class="card content-card mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span><i class="bi bi-list-ul me-2 text-primary"></i>Lines
                <span id="priceState" class="small text-muted ms-2" aria-live="polite"></span>
            </span>
            <div class="d-flex flex-wrap gap-2">
                @if($toImport)
                <button type="button" class="btn btn-sm btn-warning" id="importDamagesBtn"
                        title="Adds the damages and washing that are not on the estimate yet. Lines already here stay as they are.">
                    <i class="bi bi-download me-1"></i>Import from Survey
                </button>
                @endif
                <button type="button" class="btn btn-sm btn-outline-info" data-bs-toggle="modal" data-bs-target="#washingModal">
                    <i class="bi bi-droplet me-1"></i>Add Washing
                </button>
                <button type="button" class="btn btn-sm btn-outline-primary" id="addLine">
                    <i class="bi bi-plus-circle me-1"></i>Add Line
                </button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="px-3 pt-2">
                <input type="text" id="quickLine" class="form-control form-control-sm font-monospace" autocomplete="off"
                       placeholder="Quick add: RB23 PAA DT GS 2x3 lft" aria-label="Quick add a line">
                <div id="quickMsg" class="small text-muted mt-1">Type a location (optional), the component, damage and repair codes, then the number (2) or size (3 lft, or 2x3 lft). Enter adds the line.</div>
            </div>
            <div id="importMsg" class="alert alert-success py-2 small mx-3 my-2 d-none" role="status"></div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" id="lineTable">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-2">#</th>
                            <th>Location</th>
                            <th>Component</th>
                            <th>Damage</th>
                            <th>Repair</th>
                            <th title="How many of this repair">No.</th>
                            <th title="The size of one">Size</th>
                            <th class="text-end" title="For the whole line: not multiplied by the number or size">Hours</th>
                            <th class="text-end">Rate / h</th>
                            <th class="text-end" title="For the whole line: not multiplied by the number or size">Material</th>
                            <th class="text-end" title="Hours x rate + material">Total</th>
                            <th></th>
                        </tr>
                    </thead>
                    {{-- One <tbody class="est-line"> per line, added by _form_js --}}
                    <tfoot class="table-light small">
                        <tr><td colspan="10" class="text-end fw-semibold">Subtotal</td><td class="text-end fw-semibold" id="subtotal">-</td><td></td></tr>
                        <tr class="tax-row"><td colspan="10" class="text-end text-muted">SSCL</td><td class="text-end text-muted" id="totalSscl">-</td><td></td></tr>
                        <tr class="tax-row"><td colspan="10" class="text-end text-muted">VAT</td><td class="text-end text-muted" id="totalVat">-</td><td></td></tr>
                        <tr class="table-primary"><td colspan="10" class="text-end fw-bold">Total</td><td class="text-end fw-bold text-nowrap" id="grandTotal">-</td><td></td></tr>
                    </tfoot>
                </table>
            </div>
        </div>
    </div>

    <div class="card content-card mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span><i class="bi bi-people me-2 text-primary"></i>Who Pays</span>
            <div class="d-flex align-items-center gap-2" id="fillParty">
                <label class="small text-muted text-nowrap mb-0" for="fillPartySelect">Lines without a party:</label>
                <select id="fillPartySelect" class="form-select form-select-sm">
                    @foreach($responsibilities as $r)
                    <option value="{{ $r->id }}">{{ $r->code }} - {{ $r->name }}</option>
                    @endforeach
                </select>
                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap" id="fillPartyBtn">Set</button>
            </div>
        </div>
        <div class="card-body p-0">
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 small" id="partyTable" style="min-width:720px;">
                    <thead class="table-light"><tr>
                        <th class="ps-3">Responsible party</th><th style="width:38%">Customer to bill</th>
                        <th class="text-end">Labour</th><th class="text-end">Material</th><th class="text-end">Tax</th><th class="text-end pe-3">Total</th>
                    </tr></thead>
                    <tbody id="partyRows"></tbody>
                </table>
            </div>
            <div class="px-3 py-2 small text-muted" id="partyHint">Choose the responsible party on each line. Each customer sees and decides only their own lines. The scope of work, terms, message and any photos go to all of them.</div>
        </div>
    </div>

    <div class="row g-3">
        <div class="col-lg-7">
            <div class="card content-card mb-3">
                <div class="card-header"><i class="bi bi-file-text me-2 text-primary"></i>Scope &amp; Terms</div>
                <div class="card-body">
                    <label class="form-label fw-semibold small" for="scopeOfWork">Scope of Work</label>
                    <textarea name="scope_of_work" id="scopeOfWork" class="form-control form-control-sm mb-3" rows="3">{{ old('scope_of_work', $estimate?->scope_of_work) }}</textarea>
                    <label class="form-label fw-semibold small" for="terms">Terms &amp; Conditions</label>
                    <textarea name="terms" id="terms" class="form-control form-control-sm" rows="4">{{ $terms }}</textarea>
                </div>
            </div>
        </div>
        <div class="col-lg-5">
            <div class="card content-card mb-3">
                <div class="card-header"><i class="bi bi-send me-2 text-primary"></i>Send Options</div>
                <div class="card-body">
                    <div class="row g-2 mb-2">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small" for="sendTo">Send To</label>
                            <textarea name="send_to_email" id="sendTo" class="form-control form-control-sm" rows="2" maxlength="255">{{ old('send_to_email', $estimate?->send_to_email ?? $customer?->email) }}</textarea>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold small" for="sendCc">CC</label>
                            <textarea name="send_cc_email" id="sendCc" class="form-control form-control-sm" rows="2" maxlength="255">{{ old('send_cc_email', $estimate?->send_cc_email) }}</textarea>
                        </div>
                    </div>
                    <label class="form-label fw-semibold small" for="emailMessage">E-mail Message</label>
                    <textarea name="email_message" id="emailMessage" class="form-control form-control-sm mb-2" rows="2">{{ old('email_message', $estimate?->email_message) }}</textarea>
                    @foreach(['attach_pdf' => ['Attach the estimate as a PDF', true], 'attach_photos' => ['Include a link to the inspection photos', false]] as $field => [$label, $default])
                    <input type="hidden" name="{{ $field }}" value="0">
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="{{ $field }}" id="{{ $field }}" value="1" @checked(old($field, $estimate?->$field ?? $default))>
                        <label class="form-check-label small" for="{{ $field }}">{{ $label }}</label>
                    </div>
                    @endforeach
                </div>
            </div>
            <div class="d-flex gap-2 mb-3">
                <button type="submit" class="btn btn-primary flex-grow-1" id="saveBtn"><i class="bi bi-save me-2"></i>Save Draft</button>
                <a href="{{ $estimate ? route('estimates.show', $estimate) : route('estimates.index') }}" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </div>
    </div>
</form>

{{-- Choose a tariff item for one line --}}
<div class="modal fade" id="itemModal" tabindex="-1" aria-labelledby="itemModalTitle">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title" id="itemModalTitle"><i class="bi bi-calculator me-2 text-success"></i>Choose a tariff item <span class="text-muted fw-normal" id="itemModalTariff"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <input type="search" id="itemSearchQ" class="form-control form-control-sm mb-2" placeholder="Search by code, description, or component and repair code" aria-label="Search tariff items">
                <div class="table-responsive">
                    <table class="table table-sm table-hover align-middle mb-0">
                        <thead class="table-light"><tr><th>Code</th><th>Description</th><th>For</th><th>Unit</th><th>Prices (hours + material)</th><th></th></tr></thead>
                        <tbody id="itemResults"></tbody>
                    </table>
                </div>
                <div id="itemCount" class="small text-muted mt-2"></div>
            </div>
        </div>
    </div>
</div>

{{-- Add washing --}}
<div class="modal fade" id="washingModal" tabindex="-1" aria-labelledby="washingModalTitle">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title" id="washingModalTitle"><i class="bi bi-droplet me-2 text-info"></i>Add Washing</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label small fw-semibold" for="washType">Type</label>
                <select id="washType" class="form-select form-select-sm mb-3">
                    @foreach(\App\Models\WashingTariff::TYPES as $key => $label)
                    <option value="{{ $key }}" @selected($survey?->wash_type === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                @foreach(['internal' => 'Internal wash', 'external' => 'External wash'] as $key => $label)
                <div class="form-check">
                    <input class="form-check-input wash-scope" type="checkbox" id="wash_{{ $key }}" value="{{ $key }}" @checked($key === 'internal')>
                    <label class="form-check-label small" for="wash_{{ $key }}">{{ $label }}</label>
                </div>
                @endforeach
                <div id="washMsg" class="small text-danger mt-2"></div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-info text-white" id="washAddBtn"><i class="bi bi-plus-lg me-1"></i>Add</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
(function () {
    @include('surveys._location_js', ['size' => $container->size])
    @include('surveys._codes_js', ['containerId' => $container->id])
    @include('estimates._form_js')
})();
</script>
@endpush
