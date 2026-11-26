{{--
    Hire terms fields (Rule 6.5): currency, rate tiers, part-period rule, and a
    live price preview priced by the same code billing uses.

    Used for a lease-in's terms with its lessor and for each rental's terms with
    its own customer (Rule 6.6). Nothing is copied from one to the other.

    @param  \Illuminate\Support\Collection $currencies  active currencies (code, name)
    @param  ?\Illuminate\Database\Eloquent\Model $agreement  existing lease / rental, or null on create
    @param  string $party  who the terms are with, for the help text ("the lessor", "the customer")
--}}
@php
    $base     = \App\Services\CurrencyService::defaultCurrency();
    $current  = old('hire_currency', $agreement?->hire_currency ?: $base);
    $rule     = old('partial_tier_rule', $agreement?->partial_tier_rule ?: \App\Services\Billing\HireTierPricing::PARTIAL_DAILY_FALLBACK);
    $rows     = old('tiers', $agreement
        ? $agreement->rateTiers->map(fn ($t) => ['unit' => $t->unit, 'rate' => $t->rate, 'max_units' => $t->max_units])->all()
        : []);
    if (! $rows) {
        $rows = [['unit' => 'daily', 'rate' => '', 'max_units' => '']];
    }
@endphp

<div class="hire-terms" data-preview-url="{{ route('yard.hire-terms.preview') }}">
    <div class="row g-3">
        <div class="col-md-3">
            <label class="form-label fw-semibold small">Currency</label>
            <select name="hire_currency" class="form-select form-select-sm ht-currency">
                @foreach($currencies as $cur)
                    <option value="{{ $cur->code }}" @selected($current === $cur->code)>{{ $cur->code }}{{ $cur->name ? ' - ' . $cur->name : '' }}</option>
                @endforeach
            </select>
            @if($current !== $base)
            <div class="form-text">Shown in {{ $base }} on the job P&amp;L at the day's exchange rate.</div>
            @endif
        </div>
        <div class="col-md-5">
            <label class="form-label fw-semibold small">A part month is charged</label>
            <select name="partial_tier_rule" class="form-select form-select-sm ht-rule">
                @foreach(\App\Services\Billing\HireTierPricing::PARTIAL_RULES as $value => $label)
                    <option value="{{ $value }}" @selected($rule === $value)>{{ $label }}</option>
                @endforeach
            </select>
            <div class="form-text">Only matters when a monthly rate is not used up in full.</div>
        </div>
    </div>

    <label class="form-label fw-semibold small mt-3 mb-1">Rates, in order</label>
    <div class="form-text mt-0 mb-2">
        As agreed with {{ $party }}. For example: <em>Monthly 150.00 for 1 month</em>, then <em>Daily 6.00</em> with the count left blank
        (every day after). Only the last rate may be left open.
    </div>
    <table class="table table-sm align-middle mb-2">
        <thead class="table-light">
            <tr class="small">
                <th style="width:3rem;">#</th>
                <th style="width:9rem;">Unit</th>
                <th>Rate</th>
                <th>For how many <span class="text-muted fw-normal">(blank = all after)</span></th>
                <th style="width:3rem;"></th>
            </tr>
        </thead>
        <tbody class="ht-rows">
            @foreach($rows as $i => $r)
            <tr class="ht-row">
                <td class="small text-muted ht-n">{{ $i + 1 }}</td>
                <td>
                    <select name="tiers[{{ $i }}][unit]" class="form-select form-select-sm ht-unit">
                        <option value="monthly" @selected(($r['unit'] ?? '') === 'monthly')>Monthly</option>
                        <option value="daily" @selected(($r['unit'] ?? 'daily') === 'daily')>Daily</option>
                    </select>
                </td>
                <td><input type="number" step="0.01" min="0" name="tiers[{{ $i }}][rate]" value="{{ $r['rate'] ?? '' }}" class="form-control form-control-sm ht-rate" placeholder="0.00"></td>
                <td><input type="number" step="1" min="1" name="tiers[{{ $i }}][max_units]" value="{{ $r['max_units'] ?? '' }}" class="form-control form-control-sm ht-max" placeholder="all after"></td>
                <td><button type="button" class="btn btn-sm btn-outline-danger ht-remove" title="Remove"><i class="bi bi-x"></i></button></td>
            </tr>
            @endforeach
        </tbody>
    </table>
    <button type="button" class="btn btn-sm btn-outline-primary ht-add"><i class="bi bi-plus me-1"></i>Add a rate</button>

    @error('tiers')<div class="text-danger small mt-2">{{ $message }}</div>@enderror
    @foreach($errors->getMessages() as $field => $messages)
        @if(str_starts_with($field, 'tiers.') || in_array($field, ['hire_currency', 'partial_tier_rule'], true))
            <div class="text-danger small mt-1">{{ $messages[0] }}</div>
        @endif
    @endforeach

    <div class="mt-3 p-2 rounded small" style="background:#f8fafc;border:1px solid #e2e8f0;">
        <span class="text-muted">Price check:</span>
        <input type="number" min="1" max="3650" value="37" class="form-control form-control-sm d-inline-block mx-1 ht-days" style="width:5.5rem;">
        <span class="text-muted">days =</span>
        <span class="fw-semibold font-monospace ht-result">-</span>
        <div class="text-warning-emphasis ht-warn" style="font-size:.72rem;"></div>
    </div>
</div>

@once
@push('scripts')
<script>
(function () {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content;

    function renumber(box) {
        box.querySelectorAll('.ht-row').forEach((tr, i) => {
            tr.querySelector('.ht-n').textContent = i + 1;
            tr.querySelector('.ht-unit').name = 'tiers[' + i + '][unit]';
            tr.querySelector('.ht-rate').name = 'tiers[' + i + '][rate]';
            tr.querySelector('.ht-max').name  = 'tiers[' + i + '][max_units]';
        });
    }

    function collect(box) {
        const fd = new FormData();
        fd.append('hire_currency', box.querySelector('.ht-currency').value);
        fd.append('partial_tier_rule', box.querySelector('.ht-rule').value);
        fd.append('days', box.querySelector('.ht-days').value || 30);
        box.querySelectorAll('.ht-row').forEach((tr, i) => {
            fd.append('tiers[' + i + '][unit]', tr.querySelector('.ht-unit').value);
            fd.append('tiers[' + i + '][rate]', tr.querySelector('.ht-rate').value);
            fd.append('tiers[' + i + '][max_units]', tr.querySelector('.ht-max').value);
        });
        return fd;
    }

    let timer = null;
    function preview(box) {
        clearTimeout(timer);
        timer = setTimeout(() => {
            const out = box.querySelector('.ht-result'), warn = box.querySelector('.ht-warn');
            const anyRate = [...box.querySelectorAll('.ht-rate')].some(i => i.value !== '');
            if (!anyRate) { out.textContent = 'no rates yet'; warn.textContent = ''; return; }
            fetch(box.dataset.previewUrl, { method: 'POST', body: collect(box), headers: { 'X-CSRF-TOKEN': csrf, 'Accept': 'application/json' } })
                .then(r => r.json())
                .then(d => {
                    if (!d.ok) { out.textContent = '-'; warn.textContent = d.errors.join(' '); return; }
                    out.textContent = d.currency + ' ' + Number(d.total).toFixed(2) + '  (' + d.describe + ')';
                    warn.textContent = (d.warnings || []).join(' ');
                })
                .catch(() => { out.textContent = '-'; });
        }, 300);
    }

    document.querySelectorAll('.hire-terms').forEach(box => {
        const rows = box.querySelector('.ht-rows');
        box.querySelector('.ht-add').addEventListener('click', () => {
            const last = rows.querySelector('.ht-row:last-child');
            const tr = last.cloneNode(true);
            tr.querySelector('.ht-rate').value = '';
            tr.querySelector('.ht-max').value = '';
            tr.querySelector('.ht-unit').value = 'daily';
            rows.appendChild(tr);
            renumber(box);
            preview(box);
        });
        rows.addEventListener('click', e => {
            const btn = e.target.closest('.ht-remove');
            if (!btn) return;
            if (rows.querySelectorAll('.ht-row').length > 1) btn.closest('.ht-row').remove();
            else btn.closest('.ht-row').querySelectorAll('input').forEach(i => i.value = '');
            renumber(box);
            preview(box);
        });
        box.addEventListener('input', () => preview(box));
        box.addEventListener('change', () => preview(box));
        preview(box);
    });
})();
</script>
@endpush
@endonce
