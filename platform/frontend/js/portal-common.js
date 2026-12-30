// SyncCU member portal - shared behaviour for every portal page.
// Shows the credit union's own name, logo and colours, so each one has its own portal.

(function () {
  const KEY = 'synccu-portal-branding';

  function apply(b) {
    if (!b || !b.name) return;
    document.querySelectorAll('.portal-logo-text').forEach(el => { el.textContent = b.name; });
    if (b.logo_url) {
      document.querySelectorAll('.portal-logo').forEach(logo => {
        if (logo.querySelector('img')) return;
        const img = document.createElement('img');
        img.src = b.logo_url; img.alt = b.name; img.style.cssText = 'max-height:34px;max-width:150px';
        const svg = logo.querySelector('svg');
        if (svg) svg.replaceWith(img);
        const text = logo.querySelector('.portal-logo-text');
        if (text) text.style.display = 'none';
      });
    }
    const root = document.documentElement.style;
    if (b.primary_color) { root.setProperty('--primary', b.primary_color); root.setProperty('--text-link', b.primary_color); }
    if (b.secondary_color) { root.setProperty('--primary-hover', b.secondary_color); }
    if (document.title.indexOf('SyncCU') !== -1) document.title = document.title.replace('SyncCU', b.name);
  }

  // Cached copy first so the name does not flicker, then the current one
  try { apply(JSON.parse(localStorage.getItem(KEY) || 'null')); } catch (e) {}

  const token = localStorage.getItem('synccu-token');
  if (!token) return;
  fetch('/api/v1/auth/branding', { headers: { Authorization: 'Bearer ' + token } })
    .then(r => (r.ok ? r.json() : null))
    .then(j => {
      const b = j && j.data;
      if (!b) return;
      try { localStorage.setItem(KEY, JSON.stringify(b)); } catch (e) {}
      apply(b);
    })
    .catch(() => {});
})();
