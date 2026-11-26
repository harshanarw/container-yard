@extends('layouts.app')
{{-- M&R Settings: damage severity on/off (block form; the one-line form clashes with later PHP blocks in this view). --}}
@php $mrSev = \App\Support\MrSettings::showSeverity(); @endphp

@section('title', 'New Container Survey')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('surveys.index') }}">Container Surveys</a></li>
    <li class="breadcrumb-item active">New Survey</li>
@endsection

@push('styles')
<style>
    #photoDropZone { border-style: dashed !important; }
    #photoDropZone:hover { background: #f0f4ff; border-color: #2196F3 !important; }
    .photo-card { transition: transform .15s; }
    .photo-card:hover { transform: translateY(-2px); }
    /* Dimension ft/in inputs — hide browser spinner arrows so labels fit */
    .dim-no-spin::-webkit-inner-spin-button,
    .dim-no-spin::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
    .dim-no-spin { -moz-appearance: textfield; appearance: textfield; }
    .dim-unit-lbl { font-size: .72rem; color: #6c757d; }
    .dim-axis-lbl { font-size: .72rem; font-weight: 700; color: #0d6efd; min-width: 10px; }
    @include('surveys._codes_css')
</style>
@endpush

@section('content')

<div class="page-header">
    <h4><i class="bi bi-card-checklist me-2 text-primary"></i>New Container Survey</h4>
    <p class="text-muted mb-0 small">Record container inspection details and damage findings</p>
</div>

<form method="POST" action="{{ route('surveys.store') }}" enctype="multipart/form-data" id="surveyForm">
    @csrf

    @if($errors->any())
        <div class="alert alert-danger alert-dismissible fade show mb-3" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-2"></i><strong>Please fix the following errors:</strong>
            <ul class="mb-0 mt-1 ps-3">
                @foreach($errors->all() as $err)
                    <li>{{ $err }}</li>
                @endforeach
            </ul>
            <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
        </div>
    @endif

    <div id="jsErrorBag" class="alert alert-danger alert-dismissible fade show mb-3 d-none" role="alert">
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>

    <div class="row g-3">

        <!-- Main Form -->
        <div class="col-lg-8">

            <!-- Container Details -->
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-box-seam me-2 text-primary"></i>Container Details
                </div>
                <div class="card-body">
                    <div class="row g-3">

                        {{-- ── Gate-in picker: a survey inspects one gate-in movement ── --}}
                        <div class="col-12">
                            <label class="form-label fw-semibold">Container / gate-in <span class="text-danger">*</span></label>
                            <select name="gate_movement_id" id="movementSelect" class="form-select" required>
                                <option value="">- Select container -</option>
                                @foreach($movements as $m)
                                <option value="{{ $m->id }}" @selected((string) $selectedMovementId === (string) $m->id)
                                        data-no="{{ $m->container->container_no }}"
                                        data-eqt="{{ $m->option_eqt }}"
                                        data-days="{{ $m->option_days }}"
                                        data-mr="{{ $m->option_mr }}"
                                        data-date="{{ $m->option_date }}"
                                        data-job="{{ $m->option_job }}"
                                        data-purpose="{{ $m->option_purpose }}"
                                        data-sub="{{ $m->option_sub ? '1' : '' }}"
                                        data-party="{{ $m->option_party }}"
                                        data-earlier="{{ $m->option_earlier ? '1' : '' }}"
                                        data-until="{{ $m->option_until }}"
                                        data-surveys="{{ $m->option_surveys }}">{{ $m->container->container_no }} · {{ $m->option_date }}@if($m->option_job) · {{ $m->option_job }}@endif @if($m->option_purpose)({{ $m->option_purpose }})@endif · {{ $m->option_party }}</option>
                                @endforeach
                            </select>
                            <input type="hidden" name="customer_id" id="customerIdHidden" value="">
                            <div class="form-text">Each in-yard box with its current gate-in, and any earlier gate-in of the same visit not yet surveyed (a box rented out and returned). Search by container, job number or party.</div>
                        </div>

                        {{-- The movement, its job (main or sub job) and party: filled when a box is picked. --}}
                        <div class="col-12 d-none" id="surveyVisitPanel"></div>

                        {{-- ── Survey-specific fields ── --}}
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Survey Type <span class="text-danger">*</span></label>
                            <select name="survey_type" class="form-select" required>
                                <option value="">- Select Type -</option>
                                <option value="damage_survey"           {{ old('survey_type') === 'damage_survey'           ? 'selected' : '' }}>Damage Survey</option>
                                <option value="pre_trip_inspection"     {{ old('survey_type') === 'pre_trip_inspection'     ? 'selected' : '' }}>Pre-trip Inspection</option>
                                <option value="repair_assessment"       {{ old('survey_type') === 'repair_assessment'       ? 'selected' : '' }}>Repair Assessment</option>
                                <option value="condition_survey"        {{ old('survey_type') === 'condition_survey'        ? 'selected' : '' }}>Condition Survey</option>
                                <option value="pre_delivery_inspection" {{ old('survey_type') === 'pre_delivery_inspection' ? 'selected' : '' }}>Pre-delivery Inspection</option>
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Assigned Inspector</label>
                            <select name="inspector_id" class="form-select select2">
                                <option value="">- Inspector -</option>
                                @foreach($inspectors as $ins)
                                <option value="{{ $ins->id }}" {{ old('inspector_id') == $ins->id ? 'selected' : '' }}>
                                    {{ $ins->name }}
                                </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Inspection Date</label>
                            <input type="date" name="inspection_date" class="form-control"
                                   value="{{ old('inspection_date', date('Y-m-d')) }}">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold">Priority</label>
                            <select name="priority" class="form-select">
                                <option value="normal"   {{ old('priority', 'normal') === 'normal'   ? 'selected' : '' }}>Normal</option>
                                <option value="urgent"   {{ old('priority') === 'urgent'   ? 'selected' : '' }}>Urgent</option>
                                <option value="critical" {{ old('priority') === 'critical' ? 'selected' : '' }}>Critical</option>
                            </select>
                        </div>

                    </div>
                </div>
            </div>

            <!-- Damage Assessment -->
            <div class="card content-card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-exclamation-triangle me-2 text-warning"></i>Damage Assessment</span>
                    <div class="d-flex gap-2">
                        <button type="button" class="btn btn-sm btn-outline-success" id="pullFromRulesBtn">
                            <i class="bi bi-journal-check me-1"></i>Pull From Rules
                        </button>
                        <button type="button" class="btn btn-sm btn-outline-primary" id="addDamageRow">
                            <i class="bi bi-plus-circle me-1"></i>Add Row
                        </button>
                    </div>
                </div>
                <div class="px-3 py-2 border-bottom bg-light-subtle">
                    <div class="input-group input-group-sm" style="max-width:520px;">
                        <span class="input-group-text" title="Location (optional), component, damage, repair, then quantity and measure"><i class="bi bi-lightning-charge me-1"></i>Quick entry</span>
                        <input type="text" id="mrQuickLine" class="form-control font-monospace text-uppercase" placeholder="RB23 PAA DT GS 2 lft" autocomplete="off">
                        <button type="button" class="btn btn-outline-primary" id="mrQuickAdd">Add</button>
                    </div>
                    <div id="mrQuickMsg" class="small mt-1 text-muted">Type a location (optional), the component, damage and repair codes, then the quantity and measure; Enter adds the row.</div>
                </div>
                <div class="card-body p-0">
                    <div class="table-responsive">
                        <table class="table table-sm align-middle mb-0" id="damageTable">
                            <thead class="table-light">
                                <tr>
                                    <th class="ps-3" style="min-width:120px" title="ISO 9897: face, row, section from the door end (e.g. RB23). Type it or pick it on the box.">Location</th>
                                    <th style="min-width:110px">Component</th>
                                    <th style="min-width:110px">Damage</th>
                                    <th style="min-width:110px">Repair</th>
                                    <th style="min-width:80px">Resp.</th>
                                    <th style="min-width:90px" class="{{ $mrSev ? '' : 'd-none' }}">Severity</th>
                                    <th style="min-width:110px" title="How the damage is measured">Measure</th>
                                    <th style="min-width:60px">Qty</th>
                                    <th>Description</th>
                                    <th style="width:40px"></th>
                                </tr>
                            </thead>
                            <tbody id="damageRows">
                                <tr class="damage-row">
                                    <td class="ps-3">
                                        @include('surveys._location_cell', ['index' => 0, 'value' => null])
                                    </td>
                                    <td>
                                        <select name="damages[0][component_code_id]" class="form-select form-select-sm" data-mr-type="component"><option value="">-</option></select>
                                    </td>
                                    <td>
                                        <select name="damages[0][damage_code_id]" class="form-select form-select-sm" data-mr-type="damage"><option value="">-</option></select>
                                    </td>
                                    <td>
                                        <select name="damages[0][repair_code_id]" class="form-select form-select-sm" data-mr-type="repair"><option value="">-</option></select>
                                    </td>
                                    <td>
                                        <select name="damages[0][responsibility_code_id]" class="form-select form-select-sm" data-mr-static="responsibility">
                                            <option value="">-</option>
                                            @foreach($mrResponsibilityCodes as $c)
                                                <option value="{{ $c->id }}" data-code="{{ $c->code }}" data-name="{{ $c->name }}">{{ $c->code }} {{ $c->name }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="{{ $mrSev ? '' : 'd-none' }}">
                                        @if($mrSev)
                                        <select name="damages[0][severity]" class="form-select form-select-sm" data-mr-static="severity">
                                            <option value="minor">Minor</option>
                                            <option value="moderate">Moderate</option>
                                            <option value="severe">Severe</option>
                                        </select>
                                        @endif
                                    </td>
                                    <td>
                                        @include('surveys._measure_cell', ['index' => 0, 'selected' => null])
                                    </td>
                                    <td>
                                        <input type="number" name="damages[0][quantity]" class="form-control form-control-sm measure-qty" value="1" step="1" min="1" style="width:70px">
                                    </td>
                                    <td>
                                        <input type="text" name="damages[0][description]" class="form-control form-control-sm" placeholder="Details…">
                                    </td>
                                    <td class="pe-2">
                                        <button type="button" class="btn btn-sm btn-outline-danger remove-row">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <!-- Washing / Cleaning -->
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-droplet me-2 text-info"></i>Washing / Cleaning
                </div>
                <div class="card-body">
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" value="1"
                               id="washRequired" name="wash_required" {{ old('wash_required') ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold" for="washRequired">Washing required</label>
                        <div class="form-text">Flags this box for cleaning. Pulls into the estimate as washing line(s) - even if there are no repair damages.</div>
                    </div>
                    <div class="row g-3" id="washFields" style="{{ old('wash_required') ? '' : 'display:none' }}">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Scope</label>
                            <select name="wash_scope" class="form-select">
                                <option value="internal" {{ old('wash_scope') === 'internal' ? 'selected' : '' }}>Internal only</option>
                                <option value="external" {{ old('wash_scope') === 'external' ? 'selected' : '' }}>External only</option>
                                <option value="both"     {{ old('wash_scope', 'both') === 'both' ? 'selected' : '' }}>Both (internal + external)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Wash Type</label>
                            <select name="wash_type" class="form-select">
                                @foreach(\App\Models\WashingTariff::TYPES as $k => $label)
                                <option value="{{ $k }}" {{ old('wash_type', 'standard') === $k ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Inspector's Notes -->
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-pencil-square me-2 text-primary"></i>Inspector's Notes & Findings
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Overall Condition</label>
                            <div class="d-flex gap-3 mb-3">
                                @foreach(['excellent'=>'Excellent','good'=>'Good','fair'=>'Fair','poor'=>'Poor','condemned'=>'Condemned'] as $val => $lbl)
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="overall_condition"
                                           value="{{ $val }}" id="cond_{{ $val }}"
                                           {{ old('overall_condition', 'good') === $val ? 'checked' : '' }}>
                                    <label class="form-check-label small" for="cond_{{ $val }}">{{ $lbl }}</label>
                                </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Detailed Findings</label>
                            <textarea name="findings" class="form-control" rows="4"
                                      placeholder="Describe the condition and findings in detail…">{{ old('findings') }}</textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Recommended Action</label>
                            <select name="recommended_action" class="form-select">
                                <option value="repair"     {{ old('recommended_action') === 'repair'     ? 'selected' : '' }}>Repair Required</option>
                                <option value="monitor"    {{ old('recommended_action') === 'monitor'    ? 'selected' : '' }}>Monitor Only</option>
                                <option value="scrap"      {{ old('recommended_action') === 'scrap'      ? 'selected' : '' }}>Scrap/Condemn</option>
                                <option value="no_action"  {{ old('recommended_action') === 'no_action'  ? 'selected' : '' }}>No Action Required</option>
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Photo Upload -->
            <div class="card content-card mb-3">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span><i class="bi bi-camera me-2 text-primary"></i>Photo Evidence</span>
                    <span id="photoCounter" class="badge bg-secondary-subtle text-secondary">0 / 30 photos</span>
                </div>
                <div class="card-body">

                    {{-- File inputs --}}
                    <input type="file" id="photoInput" multiple accept="image/*" class="d-none">
                    <input type="file" id="photoCameraInput" accept="image/*" capture="environment" class="d-none">

                    {{-- Drop Zone --}}
                    <div id="photoDropZone"
                         class="border border-2 border-dashed rounded-3 text-center p-4 mb-3"
                         style="border-color:#dee2e6!important;cursor:pointer;transition:background .2s;">
                        <i class="bi bi-cloud-arrow-up text-primary" style="font-size:2.5rem;"></i>
                        <div class="d-flex justify-content-center gap-2 flex-wrap mt-2">
                            <button type="button" class="btn btn-outline-primary btn-sm" id="photoBrowseBtn">
                                <i class="bi bi-folder2-open me-1"></i>Browse
                            </button>
                            <button type="button" class="btn btn-outline-success btn-sm" id="photoCameraBtn">
                                <i class="bi bi-camera me-1"></i>Camera
                            </button>
                        </div>
                        <div class="text-muted mt-2" style="font-size:.75rem;">
                            or drag &amp; drop &nbsp;·&nbsp; Max 20 MB per file &nbsp;·&nbsp; Up to 30 files
                        </div>
                    </div>

                    {{-- Error alert --}}
                    <div id="photoError" class="alert alert-danger alert-dismissible py-2 small d-none" role="alert">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        <span id="photoErrorMsg"></span>
                        <button type="button" class="btn-close btn-sm" onclick="document.getElementById('photoError').classList.add('d-none')"></button>
                    </div>

                    {{-- Preview Grid --}}
                    <div class="row g-2" id="photoPreviewGrid"></div>

                </div>
            </div>

        </div>

        <!-- Right Sidebar -->
        <div class="col-lg-4">

            <!-- Survey Checklist -->
            <div class="card content-card mb-3">
                <div class="card-header">
                    <i class="bi bi-check2-square me-2 text-primary"></i>Inspection Checklist
                </div>
                <div class="card-body">
                    @forelse($checklistItems as $item)
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox" name="checklist[]"
                               value="{{ $item->code }}" id="chk_{{ $item->code }}">
                        <label class="form-check-label small" for="chk_{{ $item->code }}"
                               @if($item->description) title="{{ $item->description }}" @endif>
                            {{ $item->label }}
                        </label>
                    </div>
                    @empty
                    <p class="text-muted small mb-0">No checklist items configured. Add items via Masters → Inspection Checklist.</p>
                    @endforelse
                </div>
            </div>

            <!-- Actions -->
            <div class="card content-card mb-3">
                <div class="card-body d-grid gap-2">
                    <button type="submit" name="action" value="save" class="btn btn-primary">
                        <i class="bi bi-save me-2"></i>Save Survey
                    </button>
                    <button type="submit" name="action" value="save_estimate" class="btn btn-warning">
                        <i class="bi bi-tools me-2"></i>Save & Create Estimate
                    </button>
                    <a href="{{ route('surveys.index') }}" class="btn btn-outline-secondary">
                        <i class="bi bi-x-circle me-2"></i>Cancel
                    </a>
                </div>
            </div>

        </div>
    </div>
</form>

@endsection

{{-- Pull From Rules Modal (outside the form to avoid nesting) --}}
<div class="modal fade" id="pullFromRulesModal" tabindex="-1" aria-labelledby="pullFromRulesModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content">
            <div class="modal-header py-2">
                <h5 class="modal-title" id="pullFromRulesModalLabel">
                    <i class="bi bi-journal-check me-2 text-primary"></i>Pull From Assessment Rules
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body p-0">
                <div class="p-3 border-bottom bg-light">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-3">
                            <input type="text" id="ruleSearchQ" class="form-control form-control-sm" placeholder="Search rule name…">
                        </div>
                        <div class="col-md-2">
                            <input type="text" id="ruleCedex" class="form-control form-control-sm font-monospace text-uppercase" placeholder="CEDEX: FLB BN RP"
                                   title="Codes by position: [location] component damage repair; * for any. e.g. FLB BN, * BN RP, B FLB" autocomplete="off">
                        </div>
                        <div class="col-md-2">
                            <select id="ruleFilterLoc" class="form-select form-select-sm select2-modal s2-code" data-s2-sel="name">
                                <option value="">All Locations</option>
                                @foreach($mrLocationCodes as $c)
                                <option value="{{ $c->id }}" data-code="{{ $c->code }}" data-name="{{ $c->name }}">{{ $c->code }} {{ $c->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <select id="ruleFilterCmp" class="form-select form-select-sm"><option value="">All Components</option></select>
                        </div>
                        <div class="col-md-2">
                            <select id="ruleFilterDmg" class="form-select form-select-sm"><option value="">All Damage Types</option></select>
                        </div>
                        <div class="col-md-1">
                            <button type="button" class="btn btn-outline-secondary btn-sm w-100" id="clearRuleFilters">
                                <i class="bi bi-x-circle" title="Clear filters"></i><span class="d-md-none ms-1">Clear Filters</span>
                            </button>
                        </div>
                    </div>
                </div>
                <div class="px-3 py-2 border-bottom small d-flex align-items-center gap-3 flex-wrap">
                    <span id="ruleFamilyNote" class="text-muted"></span>
                    <div class="form-check form-switch ms-auto mb-0">
                        <input class="form-check-input" type="checkbox" id="ruleShowAll">
                        <label class="form-check-label" for="ruleShowAll">Include rules outside this box's IICL codes</label>
                    </div>
                </div>
                <div class="table-responsive" style="max-height:420px;overflow-y:auto;">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="table-light" style="position:sticky;top:0;z-index:1;">
                            <tr>
                                <th class="ps-3" style="width:36px">
                                    <input type="checkbox" class="form-check-input" id="selectAllRules" title="Select all">
                                </th>
                                <th>Rule Name</th>
                                <th style="width:100px">Location</th>
                                <th style="width:130px">Component</th>
                                <th style="width:130px">Damage</th>
                                <th style="width:130px">Repair</th>
                                @if($mrSev)<th style="width:85px">Severity</th>@endif
                            </tr>
                        </thead>
                        <tbody id="ruleModalBody">
                            <tr><td colspan="7" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Loading…</td></tr>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="modal-footer py-2">
                <span class="me-auto small text-muted" id="ruleSelectedCount">0 selected</span>
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary btn-sm" id="addSelectedRulesBtn" disabled>
                    <i class="bi bi-plus-circle me-1"></i>Add Selected Lines
                </button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script>
    @include('surveys._measure_js', ['customerId' => null])
    @include('surveys._location_js', ['size' => null])
    @include('surveys._codes_js', ['containerId' => null])

    // ── Gate-in picker → the survey's movement, job and party (SurveyVisitService) ──
    $(function () {
        const sel   = document.getElementById('movementSelect');
        if (!sel) return;
        const panel = document.getElementById('surveyVisitPanel');
        const lookupUrl = @json(route('surveys.lookup'));
        const submitBtns = document.querySelectorAll('form button[type="submit"]');
        const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        const cell = (label, value) => value ? `<div class="col-sm-6 col-lg-3"><div class="text-muted" style="font-size:.72rem;">${label}</div><div class="small fw-semibold">${value}</div></div>` : '';
        const jobLink = j => `<a href="${esc(j.url)}" target="_blank" class="font-monospace">${esc(j.job_no)}</a> <span class="badge ${esc(j.badge)}" style="font-size:.65rem;">${esc(j.status)}</span><div class="text-muted fw-normal" style="font-size:.7rem;">${esc(j.purpose)}${j.party ? ' · ' + esc(j.party) : ''}</div>`;

        function render(d) {
            const m = d.movement, c = d.container;
            let html = '<div class="card border-primary-subtle"><div class="card-body py-3">';
            if (d.is_sub_job) {
                html += `<div class="alert alert-info small py-2 mb-3" id="surveySubJobNote"><i class="bi bi-diagram-3 me-1"></i>This survey is for the <strong>sub job ${esc(d.job.job_no)}</strong> (${esc(d.job.purpose)}), not the original gate-in job${d.main_job ? ' <strong>' + esc(d.main_job.job_no) + '</strong>' : ''}.</div>`;
            }
            html += '<div class="row g-2">';
            html += cell('Container', esc(c.container_no) + ' · ' + esc(c.eqt || c.size_type));
            html += cell('Cargo / condition', esc(c.cargo_status) + (c.condition ? ' · ' + esc(c.condition) : ''));
            html += cell('M&amp;R status', esc(c.mr_status));
            html += cell('Gate-in', esc(m.gate_in) + ` <span class="text-muted font-monospace fw-normal" style="font-size:.7rem;">${esc(m.ref)}</span>`);
            html += cell('Days in yard', esc(m.days));
            html += cell('Survey for job', d.job ? jobLink(d.job) : '<span class="text-muted fw-normal">no job</span>');
            if (d.main_job) html += cell('Main job', jobLink(d.main_job));
            html += cell('Survey customer', d.party ? esc(d.party.name) + (d.party_note ? `<div class="text-muted fw-normal" style="font-size:.7rem;">${esc(d.party_note)}</div>` : '') : '');
            html += '</div>';
            if (d.surveys.length) {
                // Already surveyed: open it, or carry on editing it, instead of starting again.
                html += '<div class="small mt-3 pt-2 border-top" id="surveyExisting"><div class="fw-semibold mb-1"><i class="bi bi-clipboard-check me-1"></i>This gate-in already has:</div>'
                    + d.surveys.map(s => `<div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                        <span class="font-monospace fw-semibold">${esc(s.survey_no)}</span>
                        <span>${esc(s.type_label)}</span>
                        <span class="badge bg-light text-dark border text-capitalize">${esc(s.status)}</span>
                        ${s.date ? `<span class="text-muted">${esc(s.date)}</span>` : ''}
                        <a href="${esc(s.url)}" target="_blank" class="btn btn-outline-secondary btn-sm py-0 ms-auto"><i class="bi bi-box-arrow-up-right me-1"></i>Open</a>
                        ${s.edit_url ? `<a href="${esc(s.edit_url)}" class="btn btn-primary btn-sm py-0"><i class="bi bi-pencil me-1"></i>Continue editing</a>` : ''}
                    </div>`).join('')
                    + '<div class="text-muted" style="font-size:.72rem;">Create another only if a different inspection is needed.</div></div>';
            }
            if (d.blockers.length) {
                html += '<div class="alert alert-danger small mt-3 mb-0" id="surveyBlockers"><strong><i class="bi bi-x-octagon me-1"></i>This box cannot be surveyed:</strong><ul class="mb-0 ps-3">'
                    + d.blockers.map(b => '<li>' + esc(b) + '</li>').join('') + '</ul></div>';
            }
            if (d.warnings.length) {
                html += '<div class="alert alert-warning small mt-3 mb-0" id="surveyWarnings"><i class="bi bi-exclamation-triangle me-1"></i>' + d.warnings.map(esc).join('<br>') + '</div>';
            }
            html += '</div></div>';
            panel.innerHTML = html;
            panel.classList.remove('d-none');
            submitBtns.forEach(b => b.disabled = d.blockers.length > 0);

            // Locations are checked against this box's length (5 sections on a 20', 10 on a 40').
            window.cedexBoxSize = c.size || null;
            CedexLoc.refresh();
            // Codes come from this box's IICL family (its equipment type).
            window.mrBoxId = c.id || null;
            McPick.preload();
            McPick.recheckAll();

            // The tariff suggestion reads the survey's customer: the renter on a rental return.
            const cust = document.getElementById('customerIdHidden');
            if (cust) cust.value = d.party ? d.party.id : '';

            // Inspection date: from the gate-in to today, or for an earlier
            // gate-in to the day the box left again (the save checks it too).
            const $date = $('[name="inspection_date"]');
            const until = d.latest_date ? new Date(d.latest_date + 'T00:00:00') : new Date();
            if ($date.data('datepicker')) {
                $date.datepicker('setStartDate', d.earliest_date ? new Date(d.earliest_date + 'T00:00:00') : false);
                $date.datepicker('setEndDate', until);
            }
            if (d.latest_date && $date.val() > d.latest_date) {
                $date.val(d.latest_date).trigger('change');
            }

            existing = d.surveys;
            sameTypeNote();
        }

        // A survey of the chosen type already on this gate-in: offer to continue it.
        let existing = [];
        function sameTypeNote() {
            const type = document.querySelector('[name="survey_type"]')?.value;
            let note = document.getElementById('surveySameType');
            const same = type ? existing.find(s => s.type === type) : null;
            if (!same) { note?.remove(); return; }
            if (!note) {
                note = document.createElement('div');
                note.id = 'surveySameType';
                note.className = 'alert alert-warning small py-2 mt-2 mb-0';
                panel.querySelector('.card-body')?.appendChild(note);
            }
            note.innerHTML = `<i class="bi bi-exclamation-triangle me-1"></i>${esc(same.survey_no)} is already a ${esc(same.type_label)} of this gate-in (${esc(same.status)}). `
                + (same.edit_url ? `<a href="${esc(same.edit_url)}" class="fw-semibold">Continue ${esc(same.survey_no)} instead?</a>` : `<a href="${esc(same.url)}" target="_blank" class="fw-semibold">Open ${esc(same.survey_no)}</a>`);
        }
        $(document).on('change', '[name="survey_type"]', sameTypeNote);

        function lookup() {
            if (!sel.value) { panel.classList.add('d-none'); panel.innerHTML = ''; submitBtns.forEach(b => b.disabled = false); return; }
            panel.classList.remove('d-none');
            panel.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Looking up the gate-in...</div>';
            fetch(lookupUrl + '?gate_movement_id=' + encodeURIComponent(sel.value), { headers: { 'Accept': 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r.status))
                .then(render)
                .catch(() => { panel.innerHTML = '<div class="alert alert-danger small mb-0">Could not look up this gate-in. Try again.</div>'; });
        }

        // Option: number + equipment + days + date + job (sub job marked) + party.
        function optionResult(item) {
            if (!item.id || !item.element) return item.text;
            const d = item.element.dataset;
            const $el = $('<span class="d-flex align-items-center gap-2 py-1 flex-wrap">');
            $('<strong class="font-monospace">').text(d.no).appendTo($el);
            if (d.eqt) $('<span class="badge border font-monospace" style="background:#f0f9ff;color:#0369a1;border-color:#bae6fd!important;font-size:.68rem;">').text(d.eqt).appendTo($el);
            if (d.days !== '') $('<span class="badge border" style="font-size:.68rem;background:#fefce8;color:#854d0e;border-color:#fde68a!important;">').text(d.days + 'd').appendTo($el);
            $('<span class="text-muted" style="font-size:.72rem;">').text('in ' + d.date).appendTo($el);
            if (d.job) $('<span class="badge border font-monospace" style="font-size:.68rem;' + (d.sub ? 'background:#eef2ff;color:#4338ca;border-color:#c7d2fe!important;' : 'background:#f8fafc;color:#334155;') + '">').text(d.job + (d.sub ? ' (sub job)' : '')).appendTo($el);
            if (d.purpose) $('<span class="text-muted" style="font-size:.72rem;">').text(d.purpose).appendTo($el);
            if (d.mr) $('<span class="badge border" style="font-size:.68rem;background:#f5f3ff;color:#6d28d9;border-color:#ddd6fe!important;">').text(d.mr).appendTo($el);
            if (d.earlier) $('<span class="badge border" style="font-size:.68rem;background:#fff7ed;color:#c2410c;border-color:#fed7aa!important;">').text('Earlier gate-in' + (d.until ? ' · before ' + d.until : '')).appendTo($el);
            if (d.surveys) $('<span class="badge border" style="font-size:.68rem;background:#ecfdf5;color:#047857;border-color:#a7f3d0!important;">').text('Surveyed ' + d.surveys).appendTo($el);
            if (d.party) $('<span class="text-muted ms-auto" style="font-size:.72rem;">').text(d.party).appendTo($el);
            return $el;
        }

        $(sel).select2({
            theme: 'bootstrap-5', width: '100%', allowClear: true,
            placeholder: 'Type a container, job number or party…',
            templateResult: optionResult,
            templateSelection: item => { const $e = optionResult(item); return typeof $e === 'string' || !$e ? $e : $e.removeClass('py-1 flex-wrap').addClass('flex-nowrap').css({ overflow: 'hidden', width: '100%', paddingRight: '2.75rem' }); },  // The picked box keeps its option's badges, on one line.
            // Container number, job number (a sub job's carries its main job's) or party.
            matcher: function (params, data) {
                const term = $.trim(params.term || '').toUpperCase();
                if (!term) return data;
                const d = data.element && data.element.dataset;
                if (!d || !d.no) return null;
                return [d.no, d.job, d.party].some(v => v && v.toUpperCase().indexOf(term) > -1) ? data : null;
            },
        });
        $(sel).on('change', lookup);
        if (sel.value) lookup();
    });

    // ── Damage rows ───────────────────────────────────────────────────────────
    // Store as data arrays (same pattern as edit.blade.php — proven working).
    // buildSel() is called from click handlers, which fire after DOMContentLoaded,
    // so window.initS2Code is guaranteed to be defined by then.
    const mrLocOpts  = @json($mrLocationCodes->map(fn($c)  => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrCmpOpts  = @json($mrComponentCodes->map(fn($c) => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrDmgOpts  = @json($mrDamageCodes->map(fn($c)    => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrRepOpts  = @json($mrRepairCodes->map(fn($c)    => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrResOpts  = @json($mrResponsibilityCodes->map(fn($c) => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));

    function buildSel(name, opts, codeOnly) {
        let html = `<select name="${name}" class="form-select form-select-sm s2 s2-code"><option value="">-</option>`;
        opts.forEach(o => {
            html += `<option value="${o.id}" data-code="${o.code}" data-name="${codeOnly ? o.code : o.name}">${o.code}${codeOnly ? '' : ' ' + o.name}</option>`;
        });
        return html + '</select>';
    }

    function initRowSelects(tr) {
        $(tr).find('select.s2').each(function () { window.initS2Code($(this), { width: '100%' }); });
        McPick.init(tr);
    }

    // Wire up ft/in inputs on the initial static row
    document.querySelectorAll('#damageRows .damage-row').forEach(row => initMeasureInputs(row));

    let damageRowIndex = 1;

    document.getElementById('addDamageRow').addEventListener('click', function () {
        const tbody = document.getElementById('damageRows');
        const i     = damageRowIndex++;
        const row   = document.createElement('tr');
        row.className = 'damage-row';
        row.innerHTML = `
            <td class="ps-3">${CedexLoc.cell('damages['+i+'][location_cedex]', '')}</td>
            <td>${McPick.sel('damages['+i+'][component_code_id]', 'component')}</td>
            <td>${McPick.sel('damages['+i+'][damage_code_id]', 'damage')}</td>
            <td>${McPick.sel('damages['+i+'][repair_code_id]', 'repair')}</td>
            <td>${McPick.staticSel('damages['+i+'][responsibility_code_id]', mrResOpts, 'responsibility')}</td>
            <td class="{{ $mrSev ? '' : 'd-none' }}">
                @if($mrSev)
                <select name="damages[${i}][severity]" class="form-select form-select-sm" data-mr-static="severity">
                    <option value="minor">Minor</option>
                    <option value="moderate">Moderate</option>
                    <option value="severe">Severe</option>
                </select>
                @endif
            </td>
            <td>${buildMeasureCell(i)}</td>
            <td>${buildQtyCell(i)}</td>
            <td><input type="text"   name="damages[${i}][description]" class="form-control form-control-sm" placeholder="Details…"></td>
            <td class="pe-2"><button type="button" class="btn btn-sm btn-outline-danger remove-row"><i class="bi bi-trash"></i></button></td>
        `;
        tbody.appendChild(row);
        initRowSelects(row);
        initMeasureInputs(row);
    });

    document.getElementById('damageRows').addEventListener('click', function (e) {
        if (e.target.closest('.remove-row')) {
            const rows = document.querySelectorAll('.damage-row');
            if (rows.length > 1) e.target.closest('.damage-row').remove();
        }
    });

    // ── Pull From Rules ───────────────────────────────────────────────
    (function () {
        const modal      = new bootstrap.Modal(document.getElementById('pullFromRulesModal'));
        const bodyEl     = document.getElementById('ruleModalBody');
        const countEl    = document.getElementById('ruleSelectedCount');
        const addBtn     = document.getElementById('addSelectedRulesBtn');
        const selectAll  = document.getElementById('selectAllRules');
        let debounceT    = null;

        document.getElementById('pullFromRulesBtn').addEventListener('click', function () {
            modal.show();
            fetchRules();
        });

        // Init the code-chip Select2 filters once the modal is fully shown
        // (initialising while hidden mis-sizes; guard avoids re-init on reopen).
        $('#pullFromRulesModal').on('shown.bs.modal', function () {
            McPick.initFilter(document.getElementById('ruleFilterCmp'), 'component');
            McPick.initFilter(document.getElementById('ruleFilterDmg'), 'damage', document.getElementById('ruleFilterCmp'));
            $(this).find('.select2-modal').each(function () {
                if (!$(this).hasClass('select2-hidden-accessible')) {
                    window.initS2Code($(this), { width: '100%' });
                }
            });
        });

        // Filtered in the browser from the rules loaded once (McPick.filterRules):
        // no request per keystroke.
        function fetchRules() {
            const params = {
                q:                  document.getElementById('ruleSearchQ').value,
                location_code_id:   document.getElementById('ruleFilterLoc').value,
                component_code_id:  document.getElementById('ruleFilterCmp').value,
                damage_code_id:     document.getElementById('ruleFilterDmg').value,
                cedex:              document.getElementById('ruleCedex').value,
                container_id:       window.mrBoxId || '',
                show_all:           document.getElementById('ruleShowAll').checked ? 1 : 0,
            };
            if (!bodyEl.querySelector('tr.rule-row')) bodyEl.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted"><span class="spinner-border spinner-border-sm me-1"></span>Loading…</td></tr>';
            McPick.filterRules(params)
                .then(data => { renderRules(data.rules || []); familyNote(data); })
                .catch(() => { bodyEl.innerHTML = '<tr><td colspan="7" class="text-center py-3 text-danger">Failed to load rules.</td></tr>'; });
        }

        function renderRules(rules) {
            if (!rules.length) {
                bodyEl.innerHTML = '<tr><td colspan="7" class="text-center py-4 text-muted"><i class="bi bi-journal-x me-1"></i>No matching rules found.</td></tr>';
                updateCount(); return;
            }
            const sevClass = s => s === 'severe' ? 'bg-danger' : s === 'moderate' ? 'bg-warning text-dark' : 'bg-light text-dark border';
            bodyEl.innerHTML = rules.map(r => `
                <tr class="rule-row${r.fits === false ? ' opacity-75' : ''}">
                    <td class="ps-3"><input type="checkbox" class="form-check-input rule-chk" value="${r.id}" data-rule='${JSON.stringify(r).replace(/'/g, "&#39;")}'></td>
                    <td class="small fw-semibold">${escHtml(r.name)}${r.fits === false ? ' <span class="badge bg-warning-subtle text-warning-emphasis border" title="IICL does not list this combination for this box">Not IICL for this box</span>' : ''}</td>
                    <td class="small">${r.location_code ? `<span class="badge bg-secondary-subtle text-secondary border font-monospace">${escHtml(r.location_code)}</span>` : '<span class="text-muted fst-italic">Any</span>'}</td>
                    <td class="small"><span class="badge bg-primary-subtle text-primary border font-monospace">${escHtml(r.component_code)}</span> <span class="text-muted">${escHtml(r.component_name)}</span></td>
                    <td class="small"><span class="badge bg-warning-subtle text-warning-emphasis border font-monospace">${escHtml(r.damage_code)}</span> <span class="text-muted">${escHtml(r.damage_name)}</span></td>
                    <td class="small"><span class="badge bg-info-subtle text-info-emphasis border font-monospace">${escHtml(r.repair_code)}</span> <span class="text-muted">${escHtml(r.repair_name)}</span></td>
                    ${@json($mrSev) ? `<td class="small">${r.default_severity ? `<span class="badge ${sevClass(r.default_severity)}">${r.default_severity.charAt(0).toUpperCase() + r.default_severity.slice(1)}</span>` : '<span class="text-muted">-</span>'}</td>` : ''}
                </tr>`).join('');
            updateCount();
        }

        // "Rules for Dry van: 1,749" and how many were left out.
        function familyNote(data) {
            const el = document.getElementById('ruleFamilyNote');
            if (!el) return;
            const n = (data.total || 0).toLocaleString();
            const cedexNote = data.cedex_error ? ` <span class="text-danger">· CEDEX: ${escHtml(data.cedex_error)}</span>` : '';
            el.innerHTML = data.family
                ? `Rules for <strong>${escHtml(data.family)}</strong>: ${n}` + (data.shown < data.total ? ` (first ${data.shown} shown; search or filter to narrow)` : '')
                  + (data.hidden ? ` <span class="text-warning-emphasis">· ${data.hidden.toLocaleString()} more outside this box's IICL codes</span>` : '')
                : `All rules: ${n}` + (window.mrBoxId ? '' : ' <span class="text-muted">(pick the container first to see only the rules for its equipment)</span>');
            el.innerHTML += cedexNote;
        }

        function escHtml(s) { return s ? String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;') : ''; }

        function updateCount() {
            const n = document.querySelectorAll('.rule-chk:checked').length;
            countEl.textContent = n > 0 ? n + ' selected' : '0 selected';
            addBtn.disabled = n === 0;
            addBtn.textContent = n > 0 ? `Add ${n} Selected Line${n !== 1 ? 's' : ''}` : 'Add Selected Lines';
            if (addBtn.disabled) addBtn.innerHTML = '<i class="bi bi-plus-circle me-1"></i>Add Selected Lines';
            else addBtn.innerHTML = `<i class="bi bi-plus-circle me-1"></i>Add ${n} Selected Line${n !== 1 ? 's' : ''}`;
        }

        // Filter events
        ['ruleSearchQ', 'ruleCedex'].forEach(id => {
            document.getElementById(id).addEventListener('input', function () {
                clearTimeout(debounceT);
                debounceT = setTimeout(fetchRules, 60);
            });
        });
        // Rule filters are select2 — bind via jQuery so select2 changes fire.
        ['ruleFilterLoc', 'ruleFilterCmp', 'ruleFilterDmg'].forEach(id => {
            $('#' + id).on('change', fetchRules);
        });
        document.getElementById('ruleShowAll').addEventListener('change', fetchRules);

        // Clear filters (clear the select2 widgets via change.select2 so the
        // display resets without each firing its own fetch; fetchRules runs once).
        document.getElementById('clearRuleFilters').addEventListener('click', function () {
            document.getElementById('ruleSearchQ').value = '';
            document.getElementById('ruleCedex').value = '';
            $('#ruleFilterLoc, #ruleFilterCmp, #ruleFilterDmg').val('').trigger('change.select2');
            fetchRules();
        });

        // Select all
        selectAll.addEventListener('change', function () {
            document.querySelectorAll('.rule-chk').forEach(c => c.checked = this.checked);
            updateCount();
        });

        // Individual checkbox
        bodyEl.addEventListener('change', function (e) {
            if (!e.target.classList.contains('rule-chk')) return;
            updateCount();
            const all = document.querySelectorAll('.rule-chk');
            const chk = document.querySelectorAll('.rule-chk:checked');
            selectAll.indeterminate = chk.length > 0 && chk.length < all.length;
            selectAll.checked = chk.length === all.length && all.length > 0;
        });

        // Add selected rules as rows
        addBtn.addEventListener('click', function () {
            const rules = Array.from(document.querySelectorAll('.rule-chk:checked'))
                               .map(chk => JSON.parse(chk.dataset.rule.replace(/&#39;/g, "'")));
            if (!rules.length) return;

            // Rows with no codes yet (blank, or only a location typed) are filled
            // first, in order; the rest of the rules become new rows.
            const open = Array.from(document.querySelectorAll('#damageRows .damage-row')).filter(isRowBlank);
            rules.forEach((r, i) => open[i] ? fillExistingRow(open[i], r) : addRuleAsRow(r));

            modal.hide();
            // Reset state
            selectAll.checked = false;
            selectAll.indeterminate = false;
            document.querySelectorAll('.rule-chk').forEach(c => c.checked = false);
            updateCount();
        });

        function isRowBlank(row) {
            return ['component_code_id','damage_code_id','repair_code_id'].every(f => {
                const s = row.querySelector(`select[name*="[${f}]"]`);
                return !s || !s.value;
            });
        }

        function fillExistingRow(row, r) {
            const sevSel = row.querySelector('select[name*="[severity]"]');
            if (sevSel && r.default_severity) $(sevSel).val(r.default_severity).trigger('change');   // the chip follows
            const descInput = row.querySelector('input[name*="[description]"]');
            if (descInput && !descInput.value) descInput.value = r.description || '';
            if (r.location_code) { const s = row.querySelector('input[name*="[location_cedex]"]'); if (s && !s.value) { s.value = CedexLoc.forFace(r.location_code); s.dispatchEvent(new Event('input', { bubbles: true })); } }
            McPick.set(row.querySelector('select[name*="[component_code_id]"]'), r.component_code_id, r.component_code, r.component_name);
            McPick.set(row.querySelector('select[name*="[damage_code_id]"]'), r.damage_code_id, r.damage_code, r.damage_name);
            McPick.set(row.querySelector('select[name*="[repair_code_id]"]'), r.repair_code_id, r.repair_code, r.repair_name);
            row.style.transition = 'background-color 0.6s';
            row.style.backgroundColor = '#d1fae5';
            setTimeout(() => { row.style.backgroundColor = ''; }, 1400);
        }

        function addRuleAsRow(r) {
            const i   = damageRowIndex++;
            const row = document.createElement('tr');
            row.className = 'damage-row';
            const sevOpts = ['minor','moderate','severe'].map(s =>
                `<option value="${s}"${r.default_severity === s ? ' selected' : ''}>${s.charAt(0).toUpperCase()+s.slice(1)}</option>`
            ).join('');
            row.innerHTML = `
                <td class="ps-3">${CedexLoc.cell('damages['+i+'][location_cedex]', '')}</td>
                <td>${McPick.sel('damages['+i+'][component_code_id]', 'component')}</td>
                <td>${McPick.sel('damages['+i+'][damage_code_id]', 'damage')}</td>
                <td>${McPick.sel('damages['+i+'][repair_code_id]', 'repair')}</td>
                <td>${McPick.staticSel('damages['+i+'][responsibility_code_id]', mrResOpts, 'responsibility')}</td>
                <td class="{{ $mrSev ? '' : 'd-none' }}">@if($mrSev)<select name="damages[${i}][severity]" class="form-select form-select-sm" data-mr-static="severity">${sevOpts}</select>@endif</td>
                <td>${buildMeasureCell(i)}</td>
                <td>${buildQtyCell(i)}</td>
                <td><input type="text" name="damages[${i}][description]" class="form-control form-control-sm" placeholder="Details…" value="${escHtml(r.description || '')}"></td>
                <td class="pe-2"><button type="button" class="btn btn-sm btn-outline-danger remove-row"><i class="bi bi-trash"></i></button></td>`;
            document.getElementById('damageRows').appendChild(row);
            initRowSelects(row);
            initMeasureInputs(row);
            // Pre-select codes via Select2
            if (r.location_code) { const s = row.querySelector(`[name="damages[${i}][location_cedex]"]`); s.value = CedexLoc.forFace(r.location_code); s.dispatchEvent(new Event('input', { bubbles: true })); }
            McPick.set(row.querySelector(`[name="damages[${i}][component_code_id]"]`), r.component_code_id, r.component_code, r.component_name);
            McPick.set(row.querySelector(`[name="damages[${i}][damage_code_id]"]`), r.damage_code_id, r.damage_code, r.damage_name);
            McPick.set(row.querySelector(`[name="damages[${i}][repair_code_id]"]`), r.repair_code_id, r.repair_code, r.repair_name);
            // Brief highlight to show the row was added from a rule
            row.style.transition = 'background-color 0.6s';
            row.style.backgroundColor = '#d1fae5';
            setTimeout(() => { row.style.backgroundColor = ''; }, 1400);
        }
    })();

    // ── Photo Uploader ────────────────────────────────────────────────
    const MAX_FILES     = 30;
    const MAX_SIZE_MB   = 20;
    const MAX_SIZE_BYTE = MAX_SIZE_MB * 1024 * 1024;

    const photoInput    = document.getElementById('photoInput');
    const cameraInput   = document.getElementById('photoCameraInput');
    const dropZone      = document.getElementById('photoDropZone');
    const browseBtn     = document.getElementById('photoBrowseBtn');
    const cameraBtn     = document.getElementById('photoCameraBtn');
    const previewGrid   = document.getElementById('photoPreviewGrid');
    const counter       = document.getElementById('photoCounter');
    const errorBox      = document.getElementById('photoError');
    const errorMsg      = document.getElementById('photoErrorMsg');

    // Plain array — no DataTransfer; works reliably on Windows Chrome/Edge
    let files = [];

    function isImage(file) {
        if (/^image\//i.test(file.type || '')) return true;
        return /\.(jpe?g|png|webp|gif|bmp|tiff?)$/i.test(file.name || '');
    }

    function showError(msg) { errorMsg.textContent = msg; errorBox.classList.remove('d-none'); }

    function updateCounter() {
        const n = files.length;
        counter.textContent = `${n} / ${MAX_FILES} photo${n !== 1 ? 's' : ''}`;
        counter.className = n >= MAX_FILES ? 'badge bg-warning-subtle text-warning' : 'badge bg-secondary-subtle text-secondary';
    }

    function formatSize(bytes) {
        return bytes < 1024 * 1024 ? (bytes / 1024).toFixed(1) + ' KB' : (bytes / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function renderPreviews() {
        previewGrid.innerHTML = '';
        files.forEach(function (file, idx) {
            const col = document.createElement('div');
            col.className = 'col-6 col-md-4 col-lg-3';
            col.dataset.idx = idx;
            const reader = new FileReader();
            reader.onload = function (e) {
                col.innerHTML = `
                    <div class="card border h-100 shadow-sm position-relative photo-card" style="overflow:hidden;">
                        <img src="${e.target.result}" class="card-img-top" style="height:110px;object-fit:cover;" alt="${file.name}">
                        <div class="card-body p-1 pb-2">
                            <div class="small fw-semibold text-truncate" style="max-width:100%;font-size:.72rem;" title="${file.name}">${file.name}</div>
                            <div class="text-muted" style="font-size:.68rem;">${formatSize(file.size)}</div>
                        </div>
                        <button type="button" class="btn btn-sm btn-danger position-absolute remove-photo"
                                data-idx="${idx}" style="top:4px;right:4px;padding:2px 6px;font-size:.7rem;line-height:1.2;border-radius:50%;" title="Remove">
                            <i class="bi bi-x"></i>
                        </button>
                    </div>`;
                previewGrid.appendChild(col);
            };
            reader.readAsDataURL(file);
        });
        updateCounter();
    }

    function addFiles(newFiles) {
        errorBox.classList.add('d-none');
        Array.from(newFiles).forEach(function (file) {
            if (!isImage(file))            { showError('"' + file.name + '" is not a supported image.'); return; }
            if (file.size > MAX_SIZE_BYTE) { showError('"' + file.name + '" exceeds ' + MAX_SIZE_MB + ' MB.'); return; }
            if (files.length >= MAX_FILES) { showError('Maximum ' + MAX_FILES + ' photos allowed.'); return; }
            if (!files.some(function (f) { return f.name === file.name && f.size === file.size; })) files.push(file);
        });
        renderPreviews();
    }

    previewGrid.addEventListener('click', function (e) {
        const btn = e.target.closest('.remove-photo');
        if (!btn) return;
        files.splice(parseInt(btn.dataset.idx, 10), 1);
        renderPreviews();
    });

    browseBtn.addEventListener('click', function (e) { e.stopPropagation(); photoInput.click(); });
    cameraBtn.addEventListener('click', function (e) { e.stopPropagation(); cameraInput.click(); });
    dropZone.addEventListener('click', function (e) { if (!e.target.closest('button')) photoInput.click(); });
    photoInput.addEventListener('change', function () { addFiles(this.files); this.value = ''; });
    cameraInput.addEventListener('change', function () { addFiles(this.files); this.value = ''; });

    dropZone.addEventListener('dragover',  function (e) { e.preventDefault(); dropZone.style.background = '#e8f0fe'; dropZone.style.borderColor = '#2196F3'; });
    dropZone.addEventListener('dragleave', function ()  { dropZone.style.background = ''; dropZone.style.borderColor = ''; });
    dropZone.addEventListener('drop',      function (e) { e.preventDefault(); dropZone.style.background = ''; dropZone.style.borderColor = ''; addFiles(e.dataTransfer.files); });

    // Submit via fetch — appends File objects from plain array directly into FormData
    const _form      = photoInput.closest('form');
    const _submitBtn = _form.querySelector('[type="submit"]');
    const _origHtml  = _submitBtn ? _submitBtn.innerHTML : '';
    const _errBag    = document.getElementById('jsErrorBag');
    _form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (_errBag) _errBag.classList.add('d-none');
        if (_submitBtn) { _submitBtn.disabled = true; _submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving…'; }
        const fd = new FormData(_form);
        files.forEach(function (file) { fd.append('photos[]', file); });
        fetch(_form.getAttribute('action'), { method: 'POST', body: fd, headers: { 'Accept': 'application/json' } })
            .then(function (response) {
                return response.json().then(function (data) {
                    if (response.status === 422 && data.errors) {
                        var msgs = Object.values(data.errors).flat();
                        if (_errBag) {
                            _errBag.innerHTML = '<strong>Please fix the following errors:</strong><ul class="mb-0 mt-1 ps-3">' +
                                msgs.map(function (m) { return '<li>' + m + '</li>'; }).join('') + '</ul>';
                            _errBag.classList.remove('d-none');
                            _errBag.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                        if (_submitBtn) { _submitBtn.disabled = false; _submitBtn.innerHTML = _origHtml; }
                    } else if (data.redirect) {
                        window.location.href = data.redirect;
                    } else {
                        if (_submitBtn) { _submitBtn.disabled = false; _submitBtn.innerHTML = _origHtml; }
                    }
                });
            })
            .catch(function () { if (_submitBtn) { _submitBtn.disabled = false; _submitBtn.innerHTML = _origHtml; } });
    });
</script>
@endpush
