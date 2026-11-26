{{-- ISO 9897 location on the survey damage rows (App\Support\CedexLocation;
     the same rules, for the screen; the save checks them again). Include
     inside the page script. $size: the box's size when known (edit); on
     create the gate-in lookup sets window.cedexBoxSize. --}}
    window.cedexBoxSize = @json($size ?? null);

    const CedexLoc = (function () {
        const FACES = @json(\App\Support\CedexLocation::FACES);
        const SIDE_ROWS = @json(\App\Support\CedexLocation::SIDE_ROWS);
        const PLAN_ROWS = @json(\App\Support\CedexLocation::PLAN_ROWS);
        const ENDS = ['F', 'D'], WHOLE = ['I', 'E', 'X'];

        const norm = v => String(v || '').replace(/\s+/g, '').toUpperCase();
        const rowsFor = f => ['L', 'R', 'F', 'D'].includes(f) ? SIDE_ROWS : (['T', 'B', 'U'].includes(f) ? PLAN_ROWS : { X: 'whole' });
        const lengthFeet = () => { const m = String(window.cedexBoxSize || '').match(/^(\d{2})/); return m ? +m[1] : null; };
        const sectionsFor = f => ENDS.includes(f) ? 4 : (WHOLE.includes(f) ? 0 : (lengthFeet() === 20 ? 5 : 10));
        const sec = ch => ch === '0' ? 10 : (/^\d$/.test(ch) ? +ch : null);
        const ch = n => n === 10 ? '0' : String(n);

        function error(v) {
            const c = norm(v);
            if (!c) return null;
            // The face alone is enough (R); the rest is optional.
            if (c.length === 1) return FACES[c] ? null : `"${c}" is not a face (${Object.keys(FACES).join(' ')}).`;
            if (c.length !== 4) return 'The face alone (R), or four characters: face, row, section (e.g. RB23).';
            const [f, r, a, b] = c.split('');
            if (!FACES[f]) return `"${f}" is not a face.`;
            if (WHOLE.includes(f)) return c === f + 'XXX' ? null : `Write ${f}XXX.`;
            if (!rowsFor(f)[r]) return `Row "${r}" does not apply here (${Object.keys(rowsFor(f)).join(' ')}).`;
            if (a + b === 'XX') return null;
            const max = sectionsFor(f), from = sec(a);
            const range = ENDS.includes(f) ? 'positions 1-4' : (max === 5 ? 'sections 1-5' : 'sections 1-9, 0');
            if (from === null || from > max) return `Use ${range}.`;
            if (b === 'N') return null;
            const to = sec(b);
            if (to === null || to > max) return `Use ${range}.`;
            if (to < from) return `Lower first: ${b}${a}.`;
            return null;
        }

        function describe(v) {
            const c = norm(v);
            if (c.length === 1 && FACES[c]) return FACES[c] + ' · row and section not given';
            if (c.length !== 4 || !FACES[c[0]]) return '';
            const f = c[0];
            if (WHOLE.includes(f)) return FACES[f];
            const word = ENDS.includes(f) ? 'position' : 'section';
            let s;
            if (c.slice(2) === 'XX') s = ENDS.includes(f) ? 'full width' : 'full length';
            else if (c[3] === 'N') s = word + ' ' + sec(c[2]);
            else s = sec(c[2]) === sec(c[3]) ? word + ' ' + sec(c[2]) : word + 's ' + sec(c[2]) + '-' + sec(c[3]);
            return [FACES[f], rowsFor(f)[c[1]] || c[1], s].join(' · ');
        }

        // Description or error under the input.
        function show(input) {
            const desc = input.closest('.cedex-loc')?.querySelector('.cedex-loc-desc');
            const err = error(input.value);
            input.classList.toggle('is-invalid', !!err);
            // Hover shows it too: the description floats only while typing.
            input.title = err || describe(input.value) || 'ISO 9897 location: the face (R), or in full (RB23)';
            if (desc) {
                desc.textContent = err || describe(input.value);
                desc.classList.toggle('text-danger', !!err);
                desc.classList.toggle('text-muted', !err);
            }
        }

        // ── The picker: face -> row -> sections, on the box ──────────────────
        let pop = null, target = null, st = {};
        function open(btn) {
            target = btn.closest('.cedex-loc').querySelector('.cedex-loc-input');
            const c = norm(target.value);
            st = { face: FACES[c[0]] ? c[0] : null, row: c[1] || null, from: null, to: null, full: c.slice(2) === 'XX' };
            if (c.length === 4 && !st.full && c[2] !== 'X') { st.from = sec(c[2]); st.to = c[3] === 'N' ? st.from : sec(c[3]); }
            if (!pop) {
                pop = document.createElement('div');
                pop.className = 'card shadow border-primary-subtle';
                pop.style.cssText = 'position:absolute;z-index:2000;width:340px;font-size:.8rem;';
                document.body.appendChild(pop);
                document.addEventListener('mousedown', e => { if (pop.style.display !== 'none' && !pop.contains(e.target) && !e.target.closest('.cedex-loc-btn')) pop.style.display = 'none'; });
            }
            const r = btn.getBoundingClientRect();
            pop.style.left = Math.max(8, Math.min(window.scrollX + r.left, window.scrollX + document.documentElement.clientWidth - 350)) + 'px';
            pop.style.top = (window.scrollY + r.bottom + 4) + 'px';
            pop.style.display = '';
            draw();
        }

        function code() {
            const f = st.face;
            if (!f) return '';
            if (WHOLE.includes(f)) return f + 'XXX';
            if (!st.row) return f;
            if (st.full) return f + st.row + 'XX';
            if (!st.from) return '';
            return f + st.row + (st.to && st.to !== st.from ? ch(st.from) + ch(st.to) : ch(st.from) + 'N');
        }

        function draw() {
            const f = st.face, b = (k, v, on, lbl) => `<button type="button" class="btn btn-sm ${on ? 'btn-primary' : 'btn-outline-secondary'} py-0 px-2 me-1 mb-1" data-${k}="${v}" title="${lbl || ''}">${v}</button>`;
            let h = '<div class="card-body p-2">';
            h += '<div class="text-muted mb-1">Face</div><div>' + Object.keys(FACES).map(k => b('face', k, f === k, FACES[k])).join('') + '</div>';
            if (f) h += `<div class="small fw-semibold mb-1">${FACES[f]}</div>`;
            if (f && !WHOLE.includes(f)) {
                const rows = rowsFor(f);
                h += '<div class="text-muted mb-1 mt-1">Row</div><div>' + Object.keys(rows).map(k => b('row', k, st.row === k, rows[k])).join('') + '</div>';
                const n = sectionsFor(f), ends = ENDS.includes(f);
                h += `<div class="text-muted mb-1 mt-1">${ends ? 'Position across the width' : 'Section, from the door end'} <span class="fst-italic">(click one, or two for a range)</span></div>`;
                h += '<div class="d-flex flex-wrap gap-1 align-items-center">' + (ends ? '' : '<span class="text-muted" style="font-size:.7rem;">Door ›</span>');
                for (let i = 1; i <= n; i++) {
                    const on = !st.full && st.from && i >= st.from && i <= (st.to || st.from);
                    h += `<button type="button" class="btn btn-sm ${on ? 'btn-primary' : 'btn-outline-secondary'} py-0" style="width:26px;padding-left:0;padding-right:0;" data-sec="${i}">${ch(i)}</button>`;
                }
                h += b('full', 'XX', st.full, ends ? 'Full width' : 'Full length') + '</div>';
            }
            const c = code(), err = c ? error(c) : null;
            h += `<div class="d-flex align-items-center mt-2 pt-2 border-top"><span class="font-monospace fw-bold me-2">${c || '····'}</span><span class="text-${err ? 'danger' : 'muted'} small flex-grow-1">${c ? (err || describe(c)) : 'Pick the face; row and section are optional'}</span>`
               + `<button type="button" class="btn btn-sm btn-primary py-0 ms-2" data-use ${c && !err ? '' : 'disabled'}>Use</button></div>`;
            pop.innerHTML = h + '</div>';
        }

        document.addEventListener('click', e => {
            const btn = e.target.closest('.cedex-loc-btn');
            if (btn) { open(btn); return; }
            if (!pop || !pop.contains(e.target)) return;
            const d = e.target.closest('button')?.dataset;
            if (!d) return;
            if (d.face) { st = { face: d.face, row: null, from: null, to: null, full: false }; }
            else if (d.row) { st.row = d.row; }
            else if (d.full) { st.full = !st.full; st.from = st.to = null; }
            else if (d.sec) {
                const i = +d.sec; st.full = false;
                if (!st.from || (st.to && st.to !== st.from) || i === st.from) { st.from = i; st.to = null; }
                else { st.to = Math.max(i, st.from); st.from = Math.min(i, st.from); }
            } else if ('use' in d) {
                target.value = code(); show(target); target.dispatchEvent(new Event('change', { bubbles: true }));
                pop.style.display = 'none'; return;
            }
            draw();
        });

        document.addEventListener('input', e => {
            if (e.target.classList?.contains('cedex-loc-input')) {
                const pos = e.target.selectionStart;
                e.target.value = norm(e.target.value);
                e.target.setSelectionRange?.(pos, pos);
                show(e.target);
            }
        });

        // A new row's cell (same markup as surveys/_location_cell).
        function cell(name, value) {
            const v = norm(value).replace(/"/g, '');
            return `<div class="cedex-loc"><div class="input-group input-group-sm flex-nowrap">`
                + `<input type="text" name="${name}" value="${v}" class="form-control form-control-sm font-monospace text-uppercase cedex-loc-input" maxlength="4" placeholder="RB23" autocomplete="off" style="width:64px;">`
                + `<button type="button" class="btn btn-outline-secondary cedex-loc-btn" title="Pick the location on the box"><i class="bi bi-grid-3x3-gap"></i></button></div>`
                + `<div class="cedex-loc-desc text-muted" style="font-size:.66rem;line-height:1.2;max-width:150px;">${describe(v)}</div></div>`;
        }

        // Re-check every row (the box length is known only after a gate-in is picked).
        function refresh() { document.querySelectorAll('.cedex-loc-input').forEach(show); }
        refresh();
        document.addEventListener('DOMContentLoaded', refresh);

        return { error, describe, cell, refresh, forFace: f => (FACES[f] ? f + 'XXX' : '') };
    })();
