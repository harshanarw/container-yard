@extends('layouts.app')

@section('title', $typeLabel . ' Codes')

@section('breadcrumb')
    <li class="breadcrumb-item">Setup</li>
    <li class="breadcrumb-item">M&amp;R Codes</li>
    <li class="breadcrumb-item active">{{ $typeLabel }}</li>
@endsection

@section('content')

@php
$icons = [
    'location'       => 'bi-map',
    'component'      => 'bi-puzzle',
    'damage'         => 'bi-exclamation-diamond',
    'repair'         => 'bi-wrench-adjustable',
    'material'       => 'bi-layers',
    'responsibility' => 'bi-person-check',
];
$icon       = $icons[$type] ?? 'bi-code-square';
$baseUrl    = url('masters/mr-codes/' . $type);
$reorderUrl = route('masters.mr-codes.reorder', $type);
$storeUrl   = route('masters.mr-codes.store', $type);
@endphp

<div class="page-header d-flex align-items-center justify-content-between">
    <div>
        <h4><i class="bi {{ $icon }} me-2 text-primary"></i>{{ $typeLabel }} Codes</h4>
        <p class="text-muted mb-0 small">
            M&amp;R standard codes for <strong>{{ strtolower($typeLabel) }}</strong>.
            Short codes are used in CEDEX strings. <span class="badge bg-info-subtle text-info border border-info-subtle">IICL</span>
            codes come from the IICL Equipment Code Standards (<code>mr-codes:import-iicl</code>);
            they arrive inactive and are switched on when the old codes are retired.
        </p>
    </div>
    @can('masters.mr-codes.create')
    <button class="btn btn-primary btn-sm" data-bs-toggle="modal" data-bs-target="#addModal">
        <i class="bi bi-plus-circle me-1"></i>Add Code
    </button>
    @endcan
</div>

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

{{-- Type selector tabs --}}
@php
$allTypes = \App\Models\MrCode::TYPES;
@endphp
<div class="mb-3">
    <div class="d-flex flex-wrap gap-1">
        @foreach($allTypes as $slug => $label)
        <a href="{{ route('masters.mr-codes.index', $slug) }}"
           class="btn btn-sm {{ $slug === $type ? 'btn-primary' : 'btn-outline-secondary' }}">
            {{ $label }}
        </a>
        @endforeach
    </div>
</div>

{{-- Filters: the IICL import brings hundreds of codes. --}}
<form method="GET" class="card content-card mb-3" id="mrCodeFilters">
    <div class="card-body py-2">
        <div class="row g-2 align-items-end">
            <div class="col-md-3">
                <label class="form-label small mb-1">Search code or name</label>
                <input type="text" name="q" value="{{ $filters['q'] }}" class="form-control form-control-sm" placeholder="e.g. DT or Dent">
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Standard</label>
                <select name="standard" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="iicl" @selected($filters['standard'] === 'iicl')>IICL</option>
                    <option value="own" @selected($filters['standard'] === 'own')>Yard's own</option>
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small mb-1">Applies to</label>
                <select name="family" class="form-select form-select-sm">
                    <option value="">Any equipment</option>
                    @foreach(\App\Models\MrCodeFamily::FAMILIES as $fam => $famLabel)
                        <option value="{{ $fam }}" @selected($filters['family'] === $fam)>{{ $fam }} · {{ $famLabel }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Status</label>
                <select name="status" class="form-select form-select-sm">
                    <option value="">All</option>
                    <option value="active" @selected($filters['status'] === 'active')>Active</option>
                    <option value="inactive" @selected($filters['status'] === 'inactive')>Inactive</option>
                </select>
            </div>
            <div class="col-md-2 d-flex gap-1">
                <button class="btn btn-sm btn-primary"><i class="bi bi-funnel me-1"></i>Filter</button>
                @if($filtered)
                    <a href="{{ route('masters.mr-codes.index', $type) }}" class="btn btn-sm btn-outline-secondary">Clear</a>
                @endif
            </div>
        </div>
    </div>
</form>

<div class="card content-card">
    <div class="card-body p-0">
        @if($filtered)
            <div class="small text-muted px-3 pt-2"><i class="bi bi-info-circle me-1"></i>Drag to reorder is available on the unfiltered list.</div>
        @endif
        <table class="table table-hover align-middle mb-0">
            <thead class="table-light">
                <tr>
                    <th class="ps-3" style="width:36px;"></th>
                    <th style="width:40px;">#</th>
                    <th style="width:90px;">Code</th>
                    <th>Name</th>
                    <th>Description</th>
                    <th style="width:110px;">Standard</th>
                    <th style="width:150px;">Applies to</th>
                    <th style="width:90px;" class="text-center">Status</th>
                    <th style="width:100px;" class="text-end pe-3">Actions</th>
                </tr>
            </thead>
            <tbody id="sortableBody">
            @forelse($items as $item)
                <tr data-id="{{ $item->id }}" class="{{ $item->is_active ? '' : 'table-secondary text-muted' }}">
                    <td class="ps-3 {{ $filtered ? '' : 'drag-handle' }}" style="{{ $filtered ? '' : 'cursor:grab;' }}" title="{{ $filtered ? '' : 'Drag to reorder' }}">
                        @unless($filtered)<i class="bi bi-grip-vertical text-muted"></i>@endunless
                    </td>
                    <td class="small text-muted fw-semibold">{{ $item->sort_order }}</td>
                    <td>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle font-monospace">
                            {{ $item->code }}
                        </span>
                    </td>
                    <td class="fw-semibold small">{{ $item->name }}</td>
                    <td class="small text-muted">{{ $item->description ?? '-' }}</td>
                    <td class="small">
                        @if($item->is_iicl)
                            <span class="badge bg-info-subtle text-info border border-info-subtle">IICL</span>
                            <div class="text-muted" style="font-size:.68rem;">{{ $item->iicl_revision?->format('d M Y') }}</div>
                        @else
                            <span class="text-muted">Yard's own</span>
                        @endif
                    </td>
                    <td>
                        @foreach($item->families->sortBy(fn ($f) => array_search($f->family, array_keys(\App\Models\MrCodeFamily::FAMILIES))) as $fam)
                            <span class="badge bg-light text-dark border font-monospace" style="font-size:.66rem;"
                                  title="{{ \App\Models\MrCodeFamily::FAMILIES[$fam->family] ?? $fam->family }}{{ $fam->name && $fam->name !== $item->name ? ': ' . $fam->name : '' }}">{{ $fam->family }}@if($fam->name && strcasecmp($fam->name, $item->name) !== 0)*@endif</span>
                        @endforeach
                    </td>
                    <td class="text-center">
                        @can('masters.mr-codes.edit')
                        <form method="POST" action="{{ route('masters.mr-codes.toggle', [$type, $item]) }}">
                            @csrf @method('PATCH')
                            <button type="submit"
                                    class="btn btn-sm {{ $item->is_active ? 'btn-success' : 'btn-outline-secondary' }}"
                                    title="{{ $item->is_active ? 'Active – click to deactivate' : 'Inactive – click to activate' }}">
                                <i class="bi {{ $item->is_active ? 'bi-toggle-on' : 'bi-toggle-off' }}"></i>
                            </button>
                        </form>
                        @endcan
                    </td>
                    <td class="text-end pe-3">
                        <div class="d-flex flex-wrap justify-content-end gap-1">
                            @can('masters.mr-codes.edit')
                            <button type="button" class="btn btn-sm btn-outline-primary btn-edit"
                                    data-id="{{ $item->id }}"
                                    data-code="{{ $item->code }}"
                                    data-name="{{ $item->name }}"
                                    data-description="{{ $item->description }}"
                                    title="Edit">
                                <i class="bi bi-pencil"></i>
                            </button>
                            @endcan
                            @can('masters.mr-codes.delete')
                            @unless($item->is_iicl)
                            <button type="button" class="btn btn-sm btn-outline-danger btn-delete"
                                    data-id="{{ $item->id }}"
                                    data-label="{{ $item->code }} – {{ $item->name }}"
                                    title="Delete">
                                <i class="bi bi-trash"></i>
                            </button>
                            @endunless
                            @endcan
                        </div>
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="9" class="text-center text-muted py-5">
                        <i class="bi bi-code-square fs-3 d-block mb-2"></i>
                        @if($filtered)
                            No {{ strtolower($typeLabel) }} codes match these filters.
                        @else
                            No {{ strtolower($typeLabel) }} codes yet. Click <strong>Add Code</strong> to get started.
                        @endif
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <div class="card-footer bg-white py-2">
        <span class="text-muted small">
            @if($filtered){{ $items->count() }} shown of @endif{{ (int) $totals->total }} code(s) · {{ (int) $totals->active }} active · {{ (int) $totals->iicl }} IICL
            · <span class="font-monospace">*</span> = IICL words it differently for that equipment (hover)
        </span>
    </div>
</div>

{{-- ── Add Modal ── --}}
<div class="modal fade" id="addModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" action="{{ $storeUrl }}">
                @csrf
                <div class="modal-header border-0 pb-0">
                    <h6 class="modal-title">
                        <i class="bi bi-plus-circle me-1 text-primary"></i>Add {{ $typeLabel }} Code
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label class="form-label fw-semibold">Code <span class="text-danger">*</span></label>
                            <input type="text" name="code" class="form-control text-uppercase font-monospace"
                                   maxlength="10" required placeholder="e.g. DEN"
                                   oninput="this.value=this.value.toUpperCase()">
                            <div class="form-text">Up to 10 chars</div>
                        </div>
                        <div class="col-8">
                            <label class="form-label fw-semibold">Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" class="form-control"
                                   maxlength="100" required placeholder="e.g. Dent">
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold">Description</label>
                        <input type="text" name="description" class="form-control"
                               maxlength="255" placeholder="Optional description">
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    @can('masters.mr-codes.create')
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-plus-circle me-1"></i>Add
                    </button>
                    @endcan
                </div>
            </form>
        </div>
    </div>
</div>

{{-- ── Edit Modal ── --}}
<div class="modal fade" id="editModal" tabindex="-1">
    <div class="modal-dialog">
        <div class="modal-content">
            <form method="POST" id="editForm">
                @csrf @method('PATCH')
                <div class="modal-header border-0 pb-0">
                    <h6 class="modal-title">
                        <i class="bi bi-pencil me-1 text-primary"></i>Edit {{ $typeLabel }} Code
                    </h6>
                    <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label class="form-label fw-semibold">Code <span class="text-danger">*</span></label>
                            <input type="text" name="code" id="editCode" class="form-control text-uppercase font-monospace"
                                   maxlength="10" required oninput="this.value=this.value.toUpperCase()">
                        </div>
                        <div class="col-8">
                            <label class="form-label fw-semibold">Name <span class="text-danger">*</span></label>
                            <input type="text" name="name" id="editName" class="form-control" maxlength="100" required>
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label fw-semibold">Description</label>
                        <input type="text" name="description" id="editDescription" class="form-control" maxlength="255">
                    </div>
                </div>
                <div class="modal-footer border-0 pt-0">
                    <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    @can('masters.mr-codes.edit')
                    <button type="submit" class="btn btn-sm btn-primary">
                        <i class="bi bi-save me-1"></i>Save Changes
                    </button>
                    @endcan
                </div>
            </form>
        </div>
    </div>
</div>

{{-- ── Delete Modal ── --}}
<div class="modal fade" id="deleteModal" tabindex="-1">
    <div class="modal-dialog modal-sm">
        <div class="modal-content">
            <div class="modal-header border-0 pb-0">
                <h6 class="modal-title text-danger"><i class="bi bi-exclamation-triangle me-1"></i>Delete</h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
            </div>
            <div class="modal-body pt-1">
                <p class="small mb-0">Delete code <strong id="deleteLabel"></strong>?
                   Damage records using this code will lose the reference.</p>
            </div>
            <div class="modal-footer border-0 pt-0">
                <button type="button" class="btn btn-sm btn-secondary" data-bs-dismiss="modal">Cancel</button>
                @can('masters.mr-codes.delete')
                <form id="deleteForm" method="POST">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-danger">Delete</button>
                </form>
                @endcan
            </div>
        </div>
    </div>
</div>

@endsection

@push('scripts')
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.3/Sortable.min.js"></script>
<script>
const tbody = document.getElementById('sortableBody');
// Reordering a filtered list would renumber only the rows shown.
if (tbody && !@json($filtered)) {
    Sortable.create(tbody, {
        handle: '.drag-handle',
        animation: 150,
        onEnd() {
            const order = [...tbody.querySelectorAll('tr[data-id]')].map(r => r.dataset.id);
            fetch('{{ $reorderUrl }}', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify({ order }),
            }).then(() => {
                tbody.querySelectorAll('tr[data-id]').forEach((row, idx) => {
                    const cell = row.cells[1];
                    if (cell) cell.textContent = idx + 1;
                });
            });
        },
    });
}

document.querySelectorAll('.btn-edit').forEach(btn => {
    btn.addEventListener('click', () => {
        document.getElementById('editCode').value        = btn.dataset.code;
        document.getElementById('editName').value        = btn.dataset.name;
        document.getElementById('editDescription').value = btn.dataset.description ?? '';
        document.getElementById('editForm').action       = '{{ $baseUrl }}/' + btn.dataset.id;
        new bootstrap.Modal(document.getElementById('editModal')).show();
    });
});

document.querySelectorAll('.btn-delete').forEach(btn => {
    btn.addEventListener('click', () => {
        document.getElementById('deleteLabel').textContent = btn.dataset.label;
        document.getElementById('deleteForm').action       = '{{ $baseUrl }}/' + btn.dataset.id;
        new bootstrap.Modal(document.getElementById('deleteModal')).show();
    });
});
</script>
@endpush
