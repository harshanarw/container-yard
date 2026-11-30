@extends('layouts.app')

@section('title', 'New Repair Estimate')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('estimates.index') }}">Repair Estimates</a></li>
    <li class="breadcrumb-item active">New Estimate</li>
@endsection

@push('styles')
<style>
    .estimate-line:hover { background: #f8f9fa; }
    .source-badge { font-size: .65rem; }
    .bd-row > td { border-top: 0 !important; }
    .bd-panel { border-left: 3px solid #0d6efd !important; }
    .dim-no-spin::-webkit-inner-spin-button,
    .dim-no-spin::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
    .dim-no-spin { -moz-appearance: textfield; appearance: textfield; }
    .dim-unit-lbl { font-size: .72rem; color: #6c757d; }
    .dim-axis-lbl { font-size: .72rem; font-weight: 700; color: #0d6efd; min-width: 10px; }
    /* Compact the charges section so long figures stay visible in narrow inputs
       on smaller laptop screens. */
    #lineTable .form-control,
    #lineTable .form-select { font-size: .78rem; padding: .2rem .35rem; }
    #lineTable .bd-panel .form-control { font-size: .76rem; padding: .2rem .3rem; }
    #lineTable .bd-labor-rate,
    #lineTable .bd-labor-amt,
    #lineTable .bd-material-amt,
    #lineTable .bd-ancillary-amt { width: 96px !important; }
    /* Keep the row action buttons a fixed compact width so freeing the Tax Code
       column (Tax Applicable = No) grows the content columns, not these. */
    #lineTable .col-act { width: 46px; }
    #lineTable .col-act > div { width: 34px; margin-inline: auto; }
</style>
@endpush

@section('content')

<div class="page-header d-flex align-items-center justify-content-between mb-4">
    <div>
        <h4><i class="bi bi-tools me-2 text-primary"></i>New Repair Estimate</h4>
        <p class="text-muted mb-0 small">Generate a repair cost estimate
            @if($selectedSurvey) from survey <strong>{{ $selectedSurvey->survey_no }}</strong> @endif
        </p>
        @if($selectedSurvey?->yardJob)
        <div class="mt-1">@include('partials.job-badge', ['job' => $selectedSurvey->yardJob, 'mode' => 'inline'])</div>
        @endif
    </div>
</div>

@if($errors->any())
<div class="alert alert-danger alert-dismissible fade show py-2 small">
    <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif

<form method="POST" action="{{ route('estimates.store') }}" id="estimateForm">
    @csrf

    <div class="row g-3">

        {{-- ═══ LEFT: main content ═══ --}}
        <div class="col-lg-8">

            {{-- Header Info --}}
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-info-circle me-2 text-primary"></i>Estimate Header
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-5">
                            <label class="form-label fw-semibold">Container Number</label>
                            <input type="text" class="form-control font-monospace"
                                   value="{{ $selectedSurvey->container_no ?? ($selectedContainer->container_no ?? '') }}" readonly>
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Survey Ref.</label>
                            <input type="text" class="form-control"
                                   value="{{ $selectedSurvey->survey_no ?? '-' }}" readonly>
                            <input type="hidden" name="survey_id" value="{{ $selectedSurvey->id ?? '' }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Customer</label>
                            <input type="text" class="form-control"
                                   value="{{ $selectedSurvey->customer->name ?? ($selectedContainer->customer->name ?? '-') }}" readonly>
                            <input type="hidden" name="customer_id"
                                   value="{{ $selectedSurvey->customer_id ?? ($selectedContainer->customer_id ?? '') }}">
                            <input type="hidden" name="container_id"
                                   value="{{ $selectedSurvey->container_id ?? ($selectedContainer->id ?? '') }}">
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Equipment Type <span class="text-danger">*</span></label>
                            <div class="d-flex gap-2 align-items-center">
                                <select name="equipment_type_id" id="eqtSelect" class="form-select s2-code" required>
                                    <option value="">- Select Equipment Type -</option>
                                    @foreach($equipmentTypes as $eqt)
                                    <option value="{{ $eqt->id }}"
                                            data-code="{{ $eqt->eqt_code }}"
                                            data-name="{{ $eqt->description }}"
                                            data-size="{{ $eqt->size }}"
                                            data-type="{{ $eqt->type_code }}"
                                            @if(in_array($eqt->type_code, ['RF','RH'])) data-chip-class="s2-code-chip s2-chip-reefer" @endif
                                            {{ old('equipment_type_id', $selectedSurvey->equipment_type_id ?? ($selectedContainer->equipment_type_id ?? '')) == $eqt->id ? 'selected' : '' }}>
                                        {{ $eqt->eqt_code }} - {{ $eqt->description }}
                                    </option>
                                    @endforeach
                                </select>
                                <span id="eqtSizeBadge" class="badge bg-light border text-dark text-nowrap d-none"></span>
                                <span id="eqtTypeBadge" class="badge bg-info-subtle text-info text-nowrap d-none"></span>
                            </div>
                            <input type="hidden" name="size" id="eqtSize">
                            <input type="hidden" name="type_code" id="eqtTypeCode">
                        </div>
                        @php
                            $selCur = old('currency', $defaultEstimateCurrency ?? 'USD');
                            $selRate = old('exchange_rate', $todayRate ? number_format((float)$todayRate, 4, '.', '') : '1.0000');
                        @endphp
                        <div class="col-md-2">
                            <label class="form-label fw-semibold">Estimate Date <span class="text-danger">*</span></label>
                            <input type="date" name="estimate_date" id="estimateDate" class="form-control"
                                   value="{{ old('estimate_date', date('Y-m-d')) }}" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold">Valid Until <span class="text-danger">*</span></label>
                            <input type="date" name="valid_until" class="form-control"
                                   value="{{ old('valid_until', date('Y-m-d', strtotime('+30 days'))) }}" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold">Currency <span class="text-danger">*</span></label>
                            <select name="currency" id="estimateCurrency" class="form-select" required>
                                <option value="USD" {{ $selCur==='USD'?'selected':'' }}>USD - US Dollar</option>
                                <option value="{{ $defaultCurrency }}" {{ $selCur===$defaultCurrency && $defaultCurrency!=='USD'?'selected':'' }}>{{ $defaultCurrency }} - Local</option>
                                <option value="EUR" {{ $selCur==='EUR'?'selected':'' }}>EUR - Euro</option>
                                <option value="GBP" {{ $selCur==='GBP'?'selected':'' }}>GBP - British Pound</option>
                                <option value="SGD" {{ $selCur==='SGD'?'selected':'' }}>SGD - Singapore Dollar</option>
                                <option value="AUD" {{ $selCur==='AUD'?'selected':'' }}>AUD - Australian Dollar</option>
                            </select>
                            <div class="form-text">Tariffs are in USD</div>
                        </div>
                        <div class="col-md-4" id="exchangeRateGroup">
                            <label class="form-label fw-semibold">
                                <span id="estRateLabel">1 USD = ? {{ $defaultCurrency }}</span>
                                <span class="text-danger">*</span>
                                <span id="estRateSpinner" class="spinner-border spinner-border-sm ms-1 d-none" style="width:.7rem;height:.7rem;"></span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text small px-2" id="estRatePrefix">1 USD =</span>
                                <input type="number" name="exchange_rate" id="estimateExchangeRate"
                                       class="form-control" value="{{ $selRate }}"
                                       min="0.0001" step="0.0001" placeholder="e.g. 302.50">
                                <span class="input-group-text" id="estRateSuffix">{{ $defaultCurrency }}</span>
                            </div>
                            <div id="estRateNote" class="form-text">
                                @if($selCur === 'USD')
                                    <span class="text-muted">No conversion - estimate is in USD (same as tariff)</span>
                                @elseif($todayRate)
                                    <span class="text-success"><i class="bi bi-check-circle me-1"></i>Rate auto-loaded for today</span>
                                @else
                                    <span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>No rate found - enter manually</span>
                                @endif
                            </div>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold">Priority <span class="text-danger">*</span></label>
                            <select name="priority" class="form-select" required>
                                <option value="normal"   {{ old('priority','normal')==='normal'?'selected':'' }}>Normal</option>
                                <option value="urgent"   {{ old('priority')==='urgent'?'selected':'' }}>Urgent</option>
                                <option value="critical" {{ old('priority')==='critical'?'selected':'' }}>Critical</option>
                            </select>
                        </div>
                        @php $taxDefault = old('tax_applicable', ($defaultTaxApplicable ?? true) ? '1' : '0'); @endphp
                        <div class="col-md-2">
                            <label class="form-label fw-semibold">Tax Applicable <span class="text-danger">*</span></label>
                            <select name="tax_applicable" id="taxApplicable" class="form-select" required>
                                <option value="1" {{ (string) $taxDefault === '1' ? 'selected' : '' }}>Yes</option>
                                <option value="0" {{ (string) $taxDefault === '0' ? 'selected' : '' }}>No - Tax Exempt</option>
                            </select>
                            @unless($defaultTaxApplicable ?? true)
                            <div class="form-text text-warning"><i class="bi bi-info-circle me-1"></i>Customer is tax-exempt</div>
                            @endunless
                        </div>
                        {{-- Warning shown when currency/rate changes after line items are imported --}}
                        <div class="col-12 d-none" id="currencyChangedWarn">
                            <div class="alert alert-warning py-2 small mb-0">
                                <i class="bi bi-exclamation-triangle me-1"></i>
                                Currency or exchange rate changed. <strong>Re-import damages</strong> (or re-enter line items) to recalculate amounts in the new currency.
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Line Items --}}
            <div class="card content-card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-list-ul me-2 text-primary"></i>Repair Line Items</span>
                    <div class="d-flex gap-2">
                        @if($selectedSurvey && ($selectedSurvey->damages->isNotEmpty() || $selectedSurvey->wash_required))
                        @php
                            $dmgN = $selectedSurvey->damages->count();
                            $importLabel = $dmgN > 0
                                ? 'Import ' . $dmgN . ' Damage' . ($dmgN == 1 ? '' : 's') . ($selectedSurvey->wash_required ? ' + Washing' : '') . ' as Lines'
                                : 'Import Washing from Survey';
                        @endphp
                        <button type="button" class="btn btn-sm btn-warning" id="importDamagesBtn"
                                data-url="{{ route('estimates.import-damages', $selectedSurvey) }}"
                                data-count="{{ $dmgN }}"
                                data-wash="{{ $selectedSurvey->wash_required ? 1 : 0 }}"
                                title="Pull the survey's repair{{ $selectedSurvey->wash_required ? ' and washing' : '' }} line(s) into this estimate">
                            <i class="bi bi-download me-1"></i>{{ $importLabel }}
                        </button>
                        @endif
                        <button type="button" class="btn btn-sm btn-outline-info" id="addWashingBtn" data-bs-toggle="modal" data-bs-target="#washingModal">
                            <i class="bi bi-droplet me-1"></i>Add Washing
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-success" id="getRateBtn" data-bs-toggle="modal" data-bs-target="#getRateModal">
                            <i class="bi bi-calculator me-1"></i>Get Rate
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="addLine">
                            <i class="bi bi-plus-circle me-1"></i>Add Line
                        </button>
                    </div>
                </div>
                <div class="card-body p-0">
                    <div id="importAlert" class="alert alert-success py-2 small mx-3 mt-2 d-none">
                        <i class="bi bi-check-circle me-1"></i><span id="importAlertText"></span>
                    </div>
                    <div class="table-responsive">
                        <table class="table align-middle mb-0" id="lineTable">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3" style="width:32px;"></th>
                                    <th style="width:11%">MR Code</th>
                                    <th style="width:11%">Charge Code</th>
                                    <th style="width:13%">Description</th>
                                    <th style="width:12%">Repair Type</th>
                                    <th style="width:8%">Qty</th>
                                    <th style="width:9%">Unit Price</th>
                                    <th style="width:8%" class="tax-col">Tax Code</th>
                                    <th style="width:9%" class="text-end pe-2">Net Amount</th>
                                    <th class="col-act"></th>
                                </tr>
                            </thead>
                            <tbody id="lineItems">
                                {{-- Rows injected by JS --}}
                            </tbody>
                            <tfoot class="table-light">
                                <tr>
                                    <td colspan="8" class="sum-span text-end fw-semibold pe-3 small">Subtotal:</td>
                                    <td class="fw-semibold text-end pe-2 small" id="subtotal">0.00</td>
                                    <td></td>
                                </tr>
                                <tr class="tax-row">
                                    <td colspan="8" class="sum-span text-end pe-3 small text-muted">
                                        SSCL <span id="ssclPctDisplay" class="text-muted"></span>:
                                    </td>
                                    <td class="text-end pe-2 small text-muted" id="totalSscl">0.00</td>
                                    <td></td>
                                </tr>
                                <tr class="tax-row">
                                    <td colspan="8" class="sum-span text-end pe-3 small text-muted">
                                        VAT <span id="vatPctDisplay" class="text-muted"></span>:
                                    </td>
                                    <td class="text-end pe-2 small text-muted" id="totalVat">0.00</td>
                                    <td></td>
                                </tr>
                                <tr class="table-primary">
                                    <td colspan="8" class="sum-span text-end fw-bold pe-3">TOTAL:</td>
                                    <td class="fw-bold text-end pe-2" id="grandTotal">0.00</td>
                                    <td></td>
                                </tr>
                            </tfoot>
                        </table>
                    </div>
                </div>
            </div>

            {{-- Terms --}}
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-file-text me-2 text-primary"></i>Terms &amp; Remarks
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Scope of Work</label>
                        <textarea name="scope_of_work" class="form-control" rows="3"
                                  placeholder="Describe the detailed scope of repair work…">{{ old('scope_of_work') }}</textarea>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold">Terms &amp; Conditions</label>
                        <textarea name="terms" class="form-control" rows="3"
                                  placeholder="Payment terms, validity clauses, etc…">{{ old('terms', "1. This estimate is valid for 30 days from the date of issue.\n2. Prices are subject to change based on actual damage found during repair.\n3. Additional damages discovered during repair will be notified and re-estimated.\n4. Payment is due within 30 days of invoice.") }}</textarea>
                    </div>
                </div>
            </div>

        </div>

        {{-- ═══ RIGHT: sidebar ═══ --}}
        <div class="col-lg-4">

            {{-- Damage Summary (dynamic) --}}
            @if($selectedSurvey)
            <div class="card content-card mb-3">
                <div class="card-header bg-warning-subtle d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-exclamation-triangle me-2 text-warning"></i>Survey Damages</span>
                    <span class="badge bg-warning text-dark">{{ $selectedSurvey->damages->count() }}</span>
                </div>
                @if($selectedSurvey->wash_required)
                <div class="px-3 py-2 border-bottom bg-info-subtle small d-flex align-items-center gap-1">
                    <i class="bi bi-droplet text-info"></i>
                    <span class="fw-semibold">Washing:</span>
                    <span class="badge bg-info-subtle text-info border">{{ ucfirst($selectedSurvey->wash_scope) }}</span>
                    <span class="text-muted">{{ \App\Models\WashingTariff::TYPES[$selectedSurvey->wash_type] ?? ucfirst($selectedSurvey->wash_type ?? 'Standard') }}</span>
                </div>
                @endif
                @if($selectedSurvey->damages->isEmpty())
                <div class="card-body text-center text-muted small py-3">
                    <i class="bi bi-shield-check fs-4 d-block mb-1 text-success"></i>No damages recorded on this survey.
                </div>
                @else
                <div class="card-body p-0">
                    <ul class="list-group list-group-flush small">
                        @foreach($selectedSurvey->damages as $dmg)
                        @php
                            $sc = match($dmg->severity ?? 'minor') {
                                'severe'   => 'danger',
                                'moderate' => 'warning',
                                default    => 'success',
                            };
                        @endphp
                        <li class="list-group-item py-2 px-3">
                            <div class="d-flex justify-content-between align-items-start">
                                <div>
                                    <span class="fw-semibold">
                                        @if($dmg->cedexLocation())<span class="font-monospace">{{ $dmg->cedexLocation() }}</span> <span class="text-muted">{{ $dmg->cedexLocationLabel() }}</span>@else{{ ucwords(str_replace('_', ' ', $dmg->location ?? '-')) }}@endif
                                    </span>
                                    @if($dmg->componentCode)
                                        <span class="badge bg-primary-subtle text-primary border font-monospace ms-1 source-badge">{{ $dmg->componentCode->code }}</span>
                                    @endif
                                    <div class="text-muted" style="font-size:.78rem;">
                                        {{ $dmg->damageCode?->name ?? ucwords(str_replace('_', ' ', $dmg->damage_type ?? '')) }}
                                        @if($dmg->repairCode) → {{ $dmg->repairCode->name }} @endif
                                    </div>
                                </div>
                                @if(\App\Support\MrSettings::showSeverity())
                                <span class="badge bg-{{ $sc }}-subtle text-{{ $sc }} ms-2 flex-shrink-0">
                                    {{ ucfirst($dmg->severity ?? '-') }}
                                </span>
                                @endif
                            </div>
                            @if($dmg->cedex_code)
                            <div class="mt-1">
                                <span class="badge bg-dark text-white source-badge">{{ $dmg->cedex_code }}</span>
                            </div>
                            @endif
                        </li>
                        @endforeach
                    </ul>
                </div>
                @if($selectedSurvey->damages->isNotEmpty() || $selectedSurvey->wash_required)
                <div class="card-footer bg-white py-2">
                    <button type="button" class="btn btn-warning btn-sm w-100" id="importDamagesSideBtn"
                            data-url="{{ route('estimates.import-damages', $selectedSurvey) }}"
                            data-count="{{ $selectedSurvey->damages->count() }}"
                            data-wash="{{ $selectedSurvey->wash_required ? 1 : 0 }}">
                        <i class="bi bi-download me-1"></i>{{ $selectedSurvey->damages->isNotEmpty() ? 'Import All as Lines' : 'Import Washing from Survey' }}
                    </button>
                    @if($selectedSurvey->wash_required)
                    <div class="text-muted mt-2" style="font-size:.72rem;">
                        <i class="bi bi-droplet me-1 text-info"></i>Washing ({{ ucfirst($selectedSurvey->wash_scope) }}) will be added as line item(s).
                    </div>
                    @endif
                </div>
                @endif
                @endif
            </div>
            @else
            <div class="card content-card mb-3 border-0 bg-light">
                <div class="card-body text-center text-muted small py-3">
                    <i class="bi bi-search fs-4 d-block mb-1"></i>
                    No survey linked. Line items must be entered manually.
                </div>
            </div>
            @endif

            {{-- Send Options --}}
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-send me-2 text-primary"></i>Send Options
                </div>
                <div class="card-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">Send To</label>
                        <textarea name="send_to_email" class="form-control form-control-sm" rows="2"
                                  placeholder="customer@email.com">{{ old('send_to_email', $selectedSurvey->customer->email ?? '') }}</textarea>
                        <div class="form-text">Separate multiple addresses with a comma, semicolon, or new line.</div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold small">CC</label>
                        <textarea name="send_cc_email" class="form-control form-control-sm" rows="2"
                                  placeholder="manager@email.com">{{ old('send_cc_email') }}</textarea>
                        <div class="form-text">Separate multiple addresses with a comma, semicolon, or new line.</div>
                    </div>
                    <div class="mb-2">
                        <label class="form-label fw-semibold small">Email Message</label>
                        <textarea name="email_message" class="form-control form-control-sm" rows="3"
                                  placeholder="Brief message to the customer…">{{ old('email_message') }}</textarea>
                    </div>
                    <div class="form-check form-switch mb-1">
                        <input class="form-check-input" type="checkbox" name="attach_pdf" id="attachPdf"
                               {{ old('attach_pdf', '1') ? 'checked' : '' }} value="1">
                        <label class="form-check-label small" for="attachPdf">Attach PDF estimate</label>
                    </div>
                    <div class="form-check form-switch">
                        <input class="form-check-input" type="checkbox" name="attach_photos" id="attachPhotos"
                               {{ old('attach_photos') ? 'checked' : '' }} value="1">
                        <label class="form-check-label small" for="attachPhotos">Attach inspection photos</label>
                    </div>
                </div>
            </div>

            {{-- Action Buttons --}}
            <div class="d-grid gap-2">
                <button type="submit" class="btn btn-primary">
                    <i class="bi bi-save me-2"></i>Save Estimate (Draft)
                </button>
                <a href="{{ route('estimates.index') }}" class="btn btn-outline-secondary">
                    <i class="bi bi-x-circle me-2"></i>Cancel
                </a>
            </div>

        </div>

    </div>
</form>

{{-- ── Add Washing Modal ── --}}
<div class="modal fade" id="washingModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h6 class="modal-title"><i class="bi bi-droplet me-2 text-info"></i>Add Washing / Cleaning</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                <div class="row g-2 align-items-end mb-3">
                    <div class="col-8">
                        <label class="form-label small mb-1">Wash Type</label>
                        <select id="washType" class="form-select form-select-sm">
                            @foreach(\App\Models\WashingTariff::TYPES as $k => $label)
                                <option value="{{ $k }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-4">
                        <button type="button" class="btn btn-sm btn-outline-primary w-100" id="washFetchBtn">
                            <i class="bi bi-search me-1"></i>Get Rates
                        </button>
                    </div>
                </div>
                <div id="washResult" class="small">
                    <div class="text-muted">Choose a wash type and click <strong>Get Rates</strong>. Internal and external rates are shown for the container size; tick the ones to add.</div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-sm btn-info text-white" id="washAddBtn" disabled>
                    <i class="bi bi-plus-lg me-1"></i>Add Selected
                </button>
            </div>
        </div>
    </div>
</div>

{{-- ── Get Rate Modal ── --}}
<div class="modal fade" id="getRateModal" tabindex="-1">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h6 class="modal-title">
                    <i class="bi bi-calculator me-2 text-success"></i>M&amp;R Tariff Rate Lookup
                    <span id="grCurrencyBadge" class="badge bg-primary-subtle text-primary border ms-2 fw-normal d-none" style="font-size:.72rem;"></span>
                </h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body">
                {{-- Filters --}}
                <div class="row g-2 mb-3">
                    <div class="col-md-4">
                        <input type="text" id="grSearchQ" class="form-control form-control-sm" placeholder="Search item code or description…">
                    </div>
                    <div class="col-md-3">
                        <select id="grOpFilter" class="form-select form-select-sm">
                            <option value="">All Operations</option>
                            <option value="straight">Straight</option>
                            <option value="insert">Insert</option>
                            <option value="section">Section</option>
                            <option value="replace">Replace</option>
                            <option value="weld">Weld</option>
                            <option value="remove">Remove</option>
                            <option value="paint">Paint</option>
                            <option value="resecure">Resecure</option>
                            <option value="free">Free / Other</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <select id="grUnitFilter" class="form-select form-select-sm">
                            <option value="">All Units</option>
                            <option value="nos">NOS</option>
                            <option value="lft">LFT</option>
                            <option value="sqft">SQFT</option>
                            <option value="inches">INCHES</option>
                        </select>
                    </div>
                    <div class="col-md-2">
                        <button type="button" class="btn btn-sm btn-primary w-100" id="grSearchBtn">
                            <i class="bi bi-search me-1"></i>Search
                        </button>
                    </div>
                </div>
                {{-- Results --}}
                <div class="table-responsive" style="max-height:320px; overflow-y:auto;">
                    <table class="table table-hover table-sm align-middle mb-0">
                        <thead class="table-light sticky-top">
                            <tr>
                                <th class="ps-2" style="width:100px">Code</th>
                                <th style="width:90px">Operation</th>
                                <th>Description</th>
                                <th style="width:60px">Unit</th>
                                <th>Prices</th>
                                <th style="width:90px">Qty</th>
                                <th style="width:70px">Labor Rate</th>
                                <th style="width:80px"></th>
                            </tr>
                        </thead>
                        <tbody id="grResultBody">
                            <tr><td colspan="8" class="text-center text-muted py-4">Search for tariff items above.</td></tr>
                        </tbody>
                    </table>
                </div>
                {{-- Rate result --}}
                <div id="grRateResult" class="d-none mt-3 p-3 border rounded bg-light">
                    <div class="row g-2 small">
                        <div class="col-md-2"><div class="text-muted">Labor Hours</div><div class="fw-bold" id="grLaborHrs">-</div></div>
                        <div class="col-md-2"><div class="text-muted">Labor Amount</div><div class="fw-bold" id="grLaborAmt">-</div></div>
                        <div class="col-md-2"><div class="text-muted">Material Cost</div><div class="fw-bold" id="grMaterialAmt">-</div></div>
                        <div class="col-md-2"><div class="text-muted">Total</div><div class="fw-bold text-success fs-6" id="grTotal">-</div></div>
                        <div class="col-md-4 d-flex align-items-end">
                            <button type="button" class="btn btn-sm btn-success w-100" id="grApplyBtn">
                                <i class="bi bi-check-circle me-1"></i>Apply Rate to New Line
                            </button>
                        </div>
                    </div>
                    <div id="grFxNote" class="d-none mt-2" style="font-size:.72rem;color:#6c757d;"></div>
                    <div id="grRateWarning" class="d-none alert alert-warning py-2 px-2 mt-2 mb-0 small">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <span id="grRateWarningText"></span>
                        Add the line by hand with its own price, or
                        <a href="{{ route('masters.mr-tariff.index') }}" target="_blank">update the MR tariff &rarr;</a>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<script>
(function () {
    // ── Exchange rate auto-fetch ───────────────────────────────────────────
    const EXCH_RATE_URL      = '{{ route("estimates.exchange-rate") }}';
    const DEFAULT_CURRENCY   = '{{ $defaultCurrency }}';

    async function fetchEstimateExchangeRate() {
        const currency = document.getElementById('estimateCurrency')?.value || 'USD';
        const date     = document.getElementById('estimateDate')?.value || '{{ date("Y-m-d") }}';
        const note     = document.getElementById('estRateNote');
        const spinner  = document.getElementById('estRateSpinner');
        const input    = document.getElementById('estimateExchangeRate');
        const prefix   = document.getElementById('estRatePrefix');
        const suffix   = document.getElementById('estRateSuffix');
        const label    = document.getElementById('estRateLabel');
        const group    = document.getElementById('exchangeRateGroup');

        if (currency === 'USD') {
            if (input)  { input.value = '1.0000'; input.readOnly = true; }
            if (label)  label.textContent = 'No conversion (USD tariff)';
            if (prefix) prefix.textContent = '';
            if (suffix) suffix.textContent = '';
            if (note)   note.innerHTML = '<span class="text-muted">Estimate is in USD - same as tariff currency, no conversion applied.</span>';
            return;
        }

        if (input)  input.readOnly = false;
        if (label)  label.textContent = `1 USD = ? ${currency}`;
        if (prefix) prefix.textContent = '1 USD =';
        if (suffix) suffix.textContent = currency;

        if (!date) return;
        if (spinner) spinner.classList.remove('d-none');

        try {
            const res  = await fetch(`${EXCH_RATE_URL}?currency=USD&target=${encodeURIComponent(currency)}&date=${encodeURIComponent(date)}`);
            const data = await res.json();
            if (data.found && data.rate) {
                if (input) input.value = parseFloat(data.rate).toFixed(4);
                if (note)  note.innerHTML = `<span class="text-success"><i class="bi bi-check-circle me-1"></i>Rate auto-loaded: 1 USD = ${parseFloat(data.rate).toFixed(4)} ${currency}</span>`;
            } else {
                if (note)  note.innerHTML = `<span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>No rate found for ${date} - please enter manually or add in Exchange Rate master</span>`;
            }
        } catch (_) {
            if (note) note.innerHTML = '<span class="text-danger">Failed to fetch rate</span>';
        } finally {
            if (spinner) spinner.classList.add('d-none');
        }
    }

    // ── Live currency / exchange-rate reconversion ───────────────────────────
    // Tariffs are in USD; on-screen amounts are held in the estimate currency at
    // `appliedFactor` (1.0 for USD, else the USD→currency rate). When the user
    // switches currency or edits the rate, rescale every line so the totals move
    // to the new currency instead of silently keeping USD magnitudes.
    function estFactor() {
        const cur  = document.getElementById('estimateCurrency')?.value || 'USD';
        const rate = parseFloat(document.getElementById('estimateExchangeRate')?.value) || 0;
        return cur === 'USD' ? 1.0 : (rate > 0 ? rate : 1.0);
    }
    let appliedFactor = estFactor();

    function scaleField(el, ratio, dp) {
        if (!el) return;
        el.value = ((parseFloat(el.value) || 0) * ratio).toFixed(dp);
    }

    function reconvertLines(ratio) {
        if (!isFinite(ratio) || ratio <= 0 || ratio === 1) return;
        document.querySelectorAll('.estimate-line').forEach(row => {
            const bdRow = row.nextElementSibling;
            const hasBd = bdRow && bdRow.classList.contains('bd-row');
            const laborAmt = parseFloat(row.querySelector('[name$="[labor_amount]"]')?.value) || 0;
            const matAmt   = parseFloat(row.querySelector('[name$="[material_amount]"]')?.value) || 0;
            const ancAmt   = parseFloat(row.querySelector('[name$="[ancillary_amount]"]')?.value) || 0;
            if (hasBd && (laborAmt + matAmt + ancAmt) > 0) {
                // Breakdown-driven price: rescale the cost components, then re-derive.
                scaleField(bdRow.querySelector('.bd-labor-rate'),    ratio, 2);
                scaleField(bdRow.querySelector('.bd-material-amt'),  ratio, 2);
                scaleField(bdRow.querySelector('.bd-ancillary-amt'), ratio, 2);
                scaleField(bdRow.querySelector('.bd-material-rate'), ratio, 2);
                syncBreakdown(bdRow, null);
            } else {
                // Manual / flat-price line.
                scaleField(row.querySelector('.unit-price'), ratio, 4);
            }
        });
        recalculate();
    }

    function applyCurrencyRate() {
        const nf = estFactor();
        if (appliedFactor > 0 && nf !== appliedFactor) {
            reconvertLines(nf / appliedFactor);
        }
        appliedFactor = nf;
        document.getElementById('currencyChangedWarn')?.classList.add('d-none');
    }

    document.getElementById('estimateCurrency')?.addEventListener('change', async function () {
        await fetchEstimateExchangeRate();
        applyCurrencyRate();
    });
    // Live reconvert while typing the rate (keyup), not only on blur. Snapshot the
    // line amounts on focus, then rescale from that stable snapshot on every input
    // so intermediate digits (30 → 305) don't compound.
    (function () {
        const rateEl = document.getElementById('estimateExchangeRate');
        if (!rateEl) return;
        let snap = null;

        function capture() {
            const rows = [];
            document.querySelectorAll('.estimate-line').forEach(row => {
                const bdRow = row.nextElementSibling;
                const hasBd = bdRow && bdRow.classList.contains('bd-row');
                const laborAmt = parseFloat(row.querySelector('[name$="[labor_amount]"]')?.value) || 0;
                const matAmt   = parseFloat(row.querySelector('[name$="[material_amount]"]')?.value) || 0;
                const ancAmt   = parseFloat(row.querySelector('[name$="[ancillary_amount]"]')?.value) || 0;
                if (hasBd && (laborAmt + matAmt + ancAmt) > 0) {
                    rows.push({ row, bdRow, type: 'bd',
                        laborRate: parseFloat(bdRow.querySelector('.bd-labor-rate')?.value) || 0,
                        matAmt:    parseFloat(bdRow.querySelector('.bd-material-amt')?.value) || 0,
                        ancAmt:    parseFloat(bdRow.querySelector('.bd-ancillary-amt')?.value) || 0,
                        matRate:   parseFloat(bdRow.querySelector('.bd-material-rate')?.value) || 0 });
                } else {
                    rows.push({ row, type: 'flat', unit: parseFloat(row.querySelector('.unit-price')?.value) || 0 });
                }
            });
            return { factor: estFactor(), rows };
        }

        function applyScaled(ratio) {
            if (!snap || !isFinite(ratio) || ratio <= 0) return;
            snap.rows.forEach(r => {
                if (r.type === 'bd') {
                    r.bdRow.querySelector('.bd-labor-rate').value    = (r.laborRate * ratio).toFixed(2);
                    r.bdRow.querySelector('.bd-material-amt').value  = (r.matAmt * ratio).toFixed(2);
                    r.bdRow.querySelector('.bd-ancillary-amt').value = (r.ancAmt * ratio).toFixed(2);
                    const mr = r.bdRow.querySelector('.bd-material-rate'); if (mr) mr.value = (r.matRate * ratio).toFixed(2);
                    syncBreakdown(r.bdRow, null);
                } else {
                    r.row.querySelector('.unit-price').value = (r.unit * ratio).toFixed(4);
                }
            });
            recalculate();
        }

        rateEl.addEventListener('focus', () => { snap = capture(); });
        rateEl.addEventListener('input', () => {
            if ((document.getElementById('estimateCurrency')?.value || 'USD') === 'USD') return;
            if (rateEl.value.trim() === '') return;          // don't collapse while the field is empty
            if (!snap) snap = capture();
            const nf = estFactor();
            if (!(nf > 0) || !(snap.factor > 0)) return;
            applyScaled(nf / snap.factor);
            appliedFactor = nf;
        });
        rateEl.addEventListener('blur', () => {
            // Don't settle on an empty/zero rate — that would collapse all amounts.
            if (rateEl.value.trim() !== '' && estFactor() > 0) applyCurrencyRate();
            snap = null;
        });
    })();
    document.getElementById('estimateDate')?.addEventListener('change', async function () {
        const currency = document.getElementById('estimateCurrency')?.value || 'USD';
        if (currency !== 'USD') {
            await fetchEstimateExchangeRate();
            applyCurrencyRate();
        }
    });

    // Block submit of a foreign-currency estimate with no real conversion rate
    // (1.0 = no conversion) so the line amounts can't be persisted in USD under a
    // foreign label. Mirrors the server-side StoreEstimateRequest guard, but here
    // it prevents a round-trip that would drop the JS-built line items.
    document.getElementById('estimateForm')?.addEventListener('submit', function (e) {
        const cur  = document.getElementById('estimateCurrency')?.value || 'USD';
        const rate = parseFloat(document.getElementById('estimateExchangeRate')?.value) || 0;
        if (cur !== 'USD' && (rate <= 0 || Math.abs(rate - 1.0) < 1e-7)) {
            e.preventDefault();
            const note = document.getElementById('estRateNote');
            if (note) note.innerHTML = `<span class="text-danger"><i class="bi bi-exclamation-triangle me-1"></i>Enter the USD → ${cur} exchange rate before saving - a rate of 1.0 means no conversion.</span>`;
            const input = document.getElementById('estimateExchangeRate');
            input?.focus();
            input?.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    });
    // On first load, ensure UI reflects the default currency
    (function initExchangeRateUI() {
        const currency = document.getElementById('estimateCurrency')?.value || 'USD';
        const input    = document.getElementById('estimateExchangeRate');
        const prefix   = document.getElementById('estRatePrefix');
        const suffix   = document.getElementById('estRateSuffix');
        const label    = document.getElementById('estRateLabel');
        if (currency === 'USD') {
            if (input)  input.readOnly = true;
            if (label)  label.textContent = 'No conversion (USD tariff)';
            if (prefix) prefix.textContent = '';
            if (suffix) suffix.textContent = '';
        } else {
            if (label)  label.textContent = `1 USD = ? ${currency}`;
            if (prefix) prefix.textContent = '1 USD =';
            if (suffix) suffix.textContent = currency;
        }
    })();

    // ── Yard dimension UOM (from system settings) ──────────────────────────
    // How a quantity is measured (App\Support\MeasureUnit): nos | lft | inches | sqft.
    const MEASURE_SHORT = @json(\App\Support\MeasureUnit::SHORT);
    function measureShort(u) { return MEASURE_SHORT[u || 'nos'] || String(u || '').toUpperCase(); }

    // ── Equipment Type badges ──────────────────────────────────────────────
    const eqtSel    = document.getElementById('eqtSelect');
    const eqtSize   = document.getElementById('eqtSize');
    const eqtType   = document.getElementById('eqtTypeCode');
    const sizeBadge = document.getElementById('eqtSizeBadge');
    const typeBadge = document.getElementById('eqtTypeBadge');

    function applyEqt(opt) {
        if (!opt?.value) {
            eqtSize.value = eqtType.value = '';
            sizeBadge.classList.add('d-none');
            typeBadge.classList.add('d-none');
            return;
        }
        const isReefer = ['RF', 'RH'].includes(opt.dataset.type);
        eqtSize.value = opt.dataset.size;
        eqtType.value = opt.dataset.type;
        sizeBadge.textContent = opt.dataset.size + "'";
        typeBadge.textContent = opt.dataset.type;
        typeBadge.className = 'badge text-nowrap' + (isReefer ? ' badge-reefer' : ' bg-info-subtle text-info');
        sizeBadge.classList.remove('d-none');
        typeBadge.classList.remove('d-none');
    }

    // eqtSelect is a select2 (s2-code) — bind via jQuery so select2 changes fire.
    $(eqtSel).on('change', () => applyEqt(eqtSel.selectedOptions[0]));
    if (eqtSel.value) applyEqt(eqtSel.selectedOptions[0]);

    // ── Line counter ───────────────────────────────────────────────────────
    let lineIdx = 0;

    const REPAIR_TYPES = [
        ['replace',        'Replace'],
        ['repair',         'Repair'],
        ['weld',           'Weld'],
        ['straighten',     'Straighten'],
        ['clean_and_treat','Clean & Treat'],
        ['paint',          'Paint'],
    ];

    function repairTypeOptions(selected) {
        return REPAIR_TYPES.map(([val, label]) =>
            `<option value="${val}"${val === selected ? ' selected' : ''}>${label}</option>`
        ).join('');
    }

    // MR component code options
    const mrCmpCodeOpts = @json($mrComponentCodes->map(fn($c) => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));

    // Charge code options — embed tax1/tax2 rates for cascade calculation
    @php
    $chargeCodeJson = $chargeCodes->map(fn($c) => [
        'id'          => $c->id,
        'code'        => $c->code,
        'description' => $c->description,
        'tax1_rate'   => $c->taxCode?->tax1_rate ?? 0,
        'tax2_rate'   => $c->taxCode?->tax2_rate ?? 0,
        'tax_code_id' => $c->tax_code_id,
    ]);
    @endphp
    const chargeCodeOpts = @json($chargeCodeJson);

    // Tax code options
    @php
    $taxCodeJson = $taxCodes->map(fn($tc) => [
        'id'        => $tc->id,
        'code'      => $tc->code,
        'tax1_rate' => $tc->tax1_rate,
        'tax2_rate' => $tc->tax2_rate,
    ]);
    @endphp
    const taxCodeOpts = @json($taxCodeJson);

    function esc(str) {
        return String(str).replace(/&/g,'&amp;').replace(/"/g,'&quot;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
    }

    function buildCodeSelect(name, options, selectedId) {
        let html = `<select name="${name}" class="form-select form-select-sm mb-1 s2 s2-code"><option value="">- any -</option>`;
        options.forEach(o => {
            html += `<option value="${o.id}" data-code="${esc(o.code)}" data-name="${esc(o.name)}"${o.id == selectedId ? ' selected' : ''}>${esc(o.code)} - ${esc(o.name)}</option>`;
        });
        return html + '</select>';
    }

    function buildChargeCodeSelect(name, selectedId) {
        let opts = '<option value="">- none -</option>';
        chargeCodeOpts.forEach(c => {
            opts += `<option value="${c.id}" data-code="${esc(c.code)}" data-name="${esc(c.description)}" data-tax1-rate="${c.tax1_rate}" data-tax2-rate="${c.tax2_rate}" data-tax-code-id="${c.tax_code_id ?? ''}"${c.id == selectedId ? ' selected' : ''}>${esc(c.code)} - ${esc(c.description)}</option>`;
        });
        return `<select name="${name}" class="form-select form-select-sm charge-code-sel s2 s2-code">${opts}</select>`;
    }

    function buildTaxCodeSelect(name, selectedId) {
        let opts = '<option value="">- none -</option>';
        taxCodeOpts.forEach(tc => {
            const fullLabel = `${tc.code} (SSCL ${tc.tax1_rate}% + VAT ${tc.tax2_rate}%)`;
            opts += `<option value="${tc.id}" data-code="${esc(tc.code)}" data-name="${esc(fullLabel)}" data-tax1-rate="${tc.tax1_rate}" data-tax2-rate="${tc.tax2_rate}" title="${esc(fullLabel)}"${tc.id == selectedId ? ' selected' : ''}>${esc(tc.code)}</option>`;
        });
        return `<select name="${name}" class="form-select form-select-sm tax-code-sel s2 s2-code">${opts}</select>`;
    }

    function initLineSelects(tr) {
        $(tr).find('select.s2').each(function() { window.initS2Code($(this), { width: '100%' }); });
    }

    const resolveUrl = '{{ route("estimates.resolve-charge-code") }}';

    function applyChargeToRow(row, chargeCodeId, taxCodeId) {
        const chargeSel  = row.querySelector('.charge-code-sel');
        const taxCodeSel = row.querySelector('.tax-code-sel');
        if (chargeSel) {
            chargeSel.value = chargeCodeId || '';
            if (typeof $ !== 'undefined') $(chargeSel).trigger('change.select2');
        }
        if (taxCodeSel) {
            taxCodeSel.value = taxCodeId ?? '';
            if (typeof $ !== 'undefined') $(taxCodeSel).trigger('change.select2');
        }
        recalculate();
    }

    function buildRow(data = {}) {
        const i          = lineIdx++;
        const fromDamage = !!data.damage_id;
        const sourceBadge = fromDamage
            ? `<span class="badge bg-warning-subtle text-warning border source-badge" title="Imported from survey damage"><i class="bi bi-clipboard-data"></i></span>`
            : `<span class="badge bg-light text-muted border source-badge" title="Manual entry"><i class="bi bi-pencil"></i></span>`;

        const bdLaborHrs  = parseFloat(data.std_labor_hours  ?? 0);
        const bdLaborRate = parseFloat(data.labor_rate        ?? 0);
        const bdLaborAmt  = parseFloat(data.labor_amount      ?? 0);
        const bdMatAmt    = parseFloat(data.material_amount   ?? 0);
        const bdAncAmt    = parseFloat(data.ancillary_amount  ?? 0);
        const bdTotal     = bdLaborAmt + bdMatAmt + bdAncAmt;

        return `<tr class="estimate-line" data-unit-type="${data._unit_type ?? data.unit_type ?? ''}">
            <td class="ps-2 text-center">${sourceBadge}</td>
            <td class="ps-1">
                ${buildCodeSelect(`line_items[${i}][component_code_id]`, mrCmpCodeOpts, data.component_code_id ?? '')}
                <input type="hidden" name="line_items[${i}][damage_id]"          value="${data.damage_id          ?? ''}">
                <input type="hidden" name="line_items[${i}][mr_tariff_rule_id]"  value="${data.mr_tariff_rule_id  ?? ''}">
                <input type="hidden" name="line_items[${i}][mr_tariff_item_id]"  value="${data.mr_tariff_item_id  ?? ''}">
                <input type="hidden" name="line_items[${i}][measure_unit]"       value="${data.measure_unit || 'nos'}">
                <input type="hidden" name="line_items[${i}][location_code_id]"   value="${data.location_code_id   ?? ''}">
                <input type="hidden" name="line_items[${i}][location_cedex]"     value="${esc(data.location_cedex ?? '')}">
                <input type="hidden" name="line_items[${i}][damage_code_id]"     value="${data.damage_code_id     ?? ''}">
                <input type="hidden" name="line_items[${i}][repair_code_id]"     value="${data.repair_code_id     ?? ''}">
                <input type="hidden" name="line_items[${i}][material_code_id]"   value="${data.material_code_id   ?? ''}">
                <input type="hidden" name="line_items[${i}][cedex_code]"         value="${esc(data.cedex_code     ?? '')}">
                <input type="hidden" name="line_items[${i}][repair_category_id]" value="${data.repair_category_id ?? ''}">
                <input type="hidden" name="line_items[${i}][washing_tariff_id]" value="${data.washing_tariff_id ?? ''}">
                <input type="hidden" name="line_items[${i}][wash_scope]"         value="${data.wash_scope ?? ''}">
                <input type="hidden" name="line_items[${i}][std_labor_hours]"    value="${bdLaborHrs}">
                <input type="hidden" name="line_items[${i}][labor_rate]"         value="${bdLaborRate}">
                <input type="hidden" name="line_items[${i}][labor_amount]"       value="${bdLaborAmt.toFixed(4)}">
                <input type="hidden" name="line_items[${i}][material_qty]"       value="${data.material_qty       ?? 0}">
                <input type="hidden" name="line_items[${i}][material_rate]"      value="${data.material_rate      ?? 0}">
                <input type="hidden" name="line_items[${i}][material_amount]"    value="${bdMatAmt.toFixed(4)}">
                <input type="hidden" name="line_items[${i}][ancillary_amount]"   value="${bdAncAmt.toFixed(4)}">
                ${fromDamage && data.cedex_code ? `<small class="text-muted font-monospace" style="font-size:.68rem;">${esc(data.cedex_code)}</small>` : ''}
            </td>
            <td>
                ${buildChargeCodeSelect(`line_items[${i}][charge_code_id]`, data.charge_code_id ?? '')}
            </td>
            <td>
                <input type="text" name="line_items[${i}][component]" class="form-control form-control-sm comp-desc" placeholder="Description" value="${esc(data.component ?? '')}">
                ${data._unit_note ? `<div class="text-warning small mt-1 unit-note"><i class="bi bi-exclamation-triangle me-1"></i>${esc(data._unit_note)}</div>` : ''}
            </td>
            <td>
                <select name="line_items[${i}][repair_type]" class="form-select form-select-sm">
                    ${repairTypeOptions(data.repair_type ?? 'repair')}
                </select>
            </td>
            <td>
                {{-- The unit sits under the quantity: beside it, it squeezed the number out of sight. --}}
                <input type="number" name="line_items[${i}][qty]"        class="form-control form-control-sm qty"        value="${data.qty       ?? 1}"  min="0.01" step="0.01" style="min-width:64px;">
                <div class="text-muted measure-lbl" style="font-size:.66rem;line-height:1.2;" title="Measured in">${measureShort(data.measure_unit)}</div>
                ${data._survey_qty != null ? `<div class="survey-qty text-muted" style="font-size:.66rem;line-height:1.2;"
                     data-qty="${data._survey_qty}" data-unit="${esc(data._survey_unit || 'nos')}"
                     title="Quantity recorded on the survey">Surveyed ${esc(data._survey_size)}</div>` : ''}
            </td>
            <td>
                <input type="number" name="line_items[${i}][unit_price]" class="form-control form-control-sm unit-price" value="${data.unit_price ?? 0}" min="0"    step="0.01">
            </td>
            <td class="tax-col">
                ${buildTaxCodeSelect(`line_items[${i}][tax_code_id]`, data.tax_code_id ?? '')}
            </td>
            <td class="text-end pe-2 small">
                <div class="fw-semibold line-net">0.00</div>
                <div style="font-size:.68rem; line-height:1.4; color:#6c757d;">
                    <span class="line-sscl-amt"></span>
                    <span class="line-vat-amt"></span>
                </div>
            </td>
            <td class="pe-1 col-act">
                <div class="d-flex flex-column gap-1">
                    <button type="button" class="btn btn-sm btn-outline-secondary btn-breakdown" title="Cost breakdown"><i class="bi bi-sliders2-vertical"></i></button>
                    <button type="button" class="btn btn-sm btn-outline-danger remove-line"><i class="bi bi-trash"></i></button>
                </div>
            </td>
        </tr>
        <tr class="bd-row${bdTotal > 0 ? '' : ' d-none'}">
            <td colspan="10" class="pt-0 pb-2 ps-4 pe-3">
                <div class="rounded border bg-light px-3 py-2 bd-panel">
                    <div class="d-flex flex-wrap align-items-end gap-3 small">
                        <div class="d-flex align-items-end gap-2">
                            <div>
                                <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Labor Hrs</div>
                                <input type="number" class="form-control form-control-sm bd-labor-hrs" value="${bdLaborHrs}" min="0" step="0.25" style="width:65px">
                            </div>
                            <span class="text-muted mb-1" style="font-size:.85rem;">×</span>
                            <div>
                                <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Rate / hr</div>
                                <input type="number" class="form-control form-control-sm bd-labor-rate" value="${bdLaborRate}" min="0" step="0.01" style="width:75px">
                            </div>
                            <span class="text-muted mb-1" style="font-size:.85rem;">=</span>
                            <div>
                                <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Labor Amt</div>
                                <input type="number" class="form-control form-control-sm bd-labor-amt" value="${bdLaborAmt.toFixed(2)}" min="0" step="0.01" style="width:85px">
                            </div>
                        </div>
                        <div class="vr mx-1"></div>
                        <div class="d-flex align-items-end gap-2">
                            <div>
                                <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Material Qty</div>
                                <input type="number" class="form-control form-control-sm bd-material-qty" value="${parseFloat(data.material_qty ?? 0)}" min="0" step="0.01" style="width:70px">
                            </div>
                            <span class="text-muted mb-1" style="font-size:.85rem;">×</span>
                            <div>
                                <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Rate</div>
                                <input type="number" class="form-control form-control-sm bd-material-rate" value="${parseFloat(data.material_rate ?? 0)}" min="0" step="0.01" style="width:75px">
                            </div>
                            <span class="text-muted mb-1" style="font-size:.85rem;">=</span>
                            <div>
                                <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Material Amt</div>
                                <input type="number" class="form-control form-control-sm bd-material-amt" value="${bdMatAmt.toFixed(2)}" min="0" step="0.01" style="width:85px">
                            </div>
                        </div>
                        <div class="vr mx-1"></div>
                        <div>
                            <div class="text-muted" style="font-size:.7rem;white-space:nowrap;">Ancillary Amt</div>
                            <input type="number" class="form-control form-control-sm bd-ancillary-amt" value="${bdAncAmt.toFixed(2)}" min="0" step="0.01" style="width:85px">
                        </div>
                        <div class="ms-auto text-end">
                            <div class="text-muted bd-total-lbl" style="font-size:.7rem;white-space:nowrap;">Total</div>
                            <strong class="bd-total text-primary fs-6">${bdTotal.toFixed(2)}</strong>
                            <div class="text-muted bd-unit" style="font-size:.7rem;white-space:nowrap;"></div>
                        </div>
                    </div>
                </div>
            </td>
        </tr>`;
    }

    function syncBreakdown(bdRow, changedInput) {
        const hrs  = parseFloat(bdRow.querySelector('.bd-labor-hrs').value)  || 0;
        const rate = parseFloat(bdRow.querySelector('.bd-labor-rate').value) || 0;
        if (!changedInput?.classList.contains('bd-labor-amt')) {
            bdRow.querySelector('.bd-labor-amt').value = (hrs * rate).toFixed(2);
        }
        // Material qty x rate fills the amount, as labor does (the amount can still be typed).
        const matQty  = parseFloat(bdRow.querySelector('.bd-material-qty')?.value)  || 0;
        const matRate = parseFloat(bdRow.querySelector('.bd-material-rate')?.value) || 0;
        if (changedInput && (changedInput.classList.contains('bd-material-qty') || changedInput.classList.contains('bd-material-rate'))) {
            bdRow.querySelector('.bd-material-amt').value = (matQty * matRate).toFixed(2);
        }
        const laborAmt = parseFloat(bdRow.querySelector('.bd-labor-amt').value)    || 0;
        const matAmt   = parseFloat(bdRow.querySelector('.bd-material-amt').value)  || 0;
        const ancAmt   = parseFloat(bdRow.querySelector('.bd-ancillary-amt').value) || 0;
        const total    = laborAmt + matAmt + ancAmt;
        bdRow.querySelector('.bd-total').textContent = total.toFixed(2);

        const mainRow = bdRow.previousElementSibling;
        const qty     = parseFloat(mainRow?.querySelector('.qty')?.value) || 1;
        if (mainRow) {
            mainRow.querySelector('.unit-price').value                    = (qty > 0 ? total / qty : total).toFixed(4);
            mainRow.querySelector('[name$="[std_labor_hours]"]').value    = hrs;
            mainRow.querySelector('[name$="[labor_rate]"]').value         = rate;
            mainRow.querySelector('[name$="[labor_amount]"]').value       = laborAmt.toFixed(4);
            mainRow.querySelector('[name$="[material_qty]"]').value       = matQty;
            mainRow.querySelector('[name$="[material_rate]"]').value      = matRate;
            mainRow.querySelector('[name$="[material_amount]"]').value    = matAmt.toFixed(4);
            mainRow.querySelector('[name$="[ancillary_amount]"]').value   = ancAmt.toFixed(4);
        }
        describeTotal(bdRow);
    }

    // "Total for 5 LFT ÷ 5 = 32.80 per LFT" under the breakdown total, and the
    // survey quantity turns amber when the estimate's quantity differs from it.
    function describeTotal(bdRow) {
        const mainRow = bdRow?.previousElementSibling;
        if (!mainRow) return;
        const qty   = parseFloat(mainRow.querySelector('.qty')?.value) || 0;
        const unit  = (mainRow.querySelector('.measure-lbl')?.textContent || '').trim();
        const total = parseFloat(bdRow.querySelector('.bd-total')?.textContent) || 0;
        const lbl   = bdRow.querySelector('.bd-total-lbl');
        const per   = bdRow.querySelector('.bd-unit');
        if (lbl) lbl.textContent = qty ? `Total for ${fmtQty(qty)} ${unit}` : 'Total';
        if (per) per.textContent = qty ? `÷ ${fmtQty(qty)} = ${(total / qty).toFixed(2)} per ${unit}` : '';
        const sq = mainRow.querySelector('.survey-qty');
        if (sq) {
            const same = Math.abs(parseFloat(sq.dataset.qty) - qty) < 0.005 && (sq.dataset.unit || 'nos') === (mainRow.querySelector('[name$="[measure_unit]"]')?.value || 'nos');
            sq.classList.toggle('text-muted', same);
            sq.classList.toggle('text-warning-emphasis', !same);
            sq.classList.toggle('fw-semibold', !same);
            sq.title = same ? 'Quantity recorded on the survey' : 'The estimate quantity differs from the survey';
        }
    }

    function fmtQty(n) { const v = parseFloat(n); return isNaN(v) ? '' : String(+v.toFixed(2)); }

    function insertRow(data = {}) {
        lineItems.insertAdjacentHTML('beforeend', buildRow(data));
        const mainRow = lineItems.lastElementChild.previousElementSibling;
        initLineSelects(mainRow);
        describeTotal(lineItems.lastElementChild);
        return mainRow;
    }

    // ── Totals ─────────────────────────────────────────────────────────────
    const currencyEl = document.querySelector('[name="currency"]');
    function currency() { return currencyEl?.value || 'LKR'; }
    function fmt(n) { return currency() + ' ' + n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function fmtSmall(n) { return n.toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ','); }

    function taxApplicable() {
        return (document.getElementById('taxApplicable')?.value ?? '1') !== '0';
    }

    // A breakdown sets the price, so its unit price cannot be typed over: the
    // two would disagree (the save refuses that). Without one it can be typed.
    function lockUnitPrices() {
        document.querySelectorAll('.estimate-line').forEach(row => {
            const bd = row.nextElementSibling;
            const total = bd?.classList.contains('bd-row') ? parseFloat(bd.querySelector('.bd-total')?.textContent) || 0 : 0;
            const price = row.querySelector('.unit-price');
            if (!price) return;
            price.readOnly = total !== 0;
            price.classList.toggle('bg-light', total !== 0);
            price.title = total !== 0 ? 'Set by the cost breakdown. Change it there.' : '';
        });
    }

    function recalculate() {
        lockUnitPrices();
        let subtotal = 0, ssclTotal = 0, vatTotal = 0;
        let ssclRates = new Set(), vatRates = new Set();
        const taxOn = taxApplicable();

        document.querySelectorAll('.estimate-line').forEach(row => {
            const qty   = parseFloat(row.querySelector('.qty')?.value       || 0);
            const price = parseFloat(row.querySelector('.unit-price')?.value || 0);
            const net   = qty * price;

            const taxSel  = row.querySelector('.tax-code-sel');
            const selOpt  = taxSel?.selectedOptions[0];
            const t1Rate  = taxOn ? parseFloat(selOpt?.dataset.tax1Rate || 0) : 0;
            const t2Rate  = taxOn ? parseFloat(selOpt?.dataset.tax2Rate || 0) : 0;

            const t1 = net * (t1Rate / 100);
            const t2 = (net + t1) * (t2Rate / 100);

            subtotal  += net;
            ssclTotal += t1;
            vatTotal  += t2;

            if (t1Rate > 0) ssclRates.add(t1Rate);
            if (t2Rate > 0) vatRates.add(t2Rate);

            // Per-line breakdown display
            const netEl  = row.querySelector('.line-net');
            const sEl    = row.querySelector('.line-sscl-amt');
            const vEl    = row.querySelector('.line-vat-amt');
            if (netEl) netEl.textContent = fmt(net);
            if (sEl)   sEl.textContent  = t1 > 0 ? '+SSCL ' + fmtSmall(t1) : '';
            if (vEl)   vEl.textContent  = t2 > 0 ? ' +VAT ' + fmtSmall(t2) : '';
        });

        document.getElementById('subtotal').textContent   = fmt(subtotal);
        document.getElementById('totalSscl').textContent  = fmt(ssclTotal);
        document.getElementById('totalVat').textContent   = fmt(vatTotal);
        document.getElementById('grandTotal').textContent  = fmt(subtotal + ssclTotal + vatTotal);

        // Show rate hints in tfoot labels
        const ssclRateLabel = ssclRates.size === 1 ? `(${[...ssclRates][0]}%)` : '';
        const vatRateLabel  = vatRates.size  === 1 ? `(${[...vatRates][0]}%)`  : '';
        document.getElementById('ssclPctDisplay').textContent = ssclRateLabel;
        document.getElementById('vatPctDisplay').textContent  = vatRateLabel;

        syncTaxVisibility();
    }

    // Show the tax code column + SSCL/VAT total rows only when tax is applicable.
    function syncTaxVisibility() {
        const show = taxApplicable();
        document.querySelectorAll('.tax-col, .tax-row').forEach(el => el.classList.toggle('d-none', !show));
        // Keep the totals label colspan in step with the visible column count, so
        // hiding the Tax Code column doesn't leave the charges footer misaligned.
        document.querySelectorAll('#lineTable .sum-span').forEach(el => { el.colSpan = show ? 8 : 7; });
    }
    document.getElementById('taxApplicable')?.addEventListener('change', recalculate);

    // ── Component code: auto-fill description + AJAX resolve charge/tax ──
    // ── Charge code: auto-set matching tax code ───────────────────────────
    document.getElementById('lineItems').addEventListener('change', function (e) {
        const sel = e.target;
        const row = sel.closest('tr');
        if (!row) return;

        if (sel.name?.includes('[component_code_id]')) {
            const descInput = row.querySelector('.comp-desc');
            if (descInput && !descInput.value.trim()) {
                const opt = mrCmpCodeOpts.find(o => o.id == sel.value);
                if (opt) descInput.value = opt.name;
            }
            if (sel.value) {
                const repairCodeId = row.querySelector('[name*="[repair_code_id]"]')?.value || '';
                const url = resolveUrl + '?component_code_id=' + sel.value + (repairCodeId ? '&repair_code_id=' + repairCodeId : '');
                fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                    .then(r => r.json())
                    .then(data => {
                        if (data.found) {
                            applyChargeToRow(row, data.charge_code_id, data.tax_code_id);
                        }
                    })
                    .catch(() => {});
            }
        }

        if (sel.classList.contains('charge-code-sel')) {
            const opt = sel.selectedOptions[0];
            applyChargeToRow(row, opt?.value || '', opt?.dataset.taxCodeId || '');
        }

        if (sel.classList.contains('tax-code-sel')) {
            recalculate();
        }
    });

    // ── Add / Remove lines ────────────────────────────────────────────────
    const lineItems = document.getElementById('lineItems');

    document.getElementById('addLine').addEventListener('click', () => {
        insertRow();
        recalculate();
    });

    lineItems.addEventListener('click', e => {
        if (e.target.closest('.btn-breakdown')) {
            const mainRow = e.target.closest('.estimate-line');
            mainRow?.nextElementSibling?.classList.toggle('d-none');
            return;
        }
        if (e.target.closest('.remove-line')) {
            if (document.querySelectorAll('.estimate-line').length > 1) {
                const mainRow = e.target.closest('.estimate-line');
                const bdRow   = mainRow.nextElementSibling;
                if (bdRow?.classList.contains('bd-row')) bdRow.remove();
                mainRow.remove();
                recalculate();
            }
        }
    });

    document.getElementById('lineTable').addEventListener('input', function (e) {
        const bdRow = e.target.closest('.bd-row');
        if (bdRow) {
            syncBreakdown(bdRow, e.target);
        } else if (e.target.classList.contains('qty')) {
            const mainRow = e.target.closest('.estimate-line');
            const sibBd   = mainRow?.nextElementSibling;
            if (sibBd?.classList.contains('bd-row')) {
                const total = parseFloat(sibBd.querySelector('.bd-total')?.textContent) || 0;
                if (total > 0) {
                    mainRow.querySelector('.unit-price').value = (total / (parseFloat(e.target.value) || 1)).toFixed(4);
                }
                describeTotal(sibBd);
            }
        }
        recalculate();
    });

    // ── Import damages ────────────────────────────────────────────────────
    function importDamages(btn) {
        const url   = btn.dataset.url;
        const count = btn.dataset.count;
        if (!url) return;

        const existingRows = document.querySelectorAll('.estimate-line');
        const hasData = Array.from(existingRows).some(row => {
            const price = parseFloat(row.querySelector('.unit-price')?.value || 0);
            const desc  = row.querySelector('.comp-desc')?.value?.trim();
            return price > 0 || (desc && desc.length > 0);
        });
        const doImport = () => {
            btn.disabled = true;
            btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Importing…';

            const eqtId   = document.getElementById('eqtSelect').value;
            const estCur  = document.getElementById('estimateCurrency')?.value || 'USD';
            const estRate = document.getElementById('estimateExchangeRate')?.value || '1.0';
            const params  = new URLSearchParams({ currency: estCur, exchange_rate: estRate });
            if (eqtId) params.set('equipment_type_id', eqtId);
            const fetchUrl = url + '?' + params.toString();

            // Hide the currency-changed warning since we're re-importing with the current rate
            document.getElementById('currencyChangedWarn')?.classList.add('d-none');

            fetch(fetchUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
                .then(r => r.json())
                .then(data => {
                    lineItems.innerHTML = '';
                    lineIdx = 0;
                    data.lines.forEach(line => {
                        insertRow(line);
                    });
                    recalculate();
                    // Imported prices are already in the estimate currency at the
                    // current rate, so re-baseline the applied factor.
                    appliedFactor = estFactor();

                    const alertEl   = document.getElementById('importAlert');
                    const alertText = document.getElementById('importAlertText');
                    const parts = [];
                    if (data.damage_count > 0) {
                        let m = `${data.damage_count} damage(s) imported as line items.`;
                        if (data.tariff_found) {
                            m += ` Prices pre-filled from tariff: <strong>${data.tariff_name}</strong>.`;
                            const noPrice = data.lines.filter(l => !l._washing && !l._tariff_matched).length;
                            if (noPrice > 0) m += ` <span class="text-warning">${noPrice} line(s) could not be priced from the tariff (the reason is under each one) - unit price set to 0.</span>`;
                            if (data.default_labour_rate) m += ' <span class="text-warning">The labour rate is a default, not yet confirmed.</span>';
                        } else {
                            m += ' <span class="text-warning">No active M&R tariff found - unit prices set to 0. Please fill them in manually.</span>';
                        }
                        parts.push(m);
                    }
                    if (data.washing_count > 0) {
                        let w = `${data.washing_count} washing line(s) added from the survey.`;
                        const noWash = data.lines.filter(l => l._washing && !l._tariff_matched).length;
                        if (noWash > 0) w += ` <span class="text-warning">${noWash} had no washing rate - unit price set to 0.</span>`;
                        parts.push(w);
                    }
                    if (data.already_approved > 0) {
                        parts.push(`${data.already_approved} item(s) already approved on another estimate were left out.`);
                    }
                    alertText.innerHTML = parts.length ? parts.join(' ') : 'Nothing to import from this survey.';
                    alertEl.classList.remove('d-none');

                    btn.disabled = false;
                    const wash    = btn.dataset.wash === '1';
                    const relabel = count > 0
                        ? `Reimport ${count} Damage(s)` + (wash ? ' + Washing' : '')
                        : 'Reimport Washing from Survey';
                    btn.innerHTML = `<i class="bi bi-check-circle me-1"></i>${relabel}`;
                })
                .catch(() => {
                    btn.disabled = false;
                    btn.innerHTML = `<i class="bi bi-download me-1"></i>${count > 0 ? `Import ${count} Damage(s) as Lines` : 'Import Washing from Survey'}`;
                    showToast('Failed to import from survey. Please try again.', 'danger');
                });
        };

        if (hasData) {
            confirmAction(
                `This will replace all ${existingRows.length} existing line item(s). Continue?`,
                doImport,
                { title: 'Import Damages', confirmClass: 'btn-warning', confirmLabel: 'Replace & Import' }
            );
        } else {
            doImport();
        }
    }   // end importDamages

    document.getElementById('importDamagesBtn')?.addEventListener('click', function () { importDamages(this); });
    document.getElementById('importDamagesSideBtn')?.addEventListener('click', function () {
        const mainBtn = document.getElementById('importDamagesBtn');
        if (mainBtn) { importDamages(mainBtn); } else { importDamages(this); }
    });

    // ── Initialise with one blank row (inside jQuery ready to guarantee Select2 is loaded) ──
    $(function () {
        if (lineItems.children.length === 0) {
            insertRow();
            recalculate();
        }
        // Reflect the tax-applicable default (e.g. tax-exempt customer) at load.
        syncTaxVisibility();
    });

    // ── Add Washing picker ──────────────────────────────────────────────────
    (function () {
        const WASHING_URL = '{{ route("estimates.washing-lookup") }}';
        const resultEl = document.getElementById('washResult');
        const addBtn   = document.getElementById('washAddBtn');
        let   resolved = {};

        function ctx() {
            return {
                customer_id:   document.querySelector('[name="customer_id"]')?.value || '',
                size:          document.getElementById('eqtSize')?.value || '',
                currency:      document.getElementById('estimateCurrency')?.value || 'USD',
                exchange_rate: document.getElementById('estimateExchangeRate')?.value || '1',
                date:          document.getElementById('estimateDate')?.value || '',
                wash_type:     document.getElementById('washType')?.value || 'standard',
            };
        }

        async function fetchRates() {
            const c = ctx();
            resultEl.innerHTML = '<div class="text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Loading…</div>';
            addBtn.disabled = true;
            try {
                const res  = await fetch(WASHING_URL + '?' + new URLSearchParams(c).toString(), { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                resolved   = await res.json();
                renderRows(resolved, c.currency);
            } catch (_) {
                resultEl.innerHTML = '<div class="text-danger">Failed to load washing rates.</div>';
            }
        }

        function renderRows(data, cur) {
            let html = '';
            ['internal', 'external'].forEach(scope => {
                const r = data[scope];
                const title = scope === 'internal' ? 'Internal Wash' : 'External Wash';
                if (r && r.found) {
                    html += `<div class="border rounded px-2 py-1 mb-1 d-flex align-items-center justify-content-between">
                        <div class="form-check mb-0">
                            <input class="form-check-input wash-pick" type="checkbox" value="${scope}" id="wash_${scope}" checked>
                            <label class="form-check-label" for="wash_${scope}"><strong>${title}</strong> <span class="text-muted">${r.label}</span></label>
                        </div>
                        <span class="fw-semibold">${cur} ${Number(r.unit_price).toFixed(2)}</span>
                    </div>`;
                } else {
                    html += `<div class="border rounded px-2 py-1 mb-1 text-muted d-flex justify-content-between"><span>${title}</span><span class="small">No rate configured</span></div>`;
                }
            });
            const anyFound = !!(data.internal?.found || data.external?.found);
            if (!anyFound) html += '<div class="small text-warning mt-1"><i class="bi bi-exclamation-triangle me-1"></i>No washing rates for this container. Add them under Masters → Tariffs → Washing.</div>';
            resultEl.innerHTML = html;
            addBtn.disabled = !anyFound;
        }

        function addSelected() {
            Array.from(document.querySelectorAll('.wash-pick:checked')).forEach(el => {
                const r = resolved[el.value];
                if (!r || !r.found) return;
                insertRow({
                    component:         r.label,
                    repair_type:       'clean_and_treat',
                    qty:               1,
                    unit_price:        r.unit_price,
                    charge_code_id:    r.charge_code_id,
                    tax_code_id:       r.tax_code_id,
                    washing_tariff_id: r.washing_tariff_id,
                    wash_scope:        r.wash_scope,
                });
            });
            recalculate();
            // Washing prices already include the current factor.
            appliedFactor = estFactor();
            bootstrap.Modal.getInstance(document.getElementById('washingModal'))?.hide();
        }

        document.getElementById('washFetchBtn')?.addEventListener('click', fetchRates);
        addBtn?.addEventListener('click', addSelected);
    })();

    // ── Get Rate Modal ────────────────────────────────────────────────────────
    (function () {
        const searchBtn  = document.getElementById('grSearchBtn');
        const resultBody = document.getElementById('grResultBody');
        const rateResult = document.getElementById('grRateResult');
        const applyBtn   = document.getElementById('grApplyBtn');
        let   selectedItem = null;
        let   selectedRate = null;

        // Returns the USD→estimate-currency factor (1.0 when estimate is in USD).
        function grFxFactor() {
            const cur  = document.getElementById('estimateCurrency')?.value || 'USD';
            const rate = parseFloat(document.getElementById('estimateExchangeRate')?.value) || 1.0;
            return cur !== 'USD' ? rate : 1.0;
        }

        // Update the currency badge and show/hide the FX note.
        function grUpdateCurrencyUI() {
            const cur  = document.getElementById('estimateCurrency')?.value || 'USD';
            const rate = parseFloat(document.getElementById('estimateExchangeRate')?.value) || 1.0;
            const badge = document.getElementById('grCurrencyBadge');
            const note  = document.getElementById('grFxNote');
            if (badge) {
                badge.textContent = cur;
                badge.classList.toggle('d-none', false);
            }
            if (note) {
                if (cur !== 'USD' && rate !== 1.0) {
                    note.innerHTML = `<i class="bi bi-info-circle me-1"></i>Tariff rates are in USD. Amounts above are converted at <strong>1 USD = ${rate.toFixed(4)} ${cur}</strong>.`;
                    note.classList.remove('d-none');
                } else {
                    note.classList.add('d-none');
                }
            }
        }

        // Refresh the badge whenever the modal opens.
        document.getElementById('getRateModal')?.addEventListener('show.bs.modal', grUpdateCurrencyUI);
        const opColors = {
            straight:'info', insert:'success', section:'warning',
            replace:'danger', weld:'secondary', remove:'dark',
            paint:'primary', resecure:'info', free:'secondary'
        };

        function fetchItems() {
            const q  = document.getElementById('grSearchQ').value;
            const op = document.getElementById('grOpFilter').value;
            const ut = document.getElementById('grUnitFilter').value;
            const params = new URLSearchParams();
            if (q)  params.set('q', q);
            if (op) params.set('operation_type', op);
            if (ut) params.set('unit_type', ut);
            const forCustomer = document.querySelector('[name="customer_id"]')?.value;
            if (forCustomer) params.set('customer_id', forCustomer);

            resultBody.innerHTML = '<tr><td colspan="8" class="text-center py-3"><div class="spinner-border spinner-border-sm"></div></td></tr>';
            rateResult.classList.add('d-none');

            fetch('{{ route("masters.mr-tariff.item-search") }}?' + params)
                .then(r => r.json())
                .then(data => renderItems(data.items, data.labour_rate))
                .catch(() => { resultBody.innerHTML = '<tr><td colspan="8" class="text-danger text-center py-3">Failed to load items.</td></tr>'; });
        }

        // Quantity in the tariff item's own unit (App\Support\MeasureUnit):
        // whole pieces, half inches, hundredths of a foot or square foot.
        function dimQtyCell(unitType) {
            const step = unitType === 'nos' || unitType === 'lift' ? '1' : (unitType === 'inches' ? '0.5' : '0.01');
            return `<div class="d-flex align-items-center gap-1" onclick="event.stopPropagation()">
                ${unitType === 'nos' || unitType === 'lift' ? '' : `<input type="number" class="form-control form-control-sm gr-repeats" value="1" min="1" step="1" style="width:50px" title="How many of this size"><span class="text-muted">×</span>`}
                <input type="number" class="form-control form-control-sm gr-qty" value="1" min="${step}" step="${step}" style="width:70px">
                <span class="text-muted small">${measureShort(unitType)}</span>
            </div>`;
        }

        function renderItems(items, labourRate) {
            if (!items.length) {
                resultBody.innerHTML = '<tr><td colspan="8" class="text-center text-muted py-4">No items found.</td></tr>';
                return;
            }
            resultBody.innerHTML = items.map(item => {
                const color = opColors[item.operation_type] || 'secondary';
                return `<tr data-item-id="${item.id}" data-item-unit="${item.unit_type}" data-item-desc="${esc(item.description)}" style="cursor:pointer;">
                    <td class="ps-2 font-monospace small">${esc(item.tariff_code || '-')}</td>
                    <td><span class="badge bg-${color}-subtle text-${color} border text-uppercase small">${item.operation_type}</span></td>
                    <td class="small">${esc(item.description)}</td>
                    <td class="small text-muted">${measureShort(item.unit_type)}</td>
                    <td class="small text-muted">${esc(item.prices)}</td>
                    <td>${dimQtyCell(item.unit_type)}</td>
                    <td><input type="number" class="form-control form-control-sm gr-labor-rate" value="${item.flat ? '' : (labourRate ?? '')}" min="0" step="0.01" style="width:65px" placeholder="${item.flat ? 'Flat' : 'Not set'}" ${item.flat ? 'disabled' : ''} onclick="event.stopPropagation()"></td>
                    <td><button type="button" class="btn btn-xs btn-outline-success gr-calc-btn" onclick="event.stopPropagation()">
                        <i class="bi bi-calculator"></i> Calc
                    </button></td>
                </tr>`;
            }).join('');

            resultBody.querySelectorAll('.gr-calc-btn').forEach(btn => {
                btn.addEventListener('click', function () {
                    const row       = this.closest('tr');
                    const itemId    = row.dataset.itemId;
                    const qty       = parseFloat(row.querySelector('.gr-qty').value) || 1;
                    const laborRate = parseFloat(row.querySelector('.gr-labor-rate').value) || 0;
                    const repeats   = parseInt(row.querySelector('.gr-repeats')?.value, 10) || 1;
                    const custId    = document.querySelector('[name="customer_id"]')?.value || '';

                    const params = new URLSearchParams({ item_id: itemId, qty, repeats, labor_rate: laborRate });
                    if (custId) params.set('customer_id', custId);

                    fetch('{{ route("masters.mr-tariff.rate-lookup") }}?' + params)
                        .then(async r => { const d = await r.json(); if (!r.ok) throw new Error(d.message); return d; })
                        .then(result => {
                            selectedItem = {
                                id: itemId, desc: row.dataset.itemDesc,
                                unit: row.dataset.itemUnit, qty: +(qty * repeats).toFixed(2), laborRate: result.labor_rate,
                            };
                            selectedRate = result;
                            const fx = grFxFactor();
                            document.getElementById('grLaborHrs').textContent    = result.labor_hours.toFixed(3) + ' hrs';
                            document.getElementById('grLaborAmt').textContent    = (result.labor_amount  * fx).toFixed(2);
                            document.getElementById('grMaterialAmt').textContent = (result.material_cost * fx).toFixed(2);
                            document.getElementById('grTotal').textContent       = (result.total         * fx).toFixed(2);
                            grUpdateCurrencyUI();

                            // Non-blocking warning when the MR tariff yields no usable rate
                            const warnBox = document.getElementById('grRateWarning');
                            if (result.rate_missing) {
                                document.getElementById('grRateWarningText').textContent =
                                    (result.rate_missing_reason || 'No tariff rate found for this item.') + ' ';
                                warnBox.classList.remove('d-none');
                            } else {
                                warnBox.classList.add('d-none');
                            }

                            applyBtn.disabled = !!result.rate_missing;
                            rateResult.classList.remove('d-none');
                        })
                        .catch(e => alert(e.message || 'Rate lookup failed.'));
                });
            });
        }

        searchBtn.addEventListener('click', fetchItems);
        document.getElementById('grSearchQ').addEventListener('keydown', e => { if (e.key === 'Enter') fetchItems(); });

        applyBtn.addEventListener('click', function () {
            if (!selectedItem || !selectedRate) return;
            const fx = grFxFactor();
            // The slab total is for the whole quantity: the line's unit price is
            // total ÷ qty, so qty × unit price comes back to that total (it used
            // to store the total as the unit price and charge it qty times over).
            const qty = selectedItem.qty > 0 ? selectedItem.qty : 1;
            const tr = insertRow({
                component:         selectedItem.desc,
                mr_tariff_item_id: selectedItem.id,
                unit_price:        (selectedRate.total * fx / qty).toFixed(4),
                qty:               qty,
                measure_unit:      selectedItem.unit || 'nos',
                std_labor_hours:   selectedRate.labor_hours,
                labor_rate:        selectedItem.laborRate      * fx,
                labor_amount:      selectedRate.labor_amount   * fx,
                material_qty:      selectedRate.material_cost > 0 ? 1 : 0,
                material_rate:     selectedRate.material_cost  * fx,
                material_amount:   selectedRate.material_cost  * fx,
                unit_type:         selectedItem.unit ?? '',
            });
            recalculate();
            bootstrap.Modal.getInstance(document.getElementById('getRateModal'))?.hide();
            tr.style.backgroundColor = '#d1fae5';
            setTimeout(() => { tr.style.backgroundColor = ''; }, 1400);
        });
    })();
})();
</script>
@endpush
