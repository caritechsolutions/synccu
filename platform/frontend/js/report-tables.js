// SyncCU Admin - report tables: column headings stay in view while scrolling,
// and column widths can be dragged. Widths are remembered per report on this computer.
// Self-contained (styles included) so it works on any page that shows a report.

(function () {
  const CONTAINERS = ['reportContent', 'rContent'];
  const STORE = 'synccu-colwidths:';
  const MIN = 40;

  const css = `
    .rt-wrap { overflow: auto !important; max-height: calc(100vh - 110px); }
    .rt-wrap > table > thead > tr > th { position: sticky; top: 0; z-index: 2; background: var(--bg-card, #fff); box-shadow: inset 0 -1px 0 var(--border-color, #e5e7eb); }
    .rt-handle { position: absolute; top: 0; right: -4px; width: 9px; height: 100%; cursor: col-resize; z-index: 3; user-select: none; touch-action: none; }
    .rt-handle::after { content: ''; position: absolute; top: 20%; bottom: 20%; left: 4px; width: 1px; background: var(--border-color, #d1d5db); }
    .rt-handle:hover::after, .rt-dragging .rt-handle.rt-active::after { width: 3px; left: 3px; top: 0; bottom: 0; background: var(--primary, #2563eb); }
    body.rt-dragging { cursor: col-resize !important; user-select: none !important; }
    table.rt-sized { table-layout: fixed; }
    table.rt-sized th, table.rt-sized td { overflow: hidden; text-overflow: ellipsis; }
    .rt-hint { font-size: .72rem; color: var(--text-muted, #6b7280); margin: .35rem 0 0 .1rem; }
    .rt-hint a { cursor: pointer; text-decoration: underline; }
    @media print {
      .rt-wrap { overflow: visible !important; max-height: none !important; }
      .rt-wrap > table > thead > tr > th { position: static !important; box-shadow: none !important; }
      .rt-handle, .rt-hint { display: none !important; }
      table.rt-sized { table-layout: auto !important; width: 100% !important; }
      table.rt-sized th { width: auto !important; }
    }`;
  const style = document.createElement('style');
  style.textContent = css;
  document.head.appendChild(style);

  const load = key => { try { return JSON.parse(localStorage.getItem(STORE + key) || 'null'); } catch (e) { return null; } };
  const save = (key, w) => { try { localStorage.setItem(STORE + key, JSON.stringify(w)); } catch (e) {} };
  const clear = key => { try { localStorage.removeItem(STORE + key); } catch (e) {} };

  function headerCells(table) {
    const rows = table.tHead ? table.tHead.rows : [];
    if (rows.length !== 1) return null;                       // one plain heading row only
    const ths = Array.from(rows[0].cells);
    if (ths.length < 2 || ths.some(th => th.colSpan > 1)) return null;
    return ths;
  }

  function apply(table, ths, widths) {
    ths.forEach((th, i) => { th.style.width = widths[i] + 'px'; });
    table.style.width = widths.reduce((a, b) => a + b, 0) + 'px';
    table.classList.add('rt-sized');
  }

  function reset(table, ths) {
    ths.forEach(th => { th.style.width = ''; });
    table.style.width = '';
    table.classList.remove('rt-sized');
  }

  function enhance(table, key) {
    if (table.dataset.rt) return;
    table.dataset.rt = '1';
    const wrap = table.parentElement;
    if (wrap && wrap.classList.contains('table-responsive')) wrap.classList.add('rt-wrap');
    const ths = headerCells(table);
    if (!ths) return;

    const saved = load(key);
    if (Array.isArray(saved) && saved.length === ths.length) apply(table, ths, saved);

    ths.forEach((th, i) => {
      const h = document.createElement('span');
      h.className = 'rt-handle';
      h.title = 'Drag to resize. Double-click to reset all columns.';
      th.appendChild(h);
      h.addEventListener('click', e => e.stopPropagation());
      h.addEventListener('dblclick', e => { e.preventDefault(); clear(key); reset(table, ths); });
      h.addEventListener('pointerdown', e => {
        e.preventDefault();
        // Freeze every column at its current width, then let this one move
        const widths = ths.map(t => Math.round(t.getBoundingClientRect().width));
        apply(table, ths, widths);
        const startX = e.clientX, startW = widths[i];
        h.classList.add('rt-active'); document.body.classList.add('rt-dragging');
        h.setPointerCapture(e.pointerId);
        const move = ev => { widths[i] = Math.max(MIN, startW + ev.clientX - startX); apply(table, ths, widths); };
        const up = () => {
          h.removeEventListener('pointermove', move); h.removeEventListener('pointerup', up); h.removeEventListener('pointercancel', up);
          h.classList.remove('rt-active'); document.body.classList.remove('rt-dragging');
          save(key, widths);
        };
        h.addEventListener('pointermove', move); h.addEventListener('pointerup', up); h.addEventListener('pointercancel', up);
      });
    });

    if (wrap && !wrap.nextElementSibling?.classList?.contains('rt-hint')) {
      const hint = document.createElement('div');
      hint.className = 'rt-hint';
      hint.innerHTML = 'Drag the line between two headings to change a column width. <a>Reset widths</a>';
      hint.querySelector('a').addEventListener('click', () => { clear(key); reset(table, ths); });
      wrap.insertAdjacentElement('afterend', hint);
    }
  }

  /** Name of the report on screen, so each report remembers its own widths. */
  function reportName() {
    const active = document.querySelector('.report-card.active');
    if (active && active.dataset.report) return active.dataset.report;
    const sel = document.getElementById('rType');
    return (sel && sel.value) || 'report';
  }

  function scan(container) {
    const name = location.pathname.split('/').pop() + ':' + reportName();
    Array.from(container.querySelectorAll('table')).forEach((t, i) => {
      if (t.tHead) enhance(t, name + ':' + i + ':' + t.tHead.rows[0].cells.length);
    });
  }

  function init() {
    CONTAINERS.forEach(id => {
      const el = document.getElementById(id);
      if (!el) return;
      let queued = false;
      new MutationObserver(() => { if (queued) return; queued = true; requestAnimationFrame(() => { queued = false; scan(el); }); })
        .observe(el, { childList: true, subtree: true });
      scan(el);
    });
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
