/**
 * DocuNest - GIS helpers (Leaflet)
 * Shared by the GIS page and aid coverage reports.
 * Works offline: if OpenStreetMap tiles can't load, the map keeps working
 * on a plain background and shows a notice.
 */
(function (g) {
  'use strict';
  const esc = s => String(s ?? '').replace(/[&<>"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;'}[c]));

  function baseMap(elId, center) {
    const map = L.map(elId, { zoomControl: true, attributionControl: true }).setView([center.lat, center.lng], center.zoom || 15);
    const tiles = L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
      maxZoom: 19, attribution: '&copy; OpenStreetMap contributors'
    }).addTo(map);
    // Satellite imagery: street data is sparse in rural barangays, so homes, roads and
    // rivers on the imagery are the reliable guide when placing puroks
    const satellite = L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/tile/{z}/{y}/{x}', {
      maxZoom: 19, attribution: 'Imagery &copy; Esri, Maxar, Earthstar Geographics'
    });
    L.control.layers({ 'Map': tiles, 'Satellite': satellite }, null, { position: 'topright', collapsed: false }).addTo(map);
    let errors = 0, loaded = 0, shown = false;
    tiles.on('tileload', () => { loaded++; });
    tiles.on('tileerror', () => {
      errors++;
      if (!shown && errors >= 4 && loaded === 0) {
        shown = true;
        map.getContainer().classList.add('gis-offline');
        const n = L.control({ position: 'bottomleft' });
        n.onAdd = () => { const d = L.DomUtil.create('div', 'gis-offline-note'); d.innerHTML = '<i class="fas fa-wifi"></i> Offline: base map unavailable. Data layers still work.'; return d; };
        n.addTo(map);
      }
    });
    return map;
  }

  /**
   * Give puroks without saved coordinates a provisional position on a ring
   * around the map center, flagged as approximate.
   */
  function placePuroks(puroks, center) {
    const missing = puroks.filter(p => !p.lat || !p.lng);
    missing.forEach((p, i) => {
      const a = (2 * Math.PI * i) / Math.max(missing.length, 1);
      p.lat = center.lat + 0.0055 * Math.sin(a);
      p.lng = center.lng + 0.0065 * Math.cos(a);
      p.approx = true;
    });
    puroks.forEach(p => { p.lat = parseFloat(p.lat); p.lng = parseFloat(p.lng); });
    return puroks;
  }

  /** Red (0%) → amber (50%) → green (100%) */
  function pctColor(pct) {
    const h = Math.round(Math.max(0, Math.min(100, pct)) * 1.2);
    return `hsl(${h}, 72%, 42%)`;
  }

  /** Sequential blue scale for densities (0..1) */
  function densityColor(t) {
    const stops = ['#DBE4F7', '#A9BCE8', '#6F8ED6', '#2F52B8', '#1E3A8A'];
    return stops[Math.min(stops.length - 1, Math.floor(t * stops.length))];
  }

  function label(map, p, text) {
    return L.marker([p.lat, p.lng], { icon: L.divIcon({ className: 'gis-label', html: esc(text), iconSize: null }), interactive: false }).addTo(map);
  }

  function coverageMap(elId, cov, center) {
    const map = baseMap(elId, center);
    const pts = placePuroks(cov.map(c => Object.assign({}, c)), center);
    const max = Math.max(1, ...pts.map(p => p.eligible));
    const group = L.featureGroup().addTo(map);
    pts.forEach(p => {
      L.circle([p.lat, p.lng], {
        radius: 60 + 220 * Math.sqrt(p.eligible / max), color: pctColor(p.pct), weight: 2, fillColor: pctColor(p.pct), fillOpacity: .45,
        dashArray: p.approx ? '6 5' : null
      }).bindPopup(`<b>${esc(p.name)}</b><br>${p.served} of ${p.eligible} served (${p.pct}%)${p.approx ? '<br><i>Approximate location</i>' : ''}`).addTo(group);
      label(map, p, `${p.name} · ${p.pct}%`);
    });
    if (pts.length) map.fitBounds(group.getBounds().pad(0.25));
    return map;
  }

  g.DocuNestGIS = { baseMap, placePuroks, pctColor, densityColor, coverageMap, label, esc };
})(window);
