<?php
/**
 * Splynx Ticket/Task Direct Google Calendar Redirect
 *
 * Opens a pre-filled Google Calendar event directly from Splynx Admin (or any
 * deep-link) using the exact same service/WiFi/notes/units/redaction logic as
 * the Dispatch List's +GCal button. If multiple active services match and none
 * was uniquely selected by service_id/IP/description, prompts the user to pick
 * which service to add.
 *
 * Usage: GET gcal_ticket.php?ticket_id=1234[&service_id=1840]
 *        GET gcal_ticket.php?task_id=567[&service_id=1840]
 */

require_once __DIR__ . '/dispatch_info_helpers.php';

$ticketId = isset($_GET['ticket_id']) ? (int)$_GET['ticket_id'] : 0;
$taskId   = isset($_GET['task_id']) ? (int)$_GET['task_id'] : 0;

if ($ticketId <= 0 && $taskId <= 0) {
    http_response_code(400);
    header('Content-Type: text/plain; charset=utf-8');
    echo "Missing or invalid ticket_id / task_id.\n";
    exit;
}

$kind      = $ticketId > 0 ? 'ticket' : 'task';
$id        = $ticketId > 0 ? (string)$ticketId : (string)$taskId;
$key       = "{$kind}:{$id}";
$typeLabel = $kind === 'ticket' ? 'Ticket' : 'Task';

$forceRefresh = filter_var($_GET['refresh'] ?? '0', FILTER_VALIDATE_BOOLEAN);
$overrideSvc  = trim((string)($_GET['service_id'] ?? ''));

$liveMetaMap = [];
$items = resolveDispatchInfoItems([$key], $forceRefresh, $overrideSvc, $liveMetaMap);
$info  = $items[$key] ?? [];
$meta  = $liveMetaMap[$key] ?? [];

global $splynxCustomerURL, $splynxBaseUrl, $apiKey, $apiSecret, $geocodeRegion;
$isSilent = true;

$ticketsRaw = readJsonStore(TICKET_STORE_PATH, []);
$tasksRaw   = readJsonStore(TASK_STORE_PATH, []);

$row = [
    'customer_id'   => $meta['customer_id'] ?? null,
    'customer_name' => $meta['customer_name'] ?? '',
    'phone'         => $meta['phone'] ?? '',
    'subject'       => $meta['subject'] ?? '',
    'address'       => $meta['address'] ?? '',
    'created_at'    => $meta['created_at'] ?? '',
    'lat'           => $meta['lat'] ?? null,
    'lng'           => $meta['lng'] ?? null,
    'ui_url'        => !empty($meta['ui_url']) ? $meta['ui_url'] : rtrim((string)($splynxCustomerURL ?? ''), '/'),
];

if ($kind === 'ticket') {
    foreach ($ticketsRaw as $t) {
        if ((string)($t['ticket_id'] ?? '') === $id) {
            if (!$row['customer_id']) $row['customer_id'] = $t['customer_id'] ?? null;
            if ($row['customer_name'] === '') $row['customer_name'] = (string)($t['customer_name'] ?? '');
            if ($row['phone'] === '') $row['phone'] = (string)($t['customer_phone'] ?? '');
            if ($row['subject'] === '') $row['subject'] = (string)($t['subject'] ?? '');
            if ($row['address'] === '') $row['address'] = (string)($t['service_address'] ?? '');
            if ($row['created_at'] === '') $row['created_at'] = (string)($t['created_at'] ?? '');
            if ($row['lat'] === null && empty($t['no_address']) && empty($t['_clamped']) && is_numeric($t['lat'] ?? null)) {
                $row['lat'] = (float)$t['lat'];
                $row['lng'] = (float)$t['lng'];
            }
            if (!empty($t['ui_url'])) $row['ui_url'] = rtrim((string)$t['ui_url'], '/');
            break;
        }
    }
} else {
    foreach ($tasksRaw as $tk) {
        if ((string)($tk['task_id'] ?? '') === $id) {
            if (!$row['customer_id']) $row['customer_id'] = $tk['related_customer_id'] ?? null;
            if ($row['customer_name'] === '') $row['customer_name'] = (string)($tk['customer_name'] ?? '');
            if ($row['phone'] === '') $row['phone'] = (string)($tk['customer_phone'] ?? '');
            if ($row['subject'] === '') $row['subject'] = (string)($tk['title'] ?? '');
            if ($row['address'] === '') $row['address'] = (string)($tk['address'] ?? '');
            if ($row['created_at'] === '') $row['created_at'] = (string)($tk['created_at'] ?? ($tk['last_status_changed'] ?? ($tk['scheduled_from'] ?? '')));
            if ($row['lat'] === null && empty($tk['no_address']) && empty($tk['_clamped']) && is_numeric($tk['lat'] ?? null)) {
                $row['lat'] = (float)$tk['lat'];
                $row['lng'] = (float)$tk['lng'];
            }
            if (!empty($tk['ui_url'])) $row['ui_url'] = rtrim((string)$tk['ui_url'], '/');
            break;
        }
    }
}

if (($row['subject'] === '' || $row['customer_name'] === '') && !empty($splynxBaseUrl) && !empty($apiKey) && !empty($apiSecret)) {
    $api = new SplynxApiClient($splynxBaseUrl, $apiKey, $apiSecret);
    $api->setConnectTimeout(4);
    $api->setRequestTimeout(8);
    try {
        if ($kind === 'ticket') {
            $lt = $api->get("admin/support/tickets/{$id}", []);
            $lcCode = $api->getLastHttpCode();
            if ($lcCode >= 200 && $lcCode < 300 && is_array($lt) && !empty($lt) && !isset($lt['error'])) {
                if (!$row['customer_id'] && !empty($lt['customer_id'])) $row['customer_id'] = (string)$lt['customer_id'];
                if ($row['subject'] === '' && !empty($lt['subject'])) $row['subject'] = (string)$lt['subject'];
                if ($row['created_at'] === '' && !empty($lt['created_at'])) $row['created_at'] = (string)$lt['created_at'];
            }
        } else {
            $lk = $api->get("admin/scheduling/tasks/{$id}", []);
            $lkCode = $api->getLastHttpCode();
            if ($lkCode >= 200 && $lkCode < 300 && is_array($lk) && !empty($lk) && !isset($lk['error'])) {
                if (!$row['customer_id'] && !empty($lk['related_customer_id'])) $row['customer_id'] = (string)$lk['related_customer_id'];
                if ($row['subject'] === '' && !empty($lk['title'])) $row['subject'] = (string)$lk['title'];
                if ($row['address'] === '' && !empty($lk['address'])) $row['address'] = (string)$lk['address'];
                if ($row['created_at'] === '') $row['created_at'] = (string)($lk['created_at'] ?? ($lk['last_status_changed'] ?? ($lk['scheduled_from'] ?? '')));
            }
        }
        if ($row['customer_id'] && ($row['customer_name'] === '' || $row['address'] === '')) {
            $lc = $api->get("admin/customers/customer/{$row['customer_id']}", []);
            $ccCode = $api->getLastHttpCode();
            if ($ccCode >= 200 && $ccCode < 300 && is_array($lc) && !empty($lc) && !isset($lc['error'])) {
                if ($row['customer_name'] === '' && !empty($lc['name'])) $row['customer_name'] = (string)$lc['name'];
                if ($row['phone'] === '' && !empty($lc['phone'])) $row['phone'] = (string)$lc['phone'];
                if ($row['address'] === '') {
                    $cAddr = trim(trim((string)($lc['street_1'] ?? '')) . (!empty($lc['city']) ? ', ' . trim((string)$lc['city']) : ''));
                    if ($cAddr !== '') $row['address'] = $cAddr;
                }
                if ($row['lat'] === null && !empty($lc['gps'])) {
                    $gp = array_map('trim', explode(',', (string)$lc['gps']));
                    if (count($gp) === 2 && is_numeric($gp[0]) && is_numeric($gp[1]) && !((float)$gp[0] == 0.0 && (float)$gp[1] == 0.0)) {
                        $row['lat'] = (float)$gp[0];
                        $row['lng'] = (float)$gp[1];
                    }
                }
            }
        }
    } catch (Throwable $e) {
        error_log("gcal_ticket: metadata fetch failed for {$key}: " . $e->getMessage());
    }
}

function stripRedactedWordsPhp(string $str): string
{
    if ($str === '' || !defined('DISPATCH_REDACT_WORDS')) {
        return trim($str);
    }
    $raw = DISPATCH_REDACT_WORDS;
    $words = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
    $out = $str;
    foreach ($words as $w) {
        $w = trim((string)$w);
        if ($w === '') continue;
        $esc = preg_quote($w, '/');
        $startsWord = (bool)preg_match('/[a-z0-9]/i', $w[0]);
        $endsWord   = (bool)preg_match('/[a-z0-9]/i', $w[strlen($w) - 1]);
        $pattern = ($startsWord && $endsWord) ? "/\\b{$esc}\\b/i" : "/{$esc}/i";
        $out = preg_replace($pattern, '', $out);
    }
    $lines = array_map(fn($l) => trim(preg_replace('/[ \t]{2,}/', ' ', $l)), explode("\n", $out));
    $out = preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines));
    return trim((string)$out);
}

function formatDateDDMMYYPhp(string $dateStr): string
{
    $s = trim($dateStr);
    if ($s === '' || $s === 'Unscheduled' || $s === 'N/A' || strpos($s, '0000-00-00') === 0 || strpos($s, '-0001-') === 0) {
        return $s !== '' ? $s : 'N/A';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $s, $m)) {
        return "{$m[3]}/{$m[2]}/" . substr($m[1], -2);
    }
    $ts = strtotime($s);
    return $ts !== false ? date('d/m/y', $ts) : $s;
}

function isWifiOnlyNotePhp(string $noteText, array $info): bool
{
    $rem = trim($noteText);
    if ($rem === '') return false;
    $tokens = [];
    if (!empty($info['primary_ssid'])) $tokens[] = (string)$info['primary_ssid'];
    if (!empty($info['ssid'])) $tokens[] = (string)$info['ssid'];
    if (!empty($info['all_ssids']) && is_array($info['all_ssids'])) {
        foreach ($info['all_ssids'] as $s) {
            if ($s) $tokens[] = (string)$s;
        }
    }
    if (!empty($info['password'])) $tokens[] = (string)$info['password'];
    if (!empty($info['all_passwords']) && is_array($info['all_passwords'])) {
        foreach ($info['all_passwords'] as $p) {
            if ($p) $tokens[] = (string)$p;
        }
    }
    if (empty($tokens)) return false;

    $tokens = array_values(array_unique(array_filter($tokens, fn($t) => trim($t) !== '')));
    usort($tokens, fn($a, $b) => strlen($b) <=> strlen($a));
    foreach ($tokens as $tok) {
        $rem = preg_replace('/' . preg_quote($tok, '/') . '/i', ' ', $rem);
    }
    $rem = preg_replace('/\b(?:wi-?fi|wireless|wlan|ssid|network\s*name|password|passphrase|pass|pw|psk|wpa2?|key)\b/i', ' ', $rem);
    $rem = preg_replace('/[\s:=\-\/|,;()+]+/', '', $rem);
    return $rem === '';
}

// If multiple candidate services exist without a unique match (or if an explicit
// service_id override did not resolve to an active service), prompt the user to choose.
$candidateList  = (!empty($info['services']) && is_array($info['services'])) ? $info['services'] : [];
$matchReason    = (string)($info['match_reason'] ?? '');
$isUniqueMatch  = !empty($info['match_unique']);
$overrideFailed = ($overrideSvc !== '' && $matchReason !== 'manual' && (string)($info['service_id'] ?? '') !== $overrideSvc);
$showChooser    = ($overrideFailed && !empty($candidateList)) || (!$isUniqueMatch && count($candidateList) > 1);

if ($overrideFailed && empty($candidateList)) {
    $custDisplay = htmlspecialchars(trim((string)$row['customer_name']) ?: 'Customer', ENT_QUOTES, 'UTF-8');
    $subjDisplay = htmlspecialchars(stripRedactedWordsPhp((string)$row['subject']), ENT_QUOTES, 'UTF-8');
    $idParamName = $kind === 'ticket' ? 'ticket_id' : 'task_id';
    $fallbackHref = '?' . $idParamName . '=' . rawurlencode($id) . ($forceRefresh ? '&refresh=1' : '');
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Service Not Found - +GCal</title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="stylesheet" href="assets/tailwind_dispatch.css?v=<?php echo file_exists(__DIR__ . '/assets/tailwind_dispatch.css') ? (int)filemtime(__DIR__ . '/assets/tailwind_dispatch.css') : time(); ?>">
</head>
<body class="bg-slate-100 min-h-screen flex items-center justify-center p-4">
    <div class="bg-white rounded-xl shadow-xl border border-slate-300 max-w-lg w-full overflow-hidden">
        <div class="bg-slate-900 text-white px-5 py-3 flex items-center justify-between">
            <div class="text-sm font-black uppercase tracking-wider">+GCal Notice</div>
            <div class="text-xs text-slate-300 font-bold"><?php echo htmlspecialchars($typeLabel . ' #' . $id, ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <div class="p-5 space-y-4">
            <div>
                <div class="text-base font-bold text-slate-900"><?php echo $custDisplay; ?></div>
                <div class="text-xs text-slate-600 mt-0.5"><?php echo $subjDisplay; ?></div>
            </div>
            <div class="p-3 rounded-lg bg-amber-50 border border-amber-300 text-xs text-amber-900 font-medium">
                Requested service #<?php echo htmlspecialchars($overrideSvc, ENT_QUOTES, 'UTF-8'); ?> was not found, and this customer has no active services.
            </div>
            <a href="<?php echo htmlspecialchars($fallbackHref, ENT_QUOTES, 'UTF-8'); ?>" class="inline-block bg-blue-600 hover:bg-blue-700 text-white text-xs font-bold px-4 py-2 rounded-lg">Continue to Google Calendar without service</a>
        </div>
    </div>
</body>
</html>
    <?php
    exit;
}

if ($showChooser) {
    $custDisplay = htmlspecialchars(trim((string)$row['customer_name']) ?: 'Customer', ENT_QUOTES, 'UTF-8');
    $subjDisplay = htmlspecialchars(stripRedactedWordsPhp((string)$row['subject']), ENT_QUOTES, 'UTF-8');
    $idParamName = $kind === 'ticket' ? 'ticket_id' : 'task_id';
    $refreshQs   = $forceRefresh ? '&refresh=1' : '';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Choose Service for Google Calendar</title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="stylesheet" href="assets/tailwind_dispatch.css?v=<?php echo file_exists(__DIR__ . '/assets/tailwind_dispatch.css') ? (int)filemtime(__DIR__ . '/assets/tailwind_dispatch.css') : time(); ?>">
</head>
<body class="bg-slate-100 min-h-screen flex items-center justify-center p-4">
    <div class="bg-white rounded-xl shadow-xl border border-slate-300 max-w-xl w-full overflow-hidden">
        <div class="bg-slate-900 text-white px-5 py-3 flex items-center justify-between">
            <div class="text-sm font-black uppercase tracking-wider">Select Service for +GCal</div>
            <div class="text-xs text-slate-300 font-bold"><?php echo htmlspecialchars($typeLabel . ' #' . $id, ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <div class="p-5 space-y-4">
            <div>
                <div class="text-base font-bold text-slate-900"><?php echo $custDisplay; ?></div>
                <div class="text-xs text-slate-600 mt-0.5"><?php echo $subjDisplay; ?></div>
            </div>
            <?php if ($overrideFailed): ?>
            <div class="p-2.5 rounded-lg bg-amber-50 border border-amber-300 text-xs text-amber-900 font-medium">
                Requested service #<?php echo htmlspecialchars($overrideSvc, ENT_QUOTES, 'UTF-8'); ?> was not found among active services. Pick an active service below:
            </div>
            <?php else: ?>
            <p class="text-xs text-slate-700 font-medium">Multiple active services match this ticket. Pick which service to add to Google Calendar:</p>
            <?php endif; ?>
            <div class="space-y-2">
                <?php foreach ($candidateList as $svc):
                    $sid   = (string)($svc['id'] ?? '');
                    $sDesc = stripRedactedWordsPhp((string)($svc['description'] ?? ''));
                    $sAddr = stripRedactedWordsPhp((string)($svc['address'] ?? ''));
                    $sIp   = (string)($svc['ipv4'] ?? '');
                    $sSsid = (string)($svc['primary_ssid'] ?? ($svc['ssid'] ?? ''));
                    $sNote = stripRedactedWordsPhp((string)($svc['service_note'] ?? ''));
                    $href  = '?' . $idParamName . '=' . rawurlencode($id) . '&service_id=' . rawurlencode($sid) . $refreshQs;
                ?>
                <a href="<?php echo htmlspecialchars($href, ENT_QUOTES, 'UTF-8'); ?>" class="block p-3 rounded-lg border border-slate-300 hover:border-blue-500 hover:bg-blue-50/50 transition">
                    <div class="flex items-center justify-between gap-2">
                        <span class="text-xs font-black text-blue-700">#<?php echo htmlspecialchars($sid, ENT_QUOTES, 'UTF-8'); ?><?php echo $sDesc !== '' ? ' - ' . htmlspecialchars($sDesc, ENT_QUOTES, 'UTF-8') : ''; ?></span>
                        <?php if ($sIp !== ''): ?>
                        <span class="text-[11px] font-mono bg-slate-100 text-slate-700 px-1.5 py-0.5 rounded"><?php echo htmlspecialchars($sIp, ENT_QUOTES, 'UTF-8'); ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($sAddr !== ''): ?>
                    <div class="text-xs text-slate-700 mt-1"><?php echo htmlspecialchars($sAddr, ENT_QUOTES, 'UTF-8'); ?></div>
                    <?php endif; ?>
                    <?php if ($sSsid !== '' || $sNote !== ''): ?>
                    <div class="text-[11px] text-slate-500 mt-1 truncate">
                        <?php if ($sSsid !== ''): ?><b>SSID:</b> <?php echo htmlspecialchars($sSsid, ENT_QUOTES, 'UTF-8'); ?> <?php endif; ?>
                        <?php if ($sNote !== ''): ?><span><?php echo htmlspecialchars($sNote, ENT_QUOTES, 'UTF-8'); ?></span><?php endif; ?>
                    </div>
                    <?php endif; ?>
                </a>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</body>
</html>
    <?php
    exit;
}

// Apply matched service address/coordinates when provided
if (!empty($info['matched_address'])) {
    $row['address'] = (string)$info['matched_address'];
}
if (isset($info['matched_lat'], $info['matched_lng']) && is_numeric($info['matched_lat']) && is_numeric($info['matched_lng'])) {
    $la = (float)$info['matched_lat'];
    $lo = (float)$info['matched_lng'];
    if (!($la == 0.0 && $lo == 0.0)) {
        $row['lat'] = $la;
        $row['lng'] = $lo;
    }
}

$baseUiUrl = rtrim((string)$row['ui_url'], '/');
$itemUrl = '';
if ($baseUiUrl !== '') {
    $itemUrl = $kind === 'ticket'
        ? "{$baseUiUrl}/admin/tickets/opened--view?id=" . rawurlencode($id)
        : "{$baseUiUrl}/admin/scheduling/tasks--view?id=" . rawurlencode($id);
}
$customerUrl = ($baseUiUrl !== '' && !empty($row['customer_id']))
    ? "{$baseUiUrl}/admin/customers/view?id=" . rawurlencode((string)$row['customer_id'])
    : '';

$custName = trim((string)$row['customer_name']);
$subjectClean = stripRedactedWordsPhp((string)$row['subject']);
$title = ($custName !== '' && $custName !== 'No Customer' && $custName !== 'Unknown')
    ? $custName
    : "{$typeLabel} #{$id}: {$subjectClean}";

$lines = [];
$lines[] = "{$typeLabel} #{$id}: {$subjectClean}";
if ($itemUrl !== '') {
    $lines[] = "{$typeLabel} Link: {$itemUrl}";
}
if ($customerUrl !== '') {
    $lines[] = "Customer Link: {$customerUrl}";
}
$phonesStr = (!empty($info['phones']) && is_array($info['phones']))
    ? implode(', ', $info['phones'])
    : ($row['phone'] !== '' ? $row['phone'] : 'N/A');
$lines[] = "Phone: {$phonesStr}";
$lines[] = 'Date Created: ' . formatDateDDMMYYPhp((string)$row['created_at']);

$primarySsid = (string)($info['primary_ssid'] ?? ($info['ssid'] ?? ''));
$allSsids    = (!empty($info['all_ssids']) && is_array($info['all_ssids'])) ? $info['all_ssids'] : ($primarySsid !== '' ? [$primarySsid] : []);
$otherSsids  = array_values(array_filter($allSsids, fn($s) => (string)$s !== $primarySsid));
if ($primarySsid !== '') $lines[] = "WiFi SSID: {$primarySsid}";
if (!empty($otherSsids)) $lines[] = 'Other SSIDs: ' . implode(', ', $otherSsids);
if (!empty($info['password'])) $lines[] = "WiFi Password: {$info['password']}";
if (!empty($info['ipv4'])) $lines[] = "IP: {$info['ipv4']}";

if (!empty($info['service_note'])) {
    $cleanedNote = stripRedactedWordsPhp((string)$info['service_note']);
    if ($cleanedNote !== '' && (!empty($info['wifi_conflict']) || !isWifiOnlyNotePhp($cleanedNote, $info))) {
        $lines[] = '';
        $lines[] = !empty($info['wifi_conflict']) ? 'Service Note (differs from Unit):' : 'Service Note:';
        $lines[] = $cleanedNote;
    }
}

if (!empty($info['units']) && is_array($info['units'])) {
    $unitLines = [];
    foreach ($info['units'] as $uk => $uv) {
        $cleanedUv = stripRedactedWordsPhp((string)$uv);
        if ($cleanedUv !== '') {
            $unitLines[] = "{$uk}: {$cleanedUv}";
        }
    }
    if (!empty($unitLines)) {
        $lines[] = '';
        foreach ($unitLines as $ul) $lines[] = $ul;
    }
}

if ($row['lat'] !== null && $row['lng'] !== null) {
    $lines[] = '';
    $lines[] = "Map: https://www.google.com/maps/search/?api=1&query={$row['lat']},{$row['lng']}";
}

$details = implode("\n", $lines);
$detailsLen = function_exists('mb_strlen') ? mb_strlen($details, 'UTF-8') : strlen($details);
if ($detailsLen > 3500) {
    $details = (function_exists('mb_substr') ? mb_substr($details, 0, 3480, 'UTF-8') : substr($details, 0, 3480)) . "\n...(truncated)";
}

// Compute +30 min default rounded up to next 5-min mark, 30-min event duration
$tzName = defined('DISPATCH_TIMEZONE') ? (string)DISPATCH_TIMEZONE : date_default_timezone_get();
if (in_array(strtoupper($tzName), ['UTC', 'ETC/UTC', 'GMT', 'GMT+0'], true) && strtolower((string)($geocodeRegion ?? '')) === 'nz') {
    $tzName = 'Pacific/Auckland';
}
try {
    $tz = new DateTimeZone($tzName);
} catch (Throwable $e) {
    $tz = new DateTimeZone('UTC');
}
$targetTs = time() + 30 * 60;
$remSec   = $targetTs % 300;
if ($remSec !== 0) {
    $targetTs += (300 - $remSec);
}
$startDt = (new DateTimeImmutable('@' . $targetTs))->setTimezone($tz);
$endDt   = $startDt->modify('+30 minutes');
$datesParam = $startDt->format('Ymd\THis') . '/' . $endDt->format('Ymd\THis');

$location = stripRedactedWordsPhp((string)$row['address']);
$gcalUrl = 'https://calendar.google.com/calendar/render?action=TEMPLATE'
    . '&text=' . rawurlencode($title)
    . '&dates=' . rawurlencode($datesParam)
    . '&location=' . rawurlencode($location)
    . '&details=' . rawurlencode($details);

header('Cache-Control: no-store');
header('Location: ' . $gcalUrl, true, 302);
exit;
