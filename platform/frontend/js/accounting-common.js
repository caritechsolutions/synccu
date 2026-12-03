// SyncCU Admin - shared helpers for the Accounting and Assets & Payables pages.

const Acc = (function () {
  const BASE = '/api/v1/accounting';
  let accounts = [];
  let locations = [];

  const money = n => Number(n || 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const today = () => { const d = new Date(); return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
  const monthStart = () => today().slice(0, 8) + '01';
  const $ = id => document.getElementById(id);

  /** Call the accounting API. Resolves with the `data` payload; throws Error(message) on failure. */
  async function api(path, method, body) {
    const opts = { method: method || 'GET' };
    if (body !== undefined) opts.body = JSON.stringify(body);
    const resp = await apiFetch(BASE + path, opts);
    const json = await resp.json().catch(() => ({}));
    if (!resp.ok) throw new Error(json.error || json.message || 'Request failed');
    return unescapeDeep(json.data);
  }

  // The API stores text HTML-escaped. Decode it once on the way in so form fields
  // show the real text; esc() re-encodes whenever it is written into the page.
  const ENT = { '&amp;': '&', '&lt;': '<', '&gt;': '>', '&quot;': '"', '&#039;': "'", '&#39;': "'" };
  function unescapeDeep(v) {
    if (typeof v === 'string') return v.indexOf('&') === -1 ? v : v.replace(/&(amp|lt|gt|quot|#0?39);/g, m => ENT[m]);
    if (Array.isArray(v)) { for (let i = 0; i < v.length; i++) v[i] = unescapeDeep(v[i]); return v; }
    if (v && typeof v === 'object') { Object.keys(v).forEach(k => { v[k] = unescapeDeep(v[k]); }); }
    return v;
  }

  /** Run an async action from a button/form, showing errors in an alert. */
  async function act(fn, okMessage) {
    try {
      const r = await fn();
      if (okMessage) alert(typeof okMessage === 'function' ? okMessage(r) : okMessage);
      return r;
    } catch (e) {
      alert('Error: ' + e.message);
      return null;
    }
  }

  async function loadAccounts(asOf) {
    const d = await api('/accounts' + (asOf ? '?as_of=' + asOf : ''));
    accounts = d.accounts || [];
    return accounts;
  }
  async function loadLocations() {
    const d = await api('/locations');
    locations = d.items || [];
    return locations;
  }
  const getAccounts = () => accounts;
  const getLocations = () => locations;

  const TYPE_LABELS = { asset: 'Assets', liability: 'Liabilities', equity: 'Equity', income: 'Income', expense: 'Expenses' };

  /** <option> list of ledger accounts grouped by type. types: optional array filter. */
  function accountOptions(selected, types, placeholder) {
    let html = '<option value="">' + (placeholder || 'Select account...') + '</option>';
    Object.keys(TYPE_LABELS).forEach(t => {
      if (types && !types.includes(t)) return;
      const list = accounts.filter(a => a.type === t && (a.is_active || a.id === selected));
      if (!list.length) return;
      html += '<optgroup label="' + TYPE_LABELS[t] + '">' + list.map(a =>
        '<option value="' + a.id + '"' + (a.id === selected ? ' selected' : '') + '>' + esc(a.code + ' ' + a.name) + '</option>').join('') + '</optgroup>';
    });
    return html;
  }

  function locationOptions(placeholder) {
    const labels = { bank_account: 'Bank', vault: 'Vault', drawer: 'Drawer' };
    return '<option value="">' + (placeholder || 'Select...') + '</option>' + locations.map(l =>
      '<option value="' + l.id + '">' + (labels[l.type] || l.type) + ': ' + esc(l.name) + ' ($' + money(l.balance) + ')</option>').join('');
  }

  /**
   * Journal line editor inside a container. Returns { getLines, setLines, reset }.
   * Shows running debit/credit totals and the difference.
   */
  function lineEditor(containerId) {
    const el = $(containerId);
    let rows = [];
    function render() {
      let td = 0, tc = 0;
      rows.forEach(r => { td += Number(r.debit) || 0; tc += Number(r.credit) || 0; });
      const diff = Math.round((td - tc) * 100) / 100;
      el.innerHTML = '<table class="data-table data-table-sm"><thead><tr><th>Account</th><th style="width:130px;text-align:right">Debit</th><th style="width:130px;text-align:right">Credit</th><th>Memo</th><th style="width:32px"></th></tr></thead><tbody>' +
        rows.map((r, i) => '<tr data-i="' + i + '">' +
          '<td><select class="form-select le-acct">' + accountOptions(r.account_id) + '</select></td>' +
          '<td><input type="number" step="0.01" min="0" class="form-input le-debit" style="text-align:right" value="' + (r.debit || '') + '"></td>' +
          '<td><input type="number" step="0.01" min="0" class="form-input le-credit" style="text-align:right" value="' + (r.credit || '') + '"></td>' +
          '<td><input type="text" class="form-input le-memo" value="' + esc(r.memo || '') + '"></td>' +
          '<td><button type="button" class="icon-btn le-del" title="Remove" style="color:var(--danger)">&times;</button></td></tr>').join('') +
        '</tbody><tfoot><tr style="font-weight:700"><td>Totals</td><td style="text-align:right" class="le-td">' + money(td) + '</td><td style="text-align:right" class="le-tc">' + money(tc) + '</td>' +
        '<td colspan="2" class="le-diff" style="color:' + (Math.abs(diff) < 0.005 ? '#059669' : '#dc2626') + '">' + (Math.abs(diff) < 0.005 ? 'Balanced' : 'Out by ' + money(Math.abs(diff))) + '</td></tr></tfoot></table>' +
        '<button type="button" class="btn btn-secondary btn-sm le-add" style="margin-top:.5rem">+ Add line</button>';
      el.querySelectorAll('tbody tr').forEach(tr => {
        const i = +tr.dataset.i;
        tr.querySelector('.le-acct').addEventListener('change', e => { rows[i].account_id = e.target.value; });
        tr.querySelector('.le-debit').addEventListener('change', e => { rows[i].debit = e.target.value; if (Number(e.target.value) > 0) rows[i].credit = ''; render(); });
        tr.querySelector('.le-credit').addEventListener('change', e => { rows[i].credit = e.target.value; if (Number(e.target.value) > 0) rows[i].debit = ''; render(); });
        tr.querySelector('.le-memo').addEventListener('change', e => { rows[i].memo = e.target.value; });
        tr.querySelector('.le-del').addEventListener('click', () => { rows.splice(i, 1); render(); });
      });
      el.querySelector('.le-add').addEventListener('click', () => { rows.push({ account_id: '', debit: '', credit: '', memo: '' }); render(); });
    }
    function reset() { rows = [{ account_id: '', debit: '', credit: '', memo: '' }, { account_id: '', debit: '', credit: '', memo: '' }]; render(); }
    reset();
    return {
      reset,
      setLines(l) { rows = l.map(x => ({ account_id: x.account_id, debit: Number(x.debit) || '', credit: Number(x.credit) || '', memo: x.memo || '' })); render(); },
      getLines() { return rows.filter(r => r.account_id && (Number(r.debit) > 0 || Number(r.credit) > 0)).map(r => ({ account_id: r.account_id, debit: Number(r.debit) || 0, credit: Number(r.credit) || 0, memo: r.memo || null })); },
    };
  }

  /** Simple tab switcher: buttons with [data-tab] toggle panels #tab-<name>. onShow(name) fires on change. */
  function tabs(onShow) {
    document.querySelectorAll('.acc-tab').forEach(btn => btn.addEventListener('click', () => {
      document.querySelectorAll('.acc-tab').forEach(b => b.classList.remove('active'));
      document.querySelectorAll('.acc-panel').forEach(p => p.classList.remove('active'));
      btn.classList.add('active');
      $('tab-' + btn.dataset.tab).classList.add('active');
      try { localStorage.setItem('synccu-acc-tab-' + location.pathname, btn.dataset.tab); } catch (e) {}
      if (onShow) onShow(btn.dataset.tab);
    }));
    let saved = null;
    try { saved = localStorage.getItem('synccu-acc-tab-' + location.pathname); } catch (e) {}
    const first = (saved && document.querySelector('.acc-tab[data-tab="' + saved + '"]')) || document.querySelector('.acc-tab');
    if (first) first.click();
  }

  function openModal(id) { $(id).classList.add('active'); }
  function closeModal(id) { $(id).classList.remove('active'); }
  document.addEventListener('click', e => {
    const c = e.target.closest('[data-close]');
    if (c) closeModal(c.dataset.close);
    if (e.target.classList && e.target.classList.contains('modal-overlay')) e.target.classList.remove('active');
  });

  async function downloadCsv(path, filename) {
    try {
      const resp = await apiFetch(BASE + path);
      if (!resp.ok) { alert('Export failed'); return; }
      const blob = await resp.blob();
      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url; a.download = filename;
      document.body.appendChild(a); a.click(); a.remove();
      URL.revokeObjectURL(url);
    } catch (e) { alert('Export error: ' + e.message); }
  }

  return { api, act, money, esc, today, monthStart, $, loadAccounts, loadLocations, getAccounts, getLocations, accountOptions, locationOptions,
           lineEditor, tabs, openModal, closeModal, downloadCsv, TYPE_LABELS };
})();
