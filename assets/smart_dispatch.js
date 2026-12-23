/* Splynx Ticket Map Dashboard - Smart Dispatch engine, routing, drag-reorder & suggestions panel */

function kmBetween(a, b) {
    const R = 6371.0088;
    const toRad = d => d * Math.PI / 180;
    const dLat = toRad((+b.lat) - (+a.lat));
    const dLng = toRad((+b.lng) - (+a.lng));
    const s = Math.sin(dLat / 2) ** 2 +
        Math.cos(toRad(+a.lat)) * Math.cos(toRad(+b.lat)) * Math.sin(dLng / 2) ** 2;
    return 2 * R * Math.asin(Math.min(1, Math.sqrt(s)));
}

function getDispatchOrigin() {
    return customOrigin || WORK_DEFAULT;
}

function loadCustomOrigin() {
    try {
        const raw = localStorage.getItem('dispatchStartOrigin');
        if (raw) {
            const parsed = JSON.parse(raw);
            if (parsed && parsed.source === 'custom' && Number.isFinite(+parsed.lat) && Number.isFinite(+parsed.lng)) {
                customOrigin = { lat: +parsed.lat, lng: +parsed.lng, label: String(parsed.label || 'Custom Start') };
            }
        }
    } catch (e) {
        customOrigin = null;
    }
    updateOriginUi();
}

function loadSuggestPrefs() {
    try {
        const raw = localStorage.getItem('suggestPrefs');
        if (!raw) return;
        const p = JSON.parse(raw);
        if (!p || typeof p !== 'object') return;
        if (typeof p.returnToWork === 'boolean') document.getElementById('returnToWorkToggle').checked = p.returnToWork;
        if (p.farWeight !== undefined) document.getElementById('farWeightSelect').value = String(p.farWeight);
        if (p.maxDetour !== undefined) document.getElementById('recommendMaxDetour').value = String(p.maxDetour);
        if (p.scope !== undefined) document.getElementById('recommendScope').value = String(p.scope);
    } catch (e) {
        localStorage.removeItem('suggestPrefs');
    }
}

function saveSuggestPrefs() {
    localStorage.setItem('suggestPrefs', JSON.stringify({
        returnToWork: document.getElementById('returnToWorkToggle').checked,
        farWeight: document.getElementById('farWeightSelect').value,
        maxDetour: document.getElementById('recommendMaxDetour').value,
        scope: document.getElementById('recommendScope').value
    }));
}

function updateOriginUi() {
    const origin = getDispatchOrigin();
    const lbl = document.getElementById('dispatchStartLabel');
    const resetBtn = document.getElementById('resetStartBtn');
    if (lbl) lbl.textContent = `${origin.label} (${(+origin.lat).toFixed(4)}, ${(+origin.lng).toFixed(4)})`;
    if (resetBtn) resetBtn.classList.toggle('hidden', !customOrigin);
}

function setCustomOrigin(lat, lng, label) {
    if (!Number.isFinite(+lat) || !Number.isFinite(+lng)) return;
    customOrigin = { lat: +lat, lng: +lng, label: String(label || 'Custom Start') };
    localStorage.setItem('dispatchStartOrigin', JSON.stringify({ ...customOrigin, source: 'custom' }));
    updateOriginUi();
    recalcSuggestions();
}

function resetDispatchOrigin() {
    customOrigin = null;
    localStorage.removeItem('dispatchStartOrigin');
    updateOriginUi();
    recalcSuggestions();
}

function toggleStartEditor() {
    const row = document.getElementById('startEditorRow');
    if (row) row.classList.toggle('hidden');
}

let recommendHiddenForPick = false;

function toggleRecommendOptions() {
    const panel = document.getElementById('recommendPanel');
    if (panel) panel.classList.toggle('options-open');
}

function onMobileOriginChange(val) {
    const sel = document.getElementById('mobileOriginSelect');
    if (!val) return;
    if (sel) sel.value = '';
    if (val === 'nearme') {
        useCurrentLocationForDispatch();
    } else if (val === 'work') {
        resetDispatchOrigin();
    } else if (val === 'pick') {
        togglePickOriginMode();
    } else if (val === 'search') {
        useSearchAsOrigin();
    } else if (val === 'custom') {
        const row = document.getElementById('startEditorRow');
        if (row) {
            row.classList.remove('hidden');
            const inp = document.getElementById('customStartInput');
            if (inp) setTimeout(() => inp.focus(), 50);
        }
    }
}

function showMapPickBanner() {
    const container = document.getElementById('mapContainer');
    if (!container || document.getElementById('mapPickBanner')) return;
    const banner = document.createElement('div');
    banner.id = 'mapPickBanner';
    banner.className = 'map-pick-banner no-print';
    banner.innerHTML = '<span>Tap map to set start point</span><button type="button" onclick="cancelPickOriginMode()">Cancel</button>';
    container.appendChild(banner);
}

function hideMapPickBanner() {
    const banner = document.getElementById('mapPickBanner');
    if (banner) banner.remove();
}

function cancelPickOriginMode() {
    if (pickOriginListener) {
        google.maps.event.removeListener(pickOriginListener);
        pickOriginListener = null;
    }
    if (map) map.setOptions({ draggableCursor: null });
    hideMapPickBanner();
    if (recommendHiddenForPick) {
        recommendHiddenForPick = false;
        const panel = document.getElementById('recommendPanel');
        if (panel) {
            panel.classList.remove('hidden');
            syncRecommendBtnLabel(true);
        }
    }
    const btn = document.getElementById('pickOriginBtn');
    if (btn) {
        btn.textContent = 'Pick on map';
        btn.classList.remove('bg-emerald-600', 'text-white');
        btn.classList.add('text-emerald-700');
    }
}

function togglePickOriginMode() {
    if (!map) return;
    if (pickOriginListener) {
        cancelPickOriginMode();
        return;
    }
    const btn = document.getElementById('pickOriginBtn');
    if (btn) {
        btn.textContent = 'Click map...';
        btn.classList.remove('text-emerald-700');
        btn.classList.add('bg-emerald-600', 'text-white');
    }
    // On mobile, temporarily hide the bottom-docked panel so the full map is tappable
    if (isMobileViewport()) {
        const panel = document.getElementById('recommendPanel');
        if (panel && !panel.classList.contains('hidden')) {
            panel.classList.add('hidden');
            recommendHiddenForPick = true;
        }
        const filterPanel = document.getElementById('filterPanel');
        const listPanel = document.getElementById('listPanel');
        if (filterPanel) filterPanel.classList.add('panel-collapsed');
        if (listPanel) listPanel.classList.add('panel-collapsed');
    }
    showMapPickBanner();
    map.setOptions({ draggableCursor: 'crosshair' });
    pickOriginListener = map.addListener('click', (e) => {
        if (!e || !e.latLng) return;
        const lat = typeof e.latLng.lat === 'function' ? e.latLng.lat() : +e.latLng.lat;
        const lng = typeof e.latLng.lng === 'function' ? e.latLng.lng() : +e.latLng.lng;
        cancelPickOriginMode();
        setCustomOrigin(lat, lng, 'Map Pin');
    });
}

function useCurrentLocationForDispatch() {
    const btn = document.getElementById('nearMeOriginBtn');
    if (btn) btn.disabled = true;
    getCurrentUserLocation(
        (loc) => {
            if (btn) btn.disabled = false;
            if (map) {
                placeUserLocationMarker(loc);
                map.panTo({ lat: loc.lat, lng: loc.lng });
                if (map.getZoom() < 12) map.setZoom(12);
            }
            if (isMobileViewport()) {
                const filterPanel = document.getElementById('filterPanel');
                const listPanel = document.getElementById('listPanel');
                const header = document.getElementById('appHeader');
                if (filterPanel) filterPanel.classList.add('panel-collapsed');
                if (listPanel) listPanel.classList.add('panel-collapsed');
                if (header) header.classList.remove('mobile-menu-open');
            }
            setCustomOrigin(loc.lat, loc.lng, 'My Location');
            const panel = document.getElementById('recommendPanel');
            if (panel && panel.classList.contains('hidden')) {
                openRecommendPanel();
            } else {
                recalcSuggestions();
            }
        },
        (msg) => {
            if (btn) btn.disabled = false;
            alert(msg);
        }
    );
}

function useSearchAsOrigin() {
    if (!searchMarker) {
        alert('Search for an address or coordinates in the top map search bar first.');
        return;
    }
    const pos = searchMarker._pos || (typeof searchMarker.getPosition === 'function' ? searchMarker.getPosition() : searchMarker.position);
    const lat = typeof pos.lat === 'function' ? pos.lat() : +pos.lat;
    const lng = typeof pos.lng === 'function' ? pos.lng() : +pos.lng;
    const q = document.getElementById('mapSearchInput').value.trim() || 'Search Pin';
    setCustomOrigin(lat, lng, q);
}

function applyCustomStart() {
    const input = document.getElementById('customStartInput').value.trim();
    if (!input) return;
    const m = input.match(/^(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)$/);
    if (m) {
        setCustomOrigin(parseFloat(m[1]), parseFloat(m[2]), 'Custom');
        document.getElementById('startEditorRow').classList.add('hidden');
        return;
    }
    const geocoder = new google.maps.Geocoder();
    geocoder.geocode({ address: input, region: GEOCODE_REGION }, (results, status) => {
        if (status === 'OK' && results.length > 0) {
            const loc = results[0].geometry.location;
            setCustomOrigin(loc.lat(), loc.lng(), input);
            document.getElementById('startEditorRow').classList.add('hidden');
        } else {
            alert('Could not geocode start location: ' + status);
        }
    });
}

function orderStopsFrom(origin, stops, roundTrip) {
    const rem = stops.slice();
    const ordered = [];
    let cur = origin;

    while (rem.length > 0) {
        let bi = 0, bd = Infinity;
        for (let i = 0; i < rem.length; i++) {
            const d = kmBetween(cur, rem[i]);
            if (d < bd) { bd = d; bi = i; }
        }
        const next = rem.splice(bi, 1)[0];
        ordered.push(next);
        cur = next;
    }

    if (ordered.length >= 3) {
        let improved = true, iter = 0;
        while (improved && iter < 50) {
            improved = false;
            iter++;
            for (let i = 0; i < ordered.length - 1; i++) {
                const prev = i === 0 ? origin : ordered[i - 1];
                for (let j = i + 1; j < ordered.length; j++) {
                    const hasNext = j < ordered.length - 1 || roundTrip;
                    const next = j < ordered.length - 1 ? ordered[j + 1] : origin;
                    const before = kmBetween(prev, ordered[i]) + (hasNext ? kmBetween(ordered[j], next) : 0);
                    const after = kmBetween(prev, ordered[j]) + (hasNext ? kmBetween(ordered[i], next) : 0);
                    if (after + 1e-6 < before) {
                        const seg = ordered.slice(i, j + 1).reverse();
                        ordered.splice(i, j - i + 1, ...seg);
                        improved = true;
                    }
                }
            }
        }
    }

    let oneWayKm = 0;
    let p = origin;
    ordered.forEach(s => { oneWayKm += kmBetween(p, s); p = s; });
    const returnKm = ordered.length ? kmBetween(p, origin) : 0;
    return { orderedStops: ordered, totalOneWayKm: oneWayKm, totalRoundTripKm: oneWayKm + returnKm };
}

function removeFromOrderedRoute(kind, id) {
    const key = `${kind}:${id}`;
    orderedRouteKeys = orderedRouteKeys.filter(k => k !== key);
}

function insertStopAtBestPosition(kind, id) {
    const key = `${kind}:${id}`;
    if (orderedRouteKeys.includes(key)) return;

    const newObj = kind === 'ticket' ? ticketById.get(String(id)) : taskById.get(String(id));
    if (!hasRealLoc(newObj)) {
        orderedRouteKeys.push(key);
        return;
    }

    const origin = getDispatchOrigin();
    const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
    const validIndices = [];
    const validCoords = [];

    orderedRouteKeys.forEach((k, idx) => {
        const [kKind, kId] = k.split(':');
        const obj = kKind === 'ticket' ? ticketById.get(kId) : taskById.get(kId);
        if (hasRealLoc(obj)) {
            validIndices.push(idx);
            validCoords.push({ lat: +obj.lat, lng: +obj.lng });
        }
    });

    if (validCoords.length === 0) {
        orderedRouteKeys.push(key);
        return;
    }

    const newCoord = { lat: +newObj.lat, lng: +newObj.lng };
    let bestSlot = validCoords.length;
    let bestCost = Infinity;

    for (let slot = 0; slot <= validCoords.length; slot++) {
        const prev = slot === 0 ? origin : validCoords[slot - 1];
        let cost;
        if (slot === validCoords.length) {
            cost = roundTrip
                ? kmBetween(prev, newCoord) + kmBetween(newCoord, origin) - kmBetween(prev, origin)
                : kmBetween(prev, newCoord);
        } else {
            const next = validCoords[slot];
            cost = kmBetween(prev, newCoord) + kmBetween(newCoord, next) - kmBetween(prev, next);
        }
        if (cost < bestCost) {
            bestCost = cost;
            bestSlot = slot;
        }
    }

    if (bestSlot >= validIndices.length) {
        orderedRouteKeys.push(key);
    } else {
        orderedRouteKeys.splice(validIndices[bestSlot], 0, key);
    }
}

function measureRouteKm(origin, orderedStops) {
    let oneWayKm = 0;
    let p = origin;
    orderedStops.forEach(s => { oneWayKm += kmBetween(p, s); p = s; });
    const returnKm = orderedStops.length ? kmBetween(p, origin) : 0;
    return { totalOneWayKm: oneWayKm, totalRoundTripKm: oneWayKm + returnKm };
}

function optimizeCurrentOrder() {
    const origin = getDispatchOrigin();
    const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
    const { valid } = getSelectedStopsForRoute();
    if (valid.length < 2) return;
    const { orderedStops } = orderStopsFrom(origin, valid, roundTrip);
    const newOrder = orderedStops.map(s => `${s.kind}:${s.id}`);
    orderedRouteKeys.forEach(k => {
        if (!newOrder.includes(k)) newOrder.push(k);
    });
    orderedRouteKeys = newOrder;
    stopAddedDeltas.clear();
    saveSelectionState();
    recalcSuggestions();
}

function getSelectedStopsForRoute() {
    const valid = [];
    let skippedNoAddr = 0;

    orderedRouteKeys.forEach(key => {
        const [kind, id] = key.split(':');
        if (kind === 'ticket') {
            const t = ticketById.get(id);
            if (!t) return;
            if (!hasRealLoc(t)) { skippedNoAddr++; return; }
            valid.push({ kind: 'ticket', id, lat: +t.lat, lng: +t.lng, name: `#${t.ticket_id} ${t.customer_name}` });
        } else {
            const tk = taskById.get(id);
            if (!tk) return;
            if (!hasRealLoc(tk)) { skippedNoAddr++; return; }
            valid.push({ kind: 'task', id, lat: +tk.lat, lng: +tk.lng, name: `#T${tk.task_id} ${tk.title}` });
        }
    });

    return { valid, skippedNoAddr };
}

function clearRouteOverlays() {
    if (routePolyline) { routePolyline.setMap(null); routePolyline = null; }
    if (routeReturnPolyline) { routeReturnPolyline.setMap(null); routeReturnPolyline = null; }
    if (workMarker) { setMarkerOnMap(workMarker, null); workMarker = null; }
}

function drawRouteOverlays(origin, orderedStops, roundTrip, roadPath = null) {
    clearRouteOverlays();
    if (!map) return;

    workMarker = createMapMarker({
        position: { lat: +origin.lat, lng: +origin.lng },
        mapInstance: map,
        fillColor: '#0f172a',
        iconName: 'home',
        strokeColor: '#f59e0b',
        strokeWeight: 2,
        title: origin.label,
        zIndex: 9999
    });

    if (orderedStops.length === 0) return;

    const path = (Array.isArray(roadPath) && roadPath.length > 1)
        ? roadPath
        : [{ lat: +origin.lat, lng: +origin.lng }, ...orderedStops.map(s => ({ lat: +s.lat, lng: +s.lng }))];

    routePolyline = new google.maps.Polyline({
        path: path,
        geodesic: true,
        clickable: false,
        strokeColor: '#2563eb',
        strokeOpacity: 0.85,
        strokeWeight: 4,
        map: map
    });

    if (roundTrip && !(Array.isArray(roadPath) && roadPath.length > 1)) {
        const last = orderedStops[orderedStops.length - 1];
        routeReturnPolyline = new google.maps.Polyline({
            path: [{ lat: +last.lat, lng: +last.lng }, { lat: +origin.lat, lng: +origin.lng }],
            geodesic: true,
            clickable: false,
            strokeColor: '#64748b',
            strokeOpacity: 0,
            icons: [{ icon: { path: 'M 0,-1 0,1', strokeOpacity: 0.65, scale: 3 }, offset: '0', repeat: '16px' }],
            map: map
        });
    }
}

function formatDurationSec(sec) {
    const totalMin = Math.round(Math.max(0, sec) / 60);
    const h = Math.floor(totalMin / 60);
    const m = totalMin % 60;
    return h > 0 ? `${h} hr ${m} min` : `${m} min`;
}

function removeSelectedStop(kind, id) {
    id = String(id);
    stopAddedDeltas.delete(`${kind}:${id}`);
    if (kind === 'ticket') {
        if (selectedIds.has(id)) toggleHighlight(id);
    } else {
        if (selectedTaskIds.has(id)) toggleTaskHighlight(id);
    }
}

function renderSelectedStopsList(orderedStops) {
    const sec = document.getElementById('selectedRouteSection');
    const list = document.getElementById('selectedRouteList');
    if (!sec || !list) return;

    if (orderedStops.length === 0) {
        sec.classList.add('hidden');
        list.innerHTML = '';
        return;
    }

    sec.classList.remove('hidden');
    list.innerHTML = orderedStops.map((s, idx) => {
        const key = `${s.kind}:${s.id}`;
        const delta = stopAddedDeltas.get(key);
        let deltaHtml = '';
        if (delta) {
            const signSec = delta.deltaSec >= 0 ? '+' : '-';
            const signKm = delta.deltaM >= 0 ? '+' : '-';
            const kmText = (Math.abs(delta.deltaM) / 1000).toFixed(1);
            deltaHtml = `<span class="text-[9px] font-bold bg-indigo-100 text-indigo-800 px-1.5 py-0.5 rounded">${signSec}${formatDurationSec(Math.abs(delta.deltaSec))} / ${signKm}${kmText} km</span>`;
        }
        const obj = s.kind === 'ticket' ? ticketById.get(s.id) : taskById.get(s.id);
        const prioHtml = obj ? priorityBadgeHtml(obj.priority) : '';
        return `
        <div draggable="true" data-stop-key="${escapeHtml(key)}"
             ondragstart="onStopDragStart(event, '${escapeHtml(key)}')"
             ondragover="onStopDragOver(event)"
             ondragleave="onStopDragLeave(event)"
             ondrop="onStopDrop(event, '${escapeHtml(key)}')"
             ondragend="onStopDragEnd(event)"
             class="stop-row flex items-center justify-between gap-2 text-[11px] bg-slate-50 px-2 py-1 rounded border border-slate-200 transition-colors">
            <div class="min-w-0 flex-1 flex items-center gap-1.5 truncate cursor-pointer" onclick="focusRecommendedStop('${s.kind}', '${escapeHtml(s.id)}')">
                <span class="material-icons text-[14px] text-slate-400 cursor-grab shrink-0" title="Drag to reorder">drag_indicator</span>
                <span class="font-black text-slate-500">${idx + 1}.</span>
                ${prioHtml}
                <span class="font-semibold text-slate-800 truncate">${escapeHtml(s.name)}</span>
                ${deltaHtml}
            </div>
            <button type="button" onclick="removeSelectedStop('${s.kind}', '${escapeHtml(s.id)}')" class="shrink-0 text-[10px] font-bold text-red-600 hover:text-red-800 hover:bg-red-50 px-1.5 py-0.5 rounded" title="Remove from route">Remove</button>
        </div>`;
    }).join('');
}

function onStopDragStart(e, key) {
    draggedStopKey = key;
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('text/plain', key);
    e.currentTarget.classList.add('opacity-50');
}

function onStopDragOver(e) {
    if (!draggedStopKey) return;
    e.preventDefault();
    e.dataTransfer.dropEffect = 'move';
    const row = e.currentTarget;
    const rect = row.getBoundingClientRect();
    const isTop = (e.clientY - rect.top) < rect.height / 2;
    row.classList.toggle('border-t-2', isTop);
    row.classList.toggle('border-b-2', !isTop);
    row.classList.add('border-blue-500');
}

function onStopDragLeave(e) {
    if (e.currentTarget.contains(e.relatedTarget)) return;
    e.currentTarget.classList.remove('border-t-2', 'border-b-2', 'border-blue-500');
}

function onStopDrop(e, targetKey) {
    e.preventDefault();
    const row = e.currentTarget;
    const rect = row.getBoundingClientRect();
    const insertBefore = (e.clientY - rect.top) < rect.height / 2;
    row.classList.remove('border-t-2', 'border-b-2', 'border-blue-500');

    const srcKey = draggedStopKey || e.dataTransfer.getData('text/plain');
    if (!srcKey || srcKey === targetKey) return;

    const fromIdx = orderedRouteKeys.indexOf(srcKey);
    if (fromIdx === -1) return;
    orderedRouteKeys.splice(fromIdx, 1);

    let toIdx = orderedRouteKeys.indexOf(targetKey);
    if (toIdx === -1) {
        orderedRouteKeys.push(srcKey);
    } else {
        if (!insertBefore) toIdx++;
        orderedRouteKeys.splice(toIdx, 0, srcKey);
    }

    stopAddedDeltas.clear();
    saveSelectionState();
    recalcSuggestions();
}

function onStopDragEnd(e) {
    draggedStopKey = null;
    e.currentTarget.classList.remove('opacity-50');
    document.querySelectorAll('#selectedRouteList .stop-row').forEach(el => {
        el.classList.remove('border-t-2', 'border-b-2', 'border-blue-500');
    });
}

function cacheDirectionsResult(key, value) {
    if (directionsCache.size >= 50) {
        const firstKey = directionsCache.keys().next().value;
        directionsCache.delete(firstKey);
    }
    directionsCache.set(key, value);
}

function requestRouteDriveMetrics(routeKey, origin, orderedStops, roundTrip, baseSummaryText, extraSuffix, prevMetrics) {
    const summaryEl = document.getElementById('routeSummary');
    const applyMetrics = (metrics, meta) => {
        const curBase = meta ? meta.baseSummaryText : baseSummaryText;
        const curSuffix = meta ? meta.extraSuffix : extraSuffix;
        const curPrev = meta ? meta.prevMetrics : prevMetrics;
        if (metrics.unavailable) {
            lastRouteMetrics = null;
            pendingAddedStopKey = null;
            if (summaryEl) summaryEl.textContent = `${curBase} (${metrics.unavailable})`;
            return;
        }
        if (pendingAddedStopKey && curPrev && curPrev.key !== routeKey) {
            stopAddedDeltas.set(pendingAddedStopKey, {
                deltaSec: metrics.durationSec - curPrev.durationSec,
                deltaM: metrics.distanceM - curPrev.distanceM
            });
        }
        pendingAddedStopKey = null;
        lastRouteMetrics = { key: routeKey, durationSec: metrics.durationSec, distanceM: metrics.distanceM };
        const kmStr = (metrics.distanceM / 1000).toFixed(1);
        if (summaryEl) {
            summaryEl.textContent = `${orderedStops.length} stop(s), Drive ${formatDurationSec(metrics.durationSec)} (${kmStr} km)${curSuffix || ''}`;
        }
        drawRouteOverlays(origin, orderedStops, roundTrip, metrics.roadPath);
        renderSelectedStopsList(orderedStops);
    };

    if (directionsCache.has(routeKey)) {
        directionsReqSeq++;
        inFlightRouteKey = null;
        inFlightMeta = null;
        applyMetrics(directionsCache.get(routeKey));
        return;
    }

    if (directionsDisabledReason) {
        directionsReqSeq++;
        inFlightRouteKey = null;
        inFlightMeta = null;
        lastRouteMetrics = null;
        pendingAddedStopKey = null;
        if (summaryEl) summaryEl.textContent = `${baseSummaryText} (${directionsDisabledReason})`;
        return;
    }

    if (orderedStops.length > 23 || typeof google === 'undefined' || !google.maps || typeof google.maps.importLibrary !== 'function') {
        directionsReqSeq++;
        inFlightRouteKey = null;
        inFlightMeta = null;
        pendingAddedStopKey = null;
        return;
    }

    if (inFlightRouteKey === routeKey) {
        inFlightMeta = { baseSummaryText, extraSuffix, prevMetrics };
        return;
    }

    const seq = ++directionsReqSeq;
    inFlightRouteKey = routeKey;
    inFlightMeta = { baseSummaryText, extraSuffix, prevMetrics };
    const originLatLng = { lat: +origin.lat, lng: +origin.lng };
    const destLatLng = roundTrip
        ? originLatLng
        : { lat: +orderedStops[orderedStops.length - 1].lat, lng: +orderedStops[orderedStops.length - 1].lng };
    const wpStops = roundTrip ? orderedStops : orderedStops.slice(0, -1);

    if (!routesLibPromise) {
        routesLibPromise = google.maps.importLibrary('routes').catch(err => {
            routesLibPromise = null;
            throw err;
        });
    }

    routesLibPromise.then(({ Route }) => {
        if (seq !== directionsReqSeq) return null;
        const req = {
            origin: originLatLng,
            destination: destLatLng,
            travelMode: 'DRIVING',
            fields: ['durationMillis', 'distanceMeters', 'path']
        };
        if (wpStops.length > 0) {
            req.intermediates = wpStops.map(s => ({ location: { lat: +s.lat, lng: +s.lng } }));
        }
        return Route.computeRoutes(req);
    }).then((resp) => {
        if (!resp || seq !== directionsReqSeq) return;
        const meta = inFlightMeta;
        inFlightRouteKey = null;
        inFlightMeta = null;
        const routeObj = resp.routes && resp.routes[0];
        if (routeObj) {
            const metrics = {
                durationSec: Math.round((routeObj.durationMillis || 0) / 1000),
                distanceM: routeObj.distanceMeters || 0,
                roadPath: routeObj.path || null
            };
            cacheDirectionsResult(routeKey, metrics);
            applyMetrics(metrics, meta);
        } else {
            lastRouteMetrics = null;
            pendingAddedStopKey = null;
            const curBase = meta ? meta.baseSummaryText : baseSummaryText;
            const errMetrics = { unavailable: 'Route ZERO_RESULTS; straight-line' };
            cacheDirectionsResult(routeKey, errMetrics);
            if (summaryEl) summaryEl.textContent = `${curBase} (${errMetrics.unavailable})`;
        }
    }).catch((err) => {
        if (seq !== directionsReqSeq) return;
        const meta = inFlightMeta;
        inFlightRouteKey = null;
        inFlightMeta = null;
        lastRouteMetrics = null;
        pendingAddedStopKey = null;
        const curBase = meta ? meta.baseSummaryText : baseSummaryText;
        const msg = `${err?.code || ''} ${err?.message || err || ''}`.trim();
        console.warn('Routes API fallback to straight-line:', msg);
        if (/PERMISSION_DENIED|REQUEST_DENIED|not activated|Routes API|disabled|forbidden/i.test(msg)) {
            directionsDisabledReason = 'Enable Routes API for drive times';
            if (summaryEl) summaryEl.textContent = `${curBase} (${directionsDisabledReason})`;
        } else if (/INVALID_ARGUMENT|NOT_FOUND|MAX_WAYPOINTS|MAX_ROUTE_LENGTH/i.test(msg)) {
            const errMetrics = { unavailable: 'Route unavailable; straight-line' };
            cacheDirectionsResult(routeKey, errMetrics);
            if (summaryEl) summaryEl.textContent = `${curBase} (${errMetrics.unavailable})`;
        }
    });
}

function syncRecommendBtnLabel(isOpen) {
    const btn = document.getElementById('recommendBtn');
    if (btn) btn.textContent = isOpen ? 'HIDE' : 'SUGGEST';
}

function openRecommendPanel() {
    const panel = document.getElementById('recommendPanel');
    if (!panel) return;
    panel.classList.remove('hidden');
    syncRecommendBtnLabel(true);
    saveSelectionState();
    recalcSuggestions();
}

function closeRecommendPanel() {
    directionsReqSeq++;
    inFlightRouteKey = null;
    inFlightMeta = null;
    const panel = document.getElementById('recommendPanel');
    if (panel) panel.classList.add('hidden');
    syncRecommendBtnLabel(false);
    saveSelectionState();
    cancelPickOriginMode();
    clearRouteOverlays();
}

function toggleRecommendPanel() {
    const panel = document.getElementById('recommendPanel');
    if (!panel) return;
    if (panel.classList.contains('hidden')) {
        openRecommendPanel();
    } else {
        closeRecommendPanel();
    }
}

let preMaxPanelStyle = null;

function toggleMinimizeRecommend() {
    const body = document.getElementById('recommendBody');
    const header = document.getElementById('recommendHeader');
    const btn = document.getElementById('recommendMinBtn');
    if (!body || !btn) return;
    const minimized = body.classList.toggle('hidden');
    if (header) header.classList.toggle('rounded-b-xl', minimized);
    btn.textContent = minimized ? '+' : '_';
    btn.title = minimized ? 'Restore' : 'Minimize';
}

function toggleMaximizeRecommend() {
    const panel = document.getElementById('recommendPanel');
    const body = document.getElementById('recommendBody');
    const header = document.getElementById('recommendHeader');
    const minBtn = document.getElementById('recommendMinBtn');
    if (!panel) return;
    if (body && body.classList.contains('hidden')) {
        body.classList.remove('hidden');
        if (header) header.classList.remove('rounded-b-xl');
        if (minBtn) { minBtn.textContent = '_'; minBtn.title = 'Minimize'; }
    }
    const isMax = panel.classList.toggle('recommend-maximized');
    if (isMax) {
        preMaxPanelStyle = {
            left: panel.style.left,
            top: panel.style.top,
            bottom: panel.style.bottom,
            right: panel.style.right
        };
        panel.style.left = '12px';
        panel.style.top = '12px';
        panel.style.bottom = 'auto';
        panel.style.right = 'auto';
    } else if (preMaxPanelStyle) {
        panel.style.left = preMaxPanelStyle.left;
        panel.style.top = preMaxPanelStyle.top;
        panel.style.bottom = preMaxPanelStyle.bottom;
        panel.style.right = preMaxPanelStyle.right;
        preMaxPanelStyle = null;
    }
}

function initRecommendDrag() {
    const panel = document.getElementById('recommendPanel');
    const header = document.getElementById('recommendHeader');
    const container = document.getElementById('mapContainer');
    if (!panel || !header || !container) return;

    try {
        const savedPos = localStorage.getItem('recommendPanelPos');
        if (savedPos) {
            const pos = JSON.parse(savedPos);
            if (pos && Number.isFinite(+pos.left) && Number.isFinite(+pos.top)) {
                const cRect = container.getBoundingClientRect();
                const maxLeft = Math.max(0, (cRect.width || window.innerWidth) - 240);
                const maxTop = Math.max(0, (cRect.height || window.innerHeight) - 80);
                panel.style.left = `${Math.min(maxLeft, Math.max(0, +pos.left))}px`;
                panel.style.top = `${Math.min(maxTop, Math.max(0, +pos.top))}px`;
                panel.style.bottom = 'auto';
                panel.style.right = 'auto';
            }
        }
    } catch (e) {}

    let dragging = false, startX = 0, startY = 0, origLeft = 0, origTop = 0;

    const onStart = (clientX, clientY) => {
        dragging = true;
        const pRect = panel.getBoundingClientRect();
        const cRect = container.getBoundingClientRect();
        origLeft = pRect.left - cRect.left;
        origTop = pRect.top - cRect.top;
        panel.style.left = `${origLeft}px`;
        panel.style.top = `${origTop}px`;
        panel.style.bottom = 'auto';
        panel.style.right = 'auto';
        startX = clientX;
        startY = clientY;
    };

    const onMove = (clientX, clientY) => {
        if (!dragging) return;
        const cRect = container.getBoundingClientRect();
        const pRect = panel.getBoundingClientRect();
        const maxLeft = Math.max(0, cRect.width - pRect.width);
        const maxTop = Math.max(0, cRect.height - pRect.height);
        const nextLeft = Math.min(maxLeft, Math.max(0, origLeft + (clientX - startX)));
        const nextTop = Math.min(maxTop, Math.max(0, origTop + (clientY - startY)));
        panel.style.left = `${nextLeft}px`;
        panel.style.top = `${nextTop}px`;
    };

    const onEnd = () => {
        if (!dragging) return;
        dragging = false;
        if (!panel.classList.contains('recommend-maximized')) {
            try {
                localStorage.setItem('recommendPanelPos', JSON.stringify({
                    left: parseFloat(panel.style.left) || 12,
                    top: parseFloat(panel.style.top) || 12
                }));
            } catch (e) {}
        }
    };

    header.addEventListener('mousedown', (e) => {
        if (e.target.closest('button')) return;
        e.preventDefault();
        onStart(e.clientX, e.clientY);
    });
    window.addEventListener('mousemove', (e) => onMove(e.clientX, e.clientY));
    window.addEventListener('mouseup', onEnd);

    header.addEventListener('touchstart', (e) => {
        if (e.target.closest('button') || !e.touches[0]) return;
        onStart(e.touches[0].clientX, e.touches[0].clientY);
    }, { passive: true });
    window.addEventListener('touchmove', (e) => {
        if (dragging && e.touches[0]) onMove(e.touches[0].clientX, e.touches[0].clientY);
    }, { passive: true });
    window.addEventListener('touchend', onEnd);
}

function scheduleRecalcSuggestions() {
    const panel = document.getElementById('recommendPanel');
    if (!panel || panel.classList.contains('hidden')) return;
    clearTimeout(suggestDebounceTimer);
    suggestDebounceTimer = setTimeout(recalcSuggestions, 150);
}

function addRecommendedStop(kind, id) {
    if (kind === 'ticket') {
        if (!selectedIds.has(id)) toggleHighlight(id);
    } else {
        if (!selectedTaskIds.has(id)) toggleTaskHighlight(id);
    }
}

function focusRecommendedStop(kind, id) {
    if (kind === 'ticket') {
        scrollSidebarTo(id);
    } else {
        scrollTaskSidebarTo(id);
    }
    if (!map) return;
    const m = kind === 'ticket' ? markers[id] : taskMarkers[id];
    if (!m) return;
    map.panTo(m.pos);
    map.setZoom(14);
    closeAllInfoWindows();
    if (m.visible) {
        openMarkerInfo(m);
    }
}

function getCandidateStops(scope) {
    const candidates = [];
    tickets.forEach(t => {
        const id = String(t.ticket_id);
        if (selectedIds.has(id) || !hasRealLoc(t)) return;
        if (scope === 'visible') {
            const card = document.getElementById(`card-${id}`);
            if (!card || card.style.display === 'none') return;
        }
        candidates.push({
            kind: 'ticket',
            id,
            label: `#${t.ticket_id}`,
            priority: t.priority || 'normal',
            title: t.subject || 'No Subject',
            customer: t.customer_name || '',
            owner: t.assigned_to || 'Unassigned',
            address: t.service_address || '',
            lat: +t.lat,
            lng: +t.lng
        });
    });

    tasks.forEach(tk => {
        const id = String(tk.task_id);
        if (selectedTaskIds.has(id) || !hasRealLoc(tk)) return;
        if (scope === 'visible') {
            const card = document.getElementById(`task-card-${id}`);
            if (!card || card.style.display === 'none') return;
        }
        candidates.push({
            kind: 'task',
            id,
            label: `#T${tk.task_id}`,
            priority: tk.priority || 'normal',
            title: tk.title || 'Untitled Task',
            customer: tk.customer_name || 'No Customer',
            owner: tk.assignee || 'Unassigned',
            address: tk.address || '',
            lat: +tk.lat,
            lng: +tk.lng
        });
    });
    return candidates;
}

function minInsertionDetourKm(loop, cand) {
    let best = Infinity;
    for (let i = 0; i < loop.length - 1; i++) {
        const a = loop[i], b = loop[i + 1];
        const d = kmBetween(a, cand) + kmBetween(cand, b) - kmBetween(a, b);
        if (d < best) best = d;
    }
    return Math.max(0, best);
}

function recalcSuggestions() {
    const panel = document.getElementById('recommendPanel');
    if (!panel || panel.classList.contains('hidden')) return;

    saveSuggestPrefs();
    updateOriginUi();
    const origin = getDispatchOrigin();
    const roundTrip = document.getElementById('returnToWorkToggle').checked;
    const farWeight = parseFloat(document.getElementById('farWeightSelect').value || '0.20');
    const maxDetourKm = parseFloat(document.getElementById('recommendMaxDetour').value || '25');
    const scope = document.getElementById('recommendScope').value;

    const { valid: orderedStops, skippedNoAddr } = getSelectedStopsForRoute();
    const selected = orderedStops;
    const { totalOneWayKm, totalRoundTripKm } = measureRouteKm(origin, orderedStops);
    renderSelectedStopsList(orderedStops);
    drawRouteOverlays(origin, orderedStops, roundTrip);

    const loop = roundTrip ? [origin, ...orderedStops, origin] : [origin, ...orderedStops];
    const candidates = getCandidateStops(scope);

    const scored = candidates.map(c => {
        const fromWorkKm = kmBetween(origin, c);
        const detourKm = selected.length > 0
            ? (roundTrip ? minInsertionDetourKm(loop, c) : Math.min(minInsertionDetourKm(loop, c), kmBetween(orderedStops[orderedStops.length - 1], c)))
            : fromWorkKm;
        const score = detourKm - farWeight * fromWorkKm;
        return { ...c, detourKm, fromWorkKm, score };
    })
    .filter(r => maxDetourKm >= 9999 || r.detourKm <= maxDetourKm)
    .sort((a, b) => a.score - b.score || a.detourKm - b.detourKm || b.fromWorkKm - a.fromWorkKm || a.id.localeCompare(b.id));

    const summaryEl = document.getElementById('routeSummary');
    const listEl = document.getElementById('recommendList');
    const shown = scored.slice(0, 50);

    const skipNote = skippedNoAddr > 0 ? ` (${skippedNoAddr} without address excluded)` : '';
    const capNote = '';
    if (selected.length === 0) {
        directionsReqSeq++;
        inFlightRouteKey = null;
        inFlightMeta = null;
        lastRouteMetrics = null;
        pendingAddedStopKey = null;
        stopAddedDeltas.clear();
        summaryEl.textContent = `No stops selected - showing distance from ${origin.label}${skipNote}${capNote}`;
    } else {
        const distText = roundTrip ? `~${totalRoundTripKm.toFixed(1)} km straight-line round-trip` : `~${totalOneWayKm.toFixed(1)} km straight-line one-way`;
        const extraSuffix = `${skipNote}${capNote}`;
        const baseSummaryText = `${orderedStops.length} stop(s), ${distText}${extraSuffix}`;
        summaryEl.textContent = baseSummaryText;
        const routeKey = `${(+origin.lat).toFixed(5)},${(+origin.lng).toFixed(5)}|${roundTrip ? 1 : 0}|${orderedStops.map(s => `${s.kind}:${s.id}`).join(',')}`;
        const prevMetrics = lastRouteMetrics;
        requestRouteDriveMetrics(routeKey, origin, orderedStops, roundTrip, baseSummaryText, extraSuffix, prevMetrics);
    }

    if (shown.length === 0) {
        listEl.innerHTML = `<div class="text-xs text-slate-500 p-3 text-center">No matching stops within ${maxDetourKm >= 9999 ? 'any' : maxDetourKm + ' km'} detour.</div>`;
        return;
    }

    listEl.innerHTML = shown.map(item => {
        const kindBadge = item.kind === 'ticket'
            ? '<span class="text-[9px] font-bold bg-blue-100 text-blue-700 px-1.5 py-0.5 rounded uppercase">Ticket</span>'
            : '<span class="text-[9px] font-bold bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded uppercase">Task</span>';
        const detourBadge = selected.length > 0
            ? `<span class="text-[9px] font-bold px-1.5 py-0.5 rounded ${item.detourKm <= 5 ? 'bg-emerald-100 text-emerald-800' : (item.detourKm <= 15 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700')}">+${item.detourKm.toFixed(1)} km detour</span>`
            : '';
        return `
        <div class="flex items-center justify-between gap-2 p-2 rounded hover:bg-slate-50 cursor-pointer" onclick="focusRecommendedStop('${item.kind}', '${escapeHtml(item.id)}')">
            <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-center gap-1 mb-0.5">
                    ${kindBadge}
                    <span class="text-[10px] font-bold text-slate-700">${escapeHtml(item.label)}</span>
                    ${priorityBadgeHtml(item.priority)}
                    ${detourBadge}
                    <span class="text-[9px] font-bold bg-slate-100 text-slate-600 px-1.5 py-0.5 rounded">${item.fromWorkKm.toFixed(1)} km from ${escapeHtml(origin.label)}</span>
                </div>
                <div class="text-xs font-bold text-slate-800 truncate">${escapeHtml(item.title)}</div>
                <div class="text-[11px] text-slate-600 truncate">${escapeHtml(item.customer)} &middot; ${escapeHtml(item.owner)} &middot; ${escapeHtml(item.address)}</div>
            </div>
            <button type="button" onclick="event.stopPropagation(); addRecommendedStop('${item.kind}', '${escapeHtml(item.id)}')" class="shrink-0 bg-blue-600 hover:bg-blue-700 text-white text-[10px] font-black px-2.5 py-1.5 rounded uppercase">+ Add</button>
        </div>`;
    }).join('');
}

function getDirections() {
    const { valid: stops, skippedNoAddr } = getSelectedStopsForRoute();
    if (!stops.length) {
        return alert(skippedNoAddr > 0
            ? 'Selected items have no valid address/coordinates to navigate to.'
            : 'Select tickets or tasks.');
    }

    const origin = getDispatchOrigin();
    const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
    const orderedStops = stops;

    const maxStops = roundTrip ? 9 : 10;
    let capped = orderedStops;
    let truncatedNote = '';
    if (orderedStops.length > maxStops) {
        capped = orderedStops.slice(0, maxStops);
        truncatedNote = `\n(Note: Google Maps URLs cap at ${maxStops} stops; showing first ${maxStops} of ${orderedStops.length}.)`;
    }

    let url;
    if (roundTrip) {
        const wps = capped.map(c => `${c.lat},${c.lng}`);
        url = `https://www.google.com/maps/dir/?api=1&origin=${origin.lat},${origin.lng}&destination=${origin.lat},${origin.lng}&waypoints=${encodeURIComponent(wps.join('|'))}`;
    } else {
        const dest = capped[capped.length - 1];
        url = `https://www.google.com/maps/dir/?api=1&origin=${origin.lat},${origin.lng}&destination=${dest.lat},${dest.lng}`;
        if (capped.length > 1) {
            const wps = capped.slice(0, -1).map(c => `${c.lat},${c.lng}`);
            url += `&waypoints=${encodeURIComponent(wps.join('|'))}`;
        }
    }

    if (orderedStops.length > 1 || roundTrip) {
        const skipMsg = skippedNoAddr > 0 ? `\n(${skippedNoAddr} item(s) without address skipped)` : '';
        const msg = `Route from ${origin.label}${roundTrip ? ' (round-trip)' : ''} - ${capped.length} stop(s):${truncatedNote}${skipMsg}\n\n` +
            capped.map((c, i) => `${i + 1}. ${c.name}`).join('\n');
        if (confirm(msg + '\n\nOpen in Google Maps?')) {
            window.open(url, '_blank');
        }
    } else {
        window.open(url, '_blank');
    }
}

// Initialize saved UI preferences, deep-links, and draggable panel
loadPopupTransparency();
loadCustomOrigin();
loadSuggestPrefs();
if (!applyDeepLinkSelection()) {
    restoreSelectionState();
}
initRecommendDrag();
