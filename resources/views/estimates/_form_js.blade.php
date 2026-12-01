{{-- The estimate's lines (estimates/form). Include inside the page script,
     after surveys/_location_js and surveys/_codes_js.

     Prices come only from the server (estimates.price) until the estimator
     types hours, a rate or material: that marks the line (price_typed = 1),
     and all three are then theirs until "Use the tariff price". A typed amount
     follows the currency: its USD value is kept and converted, so editing the
     rate never adds up.

     Hours and material are for the whole line (its number and size), never
     multiplied by them. A typed line's total shows at once (showSum); the
     server's answer follows, and totals are dimmed until it comes. --}}
    const URLS = {
        price: @json(route('estimates.price')),
        items: @json(route('estimates.tariff-items')),
        washing: @json(route('estimates.washing-rows')),
        fx: @json(route('estimates.exchange-rate')),
        importLines: {!! \Illuminate\Support\Js::from($survey ? route('estimates.import-damages', $survey) : null) !!},
    };
    const ESTIMATE_ID = @json($estimate?->id);
    const CSRF = document.querySelector('meta[name="csrf-token"]').content;
    const UNITS = @json(array_intersect_key(\App\Support\MeasureUnit::SHORT, \App\Support\MeasureUnit::CHOICES));
    const CHARGES = @json($chargeCodes);
    const TAXES = @json($taxCodes);
    const CATEGORIES = @json($categories);
    const PARTIES = @json($responsibilities);
    const PAYERS = @json($payers);
    const CHOSEN = @json((object) $chosenPayers);
    const DEPOT = 'D';   // EstimateParties::DEPOT
    const ERRORS = @json($errors->keys());
    const PRICE_FIELDS = ['std_labor_hours', 'labor_rate', 'material_amount'];

    const form  = document.getElementById('estimateForm');
    const table = document.getElementById('lineTable');
    const foot  = table.tFoot;
    const $id   = id => document.getElementById(id);
    const esc   = v => String(v ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
    const money = v => (Number(v) || 0).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const num   = v => String(+(Number(v) || 0).toFixed(2));
    const cents = v => (Number(v) || 0).toFixed(2);
    const yes   = v => v === true || v === 1 || v === '1';
    const lines = () => [...table.querySelectorAll('tbody.est-line')];
    const field = (line, name) => line.querySelector(`[name$="[${name}]"]`);
    const hasValue = v => v !== null && v !== undefined && v !== '';

    const getJson = (url, params) => fetch(url + '?' + new URLSearchParams(params), { headers: { Accept: 'application/json' } })
        .then(r => r.ok ? r.json() : Promise.reject(r));
    const basis = () => ({
        container_id: form.elements.container_id.value,
        customer_id: form.elements.customer_id.value,
        estimate_date: $id('estimateDate').value,
        currency: $id('estimateCurrency').value,
        exchange_rate: $id('estimateExchangeRate').value,
        tax_applicable: $id('taxApplicable').value,
        survey_id: form.elements.survey_id.value,
        estimate_id: ESTIMATE_ID || '',
    });

    // USD to the estimate currency; null while a needed rate is missing.
    function factor() {
        if ($id('estimateCurrency').value === 'USD') return 1;
        const rate = parseFloat($id('estimateExchangeRate').value);
        return rate > 0 && Math.abs(rate - 1) > 1e-7 ? rate : null;
    }

    // ── One line ─────────────────────────────────────────────────────────────
    let nextIndex = 0;

    function options(list, selected, label, blank) {
        return `<option value="">${esc(blank)}</option>` + list.map(o =>
            `<option value="${o.id}"${String(o.id) === String(selected ?? '') ? ' selected' : ''}>${esc(label(o))}</option>`).join('');
    }

    // A short list that looks like the component's picker: the code in a chip,
    // then the name if there is one. The open list and the hover title show
    // it in full. The blank choice is in the list, so there is no clear x.
    function pick(name, list, selected, show, blank) {
        return `<select name="${name}" class="form-select form-select-sm line-pick"><option value="">${esc(blank)}</option>` + list.map(o => {
            const { code = '', label = '', title = '' } = show(o);
            return `<option value="${o.id}" data-code="${esc(code)}" data-label="${esc(label)}"${title ? ` title="${esc(title)}"` : ''}${
                String(o.id) === String(selected ?? '') ? ' selected' : ''}>${esc([code, label].filter(Boolean).join(' '))}</option>`;
        }).join('') + '</select>';
    }

    function pickText(item) {
        // The blank choice's wording changes (the category found), so it is read each time.
        if (!item.id) return $('<span class="text-muted">').text(item.element?.textContent || item.text || '');
        const { code, label } = item.element.dataset;
        const $el = $('<span class="s2-opt-row">');
        if (code) $('<span class="s2-code-chip">').text(code).appendTo($el);
        if (label) $('<span class="s2-code-label">').text(label).appendTo($el);
        return $el;
    }

    // Set from code, not by the estimator: shown, without the change event.
    function setPick(select, value) {
        select.value = value ?? '';
        $(select).trigger('change.select2');
    }

    function addLine(data = {}) {
        const i = nextIndex++;
        const n = name => `line_items[${i}][${name}]`;
        const hidden = name => `<input type="hidden" name="${n(name)}" value="${esc(data[name])}">`;
        const unit = data.measure_unit || 'nos';
        const line = document.createElement('tbody');
        line.className = 'est-line';
        line.innerHTML = `
            <tr class="line-main">
                <td class="ps-2 text-muted small line-no"></td>
                <td>${CedexLoc.cell(n('location_cedex'), '')}
                    ${['id', 'damage_id', 'material_code_id', 'mr_tariff_item_id', 'wash_scope', 'wash_type'].map(hidden).join('')}
                    <input type="hidden" name="${n('item_chosen')}" value="${yes(data.item_chosen) ? 1 : 0}">
                    <input type="hidden" name="${n('price_typed')}" value="${yes(data.price_typed) ? 1 : 0}">
                </td>
                <td>${McPick.sel(n('component_code_id'), 'component')}</td>
                <td>${McPick.sel(n('damage_code_id'), 'damage')}</td>
                <td>${McPick.sel(n('repair_code_id'), 'repair')}</td>
                <td><input type="number" name="${n('repeats')}" class="form-control form-control-sm" value="${esc(data.repeats || 1)}" min="1" max="999" step="1" aria-label="How many"></td>
                <td><div class="line-size">
                    <input type="number" name="${n('size')}" class="form-control form-control-sm" value="${hasValue(data.size) ? esc(num(data.size)) : ''}" min="0" step="0.01" placeholder="each" aria-label="Size of one">
                    <select name="${n('measure_unit')}" class="form-select form-select-sm" aria-label="Unit">
                        ${Object.entries(UNITS).map(([k, l]) => `<option value="${k}"${k === unit ? ' selected' : ''}>${l}</option>`).join('')}
                    </select></div></td>
                <td><input type="number" name="${n('std_labor_hours')}" class="form-control form-control-sm line-price" value="${esc(num(data.std_labor_hours))}" min="0" step="0.01" aria-label="Hours"></td>
                <td><input type="number" name="${n('labor_rate')}" class="form-control form-control-sm line-price" value="${cents(data.labor_rate)}" min="0" step="0.01" aria-label="Labour rate per hour"></td>
                <td><input type="number" name="${n('material_amount')}" class="form-control form-control-sm line-price" value="${cents(data.material_amount)}" min="0" step="0.01" aria-label="Material"></td>
                <td class="text-end fw-semibold line-total">-</td>
                <td class="pe-2"><button type="button" class="btn btn-sm btn-outline-danger remove-line" title="Remove this line"><i class="bi bi-trash"></i></button></td>
            </tr>
            <tr class="line-more"><td></td><td colspan="11">
                <div class="line-extra">
                    <div><label>Description</label><input type="text" name="${n('component')}" class="form-control form-control-sm" maxlength="255" value="${esc(data.component)}" placeholder="From the component"></div>
                    <div><label>Responsible party</label>${pick(n('responsibility_code_id'), PARTIES, data.responsibility_code_id, p => ({ code: p.code, label: p.name }), '- choose -')}</div>
                    <div><label>Charge code</label>${pick(n('charge_code_id'), CHARGES, data.charge_code_id, c => ({ code: c.code, label: c.description }), '- none -')}</div>
                    <div class="tax-col"><label>Tax code</label><div class="tax-pick">${pick(n('tax_code_id'), TAXES, data.tax_code_id, t => ({ code: t.code, title: `SSCL ${num(t.tax1_rate)}% + VAT ${num(t.tax2_rate)}%` }), '- none -')}</div>
                        <div class="tax-none small text-muted d-none"></div></div>
                    <div><label>Work category</label>${pick(n('repair_category_id'), CATEGORIES, data.repair_category_id, c => ({ label: c.name }), 'Automatic')}</div>
                </div>
                <div class="line-info mt-1 d-flex flex-wrap align-items-center gap-2">
                    <span class="line-source"></span>
                    <button type="button" class="btn btn-outline-success choose-item${data.wash_scope ? ' d-none' : ''}">Choose item</button>
                    <button type="button" class="btn btn-outline-secondary match-item d-none" title="Go back to the item that matches the codes">Match by codes</button>
                    <button type="button" class="btn btn-outline-secondary use-tariff d-none" title="Drop the typed hours, rate and material">Use the tariff price</button>
                    ${data._survey ? `<span class="text-muted">Surveyed ${esc(data._survey)}</span>` : ''}
                </div>
                <div class="line-sum line-info text-muted"></div>
                <div class="line-resized line-info text-danger-emphasis d-none"><i class="bi bi-exclamation-triangle me-1"></i>The number or size changed after this price was typed. Hours and material are for the whole line, so check them.</div>
                <div class="line-note line-info text-warning-emphasis"></div>
                ${data._answer ? `<div class="line-note line-info text-danger-emphasis"><i class="bi bi-chat-left-text me-1"></i>Customer, last version: ${esc(data._answer)}</div>` : ''}
                <div class="line-reason d-none mt-1">
                    <input type="text" name="${n('override_reason')}" class="form-control form-control-sm" maxlength="255" value="${esc(data.override_reason)}">
                </div>
                <div class="line-problems line-info text-muted"></div>
            </td></tr>`;
        table.insertBefore(line, foot);
        // Before the codes: filling those in looks like a change.
        line.dataset.pricedFor = measured(line);

        McPick.init(line);
        line.querySelectorAll('.line-pick').forEach(select => $(select).select2({
            theme: 'bootstrap-5', width: '100%', dropdownAutoWidth: true, dropdownParent: $('body'),
            minimumResultsForSearch: 10, templateResult: pickText, templateSelection: pickText,
        }));
        ['component', 'damage', 'repair'].forEach(t => {
            const code = data._codes?.[t];
            if (code) McPick.set(field(line, `${t}_code_id`), code.id, code.code, code.name);
        });
        const location = field(line, 'location_cedex');
        location.value = data.location || data.location_cedex || '';
        location.dispatchEvent(new Event('input', { bubbles: true }));

        // Charge and tax codes follow the repair until someone picks one.
        line.dataset.autoCharge = '1';
        showSize(line);
        showTyped(line);
        keepUsd(line);
        renumber();
        return line;
    }

    function renumber() {
        lines().forEach((line, i) => { line.querySelector('.line-no').textContent = i + 1; });
    }

    function isBlank(line) {
        return ['id', 'damage_id', 'wash_scope', 'mr_tariff_item_id', 'location_cedex', 'component_code_id', 'damage_code_id', 'repair_code_id', 'component']
            .every(name => !field(line, name).value.trim()) && field(line, 'price_typed').value !== '1';
    }

    function removeBlank() { lines().filter(isBlank).forEach(line => line.remove()); }

    function showSize(line) {
        const unit = field(line, 'measure_unit').value, size = field(line, 'size');
        size.disabled = unit === 'nos';
        size.classList.toggle('invisible', unit === 'nos');
        size.step = unit === 'inches' ? '0.5' : '0.01';
    }

    function showTyped(line) {
        line.querySelector('.use-tariff').classList.toggle('d-none', field(line, 'price_typed').value !== '1');
    }

    // ── What a line adds up to ───────────────────────────────────────────────
    // To 2 decimals as the server does: 1.005 is 1.01, though a computer holds it as 1.00499...
    const r2 = v => Math.round(Number(((Number(v) || 0) * 100).toPrecision(12))) / 100;

    // What the price is for, so a typed one can say when that has changed.
    function measured(line) {
        const unit = field(line, 'measure_unit').value;
        return [Number(field(line, 'repeats').value) || 1, unit === 'nos' ? '' : Number(field(line, 'size').value) || 0, unit].join('|');
    }

    function showSum(line, flat = false) {
        const [hours, rate, material] = PRICE_FIELDS.map(name => r2(field(line, name).value));
        const typed = field(line, 'price_typed').value === '1';
        const labour = r2(hours * rate), total = r2(labour + material);
        const [repeats, size, unit] = measured(line).split('|');
        const what = unit === 'nos' ? `${repeats} ${UNITS[unit]}` : (repeats === '1' ? '' : `${repeats} × `) + `${num(size)} ${UNITS[unit] || unit}`;

        if (typed) line.querySelector('.line-total').textContent = money(total);
        line.querySelector('.line-sum').textContent = total <= 0 || flat ? ''
            : `For the whole line (${what}): ` + (labour > 0 ? `labour ${num(hours)} h × ${money(rate)} = ${money(labour)}, plus ` : '') + `material ${money(material)}`;
        line.querySelector('.line-resized').classList.toggle('d-none', !typed || total <= 0 || line.dataset.pricedFor === measured(line));
    }

    // ── Typed amounts and the currency ───────────────────────────────────────
    function keepUsd(line) {
        const f = factor();
        if (!f) return;
        line._usd = Object.fromEntries(['labor_rate', 'material_amount'].map(name => [name, (parseFloat(field(line, name).value) || 0) / f]));
    }

    function convertTyped() {
        const f = factor();
        if (!f) return;
        lines().filter(line => field(line, 'price_typed').value === '1' && line._usd).forEach(line => {
            Object.entries(line._usd).forEach(([name, usd]) => { field(line, name).value = (usd * f).toFixed(2); });
            showSum(line);
        });
    }

    // ── Pricing (the server does it) ─────────────────────────────────────────
    let timer = null, asked = 0, running = null, labourRate = 0;

    function reprice(wait = 300) {
        clearTimeout(timer);
        // Anything still on its way is out of date: dropped, so that it does
        // not hold up the next one. The totals are dimmed until that arrives.
        asked++;
        running?.abort();
        table.classList.add('pricing');
        timer = setTimeout(price, wait);
    }

    function state(text, isError = false) {
        $id('priceState').textContent = text;
        $id('priceState').classList.toggle('text-danger', isError);
        $id('priceState').classList.toggle('text-muted', !isError);
    }

    function rowData(line) {
        const row = {};
        line.querySelectorAll('[name]').forEach(el => { if (!el.disabled) row[el.name.match(/\[(\w+)\]$/)[1]] = el.value; });
        return row;
    }

    async function price() {
        if (!factor()) { state(`Enter the USD to ${$id('estimateCurrency').value} rate to see the prices.`, true); return; }
        if (!$id('estimateDate').value) { state('Enter the estimate date to see the prices.', true); return; }

        const request = asked, shown = lines();
        running = new AbortController();
        state('Pricing…');
        try {
            const response = await fetch(URLS.price, {
                method: 'POST', signal: running.signal,
                headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': CSRF },
                body: JSON.stringify({ ...basis(), line_items: shown.map(rowData), parties: chosenPayers() }),
            });
            if (request !== asked) return;
            if (!response.ok) throw new Error((await response.json().catch(() => ({}))).message || 'The server could not price the lines.');
            const result = await response.json();
            if (request !== asked) return;

            labourRate = Number(result.labour_rate) || 0;
            shown.forEach((line, i) => showPrice(line, result.lines[i]));
            table.classList.remove('pricing');
            showTotals(result.totals);
            showParties(result.parties);
            state(!result.tariff ? 'No active M&R tariff for this customer, box size and date.'
                : result.tariff + (result.default_labour_rate ? ' · the labour rate is a default, not yet agreed' : ''));
            // Defaults just filled in (charge, tax) change the totals.
            if (shown.some(line => line._filled)) { shown.forEach(line => { line._filled = false; }); reprice(0); }
        } catch (error) {
            if (request === asked) state(`Not priced: ${error.message}`, true);
        }
    }

    function showPrice(line, p) {
        // Typed back to what the tariff says: it follows the tariff again, but
        // not while one of the three is still being typed.
        if (field(line, 'price_typed').value === '1' && !['typed', 'none'].includes(p.price_source)
            && !PRICE_FIELDS.some(name => field(line, name) === document.activeElement)) {
            field(line, 'price_typed').value = 0;
            showTyped(line);
        }
        if (field(line, 'price_typed').value !== '1') {
            field(line, 'std_labor_hours').value = num(p.std_labor_hours);
            field(line, 'labor_rate').value = cents(p.labor_rate);
            field(line, 'material_amount').value = cents(p.material_amount);
            keepUsd(line);
        }
        field(line, 'mr_tariff_item_id').value = p.mr_tariff_item_id ?? '';
        field(line, 'item_chosen').value = yes(p.item_chosen) ? 1 : 0;
        line.querySelector('.match-item').classList.toggle('d-none', !yes(p.item_chosen));
        // A repair the tariff cannot price: typed hours start at its labour rate.
        line._fillRate = !hasValue(p.tariff_material) && !p.wash_scope;
        if (field(line, 'price_typed').value !== '1') line.dataset.pricedFor = measured(line);
        showSum(line, yes(p.price_is_flat));
        line.querySelector('.line-total').textContent = p.price_source === 'none' ? '-' : money(p.line_amount);

        const tariff = hasValue(p.tariff_material)
            ? (Number(p.tariff_hours) > 0 && Number(p.tariff_labor_rate) > 0 ? `${num(p.tariff_hours)} h × ${money(p.tariff_labor_rate)} + ` : '') + money(p.tariff_material) : null;
        const badge = (text, colour) => `<span class="badge bg-${colour}-subtle text-${colour}-emphasis border">${text}</span>`;
        const parts = [];
        if (p.price_source === 'none') parts.push(badge('No price', 'danger'));
        if (p.price_source === 'typed') parts.push(badge('Typed price', 'primary') + (tariff ? ` <span class="text-muted">Tariff: ${tariff}</span>` : ''));
        if (p.price_source === 'washing') parts.push('Washing tariff');
        if (p.item) parts.push(`<span>${esc(p.item)}</span>`);
        if (yes(p.item_chosen)) parts.push(badge('Chosen by hand', 'secondary'));
        if (yes(p.is_default_price)) parts.push(badge('Default price, not yet agreed', 'warning'));
        if (yes(p.price_is_flat) && p.price_source === 'tariff') {
            parts.push('<span class="text-muted">Flat price' + (Number(p.std_labor_hours) > 0 ? '; the hours are planned, not charged' : '') + '</span>');
        }
        line.querySelector('.line-source').innerHTML = parts.join(' ');

        // Compared once: later differences are the estimator's own.
        const saved = line.dataset.saved;
        delete line.dataset.saved;
        const moved = hasValue(saved) && Math.abs(Number(saved) - Number(p.line_amount)) > 0.004
            ? `This line was saved at ${money(saved)}. Its price is now ${money(p.line_amount)}.` : '';
        if (moved) line.dataset.moved = moved;
        // A typed price answers "no price", so its reason is not repeated.
        line.querySelector('.line-note').textContent =
            [line.dataset.moved, p.price_source === 'typed' && !hasValue(p.tariff_material) ? '' : p.price_note].filter(Boolean).join(' ');

        const reason = field(line, 'override_reason');
        const ask = !!p.needs_reason;
        line.querySelector('.line-reason').classList.toggle('d-none', !ask && !(p.price_source === 'typed' && reason.value));
        reason.required = ask;
        reason.placeholder = ask ? `Reason (needed: ${p.needs_reason})` : 'Reason (optional)';
        reason.setAttribute('aria-label', reason.placeholder);

        line.querySelector('.line-problems').textContent = p.problems.length ? `Before sending: ${p.problems.join('; ')}.` : '';
        const category = field(line, 'repair_category_id');
        category.options[0].textContent = p.auto_category ? `Automatic: ${p.auto_category}` : 'Automatic: none found';
        setPick(category, category.value);
        // The code is kept but not used: the yard's own cost, or a tax-exempt customer.
        line.querySelector('.tax-pick').classList.toggle('d-none', !!p.no_tax);
        line.querySelector('.tax-none').classList.toggle('d-none', !p.no_tax);
        line.querySelector('.tax-none').textContent = p.no_tax || '';
        field(line, 'component').placeholder = p.component || 'From the component';

        if (line.dataset.autoCharge === '1' && p.default_charge_code_id) {
            const charge = field(line, 'charge_code_id'), tax = field(line, 'tax_code_id');
            const before = charge.value + '|' + tax.value;
            setPick(charge, p.default_charge_code_id);
            setPick(tax, p.default_tax_code_id);
            line._filled = before !== charge.value + '|' + tax.value;
        }
    }

    function showTotals(t) {
        const currency = $id('estimateCurrency').value;
        $id('subtotal').textContent = money(t.subtotal);
        $id('totalSscl').textContent = money(t.sscl_amount);
        $id('totalVat').textContent = money(t.vat_amount);
        $id('grandTotal').textContent = `${currency} ${money(t.grand_total)}`;
    }

    // ── Who pays ─────────────────────────────────────────────────────────────
    // One row for each party on the lines. A customer the estimator picks is
    // sent as chosen; until then the server proposes one (EstimateParties).
    // A row is kept while its party has no lines, so its customer comes back.
    const partyRows = $id('partyRows');

    function chosenPayers() {
        const chosen = { ...CHOSEN };
        partyRows.querySelectorAll('select[data-party]').forEach(sel => {
            if (sel.dataset.touched === '1') chosen[sel.dataset.party] = sel.value;
        });
        return chosen;
    }

    function partyRow(party) {
        let row = partyRows.querySelector(`tr[data-id="${party.id}"]`);
        if (row) return row;
        row = document.createElement('tr');
        row.dataset.id = party.id;
        row.innerHTML = `
            <td class="ps-3"><span class="badge bg-light text-dark border font-monospace">${esc(party.code)}</span> ${esc(party.name)}
                <span class="text-muted party-lines"></span></td>
            <td>${party.code === DEPOT ? "The yard's own cost: no customer sees it or is billed"
                : `<select name="parties[${party.id}]" data-party="${party.id}" class="form-select form-select-sm" aria-label="Customer to bill for ${esc(party.name)}">${options(PAYERS, '', p => p.name, '- choose the customer -')}</select>`}
                <div class="party-why text-muted"></div><div class="party-warning text-warning-emphasis"></div></td>
            <td class="text-end party-labour"></td><td class="text-end party-material"></td>
            <td class="text-end party-tax"></td><td class="text-end pe-3 fw-semibold party-total"></td>`;
        partyRows.appendChild(row);
        const select = row.querySelector('select');
        if (select) {
            $(select).select2({ theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: '- choose the customer -' });
            $(select).on('change', () => {
                if (select.dataset.filling === '1') return;
                select.dataset.touched = '1';
                reprice(0);
            });
        }
        return row;
    }

    function showParties(parties) {
        partyRows.querySelectorAll('tr').forEach(row => { row.classList.add('d-none'); row.querySelectorAll('select').forEach(s => { s.disabled = true; }); });
        parties.forEach(party => {
            const row = partyRow(party), select = row.querySelector('select');
            row.classList.remove('d-none');
            partyRows.appendChild(row);
            if (select) {
                select.disabled = false;
                const value = String(party.customer_id ?? '');
                if (select.value !== value) {
                    // A customer missing from the list (e.g. no longer active) still shows.
                    if (value && !select.querySelector(`option[value="${value}"]`)) select.add(new Option(party.customer, value));
                    select.dataset.filling = '1';
                    $(select).val(value).trigger('change');
                    select.dataset.filling = '0';
                }
            }
            row.querySelector('.party-lines').textContent = `(${party.lines} ${party.lines === 1 ? 'line' : 'lines'})`;
            row.querySelector('.party-why').textContent = party.why ? `Suggested: ${party.why}` : '';
            row.querySelector('.party-warning').textContent = party.warning || '';
            ['labour', 'material', 'tax', 'total'].forEach(key => { row.querySelector(`.party-${key}`).textContent = money(party[key]); });
        });
        $id('fillParty').classList.toggle('invisible', !lines().some(line => !isBlank(line) && !field(line, 'responsibility_code_id').value));
    }

    $id('fillPartyBtn').addEventListener('click', () => {
        lines().filter(line => !isBlank(line) && !field(line, 'responsibility_code_id').value)
            .forEach(line => setPick(field(line, 'responsibility_code_id'), $id('fillPartySelect').value));
        reprice(0);
    });

    // ── What the estimator changes ───────────────────────────────────────────
    // jQuery, because select2 reports its changes only through it.
    $(table).on('input change', '.est-line [name]', function (e) {
        const line = this.closest('.est-line');
        const name = this.name.match(/\[(\w+)\]$/)[1];
        delete line.dataset.moved;

        if (name === 'measure_unit') showSize(line);
        if (['charge_code_id', 'tax_code_id'].includes(name)) line.dataset.autoCharge = '0';
        if (name === 'charge_code_id') {
            setPick(field(line, 'tax_code_id'), CHARGES.find(c => String(c.id) === this.value)?.tax_code_id);
        }
        if (['component_code_id', 'repair_code_id'].includes(name)) {
            // Other work: its category and charge code are looked up again.
            setPick(field(line, 'repair_category_id'), '');
            line.dataset.autoCharge = '1';
        }
        if (PRICE_FIELDS.includes(name) && e.type === 'input' && field(line, 'price_typed').value !== '1') {
            field(line, 'price_typed').value = 1;
            showTyped(line);
        }
        if (PRICE_FIELDS.includes(name) && e.type === 'input') {
            const rate = field(line, 'labor_rate');
            // Once, and never over a rate the estimator typed, 0 included.
            if (name === 'labor_rate') line._rateTyped = true;
            if (name === 'std_labor_hours' && Number(this.value) > 0 && line._fillRate && !line._rateTyped && labourRate > 0 && !Number(rate.value)) {
                rate.value = cents(labourRate);
                keepUsd(line);
            }
            line.dataset.pricedFor = measured(line);
        }
        if (['labor_rate', 'material_amount'].includes(name)) keepUsd(line);
        if (field(line, 'price_typed').value === '1') showSum(line);
        reprice();
    });

    table.addEventListener('click', e => {
        const line = e.target.closest('.est-line');
        if (!line) return;
        if (e.target.closest('.remove-line')) {
            line.remove();
            renumber();
            reprice(0);
        } else if (e.target.closest('.choose-item')) {
            chooseItem(line);
        } else if (e.target.closest('.match-item')) {
            field(line, 'item_chosen').value = 0;
            field(line, 'mr_tariff_item_id').value = '';
            reprice(0);
        } else if (e.target.closest('.use-tariff')) {
            field(line, 'price_typed').value = 0;
            line._rateTyped = false;
            showTyped(line);
            reprice(0);
        }
    });

    $id('addLine').addEventListener('click', () => {
        const line = addLine();
        field(line, 'location_cedex').focus();
        reprice(0);
    });

    $id('quickLine').addEventListener('keydown', e => {
        if (e.key !== 'Enter') return;
        e.preventDefault();
        const text = e.target.value.trim(), msg = $id('quickMsg');
        if (!text) return;
        McPick.quick(text, data => { removeBlank(); McPick.fill(addLine(), data); reprice(0); })
            .then(d => {
                msg.textContent = d.errors.length ? d.errors.join(' ') : `Added: ${text}`;
                msg.classList.toggle('text-danger', d.errors.length > 0);
                if (!d.errors.length) e.target.value = '';
            })
            .catch(() => { msg.textContent = 'Quick add did not work. Please try again.'; msg.classList.add('text-danger'); });
    });

    // ── Currency, rate, date, tax ────────────────────────────────────────────
    function showRate() {
        const currency = $id('estimateCurrency').value;
        $id('estimateExchangeRate').readOnly = currency === 'USD';
        if (currency === 'USD') $id('estimateExchangeRate').value = 1;
        $id('rateNote').textContent = currency === 'USD' ? 'Tariffs are in USD' : `USD to ${currency}`;
    }

    let rateAsked = 0;
    async function loadRate() {
        const currency = $id('estimateCurrency').value, date = $id('estimateDate').value, request = ++rateAsked;
        showRate();
        if (currency !== 'USD') {
            // Never the last currency's rate while the new one is looked up.
            $id('estimateExchangeRate').value = '';
            reprice(0);
            const found = await getJson(URLS.fx, { currency: 'USD', target: currency, date }).catch(() => ({}));
            if (request !== rateAsked) return;
            if (found.rate && !$id('estimateExchangeRate').value) $id('estimateExchangeRate').value = Number(found.rate);
            $id('rateNote').textContent = found.rate ? `Rate for ${date}` : `No rate for ${date}: enter it`;
        }
        convertTyped();
        reprice(0);
    }

    $id('estimateCurrency').addEventListener('change', loadRate);
    $('#estimateDate').on('change changeDate', function () {
        if (this.value === this.dataset.seen) return;
        this.dataset.seen = this.value;
        // The date also chooses the tariffs.
        if ($id('estimateCurrency').value === 'USD') reprice(0); else loadRate();
    });
    $id('estimateExchangeRate').addEventListener('input', () => { rateAsked++; convertTyped(); reprice(); });

    function showTax() {
        const on = $id('taxApplicable').value === '1';
        table.querySelectorAll('.tax-row').forEach(el => el.classList.toggle('d-none', !on));
        // Each line's tax code too, lines added later included.
        table.classList.toggle('no-tax', !on);
    }
    $id('taxApplicable').addEventListener('change', () => { showTax(); reprice(0); });

    // ── Import from the survey ───────────────────────────────────────────────
    function addRows(rows) {
        const has = (name, value) => value && lines().some(line => String(field(line, name).value) === String(value));
        const fresh = rows.filter(row => !has('damage_id', row.damage_id) && !has('wash_scope', row.wash_scope));
        if (fresh.length) removeBlank();
        fresh.forEach(load);
        renumber();
        reprice(0);
        return fresh.length;
    }

    $id('importDamagesBtn')?.addEventListener('click', async function () {
        const msg = $id('importMsg');
        this.disabled = true;
        msg.classList.remove('alert-danger', 'alert-success');
        try {
            const found = await getJson(URLS.importLines, basis());
            const added = addRows(found.lines), same = found.lines.length - added;
            msg.textContent = [
                added ? `${added} line(s) added.` : 'Nothing new to add.',
                same ? `${same} already on the estimate, left as they are.` : '',
                found.already_approved ? `${found.already_approved} already approved on another estimate, left out.` : '',
            ].filter(Boolean).join(' ');
            msg.classList.add('alert-success');
        } catch (_) {
            msg.textContent = 'The survey could not be imported. Please try again.';
            msg.classList.add('alert-danger');
        }
        msg.classList.remove('d-none');
        this.disabled = false;
    });

    // ── Add washing ──────────────────────────────────────────────────────────
    $id('washAddBtn').addEventListener('click', async () => {
        const scopes = [...document.querySelectorAll('.wash-scope:checked')].map(el => el.value);
        $id('washMsg').textContent = scopes.length ? '' : 'Choose internal, external or both.';
        if (!scopes.length) return;
        const params = new URLSearchParams({ ...basis(), date: $id('estimateDate').value, wash_type: $id('washType').value });
        scopes.forEach(scope => params.append('scopes[]', scope));
        try {
            const { lines: rows } = await getJson(URLS.washing, params);
            if (!addRows(rows)) { $id('washMsg').textContent = 'That wash is already on the estimate.'; return; }
            bootstrap.Modal.getInstance($id('washingModal')).hide();
        } catch (_) {
            $id('washMsg').textContent = 'The washing lines could not be added. Please try again.';
        }
    });

    // ── Choose a tariff item ─────────────────────────────────────────────────
    let itemLine = null, itemTimer = null, itemAsked = 0, items = [];

    function chooseItem(line) {
        itemLine = line;
        $id('itemSearchQ').value = '';
        bootstrap.Modal.getOrCreateInstance($id('itemModal')).show();
        loadItems();
    }

    async function loadItems() {
        const request = ++itemAsked;
        const row = rowData(itemLine);
        try {
            const found = await getJson(URLS.items, {
                container_id: basis().container_id, customer_id: basis().customer_id, date: $id('estimateDate').value,
                component_code_id: row.component_code_id || '', repair_code_id: row.repair_code_id || '', q: $id('itemSearchQ').value,
            });
            if (request !== itemAsked) return;
            items = found.items;
            $id('itemModalTariff').textContent = found.tariff || '';
            $id('itemResults').innerHTML = items.map((item, i) => `
                <tr${item.suggested ? ' class="table-success"' : ''}>
                    <td class="font-monospace small">${esc(item.tariff_code || '-')}</td>
                    <td class="small">${esc(item.description)}
                        ${item.component || item.repair ? `<div class="text-muted font-monospace" style="font-size:.7rem;">${esc([item.component?.code, item.repair?.code].filter(Boolean).join(' / '))}</div>` : ''}</td>
                    <td class="small text-muted">${esc(item.for)}</td>
                    <td class="small text-muted">${esc(item.unit)}</td>
                    <td class="small">${esc(item.prices)}${item.default ? ' <span class="badge bg-warning-subtle text-warning-emphasis border">Default</span>' : ''}</td>
                    <td><button type="button" class="btn btn-sm btn-success py-0 use-item" data-i="${i}">Use</button></td>
                </tr>`).join('');
            $id('itemCount').textContent = !found.tariff ? 'No active M&R tariff for this customer, box size and date.'
                : (found.total > items.length ? `Showing ${items.length} of ${found.total}. Type more to narrow the list.` : `${found.total} item(s).`);
        } catch (_) {
            if (request === itemAsked) $id('itemCount').textContent = 'The items could not be loaded. Please try again.';
        }
    }

    $id('itemSearchQ').addEventListener('input', () => { clearTimeout(itemTimer); itemTimer = setTimeout(loadItems, 250); });
    $id('itemModal').addEventListener('shown.bs.modal', () => $id('itemSearchQ').focus());
    $id('itemResults').addEventListener('click', e => {
        const item = items[e.target.closest('.use-item')?.dataset.i];
        if (!item || !itemLine?.isConnected) return;
        const line = itemLine;
        ['component', 'repair'].forEach(t => {
            const code = field(line, `${t}_code_id`);
            if (item[t] && !code.value) McPick.set(code, item[t].id, item[t].code, item[t].name);
        });
        if (!field(line, 'component').value && !field(line, 'component_code_id').value) field(line, 'component').value = item.description;
        // Nothing measured yet: measure as the item is priced.
        if (!field(line, 'damage_id').value && !field(line, 'size').value) {
            field(line, 'measure_unit').value = item.unit_type;
            showSize(line);
        }
        field(line, 'mr_tariff_item_id').value = item.id;
        field(line, 'item_chosen').value = 1;
        field(line, 'price_typed').value = 0;
        showTyped(line);
        bootstrap.Modal.getInstance($id('itemModal')).hide();
        reprice(0);
    });

    // ── Save ─────────────────────────────────────────────────────────────────
    // In the background. After a reload, the session holds the messages and
    // entries for one request only, and this page's other requests
    // (notifications, codes, prices) could use them up first. This way a
    // refused save changes nothing on the screen.
    function showErrors(errors) {
        form.querySelectorAll('.is-invalid').forEach(el => el.classList.remove('is-invalid'));
        const shown = lines();
        Object.keys(errors).forEach(key => {
            const [, i, name] = key.match(/^line_items\.(\d+)\.(\w+)$/) || [];
            const payer = key.match(/^parties\.(\d+)$/)?.[1];
            const el = name ? shown[i] && field(shown[i], name) : form.elements[payer ? `parties[${payer}]` : key];
            el?.classList?.add('is-invalid');
        });
        const box = $id('saveErrors');
        box.querySelector('ul').innerHTML = [...new Set(Object.values(errors).flat())].map(text => `<li>${esc(text)}</li>`).join('');
        box.classList.remove('d-none');
        box.focus();
        box.scrollIntoView({ block: 'center' });
    }

    form.addEventListener('submit', async e => {
        e.preventDefault();
        const button = $id('saveBtn');
        if (button.disabled) return;
        removeBlank();   // errors are numbered without blank lines
        renumber();
        button.disabled = true;
        let leaving = false;
        try {
            const response = await fetch(form.action, {
                method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': CSRF }, body: new FormData(form),
            });
            const result = await response.json().catch(() => ({}));
            if (response.ok && result.redirect) {
                leaving = true;
                window.location.assign(result.redirect);
            } else if (response.status === 422 && result.errors) {
                showErrors(result.errors);
            } else if ([401, 419].includes(response.status)) {
                showErrors({ form: ['You have been signed out. Nothing on this page is lost yet: copy what you need, then reload the page and sign in.'] });
            } else {
                showErrors({ form: [response.status === 403 ? 'You do not have permission to save this estimate.' : 'The server could not save the estimate. Please try again.'] });
            }
        } catch (_) {
            showErrors({ form: ['The server could not be reached. Check whether the estimate was saved before you try again.'] });
        } finally {
            if (!leaving) button.disabled = false;
        }
        if (!leaving && !lines().length) { addLine(); reprice(0); }
    });
    // Back to this page from the browser's history: it can be used again.
    window.addEventListener('pageshow', () => { $id('saveBtn').disabled = false; });

    // ── Start ────────────────────────────────────────────────────────────────
    // Filling in the codes looks like the estimator changing them, so what
    // that resets is put back.
    function load(data) {
        const line = addLine(data);
        line.dataset.autoCharge = hasValue(data.charge_code_id) || hasValue(data.id) ? '0' : '1';
        if (hasValue(data.repair_category_id)) setPick(field(line, 'repair_category_id'), data.repair_category_id);
        if (hasValue(data.saved_amount)) line.dataset.saved = data.saved_amount;
        return line;
    }

    $(function () {
        $id('estimateDate').dataset.seen = $id('estimateDate').value;
        showRate();
        showTax();
        const rows = @json(array_values($rows));
        rows.forEach(load);
        ERRORS.forEach(key => {
            const [, i, name] = key.match(/^line_items\.(\d+)\.(\w+)$/) || [];
            if (name) form.querySelector(`[name="line_items[${i}][${name}]"]`)?.classList.add('is-invalid');
        });
        if (!rows.length) addLine();
        McPick.preload(false);   // the codes, without the survey's rules
        reprice(0);
    });
