@extends('layouts.app')

@section('title', 'Gate In / Gate Out')

@section('breadcrumb')
    <li class="breadcrumb-item active">Gate In / Gate Out</li>
@endsection

@section('content')

<div class="page-header d-flex align-items-center justify-content-between">
    <div>
        <h4><i class="bi bi-arrow-left-right me-2 text-primary"></i>Gate In / Gate Out</h4>
        <p class="text-muted mb-0 small">Record container arrivals and departures from the yard</p>
    </div>
    <div class="d-flex flex-wrap gap-2 align-items-center">
        <a href="{{ route('yard.index') }}" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-map me-1"></i>Yard Map
        </a>
        <span class="text-muted small"><i class="bi bi-clock me-1"></i>{{ now()->format('d M Y, H:i') }}</span>
    </div>
</div>

<!-- Quick Toggle: Gate In / Gate Out -->
<div class="d-flex flex-wrap gap-3 mb-3">
    <button class="btn btn-primary btn-lg gate-mode-btn" id="btnGateIn">
        <i class="bi bi-box-arrow-in-right me-2"></i>Gate In
    </button>
    <button class="btn btn-outline-success btn-lg gate-mode-btn" id="btnGateOut">
        <i class="bi bi-box-arrow-right me-2"></i>Gate Out
    </button>
</div>
<div id="gateModeBar" class="gate-mode-bar gate-mode-bar-in mb-4">
    <i class="bi bi-box-arrow-in-right me-2 fs-5"></i>
    <span>Recording: <strong>GATE IN</strong> - Container Arrival</span>
</div>

<div class="row g-3">

    <!-- Gate In / Out Form -->
    <div class="col-lg-6">

        {{-- ── Gate In Card ──────────────────────────────────────────── --}}
        <div class="card content-card" id="gateInCard">
            <div class="card-header bg-primary text-white">
                <i class="bi bi-box-arrow-in-right me-2"></i>Gate In - Container Arrival
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('yard.gate.in') }}" id="gateInForm" enctype="multipart/form-data">
                    @csrf
                    <input type="hidden" name="movement_type" value="in">
                    @php $gateInCaptureId = (($prefill['capture_id'] ?? null) && (!isset($guardCapture) || $guardCapture?->direction === 'gate_in')) ? $prefill['capture_id'] : ''; @endphp
                    <input type="hidden" name="guard_capture_id" id="gateInGuardCaptureId" value="{{ $gateInCaptureId }}">
                    @if($companySetting?->enable_guard_post)
                    <div id="gpStatusIn" class="mb-2 d-none"></div>
                    {{-- rich verification panel injected here on the type / OCR-scan path --}}
                    <div id="gpPanelSlot"></div>
                    @endif

                    {{-- ── Guard Post Verification Panel ──────────────────────── --}}
                    @if(isset($guardCapture) && $guardCapture && $guardCapture->direction === 'gate_in')
                    @include('yard.partials.guard-post-panel', ['guardCapture' => $guardCapture, 'rescan' => true])
                    @endif

                    @if($errors->any())
                    <div class="alert alert-danger py-2 small">
                        <strong><i class="bi bi-exclamation-triangle me-1"></i>Please fix the following:</strong>
                        <ul class="mb-0 mt-1 ps-3">
                            @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
                        </ul>
                    </div>
                    @endif

                    {{-- ── Job / Operation Type ────────────────────────────── --}}
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Job / Operation Type <span class="text-danger">*</span></label>
                        <select name="job_type_id" id="jobTypeSelect" class="form-select s2-code" required data-s2-sel="name">
                            <option value="">- Select Job Type -</option>
                            @foreach($jobTypes as $jt)
                            @php
                                $cargoHint = match($jt->job_type_code) {
                                    'EMPTY_RETURN'                      => 'empty',
                                    'LADEN_IN', 'CARGO_RENTAL_IN'      => 'laden',
                                    default                             => '',
                                };
                                $sealHint = in_array($jt->job_type_code, ['LADEN_IN', 'CARGO_RENTAL_IN', 'CUSTOMS_HOLD_IN']) ? '1' : '0';
                            @endphp
                            <option value="{{ $jt->id }}"
                                    data-code="{{ $jt->type_short_code }}"
                                    data-name="{{ $jt->job_type_name }}"
                                    data-desc="{{ $jt->description }}"
                                    data-job-code="{{ $jt->job_type_code }}"
                                    data-is-empty-return="{{ $jt->job_type_code === 'EMPTY_RETURN' ? '1' : '0' }}"
                                    data-cargo-hint="{{ $cargoHint }}"
                                    data-damage-capture="{{ $jt->damage_capture_required ? '1' : '0' }}"
                                    data-approval="{{ $jt->approval_required ? '1' : '0' }}"
                                    data-seal-hint="{{ $sealHint }}"
                                    data-reefer="{{ $jt->reefer_applicable ? '1' : '0' }}"
                                    data-customs="{{ $jt->customs_applicable ? '1' : '0' }}"
                                    data-cargo-transfer="{{ $jt->cargo_transfer_applicable ? '1' : '0' }}"
                                    {{ old('job_type_id') == $jt->id ? 'selected' : '' }}>
                                {{ $jt->type_short_code }} - {{ $jt->job_type_name }}
                            </option>
                            @endforeach
                        </select>
                        <div id="jobTypeDesc" class="form-text text-muted mt-1" style="min-height:1.2em;"></div>
                        {{-- Filled by applyHireReturnJobType() when the container is coming back off a letting. --}}
                        <div id="jobTypeHireNote" class="form-text text-primary d-none mt-1" style="font-size:.75rem;"></div>
                        <div id="jobTypeAlerts" class="mt-2"></div>
                        @error('job_type_id')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>

                    {{-- Empty Return — Return Reason (shown only for EMPTY_RETURN job type) --}}
                    <div id="returnReasonSection" class="mb-3 d-none">
                        <div class="p-3 rounded-3 border" style="background:#fefce8;border-color:#fde047!important;">
                            <label class="form-label fw-semibold mb-1" style="font-size:.85rem;">
                                <i class="bi bi-arrow-return-left me-1 text-warning"></i>
                                Return Reason <span class="text-danger">*</span>
                            </label>
                            <div class="small text-muted mb-2">Who is returning this empty container?</div>
                            <div class="d-flex flex-column gap-2" id="returnReasonOptions">
                                <label class="d-flex align-items-start gap-2 p-2 rounded cursor-pointer border bg-white" style="cursor:pointer;">
                                    <input type="radio" name="return_reason" value="import_consignee" class="mt-1 flex-shrink-0">
                                    <span>
                                        <span class="fw-semibold d-block" style="font-size:.85rem;">Import Consignee Return</span>
                                        <span class="text-muted" style="font-size:.75rem;">Customer who received a laden import container returns it empty after unpacking.</span>
                                    </span>
                                </label>
                                <label class="d-flex align-items-start gap-2 p-2 rounded cursor-pointer border bg-white" style="cursor:pointer;">
                                    <input type="radio" name="return_reason" value="agent_return" class="mt-1 flex-shrink-0">
                                    <span>
                                        <span class="fw-semibold d-block" style="font-size:.85rem;">Shipping Line / Agent Return</span>
                                        <span class="text-muted" style="font-size:.75rem;">Local agent of the shipping line acting as consignee returns the empty box directly.</span>
                                    </span>
                                </label>
                                <label class="d-flex align-items-start gap-2 p-2 rounded cursor-pointer border bg-white" style="cursor:pointer;">
                                    <input type="radio" name="return_reason" value="shipper_return" class="mt-1 flex-shrink-0">
                                    <span>
                                        <span class="fw-semibold d-block" style="font-size:.85rem;">Shipper Return - Defect / Rejection</span>
                                        <span class="text-muted" style="font-size:.75rem;">Shipper (exporter) took out the container but returns it due to defects or suitability issues found later.</span>
                                    </span>
                                </label>
                            </div>
                            <div id="returnReasonError" class="text-danger small mt-1 d-none">
                                <i class="bi bi-exclamation-circle me-1"></i>Please select a return reason for Empty Return.
                            </div>
                        </div>
                    </div>

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 1 — Container Details (always visible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="gate-section-hdr mb-2" style="background:#eff6ff;border-left:3px solid #3b82f6;">
                        <i class="bi bi-box-seam text-primary"></i>
                        <span class="fw-semibold text-primary" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Container Details</span>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Container Number <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="text" name="container_no" id="containerNoIn"
                                       class="form-control font-monospace text-uppercase"
                                       placeholder="XXXX0000000" required autocomplete="off" maxlength="11">
                                <button type="button" class="btn btn-outline-secondary" id="ocrBtnIn" title="Scan container with camera">
                                    <i class="bi bi-camera" id="ocrIconIn"></i>
                                </button>
                            </div>
                            {{-- Hidden file input for Gate-In OCR camera (trigger only — re-used for re-scans) --}}
                            <input type="file" id="ocrInputIn" accept="image/*" capture="environment" class="d-none">
                            {{-- Submission holder: populated via DataTransfer after OCR so original can be re-used --}}
                            <input type="file" id="containerOcrHolderIn" name="container_ocr_image" class="d-none">
                            <div id="checkDigitWarnIn" class="mt-1 small d-none">
                                <span class="badge" style="background:#fef3c7;color:#92400e;">
                                    <i class="bi bi-exclamation-triangle-fill me-1"></i>Invalid check digit - please verify number
                                </span>
                            </div>
                            <div id="masterLookupInfo" class="mt-1 small d-none"></div>
                            <div id="ocrResultIn" class="mt-1 small d-none"></div>
                            <div id="containerOcrChipIn" class="mt-1 d-none">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:.7rem;">
                                    <i class="bi bi-camera-fill me-1"></i><span id="containerOcrChipInText">Image captured</span>
                                </span>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Equipment Type <span class="text-danger">*</span></label>
                            <div class="d-flex gap-2 align-items-center">
                                <select name="equipment_type_id" id="gateEqtSelect" class="form-select s2-code" required>
                                    <option value="">- Select Equipment Type -</option>
                                    @foreach($equipmentTypes as $eqt)
                                    <option value="{{ $eqt->id }}"
                                            data-code="{{ $eqt->eqt_code }}"
                                            data-name="{{ $eqt->description }}"
                                            data-size="{{ $eqt->size }}"
                                            data-type="{{ $eqt->type_code }}"
                                            data-eqt="{{ $eqt->eqt_code }}"
                                            data-iso="{{ $eqt->iso_code ?? '' }}"
                                            data-vent-type="{{ $eqt->ventilation_type ?? '' }}"
                                            data-vent-count="{{ $eqt->vent_count ?? '' }}"
                                            @if(in_array($eqt->type_code, ['RF','RH'])) data-chip-class="s2-code-chip s2-chip-reefer" @endif>
                                        {{ $eqt->eqt_code }} - {{ $eqt->description }}
                                    </option>
                                    @endforeach
                                </select>
                                <span id="gateEqtSizeBadge" class="badge bg-light border text-dark text-nowrap d-none"></span>
                                <span id="gateEqtTypeBadge" class="badge bg-info-subtle text-info text-nowrap d-none"></span>
                            </div>
                            <input type="hidden" name="size" id="gateEqtSize">
                            <input type="hidden" name="type_code" id="gateEqtTypeCode">
                            <div id="hint_equipment_type_id" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Customer / Owner <span class="text-danger">*</span></label>
                            <select name="customer_id" class="form-select s2-code" required data-s2-sel="name">
                                <option value="">- Select Customer -</option>
                                @foreach($customers as $customer)
                                <option value="{{ $customer->id }}" data-code="{{ $customer->code }}" data-name="{{ $customer->name }}">{{ $customer->code }} - {{ $customer->name }}</option>
                                @endforeach
                            </select>
                            <div id="hint_customer_id" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">Condition</label>
                            <select name="condition" class="form-select">
                                <option value="sound">Sound</option>
                                <option value="damaged">Damaged</option>
                                <option value="require_repair">Requires Repair</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">Empty / Laden</label>
                            {{-- old() on purpose: the reefer-machinery default below
                                 is derived from this, so a validation bounce that
                                 forgot the cargo status would also silently flip an
                                 empty reefer back to Operating. --}}
                            <select name="cargo_status" id="cargoStatusIn" class="form-select">
                                <option value="empty" @selected(old('cargo_status', 'empty') === 'empty')>Empty</option>
                                <option value="laden" @selected(old('cargo_status') === 'laden')>Laden</option>
                            </select>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">Seal Number
                                @if($companySetting?->require_seal_for_laden)
                                <span class="badge bg-warning-subtle text-warning-emphasis fw-normal ms-1" style="font-size:.68rem;">Required for laden</span>
                                @endif
                            </label>
                            <input type="text" name="seal_no" id="sealNoIn" class="form-control" placeholder="{{ $companySetting?->require_seal_for_laden ? 'Seal number' : 'Optional' }}">
                            {{-- Said at the field as soon as the combination exists, rather than
                                 only on submit. The server refuses it either way; this is so the
                                 operator finds out while the box is still at the gate. --}}
                            <div class="d-none text-danger mt-1" id="emptySealErrIn" style="font-size:.74rem;"></div>
                            @if($companySetting?->require_seal_for_laden)
                            <div class="mt-2 d-none" id="noSealWrapIn">
                                <label class="form-label fw-semibold small mb-1">No-seal reason
                                    <span class="text-muted fw-normal">- choose only if a laden box has no seal</span>
                                </label>
                                <select name="no_seal_reason" id="noSealReasonIn" class="form-select form-select-sm">
                                    <option value="">- Select reason -</option>
                                    <option value="lcl">LCL / groupage</option>
                                    <option value="customs_exam">Customs examination</option>
                                    <option value="broken_missing">Seal broken / missing</option>
                                    <option value="special_equipment">Special equipment (flat rack / open top / tank)</option>
                                    <option value="other">Other</option>
                                </select>
                            </div>
                            @endif
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Container Grade</label>
                            <select name="grade_id" id="inGradeSelect" class="form-select s2-grade">
                                <option value="">- Not Set -</option>
                                @foreach($grades as $grade)
                                <option value="{{ $grade->id }}"
                                        data-code="{{ $grade->code }}"
                                        data-name="{{ $grade->name }}"
                                        data-color="{{ $grade->color ?? 'secondary' }}">{{ $grade->code }} - {{ $grade->name }}</option>
                                @endforeach
                            </select>
                            <div class="form-text">Grade classification for cargo suitability (e.g. Fiber Grade, Tea Grade).</div>
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-semibold" style="font-size:.85rem;">Ventilation Type</label>
                            <select name="ventilation_type" id="gateVentType" class="form-select form-select-sm">
                                <option value="">- Not Set -</option>
                                @foreach(\App\Models\EquipmentType::VENTILATION_TYPES as $val => $label)
                                    <option value="{{ $val }}">{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label fw-semibold" style="font-size:.85rem;">Vent Count</label>
                            <input type="number" name="vent_count" id="gateVentCount"
                                   class="form-control form-control-sm" min="0" max="99" placeholder="-">
                        </div>
                        <div class="col-md-4 d-flex align-items-end pb-1">
                            <div id="gateVentSource" class="text-muted" style="font-size:.72rem;"></div>
                        </div>
                    </div>

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 1b — Additional Container Details (collapsible)
                    ════════════════════════════════════════════════════════ --}}
                    @php
                        $additionalHasOld = old('tare_weight_kg') || old('gross_weight_kg') || old('max_payload_kg')
                            || old('manufacture_year') || old('manufacturer') || old('owner_code')
                            || old('owner_name') || old('csc_plate_no') || old('csc_expiry_date');
                    @endphp
                    <div class="mb-3">
                    <div class="gate-section-hdr gate-section-collapse rounded-top mb-0"
                         style="background:#f5f3ff;border-left:3px solid #8b5cf6;"
                         data-bs-toggle="collapse" data-bs-target="#inAdditionalSection"
                         aria-expanded="{{ $additionalHasOld ? 'true' : 'false' }}" role="button">
                        <span>
                            <i class="bi bi-database me-2" style="color:#8b5cf6;"></i>
                            <span class="fw-semibold" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;color:#6d28d9;">Additional Container Details</span>
                            <span class="badge bg-secondary-subtle text-secondary fw-normal ms-2" style="font-size:.65rem;text-transform:none;">Optional</span>
                            <span id="additionalPrefillBadge" class="badge ms-1 d-none" style="font-size:.65rem;text-transform:none;background:#ddd4fe;color:#5b21b6;"></span>
                        </span>
                        <i class="bi bi-chevron-down collapse-chevron" style="color:#8b5cf6;"></i>
                    </div>
                    <div class="collapse {{ $additionalHasOld ? 'show' : '' }}" id="inAdditionalSection">
                        <div class="rounded-bottom p-3" style="border:1px solid #8b5cf6;border-top:none;">
                            <div class="row g-3">
                                {{-- Weights --}}
                                <div class="col-4">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Tare Weight <span class="text-muted fw-normal">(kg)</span></label>
                                    <input type="number" name="tare_weight_kg" id="add_tare_weight_kg"
                                           class="form-control" placeholder="e.g. 2200"
                                           min="0" max="99999" step="1" value="{{ old('tare_weight_kg') }}">
                                    <div id="hint_add_tare_weight_kg" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                <div class="col-4">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Max Gross Weight <span class="text-muted fw-normal">(kg)</span></label>
                                    <input type="number" name="gross_weight_kg" id="add_gross_weight_kg"
                                           class="form-control" placeholder="e.g. 30480"
                                           min="0" max="99999" step="1" value="{{ old('gross_weight_kg') }}">
                                    <div id="hint_add_gross_weight_kg" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                <div class="col-4">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Max Payload <span class="text-muted fw-normal">(kg, auto)</span></label>
                                    <input type="number" name="max_payload_kg" id="add_max_payload_kg"
                                           class="form-control" placeholder="Auto-calculated"
                                           min="0" max="99999" step="1" value="{{ old('max_payload_kg') }}">
                                    <div id="hint_add_max_payload_kg" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                {{-- Manufacture --}}
                                <div class="col-3">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Year of Manufacture</label>
                                    <input type="number" name="manufacture_year" id="add_manufacture_year"
                                           class="form-control" placeholder="{{ date('Y') }}"
                                           min="1970" max="{{ date('Y') + 1 }}" value="{{ old('manufacture_year') }}">
                                    <div id="hint_add_manufacture_year" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                <div class="col-9">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Manufacturer</label>
                                    <input type="text" name="manufacturer" id="add_manufacturer"
                                           class="form-control" placeholder="e.g. Triton, Florens, Maersk Container Industry"
                                           maxlength="100" value="{{ old('manufacturer') }}">
                                    <div id="hint_add_manufacturer" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                {{-- Owner --}}
                                <div class="col-3">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Owner Code</label>
                                    <input type="text" name="owner_code" id="add_owner_code"
                                           class="form-control font-monospace text-uppercase"
                                           placeholder="e.g. MSC" maxlength="20" value="{{ old('owner_code') }}">
                                    <div id="hint_add_owner_code" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                <div class="col-9">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">Owner / Operator Name</label>
                                    <input type="text" name="owner_name" id="add_owner_name"
                                           class="form-control" placeholder="e.g. Mediterranean Shipping Company"
                                           maxlength="100" value="{{ old('owner_name') }}">
                                    <div id="hint_add_owner_name" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                {{-- CSC --}}
                                <div class="col-6">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">CSC Plate No.</label>
                                    <input type="text" name="csc_plate_no" id="add_csc_plate_no"
                                           class="form-control font-monospace" placeholder="CSC plate serial"
                                           maxlength="50" value="{{ old('csc_plate_no') }}">
                                    <div id="hint_add_csc_plate_no" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold" style="font-size:.85rem;">CSC Expiry Date</label>
                                    <input type="date" name="csc_expiry_date" id="add_csc_expiry_date"
                                           class="form-control" value="{{ old('csc_expiry_date') }}">
                                    <div id="hint_add_csc_expiry_date" class="mt-1" style="font-size:.72rem;min-height:1.1rem;"></div>
                                </div>
                            </div>
                        </div>
                    </div>
                    </div>{{-- end Additional Container Details wrapper --}}

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 2 — Import Shipment Information (collapsible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="mb-3">
                    <div class="gate-section-hdr gate-section-collapse rounded-top mb-0"
                         style="background:#ecfeff;border-left:3px solid #0ea5e9;"
                         data-bs-toggle="collapse" data-bs-target="#inImportSection"
                         aria-expanded="false" role="button">
                        <span>
                            <i class="bi bi-ship text-info me-2"></i>
                            <span class="fw-semibold text-info" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Import Shipment Information</span>
                            <span class="badge bg-secondary-subtle text-secondary fw-normal ms-2" style="font-size:.65rem;text-transform:none;">Optional</span>
                        </span>
                        <i class="bi bi-chevron-down text-info collapse-chevron"></i>
                    </div>
                    <div class="collapse" id="inImportSection">
                        <div class="rounded-bottom p-3" style="border:1px solid #0ea5e9;border-top:none;">
                            <div class="row g-3">
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Ex / Discharged Vessel</label>
                                    <input type="text" name="vessel_name" class="form-control" placeholder="Vessel name">
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Voyage No.</label>
                                    <input type="text" name="voyage_no" class="form-control" placeholder="e.g. 001W">
                                </div>
                                <div class="col-3">
                                    <label class="form-label fw-semibold">Berthing Date</label>
                                    <input type="date" name="berthing_date" class="form-control">
                                </div>
                                <div class="col-3">
                                    <label class="form-label fw-semibold">BL Number</label>
                                    <input type="text" name="bl_number" class="form-control" placeholder="Bill of Lading No.">
                                </div>
                                <div class="col-3">
                                    <label class="form-label fw-semibold">D/O Expiry Date</label>
                                    <input type="date" name="do_expiry_date" class="form-control">
                                </div>
                                <div class="col-3">
                                    <label class="form-label fw-semibold">FCL Expiry Date</label>
                                    <input type="date" name="fcl_expiry_date" class="form-control">
                                </div>
                                <div class="col-12">
                                    <label class="form-label fw-semibold">Consignee</label>
                                    <input type="text" name="consignee" class="form-control" placeholder="Consignee name">
                                </div>
                                @if(\App\Models\CompanySetting::current()->require_ot_receipt)
                                <div class="col-6">
                                    <label class="form-label fw-semibold">OT Receipt No <small class="text-muted">(required if out of working hours)</small></label>
                                    <input type="text" name="ot_receipt_no" class="form-control text-uppercase" placeholder="OTR-…" data-hint="hint_ot_receipt_no">
                                    <div id="hint_ot_receipt_no" class="invalid-feedback d-block small text-danger"></div>
                                </div>
                                @can('gatein.ot.override')
                                <div class="col-6">
                                    <label class="form-label fw-semibold">OT Override Reason <small class="text-muted">(supervisor bypass)</small></label>
                                    <input type="text" name="ot_override_reason" class="form-control" placeholder="Reason to bypass the OT receipt">
                                </div>
                                @endcan
                                @endif
                            </div>
                        </div>
                    </div>
                    </div>{{-- end Import Shipment wrapper --}}

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 3 — Transport Details (always visible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="gate-section-hdr mb-2" style="background:#f3f4f6;border-left:3px solid #6b7280;">
                        <i class="bi bi-truck text-secondary"></i>
                        <span class="fw-semibold text-secondary" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Transport Details</span>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Truck / Vehicle Plate <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="text" name="vehicle_plate" id="vehiclePlateIn"
                                       class="form-control text-uppercase" placeholder="e.g. WQR 1234" autocomplete="off">
                                <button type="button" class="btn btn-outline-secondary" id="plateOcrBtnIn" title="Scan plate with camera">
                                    <i class="bi bi-camera" id="plateOcrIconIn"></i>
                                </button>
                            </div>
                            <input type="file" id="plateOcrInputIn" accept="image/*" capture="environment" class="d-none">
                            <input type="file" id="plateOcrHolderIn" name="plate_ocr_image" class="d-none">
                            <div id="plateOcrResultIn" class="mt-1 small d-none"></div>
                            <div id="plateOcrChipIn" class="mt-1 d-none">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:.7rem;">
                                    <i class="bi bi-camera-fill me-1"></i><span id="plateOcrChipInText">Image captured</span>
                                </span>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">
                                Transporter
                                <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">Optional</span>
                            </label>
                            <select name="transporter_id" class="form-select s2-code" data-s2-sel="name">
                                <option value="">- Select Transporter -</option>
                                @foreach($transporters as $t)
                                <option value="{{ $t->id }}" data-code="{{ $t->code }}" data-name="{{ $t->name }}">
                                    {{ $t->code }} - {{ $t->name }}
                                </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">
                                Driver Name
                                <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">Optional</span>
                            </label>
                            <input type="text" name="driver_name" id="driverNameIn" autocomplete="off" class="form-control" placeholder="Driver's full name">
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">
                                Driver NIC
                                <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">Optional</span>
                            </label>
                            <input type="text" name="driver_ic" id="driverIcIn" autocomplete="off" class="form-control" placeholder="IC / Passport No.">
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">
                                Driver Phone
                                <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">Optional</span>
                            </label>
                            <input type="text" name="driver_phone" id="driverPhoneIn" autocomplete="off" class="form-control" placeholder="+60 12-345 6789">
                        </div>
                    </div>

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 4 — Storage Location (collapsible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="mb-3">
                    <div class="gate-section-hdr gate-section-collapse rounded-top mb-0"
                         style="background:#f0fdf4;border-left:3px solid #22c55e;"
                         data-bs-toggle="collapse" data-bs-target="#inLocationSection"
                         aria-expanded="false" role="button">
                        <span>
                            <i class="bi bi-geo-alt text-success me-2"></i>
                            <span class="fw-semibold text-success" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Storage Location</span>
                            <span class="badge bg-secondary-subtle text-secondary fw-normal ms-2" style="font-size:.65rem;text-transform:none;">Optional - assign later</span>
                        </span>
                        <i class="bi bi-chevron-down text-success collapse-chevron"></i>
                    </div>
                    <div class="collapse" id="inLocationSection">
                        <div class="rounded-bottom p-3" style="border:1px solid #22c55e;border-top:none;">

                            {{-- Hidden submission fields --}}
                            <input type="hidden" name="location_zone" id="loc_zone">
                            <input type="hidden" name="location_row"  id="loc_row">
                            <input type="hidden" name="location_bay"  id="loc_bay">
                            <input type="hidden" name="location_tier" id="loc_tier">

                            {{-- Selected slot display --}}
                            <div id="selectedSlotDisplay" class="alert alert-primary py-2 small d-none mb-2">
                                <i class="bi bi-check-circle-fill me-1"></i>
                                Slot selected: <strong id="selectedSlotCode" class="font-monospace"></strong>
                                <button type="button" class="btn btn-sm btn-link py-0 ps-2 text-primary" id="clearSlotBtn">
                                    <i class="bi bi-pencil-fill"></i> Change
                                </button>
                            </div>

                            {{-- Step 1: Zone cards --}}
                            <div id="zoneSelectorPanel">
                                <p class="text-muted small mb-2">
                                    <span class="badge bg-primary-subtle text-primary rounded-pill me-1">Step 1</span>
                                    Select a storage zone <span class="text-muted">(optional - can be assigned later)</span>:
                                </p>
                                <div class="d-flex gap-2 flex-wrap" id="zoneCards">
                                    @foreach($zones as $zone)
                                    <button type="button" class="zone-pick-btn btn btn-outline-secondary"
                                            data-zone="{{ $zone->code }}"
                                            data-name="{{ $zone->name }}"
                                            style="border-left: 4px solid {{ $zone->color }};">
                                        <span class="fw-semibold">{{ $zone->name }}</span>
                                        <span class="d-block" style="font-size:.7rem;">
                                            <span class="text-success">{{ $zone->empty_count }} free</span>
                                            &nbsp;/&nbsp;
                                            <span class="text-danger">{{ $zone->occupied_count }} occ.</span>
                                        </span>
                                    </button>
                                    @endforeach
                                </div>
                            </div>

                            {{-- Step 2: Slot grid (loaded via AJAX) --}}
                            <div id="slotGridPanel" class="d-none mt-3">
                                <div class="d-flex justify-content-between align-items-center mb-2">
                                    <p class="text-muted small mb-0">
                                        <span class="badge bg-primary-subtle text-primary rounded-pill me-1">Step 2</span>
                                        Click an <span class="text-success fw-semibold">available</span> slot:
                                        <span id="gridZoneLabel" class="fw-semibold"></span>
                                    </p>
                                    <button type="button" class="btn btn-sm btn-link p-0" id="backToZonesBtn">
                                        <i class="bi bi-arrow-left me-1"></i>Change zone
                                    </button>
                                </div>
                                <div class="d-flex gap-3 mb-2" style="font-size:.72rem;">
                                    <span><span class="legend-dot" style="background:#22c55e;"></span> Available</span>
                                    <span><span class="legend-dot" style="background:#ef4444;"></span> Occupied</span>
                                    <span><span class="legend-dot" style="background:#eab308;"></span> Reserved</span>
                                    <span><span class="legend-dot" style="background:#ec4899;"></span> Damaged / Repair</span>
                                    <span><span class="legend-dot" style="background:#3b82f6;border:2px solid #1d4ed8;"></span> Your selection</span>
                                </div>
                                <div id="slotGridLoading" class="text-center text-muted py-3 d-none">
                                    <span class="spinner-border spinner-border-sm me-1"></span> Loading slots…
                                </div>
                                <div id="slotGridContent" style="overflow-x:auto; max-height:300px; overflow-y:auto;"></div>
                            </div>

                        </div>
                    </div>
                    </div>{{-- end Storage Location wrapper --}}

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 5 — Remarks & Date/Time (always visible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="gate-section-hdr mb-2" style="background:#f8f9fa;border-left:3px solid #9ca3af;">
                        <i class="bi bi-calendar-event text-secondary"></i>
                        <span class="fw-semibold text-secondary" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Remarks &amp; Date / Time</span>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Remarks</label>
                            <textarea name="remarks" class="form-control" rows="2" placeholder="Any remarks…"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Gate In Date &amp; Time
                                @cannot('yard.backdate')
                                    <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">
                                        <i class="bi bi-lock me-1"></i>Auto
                                    </span>
                                @endcannot
                            </label>
                            <input type="text" name="gate_in_time" id="gateInTime"
                                   class="form-control" autocomplete="off"
                                   {{ auth()->user()->can('yard.backdate') ? '' : 'readonly' }}>
                            @cannot('yard.backdate')
                                <div class="form-text text-muted" style="font-size:.72rem;">
                                    <i class="bi bi-info-circle me-1"></i>Date/time is set automatically.
                                </div>
                            @endcannot
                        </div>
                    </div>

                    {{-- ── Photo Evidence ───────────────────────────────────── --}}
                    <div class="mt-1">
                        <label class="form-label fw-semibold">
                            <i class="bi bi-camera me-1 text-primary"></i>Photo Evidence
                            <span class="text-muted fw-normal small">(optional, max 5)</span>
                            <span id="inPhotoCounter" class="badge bg-secondary-subtle text-secondary ms-1">0 / 5</span>
                        </label>
                        <input type="file" id="inPhotoInput" multiple accept="image/*" class="d-none">
                        <input type="file" id="inCameraInput" accept="image/*" capture="environment" class="d-none">
                        <div id="inDropZone" class="border border-2 rounded-3 text-center p-3 mb-2"
                             style="border-color:#dee2e6!important;border-style:dashed!important;cursor:pointer;transition:background .2s;">
                            <div class="d-flex justify-content-center gap-2 flex-wrap">
                                <button type="button" class="btn btn-sm btn-outline-primary" id="inBrowseBtn"><i class="bi bi-folder2-open me-1"></i>Browse</button>
                                <button type="button" class="btn btn-sm btn-outline-success" id="inCameraBtn"><i class="bi bi-camera me-1"></i>Camera</button>
                            </div>
                            <div class="text-muted mt-1" style="font-size:.72rem;">or drag &amp; drop images here &nbsp;·&nbsp; max 5 MB each</div>
                        </div>
                        <div id="inPhotoError" class="alert alert-danger py-1 small d-none mb-2"></div>
                        <div class="row g-1" id="inPhotoPreview"></div>
                    </div>

                    {{-- Reefer notice — shown when reefer_applicable job type is selected --}}
                    <div id="reeferNotice" class="alert alert-info small py-2 mt-3 d-none">
                        <i class="bi bi-thermometer-snow me-1"></i>
                        <strong>Reefer Monitoring</strong> is applicable for this job type.
                        A reefer plug session will be created automatically after gate-in.
                    </div>

                    {{-- Reefer service type — required when a reefer plug session will be
                         created (laden + reefer equipment). The operator must choose the
                         billing category up front; it is never silently defaulted. --}}
                    {{-- Reefer machinery: operating, or NOR.

                         A reefer carrying dry cargo with the compressor off is a
                         Non-Operating Reefer, and it is ordinary practice. It
                         needs no service type, no plug session and no PTI.

                         Shown for any reefer, not only laden ones: an empty
                         reefer may genuinely be running on a feeder movement.
                         The default follows what arrived -- laden is operating,
                         empty is not -- and either can be changed. --}}
                    @php
                        // The default the comment above describes, actually applied.
                        //
                        // This markup hard-coded `operating`, whatever the cargo
                        // status was, and only the browser corrected it. Any path
                        // that did not fire that sync -- a script error earlier on
                        // the page, a field filled programmatically -- submitted an
                        // *empty* reefer as operating. The server then honours what
                        // it is sent, so its own "empty defaults to NOR" rule never
                        // ran, and the box demanded a PTI nobody was ever going to
                        // perform on machinery nobody was going to switch on.
                        //
                        // Both ends now read the same rule: laden runs, empty does
                        // not, and the operator can say otherwise either way.
                        $cargoIn      = old('cargo_status', 'empty');
                        $reeferModeIn = old('reefer_mode', $cargoIn === 'laden' ? 'operating' : 'non_operating');
                    @endphp
                    <div id="reeferModeBlock" class="mt-3 d-none">
                        <label class="form-label fw-semibold">Reefer Machinery</label>
                        <div class="d-flex flex-column gap-1">
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="reefer_mode"
                                       id="reeferModeOperating" value="operating"
                                       @checked($reeferModeIn === 'operating')>
                                <label class="form-check-label" for="reeferModeOperating">
                                    <strong>Operating</strong>
                                    <span class="text-muted small d-block">
                                        Machinery running - service type, plug session and PTI apply.
                                    </span>
                                </label>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="reefer_mode"
                                       id="reeferModeNor" value="non_operating"
                                       @checked($reeferModeIn === 'non_operating')>
                                <label class="form-check-label" for="reeferModeNor">
                                    <strong>Non-Operating (NOR)</strong>
                                    <span class="text-muted small d-block">
                                        Dry cargo in a reefer box, machinery off - no plug, no PTI.
                                    </span>
                                </label>
                            </div>
                        </div>
                        @error('reefer_mode')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>

                    <div id="reeferServiceBlock" class="mt-3 d-none">
                        <label class="form-label fw-semibold">
                            Reefer Service Type <span class="text-danger">*</span>
                        </label>
                        <select name="reefer_service_type" id="reeferServiceType" class="form-select @error('reefer_service_type') is-invalid @enderror">
                            <option value="">- Select Service Type -</option>
                            <option value="pti" @selected(old('reefer_service_type') === 'pti')>Short-Term PTI (hourly)</option>
                            <option value="long_term" @selected(old('reefer_service_type') === 'long_term')>Long-Term Electricity (daily)</option>
                        </select>
                        <div class="form-text">
                            Short-Term PTI is billed hourly (usually USD); Long-Term electricity is billed daily (usually LKR).
                        </div>
                        @error('reefer_service_type')
                            <div class="invalid-feedback d-block">{{ $message }}</div>
                        @enderror
                    </div>

                    {{-- Cargo Transfer notice --}}
                    <div id="cargoTransferNotice" class="alert alert-warning small py-2 mt-3 d-none">
                        <i class="bi bi-arrow-left-right me-1"></i>
                        <strong>Cargo Transfer</strong> job - after gate-in, complete the swap from
                        <a href="{{ route('yard.cargo-transfers.index') }}" class="alert-link">Yard → Cargo Transfers</a>
                        (this box will appear under “Awaiting Cargo Transfer”).
                    </div>

                    <div class="mt-3 d-grid">
                        <button type="button" id="btnSubmitGateIn" class="btn btn-primary btn-lg">
                            <i class="bi bi-box-arrow-in-right me-2"></i>Record Gate In
                        </button>
                        <button type="submit" id="btnSubmitGateInReal" class="d-none"></button>
                    </div>
                </form>
            </div>
        </div>

        {{-- ── Gate Out Card ─────────────────────────────────────────── --}}
        <div class="card content-card d-none" id="gateOutCard">
            <div class="card-header bg-success text-white">
                <i class="bi bi-box-arrow-right me-2"></i>Gate Out - Container Departure
            </div>
            <div class="card-body">
                <form method="POST" action="{{ route('yard.gate.out') }}" id="gateOutForm" enctype="multipart/form-data">
                    @csrf
                    <input type="hidden" name="movement_type" value="out">
                    @php $gateOutCaptureId = (($prefill['capture_id'] ?? null) && isset($guardCapture) && $guardCapture?->direction === 'gate_out') ? $prefill['capture_id'] : ''; @endphp
                    <input type="hidden" name="guard_capture_id" id="gateOutGuardCaptureId" value="{{ $gateOutCaptureId }}">
                    @if($companySetting?->enable_guard_post)
                    <div id="gpStatusOut" class="mb-2 d-none"></div>
                    {{-- rich verification panel injected here on the type / OCR-scan path --}}
                    <div id="gpPanelSlotOut"></div>
                    @endif

                    <div id="gateOutMissingWarn" class="alert alert-warning py-2 small d-none">
                        <i class="bi bi-exclamation-triangle-fill me-1"></i>
                        This container from the guard capture isn't on record in the yard - verify it before releasing.
                    </div>

                    {{-- ── Guard Post Verification Panel (Gate Out) ──────────── --}}
                    @if(isset($guardCapture) && $guardCapture && $guardCapture->direction === 'gate_out')
                    @include('yard.partials.guard-post-panel', ['guardCapture' => $guardCapture, 'rescan' => true])
                    @endif

                    @if($errors->any())
                    <div class="alert alert-danger py-2 small">
                        <strong><i class="bi bi-exclamation-triangle me-1"></i>Please fix the following:</strong>
                        <ul class="mb-0 mt-1 ps-3">
                            @foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach
                        </ul>
                    </div>
                    @endif

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 1 — Container (always visible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="gate-section-hdr mb-2" style="background:#eff6ff;border-left:3px solid #3b82f6;">
                        <i class="bi bi-box-seam text-primary"></i>
                        <span class="fw-semibold text-primary" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Container</span>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Container Number <span class="text-danger">*</span></label>
                        <div class="input-group">
                            <select name="container_no" id="containerSearch" class="form-select" required style="min-width:0;flex:1;"></select>
                            <button type="button" class="btn btn-outline-secondary" id="ocrBtnOut" title="Scan container with camera">
                                <i class="bi bi-camera" id="ocrIconOut"></i>
                            </button>
                            {{-- Hidden — kept for OCR path which programmatically clicks it to trigger lookup --}}
                            <button type="button" class="btn btn-outline-primary d-none" id="containerSearchBtn"><i class="bi bi-search"></i></button>
                        </div>
                        {{-- Hidden file input for Gate-Out OCR camera (trigger only) --}}
                        <input type="file" id="ocrInputOut" accept="image/*" capture="environment" class="d-none">
                        <input type="file" id="containerOcrHolderOut" name="container_ocr_image" class="d-none">
                        <div id="checkDigitWarnOut" class="mt-1 small d-none">
                            <span class="badge" style="background:#fef3c7;color:#92400e;">
                                <i class="bi bi-exclamation-triangle-fill me-1"></i>Invalid check digit - please verify number
                            </span>
                        </div>
                        <div class="form-text text-muted" style="font-size:.72rem;">Enter and search to confirm the container is in yard.</div>
                        <div id="containerOcrChipOut" class="mt-1 d-none">
                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:.7rem;">
                                <i class="bi bi-camera-fill me-1"></i><span id="containerOcrChipOutText">Image captured</span>
                            </span>
                        </div>
                    </div>
                    <div id="ocrResultOut" class="mb-2 small d-none"></div>
                    <div id="containerInfoBox" class="mb-3 d-none"></div>

                    <div id="outGradeRow" class="mb-3 d-none">
                        <label class="form-label fw-semibold">Container Grade</label>
                        <select name="grade_id" id="outGradeSelect" class="form-select s2-grade">
                            <option value="">- Not Set -</option>
                            @foreach($grades as $grade)
                            <option value="{{ $grade->id }}"
                                    data-code="{{ $grade->code }}"
                                    data-name="{{ $grade->name }}"
                                    data-color="{{ $grade->color ?? 'secondary' }}">{{ $grade->code }} - {{ $grade->name }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">Override the container's grade classification for this gate-out if needed.</div>
                    </div>

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 2 — Export Information (collapsible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="mb-3">
                    <div class="gate-section-hdr gate-section-collapse rounded-top mb-0"
                         style="background:#ecfeff;border-left:3px solid #0ea5e9;"
                         data-bs-toggle="collapse" data-bs-target="#outExportSection"
                         aria-expanded="false" role="button">
                        <span>
                            <i class="bi bi-send text-info me-2"></i>
                            <span class="fw-semibold text-info" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Export Information</span>
                            <span class="badge bg-secondary-subtle text-secondary fw-normal ms-2" style="font-size:.65rem;text-transform:none;">Optional</span>
                        </span>
                        <i class="bi bi-chevron-down text-info collapse-chevron"></i>
                    </div>
                    <div class="collapse" id="outExportSection">
                        <div class="rounded-bottom p-3" style="border:1px solid #0ea5e9;border-top:none;">
                            <div class="row g-3">
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Gate-Out Purpose</label>
                                    <select name="gate_out_purpose" class="form-select">
                                        <option value="">- Select purpose -</option>
                                        @foreach($gateOutPurposes as $p)
                                            <option value="{{ $p->job_type_code }}" data-booking="{{ $p->booking_applicable ? '1' : '0' }}">{{ $p->job_type_name }}</option>
                                        @endforeach
                                    </select>
                                    {{-- Filled by applyRentalPurpose() when the container is out on a letting. --}}
                                    <div id="purposeRentalNote" class="form-text text-primary d-none mt-1" style="font-size:.75rem;"></div>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Booking / EDO <span class="text-muted small fw-normal">(export release)</span></label>
                                    <select name="container_booking_id" class="form-select">
                                        <option value="">- None -</option>
                                        @foreach($openBookings as $bk)
                                            <option value="{{ $bk->id }}">{{ $bk->booking_no }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Loading Vessel</label>
                                    <input type="text" name="loading_vessel" class="form-control" placeholder="Loading vessel name">
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Voyage No.</label>
                                    <input type="text" name="loading_voyage" class="form-control" placeholder="e.g. 002E">
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Sailing Date</label>
                                    <input type="date" name="sailing_date" class="form-control">
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Shipper</label>
                                    <input type="text" name="shipper" class="form-control" placeholder="Shipper name">
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Release Order No.</label>
                                    <input type="text" name="release_order" class="form-control" placeholder="RO-XXXX">
                                </div>
                                <div class="col-6">
                                    <label class="form-label fw-semibold">Seal Number</label>
                                    <input type="text" name="seal_no" id="sealNoOut" class="form-control" placeholder="Optional">
                                    {{-- Where the pre-filled seal came from (the visit's gate-in). --}}
                                    <div class="form-text d-none" id="sealSourceOut"></div>
                                    {{-- Shown only when the clerk changes the seal the box arrived with (D9). --}}
                                    <div class="mt-2 d-none" id="sealChangeWrapOut">
                                        <div class="alert alert-warning py-1 px-2 small mb-1">
                                            <i class="bi bi-exclamation-triangle me-1"></i>
                                            This box arrived with seal <strong class="font-monospace" id="sealChangeArrivalOut"></strong>.
                                            A different seal at gate-out needs a reason.
                                        </div>
                                        <label class="form-label fw-semibold small mb-1" for="sealChangeReasonOut">
                                            Reason the seal is different <span class="text-danger">*</span>
                                        </label>
                                        <input type="text" name="seal_change_reason" id="sealChangeReasonOut" class="form-control form-control-sm"
                                               maxlength="255" placeholder="e.g. customs examination, seal broken, re-sealed by the line">
                                    </div>
                                    @if($companySetting?->require_seal_for_laden)
                                    <div class="mt-2 d-none" id="noSealWrapOut">
                                        <label class="form-label fw-semibold small mb-1">No-seal reason
                                            <span class="text-muted fw-normal">- required for this laden box if you leave the seal blank</span>
                                        </label>
                                        <select name="no_seal_reason" id="noSealReasonOut" class="form-select form-select-sm">
                                            <option value="">- Select reason -</option>
                                            <option value="lcl">LCL / groupage</option>
                                            <option value="customs_exam">Customs examination</option>
                                            <option value="broken_missing">Seal broken / missing</option>
                                            <option value="special_equipment">Special equipment (flat rack / open top / tank)</option>
                                            <option value="other">Other</option>
                                        </select>
                                    </div>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                    </div>{{-- end Export Information wrapper --}}

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 3 — Transport Details (always visible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="gate-section-hdr mb-2" style="background:#f3f4f6;border-left:3px solid #6b7280;">
                        <i class="bi bi-truck text-secondary"></i>
                        <span class="fw-semibold text-secondary" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Transport Details</span>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Truck / Vehicle Plate <span class="text-danger">*</span></label>
                            <div class="input-group">
                                <input type="text" name="vehicle_plate" id="vehiclePlateOut" class="form-control text-uppercase" placeholder="e.g. JHQ 5678" autocomplete="off">
                                <button type="button" class="btn btn-outline-secondary" id="plateOcrBtnOut" title="Scan plate with camera">
                                    <i class="bi bi-camera"></i>
                                </button>
                            </div>
                            <input type="file" id="plateOcrInputOut" accept="image/*" capture="environment" class="d-none">
                            <input type="file" id="plateOcrHolderOut" name="plate_ocr_image" class="d-none">
                            <div id="plateOcrResultOut" class="mt-1 small d-none"></div>
                            <div id="plateOcrChipOut" class="mt-1 d-none">
                                <span class="badge bg-primary-subtle text-primary border border-primary-subtle" style="font-size:.7rem;">
                                    <i class="bi bi-camera-fill me-1"></i><span id="plateOcrChipOutText">Image captured</span>
                                </span>
                            </div>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">
                                Transporter
                                <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">Optional</span>
                            </label>
                            <select name="transporter_id" class="form-select s2-code" data-s2-sel="name">
                                <option value="">- Select Transporter -</option>
                                @foreach($transporters as $t)
                                <option value="{{ $t->id }}" data-code="{{ $t->code }}" data-name="{{ $t->name }}">
                                    {{ $t->code }} - {{ $t->name }}
                                </option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">Driver Name <span class="text-danger">*</span></label>
                            <input type="text" name="driver_name" id="driverNameOut" autocomplete="off" class="form-control" placeholder="Driver's name">
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">Driver IC/Passport <span class="text-danger">*</span></label>
                            <input type="text" name="driver_ic" id="driverIcOut" autocomplete="off" class="form-control" placeholder="ID number">
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-semibold">
                                Driver Phone
                                <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">Optional</span>
                            </label>
                            <input type="text" name="driver_phone" id="driverPhoneOut" autocomplete="off" class="form-control" placeholder="+60 12-345 6789">
                        </div>
                    </div>

                    {{-- ═══════════════════════════════════════════════════════
                         SECTION 4 — Remarks & Date/Time (always visible)
                    ════════════════════════════════════════════════════════ --}}
                    <div class="gate-section-hdr mb-2" style="background:#f8f9fa;border-left:3px solid #9ca3af;">
                        <i class="bi bi-calendar-event text-secondary"></i>
                        <span class="fw-semibold text-secondary" style="font-size:.8rem;letter-spacing:.04em;text-transform:uppercase;">Remarks &amp; Date / Time</span>
                    </div>
                    <div class="row g-3 mb-3">
                        <div class="col-12">
                            <label class="form-label fw-semibold">Remarks</label>
                            <textarea name="remarks" class="form-control" rows="2" placeholder="Any remarks…"></textarea>
                        </div>
                        <div class="col-12">
                            <label class="form-label fw-semibold">Gate Out Date &amp; Time
                                @cannot('yard.backdate')
                                    <span class="badge bg-secondary-subtle text-secondary fw-normal ms-1" style="font-size:.7rem;">
                                        <i class="bi bi-lock me-1"></i>Auto
                                    </span>
                                @endcannot
                            </label>
                            <input type="text" name="gate_out_time" id="gateOutTime"
                                   class="form-control" autocomplete="off"
                                   {{ auth()->user()->can('yard.backdate') ? '' : 'readonly' }}>
                            @cannot('yard.backdate')
                                <div class="form-text text-muted" style="font-size:.72rem;">
                                    <i class="bi bi-info-circle me-1"></i>Date/time is set automatically.
                                </div>
                            @endcannot
                        </div>
                    </div>

                    {{-- ── Photo Evidence ───────────────────────────────────── --}}
                    <div class="mt-1">
                        <label class="form-label fw-semibold">
                            <i class="bi bi-camera me-1 text-success"></i>Photo Evidence
                            <span class="text-muted fw-normal small">(optional, max 5)</span>
                            <span id="outPhotoCounter" class="badge bg-secondary-subtle text-secondary ms-1">0 / 5</span>
                        </label>
                        <input type="file" id="outPhotoInput" multiple accept="image/*" class="d-none">
                        <input type="file" id="outCameraInput" accept="image/*" capture="environment" class="d-none">
                        <div id="outDropZone" class="border border-2 rounded-3 text-center p-3 mb-2"
                             style="border-color:#dee2e6!important;border-style:dashed!important;cursor:pointer;transition:background .2s;">
                            <div class="d-flex justify-content-center gap-2 flex-wrap">
                                <button type="button" class="btn btn-sm btn-outline-primary" id="outBrowseBtn"><i class="bi bi-folder2-open me-1"></i>Browse</button>
                                <button type="button" class="btn btn-sm btn-outline-success" id="outCameraBtn"><i class="bi bi-camera me-1"></i>Camera</button>
                            </div>
                            <div class="text-muted mt-1" style="font-size:.72rem;">or drag &amp; drop images here &nbsp;·&nbsp; max 5 MB each</div>
                        </div>
                        <div id="outPhotoError" class="alert alert-danger py-1 small d-none mb-2"></div>
                        <div class="row g-1" id="outPhotoPreview"></div>
                    </div>

                    <div class="mt-3 d-grid">
                        <button type="button" id="btnSubmitGateOut" class="btn btn-success btn-lg">
                            <i class="bi bi-box-arrow-right me-2"></i>Record Gate Out
                        </button>
                        <button type="submit" id="btnSubmitGateOutReal" class="d-none"></button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Recent Movements -->
    <div class="col-lg-6">
        <div class="card content-card">
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <span class="text-nowrap"><i class="bi bi-clock-history me-2 text-primary"></i>Gate Movements</span>
                {{-- Search bar --}}
                <form method="GET" action="{{ route('yard.gate') }}" class="d-flex gap-1 flex-grow-1" style="max-width:260px;">
                    @if(request('tab'))
                        <input type="hidden" name="tab" value="{{ request('tab') }}">
                    @endif
                    <input type="text" name="search" value="{{ $search }}"
                           class="form-control form-control-sm font-monospace"
                           placeholder="Search container…" autocomplete="off"
                           style="font-size:.75rem;" maxlength="11">
                    <button class="btn btn-sm btn-outline-primary px-2" type="submit" title="Search"><i class="bi bi-search"></i></button>
                    @if($search)
                    <a href="{{ route('yard.gate') }}{{ request('tab') ? '?tab='.request('tab') : '' }}" class="btn btn-sm btn-outline-secondary px-2" title="Clear"><i class="bi bi-x-lg"></i></a>
                    @endif
                </form>
                <span class="badge bg-primary rounded-pill text-nowrap">{{ $recentMovements->count() }}</span>
            </div>
            <div class="card-body p-0" style="max-height:680px;overflow-y:auto;">
                <div class="list-group list-group-flush">
                    @forelse($recentMovements as $mv)
                    @php
                        $mvTime = $mv->gate_in_time ?? $mv->gate_out_time;

                        // Both ends of *this row's own visit*, paired from the
                        // gate ledger. The departure branch used to subtract
                        // `containers.gate_in_date` from the movement's
                        // gate-out time -- one operand from the ledger, one
                        // from the projection -- so a drifted master gave a
                        // number neither source would produce alone, and for a
                        // container that had since returned the master held a
                        // *different visit's* arrival: a March departure
                        // measured against a September arrival.
                        //
                        // The arrival branch was wrong in its own way. It
                        // always counted to now() and always said "in yard",
                        // so a gate-in row for a box that left weeks ago kept
                        // accruing days and claimed it was still here.
                        $visit     = $movementVisits[$mv->id] ?? null;
                        $arrival   = $visit['arrival']   ?? null;
                        $departure = $visit['departure'] ?? null;

                        $days = \App\Support\DaysInYard::between($arrival, $departure);

                        // Elapsed time, not billable days: in and out the same
                        // day is 0 here and 1 chargeable day on the invoice.
                        $daysLabel = $days === null
                            ? null
                            : $days . 'd ' . ($departure ? 'stayed' : 'in yard');

                        $daysColor = $departure
                            ? 'bg-success-subtle text-success'
                            : ($days >= 30 ? 'bg-danger-subtle text-danger' : 'bg-primary-subtle text-primary');
                    @endphp
                    <div class="list-group-item px-3 py-2">
                        <div class="d-flex align-items-center gap-2">
                            <div class="text-muted text-center" style="min-width:52px;font-size:.7rem;line-height:1.2;">
                                <div>{{ $mvTime?->format('d M') }}</div>
                                <div class="fw-semibold text-dark">{{ $mvTime?->format('H:i') }}</div>
                            </div>
                            <div class="flex-grow-1 overflow-hidden">
                                <div class="d-flex align-items-center gap-1 flex-wrap">
                                    <span class="font-monospace fw-semibold small">{{ $mv->container_no }}</span>
                                    <span class="badge bg-secondary-subtle text-secondary {{ in_array($mv->container_type, ['RF','RH']) ? 'badge-reefer' : '' }}" style="font-size:.62rem;">{{ $mv->size }}' {{ $mv->container_type }}</span>
                                    @if($mv->movement_type === 'in')
                                        <span class="badge bg-primary-subtle text-primary" style="font-size:.62rem;"><i class="bi bi-arrow-down-circle"></i> In</span>
                                    @else
                                        <span class="badge bg-success-subtle text-success" style="font-size:.62rem;"><i class="bi bi-arrow-up-circle"></i> Out</span>
                                    @endif
                                    @if($daysLabel)
                                        <span class="badge border {{ $daysColor }}" style="font-size:.6rem;">{{ $daysLabel }}</span>
                                    @endif
                                    @if($mv->cargo_status)
                                    <span class="badge rounded-pill {{ strtolower($mv->cargo_status) === 'laden' ? 'bg-warning-subtle text-warning-emphasis' : 'bg-success-subtle text-success' }}" style="font-size:.6rem;">
                                        {{ strtolower($mv->cargo_status) === 'laden' ? 'Laden' : 'Empty' }}
                                    </span>
                                    @endif
                                    @if($mv->location_zone)
                                        <span class="badge rounded-pill" style="font-size:.58rem;background:#e0e7ff;color:#3730a3;">
                                            {{ $mv->location_zone }}-{{ $mv->location_row }}{{ $mv->location_bay }}-T{{ $mv->location_tier }}
                                        </span>
                                    @endif
                                </div>
                                <div class="text-muted text-truncate" style="font-size:.7rem;">
                                    {{-- partyLabel(), not the visit customer: a rental release went out with a renter. --}}
                                    {{ $mv->partyLabel() }}@if($mv->vehicle_plate) &nbsp;·&nbsp; {{ $mv->vehicle_plate }}@endif
                                </div>
                            </div>
                            <div class="d-flex align-items-center gap-1 flex-shrink-0">
                                <a href="{{ route('yard.movements.gate-pass', $mv) }}" target="_blank"
                                   class="btn btn-sm {{ $mv->movement_type === 'out' ? 'btn-outline-success' : 'btn-outline-primary' }}"
                                   style="font-size:.65rem;width:26px;height:26px;padding:0;display:flex;align-items:center;justify-content:center;" title="{{ $mv->movement_type === 'out' ? 'Gate Pass' : 'Inward Gate Pass' }}">
                                    <i class="bi bi-printer"></i>
                                </a>
                                @if($mv->driver_phone && \Illuminate\Support\Facades\Route::has('yard.movements.wa-gatepass') && \App\Models\CompanySetting::current()->enable_gatepass_whatsapp)
                                    {{-- Routes through the server so each send refreshes the link's 7-day window. --}}
                                    <a href="{{ route('yard.movements.wa-gatepass', $mv) }}" target="_blank" rel="noopener"
                                       class="btn btn-success btn-sm"
                                       style="font-size:.65rem;width:26px;height:26px;padding:0;display:flex;align-items:center;justify-content:center;" title="Send gate pass to driver via WhatsApp">
                                        <i class="bi bi-whatsapp"></i>
                                    </a>
                                @endif
                                <a href="{{ route('yard.movements.edit', $mv) }}"
                                   class="btn btn-outline-secondary btn-sm"
                                   style="font-size:.65rem;width:26px;height:26px;padding:0;display:flex;align-items:center;justify-content:center;" title="Edit">
                                    <i class="bi bi-pencil"></i>
                                </a>
                                @can('yard.movement-delete')
                                <button type="button" class="btn btn-outline-danger btn-sm js-mv-delete"
                                        style="font-size:.65rem;width:26px;height:26px;padding:0;display:flex;align-items:center;justify-content:center;"
                                        title="Delete movement"
                                        data-check-url="{{ route('yard.movements.delete-check', $mv) }}"
                                        data-delete-url="{{ route('yard.movements.destroy', $mv) }}">
                                    <i class="bi bi-trash"></i>
                                </button>
                                @endcan
                            </div>
                        </div>
                    </div>
                    @empty
                    <div class="list-group-item text-center text-muted small py-4">
                        @if($search)
                            No movements found for <strong class="font-monospace">{{ $search }}</strong>.
                        @else
                            No gate movements recorded yet.
                        @endif
                    </div>
                    @endforelse
                </div>
            </div>
            @php $inCount = $recentMovements->where('movement_type','in')->count(); $outCount = $recentMovements->where('movement_type','out')->count(); @endphp
            <div class="card-footer bg-white">
                <div class="row text-center small">
                    <div class="col"><div class="text-muted">Gate-In</div><strong class="text-primary">{{ $inCount }}</strong></div>
                    <div class="col border-start border-end"><div class="text-muted">Gate-Out</div><strong class="text-success">{{ $outCount }}</strong></div>
                    <div class="col"><div class="text-muted">{{ $search ? 'Found' : 'Shown' }}</div><strong>{{ $recentMovements->count() }}</strong></div>
                </div>
            </div>
        </div>
    </div>

</div>

{{-- ── Guard Post lightbox modal (shared by Gate In + Gate Out panels) ─────── --}}
@if($companySetting?->enable_guard_post)
<div class="modal fade" id="gpLightboxModal" tabindex="-1">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content bg-dark border-0">
            <div class="modal-header border-0 py-2">
                <span class="text-white small fw-semibold" id="gpLightboxTitle"></span>
                <div class="d-flex align-items-center gap-2 ms-auto">
                    <button type="button" class="btn btn-sm btn-outline-light" id="gpLightboxPrev">
                        <i class="bi bi-chevron-left"></i>
                    </button>
                    <button type="button" class="btn btn-sm btn-outline-light" id="gpLightboxNext">
                        <i class="bi bi-chevron-right"></i>
                    </button>
                    <a href="#" target="_blank" class="btn btn-sm btn-outline-light" id="gpLightboxOpen" title="Open full size">
                        <i class="bi bi-arrows-fullscreen"></i>
                    </a>
                    <button type="button" class="btn-close btn-close-white ms-1" data-bs-dismiss="modal"></button>
                </div>
            </div>
            <div class="modal-body p-0 text-center">
                <img id="gpLightboxImg" src="" alt="" class="img-fluid"
                     style="max-height:75vh;object-fit:contain;background:#111;">
            </div>
        </div>
    </div>
</div>
@endif

{{-- ── Gate In confirmation modal ─────────────────────────────────────────── --}}
<div class="modal fade" id="confirmGateInModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border:2px solid #3b82f6;">
            <div class="modal-header bg-primary text-white py-2">
                <h6 class="modal-title mb-0"><i class="bi bi-box-arrow-in-right me-2"></i>Confirm Gate In</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <p class="mb-2 text-muted">You are about to record a</p>
                <p class="mb-3"><span class="badge bg-primary" style="font-size:1rem;padding:.5rem 1.2rem;letter-spacing:.05em;">GATE IN - ARRIVAL</span></p>
                <p class="mb-1 text-muted small">Container:</p>
                <p class="font-monospace fw-bold mb-3" style="font-size:1.4rem;" id="confirmInContainerNo">-</p>
                <p class="text-muted small mb-0">Please confirm this is a container <strong>arriving</strong> into the yard.</p>
                <div id="confirmGateInWarnings" class="mt-3 text-start"></div>
            </div>
            <div class="modal-footer py-2 justify-content-center gap-3">
                <button type="button" class="btn btn-outline-secondary px-4" data-bs-dismiss="modal">
                    <i class="bi bi-x-circle me-1"></i>Cancel
                </button>
                <button type="button" class="btn btn-primary px-4" id="confirmGateInBtn">
                    <i class="bi bi-check-circle me-1"></i>Yes, Record Gate In
                </button>
            </div>
        </div>
    </div>
</div>

{{-- ── Gate Out confirmation modal ─────────────────────────────────────────── --}}
<div class="modal fade" id="confirmGateOutModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content" style="border:2px solid #22c55e;">
            <div class="modal-header bg-success text-white py-2">
                <h6 class="modal-title mb-0"><i class="bi bi-box-arrow-right me-2"></i>Confirm Gate Out</h6>
                <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body text-center py-4">
                <p class="mb-2 text-muted">You are about to record a</p>
                <p class="mb-3"><span class="badge bg-success" style="font-size:1rem;padding:.5rem 1.2rem;letter-spacing:.05em;">GATE OUT - DEPARTURE</span></p>
                <p class="mb-1 text-muted small">Container:</p>
                <p class="font-monospace fw-bold mb-3" style="font-size:1.4rem;" id="confirmOutContainerNo">-</p>
                <p class="text-muted small mb-0">Please confirm this container is <strong>departing</strong> from the yard.</p>
                {{-- Open sub jobs (D5): said again here, where the clerk commits. Filled from the lookup. --}}
                <div id="confirmOutSubJobs" class="alert alert-warning text-start small mt-3 mb-0 d-none">
                    <div class="fw-semibold mb-1"><i class="bi bi-exclamation-triangle me-1"></i>Open sub jobs</div>
                    <div>The container can leave, but its main job stays open (<strong>Awaiting Sub Jobs</strong>) until these are closed:</div>
                    <ul class="mb-0 mt-1 ps-3" id="confirmOutSubJobsList"></ul>
                </div>
            </div>
            <div class="modal-footer py-2 justify-content-center gap-3">
                <button type="button" class="btn btn-outline-secondary px-4" data-bs-dismiss="modal">
                    <i class="bi bi-x-circle me-1"></i>Cancel
                </button>
                <button type="button" class="btn btn-success px-4" id="confirmGateOutBtn">
                    <i class="bi bi-check-circle me-1"></i>Yes, Record Gate Out
                </button>
            </div>
        </div>
    </div>
</div>

@endsection

@push('styles')
<style>
/* ── Gate mode switcher ────────────────────────────────────────────────────── */
.gate-mode-btn { min-width: 160px; font-weight: 600; letter-spacing: .02em; }
.gate-mode-bar {
    display: flex; align-items: center; gap: .4rem;
    padding: .65rem 1rem; border-radius: .5rem;
    border-left: 5px solid transparent; font-size: .9rem;
    transition: background .25s, border-color .25s, color .25s;
}
.gate-mode-bar-in  { background: #dbeafe; border-color: #3b82f6; color: #1e3a8a; }
.gate-mode-bar-out { background: #dcfce7; border-color: #22c55e; color: #14532d; }

/* ── Section header bands ──────────────────────────────────────────────────── */
.gate-section-hdr {
    display: flex;
    align-items: center;
    gap: .5rem;
    padding: .45rem .75rem;
    border-radius: .375rem;
}
.gate-section-collapse {
    cursor: pointer;
    border-radius: .375rem .375rem 0 0 !important;
    user-select: none;
    justify-content: space-between;
}
.gate-section-collapse:hover { filter: brightness(.97); }
.collapse-chevron { font-size: .9rem; transition: transform .2s ease; }
.gate-section-collapse[aria-expanded="true"] .collapse-chevron { transform: rotate(180deg); }

/* ── Zone / slot picker ────────────────────────────────────────────────────── */
.zone-pick-btn { text-align:left; padding:.5rem .75rem; transition: all .15s; }
.zone-pick-btn:hover, .zone-pick-btn.active { background: #eff6ff; border-color: #3b82f6 !important; }
.zone-pick-btn.active { box-shadow: 0 0 0 3px rgba(59,130,246,.2); }
.legend-dot { display:inline-block; width:10px; height:10px; border-radius:2px; margin-right:3px; }
.slot-cell {
    display:inline-flex; flex-direction:column-reverse; align-items:center; gap:2px;
    vertical-align: bottom;
}
.tier-block {
    width:58px; height:22px; border-radius:4px; border:1.5px solid transparent;
    display:flex; align-items:center; justify-content:center;
    font-size:.58rem; font-weight:700; cursor:not-allowed; transition:.12s;
    white-space:nowrap; overflow:hidden; text-overflow:ellipsis;
}
.tier-block.available {
    background:#dcfce7; border-color:#22c55e; color:#166534; cursor:pointer;
}
.tier-block.available:hover { background:#bbf7d0; transform:scale(1.05); }
.tier-block.selected { background:#3b82f6 !important; border-color:#1d4ed8 !important; color:#fff !important; cursor:pointer; }
.tier-block.occupied  { background:#fee2e2; border-color:#ef4444; color:#991b1b; }
.tier-block.reserved  { background:#fef9c3; border-color:#eab308; color:#92400e; }
.tier-block.damaged   { background:#fce7f3; border-color:#ec4899; color:#9d174d; }
.tier-block.in_repair { background:#fce7f3; border-color:#ec4899; color:#9d174d; }
.slot-grid-wrap { display:flex; flex-direction:column; gap:4px; }
.slot-grid-row  { display:flex; align-items:flex-end; gap:4px; }
.slot-row-label { width:28px; font-size:.7rem; font-weight:700; color:#6b7280; text-align:right; padding-right:4px; flex-shrink:0; }
.slot-bay-header { width:58px; text-align:center; font-size:.62rem; color:#9ca3af; font-weight:600; padding-bottom:3px; }

/* EQT select is inside a d-flex wrapper (shared with badge spans); make the
   Select2-generated container grow to fill the remaining space so it aligns
   with the full-width fields above and below it. */
#gateEqtSelect + .select2-container { flex: 1 1 auto; min-width: 0; width: auto !important; }

/* ── Guard Post Verification Panel ──────────────────────────────────────────── */
.gp-panel {
    border: 1.5px solid #86efac;
    border-radius: 10px;
    overflow: hidden;
    background: #fff;
    box-shadow: 0 1px 6px rgba(0,0,0,.06);
}
.gp-panel-hdr {
    background: linear-gradient(90deg, #f0fdf4 0%, #f8fffe 100%);
    padding: 9px 14px;
    display: flex;
    align-items: center;
    gap: 0;
    user-select: none;
    border-bottom: 1px solid #bbf7d0;
}
.gp-panel-hdr:hover { background: #e8fdf0; }
.gp-panel-chevron {
    font-size: .65rem;
    color: #6b7280;
    transition: transform .2s;
    margin-left: 6px;
    flex-shrink: 0;
}
.gp-panel-hdr[aria-expanded="false"] .gp-panel-chevron { transform: rotate(-90deg); }
.gp-ref-badge {
    font-size: .72rem;
    font-family: monospace;
    font-weight: 700;
    background: #dcfce7;
    color: #166534;
    border: 1px solid #86efac;
    border-radius: 4px;
    padding: 1px 7px;
}
.gp-dir-badge {
    font-size: .7rem;
    font-weight: 600;
    border-radius: 4px;
    padding: 1px 7px;
    border: 1px solid;
}
.gp-dir-in  { background:#dbeafe; color:#1e40af; border-color:#93c5fd; }
.gp-dir-out { background:#dcfce7; color:#166534; border-color:#86efac; }

.gp-panel-body {
    padding: 12px 14px 10px;
    background: #fafffe;
}

/* Photo thumbnails */
.gp-photos-row {
    display: flex;
    gap: 10px;
    flex-wrap: wrap;
    margin-bottom: 12px;
}
.gp-thumb {
    width: 88px;
    flex-shrink: 0;
    cursor: pointer;
    border-radius: 7px;
    overflow: hidden;
    border: 1.5px solid #d1fae5;
    background: #f0fdf4;
    transition: border-color .15s, box-shadow .15s;
}
.gp-thumb:hover {
    border-color: #34d399;
    box-shadow: 0 2px 8px rgba(52,211,153,.3);
}
.gp-thumb img {
    width: 100%;
    height: 64px;
    object-fit: cover;
    display: block;
}
.gp-thumb-label {
    font-size: .62rem;
    font-weight: 600;
    color: #374151;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 3px;
    padding: 3px 5px;
    background: #f0fdf4;
    white-space: nowrap;
    overflow: hidden;
}
.gp-rescan-btn {
    display: inline-flex;
    align-items: center;
    padding: 1px 4px;
    border-radius: 4px;
    font-size: .6rem;
    border: 1px solid #6ee7b7;
    background: #d1fae5;
    color: #065f46;
    cursor: pointer;
    flex-shrink: 0;
    transition: background .1s;
    line-height: 1;
}
.gp-rescan-btn:hover { background: #a7f3d0; }

/* Data row */
.gp-data-row {
    display: flex;
    flex-wrap: wrap;
    gap: 8px 18px;
}
.gp-data-cell { display: flex; flex-direction: column; }
.gp-data-lbl  { font-size: .65rem; color: #6b7280; text-transform: uppercase; letter-spacing: .06em; }
.gp-data-val  { font-size: .8rem; font-weight: 600; color: #111; }

/* Notes row */
.gp-notes-row {
    margin-top: 8px;
    padding-top: 8px;
    border-top: 1px solid #d1fae5;
    font-size: .78rem;
}
</style>
@endpush

@push('scripts')
<script>
// ── Toggle Gate In / Gate Out ───────────────────────────────────────────────
const btnIn   = document.getElementById('btnGateIn');
const btnOut  = document.getElementById('btnGateOut');
const cardIn  = document.getElementById('gateInCard');
const cardOut = document.getElementById('gateOutCard');
const modeBar = document.getElementById('gateModeBar');

function activateIn() {
    cardIn.classList.remove('d-none'); cardOut.classList.add('d-none');
    btnIn.classList.replace('btn-outline-primary', 'btn-primary');
    btnOut.classList.replace('btn-success', 'btn-outline-success');
    modeBar.className = 'gate-mode-bar gate-mode-bar-in mb-4';
    modeBar.innerHTML = '<i class="bi bi-box-arrow-in-right me-2 fs-5"></i><span>Recording: <strong>GATE IN</strong> - Container Arrival</span>';
}
function activateOut() {
    cardOut.classList.remove('d-none'); cardIn.classList.add('d-none');
    btnOut.classList.replace('btn-outline-success', 'btn-success');
    btnIn.classList.replace('btn-primary', 'btn-outline-primary');
    modeBar.className = 'gate-mode-bar gate-mode-bar-out mb-4';
    modeBar.innerHTML = '<i class="bi bi-box-arrow-right me-2 fs-5"></i><span>Recording: <strong>GATE OUT</strong> - Container Departure</span>';
}

btnIn.addEventListener('click', activateIn);
btnOut.addEventListener('click', activateOut);

// ── Restore active tab from URL ?tab= param ─────────────────────────────────
(function () {
    const p = new URLSearchParams(window.location.search);
    if (p.get('tab') === 'out') activateOut(); else activateIn();
})();

// ── Gate In submit confirmation ──────────────────────────────────────────────
(function () {
    const submitBtn  = document.getElementById('btnSubmitGateIn');
    const confirmBtn = document.getElementById('confirmGateInBtn');
    const labelEl    = document.getElementById('confirmInContainerNo');

    submitBtn.addEventListener('click', function () {
        const no = document.getElementById('containerNoIn')?.value.trim().toUpperCase() || '';
        // Trigger native HTML5 validation first by attempting a real submit
        if (no.length < 11) { document.getElementById('btnSubmitGateInReal').click(); return; }
        labelEl.textContent = no;

        // ── Empty Return: require return_reason before showing modal ─────────
        const jobSelV   = document.getElementById('jobTypeSelect');
        const jobOptV   = jobSelV && jobSelV.value ? jobSelV.selectedOptions[0] : null;
        if (jobOptV && jobOptV.dataset.isEmptyReturn === '1') {
            const chosen = document.querySelector('input[name="return_reason"]:checked');
            const errEl  = document.getElementById('returnReasonError');
            if (!chosen) {
                if (errEl) errEl.classList.remove('d-none');
                document.getElementById('returnReasonSection')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return; // block modal from opening
            }
            if (errEl) errEl.classList.add('d-none');
        }

        // ── Cross-field validation warnings injected into confirm modal ──────
        const warningsEl = document.getElementById('confirmGateInWarnings');
        if (warningsEl) {
            const jobSel   = document.getElementById('jobTypeSelect');
            const cargoSel = document.getElementById('cargoStatusIn');
            const sealInp  = document.getElementById('sealNoIn');
            const jobOpt   = jobSel && jobSel.value ? jobSel.selectedOptions[0] : null;
            const warns    = [];

            if (jobOpt) {
                const cargoHint = jobOpt.dataset.cargoHint || '';
                const cargoVal  = cargoSel ? cargoSel.value : '';
                const jobName   = jobOpt.dataset.name || '';
                const sealHint  = jobOpt.dataset.sealHint === '1';

                if (cargoHint && cargoVal && cargoHint !== cargoVal) {
                    const expected = cargoHint === 'empty' ? 'Empty' : 'Laden';
                    const actual   = cargoVal  === 'empty' ? 'Empty' : 'Laden';
                    warns.push('<div class="alert alert-danger py-2 px-3 mb-2 small d-flex gap-2 align-items-start">' +
                        '<i class="bi bi-exclamation-octagon-fill flex-shrink-0 mt-1"></i>' +
                        '<span><strong>Cargo status mismatch:</strong> <em>' + jobName + '</em> expects ' +
                        '<strong>' + expected + '</strong> but <strong>' + actual + '</strong> is selected - please verify before proceeding.</span></div>');
                }

                if (sealHint && sealInp && !sealInp.value.trim()) {
                    warns.push('<div class="alert alert-warning py-2 px-3 mb-2 small d-flex gap-2 align-items-start">' +
                        '<i class="bi bi-shield-exclamation flex-shrink-0 mt-1"></i>' +
                        '<span><strong>No seal number entered</strong> - recommended for this job type. You can still proceed.</span></div>');
                }
            }

            warningsEl.innerHTML = warns.join('');
        }

        bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmGateInModal')).show();
    });

    confirmBtn.addEventListener('click', function () {
        bootstrap.Modal.getInstance(document.getElementById('confirmGateInModal')).hide();
        document.getElementById('btnSubmitGateInReal').click();
    });
})();

// ── Gate Out submit confirmation (wired inside the lookup IIFE below) ────────

// ── Initialize AirDatepicker on Gate In / Gate Out datetime inputs ───────────
// Runs synchronously — at this point (bottom of body) DOM is fully rendered
// and all CDN scripts (including AirDatepicker) are already loaded.
(function () {
    var pad = function (n) { return String(n).padStart(2, '0'); };
    var now = new Date();
    var nowStr = now.getFullYear() + '-' + pad(now.getMonth() + 1) + '-' + pad(now.getDate())
              + ' ' + pad(now.getHours()) + ':' + pad(now.getMinutes());

    ['gateInTime', 'gateOutTime'].forEach(function (id) {
        var el = document.getElementById(id);
        if (!el) return;

        if (el.readOnly || typeof AirDatepicker === 'undefined') {
            // Non-admin or picker unavailable: at least show current time as text
            el.value = nowStr;
            return;
        }

        var dp = new AirDatepicker(el, {
            locale:            window.ADP_EN,
            timepicker:        true,
            autoClose:         false,
            dateFormat:        'yyyy-MM-dd',
            timeFormat:        'HH:mm',
            dateTimeSeparator: ' ',
            position:          'bottom left',
            container:         'body',
            onSelect: function () { el.dispatchEvent(new Event('change')); },
        });
        dp.selectDate(new Date());
        dp.setViewDate(new Date());
    });
})();

// ── Container number enforcer ───────────────────────────────────────────────
(function () {
    const inp = document.getElementById('containerNoIn');
    inp.addEventListener('keydown', function (e) {
        const ctrl = e.ctrlKey || e.metaKey;
        const nav  = ['Backspace','Delete','ArrowLeft','ArrowRight','Home','End','Tab','Enter'].includes(e.key);
        if (ctrl || nav) return;
        const pos = this.selectionStart, sel = this.selectionEnd;
        if (this.value.length >= 11 && pos === sel) { e.preventDefault(); return; }
        if (pos < 4) { if (!/^[A-Za-z]$/.test(e.key)) { e.preventDefault(); return; } }
        else         { if (!/^[0-9]$/.test(e.key))     { e.preventDefault(); return; } }
    });
    inp.addEventListener('input', function () {
        const raw = this.value.toUpperCase();
        let out = '', letters = 0, digits = 0;
        for (let i = 0; i < raw.length; i++) {
            if (letters < 4 && /[A-Z]/.test(raw[i])) { out += raw[i]; letters++; }
            else if (letters === 4 && digits < 7 && /[0-9]/.test(raw[i])) { out += raw[i]; digits++; }
            if (out.length >= 11) break;
        }
        this.value = out;
    });
})();

// ── ISO 6346 check-digit validation for manual input ────────────────────────
(function () {
    // Returns true/false for a complete 11-char container number, null otherwise.
    function isoCheckDigitValid(no) {
        if (!/^[A-Z]{4}[0-9]{7}$/.test(no)) return null;
        const v = {A:10,B:12,C:13,D:14,E:15,F:16,G:17,H:18,I:19,J:20,K:21,
                   L:23,M:24,N:25,O:26,P:27,Q:28,R:29,S:30,T:31,U:32,V:34,
                   W:35,X:36,Y:37,Z:38};
        let sum = 0;
        for (let i = 0; i < 10; i++) {
            const ch = no[i];
            sum += (/[A-Z]/.test(ch) ? v[ch] : parseInt(ch, 10)) * Math.pow(2, i);
        }
        return (sum % 11) % 10 === parseInt(no[10], 10);
    }

    function bindCheckDigitWarning(inputId, warnId) {
        const inp  = document.getElementById(inputId);
        const warn = document.getElementById(warnId);
        if (!inp || !warn) return;
        function check() {
            const val = inp.value.trim().toUpperCase();
            const result = isoCheckDigitValid(val);
            // Show warning only when number is complete (11 chars) and invalid
            warn.classList.toggle('d-none', result !== false);
        }
        inp.addEventListener('input', check);
        inp.addEventListener('blur',  check);
    }

    bindCheckDigitWarning('containerNoIn',    'checkDigitWarnIn');
    bindCheckDigitWarning('containerSearch',  'checkDigitWarnOut');

    // Expose so OCR fill can also re-evaluate after populating the field.
    window.reCheckDigitWarnings = function () {
        ['containerNoIn', 'containerSearch'].forEach(function (id) {
            document.getElementById(id)?.dispatchEvent(new Event('input'));
        });
    };
})();

// ── Container Master lookup on Gate-In ──────────────────────────────────────
(function () {
    const inp         = document.getElementById('containerNoIn');
    const infoBox     = document.getElementById('masterLookupInfo');
    const eqtSel      = document.getElementById('gateEqtSelect');
    const customerSel = document.querySelector('#gateInForm select[name="customer_id"]');
    let lastVal       = '';

    async function lookupMaster(val) {
        if (val.length !== 11 || val === lastVal) return;
        lastVal = val;
        try {
            const res  = await fetch('{{ route("containers.master-lookup") }}?container_no=' + encodeURIComponent(val));
            const data = await res.json();
            if (data.found) {
                // Block early if the container is physically present under any
                // disposition (in_yard / available / in_repair / reserved) — it must
                // be gated out before a new gate-in.
                const alreadyInYard = ['in_yard', 'available', 'in_repair', 'reserved'].includes(data.status);
                if (alreadyInYard) {
                    const since = data.gate_in_date ? ' since ' + data.gate_in_date : '';
                    infoBox.className = 'mt-1 small';
                    infoBox.innerHTML =
                        '<div class="alert alert-danger py-2 mb-0 small">' +
                        '<i class="bi bi-exclamation-triangle-fill me-1"></i>' +
                        '<strong>Already in yard' + since + ' (' + data.status.replace('_', ' ') + ').</strong> ' +
                        'Gate-Out must be completed before a new Gate-In.' +
                        '</div>';
                } else if (data.hire_return) {
                    // The renting customer is bringing the box back. Said here,
                    // at the moment the number is typed, because the purpose
                    // and the job both follow from it and the officer should
                    // see why before saving rather than after.
                    const chain = (data.hire_return.job_chain || []).map(function (j) {
                        return '<div><span class="text-muted">' + j.label + ':</span> ' +
                            '<strong class="font-monospace">' + j.job_no + '</strong>' +
                            (j.party ? ' <span class="text-muted">· ' + j.party + '</span>' : '') + '</div>';
                    }).join('');

                    infoBox.className = 'mt-1 small';
                    infoBox.innerHTML =
                        '<div class="alert alert-primary py-2 mb-0 small">' +
                        '<div class="mb-1"><span class="badge bg-primary me-1">' +
                            (data.hire_return.under_lease ? 'On Hire · Rented Out' : 'Rented Out') +
                        '</span>Return from <strong>' + data.hire_return.renter + '</strong>' +
                        ' · out since ' + data.hire_return.on_hire_date +
                        ' &nbsp;<a href="' + data.hire_return.hire_url + '" target="_blank" style="font-size:.72rem;">View Hire →</a></div>' +
                        chain +
                        '<div class="mt-1"><i class="bi bi-info-circle me-1"></i>Job type set to <strong>Hire Return In</strong>; ' +
                        'the arrival is recorded on the rent job and the hire closes automatically.</div>' +
                        '</div>';
                } else {
                    infoBox.className = 'mt-1 small text-success';
                    infoBox.innerHTML = '<i class="bi bi-check-circle me-1"></i>Found in Container Master - profile pre-filled.';
                }

                // Job type follows the rental status rather than being asked
                // for; gateIn() settles the same value server-side, so locking
                // the control only keeps the two in step. Never locked on a
                // container that cannot be gated in at all.
                applyHireReturnJobType(alreadyInYard ? null : (data.hire_return || null));
                // Pre-select equipment type if available
                if (data.equipment_type_id) {
                    if (typeof $ !== 'undefined') {
                        $(eqtSel).val(String(data.equipment_type_id)).trigger('change');
                    } else {
                        eqtSel.value = String(data.equipment_type_id);
                        eqtSel.dispatchEvent(new Event('change'));
                    }
                }
                // Pre-select grade if available
                const gradeSel = document.getElementById('inGradeSelect');
                if (gradeSel && data.grade_id) {
                    if (typeof $ !== 'undefined') $(gradeSel).val(String(data.grade_id)).trigger('change');
                    else gradeSel.value = String(data.grade_id);
                }
                // Fill ventilation from container master (overrides any EQT suggestion)
                window.ventilationFields?.fillFromMaster(data);
                // Pre-fill Customer / Owner if empty — only for master-known containers
                const custHintEl = document.getElementById('hint_customer_id');
                if (customerSel && data.customer_id) {
                    const curVal = typeof $ !== 'undefined' ? $(customerSel).val() : customerSel.value;
                    if (!curVal) {
                        if (typeof $ !== 'undefined') {
                            $(customerSel).val(String(data.customer_id)).trigger('change');
                        } else {
                            customerSel.value = String(data.customer_id);
                        }
                        if (custHintEl) custHintEl.innerHTML = '<span class="text-success"><i class="bi bi-check-circle me-1"></i>Pre-filled from master record</span>';
                    }
                }
                // Fill additional container details from master record
                window.additionalDetails?.fillFromMaster(data);
            } else {
                infoBox.className = 'mt-1 small text-muted';
                infoBox.innerHTML = '<i class="bi bi-info-circle me-1"></i>New container - a master record will be created automatically.';
                applyHireReturnJobType(null);
            }
        } catch (e) {
            infoBox.className = 'd-none';
        }
    }

    /**
     * Select and lock the Hire Return job type, or hand the control back.
     *
     * Called on every lookup, including the misses, so a lock set for one
     * container cannot follow the next one into the form.
     */
    function applyHireReturnJobType(ret) {
        const sel = document.getElementById('jobTypeSelect');
        if (!sel) return;

        const note = document.getElementById('jobTypeHireNote');

        if (ret && ret.suggested_purpose) {
            const opt = sel.querySelector('option[data-job-code="' + ret.suggested_purpose + '"]');
            if (opt) {
                if (typeof $ !== 'undefined') $(sel).val(opt.value).trigger('change');
                else { sel.value = opt.value; sel.dispatchEvent(new Event('change')); }

                // Select2 replaces the control, so disabling the element is not
                // enough; the plugin has its own flag. The value travels in a
                // hidden twin either way, because a disabled control posts
                // nothing.
                if (typeof $ !== 'undefined') $(sel).prop('disabled', true).trigger('change.select2');
                else sel.disabled = true;

                let hidden = document.getElementById('jobTypeLocked');
                if (!hidden) {
                    hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.id   = 'jobTypeLocked';
                    hidden.name = 'job_type_id';
                    sel.parentNode.appendChild(hidden);
                }
                hidden.value = opt.value;

                if (note) {
                    note.innerHTML = '<i class="bi bi-info-circle me-1"></i>Set automatically: returning from hire with <strong>'
                        + ret.renter + '</strong>'
                        + (ret.rent_job_no ? ' on rent job <span class="font-monospace">' + ret.rent_job_no + '</span>' : '')
                        + '.';
                    note.classList.remove('d-none');
                }
                return;
            }
        }

        if (typeof $ !== 'undefined') $(sel).prop('disabled', false).trigger('change.select2');
        else sel.disabled = false;
        document.getElementById('jobTypeLocked')?.remove();
        if (note) { note.innerHTML = ''; note.classList.add('d-none'); }
    }

    inp.addEventListener('input', function () {
        if (this.value.length < 11) {
            infoBox.className = 'd-none';
            lastVal = '';
            // Hand the job type back: the number no longer identifies a
            // container, so nothing justifies holding the control.
            applyHireReturnJobType(null);
            // Reset equipment type
            if (typeof $ !== 'undefined') {
                $(eqtSel).val(null).trigger('change');
            } else {
                eqtSel.value = '';
                eqtSel.dispatchEvent(new Event('change'));
            }
            // Reset customer / owner (clears any master pre-fill so a stale customer
            // from the previous container doesn't carry over to the next scan)
            if (customerSel) {
                if (typeof $ !== 'undefined') {
                    $(customerSel).val(null).trigger('change');
                } else {
                    customerSel.value = '';
                }
            }
            // Clear field-level hints
            const eqtHintEl  = document.getElementById('hint_equipment_type_id');
            const custHintEl = document.getElementById('hint_customer_id');
            if (eqtHintEl)  eqtHintEl.innerHTML  = '';
            if (custHintEl) custHintEl.innerHTML = '';
            // Clear additional details filled by previous master lookup
            window.additionalDetails?.reset();
            window.ventilationFields?.reset();
        }
    });
    inp.addEventListener('blur', function () { lookupMaster(this.value); });
    inp.addEventListener('keydown', function (e) { if (e.key === 'Enter') lookupMaster(this.value); });
})();

// ── Additional Container Details — fill / conflict logic ────────────────────
(function () {
    let masterRecord = null; // stores last master lookup response

    const FIELD_IDS = [
        'add_tare_weight_kg', 'add_gross_weight_kg', 'add_max_payload_kg',
        'add_manufacture_year', 'add_manufacturer',
        'add_owner_code', 'add_owner_name',
        'add_csc_plate_no', 'add_csc_expiry_date',
    ];

    const collapseEl = document.getElementById('inAdditionalSection');
    const badgeEl    = document.getElementById('additionalPrefillBadge');

    function g(id)    { return document.getElementById(id); }
    function hint(id) { return document.getElementById('hint_' + id); }

    function expandSection() {
        bootstrap.Collapse.getOrCreateInstance(collapseEl, { toggle: false }).show();
    }

    function updateBadge(count, source) {
        if (!count) { badgeEl.classList.add('d-none'); return; }
        badgeEl.style.background = ''; badgeEl.style.color = ''; // revert to default inline purple
        badgeEl.textContent = count + ' field' + (count > 1 ? 's' : '') + ' from ' + source;
        badgeEl.classList.remove('d-none');
    }

    function isEmpty(v) {
        return v === null || v === undefined || String(v).trim() === '';
    }

    function valEq(a, b) {
        const sa = String(a).trim(), sb = String(b).trim();
        if (sa.toUpperCase() === sb.toUpperCase()) return true;
        // Date strings (YYYY-MM-DD) must not be compared numerically —
        // parseFloat('2025-12-31') === 2025 which would wrongly equate different dates.
        if (/^\d{4}-\d{2}-\d{2}/.test(sa) || /^\d{4}-\d{2}-\d{2}/.test(sb)) return false;
        const fa = parseFloat(sa), fb = parseFloat(sb);
        return !isNaN(fa) && !isNaN(fb) && Math.abs(fa - fb) < 0.05;
    }

    function clearHint(id) { hint(id).innerHTML = ''; }

    function showMatchHint(id) {
        hint(id).innerHTML =
            '<span class="text-success"><i class="bi bi-check-circle me-1"></i>Matches master record</span>';
    }

    function showConflictHint(id, masterVal) {
        const el = g(id);
        hint(id).innerHTML =
            '<span class="text-warning-emphasis">' +
            '<i class="bi bi-exclamation-triangle me-1"></i>' +
            'Master has <strong>' + masterVal + '</strong> - ' +
            '<button type="button" class="btn btn-link btn-sm p-0 fw-semibold text-warning-emphasis" ' +
            'style="font-size:.72rem;vertical-align:baseline;">' +
            'Use master</button></span>';
        hint(id).querySelector('button').addEventListener('click', function () {
            el.value = masterVal;
            el.dispatchEvent(new Event('input'));
            clearHint(id);
        });
    }

    // Core fill: applies a value to one field, choosing the correct state
    function applyField(id, newVal, masterVal) {
        const el = g(id);
        if (!el || isEmpty(newVal)) return false;
        if (isEmpty(masterVal)) {
            el.value = newVal; clearHint(id);           // State 1: master empty — silent
        } else if (valEq(newVal, masterVal)) {
            el.value = newVal; showMatchHint(id);        // State 2: agrees with master
        } else {
            el.value = newVal; showConflictHint(id, masterVal); // State 3: conflict
        }
        return true;
    }

    // ── Auto-calculate max payload ───────────────────────────────────────────
    function calcPayload() {
        const tare  = parseFloat(g('add_tare_weight_kg')?.value)  || 0;
        const gross = parseFloat(g('add_gross_weight_kg')?.value) || 0;
        const payEl = g('add_max_payload_kg');
        if (!payEl) return;
        if (tare > 0 && gross > tare) {
            payEl.value = Math.round(gross - tare);
        } else if (tare > 0 || gross > 0) {
            payEl.value = ''; // clear stale payload if weights are invalid/incomplete
        }
    }
    g('add_tare_weight_kg')?.addEventListener('input',  calcPayload);
    g('add_gross_weight_kg')?.addEventListener('input', calcPayload);

    // ── Auto-derive owner code from container number ─────────────────────────
    document.getElementById('containerNoIn')?.addEventListener('input', function () {
        const ownerEl = g('add_owner_code');
        if (!ownerEl || ownerEl.value) return; // only fill if empty
        if (this.value.length >= 3) ownerEl.value = this.value.substring(0, 3).toUpperCase();
    });

    // ── Public API ───────────────────────────────────────────────────────────
    window.additionalDetails = {

        fillFromMaster(data) {
            masterRecord = data;
            const map = {
                add_tare_weight_kg:   data.tare_weight_kg,
                add_gross_weight_kg:  data.gross_weight_kg,
                add_max_payload_kg:   data.max_payload_kg,
                add_manufacture_year: data.manufacture_year,
                add_manufacturer:     data.manufacturer,
                add_owner_code:       data.owner_code,
                add_owner_name:       data.owner_name,
                add_csc_plate_no:     data.csc_plate_no,
                add_csc_expiry_date:  data.csc_expiry_date,
            };
            let newlyFilled = 0, conflicts = 0, ocrMatches = 0;
            for (const [id, masterVal] of Object.entries(map)) {
                if (isEmpty(masterVal)) continue;
                const el = g(id);
                if (!el) continue;
                if (isEmpty(el.value)) {
                    el.value = masterVal; clearHint(id); newlyFilled++;
                } else if (valEq(el.value, masterVal)) {
                    showMatchHint(id); ocrMatches++;
                } else {
                    showConflictHint(id, masterVal); conflicts++;
                }
            }
            calcPayload();
            if (newlyFilled > 0) expandSection();
            // Badge reflects the combined state after both OCR and master have contributed
            if (conflicts > 0) {
                badgeEl.style.background = '#fef3c7'; badgeEl.style.color = '#92400e';
                badgeEl.textContent = conflicts + ' conflict' + (conflicts > 1 ? 's' : '') + ' with master - please review';
                badgeEl.classList.remove('d-none');
            } else if (ocrMatches > 0 && newlyFilled === 0) {
                badgeEl.style.background = '#d1fae5'; badgeEl.style.color = '#065f46';
                badgeEl.textContent = 'OCR data matches master record';
                badgeEl.classList.remove('d-none');
            } else if (newlyFilled > 0) {
                updateBadge(newlyFilled, 'master');
            }
        },

        fillFromOcr(ocrData) {
            const map = {
                add_tare_weight_kg:  ocrData.tare_kg,
                add_gross_weight_kg: ocrData.max_gross_kg,
            };
            let filled = 0;
            for (const [id, ocrVal] of Object.entries(map)) {
                if (isEmpty(ocrVal)) continue;
                const masterVal = masterRecord
                    ? (id === 'add_tare_weight_kg' ? masterRecord.tare_weight_kg : masterRecord.gross_weight_kg)
                    : null;
                if (applyField(id, ocrVal, masterVal)) filled++;
            }
            calcPayload();
            if (filled > 0) { expandSection(); updateBadge(filled, 'OCR'); }
        },

        reset() {
            masterRecord = null;
            FIELD_IDS.forEach(id => {
                const el = g(id);
                if (el) el.value = '';
                clearHint(id);
            });
            badgeEl.classList.add('d-none');
            badgeEl.style.background = ''; badgeEl.style.color = '';
        },
    };
})();

// ── Ventilation fields helper (shared across Gate-In handlers) ───────────────
window.ventilationFields = {
    reset() {
        const vtEl = document.getElementById('gateVentType');
        const vcEl = document.getElementById('gateVentCount');
        const vsEl = document.getElementById('gateVentSource');
        if (vtEl) vtEl.value = '';
        if (vcEl) vcEl.value = '';
        if (vsEl) vsEl.textContent = '';
    },
    fillFromMaster(data) {
        const vtEl = document.getElementById('gateVentType');
        const vcEl = document.getElementById('gateVentCount');
        const vsEl = document.getElementById('gateVentSource');
        if (!vtEl) return;
        // Container master values always override what EQT suggested
        if (data.ventilation_type) {
            vtEl.value = data.ventilation_type;
            if (vcEl) vcEl.value = data.vent_count ?? '';
            if (vsEl) vsEl.textContent = data.ventilation_type_source === 'container'
                ? 'From container record' : 'From EQT default';
        }
    },
};

// ── Equipment Type badges ───────────────────────────────────────────────────
(function () {
    const sel = document.getElementById('gateEqtSelect');
    const sizeHid = document.getElementById('gateEqtSize'), typeHid = document.getElementById('gateEqtTypeCode');
    const sizeBadge = document.getElementById('gateEqtSizeBadge'), typeBadge = document.getElementById('gateEqtTypeBadge');

    // Two blocks, two different conditions.
    //
    //   Reefer Machinery  — any reefer box. An empty one may be running on a
    //                       feeder movement, so the question is still asked.
    //   Service Type      — only when a plug session will actually be created:
    //                       reefer + laden + operating. A NOR is never plugged,
    //                       so it is never asked which way to bill the plug.
    //
    // The mode also defaults itself from the cargo status each time that
    // changes, matching what the server does when the field is absent.
    function toggleReeferService() {
        const modeBlock    = document.getElementById('reeferModeBlock');
        const serviceBlock = document.getElementById('reeferServiceBlock');
        if (!serviceBlock) return;

        const isReefer = ['RF', 'RH'].includes((typeHid.value || '').toUpperCase());
        const cargoEl  = document.getElementById('cargoStatusIn');
        const isLaden  = cargoEl && cargoEl.value === 'laden';

        if (modeBlock) modeBlock.classList.toggle('d-none', !isReefer);

        const operating = document.getElementById('reeferModeOperating');
        const nor       = document.getElementById('reeferModeNor');

        // Re-default on a cargo-status change, but never overrule a choice the
        // operator has already made for this cargo status.
        if (isReefer && operating && nor && cargoEl && cargoEl.dataset.reeferSyncedTo !== cargoEl.value) {
            cargoEl.dataset.reeferSyncedTo = cargoEl.value;
            if (isLaden) { operating.checked = true; } else { nor.checked = true; }
        }

        const isOperating = !nor || !nor.checked;
        serviceBlock.classList.toggle('d-none', !(isReefer && isLaden && isOperating));
    }
    window.toggleReeferService = toggleReeferService;

    function applyEqt(opt) {
        const vtEl = document.getElementById('gateVentType');
        const vcEl = document.getElementById('gateVentCount');
        const vsEl = document.getElementById('gateVentSource');
        if (!opt || !opt.value) {
            sizeHid.value = ''; typeHid.value = '';
            sizeBadge.classList.add('d-none'); typeBadge.classList.add('d-none');
            if (vtEl) vtEl.value = '';
            if (vcEl) vcEl.value = '';
            if (vsEl) vsEl.textContent = '';
            toggleReeferService();
            return;
        }
        const isReefer = ['RF', 'RH'].includes(opt.dataset.type);
        sizeHid.value = opt.dataset.size; typeHid.value = opt.dataset.type;
        sizeBadge.textContent = opt.dataset.size + "'"; typeBadge.textContent = opt.dataset.type;
        typeBadge.className = 'badge text-nowrap' + (isReefer ? ' badge-reefer' : ' bg-info-subtle text-info');
        sizeBadge.classList.remove('d-none'); typeBadge.classList.remove('d-none');
        // Always sync ventilation from EQT when equipment type is selected or changed
        if (vtEl) {
            vtEl.value = opt.dataset.ventType || '';
            if (vcEl) vcEl.value = opt.dataset.ventType ? (opt.dataset.ventCount || '') : '';
            if (vsEl) vsEl.textContent = opt.dataset.ventType ? 'From EQT' : '';
        }
        toggleReeferService();
    }
    // Select2 fires change via jQuery trigger — must use jQuery .on() not addEventListener
    if (typeof $ !== 'undefined') {
        $(sel).on('change', function () { applyEqt(sel.selectedOptions[0]); });
    } else {
        sel.addEventListener('change', () => applyEqt(sel.selectedOptions[0]));
    }
    // Cargo status also gates the reefer service selector (reefer + laden only)
    const cargoEl = document.getElementById('cargoStatusIn');
    if (cargoEl) cargoEl.addEventListener('change', toggleReeferService);

    // Switching to NOR hides the service type; switching back reveals it.
    ['reeferModeOperating', 'reeferModeNor'].forEach(function (id) {
        const el = document.getElementById(id);
        if (el) el.addEventListener('change', toggleReeferService);
    });
    if (sel.value) applyEqt(sel.selectedOptions[0]);
    toggleReeferService();
})();

// ── Storage Location Slot Picker ─────────────────────────────────────────────
(function () {
    const zoneInput       = document.getElementById('loc_zone');
    const rowInput        = document.getElementById('loc_row');
    const bayInput        = document.getElementById('loc_bay');
    const tierInput       = document.getElementById('loc_tier');
    const selectedDisplay = document.getElementById('selectedSlotDisplay');
    const selectedCode    = document.getElementById('selectedSlotCode');
    const clearBtn        = document.getElementById('clearSlotBtn');
    const zoneSelectorPanel = document.getElementById('zoneSelectorPanel');
    const slotGridPanel   = document.getElementById('slotGridPanel');
    const slotGridContent = document.getElementById('slotGridContent');
    const slotGridLoading = document.getElementById('slotGridLoading');
    const gridZoneLabel   = document.getElementById('gridZoneLabel');
    const backBtn         = document.getElementById('backToZonesBtn');

    let currentZone = null;
    let currentSelectedEl = null;

    const statusClass = {
        empty: 'available', occupied: 'occupied', reserved: 'reserved',
        damaged: 'damaged', in_repair: 'in_repair',
    };

    function showZoneSelector() {
        zoneSelectorPanel.classList.remove('d-none');
        slotGridPanel.classList.add('d-none');
        document.querySelectorAll('.zone-pick-btn').forEach(b => b.classList.remove('active'));
    }

    function clearSelection() {
        zoneInput.value = ''; rowInput.value = ''; bayInput.value = ''; tierInput.value = '';
        selectedDisplay.classList.add('d-none');
        showZoneSelector();
        currentSelectedEl = null;
    }

    clearBtn.addEventListener('click', clearSelection);
    backBtn.addEventListener('click', () => { showZoneSelector(); });

    // Zone card click — load slot grid
    document.querySelectorAll('.zone-pick-btn').forEach(btn => {
        btn.addEventListener('click', function () {
            document.querySelectorAll('.zone-pick-btn').forEach(b => b.classList.remove('active'));
            this.classList.add('active');
            loadZoneGrid(this.dataset.zone, this.dataset.name);
        });
    });

    async function loadZoneGrid(zoneCode, zoneName) {
        currentZone = zoneCode;
        slotGridContent.innerHTML = '';
        slotGridLoading.classList.remove('d-none');
        zoneSelectorPanel.classList.add('d-none');
        slotGridPanel.classList.remove('d-none');
        gridZoneLabel.textContent = '- ' + zoneName;

        try {
            const url = '{{ rtrim(url("/yard/zones"), "/") }}/' + encodeURIComponent(zoneCode) + '/slots';
            const res = await fetch(url, { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
            const data = await res.json();
            renderGrid(data.slots);
        } catch (e) {
            slotGridContent.innerHTML = '<div class="alert alert-danger small py-2"><i class="bi bi-wifi-off me-1"></i>Failed to load slots. Please try again.</div>';
        } finally {
            slotGridLoading.classList.add('d-none');
        }
    }

    function renderGrid(slots) {
        if (!slots || slots.length === 0) {
            slotGridContent.innerHTML = '<div class="text-muted small py-2"><i class="bi bi-info-circle me-1"></i>No slots configured in this zone.</div>';
            return;
        }

        // Build row × bay → [tiers] map
        const grid = {}, rows = new Set(), bays = new Set();
        slots.forEach(s => {
            rows.add(s.row); bays.add(s.bay);
            if (!grid[s.row]) grid[s.row] = {};
            if (!grid[s.row][s.bay]) grid[s.row][s.bay] = [];
            grid[s.row][s.bay].push(s);
        });

        const sortedRows = [...rows].sort();
        const sortedBays = [...bays].sort((a, b) => a - b);

        let html = '<div class="slot-grid-wrap">';

        // Bay header row
        html += '<div class="slot-grid-row"><div class="slot-row-label"></div>';
        sortedBays.forEach(bay => { html += `<div class="slot-bay-header">Bay ${bay}</div>`; });
        html += '</div>';

        // Data rows
        sortedRows.forEach(row => {
            html += `<div class="slot-grid-row"><div class="slot-row-label">${row}</div>`;
            sortedBays.forEach(bay => {
                const tiers = (grid[row]?.[bay] || []).sort((a, b) => a.tier - b.tier);
                html += '<div class="slot-cell">';
                tiers.forEach(s => {
                    const cls = statusClass[s.status] || 'occupied';
                    const tooltip  = s.status === 'empty'
                        ? `${s.full_code} - Available`
                        : `${s.full_code} - ${s.container_no || s.status}`;
                    const label = s.status === 'empty'
                        ? `T${s.tier}`
                        : `<span style="font-size:.5rem;display:block;">${(s.container_no||'').substring(0,4)}</span>T${s.tier}`;
                    html += `<div class="tier-block ${cls}"
                                  data-zone="${s.zone}" data-row="${s.row}" data-bay="${s.bay}" data-tier="${s.tier}"
                                  data-code="${s.full_code}" data-status="${s.status}"
                                  title="${tooltip}">${label}</div>`;
                });
                if (tiers.length === 0) { html += '<div style="width:58px;height:22px;"></div>'; }
                html += '</div>';
            });
            html += '</div>';
        });

        html += '</div>';
        slotGridContent.innerHTML = html;

        // Click handler for available slots
        slotGridContent.querySelectorAll('.tier-block.available').forEach(el => {
            el.addEventListener('click', function () {
                // Deselect previous
                if (currentSelectedEl) currentSelectedEl.classList.remove('selected');
                this.classList.add('selected');
                currentSelectedEl = this;

                zoneInput.value = this.dataset.zone;
                rowInput.value  = this.dataset.row;
                bayInput.value  = this.dataset.bay;
                tierInput.value = this.dataset.tier;

                selectedCode.textContent = this.dataset.code;
                selectedDisplay.classList.remove('d-none');

                // Scroll back to show the selected display
                selectedDisplay.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            });
        });

        // Init tooltips on tier blocks
        slotGridContent.querySelectorAll('[title]').forEach(el => {
            if (typeof bootstrap !== 'undefined') new bootstrap.Tooltip(el, { trigger: 'hover' });
        });
    }
})();

// ── Photo uploader ──────────────────────────────────────────────────────────
function initPhotoUploader(cfg) {
    const MAX = cfg.max || 5, MAX_BYTES = 5 * 1024 * 1024;
    let files = [];

    function isImage(f) {
        return /^image\//.test((f.type||'').toLowerCase()) || /\.(jpe?g|png|webp|gif|bmp)$/i.test(f.name||'');
    }
    function updateCounter() {
        const n = files.length;
        cfg.counterEl.textContent = n + ' / ' + MAX;
        cfg.counterEl.className = n >= MAX ? 'badge bg-warning-subtle text-warning ms-1' : 'badge bg-secondary-subtle text-secondary ms-1';
    }
    function showError(msg) { cfg.errorEl.textContent = msg; cfg.errorEl.classList.remove('d-none'); setTimeout(() => cfg.errorEl.classList.add('d-none'), 4000); }
    function renderPreviews() {
        cfg.previewGrid.innerHTML = '';
        files.forEach(function (file, idx) {
            const col = document.createElement('div'); col.className = 'col-4 col-md-3';
            const reader = new FileReader();
            reader.onload = e => {
                col.innerHTML = '<div class="position-relative" style="border-radius:6px;overflow:hidden;"><img src="' + e.target.result + '" style="width:100%;height:70px;object-fit:cover;" alt=""><button type="button" class="btn btn-danger btn-sm rm-photo position-absolute" data-idx="' + idx + '" style="top:2px;right:2px;padding:1px 5px;font-size:.7rem;border-radius:50%;"><i class="bi bi-x"></i></button></div>';
                cfg.previewGrid.appendChild(col);
            };
            reader.readAsDataURL(file);
        });
        updateCounter();
    }
    function addFiles(incoming) {
        Array.from(incoming).forEach(file => {
            if (!isImage(file))        { showError('"' + file.name + '" is not a supported image.'); return; }
            if (file.size > MAX_BYTES) { showError('"' + file.name + '" exceeds 5 MB.'); return; }
            if (files.length >= MAX)   { showError('Maximum ' + MAX + ' photos allowed.'); return; }
            if (!files.some(f => f.name === file.name && f.size === file.size)) files.push(file);
        });
        renderPreviews();
    }
    cfg.previewGrid.addEventListener('click', e => { const b = e.target.closest('.rm-photo'); if (!b) return; files.splice(parseInt(b.dataset.idx,10),1); renderPreviews(); });
    cfg.browseBtn.addEventListener('click', () => cfg.fileInput.click());
    cfg.cameraBtn.addEventListener('click', () => cfg.cameraInput.click());
    cfg.dropZone.addEventListener('click', (e) => { if (e.target.closest('button')) return; cfg.fileInput.click(); });
    cfg.fileInput.addEventListener('change', function () { addFiles(this.files); this.value = ''; });
    cfg.cameraInput.addEventListener('change', function () { addFiles(this.files); this.value = ''; });
    cfg.dropZone.addEventListener('dragover',  e => { e.preventDefault(); cfg.dropZone.style.background = '#e8f0fe'; });
    cfg.dropZone.addEventListener('dragleave', () => { cfg.dropZone.style.background = ''; });
    cfg.dropZone.addEventListener('drop', e => { e.preventDefault(); cfg.dropZone.style.background = ''; addFiles(e.dataTransfer.files); });

    const form = cfg.fileInput.closest('form'), submitBtn = form.querySelector('[type="submit"]'), origHtml = submitBtn.innerHTML;
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        submitBtn.disabled = true; submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Saving…';
        const fd = new FormData(form);
        files.forEach(file => fd.append('photos[]', file));
        fetch(form.action, { method: 'POST', body: fd, redirect: 'follow', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (response) {
                var finalUrl = response.url || '';
                // A successful gate-in/out always redirects away from the POST endpoint
                // (to a gate pass), and a validation failure redirects back to the form
                // (a GET page). If the response is an error, or we are still sitting on
                // the POST-only /gate/in|out URL, NEVER navigate there with the browser
                // (it would issue a GET and surface a misleading 405) — show the real
                // failure instead.
                var stillOnPost = /\/gate\/(in|out)(\?|$)/.test(finalUrl);
                // 422 = validation failed. Surface the actual field messages so the
                // operator sees *why* (e.g. a required field, or the container can't
                // be gated out), instead of a meaningless "server error".
                if (response.status === 422) {
                    return response.json().then(function (data) {
                        submitBtn.disabled = false; submitBtn.innerHTML = origHtml;
                        var errs = (data && data.errors)
                            ? Object.keys(data.errors).map(function (k) { return data.errors[k][0]; })
                            : [];
                        var msg = errs.length ? errs.join('  •  ')
                                : ((data && data.message) || 'Please check the form and try again.');
                        if (window.showToast) { showToast(msg, 'danger'); } else { alert(msg); }
                    }).catch(function () {
                        submitBtn.disabled = false; submitBtn.innerHTML = origHtml;
                        var m = 'Gate ' + (cfg.direction || '') + ' failed validation. Please review the form.';
                        if (window.showToast) { showToast(m, 'danger'); } else { alert(m); }
                    });
                }
                if (!response.ok || stillOnPost || !finalUrl) {
                    submitBtn.disabled = false; submitBtn.innerHTML = origHtml;
                    var msg = 'Gate ' + (cfg.direction || '') + ' could not be completed'
                            + (response.status ? ' (server error ' + response.status + ')' : '')
                            + '. Please check the server log'
                            + (response.status === 419 ? ' - your session may have expired; reload the page.' : '.');
                    if (window.showToast) { showToast(msg, 'danger'); } else { alert(msg); }
                    return;
                }
                // Only open the popup if we actually landed on a gate-pass page.
                // If the server redirected back to the form (validation error), navigate
                // the main window there so the user sees the error message.
                if (finalUrl.indexOf('gate-pass') !== -1) {
                    // The gate-in/out notification broadcast is missed while this
                    // window reloads below, so queue the popup to show on the
                    // reloaded gate page (deduped against the real DB notification).
                    if (typeof window.queueSideNotification === 'function') {
                        var _dir = cfg.direction || '';
                        var _cno = (fd.get('container_no') || '').toString().toUpperCase();
                        window.queueSideNotification(
                            ('Gate ' + _dir).trim() + (_cno ? ' - ' + _cno : ''),
                            'Gate pass generated.',
                            'info',
                            finalUrl
                        );
                    }
                    // Open the gate pass print preview in its own window; the
                    // WhatsApp "Send to Driver" button lives in that preview's
                    // toolbar (a single tap opens WhatsApp reliably — auto-opening
                    // both a popup and WhatsApp is blocked by browsers).
                    window.open(finalUrl, 'gate_pass_popup', 'width=940,height=1120,scrollbars=yes,resizable=yes,toolbar=no,menubar=no,status=no');
                    window.location.href = cfg.redirectUrl || window.location.pathname;
                } else {
                    window.location.href = finalUrl || cfg.redirectUrl || window.location.pathname;
                }
            })
            .catch(() => { submitBtn.disabled = false; submitBtn.innerHTML = origHtml; });
    });
}

initPhotoUploader({ fileInput: document.getElementById('inPhotoInput'), cameraInput: document.getElementById('inCameraInput'), browseBtn: document.getElementById('inBrowseBtn'), cameraBtn: document.getElementById('inCameraBtn'), dropZone: document.getElementById('inDropZone'), errorEl: document.getElementById('inPhotoError'), previewGrid: document.getElementById('inPhotoPreview'), counterEl: document.getElementById('inPhotoCounter'), redirectUrl: '{{ route("yard.gate") }}?tab=in', direction: 'IN', max: 5 });
initPhotoUploader({ fileInput: document.getElementById('outPhotoInput'), cameraInput: document.getElementById('outCameraInput'), browseBtn: document.getElementById('outBrowseBtn'), cameraBtn: document.getElementById('outCameraBtn'), dropZone: document.getElementById('outDropZone'), errorEl: document.getElementById('outPhotoError'), previewGrid: document.getElementById('outPhotoPreview'), counterEl: document.getElementById('outPhotoCounter'), redirectUrl: '{{ route("yard.gate") }}?tab=out', direction: 'OUT', max: 5 });

// ── Gate Out container Select2 autocomplete + AJAX lookup + submit confirmation ──
(function () {
    // Wrapped in $(function(){}) so it runs after ALL other DOMContentLoaded handlers,
    // preventing any earlier code from overwriting the AJAX-powered Select2 init.
    $(function () {
        const inp       = document.getElementById('containerSearch');
        const searchBtn = document.getElementById('containerSearchBtn');
        const infoBox   = document.getElementById('containerInfoBox');
        const gradeRow  = document.getElementById('outGradeRow');
        const gradeSelect = document.getElementById('outGradeSelect');
        let lookupDone = false;
        let lookupBlocked = false;   // in yard but not releasable (repair/hire/hold)

        // Destroy any prior Select2 instance (prevents double-init artifacts)
        if ($(inp).data('select2')) { $(inp).select2('destroy'); }

        // Each dropdown option: container number + equipment code badge + days badge + customer
        function gateOutResult(item) {
            if (item.loading) return item.text;
            const $el = $('<span class="d-flex align-items-center gap-2 py-1">');
            $('<strong class="font-monospace">').text(item.id || item.text).appendTo($el);
            if (item.eqt_code) {
                $('<span class="badge border font-monospace" style="background:#f0f9ff;color:#0369a1;border-color:#bae6fd!important;font-size:.68rem;">').text(item.eqt_code).appendTo($el);
            }
            if (item.days !== null && item.days !== undefined) {
                const daysLabel = item.days + 'd';
                const urgent = item.days >= 30;
                $('<span class="badge border" style="font-size:.68rem;' + (urgent ? 'background:#fff7ed;color:#c2410c;border-color:#fed7aa!important;' : 'background:#fefce8;color:#854d0e;border-color:#fde68a!important;') + '">').text(daysLabel).appendTo($el);
            }
            if (item.customer) {
                $('<span class="text-muted ms-auto" style="font-size:.72rem;">').text(item.customer).appendTo($el);
            }
            return $el;
        }

        // Initialise Select2 with AJAX source (in-yard containers only)
        $(inp).select2({
            theme: 'bootstrap-5',
            placeholder: 'Type to search containers in yard…',
            allowClear: true,
            minimumInputLength: 1,
            ajax: {
                url: '{{ route("yard.in-yard-search") }}',
                dataType: 'json',
                delay: 250,
                data: params => ({ q: params.term }),
                processResults: data => data,
                cache: true,
            },
            templateResult: gateOutResult,
            // When selected, the same badges as the option, on one line
            templateSelection: function (item) {
                // An option picked from the search keeps its badges; a preset value is just the number.
                if (!item.eqt_code && !item.customer && (item.days === null || item.days === undefined)) return item.id || item.text;
                return gateOutResult(item).removeClass('py-1').addClass('flex-nowrap').css({ overflow: 'hidden', width: '100%', paddingRight: '2.75rem' });
            },
        });

        function setInfoBox(type, html) {
            infoBox.className = 'mb-3 alert alert-' + type + ' small p-2';
            infoBox.innerHTML = html;
            infoBox.classList.remove('d-none');
        }

        /**
         * Set the gate-out purpose from the container's rental status, or hand
         * the control back when there is none.
         *
         * Called on every lookup, including the failed and blocked ones, so a
         * lock left over from the previous container cannot follow the next one
         * into the form.
         */
        function applyRentalPurpose(rent) {
            const sel  = document.querySelector('select[name="gate_out_purpose"]');
            const note = document.getElementById('purposeRentalNote');
            if (!sel) return;

            if (rent && rent.suggested_purpose) {
                sel.value = rent.suggested_purpose;
                // Disabled controls post nothing, so the value travels in a
                // hidden twin. gateOut() settles the purpose itself either way;
                // this is so the operator sees what will be recorded.
                sel.disabled = true;
                let hidden = document.getElementById('gateOutPurposeLocked');
                if (!hidden) {
                    hidden = document.createElement('input');
                    hidden.type = 'hidden';
                    hidden.id   = 'gateOutPurposeLocked';
                    hidden.name = 'gate_out_purpose';
                    sel.parentNode.appendChild(hidden);
                }
                hidden.value = rent.suggested_purpose;
                // The purpose lives inside the collapsed Export Information
                // panel. Setting a value the operator cannot see would be worse
                // than asking for one, so open it.
                const exp = document.getElementById('outExportSection');
                if (exp && !exp.classList.contains('show')) {
                    if (window.bootstrap && bootstrap.Collapse) {
                        bootstrap.Collapse.getOrCreateInstance(exp).show();
                    } else {
                        exp.classList.add('show');
                    }
                }
                if (note) {
                    note.innerHTML = '<i class="bi bi-info-circle me-1"></i>Set automatically: this container is '
                        + 'rented out to <strong>' + rent.renter + '</strong>'
                        + (rent.rent_job_no ? ' under rent job <span class="font-monospace">' + rent.rent_job_no + '</span>' : '')
                        + '.';
                    note.classList.remove('d-none');
                }
                return;
            }

            sel.disabled = false;
            document.getElementById('gateOutPurposeLocked')?.remove();
            if (note) { note.innerHTML = ''; note.classList.add('d-none'); }
        }

        // ── Seal carried over from the visit's gate-in (D9) ───────────────────
        // The seal is pre-filled from the arrival rather than retyped, and a
        // reason is asked for only when the clerk changes it. Compared without
        // case or spaces, the same way gateOut() compares.
        let arrivalSeal = null;
        const sealOutInput   = document.getElementById('sealNoOut');
        const sealSourceOut  = document.getElementById('sealSourceOut');
        const sealChangeWrap = document.getElementById('sealChangeWrapOut');
        const sealChangeIn   = document.getElementById('sealChangeReasonOut');
        const normSeal = s => String(s || '').replace(/\s+/g, '').toUpperCase();

        function refreshSealChange() {
            if (!sealChangeWrap) return;
            const changed = !!arrivalSeal && normSeal(sealOutInput?.value) !== normSeal(arrivalSeal);
            sealChangeWrap.classList.toggle('d-none', !changed);
            if (sealChangeIn) sealChangeIn.required = changed;
            if (!changed && sealChangeIn) sealChangeIn.value = '';
        }

        function applyVisitSeal(data) {
            arrivalSeal = (data && data.cargo_status === 'laden' && data.seal_no) ? data.seal_no : null;
            if (sealOutInput) sealOutInput.value = arrivalSeal || '';
            const arr = document.getElementById('sealChangeArrivalOut');
            if (arr) arr.textContent = arrivalSeal || '';
            const reasonSel = document.getElementById('noSealReasonOut');
            if (reasonSel) reasonSel.value = (!arrivalSeal && data && data.no_seal_reason) ? data.no_seal_reason : '';
            if (sealSourceOut) {
                let note = '';
                if (arrivalSeal && data.seal_source) {
                    note = '<i class="bi bi-link-45deg me-1"></i>From ' + data.seal_source;
                } else if (data && data.cargo_from_transfer) {
                    note = '<i class="bi bi-arrow-left-right me-1"></i>Cargo status from the cargo transfer on this box.';
                }
                sealSourceOut.innerHTML = note;
                sealSourceOut.classList.toggle('d-none', !note);
            }
            refreshSealChange();
        }
        sealOutInput?.addEventListener('input', refreshSealChange);

        // No-seal reason: only for a laden box whose seal number is blank.
        let outLaden = false;
        function syncNoSealOut() {
            const w = document.getElementById('noSealWrapOut');
            if (!w) return;
            const show = outLaden && !String(sealOutInput?.value || '').trim();
            w.classList.toggle('d-none', !show);
            if (!show) { const r = document.getElementById('noSealReasonOut'); if (r) r.value = ''; }
        }
        sealOutInput?.addEventListener('input', syncNoSealOut);

        async function doLookup() {
            const val = ($(inp).val() || '').trim().toUpperCase();
            if (val.length < 11) { setInfoBox('warning', '<i class="bi bi-exclamation-triangle me-1"></i>Select a container from the list first.'); return; }
            const sealWrapOut = document.getElementById('noSealWrapOut');
            if (sealWrapOut) sealWrapOut.classList.add('d-none'); // reset until cargo status is known
            outLaden = false;
            applyVisitSeal(null);
            try {
                const res = await fetch('{{ route("yard.container-lookup") }}?container_no=' + encodeURIComponent(val));
                const data = await res.json();
                // A lock set for the previous container must not follow the next
                // one into the form; the success branch sets it again.
                applyRentalPurpose(null);

                if (!data.found) {
                    lookupDone = false;
                    lookupBlocked = false;
                    gradeRow.classList.add('d-none');
                    setInfoBox('danger', '<i class="bi bi-x-circle me-1"></i><strong>Not found:</strong> ' + (data.message || 'Container not in yard.'));
                } else if (data.release_block) {
                    // In the yard, but not releasable — show the reason now and
                    // block the submit, so the operator isn't rejected on save.
                    lookupDone = false;
                    lookupBlocked = true;
                    gradeRow.classList.add('d-none');
                    setInfoBox('danger',
                        '<div class="d-flex align-items-center gap-2 mb-1"><i class="bi bi-x-octagon-fill fs-5"></i>' +
                        '<strong class="font-monospace fs-6">' + data.container_no + '</strong></div>' +
                        '<div><strong>Cannot be gated out.</strong> ' + data.release_block +
                        (data.plug_session_url
                            ? ' <a href="' + data.plug_session_url + '" target="_blank">Record plug-in →</a>'
                            : '') + '</div>'
                    );
                } else {
                    lookupDone = true;
                    lookupBlocked = false;
                    const condMap  = { sound:'Sound', damaged:'Damaged', require_repair:'Requires Repair' };
                    const cargoMap = { empty:'Empty', laden:'Laden', full:'Laden' };
                    const daysBadge = data.days_in_yard !== null ? '<span class="badge bg-warning-subtle text-warning border ms-1">' + data.days_in_yard + ' day(s) in yard</span>' : '';
                    const gradeInfo = data.grade_name ? ' <span class="text-muted">·</span> Grade: ' + data.grade_name : '';
                    const ventInfo  = data.ventilation_label
                        ? '<div class="col-6"><span class="text-muted">Ventilation:</span> ' + data.ventilation_label + '</div>' : '';
                    const jobStatusMap = { open:'Open', in_progress:'In Progress', completed:'Completed', cancelled:'Cancelled' };
                    const jobStatusColor = { open:'primary', in_progress:'warning', completed:'success', cancelled:'secondary' };
                    const jobInfo = data.job_no
                        ? '<div class="col-12 pt-1 mt-1" style="border-top:1px solid rgba(0,0,0,.08);">' +
                              '<span class="text-muted">Job:</span> ' +
                              '<strong class="font-monospace">' + data.job_no + '</strong>' +
                              (data.job_type ? ' <span class="badge bg-secondary-subtle text-secondary border" style="font-size:.68rem;">' + data.job_type + '</span>' : '') +
                              (data.job_status ? ' <span class="badge bg-' + (jobStatusColor[data.job_status]||'secondary') + '-subtle text-' + (jobStatusColor[data.job_status]||'secondary') + ' border" style="font-size:.68rem;">' + (jobStatusMap[data.job_status]||data.job_status) + '</span>' : '') +
                          '</div>'
                        : '';
                    // No plug-in recorded: releasing now forfeits the electricity
                    // charge, so it is said here rather than in a flash message
                    // after the release has already happened.
                    // Open sub jobs under the visit's main job (D5). The
                    // release still goes through; the clerk sees what stays
                    // open and the main job waits for them.
                    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
                    const subJobs = Array.isArray(data.open_sub_jobs) ? data.open_sub_jobs : [];
                    const subJobWarn = subJobs.length
                        ? '<div class="col-12 pt-1 mt-1" id="openSubJobsWarning" style="border-top:1px solid rgba(0,0,0,.08);">' +
                              '<span class="badge bg-warning text-dark me-1">Open sub jobs</span>' +
                              '<span class="small">This container can leave, but its main job stays open until these are closed:</span>' +
                              '<ul class="small mb-0 mt-1 ps-3">' +
                              subJobs.map(j =>
                                  '<li><a href="' + esc(j.url) + '" target="_blank" class="font-monospace">' + esc(j.job_no) + '</a> · ' +
                                  esc(j.purpose) + ' · ' + esc(j.status) +
                                  (j.party ? ' · party <strong>' + esc(j.party) + '</strong>' : '') +
                                  (j.holder ? ' · held by ' + esc(j.holder) : '') +
                                  (j.opened_on ? ' · opened ' + esc(j.opened_on) : '') +
                                  (j.last_movement ? ' · last ' + esc(j.last_movement) : '') +
                                  '</li>').join('') +
                              '</ul>' +
                          '</div>'
                        : '';
                    const plugWarn = data.plug_warning
                        ? '<div class="col-12 pt-1 mt-1" style="border-top:1px solid rgba(0,0,0,.08);">' +
                              '<span class="badge bg-warning text-dark me-1">No Plug-In</span>' +
                              '<span class="small">' + data.plug_warning +
                              (data.plug_session_url
                                  ? ' <a href="' + data.plug_session_url + '" target="_blank">Record plug-in →</a>'
                                  : '') +
                              '</span>' +
                          '</div>'
                        : '';

                    // ── Rental release ──────────────────────────────────────
                    // The box is out to a renting customer. This is not a
                    // warning: it is who the container is leaving with, and the
                    // whole reason the release is allowed. The job chain is
                    // shown in full — the line's gate-in job, the yard's lease,
                    // and this rent job — so "who is this container for" has
                    // one answer on screen instead of three in three modules.
                    const rent = data.hire_release;
                    const chainRows = rent && rent.job_chain
                        ? rent.job_chain.map(function (j) {
                              return '<div class="col-12 small">' +
                                  '<span class="text-muted">' + j.label + ':</span> ' +
                                  '<strong class="font-monospace">' + j.job_no + '</strong>' +
                                  (j.party ? ' <span class="text-muted">· ' + j.party + '</span>' : '') +
                              '</div>';
                          }).join('')
                        : '';

                    const onHireInfo = rent
                        ? '<div class="col-12 pt-1 mt-1" style="border-top:1px solid rgba(0,0,0,.08);">' +
                              '<div class="mb-1">' +
                                  '<span class="badge bg-primary me-1">' +
                                      (rent.under_lease ? 'On Hire · Rented Out' : 'Rented Out') +
                                  '</span>' +
                                  '<span class="small">Releasing to <strong>' + rent.renter + '</strong>' +
                                  ' · on hire since ' + rent.on_hire_date +
                                  ' &nbsp;<a href="' + rent.hire_url + '" target="_blank" style="font-size:.72rem;">View Hire →</a></span>' +
                              '</div>' +
                              '<div class="row g-1">' + chainRows + '</div>' +
                          '</div>'
                        : (data.lease_only
                            ? '<div class="col-12 pt-1 mt-1" style="border-top:1px solid rgba(0,0,0,.08);">' +
                                  '<span class="badge bg-info text-dark me-1">On Hire</span>' +
                                  '<span class="text-muted small">The yard holds this box on hire from <strong>' +
                                  (data.lease_only.lessor || '-') + '</strong> since ' +
                                  (data.lease_only.on_hire_date || '-') +
                                  '. Storage is suspended; it is not currently rented out.</span>' +
                              '</div>'
                            : (data.on_hire
                                ? '<div class="col-12 pt-1 mt-1" style="border-top:1px solid rgba(0,0,0,.08);">' +
                                      '<span class="badge bg-warning text-dark me-1">On Hire</span>' +
                                      '<span class="text-muted small">Hire party: <strong>' + data.on_hire.hire_party + '</strong>' +
                                      ' · since ' + data.on_hire.on_hire_date +
                                      ' &nbsp;<a href="' + data.on_hire.hire_url + '" target="_blank" style="font-size:.72rem;">View Hire →</a></span>' +
                                  '</div>'
                                : ''));

                    // The purpose follows from the rental status rather than
                    // being asked for: a container leaving under an open letting
                    // is leaving with its renter, and there is no second
                    // reading. gateOut() settles the same value server-side, so
                    // locking the control here only keeps the two in step.
                    applyRentalPurpose(rent);
                    setInfoBox('success',
                        '<div class="d-flex align-items-center gap-2 mb-1"><i class="bi bi-check-circle-fill text-success fs-5"></i><strong class="font-monospace fs-6">' + data.container_no + '</strong>' + daysBadge + '</div>' +
                        '<div class="row g-1 small">' +
                            '<div class="col-6"><span class="text-muted">Equipment:</span> ' + data.equipment_label + '</div>' +
                            '<div class="col-6"><span class="text-muted">Customer:</span> ' + data.customer + '</div>' +
                            '<div class="col-6"><span class="text-muted">Condition:</span> ' + (condMap[data.condition]||data.condition) + '</div>' +
                            '<div class="col-6"><span class="text-muted">Cargo:</span> ' + (cargoMap[data.cargo_status]||data.cargo_status) + '</div>' +
                            '<div class="col-6"><span class="text-muted">Location:</span> <strong class="font-monospace">' + (data.location||'-') + '</strong></div>' +
                            '<div class="col-6"><span class="text-muted">Gate In:</span> ' + (data.gate_in_time||data.gate_in_date||'-') + gradeInfo + '</div>' +
                            ventInfo +
                            jobInfo +
                            onHireInfo +
                            plugWarn +
                            subJobWarn +
                        '</div>'
                    );
                    if (gradeSelect) {
                        const gv = data.grade_id ? String(data.grade_id) : '';
                        if (typeof $ !== 'undefined') $(gradeSelect).val(gv).trigger('change');
                        else gradeSelect.value = gv;
                    }
                    gradeRow.classList.remove('d-none');
                    const laden = data.cargo_status === 'laden' || data.cargo_status === 'full';
                    // The seal from the visit's gate-in, pre-filled; then the
                    // No-seal reason shows only for a laden box with no seal.
                    outLaden = laden;
                    applyVisitSeal(data);
                    syncNoSealOut();
                    if (laden) {
                        // The seal / no-seal reason lives inside the collapsed
                        // Export Information section — open it so the operator can
                        // see the carried-over seal and complete the laden release.
                        const exp = document.getElementById('outExportSection');
                        if (exp && !exp.classList.contains('show')) {
                            if (window.bootstrap && bootstrap.Collapse) {
                                bootstrap.Collapse.getOrCreateInstance(exp).show();
                            } else {
                                exp.classList.add('show');
                            }
                        }
                    }
                }
            } catch (e) {
                lookupDone = false;
                gradeRow.classList.add('d-none');
                setInfoBox('danger', '<i class="bi bi-wifi-off me-1"></i>Network error. Please try again.');
            }
        }

        // Auto-lookup when user picks from dropdown (select2:select fires only on user interaction, not programmatic set)
        $(inp).on('select2:select', function () { doLookup(); });

        // Reset verified state when selection is cleared
        $(inp).on('select2:clear', function () {
            lookupDone = false;
            lookupBlocked = false;
            gradeRow.classList.add('d-none');
            infoBox.className = 'mb-3 d-none';
            infoBox.innerHTML = '';
            applyVisitSeal(null);
        });

        // OCR path: search button click still triggers lookup (button is hidden but clickable via JS)
        searchBtn.addEventListener('click', doLookup);

        // Submit button — show confirmation modal
        document.getElementById('btnSubmitGateOut').addEventListener('click', function () {
            if (!lookupDone) {
                // If it's a releasability block, keep the danger reason visible;
                // otherwise prompt the operator to pick a container.
                if (!lookupBlocked) {
                    setInfoBox('warning', '<i class="bi bi-exclamation-triangle me-1"></i>Please select and confirm the container is in yard.');
                    $(inp).select2('open');
                }
                return;
            }
            const no = ($(inp).val() || '').trim().toUpperCase();
            document.getElementById('confirmOutContainerNo').textContent = no;
            // Repeat the open-sub-jobs warning from the lookup, if it showed one.
            const subJobList = document.querySelector('#openSubJobsWarning ul');
            document.getElementById('confirmOutSubJobsList').innerHTML = subJobList ? subJobList.innerHTML : '';
            document.getElementById('confirmOutSubJobs').classList.toggle('d-none', !subJobList);
            bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmGateOutModal')).show();
        });
        document.getElementById('confirmGateOutBtn').addEventListener('click', function () {
            bootstrap.Modal.getInstance(document.getElementById('confirmGateOutModal')).hide();
            document.getElementById('btnSubmitGateOutReal').click();
        });

        // Fallback: enforce lookup check on form submit
        document.getElementById('gateOutForm').addEventListener('submit', function (e) {
            if (!lookupDone) { e.preventDefault(); setInfoBox('warning', '<i class="bi bi-exclamation-triangle me-1"></i>Please select and confirm the container is in yard.'); $(inp).select2('open'); }
        }, true);
    });
})();

// ── Container OCR Scan ───────────────────────────────────────────────────────
(function () {
    const OCR_URL = '{{ route("yard.ocr-scan") }}';
    const CSRF    = document.querySelector('meta[name="csrf-token"]')?.content || '';

    // ── Helpers ──────────────────────────────────────────────────────────────

    // Resize an image File to at most maxPx on its longest edge before upload.
    // Smaller uploads shorten Tesseract processing time proportionally.
    // Returns the original File unchanged when it is already within the limit.
    function resizeImageForOcr(file, maxPx) {
        maxPx = maxPx || 1600;
        return new Promise(function (resolve) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(url);
                var w = img.naturalWidth, h = img.naturalHeight;
                var ratio = Math.min(maxPx / w, maxPx / h, 1); // never upscale
                if (ratio >= 1) { resolve(file); return; }
                var canvas = document.createElement('canvas');
                canvas.width  = Math.round(w * ratio);
                canvas.height = Math.round(h * ratio);
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(function (blob) {
                    resolve(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
                }, 'image/jpeg', 0.88);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }

    function setSpinner(iconEl, btnEl, on) {
        if (on) {
            iconEl.className = 'spinner-border spinner-border-sm';
            btnEl.disabled   = true;
        } else {
            iconEl.className = 'bi bi-camera';
            btnEl.disabled   = false;
        }
    }

    function showOcrResult(resultEl, type, html) {
        resultEl.className = 'mt-1 small alert alert-' + type + ' py-2 px-3';
        resultEl.innerHTML = html;
        resultEl.classList.remove('d-none');
    }

    function hideOcrResult(resultEl) {
        resultEl.className = 'd-none';
        resultEl.innerHTML = '';
    }

    // Set a <select> value and notify Select2 + plain listeners.
    // Always use jQuery's .val().trigger('change') when jQuery is available —
    // native dispatchEvent is NOT caught by jQuery's Select2 handlers.
    // No need to check data('select2') — jQuery trigger works for plain selects too.
    function preselectEqt(selectEl, equipmentTypeId) {
        if (!equipmentTypeId || !selectEl) return;
        const id = String(equipmentTypeId);
        if (typeof $ !== 'undefined') {
            $(selectEl).val(id).trigger('change');
        } else {
            selectEl.value = id;
            selectEl.dispatchEvent(new Event('change'));
        }
    }

    // Find the <option> value whose data-iso attribute matches an ISO 6346 size-type code.
    // Client-side match avoids a round-trip and is not affected by server-side lookup failures.
    function findEqtByIso(selectEl, isoCode) {
        if (!isoCode || !selectEl) return null;
        const upper = isoCode.toUpperCase();
        for (const opt of selectEl.options) {
            if (opt.dataset.iso && opt.dataset.iso.toUpperCase() === upper) return opt.value;
        }
        return null;
    }

    async function processImage(file, mode) {
        const isIn      = mode === 'in';
        const iconEl    = document.getElementById(isIn ? 'ocrIconIn'    : 'ocrIconOut');
        const btnEl     = document.getElementById(isIn ? 'ocrBtnIn'     : 'ocrBtnOut');
        const resultEl  = document.getElementById(isIn ? 'ocrResultIn'  : 'ocrResultOut');
        const infoEl    = isIn ? document.getElementById('masterLookupInfo') : null;
        const containerInp = document.getElementById(isIn ? 'containerNoIn' : 'containerSearch');

        setSpinner(iconEl, btnEl, true);
        hideOcrResult(resultEl);

        const fileToSend = await resizeImageForOcr(file);
        const fd = new FormData();
        fd.append('image', fileToSend);
        fd.append('_token', CSRF);

        try {
            const res  = await fetch(OCR_URL, { method: 'POST', body: fd });
            const data = await res.json();

            if (!data.success || !data.container_no) {
                showOcrResult(resultEl, 'warning',
                    '<i class="bi bi-exclamation-triangle me-1"></i>' +
                    (data.message || 'Could not read container number. Please enter manually.') +
                    (data.raw_text ? ' <small class="text-muted d-block mt-1">Raw OCR: ' + data.raw_text.replace(/\n\n+/g,' ‖ ').substring(0, 400) + '</small>' : '')
                );
                return;
            }

            // Reset OCR-fillable fields so stale data from a previous scan doesn't
            // carry over to a different container. The container-number input handler
            // only resets when length < 11, so it's skipped when OCR writes a full
            // 11-char number directly — we must reset explicitly here.
            if (isIn) {
                const eqtSelReset = document.getElementById('gateEqtSelect');
                if (typeof $ !== 'undefined') $(eqtSelReset).val(null).trigger('change');
                else { eqtSelReset.value = ''; eqtSelReset.dispatchEvent(new Event('change')); }
                window.additionalDetails?.reset();
                window.ventilationFields?.reset();
                const infoReset = document.getElementById('masterLookupInfo');
                if (infoReset) { infoReset.className = 'd-none'; infoReset.innerHTML = ''; }
            }

            // Fill container number field and re-evaluate check-digit warning.
            // Gate-Out uses a Select2 <select> — inject the option and select it programmatically.
            // Gate-In uses a plain <input> — set value directly.
            if (!isIn && typeof $ !== 'undefined' && $(containerInp).data('select2')) {
                $(containerInp).empty()
                    .append(new Option(data.container_no, data.container_no, true, true))
                    .trigger('change');  // updates Select2 display; does NOT fire select2:select (no double-lookup)
            } else {
                containerInp.value = data.container_no;
                containerInp.dispatchEvent(new Event('input'));
            }
            if (window.reCheckDigitWarnings) window.reCheckDigitWarnings();

            // Show amber "Please verify" badge when OCR couldn't confirm the check digit
            let containerLabel = '<strong class="font-monospace">' + data.container_no + '</strong>';
            if (data.check_digit_valid === false) {
                containerLabel += ' <span class="badge ms-1" style="background:#fef3c7;color:#92400e;border:1px solid #fbbf24;font-size:.68rem;">' +
                    '<i class="bi bi-exclamation-triangle-fill me-1"></i>Please verify number</span>';
            }
            let resultHtml = '<i class="bi bi-check-circle-fill text-success me-1"></i>' +
                containerLabel + ' extracted from image.';

            // Resolve equipment type to pre-select
            const eqtSel    = document.getElementById('gateEqtSelect');
            // OCR-suggested EQT: what the ISO type code alone resolves to (independent of master)
            const ocrEqtId  = data.iso_type
                ? (findEqtByIso(eqtSel, data.iso_type) || (data.equipment_match?.id ? String(data.equipment_match.id) : null))
                : null;
            // Master record's EQT (most reliable when the container is already known)
            const masterEqtId = data.master?.equipment_type_id ? String(data.master.equipment_type_id) : null;
            // Master wins if available; fall back to OCR ISO match for new containers
            let   eqtToSet  = masterEqtId || ocrEqtId;
            // Get display labels for both sources separately
            let eqtCodeLabel = null; // label for what will actually be selected (eqtToSet)
            let ocrEqtLabel  = null; // label for what OCR's ISO type resolved to
            for (const opt of eqtSel.options) {
                if (eqtToSet && String(opt.value) === eqtToSet) eqtCodeLabel = opt.dataset.code || opt.text;
                if (ocrEqtId && String(opt.value) === ocrEqtId) ocrEqtLabel  = opt.dataset.code || opt.text;
            }

            // Append OCR extra data if found
            const extras = [];
            if (data.iso_type) {
                const eqtLabel = ocrEqtLabel
                    ? data.iso_type + ' → <strong>' + ocrEqtLabel + '</strong>'
                    : data.iso_type + ' <small class="text-muted">(no equipment match)</small>';
                extras.push('ISO: ' + eqtLabel);
            }
            if (data.tare_kg)      extras.push('Tare: <strong>' + data.tare_kg.toLocaleString() + ' kg</strong>');
            if (data.max_gross_kg) extras.push('Max Gross: <strong>' + data.max_gross_kg.toLocaleString() + ' kg</strong>');
            if (extras.length) resultHtml += ' <span class="text-muted">|</span> ' + extras.join(' &nbsp; ');

            // ── OCR diagnostic details (collapsible, system admins only) ─────────
            @if(auth()->user()->isSystemAdmin())
            (function() {
                function cell(label, value) {
                    return '<tr><td class="text-muted text-nowrap pe-3" style="vertical-align:top;width:110px;">' + label + '</td><td style="word-break:break-word;">' + value + '</td></tr>';
                }
                const isoRow = data.iso_type
                    ? (ocrEqtLabel
                        ? data.iso_type + ' <span class="text-success">→ ' + ocrEqtLabel + '</span>'
                        : data.iso_type + ' <span class="text-danger">(no match in list)</span>')
                    : '<span class="text-muted">not detected</span>';
                const cdRow  = data.check_digit_valid
                    ? '<span class="text-success">valid ✓</span>'
                    : '<span class="text-warning">not verified ⚠</span>';
                const safeRaw = (data.raw_text || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;');
                const engineRow = data.parallel
                    ? '<span class="text-success"><i class="bi bi-lightning-charge-fill me-1"></i>Parallel (proc_open) - fast</span>'
                    : '<span class="text-warning"><i class="bi bi-hourglass-split me-1"></i>Sequential (shell_exec) - slow</span>';
                const tbl =
                    cell('Container', '<code>' + (data.container_no||'-') + '</code> ' + cdRow) +
                    cell('ISO type', isoRow) +
                    cell('Tare', data.tare_kg ? data.tare_kg.toLocaleString() + ' kg' : '<span class="text-muted">not detected</span>') +
                    cell('Max gross', data.max_gross_kg ? data.max_gross_kg.toLocaleString() + ' kg' : '<span class="text-muted">not detected</span>') +
                    cell('Master EQT', data.master?.equipment_type_id ? 'id=' + data.master.equipment_type_id : '<span class="text-muted">none</span>') +
                    cell('OCR engine', engineRow) +
                    cell('Raw OCR', '<pre style="margin:0;font-size:.62rem;white-space:pre-wrap;word-break:break-all;max-height:130px;overflow-y:auto;background:#f8f9fa;border:1px solid #dee2e6;border-radius:4px;padding:4px;">' + safeRaw + '</pre>');
                resultHtml +=
                    '<details class="mt-2 pt-1 border-top">' +
                    '<summary style="cursor:pointer;font-size:.72rem;color:#6c757d;user-select:none;">OCR scan details</summary>' +
                    '<table class="mt-1 mb-0" style="font-size:.72rem;border-collapse:collapse;width:100%;">' + tbl + '</table>' +
                    '</details>';
            })();
            @endif

            if (isIn) {
                // Gate-In specific actions
                if (data.in_yard) {
                    // Already in yard — show warning
                    showOcrResult(resultEl, 'danger',
                        '<i class="bi bi-exclamation-triangle-fill me-1"></i>' +
                        '<strong>' + data.container_no + ' is already in yard' +
                        (data.in_yard_since ? ' since ' + data.in_yard_since : '') + '.</strong> ' +
                        'Gate-Out must be completed before a new Gate-In.'
                    );
                } else {
                    showOcrResult(resultEl, 'success', resultHtml);
                    // Fill additional details from OCR tare/gross data only for valid gate-in
                    window.additionalDetails?.fillFromOcr(data);
                }

                // Pre-fill equipment type
                if (eqtToSet) {
                    preselectEqt(eqtSel, eqtToSet);
                }

                // EQT conflict / confirmation hint
                const eqtHintEl = document.getElementById('hint_equipment_type_id');
                if (eqtHintEl) {
                    if (masterEqtId && ocrEqtId && masterEqtId !== ocrEqtId) {
                        // OCR detected a different equipment type than what master records
                        eqtHintEl.innerHTML =
                            '<span class="text-warning-emphasis">' +
                            '<i class="bi bi-exclamation-triangle me-1"></i>' +
                            'OCR detected <strong>' + (data.iso_type || ocrEqtLabel || ocrEqtId) + '</strong>' +
                            (ocrEqtLabel ? ' → ' + ocrEqtLabel : '') +
                            ', master has <strong>' + (eqtCodeLabel || masterEqtId) + '</strong>' +
                            ' - <button type="button" class="btn btn-link btn-sm p-0 fw-semibold text-warning-emphasis" ' +
                            'style="font-size:.72rem;vertical-align:baseline;" id="useOcrEqtBtn">' +
                            'Use OCR</button></span>';
                        document.getElementById('useOcrEqtBtn')?.addEventListener('click', function () {
                            preselectEqt(eqtSel, ocrEqtId);
                            eqtHintEl.innerHTML = '<span class="text-success"><i class="bi bi-check-circle me-1"></i>Using OCR-detected equipment type</span>';
                        });
                    } else if (masterEqtId && ocrEqtId && masterEqtId === ocrEqtId) {
                        eqtHintEl.innerHTML = '<span class="text-success"><i class="bi bi-check-circle me-1"></i>Equipment type confirmed by OCR</span>';
                    } else {
                        eqtHintEl.innerHTML = '';
                    }
                }

                // Only trigger master lookup when not already in-yard — if it IS in-yard
                // the warning is already shown above; firing blur would duplicate it.
                if (!data.in_yard) {
                    containerInp.dispatchEvent(new Event('blur'));
                }

            } else {
                // Gate-Out: just show result and trigger search
                showOcrResult(resultEl, 'success', resultHtml);
                // Trigger the container-lookup search automatically
                document.getElementById('containerSearchBtn').click();
            }

        } catch (err) {
            showOcrResult(resultEl, 'danger',
                '<i class="bi bi-wifi-off me-1"></i>OCR request failed. Please try again or enter manually.'
            );
        } finally {
            setSpinner(iconEl, btnEl, false);
        }
    }

    // Copy a file to a holder <input type="file"> via DataTransfer so the form includes it
    function holdFile(holderInput, file) {
        try {
            const dt = new DataTransfer();
            dt.items.add(file);
            holderInput.files = dt.files;
        } catch (_) { /* DataTransfer not supported — file won't be attached */ }
    }

    // Show/hide a captured-image chip
    function showCapturedChip(chipId, textId, filename) {
        const chip = document.getElementById(chipId);
        if (!chip) return;
        if (filename) {
            document.getElementById(textId).textContent = filename;
            chip.classList.remove('d-none');
        } else {
            chip.classList.add('d-none');
        }
    }

    // ── Wire up Gate-In OCR button ────────────────────────────────────────────
    const ocrBtnIn  = document.getElementById('ocrBtnIn');
    const ocrInputIn = document.getElementById('ocrInputIn');
    const containerOcrHolderIn = document.getElementById('containerOcrHolderIn');

    ocrBtnIn.addEventListener('click', () => ocrInputIn.click());
    ocrInputIn.addEventListener('change', function () {
        if (this.files && this.files[0]) {
            const file = this.files[0];
            holdFile(containerOcrHolderIn, file);
            showCapturedChip('containerOcrChipIn', 'containerOcrChipInText', file.name);
            processImage(file, 'in');
            this.value = ''; // Reset so same image can be re-scanned
        }
    });

    // Hide OCR result when user manually edits the container number
    document.getElementById('containerNoIn').addEventListener('input', function () {
        hideOcrResult(document.getElementById('ocrResultIn'));
    });

    // ── Wire up Gate-Out OCR button ───────────────────────────────────────────
    const ocrBtnOut   = document.getElementById('ocrBtnOut');
    const ocrInputOut = document.getElementById('ocrInputOut');
    const containerOcrHolderOut = document.getElementById('containerOcrHolderOut');

    ocrBtnOut.addEventListener('click', () => ocrInputOut.click());
    ocrInputOut.addEventListener('change', function () {
        if (this.files && this.files[0]) {
            const file = this.files[0];
            holdFile(containerOcrHolderOut, file);
            showCapturedChip('containerOcrChipOut', 'containerOcrChipOutText', file.name);
            processImage(file, 'out');
            this.value = '';
        }
    });

    // Gate-Out uses Select2 — listen on 'change' (fires on any value change including clear)
    $('#containerSearch').on('change', function () {
        hideOcrResult(document.getElementById('ocrResultOut'));
    });

    // Expose for guard-post re-scan (Gate In)
    window._gpContainerScan    = function (f) { processImage(f, 'in');  };
    // Gate Out container re-scan
    window._gpContainerScanOut = function (f) { processImage(f, 'out'); };

    // ── Wire up Gate-In Plate OCR button ─────────────────────────────────────
    const plateOcrBtnIn   = document.getElementById('plateOcrBtnIn');
    const plateOcrInputIn = document.getElementById('plateOcrInputIn');
    const plateOcrHolderIn = document.getElementById('plateOcrHolderIn');

    if (plateOcrInputIn) {
        plateOcrInputIn.addEventListener('change', function () {
            if (this.files && this.files[0]) {
                const file = this.files[0];
                holdFile(plateOcrHolderIn, file);
                showCapturedChip('plateOcrChipIn', 'plateOcrChipInText', file.name);
                // Do NOT clear this.value here — the Plate OCR Scan block reads
                // this.files[0] in its own change listener and resets value itself.
            }
        });
    }

    // ── Wire up Gate-Out Plate OCR button ────────────────────────────────────
    const plateOcrBtnOut   = document.getElementById('plateOcrBtnOut');
    const plateOcrInputOut = document.getElementById('plateOcrInputOut');
    const plateOcrHolderOut = document.getElementById('plateOcrHolderOut');

    if (plateOcrBtnOut) {
        plateOcrBtnOut.addEventListener('click', () => plateOcrInputOut.click());
        plateOcrInputOut.addEventListener('change', function () {
            if (this.files && this.files[0]) {
                const file = this.files[0];
                holdFile(plateOcrHolderOut, file);
                showCapturedChip('plateOcrChipOut', 'plateOcrChipOutText', file.name);
                this.value = '';
            }
        });
    }

})();

// ── Guard Post pre-fill ───────────────────────────────────────────────────────
(function () {
    const prefill   = @json($prefill ?? null);
    const direction = @json($guardCapture?->direction ?? null);
    if (!prefill) return;

    function setField(form, name, value) {
        if (!value) return;
        const el = form?.querySelector('[name="' + name + '"]');
        if (el && !el.value) el.value = value;
    }

    if (direction === 'gate_out') {
        // ── Gate-Out pre-fill ────────────────────────────────────────────────
        const containerInp = document.getElementById('containerSearch');
        if (prefill.container_no && containerInp && !containerInp.value) {
            containerInp.value = prefill.container_no.toUpperCase();
            // Trigger the container-in-yard lookup automatically
            document.getElementById('containerSearchBtn')?.click();
        }

        const outForm = document.getElementById('gateOutForm');
        setField(outForm, 'vehicle_plate', prefill.vehicle_plate);
        setField(outForm, 'driver_name',   prefill.driver_name);
        setField(outForm, 'driver_ic',     prefill.driver_ic);
        setField(outForm, 'driver_phone',  prefill.driver_phone);

    } else {
        // ── Gate-In pre-fill ─────────────────────────────────────────────────
        const containerInp = document.getElementById('containerNoIn');
        if (prefill.container_no && containerInp && !containerInp.value) {
            containerInp.value = prefill.container_no.toUpperCase();
            containerInp.dispatchEvent(new Event('blur'));
        }

        const inForm = document.getElementById('gateInForm');
        setField(inForm, 'vehicle_plate', prefill.vehicle_plate);
        setField(inForm, 'driver_name',   prefill.driver_name);
        setField(inForm, 'driver_ic',     prefill.driver_ic);
        setField(inForm, 'driver_phone',  prefill.driver_phone);

        // Equipment type: prefer the exact id resolved at capture (Phase 2); fall
        // back to matching the ISO code against the option list.
        const eqtSel = document.getElementById('gateEqtSelect');
        let eqtId = null;
        if (prefill.equipment_type_id && eqtSel) {
            for (const opt of eqtSel.options) {
                if (String(opt.value) === String(prefill.equipment_type_id)) { eqtId = opt.value; break; }
            }
        }
        if (!eqtId && prefill.iso_code && eqtSel) {
            const upper = prefill.iso_code.toUpperCase();
            for (const opt of eqtSel.options) {
                if (opt.dataset.iso && opt.dataset.iso.toUpperCase() === upper) { eqtId = opt.value; break; }
            }
        }
        if (eqtId) {
            if (typeof $ !== 'undefined') {
                $(eqtSel).val(eqtId).trigger('change');
            } else {
                eqtSel.value = eqtId;
                eqtSel.dispatchEvent(new Event('change'));
            }
        }
    }

    // Gate-out of a container the yard has no record of — warn the operator.
    if (prefill.container_missing) {
        const el = document.getElementById('gateOutMissingWarn');
        if (el) el.classList.remove('d-none');
    }
})();

/* ── Guard Post Lightbox (data-driven — reads photos from whichever panel was
   clicked, so it works for both the server-rendered panel and one injected over
   AJAX on the type / OCR-scan path) ─────────────────────────────────────────── */
(function () {
    const modal = document.getElementById('gpLightboxModal');
    if (!modal) return;
    const img     = document.getElementById('gpLightboxImg');
    const title   = document.getElementById('gpLightboxTitle');
    const openBtn = document.getElementById('gpLightboxOpen');
    const prevBtn = document.getElementById('gpLightboxPrev');
    const nextBtn = document.getElementById('gpLightboxNext');

    let photos  = [];
    let current = 0;

    function show(idx) {
        if (!photos.length) return;
        current = (idx + photos.length) % photos.length;
        img.src           = photos[current].url;
        title.textContent = photos[current].label + ' (' + (current + 1) + '/' + photos.length + ')';
        openBtn.href      = photos[current].url;
        prevBtn.style.display = photos.length > 1 ? '' : 'none';
        nextBtn.style.display = photos.length > 1 ? '' : 'none';
    }

    // Called from a thumbnail's inline onclick with the thumbnail element. Gather
    // its sibling thumbnails from the enclosing panel to build the gallery.
    window.gpOpenLightbox = function (thumbEl) {
        const panel  = (thumbEl && thumbEl.closest) ? thumbEl.closest('.gp-panel') : null;
        const thumbs = panel ? Array.from(panel.querySelectorAll('.gp-thumb')) : [];
        photos = thumbs.map(t => ({ url: t.dataset.gpUrl, label: t.dataset.gpLabel }));
        show(Math.max(0, thumbs.indexOf(thumbEl)));
        bootstrap.Modal.getOrCreateInstance(modal).show();
    };

    prevBtn.addEventListener('click', () => show(current - 1));
    nextBtn.addEventListener('click', () => show(current + 1));

    // Keyboard navigation when modal is open
    modal.addEventListener('shown.bs.modal', () => document.addEventListener('keydown', onKey));
    modal.addEventListener('hidden.bs.modal', () => document.removeEventListener('keydown', onKey));
    function onKey(e) {
        if (e.key === 'ArrowLeft')  show(current - 1);
        if (e.key === 'ArrowRight') show(current + 1);
    }
})();

// ── Seal / no-seal reason (gate-in) ───────────────────────────────────────────
// Show the No-seal reason picker only for a Laden box with a blank seal number.
// Enforcement is server-side on save; this just keeps the form uncluttered.
(function () {
    const cargo = document.getElementById('cargoStatusIn');
    const wrap  = document.getElementById('noSealWrapIn');
    const seal  = document.getElementById('sealNoIn');
    if (!cargo || !wrap) return; // policy off → wrap absent

    function sync() {
        const show = cargo.value === 'laden' && !(seal && seal.value.trim());
        wrap.classList.toggle('d-none', !show);
        if (!show) { const r = document.getElementById('noSealReasonIn'); if (r) r.value = ''; }
    }
    cargo.addEventListener('change', sync);
    seal?.addEventListener('input', sync);
    sync(); // reflect the initial cargo-status value on load
})();

// ── Empty must not carry a seal (gate-in) ─────────────────────────────────────
// A separate block from the one above, and not inside it, because that one
// returns early when `require_seal_for_laden` is off — these are two different
// policies with two different switches.
//
// The server refuses this combination whatever the browser does. What this adds
// is the moment: the operator finds out while the box is still at the gate and
// the driver is still standing there, rather than after filling the rest of the
// form. The message names both ways out, because the costly reading is the
// second one — a laden box recorded as Empty is billed at the empty rate for
// its whole stay, and the seal is the only sign anything is wrong.
@if($companySetting?->block_seal_on_empty_in)
(function () {
    const cargo = document.getElementById('cargoStatusIn');
    const seal  = document.getElementById('sealNoIn');
    const err   = document.getElementById('emptySealErrIn');
    const form  = document.getElementById('gateInForm');
    if (!cargo || !seal || !err) return;

    function offending() {
        return cargo.value !== 'laden' && seal.value.trim() !== '';
    }

    function sync() {
        const bad = offending();
        err.classList.toggle('d-none', !bad);
        seal.classList.toggle('is-invalid', bad);
        if (bad) {
            err.textContent = 'An empty container has nothing to seal. Clear the seal number, '
                            + 'or change Laden / Empty to Laden if the box is loaded.';
        }
        return bad;
    }

    cargo.addEventListener('change', sync);
    seal.addEventListener('input', sync);

    // Capture phase, so this runs before the form's own submit handler starts
    // building the FormData and firing the request.
    form?.addEventListener('submit', function (e) {
        if (sync()) {
            e.preventDefault();
            e.stopImmediatePropagation();
            seal.focus();
            err.scrollIntoView({ block: 'center', behavior: 'smooth' });
        }
    }, true);

    sync();
})();
@endif

// ── Driver master typeahead ───────────────────────────────────────────────────
// Typing in any of the three driver fields (name / NIC / phone) queries the
// driver master; picking a match fills all three. Fields stay free-text so a
// brand-new driver is never blocked (they're added to the master on save).
(function () {
    const DRIVER_URL = @json(route('yard.driver-search'));

    const style = document.createElement('style');
    style.textContent = '.driver-ac-item:hover,.driver-ac-item.active{background:#eef2ff;}';
    document.head.appendChild(style);

    function esc(s) { const e = document.createElement('div'); e.textContent = (s == null ? '' : s); return e.innerHTML; }

    function attach(nameId, icId, phoneId) {
        const name  = document.getElementById(nameId);
        const ic    = document.getElementById(icId);
        const phone = document.getElementById(phoneId);
        if (!name || !ic || !phone) return;

        const box = document.createElement('div');
        box.className = 'driver-ac-menu shadow-sm';
        box.style.cssText = 'position:absolute;z-index:1085;display:none;max-height:240px;overflow:auto;' +
            'background:#fff;border:1px solid #ced4da;border-radius:.375rem;min-width:220px;';
        document.body.appendChild(box);

        let items = [], activeInput = null, timer = null;

        function hide() { box.style.display = 'none'; box.innerHTML = ''; items = []; }
        function position(inp) {
            const r = inp.getBoundingClientRect();
            box.style.left  = (window.scrollX + r.left) + 'px';
            box.style.top   = (window.scrollY + r.bottom + 2) + 'px';
            box.style.width = r.width + 'px';
        }
        function render(list) {
            if (!list.length) { hide(); return; }
            items = list;
            box.innerHTML = list.map((d, i) =>
                '<div class="driver-ac-item px-2 py-1" data-i="' + i + '" style="cursor:pointer;font-size:.85rem;line-height:1.25;">' +
                '<div class="fw-semibold">' + esc(d.name || '(no name)') + '</div>' +
                '<div class="text-muted" style="font-size:.75rem;">' +
                (d.nic_number ? esc(d.nic_number) : '') +
                (d.phone ? ' &middot; ' + esc(d.phone) : '') +
                (d.last_seen ? ' &middot; ' + esc(d.last_seen) : '') +
                '</div></div>'
            ).join('');
            position(activeInput);
            box.style.display = 'block';
        }
        function pick(d) {
            if (!d) return;
            if (d.name)       name.value  = d.name;
            if (d.nic_number) ic.value    = d.nic_number;
            if (d.phone)      phone.value = d.phone;
            // let any dependent handlers (e.g. WhatsApp) see the new phone
            phone.dispatchEvent(new Event('input', { bubbles: true }));
            hide();
        }
        function query(inp) {
            activeInput = inp;
            const q = inp.value.trim();
            clearTimeout(timer);
            if (q.length < 2) { hide(); return; }
            timer = setTimeout(async () => {
                try {
                    const res  = await fetch(DRIVER_URL + '?q=' + encodeURIComponent(q),
                                             { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
                    const data = await res.json();
                    if (document.activeElement === inp) render(data.results || []);
                } catch (e) { hide(); }
            }, 250);
        }

        [name, ic, phone].forEach(inp => {
            inp.addEventListener('input', () => query(inp));
            inp.addEventListener('focus', () => { if (inp.value.trim().length >= 2) query(inp); });
            inp.addEventListener('blur',  () => setTimeout(hide, 200));
        });
        box.addEventListener('mousedown', (e) => {
            const item = e.target.closest('.driver-ac-item');
            if (item) { e.preventDefault(); pick(items[+item.dataset.i]); }
        });
        window.addEventListener('resize', () => { if (box.style.display === 'block') position(activeInput); });
        window.addEventListener('scroll', () => { if (box.style.display === 'block') position(activeInput); }, true);
    }

    attach('driverNameIn',  'driverIcIn',  'driverPhoneIn');
    attach('driverNameOut', 'driverIcOut', 'driverPhoneOut');
})();

// ── Plate OCR Scan ────────────────────────────────────────────────────────────
(function () {
    const PLATE_OCR_URL = '{{ route("yard.ocr-plate") }}';
    const CSRF          = document.querySelector('meta[name="csrf-token"]')?.content || '';

    const btn      = document.getElementById('plateOcrBtnIn');
    const inp      = document.getElementById('plateOcrInputIn');
    const icon     = document.getElementById('plateOcrIconIn');
    const resultEl = document.getElementById('plateOcrResultIn');
    const plateInp = document.getElementById('vehiclePlateIn');

    if (!btn) return;

    function resizePlateImage(file) {
        var maxPx = 1600;
        return new Promise(function (resolve) {
            var url = URL.createObjectURL(file);
            var img = new Image();
            img.onload = function () {
                URL.revokeObjectURL(url);
                var w = img.naturalWidth, h = img.naturalHeight;
                var ratio = Math.min(maxPx / w, maxPx / h, 1);
                if (ratio >= 1) { resolve(file); return; }
                var canvas = document.createElement('canvas');
                canvas.width  = Math.round(w * ratio);
                canvas.height = Math.round(h * ratio);
                canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
                canvas.toBlob(function (blob) {
                    resolve(new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }));
                }, 'image/jpeg', 0.88);
            };
            img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
            img.src = url;
        });
    }

    // Insert a space between the letter prefix and digit suffix for display
    // e.g. WQR1234 → WQR 1234, SPQL9904 → SPQL 9904
    function formatPlate(p) {
        var m = p.match(/^([A-Z]{2,4})([0-9]{4,5})$/);
        return m ? m[1] + ' ' + m[2] : p;
    }

    btn.addEventListener('click', function () { inp.click(); });

    inp.addEventListener('change', async function () {
        if (!this.files || !this.files[0]) return;
        var file = this.files[0];
        this.value = '';

        icon.className     = 'spinner-border spinner-border-sm';
        btn.disabled       = true;
        resultEl.className = 'd-none';
        resultEl.innerHTML = '';

        try {
            var fileToSend = await resizePlateImage(file);
            var fd = new FormData();
            fd.append('image', fileToSend);
            fd.append('_token', CSRF);

            var res  = await fetch(PLATE_OCR_URL, { method: 'POST', body: fd });
            var data = await res.json();

            if (data.success && data.plate_no) {
                var display = formatPlate(data.plate_no);
                resultEl.className = 'mt-1 small';
                resultEl.innerHTML =
                    '<div class="alert alert-success py-1 px-2 mb-0 d-flex align-items-center gap-1 flex-wrap" style="font-size:.78rem;">' +
                    '<i class="bi bi-check-circle-fill text-success me-1"></i>' +
                    'Plate detected: <strong class="font-monospace mx-1">' + display + '</strong>' +
                    '<button type="button" class="btn btn-sm btn-success py-0 px-2 ms-1" id="plateAcceptBtn">Use this</button>' +
                    '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="plateDismissBtn">Dismiss</button>' +
                    '</div>';

                document.getElementById('plateAcceptBtn').addEventListener('click', function () {
                    plateInp.value = display;
                    plateInp.dispatchEvent(new Event('input'));
                    resultEl.className = 'd-none';
                    resultEl.innerHTML = '';
                });
                document.getElementById('plateDismissBtn').addEventListener('click', function () {
                    resultEl.className = 'd-none';
                    resultEl.innerHTML = '';
                });
            } else {
                resultEl.className = 'mt-1 small';
                resultEl.innerHTML =
                    '<span class="badge bg-warning-subtle text-warning border" style="font-size:.72rem;">' +
                    '<i class="bi bi-exclamation-triangle me-1"></i>' +
                    (data.message || 'Could not read plate - please enter manually') +
                    '</span>';
            }
        } catch (err) {
            resultEl.className = 'mt-1 small';
            resultEl.innerHTML =
                '<span class="badge bg-danger-subtle text-danger border" style="font-size:.72rem;">' +
                '<i class="bi bi-wifi-off me-1"></i>Plate OCR request failed.' +
                '</span>';
        } finally {
            icon.className = 'bi bi-camera';
            btn.disabled   = false;
        }
    });

    // Clear suggestion when user manually edits the plate field
    plateInp.addEventListener('input', function () {
        if (resultEl.querySelector('#plateAcceptBtn')) {
            resultEl.className = 'd-none';
            resultEl.innerHTML = '';
        }
    });

    // Expose for guard-post re-scan
    window._gpPlateScan = async function (file) {
        icon.className     = 'spinner-border spinner-border-sm';
        btn.disabled       = true;
        resultEl.className = 'd-none';
        resultEl.innerHTML = '';
        try {
            var fileToSend = await resizePlateImage(file);
            var fd = new FormData();
            fd.append('image', fileToSend);
            fd.append('_token', CSRF);
            var res  = await fetch(PLATE_OCR_URL, { method: 'POST', body: fd });
            var data = await res.json();
            if (data.success && data.plate_no) {
                var display = formatPlate(data.plate_no);
                resultEl.className = 'mt-1 small';
                resultEl.innerHTML =
                    '<div class="alert alert-success py-1 px-2 mb-0 d-flex align-items-center gap-1 flex-wrap" style="font-size:.78rem;">' +
                    '<i class="bi bi-check-circle-fill text-success me-1"></i>' +
                    'Plate detected: <strong class="font-monospace mx-1">' + display + '</strong>' +
                    '<button type="button" class="btn btn-sm btn-success py-0 px-2 ms-1" id="plateAcceptBtn">Use this</button>' +
                    '<button type="button" class="btn btn-sm btn-outline-secondary py-0 px-2" id="plateDismissBtn">Dismiss</button>' +
                    '</div>';
                document.getElementById('plateAcceptBtn').addEventListener('click', function () {
                    plateInp.value = display;
                    plateInp.dispatchEvent(new Event('input'));
                    resultEl.className = 'd-none';
                    resultEl.innerHTML = '';
                });
                document.getElementById('plateDismissBtn').addEventListener('click', function () {
                    resultEl.className = 'd-none';
                    resultEl.innerHTML = '';
                });
            } else {
                resultEl.className = 'mt-1 small';
                resultEl.innerHTML =
                    '<span class="badge bg-warning-subtle text-warning border" style="font-size:.72rem;">' +
                    '<i class="bi bi-exclamation-triangle me-1"></i>' +
                    (data.message || 'Could not read plate - please enter manually') +
                    '</span>';
            }
        } catch (err) {
            resultEl.className = 'mt-1 small';
            resultEl.innerHTML =
                '<span class="badge bg-danger-subtle text-danger border" style="font-size:.72rem;">' +
                '<i class="bi bi-wifi-off me-1"></i>Plate OCR request failed.' +
                '</span>';
        } finally {
            icon.className = 'bi bi-camera';
            btn.disabled   = false;
        }
    };
})();

// ── Guard Post Re-scan from captured photo ────────────────────────────────────
window.gpRescan = async function (btnEl, url, type) {
    var origHtml = btnEl.innerHTML;
    btnEl.innerHTML = '<span class="spinner-border spinner-border-sm" style="width:.6rem;height:.6rem;border-width:1px;"></span>';
    btnEl.disabled = true;
    // Determine direction from which panel contains the button
    var isOut = !!btnEl.closest('#gpVerifyPanelOut');
    try {
        var r = await fetch(url);
        if (!r.ok) throw new Error('fetch');
        var blob = await r.blob();
        var ext  = blob.type.includes('png') ? 'png' : 'jpg';
        var file = new File([blob], 'rescan.' + ext, { type: blob.type || 'image/jpeg' });
        if (type === 'container') {
            var fn = isOut ? window._gpContainerScanOut : window._gpContainerScan;
            if (fn) fn(file);
        } else if (type === 'plate') {
            var fn = isOut ? window._gpPlateScanOut : window._gpPlateScan;
            if (fn) fn(file);
        }
    } catch (e) {
        btnEl.innerHTML = '<i class="bi bi-exclamation-triangle" style="color:#dc2626;"></i>';
        setTimeout(function () { btnEl.innerHTML = origHtml; btnEl.disabled = false; }, 2000);
        return;
    }
    btnEl.innerHTML = origHtml;
    btnEl.disabled  = false;
};

// ── Job Type dynamic behaviour + cross-field validation ───────────────────────
(function () {
    const sel                = document.getElementById('jobTypeSelect');
    const descEl             = document.getElementById('jobTypeDesc');
    const alertsEl           = document.getElementById('jobTypeAlerts');
    const reeferNotice       = document.getElementById('reeferNotice');
    const cargoNotice        = document.getElementById('cargoTransferNotice');
    const returnReasonSection= document.getElementById('returnReasonSection');
    const cargoSel           = document.getElementById('cargoStatusIn');
    const sealInp            = document.getElementById('sealNoIn');

    function renderAlerts(items) {
        if (!alertsEl) return;
        alertsEl.innerHTML = items.map(function (a) {
            return '<div class="alert alert-' + a.type + ' py-2 px-3 mb-1 small d-flex align-items-start gap-2" style="font-size:.78rem;">' +
                   '<i class="bi ' + a.icon + ' flex-shrink-0 mt-1"></i><span>' + a.text + '</span></div>';
        }).join('');
    }

    function applyJobType(opt) {
        if (!opt || !opt.value) {
            if (descEl) descEl.textContent = '';
            if (reeferNotice) reeferNotice.classList.add('d-none');
            if (cargoNotice)  cargoNotice.classList.add('d-none');
            if (returnReasonSection) returnReasonSection.classList.add('d-none');
            if (alertsEl) alertsEl.innerHTML = '';
            return;
        }

        if (descEl) descEl.textContent = opt.dataset.desc || '';
        if (reeferNotice) reeferNotice.classList.toggle('d-none', opt.dataset.reefer !== '1');
        if (cargoNotice)  cargoNotice.classList.toggle('d-none', opt.dataset.cargoTransfer !== '1');

        var isEmptyReturn = opt.dataset.isEmptyReturn === '1';
        if (returnReasonSection) {
            returnReasonSection.classList.toggle('d-none', !isEmptyReturn);
            if (!isEmptyReturn) {
                // Clear selection when switching away from Empty Return
                returnReasonSection.querySelectorAll('input[name="return_reason"]')
                    .forEach(function (r) { r.checked = false; });
            }
        }

        var cargoHint    = opt.dataset.cargoHint    || '';
        var damageCapture = opt.dataset.damageCapture === '1';
        var approvalReq  = opt.dataset.approval     === '1';
        var sealHint     = opt.dataset.sealHint     === '1';
        var jobName      = opt.dataset.name         || '';

        var alerts = [];

        // ── Auto-set cargo status ────────────────────────────────────────────
        if (cargoHint && cargoSel) {
            cargoSel.value = cargoHint;
            // Notify listeners (seal no-seal-reason reveal, reefer service toggle) —
            // a programmatic value change doesn't fire 'change' on its own.
            cargoSel.dispatchEvent(new Event('change'));
            var label = cargoHint === 'empty' ? 'Empty' : 'Laden';
            alerts.push({ type: 'info', icon: 'bi-arrow-repeat',
                text: 'Cargo status auto-set to <strong>' + label + '</strong> for <em>' + jobName + '</em>.' });
        }

        // ── Seal number reminder ─────────────────────────────────────────────
        if (sealHint && sealInp && !sealInp.value.trim()) {
            alerts.push({ type: 'warning', icon: 'bi-shield-lock',
                text: 'This job type typically involves a <strong>sealed container</strong> - enter the seal number if available.' });
        }

        // ── Damage / condition capture reminder ──────────────────────────────
        if (damageCapture) {
            alerts.push({ type: 'warning', icon: 'bi-clipboard2-check',
                text: 'A <strong>condition survey and damage capture</strong> will be required after gate-in for this job type.' });
        }

        // ── Approval required heads-up ───────────────────────────────────────
        if (approvalReq) {
            alerts.push({ type: 'info', icon: 'bi-hourglass-split',
                text: 'This job type requires <strong>supervisor approval</strong> - the record will remain pending until approved.' });
        }

        renderAlerts(alerts);
    }

    // ── Also re-check seal hint when seal number is typed ───────────────────
    if (sealInp) {
        sealInp.addEventListener('input', function () {
            if (sel && sel.value) applyJobType(sel.selectedOptions[0]);
        });
    }

    function bindJobTypeEvents() {
        if (!sel) return;
        if (typeof $ !== 'undefined') {
            // Use both generic change AND Select2-specific events for maximum reliability
            $(sel).off('change.jt select2:select.jt select2:unselect.jt')
                  .on('change.jt select2:select.jt select2:unselect.jt', function () {
                      applyJobType(sel.selectedOptions[0]);
                  });
        } else {
            sel.removeEventListener('change', applyJobType);
            sel.addEventListener('change', function () { applyJobType(sel.selectedOptions[0]); });
        }
        if (sel.value) applyJobType(sel.selectedOptions[0]);
    }

    // Bind immediately (scripts run after DOM is built)
    bindJobTypeEvents();

    // Re-bind on DOMContentLoaded so Select2-specific events are registered
    // after Select2 itself has initialised those event names on the element.
    document.addEventListener('DOMContentLoaded', bindJobTypeEvents);
})();

// ── Gate Movement delete pre-check modal ────────────────────────────────────
(function () {
    const CSRF = document.querySelector('meta[name="csrf-token"]')?.content || '';
    let deleteUrl = '';

    document.addEventListener('click', function (e) {
        // Delete trigger button
        const btn = e.target.closest('.js-mv-delete');
        if (btn) {
            e.preventDefault();

            deleteUrl = btn.dataset.deleteUrl;
            const checkUrl = btn.dataset.checkUrl;

            // Lazy-init: modal HTML is parsed after this script block, so getElementById works here
            const modalEl    = document.getElementById('mvDeleteModal');
            if (!modalEl) return;
            const bsModal    = bootstrap.Modal.getOrCreateInstance(modalEl);
            const titleEl    = document.getElementById('mvDeleteTitle');
            const bodyEl     = document.getElementById('mvDeleteBody');
            const confirmBtn = document.getElementById('mvDeleteConfirmBtn');

            if (titleEl)    titleEl.textContent = 'Checking…';
            if (bodyEl)     bodyEl.innerHTML = '<div class="text-center py-3"><span class="spinner-border spinner-border-sm"></span> Checking dependencies…</div>';
            if (confirmBtn) { confirmBtn.classList.add('d-none'); confirmBtn.disabled = false; }
            bsModal.show();

            fetch(checkUrl, { headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(data => {
                    const mvLabel = (data.movement_type === 'in' ? 'Gate-In' : 'Gate-Out')
                        + ' · ' + data.container_no
                        + (data.movement_time ? ' · ' + data.movement_time : '');

                    if (titleEl) titleEl.textContent = 'Delete ' + mvLabel;

                    let html = '';

                    if (data.blocks && data.blocks.length) {
                        html += '<div class="alert alert-danger py-2 mb-3 small"><strong><i class="bi bi-x-octagon-fill me-1"></i>Cannot delete - resolve the following first:</strong>'
                            + '<ul class="mb-0 mt-2 ps-3">';
                        data.blocks.forEach(b => {
                            html += '<li><i class="bi ' + b.icon + ' me-1"></i>' + b.message + '</li>';
                        });
                        html += '</ul></div>';
                    }

                    if (data.warnings && data.warnings.length) {
                        html += '<div class="alert alert-warning py-2 mb-3 small"><strong><i class="bi bi-exclamation-triangle-fill me-1"></i>Warnings - review before confirming:</strong>'
                            + '<ul class="mb-0 mt-2 ps-3">';
                        data.warnings.forEach(w => {
                            html += '<li><i class="bi ' + w.icon + ' me-1"></i>' + w.message + '</li>';
                        });
                        html += '</ul></div>';
                    }

                    if (data.safe && !data.blocks?.length) {
                        if (!data.warnings?.length) {
                            html += '<p class="text-muted small mb-0">No linked transactions found. This movement can be safely deleted.</p>';
                        }
                        if (confirmBtn) confirmBtn.classList.remove('d-none');
                    }

                    if (bodyEl) bodyEl.innerHTML = html;
                })
                .catch(() => {
                    const bodyEl2 = document.getElementById('mvDeleteBody');
                    if (bodyEl2) bodyEl2.innerHTML = '<div class="alert alert-danger small">Failed to check dependencies. Please try again.</div>';
                });
            return;
        }

        // Confirm button (delegated — avoids the same init-timing problem)
        const confirmBtn = e.target.closest('#mvDeleteConfirmBtn');
        if (confirmBtn && !confirmBtn.disabled) {
            confirmBtn.disabled = true;
            confirmBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Deleting…';

            const form = document.createElement('form');
            form.method = 'POST';
            form.action = deleteUrl;
            form.innerHTML = '<input type="hidden" name="_token" value="' + CSRF + '">'
                           + '<input type="hidden" name="_method" value="DELETE">'
                           + '<input type="hidden" name="_redirect" value="' + window.location.href + '">';
            document.body.appendChild(form);
            form.submit();
        }
    });
})();
</script>

{{-- Movement delete confirmation modal --}}
<div class="modal fade" id="mvDeleteModal" tabindex="-1" aria-labelledby="mvDeleteTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header border-0 pb-1">
                <h6 class="modal-title fw-semibold" id="mvDeleteTitle">Delete Movement</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-2" id="mvDeleteBody"></div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-outline-secondary btn-sm" data-bs-dismiss="modal">Cancel</button>
                <button type="button" id="mvDeleteConfirmBtn" class="btn btn-danger btn-sm d-none">
                    <i class="bi bi-trash me-1"></i>Delete permanently
                </button>
            </div>
        </div>
    </div>
</div>

@if($companySetting?->enable_guard_post)
{{-- ── Guard Post status in the gate lookup (Phase A) ── --}}
<script>
(function () {
    const CHECK_URL = '{{ route('yard.guard-post-check') }}';

    async function checkGuardPost(no, direction, bannerId, captureFieldId) {
        const banner = document.getElementById(bannerId);
        if (!banner) return;
        no = (no || '').trim().toUpperCase();
        if (!/^[A-Z]{4}[0-9]{7}$/.test(no)) { banner.classList.add('d-none'); banner.innerHTML = ''; return; }
        try {
            const res  = await fetch(CHECK_URL + '?container_no=' + encodeURIComponent(no) + '&direction=' + direction,
                                     { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            renderGpBanner(banner, await res.json(), direction, captureFieldId);
        } catch (e) { banner.classList.add('d-none'); }
    }

    function renderGpBanner(banner, data, direction, captureFieldId) {
        // Inject (or clear) the rich verification panel that mirrors the queue path.
        // On the queue-promote path the panel is already server-rendered (outside the
        // slot); don't inject a second copy — it would clash on element ids.
        const slot = document.getElementById(direction === 'out' ? 'gpPanelSlotOut' : 'gpPanelSlot');
        const existingPanel = document.getElementById(direction === 'out' ? 'gpVerifyPanelOut' : 'gpVerifyPanel');
        const serverPanelPresent = existingPanel && slot && !slot.contains(existingPanel);
        if (slot && !serverPanelPresent) slot.innerHTML = (data && data.panel_html) ? data.panel_html : '';
        if (!data || !data.enabled || !data.match) { banner.classList.add('d-none'); banner.innerHTML = ''; return; }
        const c = data.capture;
        let cls, icon, text, btn = '';
        if (data.actionable) {
            cls = 'alert-success'; icon = 'bi-shield-check';
            text = 'Guard Post <strong>cleared</strong> - ' + c.reference_no + (c.cleared_at ? ' &middot; ' + c.cleared_at : '');
            btn  = '<button type="button" class="btn btn-sm btn-success ms-2 flex-shrink-0" id="gpUse_' + direction +
                   '"><i class="bi bi-link-45deg me-1"></i>Use this capture</button>';
        } else if (c.linked) {
            cls = 'alert-secondary'; icon = 'bi-link';
            text = 'Guard Post capture ' + c.reference_no + ' is already linked to a gate movement.';
        } else if (c.status === 'pending') {
            cls = 'alert-warning'; icon = 'bi-hourglass-split';
            text = 'Guard Post capture ' + c.reference_no + ' is <strong>pending clearance</strong> - clear it in the Review Queue, or proceed without linking.';
        } else if (c.status === 'hold') {
            cls = 'alert-warning'; icon = 'bi-pause-circle';
            text = 'Guard Post capture ' + c.reference_no + ' is <strong>on hold</strong> - verify before proceeding.';
        } else if (c.status === 'rejected') {
            cls = 'alert-danger'; icon = 'bi-x-octagon';
            text = 'Guard Post capture ' + c.reference_no + ' was <strong>rejected</strong> - do not proceed without checking.';
        } else { banner.classList.add('d-none'); return; }

        banner.className = 'mb-2 alert ' + cls + ' py-2 small d-flex align-items-center';
        banner.innerHTML = '<i class="bi ' + icon + ' me-2"></i><span class="flex-grow-1">' + text + '</span>' + btn;
        banner.classList.remove('d-none');

        if (data.actionable && data.prefill) {
            document.getElementById('gpUse_' + direction)
                ?.addEventListener('click', function () { applyGpPrefill(data.prefill, direction, captureFieldId, this); });
        }
    }

    function applyGpPrefill(pf, direction, captureFieldId, btn) {
        const field = document.getElementById(captureFieldId);
        if (field) field.value = pf.guard_capture_id;          // link on submit
        const form = document.getElementById(direction === 'out' ? 'gateOutForm' : 'gateInForm');
        const set  = (name, val) => { if (!val) return; const el = form?.querySelector('[name="' + name + '"]'); if (el && !el.value) el.value = val; };
        set('vehicle_plate', pf.vehicle_plate);
        set('driver_name',   pf.driver_name);
        set('driver_ic',     pf.driver_ic);
        set('driver_phone',  pf.driver_phone);
        if (direction !== 'out' && pf.equipment_type_id) {
            const eqtSel = document.getElementById('gateEqtSelect');
            if (eqtSel) for (const opt of eqtSel.options) {
                if (String(opt.value) === String(pf.equipment_type_id)) {
                    if (typeof $ !== 'undefined') $(eqtSel).val(opt.value).trigger('change');
                    else { eqtSel.value = opt.value; eqtSel.dispatchEvent(new Event('change')); }
                    break;
                }
            }
        }
        btn.disabled = true;
        btn.innerHTML = '<i class="bi bi-check2 me-1"></i>Linked';
    }

    // Triggers — gate-in on the typed/scanned number; gate-out when a container is picked.
    const inpIn = document.getElementById('containerNoIn');
    if (inpIn) inpIn.addEventListener('blur', () => checkGuardPost(inpIn.value, 'in', 'gpStatusIn', 'gateInGuardCaptureId'));

    if (typeof $ !== 'undefined') {
        $('#containerSearch').on('select2:select change', function () {
            checkGuardPost($(this).val(), 'out', 'gpStatusOut', 'gateOutGuardCaptureId');
        });
    }
})();
</script>
@endif
@endpush
