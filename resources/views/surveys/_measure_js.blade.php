{{-- Measure column on the survey damage rows (App\Support\MeasureUnit).
     Include inside the page script. $customerId: the survey's customer when
     known (edit); otherwise the hidden customer_id field is read (create). --}}
    const MEASURE_CHOICES  = @json(\App\Support\MeasureUnit::CHOICES);
    const MEASURE_HINT_URL = @json(route('surveys.measure-hint'));
    const SURVEY_CUSTOMER_ID = @json($customerId ?? null);

    // Whole pieces, whole or half inches, hundredths of a foot or square foot.
    function measureStep(unit) {
        return unit === 'inches' ? '0.5' : (unit === 'nos' || !unit ? '1' : '0.01');
    }

    function buildMeasureCell(i, selected) {
        const sel = selected || 'nos';
        let html = `<select name="damages[${i}][measure_unit]" class="form-select form-select-sm measure-unit" data-touched="${selected ? '1' : ''}" style="min-width:105px" title="How the damage is measured">`;
        Object.entries(MEASURE_CHOICES).forEach(([code, label]) => {
            html += `<option value="${code}"${code === sel ? ' selected' : ''}>${label}</option>`;
        });
        return html + '</select>';
    }

    function buildQtyCell(i, unit) {
        const step = measureStep(unit || 'nos');
        return `<input type="number" name="damages[${i}][quantity]" class="form-control form-control-sm measure-qty" value="1" step="${step}" min="${step}" style="width:70px">`;
    }

    // Keep the quantity's step in line with the chosen measure.
    function applyMeasureStep(row) {
        const unit = row.querySelector('.measure-unit')?.value;
        const qty  = row.querySelector('[name$="[quantity]"]');
        if (!qty) return;
        const step = measureStep(unit);
        qty.step = step;
        qty.min  = step;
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
                applyMeasureStep(row);
            })
            .catch(() => {});
    }

    function initMeasureInputs(row) {
        const unitSel = row.querySelector('.measure-unit');
        if (unitSel) {
            unitSel.addEventListener('change', () => { unitSel.dataset.touched = '1'; applyMeasureStep(row); });
        }
        $(row).on('change', 'select[name$="[component_code_id]"], select[name$="[repair_code_id]"]', () => suggestMeasure(row));
        applyMeasureStep(row);
    }
