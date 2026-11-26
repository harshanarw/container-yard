@extends('layouts.app')

@section('title', 'New Rent Out')

@section('breadcrumb')
    <li class="breadcrumb-item"><a href="{{ route('yard.index') }}">Yard</a></li>
    <li class="breadcrumb-item"><a href="{{ route('yard.hires.index') }}">Rent Out</a></li>
    <li class="breadcrumb-item active">New Rent Out</li>
@endsection

@section('content')

<div class="page-header">
    <h4 class="mb-0"><i class="bi bi-arrow-right-circle me-2 text-warning"></i>New Rent Out</h4>
    <p class="text-muted mb-0 small">
        Rent a yard-owned or leased-in container out to a customer. The rental opens a sub job under the lease
        (or the box's stay), with its own customer and its own hire terms.
    </p>
</div>

@if(session('error'))
    <div class="alert alert-danger alert-dismissible fade show">
        <i class="bi bi-exclamation-triangle me-1"></i>{{ session('error') }}
        <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
    </div>
@endif
@if($errors->any())
    <div class="alert alert-danger"><ul class="mb-0 ps-3">@foreach($errors->all() as $e)<li class="small">{{ $e }}</li>@endforeach</ul></div>
@endif

<div class="card content-card">
    <div class="card-header">
        <i class="bi bi-form me-2"></i>Rental Details
    </div>
    <div class="card-body">
        <form method="POST" action="{{ route('yard.hires.store') }}" class="row g-3">
            @csrf

            <div class="col-md-6">
                <label class="form-label fw-semibold">Container <span class="text-danger">*</span></label>
                <select name="container_id" id="rentContainer" class="form-select select2" required>
                    <option value="">- Select container -</option>
                    @foreach($inYardContainers as $c)
                        <option value="{{ $c->id }}" @selected(old('container_id', $container?->id) == $c->id)
                            data-no="{{ $c->container_no }}"
                            data-eqt="{{ $c->equipmentType?->eqt_code ?: trim($c->size . ' ' . $c->type_code) }}"
                            data-days="{{ $c->option_days }}"
                            data-source="{{ $c->option_source }}"
                            data-mr="{{ $c->mr_status && ! in_array($c->mr_status, ['on_hire', 'leased_in'], true) ? \App\Support\MrStatusCatalogue::label($c->mr_status, $c->mr_lane) : '' }}">{{ $c->container_no }} - {{ $c->size }}' {{ $c->type_code }} · {{ $c->option_source }}</option>
                    @endforeach
                </select>
                <div class="form-text">Only yard-owned boxes and boxes taken in on an On-Hire In, in the yard and not already rented out.</div>
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Hire Customer <span class="text-danger">*</span></label>
                <select name="hire_customer_id" class="form-select select2" required>
                    <option value="">- Select customer -</option>
                    @foreach($customers as $c)
                        <option value="{{ $c->id }}" @selected(old('hire_customer_id') == $c->id)>{{ $c->name }}</option>
                    @endforeach
                </select>
                <div class="form-text">The customer renting the box. They are billed for the rental.</div>
            </div>

            {{-- Where the box comes from and the job the rental will sit under: filled when a container is picked. --}}
            <div class="col-12 d-none" id="rentVisitPanel"></div>

            <div class="col-md-3">
                <label class="form-label fw-semibold">On-Hire Date <span class="text-danger">*</span></label>
                <input type="date" name="on_hire_date" id="rentOnHireDate" class="form-control"
                       value="{{ old('on_hire_date', today()->toDateString()) }}" required>
                <div class="form-text" id="rentDateHint">Today or earlier.</div>
            </div>
            <div class="col-md-3">
                <label class="form-label fw-semibold">Hire Reference / PO</label>
                <input type="text" name="hire_reference" class="form-control" value="{{ old('hire_reference') }}" maxlength="100" placeholder="Contract or PO number">
            </div>
            <div class="col-md-6">
                <label class="form-label fw-semibold">Notes</label>
                <textarea name="on_hire_notes" class="form-control" rows="2" maxlength="1000">{{ old('on_hire_notes') }}</textarea>
            </div>

            {{-- This customer's own terms (Rule 6.6), not the lessor's. Optional now. --}}
            <div class="col-12">
                <div class="card border-secondary-subtle">
                    <div class="card-header py-2 small fw-semibold"><i class="bi bi-cash-coin me-1 text-primary"></i>Hire Terms with the customer
                        <span class="text-muted fw-normal">(optional now; can be added later from the rental)</span></div>
                    <div class="card-body">
                        @include('yard.partials.hire-terms-fields', ['agreement' => null, 'party' => 'this customer'])
                    </div>
                </div>
            </div>

            <div class="col-12">
                <button type="submit" id="rentSubmit" class="btn btn-warning px-4">
                    <i class="bi bi-check-circle me-1"></i>Rent Out
                </button>
                <a href="{{ route('yard.hires.index') }}" class="btn btn-outline-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

@endsection

@push('scripts')
<script>
(function () {
    const lookupUrl = @json(route('yard.hires.lookup'));
    const panel     = document.getElementById('rentVisitPanel');
    const submit    = document.getElementById('rentSubmit');
    const dateHint  = document.getElementById('rentDateHint');
    const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

    function cell(label, value) {
        return value ? '<div class="col-sm-6 col-lg-3"><div class="text-muted" style="font-size:.72rem;">' + label + '</div><div class="small fw-semibold">' + value + '</div></div>' : '';
    }
    function jobLink(j) {
        return '<a href="' + esc(j.url) + '" target="_blank" class="font-monospace">' + esc(j.job_no) + '</a> <span class="badge ' + esc(j.badge) + '" style="font-size:.65rem;">' + esc(j.status) + '</span>';
    }

    function render(d) {
        const c = d.container, l = d.lease, j = d.parent_job, st = d.storage;
        let html = '<div class="card border-warning-subtle"><div class="card-body py-3"><div class="row g-2">';
        html += cell('Container', esc(c.container_no) + ' · ' + esc(c.size_type));
        html += cell('Cargo / condition', esc(c.cargo_status) + (c.condition ? ' · ' + esc(c.condition) : ''));
        html += cell('M&amp;R status', esc(c.mr_status));
        html += cell('Comes from', d.source === 'lease' ? 'On-Hire In (leased)' : (d.source === 'yard_owned' ? 'Yard-owned' : '<span class="text-danger">' + esc(c.owner || 'Not the yard\'s') + '</span>'));
        if (l) {
            html += cell('Lessor', esc(l.lessor));
            html += cell('Lease', '<a href="' + esc(l.url) + '" target="_blank" class="font-monospace">' + esc(l.job_no) + '</a> · from ' + esc(l.on_hire_date));
        }
        if (j) {
            html += cell(l ? 'Rental will sit under' : 'Main job', jobLink(j) + '<div class="text-muted fw-normal" style="font-size:.7rem;">' + esc(j.type) + '</div>');
        }
        if (st) {
            html += cell('Storage now', 'Since ' + esc(st.since) + (st.customer ? ' · ' + esc(st.customer) : ''));
            html += cell('Storage invoiced to', d.invoiced_through ? esc(d.invoiced_through) : '<span class="text-muted fw-normal">nothing yet</span>');
        }
        if (d.next_job_no) {
            html += cell('This rental will be', '<span class="font-monospace text-primary">' + esc(d.next_job_no) + '</span>');
        }
        html += '</div>';

        if (d.sub_jobs.length) {
            html += '<div class="small mt-2 pt-2 border-top"><span class="text-muted">Sub jobs already under ' + esc(j ? j.job_no : '') + ':</span><ul class="mb-0 ps-3">'
                + d.sub_jobs.map(s => '<li><a href="' + esc(s.url) + '" target="_blank" class="font-monospace">' + esc(s.job_no) + '</a> · ' + esc(s.type)
                    + (s.party ? ' · ' + esc(s.party) : '') + ' <span class="badge ' + esc(s.badge) + '" style="font-size:.62rem;">' + esc(s.status) + '</span></li>').join('')
                + '</ul></div>';
        }
        if (d.blockers.length) {
            html += '<div class="alert alert-danger small mt-3 mb-0" id="rentBlockers"><strong><i class="bi bi-x-octagon me-1"></i>This container cannot be rented out:</strong><ul class="mb-0 ps-3">'
                + d.blockers.map(b => '<li>' + esc(b) + '</li>').join('') + '</ul></div>';
        }
        if (d.warnings.length) {
            html += '<div class="alert alert-warning small mt-3 mb-0" id="rentWarnings"><i class="bi bi-exclamation-triangle me-1"></i>'
                + d.warnings.map(esc).join('<br>') + '</div>';
        }
        html += '</div></div>';

        panel.innerHTML = html;
        panel.classList.remove('d-none');
        submit.disabled = d.blockers.length > 0;

        // On-hire date: backdating allowed down to the earliest day, never the future.
        const $date = $('#rentOnHireDate');
        if ($date.data('datepicker')) {
            $date.datepicker('setStartDate', d.earliest_on_hire ? new Date(d.earliest_on_hire + 'T00:00:00') : false);
            $date.datepicker('setEndDate', new Date());
        }
        let why = '';
        if (d.source === 'lease') why = ' (the lease start, or the end of its last rental)';
        else if (d.invoiced_through) why = ' (storage is invoiced to ' + d.invoiced_through + ')';
        else why = ' (the gate-in)';
        dateHint.textContent = d.earliest_on_hire ? 'From ' + d.earliest_on_hire + why + ' up to today.' : 'Today or earlier.';
    }

    function lookup() {
        const id = $('#rentContainer').val();
        if (!id) {
            panel.classList.add('d-none');
            panel.innerHTML = '';
            submit.disabled = false;
            return;
        }
        panel.classList.remove('d-none');
        panel.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm me-1"></span>Looking up the container...</div>';
        fetch(lookupUrl + '?container_id=' + encodeURIComponent(id), { headers: { 'Accept': 'application/json' } })
            .then(r => r.ok ? r.json() : Promise.reject(r.status))
            .then(render)
            .catch(() => { panel.innerHTML = '<div class="alert alert-danger small mb-0">Could not look up this container. Try again.</div>'; });
    }

    // Container option: number + equipment + days + M&R + where it comes from (as On-Hire In).
    function containerResult(item) {
        if (!item.id || !item.element) return item.text;
        const d = item.element.dataset;
        const $el = $('<span class="d-flex align-items-center gap-2 py-1">');
        $('<strong class="font-monospace">').text(d.no || item.text).appendTo($el);
        if (d.eqt) {
            $('<span class="badge border font-monospace" style="background:#f0f9ff;color:#0369a1;border-color:#bae6fd!important;font-size:.68rem;">').text(d.eqt).appendTo($el);
        }
        if (d.days !== '') {
            const urgent = Number(d.days) >= 30;
            $('<span class="badge border" style="font-size:.68rem;' + (urgent ? 'background:#fff7ed;color:#c2410c;border-color:#fed7aa!important;' : 'background:#fefce8;color:#854d0e;border-color:#fde68a!important;') + '">').text(d.days + 'd').appendTo($el);
        }
        if (d.mr) {
            $('<span class="badge border" style="font-size:.68rem;background:#f5f3ff;color:#6d28d9;border-color:#ddd6fe!important;">').text(d.mr).appendTo($el);
        }
        if (d.source) {
            $('<span class="text-muted ms-auto" style="font-size:.72rem;">').text(d.source).appendTo($el);
        }
        return $el;
    }

    $(function () {
        const $cnt = $('#rentContainer');
        if ($cnt.data('select2')) { $cnt.select2('destroy'); }
        $cnt.select2({
            theme: 'bootstrap-5',
            width: '100%',
            placeholder: 'Type to search rentable containers…',
            allowClear: true,
            templateResult: containerResult,
            templateSelection: item => { const $e = containerResult(item); return typeof $e === 'string' || !$e ? $e : $e.removeClass('py-1 flex-wrap').addClass('flex-nowrap').css({ overflow: 'hidden', width: '100%', paddingRight: '2.75rem' }); },  // The picked box keeps its option's badges, on one line.
            // Match on the container number only, like the Gate Out search.
            matcher: function (params, data) {
                const term = $.trim(params.term || '').toUpperCase();
                if (!term) return data;
                const no = data.element && data.element.dataset.no;
                return no && no.toUpperCase().indexOf(term) > -1 ? data : null;
            },
        });

        $cnt.on('change', lookup);
        if ($cnt.val()) lookup();
    });
})();
</script>
@endpush
