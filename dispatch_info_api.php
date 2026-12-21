<?php
/**
 * Splynx Dispatch Info API Endpoint
 *
 * Read-only endpoint that fetches the corresponding service's Notes to extract
 * WiFi SSID/Password, full service note text, IP address, customer phone numbers,
 * and any customer custom fields explicitly configured in config.php.
 *
 * Usage: GET dispatch_info_api.php?keys=ticket:123,task:456[&refresh=1][&service_id=1840]
 */

require_once __DIR__ . '/dispatch_info_helpers.php';

header('Content-Type: application/json');

$keysParam     = trim((string)($_GET['keys'] ?? ''));
$forceRefresh  = filter_var($_GET['refresh'] ?? '0', FILTER_VALIDATE_BOOLEAN);
$overrideSvcId = trim((string)($_GET['service_id'] ?? ''));

if ($keysParam === '') {
    echo json_encode(['ok' => true, 'items' => []]);
    exit;
}

$rawKeys = array_values(array_unique(array_filter(array_map('trim', explode(',', $keysParam)))));
$itemsOut = resolveDispatchInfoItems($rawKeys, $forceRefresh, $overrideSvcId);

echo json_encode(['ok' => true, 'items' => $itemsOut]);
