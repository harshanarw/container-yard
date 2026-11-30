{{-- The tariff's items (App\Models\MrTariffItem). Prices open per item; adding
     and editing an item share one form (_item_modal). --}}
@php
    $items   = $mrTariff->items->sortBy('sort_order');
    $auto    = $items->filter(fn ($i) => $i->is_active && $i->isMatched())->count();
    $held    = $items->where('is_active', false)->count();
    $default = $items->where('is_default_price', true)->count();
    $canEdit = auth()->user()->can('masters.mr-tariff.edit');
    $num     = fn ($v) => (string) (float) $v;
@endphp

<div class="card content-card mb-4">
    <div class="card-header py-2 d-flex flex-wrap align-items-center justify-content-between gap-2">
        <span><i class="bi bi-list-ul me-2 text-primary"></i>Tariff Items
            <span class="badge bg-secondary ms-1">{{ $items->count() }}</span>
        </span>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <select id="itemStatus" class="form-select form-select-sm" style="width:auto" aria-label="Show">
                <option value="">All items</option>
                <option value="auto">Automatic ({{ $auto }})</option>
                <option value="hand">Picked by hand ({{ $items->count() - $auto - $held }})</option>
                <option value="off">Off ({{ $held }})</option>
                <option value="default">Default prices ({{ $default }})</option>
            </select>
            <input type="text" id="itemSearch" class="form-control form-control-sm" style="width:200px" placeholder="Filter items...">
            @can('masters.mr-tariff.create')
            <button type="button" class="btn btn-sm btn-primary" id="addItemBtn"><i class="bi bi-plus-circle me-1"></i>Add Item</button>
            @endcan
        </div>
    </div>
    <div class="card-body small text-muted border-bottom py-2">
        <strong>Automatic</strong> items price survey damages with the same component and repair.
        Others are picked on an estimate with <em>Choose item</em>. Items that are <strong>off</strong> are not used.
        <strong>Default</strong> prices are used, but the yard has not confirmed them. Changing a price removes the mark. If it is already right, open the item and confirm it.
    </div>
    <div class="card-body p-0">
        @forelse($items as $item)
        @php
            $kind = ! $item->is_active ? 'off' : ($item->isMatched() ? 'auto' : 'hand');
            $form = $item->only(['id', 'tariff_code', 'operation_type', 'description', 'component_code_id', 'repair_code_id', 'damage_code_id',
                'box_types', 'box_size', 'location_faces', 'location_rows', 'unit_type', 'flat_price', 'planned_hours', 'is_default_price', 'notes', 'is_active']);
        @endphp
        <div class="item-row border-bottom px-3 py-2" data-kind="{{ $kind }}" data-default="{{ (int) $item->is_default_price }}"
             data-text="{{ strtolower($item->tariff_code . ' ' . $item->description . ' ' . $item->componentCode?->code . ' ' . $item->repairCode?->code) }}">
            <div class="d-flex align-items-start justify-content-between gap-2">
                <div class="small flex-grow-1">
                    @if($item->tariff_code)
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle font-monospace">{{ $item->tariff_code }}</span>
                    @endif
                    <strong>{{ $item->description }}</strong>
                    <span class="text-muted">{{ ucfirst($item->operation_type) }} · per {{ \App\Support\MeasureUnit::short($item->unit_type) }}</span>
                    @if($item->componentCode || $item->repairCode)
                        <span class="badge bg-light border text-dark font-monospace"
                              title="{{ $item->componentCode?->name ?? 'No component' }} / {{ $item->repairCode?->name ?? 'No repair' }}">{{ $item->componentCode?->code ?? '-' }} / {{ $item->repairCode?->code ?? '-' }}</span>
                    @endif
                    @if($item->narrowingLabel())
                        <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Only {{ $item->narrowingLabel() }}</span>
                    @endif
                    @if($kind === 'off')
                        <span class="badge bg-warning text-dark">Off</span>
                    @elseif($kind === 'hand')
                        <span class="badge bg-secondary">By hand</span>
                    @endif
                    @if($item->is_default_price)
                        <span class="badge bg-warning text-dark">Default price</span>
                    @endif
                    <div class="font-monospace mt-1">{{ $item->priceLabel() ?: 'No prices yet' }}</div>
                    @if($item->notes)
                        <div class="{{ $kind === 'off' ? 'text-danger' : 'text-muted' }}">{{ $item->notes }}</div>
                    @endif
                </div>
                <div class="d-flex gap-1">
                    <button class="btn btn-xs btn-outline-secondary" type="button" data-bs-toggle="collapse"
                            data-bs-target="#itemPrices{{ $item->id }}" title="Prices"><i class="bi bi-currency-dollar"></i></button>
                    @can('masters.mr-tariff.edit')
                    <button type="button" class="btn btn-xs btn-outline-primary btn-edit-item" data-item="{{ json_encode($form) }}" title="Edit item">
                        <i class="bi bi-pencil"></i>
                    </button>
                    @endcan
                    @can('masters.mr-tariff.delete')
                    <form method="POST" action="{{ route('masters.mr-tariff.items.destroy', [$mrTariff, $item]) }}">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-xs btn-outline-danger"
                                data-confirm="Delete item &quot;{{ $item->description }}&quot; and its prices?"
                                data-confirm-title="Delete Item" data-confirm-class="btn-danger" data-confirm-label="Delete" title="Delete">
                            <i class="bi bi-trash"></i>
                        </button>
                    </form>
                    @endcan
                </div>
            </div>

            <div class="collapse mt-2" id="itemPrices{{ $item->id }}">
                @if($item->flat_price !== null)
                    <div class="small text-muted mb-2">This item has a flat price, so the sizes below are not used.</div>
                @endif
                <table class="table table-sm align-middle small mb-0" style="max-width:760px">
                    <thead class="table-light">
                        <tr><th>Price for</th><th>{{ \App\Support\MeasureUnit::short($item->unit_type) }}</th><th>Labour hours</th><th>Material ({{ $mrTariff->currency }})</th><th style="width:90px"></th></tr>
                    </thead>
                    <tbody>
                    @foreach($item->slabs->sortBy(fn ($s) => [(int) $s->is_additional, (float) $s->qty_from]) as $slab)
                        <tr>
                            <td>{{ $slab->is_additional ? 'Each additional' : 'Size' }}
                                @if($canEdit)
                                <form method="POST" id="slab{{ $slab->id }}" action="{{ route('masters.mr-tariff.items.slabs.update', [$mrTariff, $item, $slab]) }}">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="is_additional" value="{{ (int) $slab->is_additional }}">
                                </form>
                                @endif
                            </td>
                            <td><input form="slab{{ $slab->id }}" type="number" name="qty_from" class="form-control form-control-sm" value="{{ $num($slab->qty_from) }}" step="0.001" min="0.001" required @disabled(! $canEdit)></td>
                            <td><input form="slab{{ $slab->id }}" type="number" name="labor_hours" class="form-control form-control-sm" value="{{ $num($slab->labor_hours) }}" step="0.001" min="0" required @disabled(! $canEdit)></td>
                            <td><input form="slab{{ $slab->id }}" type="number" name="material_cost" class="form-control form-control-sm" value="{{ $num($slab->material_cost) }}" step="0.01" min="0" required @disabled(! $canEdit)></td>
                            <td class="text-end">
                                <div class="d-flex gap-1 justify-content-end">
                                    @if($canEdit)
                                    <button form="slab{{ $slab->id }}" class="btn btn-xs btn-outline-primary" title="Save"><i class="bi bi-save"></i></button>
                                    @endif
                                    @can('masters.mr-tariff.delete')
                                    <form method="POST" action="{{ route('masters.mr-tariff.items.slabs.destroy', [$mrTariff, $item, $slab]) }}">
                                        @csrf @method('DELETE')
                                        <button class="btn btn-xs btn-outline-danger" data-confirm="Delete this price?" data-confirm-title="Delete Price"
                                                data-confirm-class="btn-danger" data-confirm-label="Delete" title="Delete"><i class="bi bi-trash"></i></button>
                                    </form>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @endforeach
                    @can('masters.mr-tariff.create')
                        <tr class="table-light">
                            <td>
                                <form method="POST" id="newSlab{{ $item->id }}" action="{{ route('masters.mr-tariff.items.slabs.store', [$mrTariff, $item]) }}">@csrf</form>
                                <select form="newSlab{{ $item->id }}" name="is_additional" class="form-select form-select-sm" aria-label="Price for">
                                    <option value="0">Size</option>
                                    <option value="1">Each additional</option>
                                </select>
                            </td>
                            <td><input form="newSlab{{ $item->id }}" type="number" name="qty_from" class="form-control form-control-sm" step="0.001" min="0.001" required></td>
                            <td><input form="newSlab{{ $item->id }}" type="number" name="labor_hours" class="form-control form-control-sm" step="0.001" min="0" required></td>
                            <td><input form="newSlab{{ $item->id }}" type="number" name="material_cost" class="form-control form-control-sm" step="0.01" min="0" required></td>
                            <td class="text-end"><button form="newSlab{{ $item->id }}" class="btn btn-xs btn-success" title="Add this price"><i class="bi bi-plus"></i></button></td>
                        </tr>
                    @endcan
                    </tbody>
                </table>
            </div>
        </div>
        @empty
        <div class="text-center text-muted py-5">No items yet.</div>
        @endforelse
        <div class="text-center text-muted py-4 d-none" id="noItems">No items match.</div>
    </div>
</div>

@if($canEdit || auth()->user()->can('masters.mr-tariff.create'))
    @include('masters.mr-tariff._item_modal')
@endif

@push('scripts')
<script>
(function () {
    const search = document.getElementById('itemSearch');
    const status = document.getElementById('itemStatus');
    function filterItems() {
        const q = search.value.trim().toLowerCase();
        let shown = 0;
        document.querySelectorAll('.item-row').forEach(row => {
            const show = (!q || row.dataset.text.includes(q)) && (!status.value || (status.value === 'default' ? row.dataset.default === '1' : row.dataset.kind === status.value));
            row.classList.toggle('d-none', !show);
            if (show) shown++;
        });
        document.getElementById('noItems').classList.toggle('d-none', shown > 0 || !document.querySelector('.item-row'));
    }
    search.addEventListener('input', filterItems);
    status.addEventListener('change', filterItems);

    const form = document.getElementById('itemForm');
    if (!form) return;
    const ITEMS_URL = @json(route('masters.mr-tariff.items.store', $mrTariff));
    const modal = document.getElementById('itemModal');

    function openItem(item) {
        form.reset();
        form.action = item ? ITEMS_URL + '/' + item.id : ITEMS_URL;
        form.querySelector('[name="_method"]').disabled = !item;
        document.getElementById('itemModalTitle').textContent = item ? 'Edit Tariff Item' : 'Add Tariff Item';
        document.getElementById('itemActiveWrap').classList.toggle('d-none', !item);
        document.getElementById('itemConfirmWrap').classList.toggle('d-none', !item?.is_default_price);
        form.querySelectorAll('[data-field]').forEach(el => {
            const value = item ? item[el.dataset.field] : (el.dataset.default ?? '');
            if (el.type === 'checkbox') el.checked = item ? !!item.is_active : true;
            else el.value = value ?? '';
            $(el).filter('.item-code').trigger('change');
        });
        bootstrap.Modal.getOrCreateInstance(modal).show();
    }
    $(form).find('select.item-code').select2({ theme: 'bootstrap-5', dropdownParent: $(modal), width: '100%', allowClear: true, placeholder: '- Any / none -' });

    document.getElementById('addItemBtn')?.addEventListener('click', () => openItem(null));
    document.querySelectorAll('.btn-edit-item').forEach(btn =>
        btn.addEventListener('click', () => openItem(JSON.parse(btn.dataset.item))));
})();
</script>
@endpush
