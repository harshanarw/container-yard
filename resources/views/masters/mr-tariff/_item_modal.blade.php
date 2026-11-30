{{-- One form for adding and editing a tariff item (filled in by _items_tab). --}}
<div class="modal fade" id="itemModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST" id="itemForm">
                @csrf
                <input type="hidden" name="_method" value="PATCH">
                <div class="modal-header border-0 pb-0">
                    <h6 class="modal-title" id="itemModalTitle"></h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-md-3">
                            <label class="form-label fw-semibold small">Tariff code</label>
                            <input type="text" name="tariff_code" data-field="tariff_code" class="form-control form-control-sm font-monospace" maxlength="20">
                        </div>
                        <div class="col-md-5">
                            <label class="form-label fw-semibold small">Description <span class="text-danger">*</span></label>
                            <input type="text" name="description" data-field="description" class="form-control form-control-sm" maxlength="150" required>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Work <span class="text-danger">*</span></label>
                            <select name="operation_type" data-field="operation_type" data-default="straight" class="form-select form-select-sm" required>
                                @foreach($operationTypes as $op)
                                    <option value="{{ $op }}">{{ ucfirst($op) }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-2">
                            <label class="form-label fw-semibold small">Unit <span class="text-danger">*</span></label>
                            <select name="unit_type" data-field="unit_type" data-default="nos" class="form-select form-select-sm" required>
                                @foreach($unitTypes as $ut)
                                    <option value="{{ $ut }}">{{ \App\Support\MeasureUnit::CHOICES[$ut] }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <div class="fw-semibold small mb-1">Which damages it prices</div>
                    <div class="text-muted small mb-2">It needs both a component and a repair. Without them, it is only picked by hand. The other fields limit it further.</div>
                    <div class="row g-2 mb-3">
                        @foreach(['component' => 'Component', 'repair' => 'Repair', 'damage' => 'Damage'] as $type => $label)
                        <div class="col-md-4">
                            <label class="form-label small">{{ $label }}</label>
                            <select name="{{ $type }}_code_id" data-field="{{ $type }}_code_id" class="form-select form-select-sm item-code">
                                <option value=""></option>
                                @foreach($codes[$type] ?? [] as $c)
                                    <option value="{{ $c->id }}">{{ $c->code }} - {{ $c->name }}</option>
                                @endforeach
                            </select>
                        </div>
                        @endforeach
                        <div class="col-md-3">
                            <label class="form-label small">Box size</label>
                            <select name="box_size" data-field="box_size" class="form-select form-select-sm">
                                <option value="">Any</option>
                                @foreach(['20', '40', '45'] as $sz)
                                    <option value="{{ $sz }}">{{ $sz }}'</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small">Box types</label>
                            <input type="text" name="box_types" data-field="box_types" class="form-control form-control-sm text-uppercase" maxlength="30" placeholder="Any, or OT">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small">Location faces</label>
                            <input type="text" name="location_faces" data-field="location_faces" class="form-control form-control-sm text-uppercase" maxlength="20" placeholder="Any, or L,R">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small">Location rows</label>
                            <input type="text" name="location_rows" data-field="location_rows" class="form-control form-control-sm text-uppercase" maxlength="10" placeholder="Any, or H">
                        </div>
                    </div>

                    <div class="row g-2">
                        <div class="col-md-3">
                            <label class="form-label small">Flat price per repair</label>
                            <input type="number" name="flat_price" data-field="flat_price" class="form-control form-control-sm" step="0.01" min="0" placeholder="Priced by size">
                        </div>
                        <div class="col-md-3">
                            <label class="form-label small">Planned hours</label>
                            <input type="number" name="planned_hours" data-field="planned_hours" class="form-control form-control-sm" step="0.01" min="0"
                                   title="Flat price only. Shows the time needed; it does not change the price.">
                        </div>
                        <div class="col-md-6">
                            <label class="form-label small">Notes</label>
                            <input type="text" name="notes" data-field="notes" class="form-control form-control-sm" maxlength="500">
                        </div>
                    </div>
                    <div class="form-check form-switch mt-3" id="itemActiveWrap">
                        <input class="form-check-input" type="checkbox" name="is_active" value="1" data-field="is_active" id="itemActive">
                        <label class="form-check-label small" for="itemActive">Use this item</label>
                    </div>
                    <div class="form-check mt-2" id="itemConfirmWrap">
                        <input class="form-check-input" type="checkbox" name="confirm_price" value="1" id="itemConfirm">
                        <label class="form-check-label small" for="itemConfirm">Confirm this default price</label>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Save</button>
                </div>
            </form>
        </div>
    </div>
</div>
