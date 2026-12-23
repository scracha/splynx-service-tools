/* Splynx Ticket Map Dashboard - Core map, markers, filters, sorting, tabs & polling */

const _cfg = window.DISPATCH_CONFIG || {};
const WORK_DEFAULT = _cfg.workOrigin || { lat: -41.28889, lng: 174.77722, label: 'Work' };
const GEOCODE_REGION = _cfg.geocodeRegion || 'nz';
const GOOGLE_MAP_ID = _cfg.mapId || 'DEMO_MAP_ID';

function showMapErrorBanner(msg) {
    const container = document.getElementById('mapContainer');
    if (!container) return;
    let banner = document.getElementById('mapErrorBanner');
    if (!banner) {
        banner = document.createElement('div');
        banner.id = 'mapErrorBanner';
        banner.className = 'no-print';
        banner.style.cssText = 'position:absolute;bottom:12px;left:12px;right:12px;z-index:40;background:#fef2f2;border:1px solid #ef4444;color:#991b1b;padding:8px 12px;border-radius:8px;font-size:12px;box-shadow:0 4px 12px rgba(0,0,0,0.2);';
        container.appendChild(banner);
    }
    const line = document.createElement('div');
    line.textContent = String(msg);
    banner.appendChild(line);
}

window.gm_authFailure = function () {
    showMapErrorBanner(`Google Maps auth failure on ${window.location.href} (mapId=${GOOGLE_MAP_ID}).`);
};

(function () {
    const origErr = console.error;
    console.error = function (...args) {
        try {
            const text = args.map(a => (typeof a === 'string' ? a : (a && a.message ? a.message : ''))).join(' ');
            if (/Google Maps|MapError|RefererNotAllowed|InvalidKey|ApiNotActivated|BillingNotEnabled|MapId/i.test(text)) {
                showMapErrorBanner(text);
            }
        } catch (e) {}
        return origErr.apply(console, args);
    };
})();
const DISPATCH_INFO_COL_LABEL = _cfg.dispatchInfoColLabel || 'WiFi';
const DISPATCH_REDACT_WORDS = Array.isArray(_cfg.dispatchRedactWords) ? _cfg.dispatchRedactWords : [];
const tickets = Array.isArray(_cfg.tickets) ? _cfg.tickets : [];
const tasks = Array.isArray(_cfg.tasks) ? _cfg.tasks : [];
const typeConfig = _cfg.typeConfig || {};
const projectConfig = _cfg.projectConfig || {};

let map;
let markers = {};
let taskMarkers = {};
let selectedIds = new Set();
let selectedTaskIds = new Set();
let searchMarker = null;
let userLocationMarker = null;
let lastUserLocation = null;
let mapViewSaveTimer = null;
let markerCluster = null;
let activeLayer = 'tickets';
const MAP_VIEW_STORAGE_KEY = 'ticketMapLastView';

function isMobileViewport() {
    return window.matchMedia && window.matchMedia('(max-width: 768px)').matches;
}

function updateSelectedCountUi(count) {
    const el = document.getElementById('selectedCount');
    if (el) el.innerText = count;
    const mob = document.getElementById('mobileSelectedCount');
    if (mob) mob.innerText = count;
}

function toggleMobileHeaderMenu() {
    const header = document.getElementById('appHeader');
    if (header) header.classList.toggle('mobile-menu-open');
    const searchBox = document.getElementById('mapSearchContainer');
    if (searchBox) searchBox.classList.remove('mobile-search-open');
}

function toggleMobileSearch() {
    const searchBox = document.getElementById('mapSearchContainer');
    const header = document.getElementById('appHeader');
    if (!searchBox) return;
    const isOpen = searchBox.classList.toggle('mobile-search-open');
    if (isOpen) {
        if (header) header.classList.remove('mobile-menu-open');
        const input = document.getElementById('mapSearchInput');
        if (input) setTimeout(() => input.focus(), 50);
    }
}

function initMobileLayout() {
    if (!isMobileViewport()) return;
    const filterPanel = document.getElementById('filterPanel');
    const listPanel = document.getElementById('listPanel');
    const filterIcon = document.getElementById('filterToggleIcon');
    const listIcon = document.getElementById('listToggleIcon');
    if (filterPanel) filterPanel.classList.add('panel-collapsed');
    if (listPanel) listPanel.classList.add('panel-collapsed');
    if (filterIcon) filterIcon.textContent = 'chevron_right';
    if (listIcon) listIcon.textContent = 'chevron_left';
}

function loadSavedMapView() {
    try {
        const raw = localStorage.getItem(MAP_VIEW_STORAGE_KEY);
        if (!raw) return null;
        const v = JSON.parse(raw);
        if (v && Number.isFinite(+v.lat) && Number.isFinite(+v.lng) && Number.isFinite(+v.zoom)) {
            return { lat: +v.lat, lng: +v.lng, zoom: Math.max(2, Math.min(22, +v.zoom)) };
        }
    } catch (e) {}
    return null;
}

function scheduleSaveMapView() {
    if (!map) return;
    clearTimeout(mapViewSaveTimer);
    mapViewSaveTimer = setTimeout(() => {
        try {
            const c = map.getCenter();
            const z = map.getZoom();
            if (!c || !Number.isFinite(z)) return;
            localStorage.setItem(MAP_VIEW_STORAGE_KEY, JSON.stringify({
                lat: c.lat(),
                lng: c.lng(),
                zoom: z
            }));
        } catch (e) {}
    }, 300);
}

function getCurrentUserLocation(onSuccess, onError) {
    if (!navigator.geolocation) {
        onError('Geolocation is not supported by this browser.');
        return;
    }
    if (window.isSecureContext === false && location.hostname !== 'localhost' && location.hostname !== '127.0.0.1') {
        onError('Browser GPS requires HTTPS (or enable chrome://flags/#unsafely-treat-insecure-origin-as-secure for ' + location.origin + ').');
        return;
    }
    navigator.geolocation.getCurrentPosition(
        (pos) => {
            lastUserLocation = {
                lat: pos.coords.latitude,
                lng: pos.coords.longitude,
                accuracy: pos.coords.accuracy,
                ts: Date.now()
            };
            onSuccess(lastUserLocation);
        },
        (err) => {
            let msg = 'Could not get current location.';
            if (err && err.code === 1) msg = 'Location permission denied. Allow location access for this site in browser settings.';
            else if (err && err.code === 2) msg = 'Location unavailable (check GPS/signal).';
            else if (err && err.code === 3) msg = 'Location request timed out. Try again.';
            onError(msg);
        },
        { enableHighAccuracy: true, timeout: 12000, maximumAge: 60000 }
    );
}

function placeUserLocationMarker(loc) {
    if (!map || !loc) return;
    const coords = { lat: +loc.lat, lng: +loc.lng };
    if (userLocationMarker) {
        setMarkerOnMap(userLocationMarker, null);
        userLocationMarker = null;
    }
    if (hasAdvancedMarkers()) {
        const dot = document.createElement('div');
        dot.style.cssText = 'width:18px;height:18px;border-radius:9999px;background:#2563eb;border:3px solid #ffffff;box-shadow:0 0 0 6px rgba(37,99,235,0.28),0 2px 6px rgba(0,0,0,0.3);';
        userLocationMarker = new google.maps.marker.AdvancedMarkerElement({
            position: coords,
            map: map,
            content: dot,
            title: 'Your location',
            zIndex: 9998
        });
    } else {
        userLocationMarker = new google.maps.Marker({
            position: coords,
            map: map,
            title: 'Your location',
            icon: {
                path: google.maps.SymbolPath.CIRCLE,
                scale: 8,
                fillColor: '#2563eb',
                fillOpacity: 1,
                strokeColor: '#ffffff',
                strokeWeight: 3
            },
            zIndex: 9998
        });
    }
}

function locateMe() {
    const btn = document.getElementById('locateMeBtn');
    if (btn) btn.classList.add('is-locating');
    getCurrentUserLocation(
        (loc) => {
            if (btn) btn.classList.remove('is-locating');
            if (map) {
                placeUserLocationMarker(loc);
                map.panTo({ lat: loc.lat, lng: loc.lng });
                map.setZoom(15);
            }
        },
        (msg) => {
            if (btn) btn.classList.remove('is-locating');
            alert(msg);
        }
    );
}

let customOrigin = null;
let workMarker = null;
let routePolyline = null;
let routeReturnPolyline = null;
let pickOriginListener = null;
let suggestDebounceTimer = null;
let routesLibPromise = null;
const directionsCache = new Map();
let directionsReqSeq = 0;
let inFlightRouteKey = null;
let inFlightMeta = null;
let directionsDisabledReason = null;
let orderedRouteKeys = [];
let draggedStopKey = null;
let lastRouteMetrics = null;
let pendingAddedStopKey = null;
const stopAddedDeltas = new Map();

const ticketById = new Map(tickets.map(t => [String(t.ticket_id), t]));
const taskById = new Map(tasks.map(tk => [String(tk.task_id), tk]));
const hasRealLoc = (o) => o && !o.no_address && !o._clamped &&
    Number.isFinite(+o.lat) && Number.isFinite(+o.lng) &&
    !(+o.lat === 0 && +o.lng === 0);

function escapeHtml(str) {
    return String(str ?? '').replace(/[&<>"']/g, s => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    })[s]);
}

function priorityBadgeHtml(priority) {
    const p = String(priority || 'normal').toLowerCase();
    let cls = 'bg-emerald-100 text-emerald-700';
    if (p === 'urgent') cls = 'bg-red-100 text-red-700';
    else if (p === 'high' || p === 'medium') cls = 'bg-amber-100 text-amber-800';
    return `<span class="text-[9px] font-black uppercase px-1.5 py-0.5 rounded ${cls}">${escapeHtml(p)}</span>`;
}

function hasAdvancedMarkers() {
    return typeof google !== 'undefined' && google.maps && google.maps.marker && typeof google.maps.marker.AdvancedMarkerElement === 'function';
}

function createMapPinElement(fillColor, iconName, strokeColor = '#ffffff', strokeWeight = 1.5) {
    const wrap = document.createElement('div');
    wrap.style.cssText = 'position:relative;width:34px;height:42px;cursor:pointer;touch-action:manipulation;transform:translateY(2px);';
    const ns = 'http://www.w3.org/2000/svg';
    const svg = document.createElementNS(ns, 'svg');
    svg.setAttribute('viewBox', '0 0 24 28');
    svg.setAttribute('width', '32');
    svg.setAttribute('height', '40');
    svg.style.display = 'block';
    const path = document.createElementNS(ns, 'path');
    path.setAttribute('d', 'M12 1C6.48 1 2 5.48 2 11c0 7.2 10 16 10 16s10-8.8 10-16c0-5.52-4.48-10-10-10z');
    path.setAttribute('fill', fillColor);
    path.setAttribute('stroke', strokeColor);
    path.setAttribute('stroke-width', String(strokeWeight));
    svg.appendChild(path);
    wrap.appendChild(svg);

    const icon = document.createElement('span');
    icon.className = 'material-icons';
    icon.textContent = iconName;
    icon.style.cssText = 'position:absolute;top:6px;left:0;right:0;text-align:center;color:#ffffff;font-size:14px;line-height:14px;pointer-events:none;';
    wrap.appendChild(icon);

    wrap._pinPath = path;
    return wrap;
}

function createMapMarker({ position, mapInstance, fillColor, iconName, strokeColor, strokeWeight, title, zIndex }) {
    if (hasAdvancedMarkers()) {
        const content = createMapPinElement(fillColor, iconName, strokeColor, strokeWeight);
        const opts = { position, map: mapInstance, content, gmpClickable: true };
        if (title) opts.title = title;
        if (zIndex !== undefined) opts.zIndex = zIndex;
        const m = new google.maps.marker.AdvancedMarkerElement(opts);
        m._pinPath = content._pinPath;
        return m;
    }
    const opts = {
        position,
        map: mapInstance,
        label: { fontFamily: 'Material Icons', text: iconName, color: 'white', fontSize: '14px' },
        icon: {
            path: 'M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z',
            fillColor, fillOpacity: 1, strokeWeight, strokeColor, scale: 1.8, labelOrigin: new google.maps.Point(12, 9)
        }
    };
    if (title) opts.title = title;
    if (zIndex !== undefined) opts.zIndex = zIndex;
    return new google.maps.Marker(opts);
}

function setMarkerOnMap(marker, targetMap) {
    if (!marker) return;
    if (typeof marker.setMap === 'function') {
        marker.setMap(targetMap);
    } else {
        marker.map = targetMap;
    }
}

function setMarkerSelectedStyle(entry, strokeColor, strokeWeight) {
    if (!entry || !entry.marker) return;
    if (entry.marker._pinPath) {
        entry.marker._pinPath.setAttribute('stroke', strokeColor);
        entry.marker._pinPath.setAttribute('stroke-width', String(strokeWeight));
    } else if (typeof entry.marker.setOptions === 'function' && entry.marker.icon) {
        entry.marker.setOptions({ icon: { ...entry.marker.icon, strokeColor, strokeWeight } });
    }
}

function setEntryVisibility(entry, visible) {
    if (!entry) return;
    entry.visible = visible;
    if (typeof entry.marker.setVisible === 'function') {
        entry.marker.setVisible(visible);
        entry.marker.setMap(visible ? map : null);
    } else {
        entry.marker.map = visible ? map : null;
    }
}

function openMarkerInfo(entry) {
    if (!entry || !entry.infoWindow || !entry.marker) return;
    if (hasAdvancedMarkers()) {
        entry.infoWindow.open({ anchor: entry.marker, map });
    } else {
        entry.infoWindow.open(map, entry.marker);
    }
}

function togglePopupTransparency() {
    const isTransparent = document.getElementById('transparentPopupsToggle').checked;
    document.body.classList.toggle('opaque-popups', !isTransparent);
    try {
        localStorage.setItem('transparentPopups', isTransparent ? '1' : '0');
    } catch (e) {}
}

function loadPopupTransparency() {
    let isTransparent = true;
    try {
        const saved = localStorage.getItem('transparentPopups');
        if (saved !== null) isTransparent = saved === '1';
    } catch (e) {}
    const cb = document.getElementById('transparentPopupsToggle');
    if (cb) cb.checked = isTransparent;
    document.body.classList.toggle('opaque-popups', !isTransparent);
}

function saveSelectionState() {
    try {
        const panel = document.getElementById('recommendPanel');
        localStorage.setItem('dispatchSelections', JSON.stringify({
            tickets: Array.from(selectedIds),
            tasks: Array.from(selectedTaskIds),
            order: orderedRouteKeys,
            panelOpen: panel ? !panel.classList.contains('hidden') : false
        }));
    } catch (e) {}
}

function restoreSelectionState() {
    try {
        const raw = localStorage.getItem('dispatchSelections');
        if (!raw) return;
        const s = JSON.parse(raw);
        if (!s || typeof s !== 'object') return;
        if (Array.isArray(s.tickets)) {
            s.tickets.forEach(id => {
                id = String(id);
                if (!ticketById.has(id)) return;
                selectedIds.add(id);
                const card = document.getElementById(`card-${id}`);
                const cb = document.getElementById(`check-${id}`);
                const m = markers[id];
                if (card) card.classList.add('selected');
                if (cb) cb.checked = true;
                if (m) setMarkerSelectedStyle(m, '#3b82f6', 3.5);
            });
        }
        if (Array.isArray(s.tasks)) {
            s.tasks.forEach(id => {
                id = String(id);
                if (!taskById.has(id)) return;
                selectedTaskIds.add(id);
                const card = document.getElementById(`task-card-${id}`);
                const cb = document.getElementById(`task-check-${id}`);
                const m = taskMarkers[id];
                if (card) card.classList.add('selected');
                if (cb) cb.checked = true;
                if (m) setMarkerSelectedStyle(m, '#d97706', 3.5);
            });
        }
        const validKeys = new Set([
            ...Array.from(selectedIds).map(id => 'ticket:' + id),
            ...Array.from(selectedTaskIds).map(id => 'task:' + id)
        ]);
        if (Array.isArray(s.order)) {
            orderedRouteKeys = Array.from(new Set(s.order.filter(k => validKeys.has(k))));
        } else {
            orderedRouteKeys = [];
        }
        validKeys.forEach(k => {
            if (!orderedRouteKeys.includes(k)) orderedRouteKeys.push(k);
        });
        updateSelectedCountUi(selectedIds.size + selectedTaskIds.size);
        if (s.panelOpen && (selectedIds.size + selectedTaskIds.size) > 0) {
            openRecommendPanel();
        }
    } catch (e) {}
}

const urlParams = new URLSearchParams(window.location.search);
const deepLinkTicketId = urlParams.get('ticket_id') ? String(urlParams.get('ticket_id')).trim() : null;
const deepLinkTaskId = urlParams.get('task_id') ? String(urlParams.get('task_id')).trim() : null;

function applyDeepLinkSelection() {
    if (!deepLinkTicketId && !deepLinkTaskId) return false;
    selectedIds.clear();
    selectedTaskIds.clear();
    orderedRouteKeys = [];
    stopAddedDeltas.clear();
    lastRouteMetrics = null;
    pendingAddedStopKey = null;

    if (deepLinkTicketId) {
        if (ticketById.has(deepLinkTicketId)) {
            selectedIds.add(deepLinkTicketId);
            orderedRouteKeys.push('ticket:' + deepLinkTicketId);
            const card = document.getElementById(`card-${deepLinkTicketId}`);
            const cb = document.getElementById(`check-${deepLinkTicketId}`);
            if (card) card.classList.add('selected');
            if (cb) cb.checked = true;
        }
    } else if (deepLinkTaskId) {
        if (taskById.has(deepLinkTaskId)) {
            selectedTaskIds.add(deepLinkTaskId);
            orderedRouteKeys.push('task:' + deepLinkTaskId);
            const card = document.getElementById(`task-card-${deepLinkTaskId}`);
            const cb = document.getElementById(`task-check-${deepLinkTaskId}`);
            if (card) card.classList.add('selected');
            if (cb) cb.checked = true;
        }
    }

    updateSelectedCountUi(selectedIds.size + selectedTaskIds.size);
    saveSelectionState();
    openRecommendPanel();

    if (deepLinkTicketId && !ticketById.has(deepLinkTicketId)) {
        const sEl = document.getElementById('routeSummary');
        if (sEl) sEl.textContent = `Ticket #${deepLinkTicketId} not in latest export yet (cron runs every 15 min).`;
    } else if (deepLinkTaskId && !taskById.has(deepLinkTaskId)) {
        const sEl = document.getElementById('routeSummary');
        if (sEl) sEl.textContent = `Task #${deepLinkTaskId} not in latest export yet (cron runs every 16 min).`;
    }
    return true;
}

function deepLinkFocusIfAny() {
    if (deepLinkTicketId && ticketById.has(deepLinkTicketId)) {
        focusRecommendedStop('ticket', deepLinkTicketId);
    } else if (deepLinkTaskId && taskById.has(deepLinkTaskId)) {
        focusRecommendedStop('task', deepLinkTaskId);
    }
}

function initMap() {
    loadFilters();

    const defaultDate = new Date();
    defaultDate.setDate(defaultDate.getDate() - 30);
    const dateInput = document.getElementById('dateFilterValue');
    if (dateInput && !dateInput.value) {
        dateInput.value = defaultDate.toISOString().split('T')[0];
    }
    const dateCheckbox = document.getElementById('dateFilterEnabled');
    if (dateCheckbox) {
        dateCheckbox.addEventListener('change', function() {
            dateInput.disabled = !this.checked;
        });
    }

    const taskDateInput = document.getElementById('taskDateFilterValue');
    if (taskDateInput && !taskDateInput.value) {
        taskDateInput.value = defaultDate.toISOString().split('T')[0];
    }
    const taskDateCheckbox = document.getElementById('taskDateFilterEnabled');
    if (taskDateCheckbox) {
        taskDateCheckbox.addEventListener('change', function() {
            taskDateInput.disabled = !this.checked;
        });
    }

    const savedView = (!deepLinkTicketId && !deepLinkTaskId) ? loadSavedMapView() : null;
    const mapOpts = {
        zoom: savedView ? savedView.zoom : 11,
        center: savedView ? { lat: savedView.lat, lng: savedView.lng } : { lat: WORK_DEFAULT.lat, lng: WORK_DEFAULT.lng },
        mapTypeId: 'roadmap'
    };
    if (hasAdvancedMarkers() && GOOGLE_MAP_ID) {
        mapOpts.mapId = GOOGLE_MAP_ID;
    } else {
        mapOpts.styles = [{ featureType: 'poi', elementType: 'labels', stylers: [{ visibility: 'off' }] }];
    }
    map = new google.maps.Map(document.getElementById('map'), mapOpts);
    map.addListener('idle', scheduleSaveMapView);
    const bounds = new google.maps.LatLngBounds();
    const markerArray = [];

    const usedPositions = {};
    function offsetPosition(lat, lng) {
        const key = lat.toFixed(6) + ',' + lng.toFixed(6);
        if (!usedPositions[key]) { usedPositions[key] = 0; }
        const count = usedPositions[key]++;
        if (count === 0) return { lat, lng };
        const angle = (count * 137.5) * Math.PI / 180;
        const radius = 0.0002 * Math.ceil(count / 6);
        return { lat: lat + radius * Math.cos(angle), lng: lng + radius * Math.sin(angle) };
    }

    tickets.forEach(t => {
        const pos = offsetPosition(parseFloat(t.lat), parseFloat(t.lng));
        const cfg = typeConfig[t.type_label] || typeConfig['default'];
        const baseUrl = (t.ui_url || '').replace(/\/$/, '');
        const cleanPhone = (t.customer_phone || '').replace(/[^0-9+]/g, '');

        const dateObj = t.created_at ? new Date(t.created_at) : null;
        const now = new Date();
        const daysDiff = dateObj ? Math.floor((now - dateObj) / (1000 * 60 * 60 * 24)) : 0;
        const monthsDiff = dateObj ? (now.getFullYear() - dateObj.getFullYear()) * 12 + (now.getMonth() - dateObj.getMonth()) : 0;

        let formattedDate = 'N/A';
        if (dateObj) {
            if (monthsDiff >= 12) {
                formattedDate = dateObj.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: '2-digit' });
            } else if (daysDiff > 5) {
                formattedDate = dateObj.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' });
            } else {
                formattedDate = dateObj.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
            }
        }

        const safeBaseUrl = escapeHtml(baseUrl);
        const safeTicketId = encodeURIComponent(t.ticket_id);
        const safeCustId = encodeURIComponent(t.customer_id);
        const phoneHtml = (t.customer_phone && t.customer_phone !== 'N/A')
            ? `<div class="flex items-center text-slate-900 mt-1">
                 <span class="material-icons text-[14px] mr-1 text-emerald-600">phone</span>
                 <a href="tel:${escapeHtml(cleanPhone)}" class="text-xs font-black underline hover:text-blue-600">${escapeHtml(t.customer_phone)}</a>
               </div>`
            : '';

        const marker = createMapMarker({
            position: pos,
            mapInstance: map,
            fillColor: cfg.color,
            iconName: cfg.icon,
            strokeColor: '#ffffff',
            strokeWeight: 1.2
        });

        const info = new google.maps.InfoWindow({
            content: `
            <div class="p-2 min-w-[240px] font-sans">
                <div class="flex justify-between items-center mb-1">
                    <div>${priorityBadgeHtml(t.priority)}</div>
                    <div class="text-[9px] text-slate-600 font-bold italic uppercase">${escapeHtml(formattedDate)}</div>
                </div>
                <a href="${safeBaseUrl}/admin/tickets/opened--view?id=${safeTicketId}" target="_blank" class="text-base font-bold text-blue-600 hover:underline block mb-0.5">${escapeHtml(t.subject)}</a>
                <a href="${safeBaseUrl}/admin/customers/view?id=${safeCustId}" target="_blank" class="text-sm font-black text-slate-900 hover:underline block mb-2">${escapeHtml(t.customer_name)}</a>
                <div class="space-y-1.5 mb-3">
                    <div class="text-[11px] text-slate-600"><b>Agent:</b> ${escapeHtml(t.assigned_to || 'Unassigned')}</div>
                    <div class="text-xs text-slate-800"><b>Address:</b> ${escapeHtml(t.service_address)}</div>
                    ${phoneHtml}
                </div>
                <button onclick="toggleHighlight('${escapeHtml(t.ticket_id)}')" class="w-full text-[10px] bg-blue-600 text-white font-black py-2 rounded uppercase shadow-sm hover:bg-blue-700">
                    Select for Dispatch
                </button>
            </div>`
        });

        const onTicketMarkerClick = () => {
            closeAllInfoWindows();
            openMarkerInfo(markers[t.ticket_id]);
            if (isMobileViewport()) {
                if (map) map.panTo(markers[t.ticket_id].pos);
            } else {
                scrollSidebarTo(t.ticket_id);
            }
        };
        if (hasAdvancedMarkers()) {
            marker.addEventListener('gmp-click', onTicketMarkerClick);
        } else {
            marker.addListener('click', onTicketMarkerClick);
        }

        markers[t.ticket_id] = { marker, pos, ticket: t, infoWindow: info, visible: true };
        markerArray.push(marker);
        bounds.extend(pos);
    });

    // --- TASK MARKERS ---
    tasks.forEach(tk => {
        const pos = offsetPosition(parseFloat(tk.lat), parseFloat(tk.lng));
        const baseUrl = (tk.ui_url || '').replace(/\/$/, '');
        const cleanPhone = (tk.customer_phone || '').replace(/[^0-9+]/g, '');
        const pcfg = projectConfig[tk.project] || projectConfig['default'];

        const schedDate = (tk.last_status_changed || tk.created_at)
            ? new Date(tk.last_status_changed || tk.created_at).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' })
            : 'No Date';

        const safeBaseUrl = escapeHtml(baseUrl);
        const safeTaskId = encodeURIComponent(tk.task_id);
        const phoneHtml = (tk.customer_phone && tk.customer_phone !== 'N/A')
            ? `<div class="flex items-center text-slate-900 mt-1">
                 <span class="material-icons text-[14px] mr-1 text-emerald-600">phone</span>
                 <a href="tel:${escapeHtml(cleanPhone)}" class="text-xs font-black underline hover:text-blue-600">${escapeHtml(tk.customer_phone)}</a>
               </div>`
            : '';

        const customerHtml = tk.related_customer_id
            ? `<a href="${safeBaseUrl}/admin/customers/view?id=${encodeURIComponent(tk.related_customer_id)}" target="_blank" class="text-sm font-black text-slate-900 hover:underline block mb-2">${escapeHtml(tk.customer_name)}</a>`
            : '<span class="text-sm text-slate-400 block mb-2">No linked customer</span>';

        const marker = createMapMarker({
            position: pos,
            mapInstance: map,
            fillColor: pcfg.color,
            iconName: pcfg.icon,
            strokeColor: '#ffffff',
            strokeWeight: 1.6
        });

        const info = new google.maps.InfoWindow({
            content: `
            <div class="p-2 min-w-[240px] font-sans">
                <div class="flex justify-between items-center mb-1">
                    <div class="flex items-center gap-1">${priorityBadgeHtml(tk.priority)} <span class="text-[9px] font-black uppercase" style="color:${escapeHtml(pcfg.color)}">${escapeHtml(tk.project)}</span></div>
                    <div class="text-[9px] text-slate-600 font-bold italic uppercase">${escapeHtml(schedDate)}</div>
                </div>
                <a href="${safeBaseUrl}/admin/scheduling/tasks--view?id=${safeTaskId}" target="_blank" class="text-base font-bold text-amber-700 hover:underline block mb-0.5">${escapeHtml(tk.title)}</a>
                ${customerHtml}
                <div class="space-y-1.5 mb-3">
                    <div class="text-[11px] text-slate-600"><b>Assignee:</b> ${escapeHtml(tk.assignee || 'Unassigned')}</div>
                    <div class="text-xs text-slate-800"><b>Address:</b> ${escapeHtml(tk.address)}</div>
                    ${phoneHtml}
                </div>
                <button onclick="toggleTaskHighlight('${escapeHtml(tk.task_id)}')" class="w-full text-[10px] text-white font-black py-2 rounded uppercase shadow-sm" style="background:${escapeHtml(pcfg.color)}">
                    Select for Dispatch
                </button>
            </div>`
        });

        const onTaskMarkerClick = () => {
            closeAllInfoWindows();
            openMarkerInfo(taskMarkers[tk.task_id]);
            if (isMobileViewport()) {
                if (map) map.panTo(taskMarkers[tk.task_id].pos);
            } else {
                scrollTaskSidebarTo(tk.task_id);
            }
        };
        if (hasAdvancedMarkers()) {
            marker.addEventListener('gmp-click', onTaskMarkerClick);
        } else {
            marker.addListener('click', onTaskMarkerClick);
        }

        taskMarkers[tk.task_id] = { marker, pos, task: tk, infoWindow: info, visible: true };
        markerArray.push(marker);
        bounds.extend(pos);
    });

    if (typeof markerClusterer !== 'undefined' && markerClusterer.MarkerClusterer) {
        markerCluster = new markerClusterer.MarkerClusterer({
            map,
            markers: markerArray,
            renderer: {
                render: ({ count, position }) => {
                    if (hasAdvancedMarkers()) {
                        const badge = document.createElement('div');
                        badge.style.cssText = 'width:46px;height:46px;border-radius:9999px;background:#3b82f6;border:3px solid #ffffff;color:#ffffff;font-family:Arial,sans-serif;font-size:15px;font-weight:700;display:flex;align-items:center;justify-content:center;box-shadow:0 2px 6px rgba(0,0,0,0.3);cursor:pointer;';
                        badge.textContent = String(count);
                        const clusterMarker = new google.maps.marker.AdvancedMarkerElement({
                            position,
                            content: badge,
                            zIndex: 10000 + count
                        });
                        // Delegate markerclusterer's internal addListener('click') to gmp-click
                        clusterMarker.addListener = function (evt, fn) {
                            this.addEventListener(evt === 'click' ? 'gmp-click' : evt, fn);
                        };
                        return clusterMarker;
                    }
                    return new google.maps.Marker({
                        position,
                        icon: {
                            url: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(`
                                <svg xmlns="http://www.w3.org/2000/svg" width="50" height="50">
                                    <circle cx="25" cy="25" r="22" fill="#3b82f6" stroke="white" stroke-width="3"/>
                                    <text x="25" y="32" text-anchor="middle" fill="white" font-family="Arial" font-size="16" font-weight="bold">${count}</text>
                                </svg>
                            `)}`,
                            scaledSize: new google.maps.Size(50, 50)
                        },
                        label: undefined,
                        zIndex: 10000 + count
                    });
                }
            }
        });
    }

    if (tickets.length && !deepLinkTicketId && !deepLinkTaskId && !savedView) map.fitBounds(bounds);
    loadCustomOrigin();
    restoreSelectionState();
    applyFilters();
    applySorting();
    applyTaskSorting();
    deepLinkFocusIfAny();
}

function saveFilters() {
    const getUnchecked = (cls) => Array.from(document.querySelectorAll('.' + cls + ':not(:checked)')).map(cb => cb.value);
    const preferences = {
        filterVersion: 2,
        uncheckedAgents: getUnchecked('agent-checkbox'),
        uncheckedStatuses: getUnchecked('status-checkbox'),
        uncheckedTypes: getUnchecked('type-checkbox'),
        uncheckedPriorities: getUnchecked('priority-checkbox'),
        noAddressOnly: document.getElementById('noAddressOnlyToggle').checked,
        sortBy: document.getElementById('sortBy') ? document.getElementById('sortBy').value : 'priority',
        dateFilterEnabled: document.getElementById('dateFilterEnabled').checked,
        dateFilterValue: document.getElementById('dateFilterValue').value,
        uncheckedRouters: getUnchecked('router-checkbox'),
        uncheckedTaskAssignees: getUnchecked('task-assignee-checkbox'),
        uncheckedTaskPriorities: getUnchecked('task-priority-checkbox'),
        uncheckedTaskProjects: getUnchecked('task-project-checkbox'),
        uncheckedTaskLocations: getUnchecked('task-location-checkbox'),
        taskSortBy: document.getElementById('taskSortBy') ? document.getElementById('taskSortBy').value : 'priority',
        taskDateFilterEnabled: document.getElementById('taskDateFilterEnabled').checked,
        taskDateFilterValue: document.getElementById('taskDateFilterValue').value,
        showTickets: document.getElementById('showTicketsToggle').checked,
        showTasks: document.getElementById('showTasksToggle').checked
    };
    localStorage.setItem('ticketMapFilters', JSON.stringify(preferences));
}

function resetAllFilters() {
    localStorage.removeItem('ticketMapFilters');
    document.querySelectorAll('.filter-cb, .task-filter-cb').forEach(cb => { cb.checked = true; });
    document.getElementById('tSearch').value = '';
    document.getElementById('taskSearch').value = '';
    document.getElementById('routerSearch').value = '';
    filterRouterList();
    document.getElementById('noAddressOnlyToggle').checked = false;
    document.getElementById('showTicketsToggle').checked = true;
    document.getElementById('showTasksToggle').checked = true;
    const dateCb = document.getElementById('dateFilterEnabled');
    const dateVal = document.getElementById('dateFilterValue');
    if (dateCb && dateVal) { dateCb.checked = false; dateVal.disabled = true; }
    const taskDateCb = document.getElementById('taskDateFilterEnabled');
    const taskDateVal = document.getElementById('taskDateFilterValue');
    if (taskDateCb && taskDateVal) { taskDateCb.checked = false; taskDateVal.disabled = true; }
    if (document.getElementById('sortBy')) document.getElementById('sortBy').value = 'priority';
    if (document.getElementById('taskSortBy')) document.getElementById('taskSortBy').value = 'priority';
    applySorting();
    applyTaskSorting();
    applyFilters();
}

function loadFilters() {
    const saved = localStorage.getItem('ticketMapFilters');
    if (!saved) return;
    let prefs;
    try {
        prefs = JSON.parse(saved);
    } catch (e) {
        localStorage.removeItem('ticketMapFilters');
        return;
    }
    if (!prefs || typeof prefs !== 'object') return;

    if (prefs.filterVersion === 2) {
        const setUncheckedBoxes = (cls, uncheckedValues) => {
            if (!Array.isArray(uncheckedValues)) return;
            document.querySelectorAll('.' + cls).forEach(cb => {
                cb.checked = !uncheckedValues.includes(cb.value);
            });
        };

        setUncheckedBoxes('agent-checkbox', prefs.uncheckedAgents);
        setUncheckedBoxes('status-checkbox', prefs.uncheckedStatuses);
        setUncheckedBoxes('type-checkbox', prefs.uncheckedTypes);
        setUncheckedBoxes('priority-checkbox', prefs.uncheckedPriorities);
        setUncheckedBoxes('router-checkbox', prefs.uncheckedRouters);

        setUncheckedBoxes('task-assignee-checkbox', prefs.uncheckedTaskAssignees);
        setUncheckedBoxes('task-priority-checkbox', prefs.uncheckedTaskPriorities);
        setUncheckedBoxes('task-project-checkbox', prefs.uncheckedTaskProjects);
        setUncheckedBoxes('task-location-checkbox', prefs.uncheckedTaskLocations);
    }

    if (prefs.noAddressOnly !== undefined) {
        document.getElementById('noAddressOnlyToggle').checked = prefs.noAddressOnly;
    }
    if (prefs.sortBy && document.getElementById('sortBy')) {
        document.getElementById('sortBy').value = prefs.sortBy;
    }
    if (prefs.dateFilterEnabled !== undefined) {
        document.getElementById('dateFilterEnabled').checked = prefs.dateFilterEnabled;
    }
    if (prefs.dateFilterValue) {
        document.getElementById('dateFilterValue').value = prefs.dateFilterValue;
    }
    const dateCheckbox = document.getElementById('dateFilterEnabled');
    const dateInput = document.getElementById('dateFilterValue');
    if (dateCheckbox && dateInput) {
        dateInput.disabled = !dateCheckbox.checked;
    }
    if (prefs.taskSortBy && document.getElementById('taskSortBy')) {
        document.getElementById('taskSortBy').value = prefs.taskSortBy;
    }
    if (prefs.taskDateFilterEnabled !== undefined) {
        document.getElementById('taskDateFilterEnabled').checked = prefs.taskDateFilterEnabled;
    }
    if (prefs.taskDateFilterValue) {
        document.getElementById('taskDateFilterValue').value = prefs.taskDateFilterValue;
    }
    const taskDateCheckbox = document.getElementById('taskDateFilterEnabled');
    const taskDateInput = document.getElementById('taskDateFilterValue');
    if (taskDateCheckbox && taskDateInput) {
        taskDateInput.disabled = !taskDateCheckbox.checked;
    }
    if (prefs.showTickets !== undefined) {
        document.getElementById('showTicketsToggle').checked = prefs.showTickets;
    }
    if (prefs.showTasks !== undefined) {
        document.getElementById('showTasksToggle').checked = prefs.showTasks;
    }
}

function searchMapLocation() {
    const input = document.getElementById('mapSearchInput').value;
    if (!input) return;
    const coordsRegex = /^(-?\d+(\.\d+)?),\s*(-?\d+(\.\d+)?)$/;
    const match = input.match(coordsRegex);
    if (match) {
        placeSearchMarker({ lat: parseFloat(match[1]), lng: parseFloat(match[3]) });
    } else {
        const geocoder = new google.maps.Geocoder();
        geocoder.geocode({ address: input, region: GEOCODE_REGION }, (results, status) => {
            if (status === 'OK' && results.length > 0) {
                placeSearchMarker(results[0].geometry.location);
            } else {
                console.error('Geocode failed:', status);
                alert('Address not found: ' + status);
            }
        });
    }
}

function placeSearchMarker(location) {
    if (searchMarker) setMarkerOnMap(searchMarker, null);
    map.panTo(location);
    map.setZoom(17);
    const coords = {
        lat: typeof location.lat === 'function' ? location.lat() : +location.lat,
        lng: typeof location.lng === 'function' ? location.lng() : +location.lng
    };
    if (hasAdvancedMarkers()) {
        searchMarker = new google.maps.marker.AdvancedMarkerElement({ position: coords, map: map });
    } else {
        searchMarker = new google.maps.Marker({ position: coords, map: map, animation: google.maps.Animation.DROP });
    }
    searchMarker._pos = coords;
    if (isMobileViewport()) {
        const searchBox = document.getElementById('mapSearchContainer');
        if (searchBox) searchBox.classList.remove('mobile-search-open');
    }
}

function toggleHighlight(id) {
    id = String(id);
    const card = document.getElementById(`card-${id}`);
    const checkbox = document.getElementById(`check-${id}`);
    const m = markers[id];
    let added = false;
    if (selectedIds.has(id)) {
        selectedIds.delete(id);
        removeFromOrderedRoute('ticket', id);
        stopAddedDeltas.delete('ticket:' + id);
        if (card) card.classList.remove('selected');
        if (checkbox) checkbox.checked = false;
        if (m) setMarkerSelectedStyle(m, '#ffffff', 1.2);
    } else {
        selectedIds.add(id);
        insertStopAtBestPosition('ticket', id);
        added = true;
        pendingAddedStopKey = 'ticket:' + id;
        if (card) card.classList.add('selected');
        if (checkbox) checkbox.checked = true;
        if (m) setMarkerSelectedStyle(m, '#3b82f6', 3.5);
    }
    updateSelectedCountUi(selectedIds.size + selectedTaskIds.size);
    saveSelectionState();
    if (added && document.getElementById('recommendPanel').classList.contains('hidden')) {
        openRecommendPanel();
    } else {
        scheduleRecalcSuggestions();
    }
}

function applyFilters() {
    const search = document.getElementById('tSearch').value.toLowerCase();
    const selRouters = Array.from(document.querySelectorAll('.router-checkbox:checked')).map(cb => cb.value);
    const allRouters = document.querySelectorAll('.router-checkbox').length;
    const routerFilterActive = selRouters.length < allRouters;
    const selAgents = Array.from(document.querySelectorAll('.agent-checkbox:checked')).map(cb => cb.value);
    const selStatuses = Array.from(document.querySelectorAll('.status-checkbox:checked')).map(cb => cb.value);
    const selTypes = Array.from(document.querySelectorAll('.type-checkbox:checked')).map(cb => cb.value);
    const selPriorities = Array.from(document.querySelectorAll('.priority-checkbox:checked')).map(cb => cb.value);
    const noAddressToggle = document.getElementById('noAddressOnlyToggle').checked;
    const showTickets = document.getElementById('showTicketsToggle').checked;
    const showTasks = document.getElementById('showTasksToggle').checked;

    const dateFilterEnabled = document.getElementById('dateFilterEnabled').checked;
    const dateFilterValue = document.getElementById('dateFilterValue').value;
    let filterDate = null;
    if (dateFilterEnabled && dateFilterValue) {
        filterDate = new Date(dateFilterValue);
        filterDate.setHours(0, 0, 0, 0);
    }

    let visibleMarkers = 0;
    let noAddressCount = 0;

    document.querySelectorAll('.ticket-card').forEach(card => {
        const ticketId = card.id.replace('card-', '');
        const m = markers[ticketId];
        const hasAddr = card.dataset.hasAddress === '1';

        let passesFilters = selAgents.includes(card.dataset.agent) && selStatuses.includes(card.dataset.status) &&
            selTypes.includes(card.dataset.type) && selPriorities.includes(card.dataset.priority) &&
            card.innerText.toLowerCase().includes(search);

        if (passesFilters && routerFilterActive) {
            const cardRouter = card.dataset.router || '';
            if (!selRouters.includes(cardRouter)) passesFilters = false;
        }

        if (passesFilters && dateFilterEnabled && filterDate && m && m.ticket.created_at) {
            const ticketDate = new Date(m.ticket.created_at);
            ticketDate.setHours(0, 0, 0, 0);
            if (ticketDate < filterDate) passesFilters = false;
        }

        if (passesFilters && !hasAddr) noAddressCount++;

        let visible = false;
        if (passesFilters) {
            if (hasAddr && showTickets) visible = true;
            if (!hasAddr && noAddressToggle) visible = true;
        }

        card.style.display = visible ? 'block' : 'none';
        if (m) setEntryVisibility(m, visible);

        if (visible && hasAddr) visibleMarkers++;
    });

    Object.values(taskMarkers).forEach(m => {
        if (!showTasks && !noAddressToggle) {
            setEntryVisibility(m, false);
        }
    });

    applyTaskFiltersInternal(showTasks, noAddressToggle);

    document.querySelectorAll('.task-card').forEach(card => {
        const hasAddr = card.dataset.hasAddress === '1';
        if (!hasAddr && card.style.display !== 'none') noAddressCount++;
    });
    Object.values(taskMarkers).forEach(m => {
        if (m.visible) visibleMarkers++;
    });

    rebuildCluster();

    document.getElementById('headerMarkerCount').innerText = visibleMarkers;
    document.getElementById('headerNoAddressCount').innerText = noAddressCount;

    updateFilterCounts();
    saveFilters();
    scheduleRecalcSuggestions();
}

function updateVisibleCounts() {
    let visibleMarkers = 0;
    let noAddressCount = 0;
    Object.values(markers).forEach(m => {
        if (m.visible) visibleMarkers++;
    });
    Object.values(taskMarkers).forEach(m => {
        if (m.visible) visibleMarkers++;
    });
    document.querySelectorAll('.ticket-card').forEach(card => {
        if (card.dataset.hasAddress !== '1' && card.style.display !== 'none') noAddressCount++;
    });
    document.querySelectorAll('.task-card').forEach(card => {
        if (card.dataset.hasAddress !== '1' && card.style.display !== 'none') noAddressCount++;
    });
    document.getElementById('headerMarkerCount').innerText = visibleMarkers;
    document.getElementById('headerNoAddressCount').innerText = noAddressCount;
}

function scrollSidebarTo(id) {
    const listPanel = document.getElementById('listPanel');
    if (listPanel && listPanel.classList.contains('panel-collapsed')) return;
    const card = document.getElementById(`card-${id}`);
    if (card) {
        if (activeLayer !== 'tickets') switchLayer('tickets');
        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        card.classList.add('flash-highlight');
        setTimeout(() => card.classList.remove('flash-highlight'), 1500);
    }
}

function handleSidebarCardClick(id, event) {
    const m = markers[id];
    if (m) {
        map.panTo(m.pos);
        map.setZoom(16);
        closeAllInfoWindows();
        openMarkerInfo(m);
    }
}

function clearSelections() {
    selectedIds.forEach(id => {
        const card = document.getElementById(`card-${id}`);
        const cb = document.getElementById(`check-${id}`);
        const m = markers[id];
        if (card) card.classList.remove('selected');
        if (cb) cb.checked = false;
        if (m) setMarkerSelectedStyle(m, '#ffffff', 1.2);
    });
    selectedTaskIds.forEach(id => {
        const card = document.getElementById(`task-card-${id}`);
        const cb = document.getElementById(`task-check-${id}`);
        const m = taskMarkers[id];
        if (card) card.classList.remove('selected');
        if (cb) cb.checked = false;
        if (m) setMarkerSelectedStyle(m, '#ffffff', 1.6);
    });
    selectedIds.clear();
    selectedTaskIds.clear();
    orderedRouteKeys = [];
    stopAddedDeltas.clear();
    lastRouteMetrics = null;
    pendingAddedStopKey = null;
    updateSelectedCountUi(0);
    saveSelectionState();
    scheduleRecalcSuggestions();
}

function closeAllInfoWindows() {
    Object.values(markers).forEach(m => m.infoWindow.close());
    Object.values(taskMarkers).forEach(m => m.infoWindow.close());
}

function toggleGroup(cls) {
    const cbs = document.querySelectorAll('.' + cls);
    const allChecked = Array.from(cbs).every(c => c.checked);
    cbs.forEach(c => c.checked = !allChecked);
    if (cls.startsWith('task-')) {
        applyTaskFilters();
    } else {
        applyFilters();
    }
}

function filterRouterList() {
    const search = document.getElementById('routerSearch').value.toLowerCase();
    document.querySelectorAll('.router-option').forEach(label => {
        const text = label.textContent.toLowerCase();
        label.style.display = text.includes(search) ? '' : 'none';
    });
}

function toggleFilterPanel() {
    const panel = document.getElementById('filterPanel');
    const icon = document.getElementById('filterToggleIcon');
    const isCollapsed = panel.classList.toggle('panel-collapsed');
    if (icon) icon.textContent = isCollapsed ? 'chevron_right' : 'chevron_left';
    if (!isCollapsed && isMobileViewport()) {
        const listPanel = document.getElementById('listPanel');
        const listIcon = document.getElementById('listToggleIcon');
        if (listPanel) listPanel.classList.add('panel-collapsed');
        if (listIcon) listIcon.textContent = 'chevron_left';
    }
}

function toggleListPanel() {
    const panel = document.getElementById('listPanel');
    const icon = document.getElementById('listToggleIcon');
    const isCollapsed = panel.classList.toggle('panel-collapsed');
    if (icon) icon.textContent = isCollapsed ? 'chevron_left' : 'chevron_right';
    if (!isCollapsed && isMobileViewport()) {
        const filterPanel = document.getElementById('filterPanel');
        const filterIcon = document.getElementById('filterToggleIcon');
        if (filterPanel) filterPanel.classList.add('panel-collapsed');
        if (filterIcon) filterIcon.textContent = 'chevron_right';
    }
}

function fitToVisibleMarkers() {
    const bounds = new google.maps.LatLngBounds();
    let hasVisibleMarkers = false;

    Object.values(markers).forEach(m => {
        if (m.visible) { bounds.extend(m.pos); hasVisibleMarkers = true; }
    });
    Object.values(taskMarkers).forEach(m => {
        if (m.visible) { bounds.extend(m.pos); hasVisibleMarkers = true; }
    });

    if (hasVisibleMarkers) {
        map.fitBounds(bounds);
    } else {
        alert('No visible markers to fit.');
    }
}

function updateFilterCounts() {
    const countByAgent = {};
    const countByPriority = {};
    const countByType = {};
    const countByStatus = {};

    document.querySelectorAll('.ticket-card').forEach(card => {
        if (card.style.display !== 'none') {
            const agent = card.dataset.agent;
            const priority = card.dataset.priority;
            const type = card.dataset.type;
            const status = card.dataset.status;

            countByAgent[agent] = (countByAgent[agent] || 0) + 1;
            countByPriority[priority] = (countByPriority[priority] || 0) + 1;
            countByType[type] = (countByType[type] || 0) + 1;
            countByStatus[status] = (countByStatus[status] || 0) + 1;
        }
    });

    const applyTicketBadges = (cls, mapObj) => {
        document.querySelectorAll('.' + cls).forEach(cb => {
            const count = mapObj[cb.value] || 0;
            const label = cb.parentElement;
            const existingCount = label.querySelector('.count-badge');
            if (existingCount) existingCount.remove();
            if (count > 0) {
                const badge = document.createElement('span');
                badge.className = 'count-badge ml-auto text-[9px] bg-blue-100 text-blue-700 px-1.5 py-0.5 rounded font-bold';
                badge.textContent = count;
                label.appendChild(badge);
            }
        });
    };
    applyTicketBadges('agent-checkbox', countByAgent);
    applyTicketBadges('priority-checkbox', countByPriority);
    applyTicketBadges('type-checkbox', countByType);
    applyTicketBadges('status-checkbox', countByStatus);
}

function applySorting() {
    const sortBy = document.getElementById('sortBy').value;
    const ticketList = document.getElementById('ticketList');
    const cards = Array.from(ticketList.querySelectorAll('.ticket-card'));

    cards.sort((a, b) => {
        const idA = a.id.replace('card-', '');
        const idB = b.id.replace('card-', '');

        switch (sortBy) {
            case 'priority': {
                const priorityOrder = { urgent: 1, high: 2, medium: 3, normal: 4, low: 5 };
                const pA = priorityOrder[a.dataset.priority.toLowerCase()] || 6;
                const pB = priorityOrder[b.dataset.priority.toLowerCase()] || 6;
                return pA !== pB ? pA - pB : parseInt(idB) - parseInt(idA);
            }
            case 'created_newest':
                return (b.dataset.createdAt ? new Date(b.dataset.createdAt) : new Date(0)) - (a.dataset.createdAt ? new Date(a.dataset.createdAt) : new Date(0));
            case 'created_oldest':
                return (a.dataset.createdAt ? new Date(a.dataset.createdAt) : new Date(0)) - (b.dataset.createdAt ? new Date(b.dataset.createdAt) : new Date(0));
            case 'customer_name':
                return (a.dataset.customerName || '').localeCompare(b.dataset.customerName || '');
            case 'ticket_id':
                return parseInt(idB) - parseInt(idA);
            default:
                return 0;
        }
    });
    cards.forEach(card => ticketList.appendChild(card));
}

function onTicketToggle() {
    const ticketsOn = document.getElementById('showTicketsToggle').checked;
    const tasksOn = document.getElementById('showTasksToggle').checked;
    if (ticketsOn) {
        switchLayer('tickets');
    } else if (tasksOn) {
        switchLayer('tasks');
    }
    applyFilters();
}

function onTaskToggle() {
    const ticketsOn = document.getElementById('showTicketsToggle').checked;
    const tasksOn = document.getElementById('showTasksToggle').checked;
    if (tasksOn) {
        switchLayer('tasks');
    } else if (ticketsOn) {
        switchLayer('tickets');
    }
    applyFilters();
}

function switchLayer(layer) {
    activeLayer = layer;
    const tabTickets = document.getElementById('tabTickets');
    const tabTasks = document.getElementById('tabTasks');
    const ticketFilters = document.getElementById('ticketFilters');
    const taskFilters = document.getElementById('taskFilters');
    const ticketList = document.getElementById('ticketList');
    const taskList = document.getElementById('taskList');

    if (layer === 'tickets') {
        tabTickets.classList.add('border-blue-600', 'text-blue-600', 'bg-white');
        tabTickets.classList.remove('border-transparent', 'text-slate-400');
        tabTasks.classList.remove('border-amber-600', 'text-amber-600', 'bg-white');
        tabTasks.classList.add('border-transparent', 'text-slate-400');
        ticketFilters.classList.remove('hidden');
        taskFilters.classList.add('hidden');
        ticketList.classList.remove('hidden');
        taskList.classList.add('hidden');
    } else {
        tabTasks.classList.add('border-amber-600', 'text-amber-600', 'bg-white');
        tabTasks.classList.remove('border-transparent', 'text-slate-400');
        tabTickets.classList.remove('border-blue-600', 'text-blue-600', 'bg-white');
        tabTickets.classList.add('border-transparent', 'text-slate-400');
        taskFilters.classList.remove('hidden');
        ticketFilters.classList.add('hidden');
        taskList.classList.remove('hidden');
        ticketList.classList.add('hidden');
        applyTaskFilters();
    }
}

function applyTaskFilters() {
    const showTasks = document.getElementById('showTasksToggle').checked;
    const noAddressToggle = document.getElementById('noAddressOnlyToggle').checked;
    applyTaskFiltersInternal(showTasks, noAddressToggle);
    rebuildCluster();
    updateVisibleCounts();
    saveFilters();
    scheduleRecalcSuggestions();
}

function applyTaskFiltersInternal(showTasks, noAddressToggle) {
    const search = document.getElementById('taskSearch').value.toLowerCase();
    const selAssignees = Array.from(document.querySelectorAll('.task-assignee-checkbox:checked')).map(cb => cb.value);
    const selPriorities = Array.from(document.querySelectorAll('.task-priority-checkbox:checked')).map(cb => cb.value);
    const selProjects = Array.from(document.querySelectorAll('.task-project-checkbox:checked')).map(cb => cb.value);
    const selLocations = Array.from(document.querySelectorAll('.task-location-checkbox:checked')).map(cb => cb.value);

    const taskDateEnabled = document.getElementById('taskDateFilterEnabled').checked;
    const taskDateValue = document.getElementById('taskDateFilterValue').value;
    let taskFilterDate = null;
    if (taskDateEnabled && taskDateValue) {
        taskFilterDate = new Date(taskDateValue);
        taskFilterDate.setHours(0, 0, 0, 0);
    }

    document.querySelectorAll('.task-card').forEach(card => {
        const taskId = card.id.replace('task-card-', '');
        const m = taskMarkers[taskId];
        const hasAddr = card.dataset.hasAddress === '1';

        let passesFilters = selAssignees.includes(card.dataset.assignee) &&
            selPriorities.includes(card.dataset.priority) &&
            (selProjects.includes(card.dataset.project) || !card.dataset.project) &&
            (selLocations.includes(card.dataset.location) || !card.dataset.location) &&
            card.innerText.toLowerCase().includes(search);

        if (passesFilters && taskDateEnabled && taskFilterDate && card.dataset.scheduled) {
            const taskDate = new Date(card.dataset.scheduled);
            taskDate.setHours(0, 0, 0, 0);
            if (taskDate < taskFilterDate) passesFilters = false;
        }

        let visible = false;
        if (passesFilters) {
            if (hasAddr && showTasks) visible = true;
            if (!hasAddr && noAddressToggle) visible = true;
        }

        card.style.display = visible ? 'block' : 'none';
        if (m) setEntryVisibility(m, visible);
    });
    updateTaskFilterCounts();
}

function updateTaskFilterCounts() {
    const countByProj = {}, countByAssig = {}, countByPrio = {}, countByLoc = {};
    document.querySelectorAll('.task-card').forEach(card => {
        if (card.style.display !== 'none') {
            const p = card.dataset.project || '';
            const a = card.dataset.assignee || '';
            const pr = card.dataset.priority || '';
            const l = card.dataset.location || '';
            countByProj[p] = (countByProj[p] || 0) + 1;
            countByAssig[a] = (countByAssig[a] || 0) + 1;
            countByPrio[pr] = (countByPrio[pr] || 0) + 1;
            countByLoc[l] = (countByLoc[l] || 0) + 1;
        }
    });
    const applyBadges = (cls, mapObj) => {
        document.querySelectorAll('.' + cls).forEach(cb => {
            const count = mapObj[cb.value] || 0;
            const label = cb.parentElement;
            const existing = label.querySelector('.count-badge');
            if (existing) existing.remove();
            if (count > 0) {
                const badge = document.createElement('span');
                badge.className = 'count-badge ml-auto text-[9px] bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded font-bold';
                badge.textContent = count;
                label.appendChild(badge);
            }
        });
    };
    applyBadges('task-project-checkbox', countByProj);
    applyBadges('task-assignee-checkbox', countByAssig);
    applyBadges('task-priority-checkbox', countByPrio);
    applyBadges('task-location-checkbox', countByLoc);
}

function toggleTaskHighlight(id) {
    id = String(id);
    const card = document.getElementById(`task-card-${id}`);
    const checkbox = document.getElementById(`task-check-${id}`);
    const m = taskMarkers[id];
    let added = false;
    if (selectedTaskIds.has(id)) {
        selectedTaskIds.delete(id);
        removeFromOrderedRoute('task', id);
        stopAddedDeltas.delete('task:' + id);
        if (card) card.classList.remove('selected');
        if (checkbox) checkbox.checked = false;
        if (m) setMarkerSelectedStyle(m, '#ffffff', 1.6);
    } else {
        selectedTaskIds.add(id);
        insertStopAtBestPosition('task', id);
        added = true;
        pendingAddedStopKey = 'task:' + id;
        if (card) card.classList.add('selected');
        if (checkbox) checkbox.checked = true;
        if (m) setMarkerSelectedStyle(m, '#d97706', 3.5);
    }
    updateSelectedCountUi(selectedIds.size + selectedTaskIds.size);
    saveSelectionState();
    if (added && document.getElementById('recommendPanel').classList.contains('hidden')) {
        openRecommendPanel();
    } else {
        scheduleRecalcSuggestions();
    }
}

function handleTaskCardClick(id, event) {
    const m = taskMarkers[id];
    if (m) {
        map.panTo(m.pos);
        map.setZoom(16);
        closeAllInfoWindows();
        openMarkerInfo(m);
    }
}

function scrollTaskSidebarTo(id) {
    const listPanel = document.getElementById('listPanel');
    if (listPanel && listPanel.classList.contains('panel-collapsed')) return;
    const card = document.getElementById(`task-card-${id}`);
    if (card) {
        if (activeLayer !== 'tasks') switchLayer('tasks');
        card.scrollIntoView({ behavior: 'smooth', block: 'center' });
        card.classList.add('flash-highlight');
        setTimeout(() => card.classList.remove('flash-highlight'), 1500);
    }
}

async function pollForUpdates() {
    try {
        const [tRes, kRes] = await Promise.all([
            fetch('ticket_api.php', { cache: 'no-store' }),
            fetch('task_api.php', { cache: 'no-store' })
        ]);
        if (!tRes.ok || !kRes.ok) return;
        const [tData, kData] = await Promise.all([tRes.json(), kRes.json()]);
        if (!Array.isArray(tData) || !Array.isArray(kData)) return;
        const maxT = tData.reduce((m, x) => Math.max(m, Number(x.ticket_id) || 0), 0);
        const maxK = kData.reduce((m, x) => Math.max(m, Number(x.task_id) || 0), 0);
        const curMaxT = tickets.reduce((m, x) => Math.max(m, Number(x.ticket_id) || 0), 0);
        const curMaxK = tasks.reduce((m, x) => Math.max(m, Number(x.task_id) || 0), 0);
        if (tData.length !== tickets.length || kData.length !== tasks.length || maxT !== curMaxT || maxK !== curMaxK) {
            const btn = document.getElementById('refreshBannerBtn');
            if (btn) btn.classList.remove('hidden');
        }
    } catch (e) {
        // Silent ignore on transient poll errors
    }
}
setInterval(pollForUpdates, 60000);

function applyTaskSorting() {
    const sortBy = document.getElementById('taskSortBy').value;
    const taskList = document.getElementById('taskList');
    const cards = Array.from(taskList.querySelectorAll('.task-card'));

    cards.sort((a, b) => {
        const idA = a.id.replace('task-card-', '');
        const idB = b.id.replace('task-card-', '');

        switch (sortBy) {
            case 'priority': {
                const po = { urgent: 1, high: 2, medium: 3, normal: 4, low: 5 };
                return (po[a.dataset.priority.toLowerCase()] || 6) - (po[b.dataset.priority.toLowerCase()] || 6) || parseInt(idB) - parseInt(idA);
            }
            case 'scheduled_newest':
                return (b.dataset.scheduled ? new Date(b.dataset.scheduled) : new Date(0)) - (a.dataset.scheduled ? new Date(a.dataset.scheduled) : new Date(0));
            case 'scheduled_oldest':
                return (a.dataset.scheduled ? new Date(a.dataset.scheduled) : new Date(0)) - (b.dataset.scheduled ? new Date(b.dataset.scheduled) : new Date(0));
            case 'customer_name':
                return (a.dataset.customerName || '').localeCompare(b.dataset.customerName || '');
            case 'task_id':
                return parseInt(idB) - parseInt(idA);
            default:
                return 0;
        }
    });
    cards.forEach(card => taskList.appendChild(card));
    saveFilters();
}

function rebuildCluster() {
    if (!markerCluster) return;
    markerCluster.clearMarkers();
    const visible = [];
    Object.values(markers).forEach(m => {
        if (m.visible) {
            setMarkerOnMap(m.marker, map);
            visible.push(m.marker);
        }
    });
    Object.values(taskMarkers).forEach(m => {
        if (m.visible) {
            setMarkerOnMap(m.marker, map);
            visible.push(m.marker);
        }
    });
    markerCluster.addMarkers(visible);
}

document.querySelectorAll('.filter-cb').forEach(cb => cb.addEventListener('change', applyFilters));
document.getElementById('tSearch').addEventListener('input', function() {
    const el = this;
    const pos = el.selectionStart;
    clearTimeout(el._debounce);
    el._debounce = setTimeout(() => {
        applyFilters();
        el.focus();
        el.selectionStart = el.selectionEnd = pos;
    }, 150);
});
document.querySelectorAll('.task-filter-cb').forEach(cb => cb.addEventListener('change', applyTaskFilters));
document.getElementById('taskSearch').addEventListener('input', function() {
    const el = this;
    clearTimeout(el._debounce);
    el._debounce = setTimeout(() => {
        applyTaskFilters();
    }, 150);
});
const sortByEl = document.getElementById('sortBy');
if (sortByEl) {
    sortByEl.addEventListener('change', () => { applySorting(); saveFilters(); });
}

// Collapse sidebars immediately on mobile viewports (desktop stays open)
initMobileLayout();
