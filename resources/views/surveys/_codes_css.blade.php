{{-- Survey damage rows (surveys/_codes_js, surveys/_location_js). Include
     inside the page's <style>.

     - The clear x shows on hover, so the code and name use the full width.
     - Fixed column widths: a picked code no longer widens its column and
       pushes Severity, Measure and Description off the screen. The CEDEX code
       chip always shows in full; the name is cut with "…"; the open list and
       the hover title show code and name in full.
     - The location's description is a tooltip under the field while typing,
       not a second line on every row; a wrong code keeps the red border. --}}
    /* About 875px for the coded columns; Description takes the rest (about
       200px on a 1080px card; the table scrolls sideways below a 980px card). */
    #damageTable { table-layout: fixed; min-width: 980px; }
    #damageTable th:nth-child(1) { width: 100px; }   /* Location */
    #damageTable th:nth-child(2) { width: 145px; }   /* Component */
    #damageTable th:nth-child(3) { width: 118px; }   /* Damage */
    #damageTable th:nth-child(4) { width: 118px; }   /* Repair */
    #damageTable th:nth-child(5) { width: 96px; }    /* Resp. */
    #damageTable th:nth-child(6) { width: 100px; }   /* Severity */
    #damageTable th:nth-child(7) { width: 104px; }   /* Measure */
    #damageTable th:nth-child(8) { width: 74px; }    /* Qty */
    #damageTable th:nth-child(10) { width: 40px; }   /* remove */
    #damageTable td .cedex-loc-input { width: 56px !important; }
    #damageTable th, #damageTable td { min-width: 0 !important; }
    #damageTable td .select2-container { max-width: 100%; }
    /* Every field fills its own cell, so neighbours keep the cell padding
       between them (Measure and Qty carried fixed widths wider than their
       columns and ran into the next field). */
    #damageTable td .measure-unit,
    #damageTable td .measure-qty,
    #damageTable td input[name$="[description]"] { width: 100% !important; min-width: 0 !important; }
    #damageTable td .measure-unit { padding-right: 1.6rem; background-position: right .4rem center; }

    select[data-mr-type] + .select2 .select2-selection__rendered,
    select[data-mr-static] + .select2 .select2-selection__rendered,
    #ruleFilterCmp + .select2 .select2-selection__rendered,
    #ruleFilterDmg + .select2 .select2-selection__rendered {
        /* The theme already keeps 36px for the arrow; the x shows on hover only
           and the text then makes room for it, so the two never overlap. */
        padding-right: 0 !important;
        overflow: hidden;
        white-space: nowrap;
    }
    select[data-mr-type] + .select2 .select2-selection__clear,
    select[data-mr-static] + .select2 .select2-selection__clear,
    #ruleFilterCmp + .select2 .select2-selection__clear,
    #ruleFilterDmg + .select2 .select2-selection__clear { display: none; }
    select[data-mr-type] + .select2:hover .select2-selection__clear,
    select[data-mr-static] + .select2:hover .select2-selection__clear,
    #ruleFilterCmp + .select2:hover .select2-selection__clear,
    #ruleFilterDmg + .select2:hover .select2-selection__clear { display: block; }
    select[data-mr-type] + .select2:hover .select2-selection__rendered,
    select[data-mr-static] + .select2:hover .select2-selection__rendered,
    #ruleFilterCmp + .select2:hover .select2-selection__rendered,
    #ruleFilterDmg + .select2:hover .select2-selection__rendered { padding-right: 1.15rem !important; }
    select[data-mr-type] + .select2 .select2-selection__rendered .s2-opt-row,
    select[data-mr-static] + .select2 .select2-selection__rendered .s2-opt-row,
    #ruleFilterCmp + .select2 .select2-selection__rendered .s2-opt-row,
    #ruleFilterDmg + .select2 .select2-selection__rendered .s2-opt-row {
        display: flex;
        align-items: center;
        gap: .3rem;
        min-width: 0;
    }
    .select2-selection__rendered .s2-opt-row .s2-code-chip { flex-shrink: 0; }
    select[data-mr-type] + .select2 .select2-selection__rendered .s2-code-label,
    select[data-mr-static] + .select2 .select2-selection__rendered .s2-code-label,
    #ruleFilterCmp + .select2 .select2-selection__rendered .s2-code-label,
    #ruleFilterDmg + .select2 .select2-selection__rendered .s2-code-label {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-size: .82rem;
    }

    /* Location: the description floats under the field while it has focus. */
    .cedex-loc { position: relative; }
    .cedex-loc .cedex-loc-desc {
        display: none;
        position: absolute; top: 100%; left: 0; z-index: 20; margin-top: 2px;
        max-width: none !important; white-space: nowrap;
        background: var(--bs-body-bg, #fff); border: 1px solid var(--bs-border-color, #dee2e6);
        border-radius: .25rem; padding: .15rem .4rem; box-shadow: 0 .25rem .5rem rgba(0,0,0,.08);
        font-size: .72rem !important;
    }
    .cedex-loc:focus-within .cedex-loc-desc:not(:empty) { display: block; }

    /* Severity: a coloured chip (as in Pull From Rules); a slimmer arrow so
       "Moderate" fits. */
    select[data-mr-static="severity"] + .select2 .select2-selection {
        padding-right: 1.4rem !important;
        background-position: right .4rem center !important;
    }
    select[data-mr-static="severity"] + .select2 .select2-selection__rendered { padding-left: 0 !important; }
    .mr-sev-chip { font-size: .68rem; font-weight: 600; padding: .25em .45em; }

