/* Kenya Voter Explorer: progressive enhancement on top of server-rendered pages.
 * Pages work without this file; it adds charts, the map, auto-submitting filters,
 * the mobile menu and image downloads for share graphics. No inline scripts (strict CSP). */
(function () {
  'use strict';

  const NF = new Intl.NumberFormat('en-KE');
  const fmtNum = (n) => (n === null || n === undefined ? '–' : NF.format(Math.round(n)));
  const fmtPct = (r, d = 1) => (r === null || r === undefined ? '–' : (r * 100).toFixed(d) + '%');
  const fmtCompact = (n) => {
    if (n === null || n === undefined) return '–';
    if (n >= 1e6) return (n / 1e6).toFixed(n >= 1e7 ? 1 : 2).replace(/\.?0+$/, '') + 'M';
    if (n >= 1e3) return (n / 1e3).toFixed(0) + 'K';
    return String(n);
  };
  const isShare = (m) => m === 'youth_share' || m === 'female_share';
  const fmtMetric = (m, v) => (isShare(m) ? fmtPct(v) : fmtNum(v));
  const COLORS = { navy: '#0b1f44', blue: '#1d55d4', blue2: '#5a8af2', gold: '#f2bd36', pink: '#ec4899', purple: '#6d3ad6', grey: '#94a3b8', green: '#16a34a' };
  const SCALE = ['#dbe7ff', '#a9c4fb', '#6f9bf1', '#2f68e6', '#163f9e'];

  const loaded = {};
  function loadScript(src) {
    if (!loaded[src]) {
      loaded[src] = new Promise((resolve, reject) => {
        const s = document.createElement('script');
        s.src = src; s.onload = resolve; s.onerror = reject;
        document.head.appendChild(s);
      });
    }
    return loaded[src];
  }
  function loadCss(href) {
    if (!loaded[href]) {
      loaded[href] = new Promise((resolve) => {
        const have = document.querySelector('link[href="' + href + '"]');
        if (have) { resolve(); return; }
        const l = document.createElement('link'); l.rel = 'stylesheet'; l.href = href;
        l.onload = resolve; l.onerror = resolve; // draw anyway: the map works unstyled
        document.head.appendChild(l);
      });
    }
    return loaded[href];
  }
  const asset = (p) => (document.querySelector('meta[name="asset-base"]')?.content || '/assets/') + p;

  // ---- navigation chrome -------------------------------------------------------------------
  function syncNav() {
    const cur = document.querySelector('[data-nav-current]')?.dataset.navCurrent || '';
    document.querySelectorAll('[data-nav]').forEach((a) => {
      const on = a.dataset.nav === cur;
      a.classList.toggle('is-active', on);
      if (on) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
    });
    closeSidebar();
  }
  function closeSidebar() {
    document.getElementById('sidebar')?.classList.add('-translate-x-full');
    document.getElementById('sidebar-backdrop')?.classList.add('hidden');
  }
  document.addEventListener('click', (e) => {
    if (e.target.closest('[data-toggle-sidebar]')) {
      document.getElementById('sidebar')?.classList.toggle('-translate-x-full');
      document.getElementById('sidebar-backdrop')?.classList.toggle('hidden');
      return;
    }
    if (e.target.id === 'sidebar-backdrop') closeSidebar();
    document.querySelectorAll('details[data-dropdown][open]').forEach((d) => { if (!d.contains(e.target)) d.removeAttribute('open'); });
    if (!e.target.closest('#search-results') && !e.target.closest('#q')) {
      const r = document.getElementById('search-results'); if (r) r.innerHTML = '';
    }
    const copy = e.target.closest('[data-copy]');
    if (copy) {
      const src = document.querySelector(copy.dataset.copy);
      if (src && navigator.clipboard) {
        navigator.clipboard.writeText(src.value || src.textContent).then(() => {
          const t = copy.textContent; copy.textContent = 'Copied'; setTimeout(() => { copy.textContent = t; }, 1500);
        });
      }
    }
    if (e.target.closest('[data-print]')) window.print();
    const dl = e.target.closest('[data-download-card]');
    if (dl) downloadCard(dl);
  });
  document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { const r = document.getElementById('search-results'); if (r) r.innerHTML = ''; closeSidebar(); }
  });

  // Filters: forms marked data-autosubmit submit themselves when a field changes.
  document.addEventListener('change', (e) => {
    const form = e.target.closest('form[data-autosubmit]');
    if (form && !e.target.matches('[data-no-autosubmit]')) {
      if (form.requestSubmit) form.requestSubmit(); else form.submit();
    }
  });

  // ---- charts ------------------------------------------------------------------------------
  const charts = new WeakMap();
  const centerText = {
    id: 'centerText',
    afterDraw(chart, args, opts) {
      if (!opts || !opts.text) return;
      const { ctx, chartArea: a } = chart;
      const x = (a.left + a.right) / 2; const y = (a.top + a.bottom) / 2;
      ctx.save(); ctx.textAlign = 'center'; ctx.fillStyle = COLORS.navy;
      ctx.font = '800 ' + Math.round(a.height / 7) + 'px Inter, system-ui, sans-serif';
      ctx.fillText(opts.text, x, y + (opts.sub ? 0 : a.height / 20));
      if (opts.sub) { ctx.font = '500 ' + Math.round(a.height / 14) + 'px Inter, system-ui, sans-serif'; ctx.fillStyle = '#475569'; ctx.fillText(opts.sub, x, y + a.height / 9); }
      ctx.restore();
    },
  };
  const valueLabels = {
    id: 'valueLabels',
    afterDatasetsDraw(chart, args, opts) {
      if (!opts || !opts.enabled) return;
      const { ctx } = chart;
      ctx.save(); ctx.font = '600 11px Inter, system-ui, sans-serif'; ctx.fillStyle = COLORS.navy; ctx.textAlign = 'center';
      chart.data.datasets.forEach((ds, i) => {
        const meta = chart.getDatasetMeta(i);
        if (meta.hidden) return;
        meta.data.forEach((bar, j) => {
          const v = ds.data[j]; if (v === null || v === undefined) return;
          const label = opts.format === 'pct' ? fmtPct(v) : opts.format === 'compact' ? fmtCompact(v) : fmtNum(v);
          if (chart.options.indexAxis === 'y') { ctx.textAlign = 'left'; ctx.fillText(label, bar.x + 4, bar.y + 4); }
          else ctx.fillText(label, bar.x, bar.y - 5);
        });
      });
      ctx.restore();
    },
  };

  function buildChart(el) {
    if (!window.Chart || charts.has(el)) return;
    const spec = JSON.parse(el.dataset.chart);
    const canvas = document.createElement('canvas');
    canvas.setAttribute('role', 'img');
    canvas.setAttribute('aria-label', el.getAttribute('aria-label') || 'Chart');
    el.appendChild(canvas);
    const fmt = spec.format || 'num';
    const tick = (v) => (fmt === 'pct' ? (v * 100).toFixed(0) + '%' : fmtCompact(v));
    const base = {
      responsive: true, maintainAspectRatio: false, animation: { duration: 400 },
      plugins: {
        legend: { display: !!spec.legend, position: spec.legendPosition || 'top', labels: { usePointStyle: true, boxWidth: 8, font: { family: 'Inter, system-ui', size: 12 } } },
        tooltip: { callbacks: { label: (c) => (c.dataset.label ? c.dataset.label + ': ' : (c.label ? c.label + ': ' : '')) + (fmt === 'pct' ? fmtPct(c.raw) : fmtNum(c.raw)) } },
        valueLabels: { enabled: !!spec.valueLabels, format: spec.valueFormat || fmt },
        centerText: spec.center ? { text: spec.center, sub: spec.centerSub } : {},
      },
    };
    let config;
    if (spec.type === 'doughnut') {
      config = { type: 'doughnut', data: { labels: spec.labels, datasets: [{ data: spec.data, backgroundColor: spec.colors, borderWidth: 0 }] },
        options: { ...base, cutout: '62%' }, plugins: [centerText] };
      config.options.plugins.tooltip.callbacks.label = (c) => {
        const total = c.dataset.data.reduce((a, b) => a + b, 0);
        return c.label + ': ' + fmtNum(c.raw) + ' (' + fmtPct(c.raw / total) + ')';
      };
    } else if (spec.type === 'line') {
      config = { type: 'line', data: { labels: spec.labels, datasets: spec.datasets.map((d) => ({ borderColor: COLORS.blue, backgroundColor: 'rgba(29,85,212,.08)', fill: true, tension: 0.25, pointRadius: 4, pointBackgroundColor: COLORS.blue, ...d })) },
        options: { ...base, scales: { y: { beginAtZero: true, ticks: { callback: tick }, grid: { color: '#eef2f7' } }, x: { grid: { display: false } } } } };
    } else {
      config = { type: 'bar', data: { labels: spec.labels, datasets: spec.datasets.map((d) => ({ borderRadius: 4, maxBarThickness: 46, ...d })) },
        options: { ...base, indexAxis: spec.horizontal ? 'y' : 'x', layout: { padding: { top: spec.valueLabels ? 16 : 0, right: spec.horizontal ? 50 : 0 } },
          scales: { [spec.horizontal ? 'x' : 'y']: { beginAtZero: true, ticks: { callback: tick }, grid: { color: '#eef2f7' }, max: spec.max },
            [spec.horizontal ? 'y' : 'x']: { grid: { display: false }, stacked: !!spec.stacked } } },
        plugins: [valueLabels] };
      if (spec.stacked) config.options.scales[spec.horizontal ? 'x' : 'y'].stacked = true;
    }
    charts.set(el, new window.Chart(canvas, config));
  }
  function initCharts(root) { root.querySelectorAll('[data-chart]').forEach(buildChart); }
  function destroyCharts(root) {
    root.querySelectorAll('[data-chart]').forEach((el) => { const c = charts.get(el); if (c) { c.destroy(); charts.delete(el); } });
  }

  // ---- map ---------------------------------------------------------------------------------
  const geoCache = {};
  const getJson = (url) => (geoCache[url] ||= fetch(url, { headers: { Accept: 'application/json' } }).then((r) => { if (!r.ok) throw new Error(url + ' ' + r.status); return r.json(); }));

  function initMaps(root) {
    const maps = root.querySelectorAll('[data-map]');
    if (!maps.length) return;
    maps.forEach((el) => { if (!el._kve) el.classList.add('is-loading'); });
    // Leaflet measures its container on start, so its stylesheet must be in place first.
    Promise.all([loadCss(asset('vendor/leaflet/leaflet.css')), loadScript(asset('vendor/leaflet/leaflet.js'))])
      .then(() => maps.forEach(setupMap))
      .catch(() => maps.forEach((el) => { el.classList.remove('is-loading'); el.innerHTML = '<p class="muted p-4">The map could not be loaded. The tables on this page hold the same figures.</p>'; }));
  }

  function setupMap(el) {
    if (el._kve) return;
    const L = window.L;
    const st = {
      level: el.dataset.level || 'county',
      metric: el.dataset.metric || 'total',
      county: el.dataset.county || '',
      focus: el.dataset.focus || '',
      snapshot: el.dataset.snapshot || '',
      panel: el.dataset.panel ? document.querySelector(el.dataset.panel) : null,
      legend: el.dataset.legend ? document.querySelector(el.dataset.legend) : null,
      fixed: el.dataset.fixedLevel === '1',
      layer: null,
      selected: null,
    };
    const map = L.map(el, { zoomSnap: 0.25, scrollWheelZoom: false, attributionControl: true, preferCanvas: true });
    map.attributionControl.setPrefix(false).addAttribution('Boundaries: <a href="https://www.geoboundaries.org" target="_blank" rel="noopener">geoBoundaries</a>');
    el._kve = { map, st };
    // Keep the shapes filling the box when the layout changes (sidebar, rotation, resize).
    if (window.ResizeObserver) {
      let t;
      new ResizeObserver(() => { clearTimeout(t); t = setTimeout(() => { map.invalidateSize(); if (st.layer && !st.zoomed) fit(); }, 120); }).observe(el);
    }
    // A zoom the reader made is kept on resize; only our own fitting is redone.
    map.on('zoomstart', () => { if (!st.fitting) st.zoomed = true; });
    function fit() {
      st.fitting = true;
      map.fitBounds(st.layer.getBounds(), { padding: [12, 12], animate: false });
      setTimeout(() => { st.fitting = false; }, 300);
    }
    const controls = el.closest('[data-map-scope]') || document;

    function geoUrl() {
      if (st.level === 'county') return '/geo/counties.geojson';
      if (st.level === 'constituency') return '/geo/constituencies.geojson';
      return '/geo/wards/' + (st.county || '047') + '.geojson';
    }
    function valuesUrl() {
      const q = new URLSearchParams({ level: st.level, metric: st.metric });
      if (st.level === 'ward') q.set('county_id', st.county || '047');
      if (st.snapshot) q.set('snapshot', st.snapshot);
      return '/api/v1/map?' + q.toString();
    }
    function colour(v, breaks) {
      if (v === null || v === undefined) return '#e2e8f0';
      let i = 0; while (i < breaks.length && v > breaks[i]) i++;
      return SCALE[Math.min(i, SCALE.length - 1)];
    }
    function legend(breaks, available) {
      if (!st.legend) return;
      if (!available) { st.legend.innerHTML = '<p class="muted">This snapshot has no breakdown for this measure.</p>'; return; }
      const f = (v) => fmtMetric(st.metric, v);
      const rows = [];
      for (let i = SCALE.length - 1; i >= 0; i--) {
        const lo = breaks[i - 1]; const hi = breaks[i];
        const label = i === 0 ? '≤ ' + f(hi) : i === SCALE.length - 1 ? '> ' + f(lo) : f(lo) + ' – ' + f(hi);
        rows.push('<li class="flex items-center gap-2"><span class="legend-swatch" style="background:' + SCALE[i] + '"></span>' + label + '</li>');
      }
      rows.push('<li class="flex items-center gap-2"><span class="legend-swatch" style="background:#e2e8f0"></span>No figure</li>');
      st.legend.innerHTML = '<ul class="space-y-1 text-xs text-slate-700">' + rows.join('') + '</ul>';
    }
    function loadPanel(level, code) {
      if (!st.panel || !code) return;
      const q = new URLSearchParams({ level, code });
      if (st.snapshot) q.set('snapshot', st.snapshot);
      st.panel.classList.add('is-loading');
      fetch('/partials/area-panel?' + q.toString(), { headers: { 'HX-Request': 'true' } })
        .then((r) => (r.ok ? r.text() : Promise.reject(r.status)))
        .then((html) => { st.panel.innerHTML = html; if (window.htmx) window.htmx.process(st.panel); initCharts(st.panel); })
        .catch(() => { st.panel.innerHTML = '<p class="muted p-4">Could not load this area.</p>'; })
        .finally(() => st.panel.classList.remove('is-loading'));
    }
    function draw() {
      el.classList.add('is-loading');
      Promise.all([getJson(geoUrl()), fetch(valuesUrl()).then((r) => r.json())]).then(([geo, vals]) => {
        const data = vals.data || { values: {}, breaks: [], available: false };
        if (st.layer) map.removeLayer(st.layer);
        st.selected = null;
        const style = (f) => ({ fillColor: colour(data.values[f.properties.code], data.breaks), fillOpacity: 0.9, color: '#ffffff', weight: st.level === 'county' ? 1.2 : 0.6 });
        st.layer = L.geoJSON(geo, {
          style,
          onEachFeature: (f, layer) => {
            const v = data.values[f.properties.code];
            layer.bindTooltip('<strong>' + f.properties.name + '</strong><br>' + fmtMetric(st.metric, v), { sticky: true, direction: 'top' });
            layer.on('click', () => select(f.properties.code, layer));
            layer.on('mouseover', () => layer.setStyle({ weight: 2.5, color: COLORS.gold }));
            layer.on('mouseout', () => { if (st.selected !== layer) st.layer.resetStyle(layer); });
          },
        }).addTo(map);
        legend(data.breaks, data.available);
        map.invalidateSize();
        st.zoomed = false;
        fit();
        if (st.focus) {
          st.layer.eachLayer((l) => { if (l.feature.properties.code === st.focus) { highlight(l); } });
        }
      }).catch(() => { el.innerHTML = '<p class="muted p-4">The map could not be loaded.</p>'; })
        .finally(() => el.classList.remove('is-loading'));
    }
    function highlight(layer) {
      if (st.selected) st.layer.resetStyle(st.selected);
      st.selected = layer;
      layer.setStyle({ weight: 3, color: COLORS.gold });
      layer.bringToFront();
    }
    function select(code, layer) {
      highlight(layer);
      if (st.level === 'county') st.county = code;
      loadPanel(st.level, code);
      const pick = controls.querySelector('[data-map-county]');
      if (pick && st.level === 'county') pick.value = code;
    }
    controls.querySelectorAll('[data-map-level]').forEach((b) => b.addEventListener('click', (e) => {
      e.preventDefault();
      st.level = b.dataset.mapLevel;
      controls.querySelectorAll('[data-map-level]').forEach((x) => x.classList.toggle('is-active', x === b));
      draw();
    }));
    controls.querySelectorAll('[data-map-metric]').forEach((s) => s.addEventListener('change', () => { st.metric = s.value; draw(); }));
    controls.addEventListener('change', (e) => {
      const pick = e.target.closest('[data-map-county]');
      if (!pick) return;
      st.county = pick.value;
      loadPanel('county', pick.value);
      if (st.level === 'ward') draw();
      else if (st.layer) st.layer.eachLayer((l) => { if (l.feature.properties.code === pick.value) { highlight(l); if (st.level === 'county') map.fitBounds(l.getBounds(), { maxZoom: 8 }); } });
    });
    draw();
  }

  // ---- share graphics ----------------------------------------------------------------------
  function fitShareCards(root) {
    root.querySelectorAll('[data-share-stage]').forEach((stage) => {
      const card = stage.querySelector('[data-share-card]');
      if (!card) return;
      const w = parseInt(card.dataset.w, 10); const h = parseInt(card.dataset.h, 10);
      const scale = Math.min(stage.clientWidth / w, 1);
      card.style.transform = 'scale(' + scale + ')';
      stage.style.height = Math.round(h * scale) + 'px';
    });
  }
  window.addEventListener('resize', () => fitShareCards(document));

  function downloadCard(btn) {
    const card = document.querySelector(btn.dataset.downloadCard);
    if (!card) return;
    const w = parseInt(card.dataset.w, 10); const h = parseInt(card.dataset.h, 10);
    const label = btn.innerHTML; btn.disabled = true; btn.textContent = 'Preparing…';
    loadScript(asset('vendor/html-to-image.js'))
      .then(() => window.htmlToImage.toPng(card, { width: w, height: h, pixelRatio: 1, cacheBust: true, style: { transform: 'none', left: '0', top: '0' } }))
      .then((url) => { const a = document.createElement('a'); a.href = url; a.download = card.dataset.filename || 'kenya-voter-explorer.png'; document.body.appendChild(a); a.click(); a.remove(); })
      .catch(() => alert('Sorry, the image could not be created in this browser.'))
      .finally(() => { btn.disabled = false; btn.innerHTML = label; });
  }

  // ---- filter a long list as you type -------------------------------------------------------
  document.addEventListener('input', (e) => {
    const box = e.target.closest('[data-filter]');
    if (!box) return;
    const list = document.querySelector(box.dataset.filter);
    if (!list) return;
    const q = box.value.trim().toLowerCase();
    let shown = 0;
    list.querySelectorAll('[data-filter-item]').forEach((it) => {
      const hit = !q || it.textContent.toLowerCase().includes(q);
      it.hidden = !hit; if (hit) shown++;
    });
    const empty = list.querySelector('[data-filter-empty]');
    if (empty) empty.classList.toggle('hidden', shown > 0);
  });

  // ---- warn before uploading a file the server will refuse --------------------------------------
  document.addEventListener('change', (e) => {
    const input = e.target.closest('input[type=file][data-max-bytes]');
    if (!input || !input.files || !input.files[0]) return;
    const max = Number(input.dataset.maxBytes);
    const big = max > 0 && input.files[0].size > max;
    input.setCustomValidity(big ? `This file is ${(input.files[0].size / 1048576).toFixed(1)} MB and this server accepts up to ${(max / 1048576).toFixed(1)} MB. Use IEBC's text or CSV version.` : '');
    if (big) input.reportValidity();
  });

  // ---- lifecycle ---------------------------------------------------------------------------
  function init(root) { initCharts(root); initMaps(root); fitShareCards(root); }
  document.addEventListener('DOMContentLoaded', () => { init(document); syncNav(); });
  document.addEventListener('htmx:load', (e) => init(e.detail.elt));
  document.addEventListener('htmx:beforeCleanupElement', (e) => { if (e.detail.elt.querySelectorAll) destroyCharts(e.detail.elt); });
  document.addEventListener('htmx:afterSettle', () => { syncNav(); fitShareCards(document); });
  document.addEventListener('htmx:responseError', (e) => {
    const t = document.getElementById(e.detail.target?.id);
    if (t && t.id !== 'page') t.innerHTML = '<p class="alert-error">That did not load. Please try again.</p>';
  });
})();
