@extends('layouts.app')
{{-- M&R Settings: damage severity on/off (block form; the one-line form clashes with later PHP blocks in this view). --}}
@php $mrSev = \App\Support\MrSettings::showSeverity(); @endphp

@section('title', 'Edit Survey - ' . $survey->survey_no)

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('surveys.index') }}" class="text-decoration-none">Container Surveys</a></li>
    <li class="breadcrumb-item"><a href="{{ route('surveys.show', $survey) }}" class="text-decoration-none">{{ $survey->survey_no }}</a></li>
    <li class="breadcrumb-item active">Edit</li>
@endsection

@push('styles')
<style>
    .dim-no-spin::-webkit-inner-spin-button,
    .dim-no-spin::-webkit-outer-spin-button { -webkit-appearance: none; margin: 0; }
    .dim-no-spin { -moz-appearance: textfield; appearance: textfield; }
    .dim-unit-lbl { font-size: .72rem; color: #6c757d; }
    .dim-axis-lbl { font-size: .72rem; font-weight: 700; color: #0d6efd; min-width: 10px; }
    @include('surveys._codes_css')
</style>
@endpush

@section('content')

<div class="page-header d-flex align-items-center justify-content-between">
    <div>
        <h4><i class="bi bi-pencil-square me-2 text-primary"></i>Edit Survey - {{ $survey->survey_no }}</h4>
        <p class="text-muted mb-0 small">
            Container <span class="font-monospace fw-semibold">{{ $survey->container_no }}</span>
            &nbsp;·&nbsp; {{ $survey->size }}ft {{ $survey->type_code }}
            &nbsp;·&nbsp; {{ $survey->customer?->name }}
            &nbsp;·&nbsp; @include('partials.job-badge', ['job' => $survey->yardJob, 'mode' => 'inline'])
        </p>
    </div>
    <div class="d-flex flex-wrap gap-2">
        <a href="{{ route('surveys.show', $survey) }}" class="btn btn-outline-info btn-sm">
            <i class="bi bi-eye me-1"></i>View
        </a>
        <a href="{{ route('surveys.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-arrow-left me-1"></i>Back
        </a>
    </div>
</div>

@if($errors->any())
<div class="alert alert-danger alert-dismissible fade show">
    <i class="bi bi-exclamation-triangle-fill me-2"></i><strong>Please fix the errors below:</strong>
    <ul class="mb-0 mt-1 ps-3">
        @foreach($errors->all() as $e)<li class="small">{{ $e }}</li>@endforeach
    </ul>
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif

<div id="jsErrorBag" class="alert alert-danger alert-dismissible fade show mb-3 d-none" role="alert">
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>

<form method="POST" action="{{ route('surveys.update', $survey) }}"
      enctype="multipart/form-data" id="editSurveyForm">
    @csrf
    @method('PUT')

    <div class="row g-3">

        {{-- ════════ LEFT: main ════════ --}}
        <div class="col-lg-8">

            {{-- Container Info (read-only) --}}
            <div class="card content-card mb-3 border-primary">
                <div class="card-header bg-primary-subtle py-2 small fw-semibold">
                    <i class="bi bi-box-seam me-2 text-primary"></i>Container Details (read-only)
                </div>
                <div class="card-body">
                    @include('partials.job-badge', ['job' => $survey->yardJob, 'mode' => 'card'])
                    <hr class="my-3">
                    <div class="row g-3 small">
                        <div class="col-md-4">
                            <div class="text-muted mb-1">Container No.</div>
                            <div class="font-monospace fw-bold fs-6">{{ $survey->container_no }}</div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-muted mb-1">Equipment Type</div>
                            <div class="d-flex flex-wrap gap-1 align-items-center">
                                @if($survey->equipmentType)
                                    <span class="badge bg-primary fw-bold" style="font-size:.8rem;">
                                        {{ $survey->equipmentType->eqt_code }}
                                    </span>
                                @endif
                                <span class="badge bg-light border text-dark">{{ $survey->size }}'</span>
                                <span class="badge bg-info-subtle text-info">{{ $survey->type_code }}</span>
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-muted mb-1">Customer</div>
                            <div class="fw-semibold">{{ $survey->customer?->name ?? '-' }}</div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-muted mb-1">Survey Type</div>
                            <div class="fw-semibold">{{ ucwords(str_replace('_', ' ', $survey->survey_type)) }}</div>
                        </div>
                        <div class="col-md-4">
                            <div class="text-muted mb-1">Gate-In Reference</div>
                            @include('surveys._gate_in', ['survey' => $survey])
                        </div>
                        <div class="col-md-4">
                            <div class="text-muted mb-1">Survey No.</div>
                            <div class="fw-semibold">{{ $survey->survey_no }}</div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Editable Survey Fields --}}
            <div class="card content-card mb-3">
                <div class="card-header py-2 small fw-semibold">
                    <i class="bi bi-sliders me-2 text-primary"></i>Inspection Details
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Assigned Inspector</label>
                            <select name="inspector_id" class="form-select select2">
                                <option value="">- Select Inspector -</option>
                                @foreach($inspectors as $ins)
                                <option value="{{ $ins->id }}"
                                    {{ old('inspector_id', $survey->inspector_id) == $ins->id ? 'selected' : '' }}>
                                    {{ $ins->name }}
                                </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Inspection Date</label>
                            <input type="date" name="inspection_date" class="form-control"
                                   value="{{ old('inspection_date', $survey->inspection_date?->format('Y-m-d')) }}">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Priority</label>
                            <select name="priority" class="form-select">
                                <option value="normal"   {{ old('priority', $survey->priority) === 'normal'   ? 'selected' : '' }}>Normal</option>
                                <option value="urgent"   {{ old('priority', $survey->priority) === 'urgent'   ? 'selected' : '' }}>Urgent</option>
                                <option value="critical" {{ old('priority', $survey->priority) === 'critical' ? 'selected' : '' }}>Critical</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Status</label>
                            <select name="status" class="form-select @error('status') is-invalid @enderror">
                                @foreach(['open'=>'Open','in_progress'=>'In Progress','estimate_sent'=>'Estimate Sent','approved'=>'Approved','closed'=>'Closed'] as $val => $label)
                                <option value="{{ $val }}" {{ old('status', $survey->status) === $val ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label fw-semibold">Estimated Repair Cost (LKR)</label>
                            <div class="input-group">
                                <span class="input-group-text">LKR</span>
                                <input type="number" name="estimated_repair_cost" class="form-control"
                                       step="0.01" min="0" placeholder="0.00"
                                       value="{{ old('estimated_repair_cost', $survey->estimated_repair_cost) }}">
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Damage Assessment --}}
            <div class="card content-card mb-3">
                <div class="card-header d-flex justify-content-between align-items-center py-2">
                    <span class="small fw-semibold"><i class="bi bi-exclamation-triangle me-2 text-warning"></i>Damage Assessment</span>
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
                                @forelse($survey->damages as $di => $dmg)
                                <tr class="damage-row">
                                    <td class="ps-3">
                                        @include('surveys._location_cell', ['index' => $di, 'value' => $dmg->location_cedex ?: $dmg->locationCode?->code])
                                    </td>
                                    <td>
                                        <select name="damages[{{ $di }}][component_code_id]" class="form-select form-select-sm" data-mr-type="component"><option value="">-</option>@if($dmg->componentCode)<option value="{{ $dmg->componentCode->id }}" selected data-code="{{ $dmg->componentCode->code }}" data-name="{{ $codeNames[$dmg->componentCode->id] ?? $dmg->componentCode->name }}">{{ $dmg->componentCode->code }}</option>@endif</select>
                                    </td>
                                    <td>
                                        <select name="damages[{{ $di }}][damage_code_id]" class="form-select form-select-sm" data-mr-type="damage"><option value="">-</option>@if($dmg->damageCode)<option value="{{ $dmg->damageCode->id }}" selected data-code="{{ $dmg->damageCode->code }}" data-name="{{ $codeNames[$dmg->damageCode->id] ?? $dmg->damageCode->name }}">{{ $dmg->damageCode->code }}</option>@endif</select>
                                    </td>
                                    <td>
                                        <select name="damages[{{ $di }}][repair_code_id]" class="form-select form-select-sm" data-mr-type="repair"><option value="">-</option>@if($dmg->repairCode)<option value="{{ $dmg->repairCode->id }}" selected data-code="{{ $dmg->repairCode->code }}" data-name="{{ $codeNames[$dmg->repairCode->id] ?? $dmg->repairCode->name }}">{{ $dmg->repairCode->code }}</option>@endif</select>
                                    </td>
                                    <td>
                                        <select name="damages[{{ $di }}][responsibility_code_id]" class="form-select form-select-sm" data-mr-static="responsibility">
                                            <option value="">-</option>
                                            @foreach($mrResponsibilityCodes as $c)
                                            <option value="{{ $c->id }}" data-code="{{ $c->code }}" data-name="{{ $c->name }}" {{ $dmg->responsibility_code_id == $c->id ? 'selected' : '' }}>{{ $c->code }} {{ $c->name }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td class="{{ $mrSev ? '' : 'd-none' }}">
                                        @if($mrSev)
                                        <select name="damages[{{ $di }}][severity]" class="form-select form-select-sm" data-mr-static="severity">
                                            <option value="minor"    {{ $dmg->severity === 'minor'    ? 'selected' : '' }}>Minor</option>
                                            <option value="moderate" {{ $dmg->severity === 'moderate' ? 'selected' : '' }}>Moderate</option>
                                            <option value="severe"   {{ $dmg->severity === 'severe'   ? 'selected' : '' }}>Severe</option>
                                        </select>
                                        @else
                                        <input type="hidden" name="damages[{{ $di }}][severity]" value="{{ $dmg->severity }}">
                                        @endif
                                    </td>
                                    <td>
                                        @include('surveys._measure_cell', ['index' => $di, 'selected' => $dmg->measure_unit])
                                    </td>
                                    <td>
                                        <input type="number" name="damages[{{ $di }}][quantity]" class="form-control form-control-sm measure-qty" value="{{ $dmg->quantity ?? 1 }}" step="{{ \App\Support\MeasureUnit::step($dmg->measure_unit) }}" min="{{ \App\Support\MeasureUnit::step($dmg->measure_unit) }}" style="width:70px">
                                    </td>quantity ?? 1 }}" step="0.01" min="0.01" style="width:64px">
                                    </td>
                                    <td>
                                        <input type="text" name="damages[{{ $di }}][description]" class="form-control form-control-sm" placeholder="Details…" value="{{ $dmg->description }}">
                                    </td>
                                    <td class="pe-2">
                                        <button type="button" class="btn btn-sm btn-outline-danger remove-row">
                                            <i class="bi bi-trash"></i>
                                        </button>
                                    </td>
                                </tr>
                                @empty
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
                                    <td><input type="text" name="damages[0][description]" class="form-control form-control-sm" placeholder="Details…"></td>
                                    <td class="pe-2"><button type="button" class="btn btn-sm btn-outline-danger remove-row"><i class="bi bi-trash"></i></button></td>
                                </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            {{-- Washing / Cleaning --}}
            <div class="card content-card mb-3">
                <div class="card-header py-2 small fw-semibold">
                    <i class="bi bi-droplet me-2 text-info"></i>Washing / Cleaning
                </div>
                <div class="card-body">
                    @php $washOn = old('wash_required', $survey->wash_required); @endphp
                    <div class="form-check form-switch mb-3">
                        <input class="form-check-input" type="checkbox" role="switch" value="1"
                               id="washRequired" name="wash_required" {{ $washOn ? 'checked' : '' }}>
                        <label class="form-check-label fw-semibold" for="washRequired">Washing required</label>
                        <div class="form-text">Flags this box for cleaning. Pulls into the estimate as washing line(s) - even if there are no repair damages.</div>
                    </div>
                    <div class="row g-3" id="washFields" style="{{ $washOn ? '' : 'display:none' }}">
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Scope</label>
                            <select name="wash_scope" class="form-select">
                                <option value="internal" {{ old('wash_scope', $survey->wash_scope) === 'internal' ? 'selected' : '' }}>Internal only</option>
                                <option value="external" {{ old('wash_scope', $survey->wash_scope) === 'external' ? 'selected' : '' }}>External only</option>
                                <option value="both"     {{ old('wash_scope', $survey->wash_scope ?: 'both') === 'both' ? 'selected' : '' }}>Both (internal + external)</option>
                            </select>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small fw-semibold">Wash Type</label>
                            <select name="wash_type" class="form-select">
                                @foreach(\App\Models\WashingTariff::TYPES as $k => $label)
                                <option value="{{ $k }}" {{ old('wash_type', $survey->wash_type ?: 'standard') === $k ? 'selected' : '' }}>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Inspector's Notes --}}
            <div class="card content-card mb-3">
                <div class="card-header py-2 small fw-semibold">
                    <i class="bi bi-pencil-square me-2 text-primary"></i>Inspector's Findings
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Overall Condition</label>
                            <div class="d-flex flex-wrap gap-3">
                                @foreach(['excellent'=>'Excellent','good'=>'Good','fair'=>'Fair','poor'=>'Poor','condemned'=>'Condemned'] as $val => $lbl)
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="overall_condition"
                                           value="{{ $val }}" id="cond_{{ $val }}"
                                           {{ old('overall_condition', $survey->overall_condition) === $val ? 'checked' : '' }}>
                                    <label class="form-check-label small" for="cond_{{ $val }}">{{ $lbl }}</label>
                                </div>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Detailed Findings</label>
                            <textarea name="findings" class="form-control" rows="4"
                                      placeholder="Describe findings…">{{ old('findings', $survey->findings) }}</textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Recommended Action</label>
                            <select name="recommended_action" class="form-select">
                                @foreach(['repair'=>'Repair Required','monitor'=>'Monitor Only','scrap'=>'Scrap/Condemn','no_action'=>'No Action Required'] as $val => $lbl)
                                <option value="{{ $val }}" {{ old('recommended_action', $survey->recommended_action) === $val ? 'selected' : '' }}>{{ $lbl }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Photo Evidence --}}
            <x-document-manager
                model-type="App\Models\Survey"
                :model-id="$survey->id"
                :folder="'surveys/' . $survey->id"
                title="Photo Evidence"
                accept="image/*"
                :max-files="20"
            />

        </div>{{-- /col-lg-8 --}}

        {{-- ════════ RIGHT: sidebar ════════ --}}
        <div class="col-lg-4">

            {{-- Checklist --}}
            <div class="card content-card mb-3">
                <div class="card-header py-2 small fw-semibold">
                    <i class="bi bi-check2-square me-2 text-primary"></i>Inspection Checklist
                </div>
                <div class="card-body">
                    @php $checklistMap = $survey->checklists->keyBy('checklist_item'); @endphp
                    @forelse($checklistItems as $item)
                    <div class="form-check mb-1">
                        <input class="form-check-input" type="checkbox"
                               name="checklist[]" value="{{ $item->code }}"
                               id="chk_{{ $item->code }}"
                               {{ optional($checklistMap->get($item->code))->is_checked ? 'checked' : '' }}>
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

            {{-- Save actions --}}
            <div class="card content-card">
                <div class="card-body d-grid gap-2">
                    <button type="submit" class="btn btn-primary">
                        <i class="bi bi-save me-2"></i>Save Changes
                    </button>
                    <a href="{{ route('surveys.show', $survey) }}" class="btn btn-outline-secondary">
                        Cancel
                    </a>
                </div>
            </div>

        </div>{{-- /col-lg-4 --}}

    </div>
</form>

@endsection

{{-- Pull From Rules Modal --}}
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
    @include('surveys._measure_js', ['customerId' => $survey->customer_id])
    @include('surveys._location_js', ['size' => $survey->size])
    @include('surveys._codes_js', ['containerId' => $survey->container_id])

    // Wire up ft/in inputs on existing rows rendered from PHP
    document.querySelectorAll('#damageRows .damage-row').forEach(row => initMeasureInputs(row));

    // ── Damage rows ───────────────────────────────────────────
    let damageRowIndex = {{ $survey->damages->count() ?: 1 }};

    const mrLocOpts  = @json($mrLocationCodes->map(fn($c)  => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrCmpOpts  = @json($mrComponentCodes->map(fn($c) => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrDmgOpts  = @json($mrDamageCodes->map(fn($c)    => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrRepOpts  = @json($mrRepairCodes->map(fn($c)    => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));
    const mrResOpts  = @json($mrResponsibilityCodes->map(fn($c) => ['id'=>$c->id,'code'=>$c->code,'name'=>$c->name]));

    function buildSel(name, opts, codeOnly) {
        let html = `<select name="${name}" class="form-select form-select-sm s2 s2-code"><option value="">-</option>`;
        opts.forEach(o => { html += `<option value="${o.id}" data-code="${o.code}" data-name="${codeOnly ? o.code : o.name}">${o.code}${codeOnly ? '' : ' '+o.name}</option>`; });
        return html + '</select>';
    }

    function initRowSelects(tr) {
        $(tr).find('select.s2').each(function() { window.initS2Code($(this), { width: '100%' }); });
        McPick.init(tr);
    }

    document.getElementById('addDamageRow').addEventListener('click', function () {
        const i = damageRowIndex++;
        const row = document.createElement('tr');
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
            <td><input type="text" name="damages[${i}][description]" class="form-control form-control-sm" placeholder="Details…"></td>
            <td class="pe-2"><button type="button" class="btn btn-sm btn-outline-danger remove-row"><i class="bi bi-trash"></i></button></td>`;
        document.getElementById('damageRows').appendChild(row);
        initRowSelects(row);
        initMeasureInputs(row);
    });

    document.getElementById('damageRows').addEventListener('click', function (e) {
        if (e.target.closest('.remove-row')) {
            const rows = document.querySelectorAll('.damage-row');
            if (rows.length > 1) e.target.closest('.damage-row').remove();
        }
    });

    // ── Pull From Rules ───────────────────────────────────────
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
            addBtn.innerHTML = n > 0 ? `<i class="bi bi-plus-circle me-1"></i>Add ${n} Selected Line${n !== 1 ? 's' : ''}` : '<i class="bi bi-plus-circle me-1"></i>Add Selected Lines';
        }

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

        selectAll.addEventListener('change', function () {
            document.querySelectorAll('.rule-chk').forEach(c => c.checked = this.checked);
            updateCount();
        });

        bodyEl.addEventListener('change', function (e) {
            if (!e.target.classList.contains('rule-chk')) return;
            updateCount();
            const all = document.querySelectorAll('.rule-chk');
            const chk = document.querySelectorAll('.rule-chk:checked');
            selectAll.indeterminate = chk.length > 0 && chk.length < all.length;
            selectAll.checked = chk.length === all.length && all.length > 0;
        });

        addBtn.addEventListener('click', function () {
            const rules = Array.from(document.querySelectorAll('.rule-chk:checked'))
                               .map(chk => JSON.parse(chk.dataset.rule.replace(/&#39;/g, "'")));
            if (!rules.length) return;

            // Rows with no codes yet (blank, or only a location typed) are filled
            // first, in order; the rest of the rules become new rows.
            const open = Array.from(document.querySelectorAll('#damageRows .damage-row')).filter(isRowBlank);
            rules.forEach((r, i) => open[i] ? fillExistingRow(open[i], r) : addRuleAsRow(r));

            modal.hide();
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
            if (r.location_code) { const s = row.querySelector(`[name="damages[${i}][location_cedex]"]`); s.value = CedexLoc.forFace(r.location_code); s.dispatchEvent(new Event('input', { bubbles: true })); }
            McPick.set(row.querySelector(`[name="damages[${i}][component_code_id]"]`), r.component_code_id, r.component_code, r.component_name);
            McPick.set(row.querySelector(`[name="damages[${i}][damage_code_id]"]`), r.damage_code_id, r.damage_code, r.damage_name);
            McPick.set(row.querySelector(`[name="damages[${i}][repair_code_id]"]`), r.repair_code_id, r.repair_code, r.repair_name);
            row.style.transition = 'background-color 0.6s';
            row.style.backgroundColor = '#d1fae5';
            setTimeout(() => { row.style.backgroundColor = ''; }, 1400);
        }
    })();

    // Initialize Select2 on all Blade-rendered damage rows
    $(function () {
        document.querySelectorAll('#damageRows .damage-row').forEach(function (row) {
            initRowSelects(row);
        });
    });

    // Submit via fetch — handles JSON validation error responses
    const _form      = document.getElementById('editSurveyForm');
    const _submitBtn = _form.querySelector('[type="submit"]');
    const _origHtml  = _submitBtn ? _submitBtn.innerHTML : '';
    const _errBag    = document.getElementById('jsErrorBag');
    _form.addEventListener('submit', function (e) {
        e.preventDefault();
        if (_errBag) _errBag.classList.add('d-none');
        if (_submitBtn) { _submitBtn.disabled = true; _submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Saving…'; }
        const fd = new FormData(_form);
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
