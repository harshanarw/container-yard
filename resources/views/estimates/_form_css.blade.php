{{-- The estimate's lines (estimates/form). Include inside the page's <style>. --}}
    /* Fixed widths, as on the survey: a picked code must not push the prices
       off the screen. On a narrow screen the table scrolls sideways. */
    #lineTable { table-layout: fixed; min-width: 1080px; }
    #lineTable th:nth-child(1) { width: 32px; }
    #lineTable th:nth-child(2) { width: 104px; }
    #lineTable th:nth-child(3) { width: auto; }
    #lineTable th:nth-child(4) { width: 124px; }
    #lineTable th:nth-child(5) { width: 124px; }
    #lineTable th:nth-child(6) { width: 56px; }
    #lineTable th:nth-child(7) { width: 158px; }
    #lineTable th:nth-child(8) { width: 72px; }
    #lineTable th:nth-child(9) { width: 84px; }
    #lineTable th:nth-child(10) { width: 92px; }
    #lineTable th:nth-child(11) { width: 108px; }
    #lineTable th:nth-child(12) { width: 42px; }
    #lineTable td .cedex-loc-input { width: 56px !important; }
    #lineTable td .select2-container { max-width: 100%; }
    #lineTable .est-line { border-top: 1px solid var(--bs-border-color, #dee2e6); }
    #lineTable .est-line > tr > td { border: 0; }
    #lineTable .line-more > td { padding-top: 0; padding-bottom: .6rem; }
    #lineTable .line-size { display: flex; gap: 3px; }
    #lineTable .line-size input { flex: 0 0 62px; min-width: 0; }
    #lineTable .line-size select { flex: 1 1 auto; min-width: 0; }
    #lineTable input[type="number"] { -moz-appearance: textfield; appearance: textfield; padding-left: .4rem; padding-right: .4rem; }
    #lineTable input[type="number"]::-webkit-inner-spin-button { -webkit-appearance: none; margin: 0; }
    #lineTable input.line-price { text-align: right; }
    /* Description, party, charge, tax (a code only), category. */
    #lineTable .line-extra { display: grid; gap: .4rem; grid-template-columns: minmax(150px, 1.3fr) repeat(2, minmax(150px, 1.2fr)) 150px minmax(130px, 1fr); }
    #lineTable.no-tax .line-extra { grid-template-columns: minmax(150px, 1.3fr) repeat(2, minmax(150px, 1.2fr)) minmax(130px, 1fr); }
    #lineTable.no-tax .tax-col { display: none; }
    /* relative: select2 hides the real list with position: absolute, which
       would otherwise widen the page past the scrolling table. */
    #lineTable .line-extra > div { min-width: 0; position: relative; }
    #lineTable .tax-none { padding: .3rem 0; line-height: 1.2; }
    /* As the component's picker (surveys/_codes_css): the name is cut with "…". */
    #lineTable .line-pick + .select2 .select2-selection__rendered { padding-right: 0 !important; overflow: hidden; white-space: nowrap; text-overflow: ellipsis; }
    #lineTable .line-pick + .select2 .s2-opt-row { display: flex; align-items: center; gap: .3rem; min-width: 0; }
    #lineTable .line-pick + .select2 .s2-code-label { min-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-size: .82rem; }
    #lineTable .line-pick + .select2 .text-muted { font-size: .82rem; }
    #lineTable .line-extra label { font-size: .68rem; color: var(--bs-secondary-color, #6c757d); margin: 0; }
    #lineTable .line-info { font-size: .76rem; line-height: 1.5; }
    #lineTable .line-info .btn { font-size: .72rem; padding: .05rem .4rem; }
    #lineTable .line-info .badge { font-weight: 500; }
    #lineTable .line-note { white-space: normal; }
    /* Waiting for the server: these may be out of date. A typed line's own
       total is worked out here, but the estimate's still waits. */
    #lineTable.pricing .line-total, #lineTable.pricing tfoot td { opacity: .45; }
