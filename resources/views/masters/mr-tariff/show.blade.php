@extends('layouts.app')

@section('title', 'M&R Tariff - ' . $mrTariff->name)

@section('breadcrumb')
    <li class="breadcrumb-item">Setup</li>
    <li class="breadcrumb-item"><a href="{{ route('masters.mr-tariff.index') }}">M&amp;R Tariff</a></li>
    <li class="breadcrumb-item active">{{ $mrTariff->name }}</li>
@endsection

@section('content')

@if(session('success'))
<div class="alert alert-success alert-dismissible fade show py-2 small" role="alert">
    <i class="bi bi-check-circle me-1"></i>{{ session('success') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif
@if(session('error'))
<div class="alert alert-danger alert-dismissible fade show py-2 small" role="alert">
    <i class="bi bi-exclamation-circle me-1"></i>{{ session('error') }}
    <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
</div>
@endif
@if($errors->any())
<div class="alert alert-danger py-2 small">
    <ul class="mb-0">@foreach($errors->all() as $e)<li>{{ $e }}</li>@endforeach</ul>
</div>
@endif

{{-- ── Header card ── --}}
<div class="card content-card mb-4">
    <div class="card-header d-flex align-items-center justify-content-between py-2">
        <span>
            <i class="bi bi-tools me-2 text-primary"></i>
            <strong>{{ $mrTariff->name }}</strong>
            @if(!$mrTariff->is_active)
                <span class="badge bg-secondary ms-2">Inactive</span>
            @endif
        </span>
        <div class="d-flex gap-2">
            @can('masters.mr-tariff.edit')
            <button class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#editHeaderModal">
                <i class="bi bi-pencil me-1"></i>Edit Header
            </button>
            @endcan
            <a href="{{ route('masters.mr-tariff.index') }}" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-arrow-left me-1"></i>Back
            </a>
        </div>
    </div>
    <div class="card-body">
        <div class="row g-3 small">
            <div class="col-md-3">
                <div class="text-muted">Owner / Customer</div>
                <div class="fw-semibold">{{ $mrTariff->customer->name ?? '- Default / All -' }}</div>
            </div>
            <div class="col-md-3">
                <div class="text-muted">Validity</div>
                <div class="fw-semibold">{{ $mrTariff->validity_label }}</div>
            </div>
            <div class="col-md-2">
                <div class="text-muted">Currency</div>
                <div class="fw-semibold font-monospace">{{ $mrTariff->currency }}</div>
            </div>
            <div class="col-md-2">
                <div class="text-muted">Applicable Sizes</div>
                <div class="fw-semibold">
                    @if($mrTariff->applicable_sizes)
                        {{ implode("', ", $mrTariff->applicable_sizes) }}'
                    @else
                        All
                    @endif
                </div>
            </div>
            <div class="col-md-2">
                <div class="text-muted">Labour Rate / Hour</div>
                <div class="fw-semibold">{{ $mrTariff->labour_rate !== null ? number_format((float) $mrTariff->labour_rate, 2) : 'Not set' }}
                    @if($mrTariff->labour_rate_is_default)<span class="badge bg-warning text-dark">Default</span>@endif
                </div>
            </div>
        </div>
        @if($mrTariff->notes)
        <div class="mt-2 text-muted small border-top pt-2">{{ $mrTariff->notes }}</div>
        @endif
    </div>
</div>

@if($mrTariff->labour_rate === null && $mrTariff->is_active)
<div class="alert alert-warning py-2 small">
    <i class="bi bi-exclamation-triangle me-1"></i>No labour rate is set on this tariff. Items with labour hours are not priced
    {{ $customerRates->isNotEmpty() ? 'for customers without their own rate' : '' }} until one is set (<strong>Edit Header</strong>).
</div>
@endif

@unless($mrTariff->customer_id)
    @include('masters.mr-tariff._customer_rates')
@endunless

@include('masters.mr-tariff._items_tab')

{{-- ── Edit Header Modal ── --}}
<div class="modal fade" id="editHeaderModal" tabindex="-1">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <form method="POST" action="{{ route('masters.mr-tariff.update', $mrTariff) }}">
                @csrf @method('PATCH')
                <div class="modal-header border-0 pb-0">
                    <h6 class="modal-title"><i class="bi bi-pencil me-1 text-primary"></i>Edit Tariff Header</h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Tariff Name <span class="text-danger">*</span></label>
                        <input type="text" name="name" class="form-control" required maxlength="100"
                               value="{{ $mrTariff->name }}">
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Owner / Customer</label>
                        <select name="customer_id" class="form-select s2-code" data-s2-sel="name">
                            <option value="">- Default / All Customers -</option>
                            @foreach($customers as $c)
                                <option value="{{ $c->id }}" data-code="{{ $c->code }}" data-name="{{ $c->name }}" {{ $mrTariff->customer_id == $c->id ? 'selected' : '' }}>
                                    {{ $c->code }} - {{ $c->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Valid From <span class="text-danger">*</span></label>
                            <input type="date" name="valid_from" class="form-control" required
                                   value="{{ $mrTariff->valid_from->format('Y-m-d') }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Valid To</label>
                            <input type="date" name="valid_to" class="form-control"
                                   value="{{ $mrTariff->valid_to?->format('Y-m-d') }}">
                        </div>
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Currency <span class="text-danger">*</span></label>
                            <input type="text" name="currency" class="form-control text-uppercase font-monospace"
                                   maxlength="3" required value="{{ $mrTariff->currency }}"
                                   oninput="this.value=this.value.toUpperCase()">
                        </div>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-md-4">
                            <label class="form-label fw-semibold">Labour Rate / Hour</label>
                            <input type="number" name="labour_rate" class="form-control" step="0.01" min="0.01"
                                   value="{{ $mrTariff->labour_rate }}" placeholder="Not set">
                            <div class="form-text">In the tariff's currency. Until it is set, only items without labour hours or with a flat price are priced.</div>
                            @if($mrTariff->labour_rate_is_default)
                            <div class="form-check mt-1">
                                <input class="form-check-input" type="checkbox" name="confirm_labour_rate" value="1" id="confirmLabourRate">
                                <label class="form-check-label small" for="confirmLabourRate">Confirm this default rate</label>
                            </div>
                            @endif
                        </div>
                        <div class="col-md-8">
                            <label class="form-label fw-semibold">Part of an additional block</label>
                            <select name="charge_full_block" class="form-select">
                                <option value="1" @selected($mrTariff->charge_full_block)>Charge the full block</option>
                                <option value="0" @selected(! $mrTariff->charge_full_block)>Charge only the part used</option>
                            </select>
                            <div class="form-text">For sizes, e.g. 2 extra inches when each additional is 6. Pieces are always charged by the full block.</div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-semibold">Applicable Sizes</label>
                        <div class="d-flex gap-3">
                            @foreach(['20', '40', '45'] as $sz)
                            <div class="form-check">
                                <input class="form-check-input" type="checkbox" name="applicable_sizes[]"
                                       value="{{ $sz }}" id="editSz{{ $sz }}"
                                       {{ in_array($sz, $mrTariff->applicable_sizes ?? ['20','40','45']) ? 'checked' : '' }}>
                                <label class="form-check-label" for="editSz{{ $sz }}">{{ $sz }}'</label>
                            </div>
                            @endforeach
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold">Notes</label>
                        <textarea name="notes" class="form-control" rows="2" maxlength="500">{{ $mrTariff->notes }}</textarea>
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    @can('masters.mr-tariff.edit')
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-save me-1"></i>Save
                    </button>
                    @endcan
                </div>
            </form>
        </div>
    </div>
</div>

@endsection
