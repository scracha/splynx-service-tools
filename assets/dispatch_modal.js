/* Splynx Ticket Map Dashboard - Dispatch List & Calendar modal, WiFi/unit/IP lookup, 24h cache refresh, cascaded schedule & driving legs */

const JOB_DURATION_MIN = 30;
const FALLBACK_DRIVE_KMPH = 55;

let dispatchModalRows = [];
let dispatchInfoCache = {};
let dispatchInfoSeq = 0;
let dispatchInfoAbort = null;
let dispatchLegs = [];
let dispatchLegsSeq = 0;
const dispatchLegsCache = new Map();
let dispatchRowOverrides = {};
const expandedMobileCardKeys = new Set();

function toggleDispatchMobileCard(idx) {
    const row = dispatchModalRows[idx];
    if (!row) return;
    if (expandedMobileCardKeys.has(row.key)) {
        expandedMobileCardKeys.delete(row.key);
    } else {
        expandedMobileCardKeys.add(row.key);
    }
    const card = document.getElementById(`dispatch-tile-${idx}`);
    if (card) card.classList.toggle('expanded', expandedMobileCardKeys.has(row.key));
}

function stripRedactedWords(str) {
    let out = String(str ?? '');
    if (!out || !Array.isArray(DISPATCH_REDACT_WORDS) || DISPATCH_REDACT_WORDS.length === 0) {
        return out;
    }
    DISPATCH_REDACT_WORDS.forEach(word => {
        const w = String(word || '').trim();
        if (!w) return;
        const esc = w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        const startsWord = /[a-z0-9]/i.test(w[0]);
        const endsWord = /[a-z0-9]/i.test(w[w.length - 1]);
        const pattern = (startsWord && endsWord) ? `\\b${esc}\\b` : esc;
        out = out.replace(new RegExp(pattern, 'gi'), '');
    });
    return out
        .split('\n')
        .map(line => line.replace(/[ \t]{2,}/g, ' ').trim())
        .join('\n')
        .replace(/\n{3,}/g, '\n\n')
        .trim();
}

function formatDateDDMMYY(dateStr) {
    const s = String(dateStr ?? '').trim();
    if (!s || s === 'Unscheduled' || s === 'N/A' || s.startsWith('0000-00-00') || s.startsWith('-0001-')) {
        return s || 'N/A';
    }
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (m) {
        return `${m[3]}/${m[2]}/${m[1].slice(-2)}`;
    }
    const d = new Date(s);
    if (!isNaN(d.getTime())) {
        const dd = String(d.getDate()).padStart(2, '0');
        const mm = String(d.getMonth() + 1).padStart(2, '0');
        const yy = String(d.getFullYear()).slice(-2);
        return `${dd}/${mm}/${yy}`;
    }
    return s;
}

function formatTicketAge(dateStr) {
    const s = String(dateStr ?? '').trim();
    if (!s || s === 'Unscheduled' || s === 'N/A' || s.startsWith('0000-00-00') || s.startsWith('-0001-')) {
        return s || 'N/A';
    }
    let dt = null;
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (m) {
        dt = new Date(Number(m[1]), Number(m[2]) - 1, Number(m[3]));
    } else {
        const parsed = new Date(s);
        if (!isNaN(parsed.getTime())) {
            dt = new Date(parsed.getFullYear(), parsed.getMonth(), parsed.getDate());
        }
    }
    if (!dt) return s;
    const today = new Date();
    today.setHours(0, 0, 0, 0);
    const diffDays = Math.max(0, Math.round((today.getTime() - dt.getTime()) / 86400000));
    return diffDays === 1 ? '1 day' : `${diffDays} days`;
}

function isWifiOnlyNote(noteText, info) {
    let rem = String(noteText ?? '').trim();
    if (!rem || !info) return false;
    const tokens = [];
    if (info.primary_ssid) tokens.push(String(info.primary_ssid));
    if (info.ssid) tokens.push(String(info.ssid));
    if (Array.isArray(info.all_ssids)) info.all_ssids.forEach(s => { if (s) tokens.push(String(s)); });
    if (info.password) tokens.push(String(info.password));
    if (Array.isArray(info.all_passwords)) info.all_passwords.forEach(p => { if (p) tokens.push(String(p)); });
    if (tokens.length === 0) return false;

    const uniqueTokens = Array.from(new Set(tokens.filter(t => t.trim() !== ''))).sort((a, b) => b.length - a.length);
    uniqueTokens.forEach(tok => {
        const esc = tok.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        rem = rem.replace(new RegExp(esc, 'gi'), ' ');
    });
    rem = rem.replace(/\b(?:wi-?fi|wireless|wlan|ssid|network\s*name|password|passphrase|pass|pw|psk|wpa2?|key)\b/gi, ' ');
    rem = rem.replace(/[\s:=\-\/|,;()+]+/g, '');
    return rem === '';
}

function localDateYMD(d) {
    const yyyy = d.getFullYear();
    const mm = String(d.getMonth() + 1).padStart(2, '0');
    const dd = String(d.getDate()).padStart(2, '0');
    return `${yyyy}-${mm}-${dd}`;
}

function formatCompactLocalDT(dt) {
    return localDateYMD(dt).replace(/-/g, '') + 'T' +
        String(dt.getHours()).padStart(2, '0') +
        String(dt.getMinutes()).padStart(2, '0') + '00';
}

function formatHHMM(dt) {
    return String(dt.getHours()).padStart(2, '0') + ':' + String(dt.getMinutes()).padStart(2, '0');
}

function getDefaultDispatchStartDt() {
    const targetMs = Date.now() + 30 * 60000;
    const dt = new Date(targetMs);
    dt.setSeconds(0, 0);
    if (dt.getTime() < targetMs) dt.setMinutes(dt.getMinutes() + 1);
    const rem = dt.getMinutes() % 5;
    if (rem !== 0) dt.setMinutes(dt.getMinutes() + (5 - rem));
    return dt;
}

function populateDispatchCalDates(defaultDt) {
    const sel = document.getElementById('dispatchCalDateSelect');
    const custom = document.getElementById('dispatchCalCustomDate');
    if (!sel) return;
    const now = new Date();
    now.setHours(0, 0, 0, 0);
    const targetYmd = defaultDt ? localDateYMD(defaultDt) : localDateYMD(now);
    const days = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
    let html = '';
    for (let i = 0; i < 14; i++) {
        const d = new Date(now.getTime());
        d.setDate(now.getDate() + i);
        const ymd = localDateYMD(d);
        const ddmmyy = `${String(d.getDate()).padStart(2, '0')}/${String(d.getMonth() + 1).padStart(2, '0')}/${String(d.getFullYear()).slice(-2)}`;
        const prefix = i === 0 ? 'Today' : (i === 1 ? 'Tomorrow' : days[d.getDay()]);
        const label = i <= 1 ? `${prefix} (${days[d.getDay()]} ${ddmmyy})` : `${days[d.getDay()]} ${ddmmyy}`;
        html += `<option value="${ymd}">${escapeHtml(label)}</option>`;
    }
    html += '<option value="__custom__">Custom date...</option>';
    sel.innerHTML = html;
    sel.value = Array.from(sel.options).some(o => o.value === targetYmd) ? targetYmd : localDateYMD(now);
    if (custom) {
        custom.value = targetYmd;
    }
    onDispatchCalDateChange(true);
}

function populateDispatchCalTimes(defaultDt) {
    const sel = document.getElementById('dispatchCalTimeSelect');
    if (!sel) return;
    const dt = defaultDt || getDefaultDispatchStartDt();
    const defaultHHMM = formatHHMM(dt);
    const timeSet = new Set([defaultHHMM]);
    for (let h = 8; h <= 17; h++) {
        timeSet.add(`${String(h).padStart(2, '0')}:00`);
        timeSet.add(`${String(h).padStart(2, '0')}:30`);
    }
    const sortedTimes = Array.from(timeSet).sort();
    let html = sortedTimes.map(t => `<option value="${t}">${t}${t === defaultHHMM ? ' (+30 min)' : ''}</option>`).join('');
    html += '<option value="allday">All Day</option>';
    sel.innerHTML = html;
    sel.value = defaultHHMM;
}

function onDispatchCalDateChange(skipRender) {
    const sel = document.getElementById('dispatchCalDateSelect');
    const custom = document.getElementById('dispatchCalCustomDate');
    if (!sel || !custom) return;
    custom.classList.toggle('hidden', sel.value !== '__custom__');
    if (sel.value === '__custom__' && !custom.value) {
        custom.value = localDateYMD(new Date());
    }
    if (!skipRender) {
        dispatchRowOverrides = {};
        renderDispatchModalRows();
    }
}

function onDispatchCalTimeChange() {
    dispatchRowOverrides = {};
    renderDispatchModalRows();
}

function onDispatchRowDateChange(idx, newYmd) {
    const row = dispatchModalRows[idx];
    if (!row || !newYmd) return;
    const prev = dispatchRowOverrides[row.key] || {};
    dispatchRowOverrides[row.key] = { ...prev, dateYmd: newYmd };
    renderDispatchModalRows();
}

function onDispatchRowTimeChange(idx, newTime) {
    const row = dispatchModalRows[idx];
    if (!row) return;
    const prev = dispatchRowOverrides[row.key] || {};
    dispatchRowOverrides[row.key] = { ...prev, timeVal: newTime };
    renderDispatchModalRows();
}

function clearDispatchRowOverride(idx) {
    const row = dispatchModalRows[idx];
    if (!row) return;
    delete dispatchRowOverrides[row.key];
    renderDispatchModalRows();
}

function getSelectedDispatchCalDateYMD() {
    const sel = document.getElementById('dispatchCalDateSelect');
    const custom = document.getElementById('dispatchCalCustomDate');
    if (sel && sel.value === '__custom__' && custom && custom.value) {
        return custom.value;
    }
    if (sel && sel.value && sel.value !== '__custom__') {
        return sel.value;
    }
    return localDateYMD(new Date());
}

/**
 * Compute cascaded job schedule: 30 min per job + drive time from previous stop.
 */
function computeDispatchSchedule(dateYmd, startTimeStr) {
    const [baseY, baseM, baseD] = dateYmd.split('-').map(Number);
    const isGlobalAllDay = !startTimeStr || startTimeStr === 'allday';
    let cursorDt = null;
    if (!isGlobalAllDay) {
        const [hh, mm] = startTimeStr.split(':').map(Number);
        cursorDt = new Date(baseY, baseM - 1, baseD, hh, mm, 0);
    }

    return dispatchModalRows.map((row, idx) => {
        const ov = dispatchRowOverrides[row.key] || null;
        const hasOverride = !!(ov && (ov.dateYmd || ov.timeVal));
        const effTimeVal = (ov && ov.timeVal) ? ov.timeVal : null;
        const effDateYmd = (ov && ov.dateYmd) ? ov.dateYmd : (cursorDt ? localDateYMD(cursorDt) : dateYmd);

        if (effTimeVal === 'allday' || (!effTimeVal && !cursorDt)) {
            const [ay, am, ad] = effDateYmd.split('-').map(Number);
            const startCompact = effDateYmd.replace(/-/g, '');
            const endD = new Date(ay, am - 1, ad + 1);
            return {
                isAllDay: true,
                start: startCompact,
                end: localDateYMD(endD).replace(/-/g, ''),
                dateYmd: effDateYmd,
                startHHMM: 'allday',
                dateLabel: formatDateDDMMYY(effDateYmd),
                timeLabel: 'All Day',
                driveMin: 0,
                hasOverride
            };
        }

        let driveMin = 0;
        let driveEstimated = false;
        if (ov && (ov.dateYmd || ov.timeVal)) {
            const [oy, om, od] = effDateYmd.split('-').map(Number);
            const baseTime = effTimeVal || (cursorDt ? formatHHMM(cursorDt) : '08:00');
            const [ohh, omm] = baseTime.split(':').map(Number);
            cursorDt = new Date(oy, om - 1, od, ohh, omm, 0);
        } else if (idx > 0) {
            const leg = dispatchLegs[idx];
            if (leg && Number.isFinite(+leg.durationSec) && +leg.durationSec > 0) {
                driveMin = Math.max(1, Math.round(+leg.durationSec / 60));
                driveEstimated = !!leg.estimated;
            }
            cursorDt = new Date(cursorDt.getTime() + driveMin * 60000);
        }

        const startDt = new Date(cursorDt.getTime());
        const endDt = new Date(startDt.getTime() + JOB_DURATION_MIN * 60000);
        cursorDt = new Date(endDt.getTime());

        return {
            isAllDay: false,
            startDt,
            endDt,
            start: formatCompactLocalDT(startDt),
            end: formatCompactLocalDT(endDt),
            dateYmd: localDateYMD(startDt),
            startHHMM: formatHHMM(startDt),
            dateLabel: formatDateDDMMYY(localDateYMD(startDt)),
            timeLabel: `${formatHHMM(startDt)} - ${formatHHMM(endDt)}`,
            driveMin,
            driveEstimated,
            hasOverride
        };
    });
}

function buildAddressMapUrl(row) {
    const cleaned = stripRedactedWords(row.address || '');
    if (Number.isFinite(+row.lat) && Number.isFinite(+row.lng) && !(+row.lat === 0 && +row.lng === 0)) {
        return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(`${+row.lat},${+row.lng}`)}`;
    }
    if (cleaned) {
        return `https://www.google.com/maps/search/?api=1&query=${encodeURIComponent(cleaned)}`;
    }
    return '';
}

function buildAddressLinkHtml(row, cls) {
    const cleaned = stripRedactedWords(row.address || '');
    if (!cleaned) return '';
    const mapUrl = buildAddressMapUrl(row);
    if (!mapUrl) return escapeHtml(cleaned);
    return `<a href="${escapeHtml(mapUrl)}" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation()" class="${cls}">${escapeHtml(cleaned)}</a>`;
}

function buildDispatchRouteUrl() {
    const { valid: stops } = getSelectedStopsForRoute();
    if (!stops.length) return '';
    const origin = getDispatchOrigin();
    const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
    const maxStops = roundTrip ? 9 : 10;
    const capped = stops.slice(0, maxStops);
    if (roundTrip) {
        const wps = capped.map(c => `${c.lat},${c.lng}`);
        return `https://www.google.com/maps/dir/?api=1&origin=${origin.lat},${origin.lng}&destination=${origin.lat},${origin.lng}&waypoints=${encodeURIComponent(wps.join('|'))}`;
    }
    const dest = capped[capped.length - 1];
    let url = `https://www.google.com/maps/dir/?api=1&origin=${origin.lat},${origin.lng}&destination=${dest.lat},${dest.lng}`;
    if (capped.length > 1) {
        const wps = capped.slice(0, -1).map(c => `${c.lat},${c.lng}`);
        url += `&waypoints=${encodeURIComponent(wps.join('|'))}`;
    }
    return url;
}

function formatCacheTooltip(info) {
    if (!info || !info.cached_at) return 'Refresh from Splynx';
    const dt = new Date(info.cached_at * 1000);
    if (isNaN(dt.getTime())) return 'Refresh from Splynx';
    const dd = String(dt.getDate()).padStart(2, '0');
    const mm = String(dt.getMonth() + 1).padStart(2, '0');
    const hhmm = formatHHMM(dt);
    const tag = info.cached ? 'Cached' : 'Updated';
    return `${tag} ${dd}/${mm} ${hhmm} - click to refresh from Splynx`;
}

function formatDispatchInfoHtml(info, rowIdx, forPrint) {
    if (!info) return '<span class="text-slate-400 italic">Loading...</span>';
    const parts = [];
    const primarySsid = info.primary_ssid || info.ssid || '';
    const allSsids = Array.isArray(info.all_ssids) ? info.all_ssids : (primarySsid ? [primarySsid] : []);
    const otherSsids = allSsids.filter(s => String(s) !== String(primarySsid));
    if (primarySsid) {
        parts.push(`<div><b>SSID:</b> <strong>${escapeHtml(primarySsid)}</strong></div>`);
    }
    if (otherSsids.length > 0) {
        parts.push(`<div class="text-slate-500 text-[10px]">Other: ${otherSsids.map(s => escapeHtml(s)).join(', ')}</div>`);
    }
    if (info.password) {
        parts.push(`<div><b>Pass:</b> <span class="px-1.5 py-0.5 rounded bg-emerald-100 text-emerald-800 font-semibold" style="background:#d1fae5;color:#065f46;padding:1px 5px;border-radius:4px;font-weight:600;print-color-adjust:exact;-webkit-print-color-adjust:exact">${escapeHtml(info.password)}</span></div>`);
    }
    if (info.service_note && String(info.service_note).trim() !== '') {
        const cleanedNote = stripRedactedWords(info.service_note);
        if (cleanedNote !== '' && (info.wifi_conflict || !isWifiOnlyNote(cleanedNote, info))) {
            const conflictBadge = info.wifi_conflict
                ? ' <span class="text-[9px] font-bold uppercase px-1 py-0.5 rounded bg-amber-100 text-amber-800">differs from Unit</span>'
                : '';
            parts.push(`<div><b>Notes:</b>${conflictBadge} ${escapeHtml(cleanedNote).replace(/\n/g, '<br>')}</div>`);
        }
    }
    if (info.units && typeof info.units === 'object') {
        Object.entries(info.units).forEach(([k, v]) => {
            const cleaned = stripRedactedWords(v);
            if (cleaned !== '') {
                parts.push(`<div><b>${escapeHtml(k)}:</b> ${escapeHtml(cleaned)}</div>`);
            }
        });
    }
    if (info.ipv4) {
        parts.push(`<div><b>IP:</b> ${escapeHtml(info.ipv4)}</div>`);
    }
    const content = parts.length ? parts.join('') : '<span class="text-slate-400">-</span>';
    if (forPrint || rowIdx === undefined || rowIdx === null) {
        return content;
    }
    const tip = escapeHtml(formatCacheTooltip(info));
    const cacheTag = info.cached ? '<span class="text-[9px] text-slate-400 ml-1">cached</span>' : '';
    return `<div class="flex items-start justify-between gap-1">
        <div class="min-w-0 flex-1 space-y-0.5">${content}</div>
        <div class="shrink-0 flex items-center">
            <button type="button" onclick="refreshDispatchRow(${rowIdx})" id="dispatch-refresh-btn-${rowIdx}" class="text-slate-400 hover:text-blue-600 p-0.5 rounded hover:bg-slate-100 leading-none" title="${tip}">
                <span class="material-icons text-[14px]">refresh</span>
            </button>${cacheTag}
        </div>
    </div>`;
}

function formatDispatchInfoText(info) {
    if (!info) return '';
    const parts = [];
    const primarySsid = info.primary_ssid || info.ssid || '';
    if (primarySsid) parts.push(`SSID: ${primarySsid}`);
    if (info.password) parts.push(`Pass: ${info.password}`);
    if (info.units && typeof info.units === 'object') {
        Object.entries(info.units).forEach(([k, v]) => {
            const cleaned = stripRedactedWords(v);
            if (cleaned !== '') {
                parts.push(`${k}: ${cleaned}`);
            }
        });
    }
    if (info.ipv4) {
        parts.push(`IP: ${info.ipv4}`);
    }
    return parts.join(' | ');
}

function formatLegHtml(leg, colSpan) {
    if (!leg) return '';
    const label = leg.fromLabel ? `from ${escapeHtml(leg.fromLabel)}` : 'from previous stop';
    return `<tr class="bg-slate-50/80"><td colspan="${colSpan}" class="border border-slate-200 px-2.5 py-1 text-[10px] text-slate-600 font-medium">&darr; Drive ${label}: <b>${escapeHtml(leg.text)}</b></td></tr>`;
}

function fetchDispatchRouteLegs() {
    const seq = ++dispatchLegsSeq;
    dispatchLegs = new Array(dispatchModalRows.length).fill(null);

    const origin = getDispatchOrigin();
    const stopsWithIdx = [];
    dispatchModalRows.forEach((row, idx) => {
        if (Number.isFinite(+row.lat) && Number.isFinite(+row.lng) && !(+row.lat === 0 && +row.lng === 0)) {
            stopsWithIdx.push({ idx, lat: +row.lat, lng: +row.lng });
        }
    });
    if (stopsWithIdx.length === 0) {
        setDispatchPrintLoading(false);
        return;
    }

    const fillStraightLine = () => {
        let prev = { lat: +origin.lat, lng: +origin.lng };
        stopsWithIdx.forEach((s, i) => {
            const km = kmBetween(prev, s);
            const estSec = Math.max(60, Math.round((km / FALLBACK_DRIVE_KMPH) * 3600));
            dispatchLegs[s.idx] = {
                fromLabel: i === 0 ? origin.label : 'previous stop',
                durationSec: estSec,
                distanceM: Math.round(km * 1000),
                estimated: true,
                text: `~${formatDurationSec(estSec)} est. (~${km.toFixed(1)} km straight-line)`
            };
            prev = s;
        });
    };

    const cacheKey = JSON.stringify([
        (+origin.lat).toFixed(5),
        (+origin.lng).toFixed(5),
        origin.label || '',
        dispatchModalRows.length,
        stopsWithIdx.map(s => [s.idx, s.lat.toFixed(5), s.lng.toFixed(5)])
    ]);
    if (dispatchLegsCache.has(cacheKey)) {
        dispatchLegs = dispatchLegsCache.get(cacheKey).slice();
        setDispatchPrintLoading(false);
        renderDispatchModalRows();
        return;
    }

    if (stopsWithIdx.length > 23 || typeof google === 'undefined' || !google.maps || typeof google.maps.importLibrary !== 'function') {
        fillStraightLine();
        setDispatchPrintLoading(false);
        renderDispatchModalRows();
        return;
    }

    if (!routesLibPromise) {
        routesLibPromise = google.maps.importLibrary('routes').catch(err => {
            routesLibPromise = null;
            throw err;
        });
    }

    const dest = stopsWithIdx[stopsWithIdx.length - 1];
    const intermediates = stopsWithIdx.slice(0, -1).map(s => ({ location: { lat: s.lat, lng: s.lng } }));
    const req = {
        origin: { lat: +origin.lat, lng: +origin.lng },
        destination: { lat: dest.lat, lng: dest.lng },
        travelMode: 'DRIVING',
        fields: ['legs', 'durationMillis', 'distanceMeters']
    };
    if (intermediates.length > 0) req.intermediates = intermediates;

    // Populate straight-line estimates immediately so .ics/Copy/+GCal never use 0 drive time
    fillStraightLine();
    renderDispatchModalRows();
    setDispatchPrintLoading(true);
    routesLibPromise.then(({ Route }) => {
        if (seq !== dispatchLegsSeq) return null;
        return Route.computeRoutes(req);
    }).then(resp => {
        if (seq !== dispatchLegsSeq) return;
        if (!resp) {
            fillStraightLine();
            setDispatchPrintLoading(false);
            renderDispatchModalRows();
            return;
        }
        const routeObj = resp.routes && resp.routes[0];
        const legs = routeObj && Array.isArray(routeObj.legs) ? routeObj.legs : [];
        const legHasMetrics = (l) => l && (
            Number(l.durationMillis) > 0 ||
            Number(l.distanceMeters) > 0 ||
            (l.duration && Number(l.duration.seconds) > 0)
        );
        if (legs.length === stopsWithIdx.length && legs.every(legHasMetrics)) {
            legs.forEach((leg, i) => {
                const durMs = Number(leg.durationMillis ?? (leg.duration && leg.duration.seconds ? Number(leg.duration.seconds) * 1000 : 0));
                const durSec = durMs > 0 ? Math.round(durMs / 1000) : 0;
                const distM = Number(leg.distanceMeters ?? 0);
                const durStr = durSec > 0 ? formatDurationSec(durSec) : '? min';
                const distStr = distM > 0 ? ` (${(distM / 1000).toFixed(1)} km)` : '';
                dispatchLegs[stopsWithIdx[i].idx] = {
                    fromLabel: i === 0 ? origin.label : 'previous stop',
                    durationSec: durSec,
                    distanceM: distM,
                    estimated: false,
                    text: `${durStr}${distStr}`
                };
            });
            if (dispatchLegsCache.size >= 30) {
                dispatchLegsCache.delete(dispatchLegsCache.keys().next().value);
            }
            dispatchLegsCache.set(cacheKey, dispatchLegs.slice());
        } else {
            fillStraightLine();
        }
        setDispatchPrintLoading(false);
        renderDispatchModalRows();
    }).catch(() => {
        if (seq !== dispatchLegsSeq) return;
        fillStraightLine();
        setDispatchPrintLoading(false);
        renderDispatchModalRows();
    });
}

function renderDispatchModalRows() {
    const tbody = document.getElementById('dispatchModalTableBody');
    if (!tbody) return;
    const dateYmd = getSelectedDispatchCalDateYMD();
    const timeVal = document.getElementById('dispatchCalTimeSelect')?.value || 'allday';
    const schedule = computeDispatchSchedule(dateYmd, timeVal);

    tbody.innerHTML = dispatchModalRows.map((row, idx) => {
        const info = dispatchInfoCache[row.key];
        const sched = schedule[idx];
        const bg = row.kind === 'task' ? 'bg-amber-50/70' : 'bg-white';
        const idHtml = row.itemUrl
            ? `<a href="${escapeHtml(row.itemUrl)}" target="_blank" rel="noopener noreferrer" class="text-blue-600 hover:underline font-bold">#${escapeHtml(row.id)}</a>`
            : `<span class="font-bold">#${escapeHtml(row.id)}</span>`;
        const custHtml = row.customerUrl
            ? `<a href="${escapeHtml(row.customerUrl)}" target="_blank" rel="noopener noreferrer" class="text-blue-700 hover:underline font-bold">${escapeHtml(row.customer)}</a>`
            : `<b>${escapeHtml(row.customer)}</b>`;
        const matchBadge = (row.matchReason === 'ip' || row.matchReason === 'address' || row.matchReason === 'description')
            ? `<div class="mt-0.5"><span class="text-[9px] font-bold uppercase px-1 py-0.5 rounded bg-emerald-100 text-emerald-800">matched ${escapeHtml(row.matchReason)}</span></div>`
            : '';
        let serviceSelectHtml = '';
        if (info && Array.isArray(info.services) && info.services.length > 1) {
            const activeSid = String(info.service_id || '');
            const opts = info.services.map(svc => {
                const sid = String(svc.id || '');
                const descClean = stripRedactedWords(svc.description || '');
                const addrClean = stripRedactedWords(svc.address || '');
                const streetOnly = addrClean ? addrClean.split(',')[0].trim() : '';
                let mainText = '';
                if (descClean && streetOnly && descClean.toLowerCase().includes(streetOnly.toLowerCase())) {
                    mainText = descClean;
                } else if (descClean && streetOnly) {
                    mainText = `${descClean} | ${streetOnly}`;
                } else {
                    mainText = descClean || streetOnly || 'No address';
                }
                const shortText = mainText.length > 55 ? mainText.slice(0, 55) + '...' : mainText;
                const ipPart = svc.ipv4 ? ` (${svc.ipv4})` : '';
                const label = `#${sid} - ${shortText}${ipPart}`;
                return `<option value="${escapeHtml(sid)}"${sid === activeSid ? ' selected' : ''}>${escapeHtml(label)}</option>`;
            }).join('');
            serviceSelectHtml = `<div class="mt-1"><select onchange="onDispatchServiceChange(${idx}, this.value)" class="w-full max-w-[300px] text-[10px] border border-slate-300 rounded px-1 py-0.5 bg-white text-slate-800" title="Multiple active services matched - select service">${opts}</select></div>`;
        }
        const rowTimeSet = new Set();
        if (!sched.isAllDay && sched.startHHMM) rowTimeSet.add(sched.startHHMM);
        for (let h = 8; h <= 17; h++) {
            rowTimeSet.add(`${String(h).padStart(2, '0')}:00`);
            rowTimeSet.add(`${String(h).padStart(2, '0')}:30`);
        }
        const rowTimeOptions = Array.from(rowTimeSet).sort()
            .map(tv => `<option value="${tv}"${!sched.isAllDay && sched.startHHMM === tv ? ' selected' : ''}>${tv}</option>`)
            .join('') + `<option value="allday"${sched.isAllDay ? ' selected' : ''}>All Day</option>`;
        const ovBorder = sched.hasOverride ? 'border-blue-400 bg-blue-50/40' : 'border-slate-300 bg-white';
        const resetOvBtn = sched.hasOverride
            ? `<button type="button" onclick="clearDispatchRowOverride(${idx})" class="text-[10px] text-blue-600 hover:text-red-600 font-bold ml-1" title="Reset to cascaded time">&times;</button>`
            : '';
        const endSub = sched.isAllDay
            ? '<span class="text-[10px] text-slate-500">All Day</span>'
            : `<span class="text-[10px] text-slate-500">${escapeHtml(sched.timeLabel)}</span>`;
        const calTimeHtml = `<div class="space-y-1">
            <div class="flex items-center">
                <input type="date" value="${escapeHtml(sched.dateYmd)}" onchange="onDispatchRowDateChange(${idx}, this.value)" class="text-[10px] border rounded px-1 py-0.5 ${ovBorder}">
                ${resetOvBtn}
            </div>
            <select onchange="onDispatchRowTimeChange(${idx}, this.value)" class="w-full text-[10px] font-semibold border rounded px-1 py-0.5 ${ovBorder}">${rowTimeOptions}</select>
            <div>${endSub}</div>
        </div>`;
        const legRow = formatLegHtml(dispatchLegs[idx], 8);
        return `${legRow}
        <tr class="${bg} hover:bg-slate-50">
            <td class="border border-slate-300 px-2.5 py-2 whitespace-nowrap">${idHtml}</td>
            <td class="border border-slate-300 px-2.5 py-2">${custHtml}<br><span class="text-slate-600">${escapeHtml(row.phone)}</span></td>
            <td class="border border-slate-300 px-2.5 py-2">${escapeHtml(stripRedactedWords(row.subject))}</td>
            <td class="border border-slate-300 px-2.5 py-2">${buildAddressLinkHtml(row, 'text-blue-600 hover:underline')}${serviceSelectHtml}${matchBadge}</td>
            <td class="border border-slate-300 px-2.5 py-2" id="dispatch-info-cell-${idx}">${formatDispatchInfoHtml(info, idx, false)}</td>
            <td class="border border-slate-300 px-2.5 py-2 whitespace-nowrap">${escapeHtml(row.ageFormatted)}</td>
            <td class="border border-slate-300 px-2.5 py-2 whitespace-nowrap">${calTimeHtml}</td>
            <td class="border border-slate-300 px-2 py-2 text-center">
                <button type="button" onclick="openSingleStopGCal(${idx})" class="dispatch-row-gcal text-[10px] font-bold bg-blue-50 hover:bg-blue-100 text-blue-700 px-2 py-1 rounded border border-blue-200" title="Add this stop to Google Calendar">+ GCal</button>
            </td>
        </tr>`;
    }).join('');

    // Render compact expandable tiles for mobile viewports
    const mobileWrap = document.getElementById('dispatchMobileCards');
    if (mobileWrap) {
        mobileWrap.innerHTML = dispatchModalRows.map((row, idx) => {
            const info = dispatchInfoCache[row.key];
            const sched = schedule[idx];
            const isExpanded = expandedMobileCardKeys.has(row.key);
            const leg = dispatchLegs[idx];
            const legDiv = leg
                ? `<div class="dispatch-tile-leg">&darr; Drive ${leg.fromLabel ? `from ${escapeHtml(leg.fromLabel)}` : 'from previous stop'}: <b>${escapeHtml(leg.text)}</b></div>`
                : '';
            const idHtml = row.itemUrl
                ? `<a href="${escapeHtml(row.itemUrl)}" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation()" class="text-blue-600 hover:underline font-bold">#${escapeHtml(row.id)}</a>`
                : `<span class="font-bold">#${escapeHtml(row.id)}</span>`;
            const custHtml = row.customerUrl
                ? `<a href="${escapeHtml(row.customerUrl)}" target="_blank" rel="noopener noreferrer" onclick="event.stopPropagation()" class="text-blue-700 hover:underline font-bold text-sm">${escapeHtml(row.customer)}</a>`
                : `<b class="text-sm text-slate-900">${escapeHtml(row.customer)}</b>`;
            const cleanPhone = String(row.phone || '').replace(/[^0-9+]/g, '');
            const phoneHtml = (row.phone && row.phone !== 'N/A' && cleanPhone)
                ? `<a href="tel:${escapeHtml(cleanPhone)}" onclick="event.stopPropagation()" class="text-xs font-semibold text-emerald-700 underline">${escapeHtml(row.phone)}</a>`
                : `<span class="text-xs text-slate-400">${escapeHtml(row.phone || 'No phone')}</span>`;
            const timePill = sched.isAllDay
                ? `<span class="text-[10px] font-bold bg-slate-100 text-slate-700 px-1.5 py-0.5 rounded">${escapeHtml(sched.dateLabel)} All Day</span>`
                : `<span class="text-[10px] font-bold bg-indigo-100 text-indigo-800 px-1.5 py-0.5 rounded">${escapeHtml(sched.timeLabel)}</span>`;
            const matchBadge = (row.matchReason === 'ip' || row.matchReason === 'address' || row.matchReason === 'description')
                ? ` <span class="text-[9px] font-bold uppercase px-1 py-0.5 rounded bg-emerald-100 text-emerald-800">matched ${escapeHtml(row.matchReason)}</span>`
                : '';

            let serviceSelectHtml = '';
            if (info && Array.isArray(info.services) && info.services.length > 1) {
                const activeSid = String(info.service_id || '');
                const opts = info.services.map(svc => {
                    const sid = String(svc.id || '');
                    const descClean = stripRedactedWords(svc.description || '');
                    const addrClean = stripRedactedWords(svc.address || '');
                    const streetOnly = addrClean ? addrClean.split(',')[0].trim() : '';
                    let mainText = (descClean && streetOnly && descClean.toLowerCase().includes(streetOnly.toLowerCase()))
                        ? descClean
                        : ((descClean && streetOnly) ? `${descClean} | ${streetOnly}` : (descClean || streetOnly || 'No address'));
                    if (mainText.length > 50) mainText = mainText.slice(0, 50) + '...';
                    const ipPart = svc.ipv4 ? ` (${svc.ipv4})` : '';
                    return `<option value="${escapeHtml(sid)}"${sid === activeSid ? ' selected' : ''}>#${escapeHtml(sid)} - ${escapeHtml(mainText + ipPart)}</option>`;
                }).join('');
                serviceSelectHtml = `<div class="mb-2"><label class="text-[10px] font-bold text-slate-500 uppercase block mb-0.5">Service</label><select onchange="onDispatchServiceChange(${idx}, this.value)" onclick="event.stopPropagation()" class="w-full border border-slate-300 rounded px-2 py-1 bg-white text-xs text-slate-800">${opts}</select></div>`;
            }

            const rowTimeSet = new Set();
            if (!sched.isAllDay && sched.startHHMM) rowTimeSet.add(sched.startHHMM);
            for (let h = 8; h <= 17; h++) {
                rowTimeSet.add(`${String(h).padStart(2, '0')}:00`);
                rowTimeSet.add(`${String(h).padStart(2, '0')}:30`);
            }
            const rowTimeOptions = Array.from(rowTimeSet).sort()
                .map(tv => `<option value="${tv}"${!sched.isAllDay && sched.startHHMM === tv ? ' selected' : ''}>${tv}</option>`)
                .join('') + `<option value="allday"${sched.isAllDay ? ' selected' : ''}>All Day</option>`;
            const ovBorder = sched.hasOverride ? 'border-blue-400 bg-blue-50/40' : 'border-slate-300 bg-white';
            const resetOvBtn = sched.hasOverride
                ? `<button type="button" onclick="event.stopPropagation(); clearDispatchRowOverride(${idx})" class="text-xs text-blue-600 font-bold px-1" title="Reset to cascaded time">&times;</button>`
                : '';

            return `${legDiv}
            <div id="dispatch-tile-${idx}" class="dispatch-tile${row.kind === 'task' ? ' is-task' : ''}${isExpanded ? ' expanded' : ''}">
                <div class="dispatch-tile-main" onclick="toggleDispatchMobileCard(${idx})">
                    <div class="min-w-0 flex-1 space-y-0.5">
                        <div class="flex flex-wrap items-center gap-1.5">${custHtml} ${timePill}</div>
                        <div class="text-xs font-medium text-slate-800">${escapeHtml(stripRedactedWords(row.subject))}</div>
                        <div>${phoneHtml}</div>
                        <div class="text-xs text-slate-600">${buildAddressLinkHtml(row, 'text-blue-600 hover:underline')}${matchBadge}</div>
                    </div>
                    <div class="dispatch-tile-actions">
                        <button type="button" onclick="event.stopPropagation(); openSingleStopGCal(${idx})" class="dispatch-row-gcal dispatch-gcal-icon-btn" title="Add to Google Calendar" aria-label="Add to Google Calendar">
                            <span class="material-icons text-[18px]">event</span>
                        </button>
                        <span class="material-icons dispatch-tile-chevron">expand_more</span>
                    </div>
                </div>
                <div class="dispatch-tile-details space-y-2">
                    <div class="flex items-center justify-between text-xs">
                        <span>${idHtml} &middot; <span class="text-slate-600">${escapeHtml(row.ageFormatted)}</span></span>
                        <span class="text-[10px] text-slate-500">Tap header to collapse</span>
                    </div>
                    ${serviceSelectHtml}
                    <div class="flex flex-wrap items-center gap-1.5">
                        <input type="date" value="${escapeHtml(sched.dateYmd)}" onclick="event.stopPropagation()" onchange="onDispatchRowDateChange(${idx}, this.value)" class="border rounded px-2 py-1 text-xs ${ovBorder}">
                        <select onclick="event.stopPropagation()" onchange="onDispatchRowTimeChange(${idx}, this.value)" class="border rounded px-2 py-1 text-xs font-semibold ${ovBorder}">${rowTimeOptions}</select>
                        ${resetOvBtn}
                    </div>
                    <div class="p-2 rounded bg-white border border-slate-200">${formatDispatchInfoHtml(info, idx, false)}</div>
                </div>
            </div>`;
        }).join('');
    }
}

function setDispatchPrintLoading(isLoading) {
    const btn = document.getElementById('dispatchPrintBtn');
    if (!btn) return;
    btn.disabled = isLoading;
    btn.classList.toggle('opacity-50', isLoading);
    btn.classList.toggle('cursor-wait', isLoading);
}

function setDispatchCalButtonsLoading(isLoading) {
    ['dispatchIcsBtn', 'dispatchCopyBtn', 'dispatchPrintBtn'].forEach(id => {
        const btn = document.getElementById(id);
        if (!btn) return;
        btn.disabled = isLoading;
        btn.classList.toggle('opacity-50', isLoading);
        btn.classList.toggle('cursor-wait', isLoading);
    });
    document.querySelectorAll('.dispatch-row-gcal').forEach(btn => {
        btn.disabled = isLoading;
        btn.classList.toggle('opacity-50', isLoading);
    });
}

function applyMatchedServiceInfo(row) {
    const info = dispatchInfoCache[row.key];
    row.address = row.origAddress;
    row.lat = row.origLat;
    row.lng = row.origLng;
    row.matchReason = null;
    if (!info) return;
    if (info.matched_address) {
        row.address = info.matched_address;
    }
    if (Number.isFinite(+info.matched_lat) && Number.isFinite(+info.matched_lng) &&
        !(+info.matched_lat === 0 && +info.matched_lng === 0)) {
        row.lat = +info.matched_lat;
        row.lng = +info.matched_lng;
    }
    if (info.match_reason) {
        row.matchReason = info.match_reason;
    }
}

async function fetchDispatchDetails(keys) {
    const statusEl = document.getElementById('dispatchInfoStatus');
    if (dispatchInfoAbort) dispatchInfoAbort.abort();
    dispatchInfoAbort = new AbortController();
    const seq = ++dispatchInfoSeq;
    if (statusEl) statusEl.textContent = `Loading ${DISPATCH_INFO_COL_LABEL} details...`;
    setDispatchCalButtonsLoading(true);

    try {
        const resp = await fetch(`dispatch_info_api.php?keys=${encodeURIComponent(keys.join(','))}`, {
            cache: 'no-store',
            signal: dispatchInfoAbort.signal
        });
        const rawText = await resp.text();
        let data = null;
        try {
            data = JSON.parse(rawText);
        } catch (parseErr) {
            throw new Error(`Invalid JSON (HTTP ${resp.status})`);
        }
        if (seq !== dispatchInfoSeq) return;
        if (resp.ok && data && data.items) {
            Object.assign(dispatchInfoCache, data.items);
            dispatchModalRows.forEach(applyMatchedServiceInfo);
            if (statusEl) statusEl.textContent = '';
        } else {
            if (statusEl) statusEl.textContent = `Could not load ${DISPATCH_INFO_COL_LABEL} details`;
        }
    } catch (err) {
        if (err && err.name === 'AbortError') return;
        if (seq !== dispatchInfoSeq) return;
        console.warn('Dispatch info lookup failed:', err);
        keys.forEach(k => {
            if (!dispatchInfoCache[k]) dispatchInfoCache[k] = { type: 'none', units: {}, phones: [], service_note: '' };
        });
        if (statusEl) statusEl.textContent = `${DISPATCH_INFO_COL_LABEL} lookup unavailable`;
    } finally {
        if (seq === dispatchInfoSeq) {
            keys.forEach(k => {
                if (!dispatchInfoCache[k]) dispatchInfoCache[k] = { type: 'none', units: {}, phones: [], service_note: '' };
            });
            setDispatchCalButtonsLoading(false);
        }
    }
    renderDispatchModalRows();
    fetchDispatchRouteLegs();
}

function onDispatchServiceChange(idx, serviceId) {
    const row = dispatchModalRows[idx];
    if (!row) return;
    const info = dispatchInfoCache[row.key];
    if (!info || !Array.isArray(info.services)) return;
    const svc = info.services.find(s => String(s.id) === String(serviceId));
    if (!svc) return;

    const prevLat = row.lat;
    const prevLng = row.lng;
    const svcWifi = svc.has_wifi ? {
        ssid: svc.ssid,
        primary_ssid: svc.primary_ssid,
        all_ssids: svc.all_ssids || [],
        password: svc.password,
        all_passwords: svc.all_passwords || []
    } : null;
    const unitsWifi = info.units_wifi || null;
    const effWifi = svcWifi || unitsWifi;

    let wifiConflict = false;
    if (svcWifi && unitsWifi) {
        const sSsid = String(svcWifi.primary_ssid || '').trim().toLowerCase();
        const uSsid = String(unitsWifi.primary_ssid || '').trim().toLowerCase();
        const sPass = String(svcWifi.password || '').trim().toLowerCase();
        const uPass = String(unitsWifi.password || '').trim().toLowerCase();
        if ((sSsid && uSsid && sSsid !== uSsid) || (sPass && uPass && sPass !== uPass)) {
            wifiConflict = true;
        }
    }

    info.service_id = String(svc.id);
    info.ipv4 = svc.ipv4 || null;
    info.ssid = effWifi ? effWifi.ssid : null;
    info.primary_ssid = effWifi ? effWifi.primary_ssid : null;
    info.all_ssids = effWifi ? (effWifi.all_ssids || []) : [];
    info.password = effWifi ? effWifi.password : null;
    info.all_passwords = effWifi ? (effWifi.all_passwords || []) : [];
    info.service_note = svc.service_note || '';
    info.note_source = svc.note_source || 'none';
    info.wifi_conflict = wifiConflict;
    info.type = effWifi ? 'wifi' : (info.units && Object.keys(info.units).length ? 'units' : 'none');
    info.match_reason = 'manual';
    info.matched_address = svc.address || null;
    info.matched_lat = svc.lat;
    info.matched_lng = svc.lng;

    applyMatchedServiceInfo(row);
    renderDispatchModalRows();
    if (row.lat !== prevLat || row.lng !== prevLng) {
        fetchDispatchRouteLegs();
    }
}

async function refreshDispatchRow(idx) {
    const row = dispatchModalRows[idx];
    if (!row) return;
    const btn = document.getElementById(`dispatch-refresh-btn-${idx}`);
    if (btn) {
        btn.disabled = true;
        btn.classList.add('animate-spin', 'text-blue-600');
    }
    const prevLat = row.lat;
    const prevLng = row.lng;
    const seq = dispatchInfoSeq;
    const curInfo = dispatchInfoCache[row.key];
    const svcParam = (curInfo && curInfo.match_reason === 'manual' && curInfo.service_id)
        ? `&service_id=${encodeURIComponent(curInfo.service_id)}`
        : '';

    try {
        const resp = await fetch(`dispatch_info_api.php?keys=${encodeURIComponent(row.key)}&refresh=1${svcParam}`, {
            cache: 'no-store'
        });
        const rawText = await resp.text();
        let data = null;
        try {
            data = JSON.parse(rawText);
        } catch (parseErr) {
            throw new Error(`Invalid JSON (HTTP ${resp.status})`);
        }
        if (seq !== dispatchInfoSeq) return;
        if (resp.ok && data && data.items && data.items[row.key]) {
            const refreshed = data.items[row.key];
            const prev = dispatchInfoCache[row.key];
            const statusEl = document.getElementById('dispatchInfoStatus');
            if ((refreshed.refresh_failed || refreshed.cached_at === null) && prev && prev.cached_at !== null) {
                if (statusEl) statusEl.textContent = `Refresh failed for #${row.id}; keeping previous data`;
            } else {
                dispatchInfoCache[row.key] = refreshed;
                applyMatchedServiceInfo(row);
                renderDispatchModalRows();
                if (statusEl) statusEl.textContent = refreshed.refresh_failed ? `Partial refresh for #${row.id}` : '';
                if (row.lat !== prevLat || row.lng !== prevLng) {
                    fetchDispatchRouteLegs();
                }
            }
        }
    } catch (err) {
        console.warn('Single-row refresh failed:', err);
    } finally {
        const curBtn = document.getElementById(`dispatch-refresh-btn-${idx}`);
        if (curBtn) {
            curBtn.disabled = false;
            curBtn.classList.remove('animate-spin', 'text-blue-600');
        }
    }
}

function getCalendarEventTitle(row) {
    const cust = String(row.customer || '').trim();
    if (cust && cust !== 'No Customer' && cust !== 'Unknown') {
        return cust;
    }
    return `${row.typeLabel} #${row.id}: ${stripRedactedWords(row.subject)}`;
}

function buildCalendarDescription(row, info) {
    const lines = [];
    lines.push(`${row.typeLabel} #${row.id}: ${stripRedactedWords(row.subject)}`);
    if (row.itemUrl) {
        lines.push(`${row.typeLabel} Link: ${row.itemUrl}`);
    }
    if (row.customerUrl) {
        lines.push(`Customer Link: ${row.customerUrl}`);
    }

    const phones = (info && Array.isArray(info.phones) && info.phones.length > 0)
        ? info.phones.join(', ')
        : (row.phone || 'N/A');
    lines.push(`Phone: ${phones}`);
    lines.push(`Date Created: ${row.createdDateFormatted || row.dateFormatted}`);

    if (info) {
        const primarySsid = info.primary_ssid || info.ssid || '';
        const allSsids = Array.isArray(info.all_ssids) ? info.all_ssids : (primarySsid ? [primarySsid] : []);
        const otherSsids = allSsids.filter(s => String(s) !== String(primarySsid));
        if (primarySsid) lines.push(`WiFi SSID: ${primarySsid}`);
        if (otherSsids.length > 0) lines.push(`Other SSIDs: ${otherSsids.join(', ')}`);
        if (info.password) lines.push(`WiFi Password: ${info.password}`);
        if (info.ipv4) {
            lines.push(`IP: ${info.ipv4}`);
        }
        if (info.service_note && String(info.service_note).trim() !== '') {
            const cleanedNote = stripRedactedWords(info.service_note);
            if (cleanedNote !== '' && (info.wifi_conflict || !isWifiOnlyNote(cleanedNote, info))) {
                lines.push('');
                lines.push(info.wifi_conflict ? 'Service Note (differs from Unit):' : 'Service Note:');
                lines.push(cleanedNote);
            }
        }
        if (info.units && typeof info.units === 'object') {
            const unitEntries = Object.entries(info.units)
                .map(([k, v]) => [k, stripRedactedWords(v)])
                .filter(([, v]) => v !== '');
            if (unitEntries.length > 0) {
                lines.push('');
                unitEntries.forEach(([k, v]) => lines.push(`${k}: ${v}`));
            }
        }
    }

    if (row.lat && row.lng) {
        lines.push('');
        lines.push(`Map: https://www.google.com/maps/search/?api=1&query=${row.lat},${row.lng}`);
    }
    return lines.join('\n');
}

function formatStopDetailsLine(row, idx, sched) {
    const infoText = formatDispatchInfoText(dispatchInfoCache[row.key]);
    const whenText = sched ? (sched.isAllDay ? `${sched.dateLabel} (All Day)` : `${sched.dateLabel} ${sched.timeLabel}`) : row.dateFormatted;
    const lines = [
        `${idx + 1}. [${row.typeLabel} #${row.id}] ${row.customer} (${row.phone})`,
        `   ${stripRedactedWords(row.subject)}`,
        `   Address: ${stripRedactedWords(row.address)}`,
        `   Ticket Age: ${row.ageFormatted} | Cal: ${whenText}`
    ];
    if (infoText) lines.push(`   ${infoText}`);
    return lines.join('\n');
}

function openSingleStopGCal(idx) {
    const row = dispatchModalRows[idx];
    if (!row) return;
    const dateYmd = getSelectedDispatchCalDateYMD();
    const timeVal = document.getElementById('dispatchCalTimeSelect')?.value || 'allday';
    const sched = computeDispatchSchedule(dateYmd, timeVal)[idx];
    const title = getCalendarEventTitle(row);
    let details = buildCalendarDescription(row, dispatchInfoCache[row.key]);
    if (details.length > 3500) {
        details = details.slice(0, 3480) + '\n...(truncated)';
    }
    const url = `https://calendar.google.com/calendar/render?action=TEMPLATE` +
        `&text=${encodeURIComponent(title)}` +
        `&dates=${encodeURIComponent(sched.start + '/' + sched.end)}` +
        `&location=${encodeURIComponent(stripRedactedWords(row.address))}` +
        `&details=${encodeURIComponent(details)}`;
    window.open(url, '_blank');
}

function escapeIcsText(str) {
    return String(str ?? '')
        .replace(/\\/g, '\\\\')
        .replace(/;/g, '\\;')
        .replace(/,/g, '\\,')
        .replace(/\r\n|\r|\n/g, '\\n');
}

function foldIcsLine(line) {
    const chunks = [];
    let cur = '';
    for (const ch of String(line)) {
        if (cur.length >= 72) {
            chunks.push(cur);
            cur = ' ' + ch;
        } else {
            cur += ch;
        }
    }
    if (cur) chunks.push(cur);
    return chunks.join('\r\n');
}

function downloadDispatchIcs() {
    if (!dispatchModalRows.length) return;
    const dateYmd = getSelectedDispatchCalDateYMD();
    const timeVal = document.getElementById('dispatchCalTimeSelect')?.value || 'allday';
    const schedule = computeDispatchSchedule(dateYmd, timeVal);
    const stamp = new Date().toISOString().replace(/[-:]/g, '').replace(/\.\d+Z$/, 'Z');
    const lines = [
        'BEGIN:VCALENDAR',
        'VERSION:2.0',
        'PRODID:-//Splynx Dispatch Map//EN',
        'CALSCALE:GREGORIAN',
        'METHOD:PUBLISH'
    ];

    dispatchModalRows.forEach((row, idx) => {
        const sched = schedule[idx];
        const summary = getCalendarEventTitle(row);
        const desc = buildCalendarDescription(row, dispatchInfoCache[row.key]);

        lines.push('BEGIN:VEVENT');
        lines.push(`UID:${row.kind}-${row.id}-${dateYmd}@splynx-dispatch`);
        lines.push(`DTSTAMP:${stamp}`);
        if (sched.isAllDay) {
            lines.push(`DTSTART;VALUE=DATE:${sched.start}`);
            lines.push(`DTEND;VALUE=DATE:${sched.end}`);
        } else {
            lines.push(`DTSTART:${sched.start}`);
            lines.push(`DTEND:${sched.end}`);
        }
        lines.push(foldIcsLine(`SUMMARY:${escapeIcsText(summary)}`));
        lines.push(foldIcsLine(`LOCATION:${escapeIcsText(stripRedactedWords(row.address))}`));
        lines.push(foldIcsLine(`DESCRIPTION:${escapeIcsText(desc)}`));
        lines.push('END:VEVENT');
    });

    lines.push('END:VCALENDAR');
    const blob = new Blob([lines.join('\r\n') + '\r\n'], { type: 'text/calendar;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = `dispatch-${dateYmd}.ics`;
    document.body.appendChild(a);
    a.click();
    document.body.removeChild(a);
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

function copyDispatchSummary() {
    if (!dispatchModalRows.length) return;
    const dateYmd = getSelectedDispatchCalDateYMD();
    const timeVal = document.getElementById('dispatchCalTimeSelect')?.value || 'allday';
    const schedule = computeDispatchSchedule(dateYmd, timeVal);
    const routeUrl = buildDispatchRouteUrl();
    let text = `Dispatch List (${formatDateDDMMYY(dateYmd)})\n\n` +
        dispatchModalRows.map((row, i) => formatStopDetailsLine(row, i, schedule[i])).join('\n\n');
    if (routeUrl) text += `\n\nRoute Map:\n${routeUrl}`;

    const btn = document.getElementById('dispatchCopyBtn');
    const markCopied = () => {
        if (!btn) return;
        const orig = btn.innerHTML;
        btn.innerHTML = '<span class="material-icons text-sm">check</span>Copied!';
        setTimeout(() => { btn.innerHTML = orig; }, 1800);
    };
    if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(text).then(markCopied).catch(() => alert('Could not copy to clipboard.'));
    } else {
        const ta = document.createElement('textarea');
        ta.value = text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
        markCopied();
    }
}

function executeDispatchPrint() {
    if (!dispatchModalRows.length) return;
    const win = window.open('', '_blank');
    if (!win) {
        alert('Popup blocked. Please allow popups for this site to print.');
        return;
    }
    const dateYmd = getSelectedDispatchCalDateYMD();
    const timeVal = document.getElementById('dispatchCalTimeSelect')?.value || 'allday';
    const schedule = computeDispatchSchedule(dateYmd, timeVal);
    let content = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Dispatch List</title>' +
        '<style>body{font-family:Arial,sans-serif;font-size:12px;margin:16px}table{border-collapse:collapse;width:100%}th,td{border:1px solid #94a3b8;padding:6px 8px;text-align:left;vertical-align:top}th{background:#f1f5f9}a{color:#1d4ed8;text-decoration:none}</style>' +
        '</head><body><h2>Dispatch List</h2><table>' +
        `<tr><th>ID</th><th>Customer</th><th>Subject/Title</th><th>Address</th><th>${escapeHtml(DISPATCH_INFO_COL_LABEL)}</th><th>Ticket Age</th><th>Cal Time</th></tr>`;
    dispatchModalRows.forEach((row, idx) => {
        const leg = dispatchLegs[idx];
        if (leg) {
            const legLabel = leg.fromLabel ? `from ${escapeHtml(leg.fromLabel)}` : 'from previous stop';
            content += `<tr style="background:#f8fafc"><td colspan="7" style="font-size:10px;color:#475569;padding:3px 8px">&darr; Drive ${legLabel}: <b>${escapeHtml(leg.text)}</b></td></tr>`;
        }
        const sched = schedule[idx];
        const calTimeHtml = sched.isAllDay
            ? `${escapeHtml(sched.dateLabel)}<br>All Day`
            : `<b>${escapeHtml(sched.timeLabel)}</b><br>${escapeHtml(sched.dateLabel)}`;
        const infoHtml = formatDispatchInfoHtml(dispatchInfoCache[row.key] || { type: 'none', units: {} }, idx, true);
        const bgStyle = row.kind === 'task' ? ' style="background:#fffbeb"' : '';
        const idHtml = row.itemUrl ? `<a href="${escapeHtml(row.itemUrl)}">#${escapeHtml(row.id)}</a>` : `#${escapeHtml(row.id)}`;
        const custHtml = row.customerUrl ? `<a href="${escapeHtml(row.customerUrl)}"><b>${escapeHtml(row.customer)}</b></a>` : `<b>${escapeHtml(row.customer)}</b>`;
        content += `<tr${bgStyle}><td>${idHtml}</td><td>${custHtml}<br>${escapeHtml(row.phone)}</td><td>${escapeHtml(stripRedactedWords(row.subject))}</td><td>${buildAddressLinkHtml(row, '')}</td><td>${infoHtml}</td><td>${escapeHtml(row.ageFormatted)}</td><td>${calTimeHtml}</td></tr>`;
    });
    win.document.write(content + '</table></body></html>');
    win.document.close();
    win.focus();
    win.print();
}

function closeDispatchPrintModal() {
    if (dispatchInfoAbort) dispatchInfoAbort.abort();
    dispatchInfoSeq++;
    dispatchLegsSeq++;
    setDispatchCalButtonsLoading(false);
    const modal = document.getElementById('dispatchPrintModal');
    if (modal) {
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }
}

function printSelected() {
    if (!selectedIds.size && !selectedTaskIds.size) return alert('Select tickets or tasks.');
    const printKeys = [
        ...orderedRouteKeys,
        ...Array.from(selectedIds).map(id => 'ticket:' + id).filter(k => !orderedRouteKeys.includes(k)),
        ...Array.from(selectedTaskIds).map(id => 'task:' + id).filter(k => !orderedRouteKeys.includes(k))
    ];
    dispatchModalRows = [];
    printKeys.forEach(key => {
        const [kind, id] = key.split(':');
        if (kind === 'ticket') {
            const t = ticketById.get(id);
            if (!t) return;
            const tBase = String(t.ui_url || '').replace(/\/$/, '');
            dispatchModalRows.push({
                key, kind, id,
                typeLabel: 'Ticket',
                customer: t.customer_name || 'Unknown',
                phone: t.customer_phone || 'N/A',
                subject: t.subject || '',
                address: t.service_address || '',
                origAddress: t.service_address || '',
                dateFormatted: formatDateDDMMYY(t.created_at),
                createdDateFormatted: formatDateDDMMYY(t.created_at),
                ageFormatted: formatTicketAge(t.created_at),
                itemUrl: tBase ? `${tBase}/admin/tickets/opened--view?id=${encodeURIComponent(id)}` : '',
                customerUrl: (tBase && t.customer_id) ? `${tBase}/admin/customers/view?id=${encodeURIComponent(t.customer_id)}` : '',
                matchReason: null,
                lat: hasRealLoc(t) ? +t.lat : null,
                lng: hasRealLoc(t) ? +t.lng : null,
                origLat: hasRealLoc(t) ? +t.lat : null,
                origLng: hasRealLoc(t) ? +t.lng : null
            });
        } else {
            const tk = taskById.get(id);
            if (!tk) return;
            const tkBase = String(tk.ui_url || '').replace(/\/$/, '');
            const tkDate = tk.last_status_changed || tk.created_at || tk.scheduled_from || 'Unscheduled';
            dispatchModalRows.push({
                key, kind, id,
                typeLabel: 'Task',
                customer: tk.customer_name || 'No Customer',
                phone: tk.customer_phone || 'N/A',
                subject: tk.title || '',
                address: tk.address || '',
                origAddress: tk.address || '',
                dateFormatted: formatDateDDMMYY(tkDate),
                createdDateFormatted: formatDateDDMMYY(tk.created_at || tkDate),
                ageFormatted: formatTicketAge(tk.created_at || tkDate),
                itemUrl: tkBase ? `${tkBase}/admin/scheduling/tasks--view?id=${encodeURIComponent(id)}` : '',
                customerUrl: (tkBase && tk.related_customer_id) ? `${tkBase}/admin/customers/view?id=${encodeURIComponent(tk.related_customer_id)}` : '',
                matchReason: null,
                lat: hasRealLoc(tk) ? +tk.lat : null,
                lng: hasRealLoc(tk) ? +tk.lng : null,
                origLat: hasRealLoc(tk) ? +tk.lat : null,
                origLng: hasRealLoc(tk) ? +tk.lng : null
            });
        }
    });

    if (!dispatchModalRows.length) return alert('Select tickets or tasks.');
    dispatchInfoCache = {};
    dispatchRowOverrides = {};
    expandedMobileCardKeys.clear();
    dispatchLegsSeq++;
    dispatchLegs = new Array(dispatchModalRows.length).fill(null);
    document.getElementById('dispatchModalCount').textContent = dispatchModalRows.length;
    const defaultStartDt = getDefaultDispatchStartDt();
    populateDispatchCalDates(defaultStartDt);
    populateDispatchCalTimes(defaultStartDt);
    renderDispatchModalRows();

    const modal = document.getElementById('dispatchPrintModal');
    modal.classList.remove('hidden');
    modal.classList.add('flex');

    fetchDispatchDetails(dispatchModalRows.map(r => r.key));
}

document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        const modal = document.getElementById('dispatchPrintModal');
        if (modal && !modal.classList.contains('hidden')) {
            closeDispatchPrintModal();
        }
    }
});
