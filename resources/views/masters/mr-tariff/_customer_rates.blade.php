{{-- Labour rates agreed with a customer. They replace the general tariff's rate. --}}
<div class="card content-card mb-4">
    <div class="card-header py-2"><i class="bi bi-people me-2 text-primary"></i>Customer Labour Rates</div>
    <div class="card-body small">
        <div class="text-muted mb-2">For these customers, this rate per hour ({{ $mrTariff->currency }}) replaces the tariff's own rate. Item hours and material stay the same.</div>
        @foreach($customerRates as $rate)
        <div class="d-flex align-items-center gap-2 mb-1">
            <span class="fw-semibold">{{ $rate->customer?->name ?? 'Deleted customer' }}</span>
            <span class="font-monospace">{{ number_format((float) $rate->rate_per_hour, 2) }}</span>
            @can('masters.mr-tariff.edit')
            <form method="POST" action="{{ route('masters.mr-tariff.customer-rates.destroy', $rate) }}">
                @csrf @method('DELETE')
                <button class="btn btn-xs btn-outline-danger" data-confirm="Remove this customer's labour rate?" data-confirm-title="Remove Rate"
                        data-confirm-class="btn-danger" data-confirm-label="Remove" title="Remove"><i class="bi bi-trash"></i></button>
            </form>
            @endcan
        </div>
        @endforeach
        @can('masters.mr-tariff.edit')
        <form method="POST" action="{{ route('masters.mr-tariff.customer-rates.store') }}" class="row g-2 align-items-end mt-1">
            @csrf
            <div class="col-md-5">
                <label class="form-label small mb-1">Customer</label>
                <select name="rate_customer_id" class="form-select form-select-sm" required>
                    <option value="">- Select -</option>
                    @foreach($customers as $c)
                        <option value="{{ $c->id }}">{{ $c->code }} - {{ $c->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2">
                <label class="form-label small mb-1">Rate per hour</label>
                <input type="number" name="rate_per_hour" class="form-control form-control-sm" step="0.01" min="0.01" required>
            </div>
            <div class="col-auto"><button class="btn btn-sm btn-primary"><i class="bi bi-save me-1"></i>Save Rate</button></div>
        </form>
        @endcan
    </div>
</div>
