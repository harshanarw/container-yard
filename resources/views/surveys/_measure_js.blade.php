{{-- The No. and Size (with its unit) cells on the survey damage rows
     (App\Support\DamageSize; the save checks and works everything out again).
     Include inside the page script. $customerId: the survey's customer when
     known (edit); otherwise the hidden customer_id field is read (create). --}}
    const SIZE_CELLS = @json(view('surveys._size_cells', ['index' => '__i__', 'dmg' => null])->render());
    const MEASURE_SHORT_LABELS = @json(\App\Support\MeasureUnit::SHORT);
    const MEASURE_HINT_URL = @json(route('surveys.measure-hint'));
    const SURVEY_CUSTOMER_ID = @json($customerId ?? null);

    // The two cells of a row the page adds.
    function buildSizeCells(i) { return SIZE_CELLS.replaceAll('__i__', i); }

    // Whole or half inches, hundredths of a foot or square foot.
    function measureStep(unit) { return unit === 'inches' ? '0.5' : '0.01'; }

    function dimensionsRequired() {
        return document.querySelector('.dimensions-required:checked')?.value === '1';
    }

    // Show what the row's unit needs, and its total.
    //   pieces: the number only.  feet, inches, sq ft: the size of one.
    //   sq ft with dimensions: length x width, and the size follows from them.
    function applySize(row) {
        const unit   = row.querySelector('.measure-unit')?.value || 'nos';
        const size   = row.querySelector('.damage-size');
        const length = row.querySelector('.damage-length');
        const width  = row.querySelector('.damage-width');
        if (!size) return;
        const pieces = unit === 'nos';
        const sides  = unit === 'sqft' && dimensionsRequired();

        row.querySelector('.damage-sides').classList.toggle('d-none', !sides);
        [length, width].forEach(el => { el.disabled = !sides; el.required = sides; });

        // Dimensions on: the typed area gives way to length x width. Off again:
        // the worked-out area stays, or the typed one returns if the sides
        // were never filled in. Another unit: an area is no size in it.
        if (sides && !size.readOnly) { size.dataset.typed = size.value; size.value = ''; }
        if (!sides && size.readOnly) {
            if (unit !== 'sqft') size.value = '';
            else if (!size.value) size.value = size.dataset.typed || '';
        }
        if (sides) {
            const area = Math.round((parseFloat(length.value) || 0) * (parseFloat(width.value) || 0) * 100) / 100;
            size.value = area > 0 ? area : '';
        }

        size.classList.toggle('d-none', pieces);
        size.disabled = pieces;
        size.required = !pieces && !sides;
        size.readOnly = sides;
        size.classList.toggle('bg-light', sides);
        size.step = measureStep(unit);
        size.placeholder = sides ? 'sq ft' : 'each';
        size.title = sides ? 'Worked out from the length and width' : 'Size of one damage';

        const n   = parseInt(row.querySelector('.damage-repeats')?.value, 10) || 1;
        const one = parseFloat(size.value) || 0;
        row.querySelector('.damage-total').textContent = !pieces && n > 1 && one > 0
            ? `= ${+(n * one).toFixed(2)} ${MEASURE_SHORT_LABELS[unit] || unit}` : '';
    }

    // Suggest the unit the tariff prices this component and repair in, unless
    // the surveyor has chosen one already.
    function suggestMeasure(row) {
        const unitSel = row.querySelector('.measure-unit');
        if (!unitSel || unitSel.dataset.touched === '1') return;
        const comp = row.querySelector('select[name$="[component_code_id]"]')?.value;
        const rep  = row.querySelector('select[name$="[repair_code_id]"]')?.value;
        if (!comp && !rep) return;
        const customer = SURVEY_CUSTOMER_ID || document.querySelector('[name="customer_id"]')?.value || '';
        const params = new URLSearchParams({ component_code_id: comp || '', repair_code_id: rep || '', customer_id: customer });
        fetch(MEASURE_HINT_URL + '?' + params, { headers: { 'Accept': 'application/json' } })
            .then(r => r.ok ? r.json() : null)
            .then(d => {
                if (!d || !d.unit || unitSel.dataset.touched === '1') return;
                unitSel.value = d.unit;
                applySize(row);
            })
            .catch(() => {});
    }

    function initMeasureInputs(row) {
        const unitSel = row.querySelector('.measure-unit');
        if (unitSel) {
            unitSel.addEventListener('change', () => { unitSel.dataset.touched = '1'; applySize(row); });
        }
        ['.damage-repeats', '.damage-size', '.damage-length', '.damage-width'].forEach(s =>
            row.querySelector(s)?.addEventListener('input', () => applySize(row)));
        $(row).on('change', 'select[name$="[component_code_id]"], select[name$="[repair_code_id]"]', () => suggestMeasure(row));
        applySize(row);
    }

    // Dimensions required? Yes / No
    (function () {
        const rows = () => document.querySelectorAll('#damageRows .damage-row');
        const apply = () => rows().forEach(applySize);
        document.querySelectorAll('.dimensions-required').forEach(radio => radio.addEventListener('change', () => {
            const filled = [...document.querySelectorAll('#damageRows .damage-length, #damageRows .damage-width')]
                .some(el => !el.disabled && el.value);
            if (radio.value === '0' && filled) {
                // Back to Yes until it is confirmed.
                document.getElementById('dimensionsRequired1').checked = true;
                confirmAction('The square feet are kept, but the lengths and widths are cleared when you save. Continue?', () => {
                    document.getElementById('dimensionsRequired0').checked = true;
                    apply();
                }, { title: 'Dimensions not required', confirmLabel: 'Continue', confirmClass: 'btn-warning' });
                return;
            }
            apply();
        }));
    })();
