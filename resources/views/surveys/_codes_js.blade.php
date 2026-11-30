{{-- Component / damage / repair pickers on the survey damage rows
     (App\Services\MrCodes\MrCodeCatalog, docs/mr-cedex-plan.md Phase 4).
     Include inside the page script. $containerId: the survey's box when known
     (edit); on create the gate-in lookup sets window.mrBoxId.

     - Search by CEDEX code or name, in the box's IICL family (its equipment
       type), in that family's wording.
     - The component narrows Damage, component + damage narrow Repair, to
       IICL's combinations; other codes stay pickable under a separate heading.
     - A row outside IICL's combinations gets a yellow note (warn, never refuse).
     - Quick entry: "RB23 PAA DT GS 2 lft" fills a row. --}}
    window.mrBoxId = @json($containerId ?? null);

    const McPick = (function () {
        const URL = { catalog: @json(route('surveys.codes.catalog')), quick: @json(route('surveys.codes.quick')) };
        const TYPES = { component_code_id: 'component', damage_code_id: 'damage', repair_code_id: 'repair' };
        const esc = v => String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        const field = (row, f) => row.querySelector(`select[name$="[${f}]"]`);

        // ── The box's codes and IICL combinations, fetched once per box ──────
        // (MrCodeCatalog::catalog). Searching, narrowing and the combination
        // check then run here, with no request per keystroke.
        const catalogs = {};
        function catalog() {
            const key = window.mrBoxId || 'all';
            if (!catalogs[key]) {
                catalogs[key] = fetch(URL.catalog + '?' + new URLSearchParams({ container_id: window.mrBoxId || '' }), { headers: { Accept: 'application/json' } })
                    .then(r => r.ok ? r.json() : Promise.reject(r.status))
                    .then(cat => {
                        cat.byComp = {};
                        cat.combos.forEach(([c, d, r]) => (cat.byComp[c] ||= []).push([d, r]));
                        return cat;
                    })
                    .catch(e => { delete catalogs[key]; throw e; });
            }
            return catalogs[key];
        }

        // Same rules as MrCodeCatalog::search(): code prefix or name, exact code
        // first; damage narrowed by the component, repair by component + damage.
        function search(cat, type, q, componentId, damageId) {
            const term = String(q || '').trim().toUpperCase();
            const rank = r => r.code === term ? 0 : (r.code.startsWith(term) ? 1 : 2);
            let rows = (cat[type] || []).filter(r => !term || r.code.startsWith(term) || String(r.name).toUpperCase().includes(term));
            if (term) rows = rows.map((r, i) => [r, i]).sort((a, b) => rank(a[0]) - rank(b[0]) || a[1] - b[1]).map(x => x[0]);

            const combos = type !== 'component' && componentId ? (cat.byComp[componentId] || []) : [];
            const allowed = new Set(combos.filter(([d]) => type === 'damage' || !damageId || String(d) === String(damageId))
                                          .map(([d, r]) => type === 'damage' ? d : r));
            if (!allowed.size) return { results: rows.slice(0, 100) };

            const inn = rows.filter(r => allowed.has(r.id)), out = rows.filter(r => !allowed.has(r.id)).map(r => ({ ...r, allowed: false }));
            const results = [];
            if (inn.length) results.push({ text: 'Allowed by IICL', children: inn });
            if (out.length) results.push({ text: 'Other codes (not an IICL combination)', children: out.slice(0, 100) });
            return { results };
        }

        // select2 "ajax" answered from the catalog.
        const localTransport = (params, success, failure) => {
            catalog().then(cat => success(search(cat, params.data.type, params.data.q, params.data.component_id, params.data.damage_id)))
                     .catch(failure);
            return { abort() {} };
        };

        function result(item) {
            if (item.loading || !item.id) return item.text;
            const code = item.code || item.element?.dataset.code || '', name = item.name || item.element?.dataset.name || item.text;
            const $el = $('<span class="s2-opt-row d-flex align-items-center gap-1">');
            $('<span class="s2-code-chip">').text(code).appendTo($el);
            $('<span class="s2-code-label">').text(name).appendTo($el);
            if (item.group) $('<span class="badge border ms-auto" style="font-size:.62rem;background:#f0f9ff;color:#0369a1;border-color:#bae6fd!important;">').text(item.group).appendTo($el);
            if (item.allowed === false) $el.css('opacity', .6);
            return $el;
        }
        function selection(item) {
            if (!item.id) return item.text;
            const code = item.code || item.element?.dataset.code, name = item.name || item.element?.dataset.name;
            if (!code) return item.text;
            // select2 puts the item's text (code and name) in the box's title: one tooltip.
            const $el = $('<span class="s2-opt-row">');
            $('<span class="s2-code-chip">').text(code).appendTo($el);
            $('<span class="s2-code-label">').text(name || '').appendTo($el);
            return $el;
        }

        const SEVERITY = { severe: 'bg-danger', moderate: 'bg-warning text-dark', minor: 'bg-light text-dark border' };
        function severityChip(item) {
            if (!item.id) return item.text;
            return $('<span class="badge mr-sev-chip">').addClass(SEVERITY[item.id] || 'bg-secondary').text(item.text);
        }

        function initSelect(sel) {
            if ($(sel).data('select2')) return;
            if (sel.dataset.mrStatic === 'severity') {
                // Severity: the same coloured chip as the rules list; three
                // choices, always set, so no search and no clear.
                $(sel).select2({
                    theme: 'bootstrap-5', width: '100%', minimumResultsForSearch: Infinity,
                    dropdownAutoWidth: true, dropdownParent: $('body'),
                    templateResult: severityChip, templateSelection: severityChip,
                });
                return;
            }
            if (sel.dataset.mrStatic) {
                $(sel).select2({
                    theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: '-',
                    dropdownAutoWidth: true, dropdownParent: $('body'),
                    templateResult: result, templateSelection: selection,
                });
                return;
            }
            const row = sel.closest('tr'), type = sel.dataset.mrType;
            $(sel).select2({
                theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: '-',
                dropdownAutoWidth: true, dropdownParent: $('body'), minimumInputLength: 0,
                templateResult: result, templateSelection: selection,
                ajax: {
                    transport: localTransport, delay: 0,
                    data: params => ({
                        type, q: params.term || '',
                        component_id: type !== 'component' ? (field(row, 'component_code_id')?.value || '') : '',
                        damage_id: type === 'repair' ? (field(row, 'damage_code_id')?.value || '') : '',
                    }),
                    processResults: data => ({ results: data.results }),
                },
                language: { noResults: () => 'No code matches. Type a CEDEX code or part of the name.' },
            });
            $(sel).on('change', () => check(row));
        }

        function init(scope) {
            (scope || document).querySelectorAll('select[data-mr-type], select[data-mr-static]').forEach(initSelect);
        }

        // Put a code into a picker (rules, quick entry): the option may not be loaded yet.
        function set(sel, id, code, name) {
            if (!sel) return;
            if (!id) { $(sel).val(null).trigger('change'); return; }
            if (!sel.querySelector(`option[value="${id}"]`)) {
                const o = new Option((code || '') + ' ' + (name || ''), id, true, true);
                o.dataset.code = code || ''; o.dataset.name = name || '';
                sel.appendChild(o);
            }
            $(sel).val(String(id)).trigger('change');
        }

        // A new row's picker (same markup as the server-rendered ones).
        function sel(name, type) {
            return `<select name="${name}" class="form-select form-select-sm" data-mr-type="${type}"><option value="">-</option></select>`;
        }
        // A picker over a short list kept in the page (responsibility).
        function staticSel(name, opts, kind) {
            return `<select name="${name}" class="form-select form-select-sm" data-mr-static="${kind}"><option value="">-</option>`
                + opts.map(o => `<option value="${o.id}" data-code="${esc(o.code)}" data-name="${esc(o.name)}">${esc(o.code)} ${esc(o.name)}</option>`).join('')
                + '</select>';
        }

        // Yellow note under the row when IICL does not list the combination.
        let pending = new WeakMap();
        function check(row) {
            const c = field(row, 'component_code_id')?.value, d = field(row, 'damage_code_id')?.value, r = field(row, 'repair_code_id')?.value;
            let note = row.querySelector('.mr-combo-note');
            const cell = field(row, 'repair_code_id')?.closest('td');
            if (!note && cell) { note = document.createElement('div'); note.className = 'mr-combo-note small text-warning-emphasis'; note.style.cssText = 'font-size:.66rem;line-height:1.2;max-width:180px;'; cell.appendChild(note); }
            if (!note) return;
            if (!c || !d || !r) { note.textContent = ''; return; }
            const key = [c, d, r, window.mrBoxId].join('|');
            pending.set(row, key);
            // MrCodeCatalog::outside(): only when IICL lists the component at all.
            catalog().then(cat => {
                if (pending.get(row) !== key) return;
                const list = cat.byComp[c];
                const outside = !!list && !list.some(([dd, rr]) => String(dd) === String(d) && String(rr) === String(r));
                note.innerHTML = outside ? '<i class="bi bi-exclamation-triangle me-1"></i>Not an IICL combination for ' + esc(cat.family) + '. Check the codes; it can still be saved.' : '';
            }).catch(() => {});
        }
        function recheckAll() { document.querySelectorAll('#damageRows tr.damage-row').forEach(check); }

        // ── Quick entry ──────────────────────────────────────────────────────
        function quick(line, onRow) {
            return fetch(URL.quick + '?' + new URLSearchParams({ line, container_id: window.mrBoxId || '' }), { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r.status))
                .then(d => { if (d.component || d.damage || d.repair || d.location_cedex) onRow(d); return d; });
        }

        function fill(row, d) {
            if (d.location_cedex) {
                const l = row.querySelector('input[name$="[location_cedex]"]');
                if (l) { l.value = d.location_cedex; l.dispatchEvent(new Event('input', { bubbles: true })); }
            }
            ['component', 'damage', 'repair'].forEach(t => {
                if (d[t]) set(field(row, t + '_code_id'), d[t].id, d[t].code, d[t].name);
            });
            if (d.measure_unit) {
                const m = row.querySelector('select[name$="[measure_unit]"]');
                if (m) { m.value = d.measure_unit; m.dispatchEvent(new Event('change', { bubbles: true })); }
            }
            [['repeats', d.repeats], ['size', d.size]].forEach(([name, value]) => {
                const el = value != null && row.querySelector(`input[name$="[${name}]"]`);
                // With dimensions on, an area comes from its length and width.
                if (el && !el.disabled && !el.readOnly) { el.value = value; el.dispatchEvent(new Event('input', { bubbles: true })); }
            });
        }

        // A filter picker outside the rows (Pull From Rules): the box's family;
        // a damage filter narrowed by the component filter.
        function initFilter(selEl, type, componentEl) {
            if (!selEl || $(selEl).data('select2')) return;
            $(selEl).select2({
                theme: 'bootstrap-5', width: '100%', allowClear: true, placeholder: selEl.options[0]?.text || '-',
                dropdownParent: $(selEl).closest('.modal').length ? $(selEl).closest('.modal') : $('body'),
                templateResult: result, templateSelection: selection,
                ajax: {
                    transport: localTransport, delay: 0,
                    data: params => ({ type, q: params.term || '', component_id: componentEl?.value || '' }),
                    processResults: data => ({ results: data.results }),
                },
            });
        }

        // ── Pull From Rules: all rules once per box, filtered here ──────────
        // (MrCodePickerController::rules; same rules as the server's
        // DamageAssessmentRuleController::search): words one by one against the
        // name, codes and code names; CEDEX by position; the filters; only the
        // rules IICL lists for the box unless show_all.
        const ruleSets = {};
        function ruleSet() {
            const key = window.mrBoxId || 'all';
            if (!ruleSets[key]) {
                ruleSets[key] = fetch(@json(route('surveys.codes.rules')) + '?' + new URLSearchParams({ container_id: window.mrBoxId || '' }), { headers: { Accept: 'application/json' } })
                    .then(r => r.ok ? r.json() : Promise.reject(r.status))
                    .then(d => {
                        const code = id => d.codes[id] || ['', '', ''];
                        d.list = d.rules.map(([id, name, loc, c, dm, rp, sev, desc, fits]) => {
                            const l = d.locations[loc] || [null, null];
                            const r = {
                                id, name, location_code_id: loc, location_code: l[0], location_name: l[1],
                                component_code_id: c, component_code: code(c)[1], component_name: code(c)[2],
                                damage_code_id: dm, damage_code: code(dm)[1], damage_name: code(dm)[2],
                                repair_code_id: rp, repair_code: code(rp)[1], repair_name: code(rp)[2],
                                default_severity: sev, description: desc, fits,
                            };
                            r._text = [name, l[0], l[1], r.component_code, r.component_name, r.damage_code, r.damage_name, r.repair_code, r.repair_name]
                                .filter(Boolean).join(' ').toUpperCase();
                            return r;
                        });
                        d.byType = {};
                        Object.values(d.codes).forEach(([type, c]) => (d.byType[type] ||= new Set()).add(c));
                        return d;
                    })
                    .catch(e => { delete ruleSets[key]; throw e; });
            }
            return ruleSets[key];
        }

        function filterRules(p) {
            return Promise.all([ruleSet(), catalog().catch(() => null)]).then(([d, cat]) => {
                let rows = d.list, cedexError = null;
                const words = String(p.q || '').trim().toUpperCase().split(/\s+/).filter(Boolean);
                if (words.length) rows = rows.filter(r => words.every(w => r._text.includes(w)));

                const toks = String(p.cedex || '').trim().toUpperCase().split(/[\s,\/]+/).filter(Boolean);
                if (toks.length) {
                    if ([1, 4].includes(toks[0].length) && 'RLFDTBUIEX'.includes(toks[0][0]) && /^[A-Z]/.test(toks[0])) {
                        const face = toks.shift()[0];
                        rows = rows.filter(r => !r.location_code || r.location_code === face);
                    }
                    for (const type of ['component', 'damage', 'repair']) {
                        const t = toks.shift();
                        if (t === undefined) break;
                        if (t === '*' || t === '-') continue;
                        const known = d.byType[type]?.has(t) || (cat && (cat[type] || []).some(x => x.code === t));
                        if (!known) { cedexError = `${t} is not a ${type} code.`; rows = []; break; }
                        rows = rows.filter(r => r[type + '_code'] === t);
                    }
                    if (!cedexError && toks.length) cedexError = `Only location, component, damage and repair are read: "${toks.join(' ')}" was ignored.`;
                }
                ['location', 'component', 'damage'].forEach(f => {
                    const v = p[f + '_code_id'];
                    if (v) rows = rows.filter(r => String(r[f + '_code_id']) === String(v));
                });

                let hidden = 0;
                if (d.family && !p.show_all) {
                    const fit = rows.filter(r => r.fits);
                    hidden = rows.length - fit.length;
                    rows = fit;
                }
                return { family: d.family, total: rows.length, shown: Math.min(rows.length, 200), hidden, cedex_error: cedexError, rules: rows.slice(0, 200) };
            });
        }

        // Fetch the box's catalog ahead of the first click.
        // (and the rules, so Pull From Rules opens at once).
        const preload = (rules = true) => { catalog().catch(() => {}); if (rules) ruleSet().catch(() => {}); };

        return { init, set, sel, staticSel, check, recheckAll, quick, fill, initFilter, preload, filterRules, TYPES };
    })();

    // Quick entry box above the damage table.
    (function () {
        const input = document.getElementById('mrQuickLine');
        if (!input) return;
        const btn = document.getElementById('mrQuickAdd'), msg = document.getElementById('mrQuickMsg');
        // The first row with no codes yet (blank, or only a location typed), as
        // Pull From Rules does; its location stays unless the line gives one.
        const blank = row => ['component_code_id', 'damage_code_id', 'repair_code_id'].every(f => !row.querySelector(`select[name$="[${f}]"]`)?.value);
        function go() {
            const line = input.value.trim();
            if (!line) return;
            btn.disabled = true;
            McPick.quick(line, d => {
                let row = [...document.querySelectorAll('#damageRows tr.damage-row')].find(blank);
                if (!row) { document.getElementById('addDamageRow').click(); row = [...document.querySelectorAll('#damageRows tr.damage-row')].pop(); }
                McPick.fill(row, d);
            }).then(d => {
                const notes = [...(d.errors || [])];
                if (d.outside) notes.push('Not an IICL combination for this equipment; saved rows are warned, not refused.');
                msg.className = 'small mt-1 ' + (notes.length ? 'text-warning-emphasis' : 'text-success');
                msg.textContent = notes.length ? notes.join(' ') : 'Row added.';
                if (!d.errors?.length) input.value = '';
            }).catch(() => { msg.className = 'small mt-1 text-danger'; msg.textContent = 'Could not read that line. Try again.'; })
              .finally(() => { btn.disabled = false; input.focus(); });
        }
        btn.addEventListener('click', go);
        input.addEventListener('keydown', e => { if (e.key === 'Enter') { e.preventDefault(); go(); } });
    })();

    // Rows already on the page: once the page has loaded (after the layout's
    // own select2 set-up).
    $(function () { McPick.init(); McPick.recheckAll(); if (window.mrBoxId) McPick.preload(); });
