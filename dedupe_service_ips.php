#!/usr/bin/env php
<?php
/**
 * Find IPv4 addresses with multiple Paused/Stopped Internet Services (same or across customers),
 * keep only the most recent Paused service, and archive the older ones.
 *
 * Usage:
 *   php dedupe_service_ips.php --test
 *   php dedupe_service_ips.php --customer=3659 --test
 *   php dedupe_service_ips.php --customer=3659
 *   php dedupe_service_ips.php
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$options = getopt('', [
    'test',
    'same-customer-only',
    'clear-ip',
    'customer:',
    'ip:',
    'help',
]);

if (isset($options['help'])) {
    echo <<<HELP
Usage: php dedupe_service_ips.php [OPTIONS]

Options:
  --test                Dry-run mode; display all duplicate-paused IPs and planned actions without modifying Splynx
  --customer=ID         Only process duplicate-paused IPs involving this customer ID (e.g. --customer=3659)
  --ip=ADDRESS          Only process this specific IPv4 address
  --same-customer-only  Skip IPs where the paused services belong to different customers
  --clear-ip            Also clear ipv4 when archiving (by default IP is kept for historical reference)
  --help                Show this help message

HELP;
    exit(0);
}

$dryRun           = isset($options['test']);
$sameCustomerOnly = isset($options['same-customer-only']);
$clearIp          = isset($options['clear-ip']);
$filterCustomerId = isset($options['customer']) ? (int)$options['customer'] : null;
$filterIp         = isset($options['ip']) ? normalizeIp((string)$options['ip']) : null;

$configFile = __DIR__ . '/config.php';
if (!file_exists($configFile)) {
    fwrite(STDERR, "ERROR: config.php not found in " . __DIR__ . "\n");
    exit(1);
}
require_once $configFile;

$baseUrl = $splynxBaseUrl ?? $splynxUrl ?? (defined('SPLYNX_API_URL') ? SPLYNX_API_URL : null);
$key     = $apiKey ?? (defined('SPLYNX_API_KEY') ? SPLYNX_API_KEY : null);
$secret  = $apiSecret ?? (defined('SPLYNX_API_SECRET') ? SPLYNX_API_SECRET : null);

if (!$baseUrl || !$key || !$secret) {
    fwrite(STDERR, "ERROR: Could not find \$splynxBaseUrl / \$apiKey / \$apiSecret in config.php\n");
    exit(1);
}

$baseUrl = rtrim($baseUrl, '/');
if (!preg_match('#/api/2\.0$#', $baseUrl)) {
    $baseUrl .= '/api/2.0';
}

function normalizeIp(?string $ip): string
{
    $ip = trim((string)$ip);
    if ($ip === '' || $ip === '0.0.0.0') {
        return '';
    }
    $ip = preg_replace('#/32$#', '', $ip);
    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? $ip : '';
}

function splynxRequest(string $method, string $baseUrl, string $key, string $secret, string $endpoint, ?array $payload = null): array
{
    $url = $baseUrl . '/' . ltrim($endpoint, '/');
    $ch = curl_init($url);

    $headers = [
        'Accept: application/json',
        'Content-Type: application/json',
    ];

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST  => strtoupper($method),
        CURLOPT_USERPWD        => $key . ':' . $secret,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_TIMEOUT        => 120,
    ]);

    if ($payload !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    }

    $body = curl_exec($ch);
    $curlErr = curl_error($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($curlErr !== '') {
        throw new RuntimeException("cURL error on {$method} {$endpoint}: {$curlErr}");
    }

    $decoded = $body !== '' ? json_decode($body, true) : null;
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = is_array($decoded) ? json_encode($decoded) : $body;
        throw new RuntimeException("HTTP {$httpCode} on {$method} {$endpoint}: {$msg}");
    }

    return is_array($decoded) ? $decoded : [];
}

function validDateOrEmpty(?string $date): string
{
    $date = trim((string)$date);
    if ($date === '' || $date === '0000-00-00') {
        return '';
    }
    return $date;
}

function sortMostRecentFirst(array &$services): void
{
    usort($services, function (array $a, array $b): int {
        // 1. Latest invoiced_until first
        $invA = validDateOrEmpty($a['invoiced_until'] ?? '');
        $invB = validDateOrEmpty($b['invoiced_until'] ?? '');
        if ($invA !== $invB) {
            return strcmp($invB, $invA);
        }

        // 2. Latest start_date first
        $startA = validDateOrEmpty($a['start_date'] ?? '');
        $startB = validDateOrEmpty($b['start_date'] ?? '');
        if ($startA !== $startB) {
            return strcmp($startB, $startA);
        }

        // 3. Highest service ID first
        return ((int)$b['id']) <=> ((int)$a['id']);
    });
}

echo ($dryRun ? "[TEST / DRY-RUN MODE] " : "[LIVE MODE] ") . "Fetching customers and internet services from Splynx...\n";

try {
    $customersRaw = [];
    $seenCustIds = [];
    $custLimit = 5000;
    $custOffset = 0;
    while (true) {
        $cBatch = splynxRequest('GET', $baseUrl, $key, $secret, 'admin/customers/customer?' . http_build_query(['limit' => $custLimit, 'offset' => $custOffset]));
        if (empty($cBatch)) {
            break;
        }
        $added = 0;
        foreach ($cBatch as $cRow) {
            $cid = isset($cRow['id']) ? (int)$cRow['id'] : null;
            if ($cid === null || isset($seenCustIds[$cid])) {
                break 2;
            }
            $seenCustIds[$cid] = true;
            $customersRaw[] = $cRow;
            $added++;
        }
        if (count($cBatch) < $custLimit || $added === 0) {
            break;
        }
        $custOffset += $custLimit;
    }

    // Fetch paused/stopped services (plus active solely to warn if an active service shares the IP)
    $statusesToFetch = ['paused', 'stopped', 'active'];
    $servicesById = [];
    $svcLimit = 5000;
    foreach ($statusesToFetch as $st) {
        $svcOffset = 0;
        $stCount = 0;
        $seenStIds = [];
        try {
            while (true) {
                $qs = http_build_query([
                    'main_attributes' => ['status' => $st],
                    'limit' => $svcLimit,
                    'offset' => $svcOffset,
                ]);
                $batch = splynxRequest('GET', $baseUrl, $key, $secret, "admin/customers/customer/0/internet-services?{$qs}");
                if (empty($batch)) {
                    break;
                }
                $added = 0;
                foreach ($batch as $svc) {
                    $sid = isset($svc['id']) ? (int)$svc['id'] : null;
                    if ($sid === null || isset($seenStIds[$sid])) {
                        break 2;
                    }
                    $seenStIds[$sid] = true;
                    $servicesById[$sid] = $svc;
                    $stCount++;
                    $added++;
                }
                if (count($batch) < $svcLimit || $added === 0) {
                    break;
                }
                $svcOffset += $svcLimit;
            }
            echo "  status={$st}: {$stCount} services\n";
        } catch (RuntimeException $e) {
            if (strpos($e->getMessage(), 'HTTP 400') !== false || strpos($e->getMessage(), 'HTTP 422') !== false) {
                continue;
            }
            throw $e;
        }
    }
    $servicesRaw = array_values($servicesById);
} catch (Throwable $e) {
    fwrite(STDERR, "FATAL: " . $e->getMessage() . "\n");
    exit(1);
}

$customers = [];
foreach ($customersRaw as $c) {
    if (isset($c['id'])) {
        $customers[(int)$c['id']] = $c;
    }
}

$pausedByIp = [];
$activeByIp = [];

foreach ($servicesRaw as $svc) {
    if ((string)($svc['deleted'] ?? '0') === '1') {
        continue;
    }

    $ip = normalizeIp($svc['ipv4'] ?? '');
    if ($ip === '') {
        continue;
    }

    $status = strtolower((string)($svc['status'] ?? ''));
    if ($status === 'paused' || $status === 'stopped') {
        $pausedByIp[$ip][] = $svc;
    } elseif ($status === 'active') {
        $activeByIp[$ip][] = $svc;
    }
}

$duplicatePaused = array_filter($pausedByIp, fn(array $list): bool => count($list) > 1);
ksort($duplicatePaused, SORT_NATURAL);

echo sprintf(
    "Loaded %d customers. Found %d IPv4 addresses with multiple paused services.\n\n",
    count($customers),
    count($duplicatePaused)
);

$stats = [
    'ips_matched'        => 0,
    'archived'           => 0,
    'would_archive'      => 0,
    'skipped_cross_cust' => 0,
    'errors'             => 0,
];
$affectedIpSummary = [];

foreach ($duplicatePaused as $ip => $services) {
    if ($filterIp !== null && $ip !== $filterIp) {
        continue;
    }

    $custIds = array_unique(array_map(fn($s) => (int)$s['customer_id'], $services));
    if ($filterCustomerId !== null && !in_array($filterCustomerId, $custIds, true)) {
        continue;
    }

    $stats['ips_matched']++;
    $isCrossCustomer = count($custIds) > 1;
    $tag = $isCrossCustomer ? 'CROSS-CUSTOMER' : 'SAME-CUSTOMER';

    sortMostRecentFirst($services);
    $keep = $services[0];
    $toArchive = array_slice($services, 1);

    echo "=== IP {$ip} [{$tag}] (" . count($services) . " paused services) ===\n";

    if (!empty($activeByIp[$ip])) {
        $activeDesc = array_map(
            fn($a) => "Svc #" . (int)$a['id'] . " (Cust #" . (int)$a['customer_id'] . ")",
            $activeByIp[$ip]
        );
        echo "  [WARNING] Active service(s) ALSO use {$ip}: " . implode(', ', $activeDesc) . "\n";
    }

    foreach ($services as $idx => $s) {
        $cid = (int)$s['customer_id'];
        $cname = $customers[$cid]['name'] ?? 'Unknown';
        $cstatus = $customers[$cid]['status'] ?? '?';
        $role = ($idx === 0) ? 'KEEP   ' : 'ARCHIVE';
        echo sprintf(
            "  [%s] IP: %-15s | Svc #%d | Cust #%d (%s [%s]) | Status: %-7s | InvoicedUntil: %-10s | Start: %-10s | Desc: %s\n",
            $role,
            $ip,
            (int)$s['id'],
            $cid,
            $cname,
            $cstatus,
            $s['status'] ?? '',
            validDateOrEmpty($s['invoiced_until'] ?? '') ?: '-',
            validDateOrEmpty($s['start_date'] ?? '') ?: '-',
            $s['description'] ?? ''
        );
    }

    if ($isCrossCustomer && $sameCustomerOnly) {
        echo "  -> SKIPPED: Cross-customer (--same-customer-only enabled)\n\n";
        $stats['skipped_cross_cust']++;
        continue;
    }

    $archiveIds = array_map(fn($s) => '#' . (int)$s['id'], $toArchive);
    $affectedIpSummary[] = sprintf(
        "  %-15s | %-14s | keep Svc #%-5d | archive: %s",
        $ip,
        $tag,
        (int)$keep['id'],
        implode(', ', $archiveIds)
    );

    foreach ($toArchive as $s) {
        $cid = (int)$s['customer_id'];
        $sid = (int)$s['id'];

        if ($dryRun) {
            echo sprintf(
                "  -> [TEST] Would archive Svc #%d (Cust #%d, IP %s)%s\n",
                $sid,
                $cid,
                $ip,
                $clearIp ? " and clear ipv4" : ""
            );
            $stats['would_archive']++;
            continue;
        }

        $payload = ['status' => 'hidden'];
        if ($clearIp) {
            $payload['ipv4'] = '';
        }

        try {
            splynxRequest(
                'PUT',
                $baseUrl,
                $key,
                $secret,
                "admin/customers/customer/{$cid}/internet-services--{$sid}",
                $payload
            );
            echo sprintf("  -> ARCHIVED Svc #%d (Cust #%d, IP %s)\n", $sid, $cid, $ip);
            $stats['archived']++;
        } catch (Throwable $e) {
            echo sprintf("  -> ERROR archiving Svc #%d (Cust #%d, IP %s): %s\n", $sid, $cid, $ip, $e->getMessage());
            $stats['errors']++;
        }
    }

    echo "\n";
}

echo "==================== SUMMARY ====================\n";
echo "Duplicate-paused IPs matched: {$stats['ips_matched']}\n";
if ($dryRun) {
    echo "Services to archive (test):   {$stats['would_archive']}\n";
} else {
    echo "Services archived:            {$stats['archived']}\n";
}
if ($sameCustomerOnly) {
    echo "Skipped (cross-customer):     {$stats['skipped_cross_cust']}\n";
}
echo "API errors:                   {$stats['errors']}\n";

if (!empty($affectedIpSummary)) {
    echo "\nAffected IP addresses (" . count($affectedIpSummary) . "):\n";
    echo implode("\n", $affectedIpSummary) . "\n";
}

if (!$dryRun && $stats['archived'] > 0) {
    echo "\nNext steps on MikroTik + Splynx:\n";
    echo "  1. On MikroTik: /ip/firewall/address-list/remove [find where list~\"^SpLBL_\"]\n";
    echo "  2. In Splynx:   Networking -> Routers -> Resync\n";
}