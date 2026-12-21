<?php
/**
 * Shared Splynx Dispatch Info Resolver
 *
 * Used by dispatch_info_api.php and gcal_ticket.php to extract WiFi SSID/Password,
 * full service note text, IP address, customer phone numbers, and any customer
 * custom fields explicitly configured in config.php.
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/store_helpers.php';
require_once __DIR__ . '/SplynxApiClient.php';

if (!defined('DISPATCH_INFO_CACHE_PATH')) {
    define('DISPATCH_INFO_CACHE_PATH', '/dev/shm/splynx_dispatch_info_cache.json');
}
if (!defined('DISPATCH_INFO_CACHE_TTL')) {
    define('DISPATCH_INFO_CACHE_TTL', 86400); // 24 hours
}
if (!defined('DISPATCH_INFO_CACHE_VERSION')) {
    define('DISPATCH_INFO_CACHE_VERSION', 11);
}

function cleanWifiValue(string $val): string
{
    $val = trim($val);
    if (strlen($val) >= 2) {
        $first = $val[0];
        $last  = $val[strlen($val) - 1];
        if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
            $val = substr($val, 1, -1);
        }
    }
    return trim($val);
}

function getConfiguredWifiPrefixes(): array
{
    if (!defined('WIFI_SSID_PREFIX')) {
        return [];
    }
    $raw = WIFI_SSID_PREFIX;
    if (is_string($raw)) {
        $raw = array_map('trim', explode(',', $raw));
    }
    if (!is_array($raw)) {
        return [];
    }
    $out = [];
    foreach ($raw as $p) {
        $p = trim((string)$p);
        if ($p !== '') {
            $out[] = $p;
        }
    }
    return $out;
}

function normalizeNoteLines(string $raw): array
{
    $text = preg_replace('/<\s*br\s*\/?>/i', "\n", $raw);
    $text = preg_replace('/<\/\s*(?:p|div|li|tr|h[1-6])\s*>/i', "\n", $text);
    $text = strip_tags($text);
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace("\xC2\xA0", ' ', $text);
    $lines = preg_split('/\r\n|\r|\n/', $text);
    $clean = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line !== '') {
            $clean[] = $line;
        }
    }
    return $clean;
}

function uniqueKeepLast(array $items): array
{
    $rev = array_reverse($items);
    $seen = [];
    $out = [];
    foreach ($rev as $item) {
        $key = strtolower(trim($item));
        if ($key === '' || isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $item;
    }
    return array_reverse($out);
}

function collectServiceNoteFields(array $svc): array
{
    $found = [];
    foreach (['note', 'notes', 'memo', 'comment'] as $field) {
        if (!isset($svc[$field]) || is_array($svc[$field]) || is_object($svc[$field])) {
            continue;
        }
        $val = trim((string)$svc[$field]);
        if ($val !== '') {
            $found[$field] = $val;
        }
    }
    if (isset($svc['additional_attributes']) && is_array($svc['additional_attributes'])) {
        foreach ($svc['additional_attributes'] as $k => $v) {
            if (is_array($v) || is_object($v) || is_bool($v)) continue;
            $keyStr = (string)$k;
            if (preg_match('/_(?:id|count|enabled|flag|hash|type|mode|at|date|time|version|status|last)$/i', $keyStr)) continue;
            if (!preg_match('/(?:note|memo|comment|ssid|(?:wi-?fi|wireless).*(?:note|ssid|pass|pw|psk|key))/i', $keyStr)) continue;
            $val = trim((string)$v);
            if ($val === '' || $val === '0' || $val === '1') continue;
            $hasSsidLabel = (bool)preg_match('/^(?:(?:2\.4|5)\s*g(?:hz)?\s*)?(?:wi-?fi|wireless|wlan)?\s*(?:ssid|network\s*name|wifi\s*name|wireless\s*name)\s*[:=\-]/i', $val);
            $hasPassLabel = (bool)preg_match('/^(?:(?:2\.4|5)\s*g(?:hz)?\s*)?(?:wi-?fi|wireless|wlan)?\s*(?:password|passphrase|pass|pw|psk|wpa2?(?:\s*key)?|key)\s*[:=\-]/i', $val);
            if (preg_match('/ssid/i', $keyStr) && !$hasSsidLabel) {
                $found['attr.' . $keyStr] = 'SSID: ' . $val;
            } elseif (preg_match('/(?:pass|pw|psk|key)/i', $keyStr) && !$hasPassLabel) {
                $found['attr.' . $keyStr] = 'Password: ' . $val;
            } else {
                $found['attr.' . $keyStr] = $val;
            }
        }
    }
    return $found;
}

function buildRawServiceNoteText(array $svc): string
{
    $fields = collectServiceNoteFields($svc);
    $parts = [];
    $seen  = [];
    foreach ($fields as $val) {
        if (!isset($seen[$val])) {
            $seen[$val] = true;
            $parts[] = $val;
        }
    }
    return implode("\n", $parts);
}

function buildServiceNoteText(array $svc): array
{
    $fields = collectServiceNoteFields($svc);
    $chunks = [];
    $sources = [];
    $seenNorm = [];

    foreach ($fields as $field => $raw) {
        $lines = normalizeNoteLines($raw);
        $text = implode("\n", $lines);
        if ($text === '') {
            continue;
        }
        $norm = strtolower(preg_replace('/\s+/', ' ', $text));
        if (isset($seenNorm[$norm])) {
            continue;
        }
        $seenNorm[$norm] = true;
        $sources[] = $field;
        if ($field === 'memo' && !empty($chunks)) {
            $chunks[] = 'Memo: ' . $text;
        } elseif ($field === 'comment' && !empty($chunks)) {
            $chunks[] = 'Comment: ' . $text;
        } else {
            $chunks[] = $text;
        }
    }

    return [
        'text'   => implode("\n", $chunks),
        'source' => !empty($sources) ? implode(',', $sources) : 'none',
    ];
}

function parseWifiFromNotes(string $raw): ?array
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }

    $lines = normalizeNoteLines($raw);
    if (empty($lines)) {
        return null;
    }

    $ssids = [];
    $wifiHints = [];
    $explicitPasswords = [];
    $genericPasswords = [];
    $ssidPasswordPairs = [];
    $lastSsid = null;

    $recordSsid = function (string $s) use (&$ssids, &$lastSsid) {
        if ($s !== '') {
            $ssids[] = $s;
            $lastSsid = $s;
        }
    };
    $pairPassword = function (?string $ssid, string $pw) use (&$ssidPasswordPairs) {
        if ($ssid !== null && $ssid !== '' && $pw !== '') {
            $ssidPasswordPairs[strtolower($ssid)] = $pw;
        }
    };

    $nonWifiPwPrefix = '/\b(?:admin|router|mikrotik|cpe|dish|radio|cambium|ubnt|ubiquiti|pppoe|radius|sip|voip|portal|splynx|gui|web|ssh|winbox|login|user|account|email|voicemail|pin|alarm|gate|ap|ont|onu)\b/i';
    $pwLabelRegex = '(?:wi-?fi\s*|wireless\s*|wlan\s*)?(?:password|passphrase|pass|pw|psk|wpa2?(?:\s*key)?|key)';
    $nonSsidHints = '/^(?:yes|no|none|n\/a|na|enabled|disabled|on|off|true|false|own\s*router|customer\s*own)$/i';

    $knownLabeledFieldRegex = '/^(?:(?:router|ip(?:\s*address)?|ipv4|mac|pppoe|username|user|login|port|vlan|model|serial|sn|customer|address|location|phone|notes?|ssid|network\s*name|wi-?fi(?:\s*name)?|wireless(?:\s*name)?|wlan(?:\s*name)?|password|passphrase|pass|pw|psk|wpa2?(?:\s*key)?|key|tower|ap|sector|signal|date|email|contact)\s*[:=]|(?:router|pppoe|address|location|customer|network\s*name|wi-?fi\s*name|wireless\s*name|password|passphrase)\s*-)/i';

    $prefixes  = getConfiguredWifiPrefixes();
    $prefixAlt = !empty($prefixes) ? implode('|', array_map(fn($p) => preg_quote($p, '/'), $prefixes)) : '';

    $splitPrefixedValue = function (string $val) use ($prefixAlt): ?array {
        if ($prefixAlt === '') return null;
        if (preg_match('/^((?:' . $prefixAlt . ')[^\s:=\/,;)+|(]*)(?:[\s:=\/,;+|\-()]+(.+))?$/i', $val, $pm) && !empty($pm[2])) {
            $s = rtrim(cleanWifiValue($pm[1]), ':,;/=+|');
            $restPw = preg_replace('/^[\s:=\-\/|+]+/', '', trim($pm[2]));
            $restPw = preg_replace('/^(?:wi-?fi\s*)?(?:password|passphrase|pass|pw|psk|key)\s*[:=\-]\s*/i', '', $restPw);
            $restPw = preg_replace('/^[\s:=\-\/|+]+/', '', $restPw);
            $restPw = cleanWifiValue($restPw);
            if ($s !== '' && $restPw !== '') {
                return [$s, $restPw];
            }
        }
        return null;
    };

    $lineCount = count($lines);
    for ($i = 0; $i < $lineCount; $i++) {
        $line = $lines[$i];

        if (preg_match('/^(?:(?:2\.4|5)\s*g(?:hz)?\s*)?(?:wi-?fi|wireless|wlan)?\s*(?:ssid|network\s*name|wifi\s*name|wireless\s*name)(?:\s*\((?:2\.4|5)\s*g(?:hz)?\))?\s*[:=\-]\s*(.+?)\s*(?:[,;|\/]|\s+)\s*' . $pwLabelRegex . '\s*[:=\-]\s*(.+)$/i', $line, $m)) {
            $s = cleanWifiValue($m[1]);
            $p = cleanWifiValue($m[2]);
            $recordSsid($s);
            if ($p !== '') {
                $explicitPasswords[] = $p;
                $pairPassword($s, $p);
            }
            continue;
        }

        if (preg_match('/^(?:wi-?fi|wireless|wlan)\s*[:=\-]\s*(.+?)\s*(?:[,;|\/]|\s+)\s*' . $pwLabelRegex . '\s*[:=\-]\s*(.+)$/i', $line, $m)) {
            $s = cleanWifiValue($m[1]);
            $p = cleanWifiValue($m[2]);
            $lineSsid = null;
            if ($s !== '' && !preg_match($nonSsidHints, $s)) {
                $recordSsid($s);
                $lineSsid = $s;
            }
            if ($p !== '') {
                $explicitPasswords[] = $p;
                $pairPassword($lineSsid, $p);
            }
            continue;
        }

        if (preg_match('/^(?:wi-?fi|wireless|wlan)?\s*ssid\s*[\/&]\s*(?:password|passphrase|pass|pw|psk|key)\s*[:=\-]\s*(.+?)\s*[\/|]\s*(.+)$/i', $line, $m)) {
            $s = cleanWifiValue($m[1]);
            $p = cleanWifiValue($m[2]);
            $recordSsid($s);
            if ($p !== '') {
                $explicitPasswords[] = $p;
                $pairPassword($s, $p);
            }
            continue;
        }

        if (preg_match('/^(?:wi-?fi|wireless|wlan)\s*[:=\-]\s*([^\/|]+?)\s+\/\s+(.+)$/i', $line, $m)) {
            $s = cleanWifiValue($m[1]);
            $p = cleanWifiValue($m[2]);
            $lineSsid = null;
            if ($s !== '' && !preg_match($nonSsidHints, $s)) {
                $recordSsid($s);
                $lineSsid = $s;
            }
            if ($p !== '') {
                $explicitPasswords[] = $p;
                $pairPassword($lineSsid, $p);
            }
            continue;
        }

        if (preg_match('/^(?:(?:2\.4|5)\s*g(?:hz)?\s*)?(?:wi-?fi|wireless|wlan)?\s*(?:ssid|network\s*name|wifi\s*name|wireless\s*name)(?:\s*\((?:2\.4|5)\s*g(?:hz)?\))?\s*[:=\-]\s*(.+)$/i', $line, $m)) {
            $s = cleanWifiValue($m[1]);
            if ($s !== '' && !preg_match($nonSsidHints, $s)) {
                $split = $splitPrefixedValue($s);
                if ($split !== null) {
                    $recordSsid($split[0]);
                    $explicitPasswords[] = $split[1];
                    $pairPassword($split[0], $split[1]);
                } else {
                    $recordSsid($s);
                }
            }
            continue;
        }

        if (preg_match('/^(?:(?:2\.4|5)\s*g(?:hz)?\s*)?(?:wi-?fi|wireless|wlan|ssid)\s*(?:password|passphrase|pass|pw|psk|wpa2?(?:\s*key)?|key)\s*[:=\-]\s*(.+)$/i', $line, $m) ||
            preg_match('/^(?:psk|wpa2?\s*key|wpa2?\s*pass(?:word|phrase)?)\s*[:=\-]\s*(.+)$/i', $line, $m)) {
            $p = cleanWifiValue($m[1]);
            if ($p !== '') {
                $explicitPasswords[] = $p;
                $pairPassword($lastSsid, $p);
            }
            continue;
        }

        $isPassLabeledLine = (bool)preg_match('/^.{0,60}?\b(?:password|passphrase|pass|pw|psk|key)\b\s*[:=\-]/i', $line);
        if ($prefixAlt !== '' && !$isPassLabeledLine && preg_match_all('/(?:^|[\s(,;|+])((?:' . $prefixAlt . ')[^\s:=\/,;)+|(]*)(?:[\s:=\/,;+|\-()]+(?:(?:wi-?fi\s*)?(?:password|passphrase|pass|pw|psk|key)\s*[:=\-]\s*)?([^\s,;)]+))?/i', $line, $pms, PREG_SET_ORDER)) {
            $matchedAnyPrefix = false;
            foreach ($pms as $pm) {
                $s = rtrim(cleanWifiValue($pm[1]), ':,;/=+|');
                $restPw = '';
                if (isset($pm[2])) {
                    $restPw = preg_replace('/^[\s:=\-\/|+]+/', '', trim((string)$pm[2]));
                    $restPw = cleanWifiValue($restPw);
                }
                if ($s === '') continue;
                $matchedAnyPrefix = true;
                $recordSsid($s);
                if ($restPw !== '') {
                    $explicitPasswords[] = $restPw;
                    $pairPassword($s, $restPw);
                } elseif (count($pms) === 1 && isset($lines[$i + 1])) {
                    $nextLine = $lines[$i + 1];
                    $isAnotherPrefix = (bool)preg_match('/^(?:' . $prefixAlt . ')/i', $nextLine);
                    $isLabeledField  = (bool)preg_match($knownLabeledFieldRegex, $nextLine);
                    if (!$isAnotherPrefix && !$isLabeledField) {
                        $nextPw = cleanWifiValue($nextLine);
                        if ($nextPw !== '' && strlen($nextPw) <= 64) {
                            $explicitPasswords[] = $nextPw;
                            $pairPassword($s, $nextPw);
                            $i++;
                        }
                    }
                }
            }
            if ($matchedAnyPrefix) {
                continue;
            }
        }

        if (preg_match('/^(?:wi-?fi|wireless|wlan)\s*[:=\-]\s*(.+)$/i', $line, $m)) {
            $s = cleanWifiValue($m[1]);
            if ($s !== '' && !preg_match($nonSsidHints, $s)) {
                $split = $splitPrefixedValue($s);
                if ($split !== null) {
                    $recordSsid($split[0]);
                    $explicitPasswords[] = $split[1];
                    $pairPassword($split[0], $split[1]);
                } elseif ($prefixAlt !== '' && preg_match('/^(?:' . $prefixAlt . ')/i', $s)) {
                    $recordSsid($s);
                    if (isset($lines[$i + 1])) {
                        $nextLine = $lines[$i + 1];
                        $isAnotherPrefix = (bool)preg_match('/^(?:' . $prefixAlt . ')/i', $nextLine);
                        $isLabeledField  = (bool)preg_match($knownLabeledFieldRegex, $nextLine);
                        if (!$isAnotherPrefix && !$isLabeledField) {
                            $nextPw = cleanWifiValue($nextLine);
                            if ($nextPw !== '' && strlen($nextPw) <= 64) {
                                $explicitPasswords[] = $nextPw;
                                $pairPassword($s, $nextPw);
                                $i++;
                            }
                        }
                    }
                } elseif (strlen($s) <= 40 && substr($s, -1) !== '.') {
                    $wifiHints[] = $s;
                    $lastSsid = $s;
                }
            }
            continue;
        }

        if (preg_match('/^([^:=\-]{1,30})\s*[:=\-]\s*(.+)$/', $line, $m)) {
            $label = trim($m[1]);
            $val   = cleanWifiValue($m[2]);
            if ($val !== '' &&
                preg_match('/\b(?:password|passphrase|pass|pw|key)\b/i', $label) &&
                !preg_match($nonWifiPwPrefix, $label)) {
                $genericPasswords[] = $val;
                $pairPassword($lastSsid, $val);
            }
        }
    }

    if (empty($ssids) && !empty($wifiHints) && (!empty($explicitPasswords) || !empty($genericPasswords))) {
        $ssids = $wifiHints;
    }

    $passwords = !empty($explicitPasswords)
        ? $explicitPasswords
        : (!empty($ssids) ? $genericPasswords : []);

    $ssids     = uniqueKeepLast($ssids);
    $passwords = uniqueKeepLast($passwords);

    if (empty($ssids) && empty($passwords)) {
        return null;
    }

    $primarySsid = null;
    if (!empty($ssids)) {
        if ($prefixAlt !== '') {
            $prefixedMatches = array_values(array_filter(
                $ssids,
                fn($s) => (bool)preg_match('/^(?:' . $prefixAlt . ')/i', $s)
            ));
            if (count($prefixedMatches) === 1) {
                $primarySsid = $prefixedMatches[0];
            } else {
                $primarySsid = $ssids[count($ssids) - 1];
            }
        } else {
            $primarySsid = $ssids[count($ssids) - 1];
        }
    }

    $primaryPassword = null;
    if ($primarySsid !== null && isset($ssidPasswordPairs[strtolower($primarySsid)])) {
        $primaryPassword = $ssidPasswordPairs[strtolower($primarySsid)];
    } elseif (!empty($passwords)) {
        $primaryPassword = $passwords[count($passwords) - 1];
    }

    return [
        'ssid'          => $primarySsid,
        'primary_ssid'  => $primarySsid,
        'all_ssids'     => $ssids,
        'password'      => $primaryPassword,
        'all_passwords' => $passwords,
    ];
}

function formatConfiguredLabel(string $label): string
{
    $label = trim($label);
    if ($label === '') {
        return '';
    }
    if (preg_match('/[A-Z\s]/', $label)) {
        return $label;
    }
    return ucwords(str_replace('_', ' ', $label));
}

function getConfiguredDispatchFieldMap(): array
{
    if (defined('DISPATCH_EXTRA_FIELDS') && is_array(DISPATCH_EXTRA_FIELDS) && !empty(DISPATCH_EXTRA_FIELDS)) {
        return DISPATCH_EXTRA_FIELDS;
    }
    if (defined('UNIT_ATTRIBUTES') && is_array(UNIT_ATTRIBUTES) && !empty(UNIT_ATTRIBUTES)) {
        return UNIT_ATTRIBUTES;
    }
    $map = [];
    if (defined('CUSTOM_ATTRIBUTES') && is_array(CUSTOM_ATTRIBUTES)) {
        foreach (CUSTOM_ATTRIBUTES as $splynxKey => $outputKey) {
            if ($outputKey === 'contact_2_name' || $outputKey === 'contact_2_phone') {
                continue;
            }
            $map[(string)$splynxKey] = formatConfiguredLabel((string)$outputKey);
        }
    }
    return $map;
}

function extractConfiguredCustomFields(array $liveAttrs, ?array $storeFallback): array
{
    $fieldMap = getConfiguredDispatchFieldMap();
    if (empty($fieldMap)) {
        return [];
    }

    $fields = [];
    foreach ($fieldMap as $splynxKey => $displayLabel) {
        $val = '';
        if (isset($liveAttrs[$splynxKey]) && !is_array($liveAttrs[$splynxKey]) && !is_object($liveAttrs[$splynxKey])) {
            $val = trim((string)$liveAttrs[$splynxKey]);
        }
        if ($val === '' && defined('CUSTOM_ATTRIBUTES') && is_array(CUSTOM_ATTRIBUTES) && isset(CUSTOM_ATTRIBUTES[$splynxKey]) && is_array($storeFallback)) {
            $outKey = CUSTOM_ATTRIBUTES[$splynxKey];
            if (isset($storeFallback[$outKey]) && !is_array($storeFallback[$outKey])) {
                $val = trim((string)$storeFallback[$outKey]);
            }
        }
        if ($val === '' && is_array($storeFallback) && isset($storeFallback[$splynxKey]) && !is_array($storeFallback[$splynxKey])) {
            $val = trim((string)$storeFallback[$splynxKey]);
        }
        if ($val !== '') {
            $label = formatConfiguredLabel((string)$displayLabel);
            if ($label !== '') {
                $fields[$label] = $val;
            }
        }
    }

    return $fields;
}

function extractCustomerPhones(?array $cust, ?array $storeFallback): array
{
    $phones = [];
    $seen   = [];
    $addPhone = function (string $val, string $label = '') use (&$phones, &$seen) {
        $val = trim($val);
        if ($val === '' || strcasecmp($val, 'N/A') === 0) return;
        $norm = preg_replace('/\s+/', '', strtolower($val));
        if (isset($seen[$norm])) return;
        $seen[$norm] = true;
        $phones[] = $label !== '' ? "{$label}: {$val}" : $val;
    };

    $rawPhone = (string)($cust['phone'] ?? ($storeFallback['customer_phone'] ?? ''));
    foreach (preg_split('/[,;]+/', $rawPhone) as $part) {
        $addPhone($part);
    }

    $attrs = (isset($cust['additional_attributes']) && is_array($cust['additional_attributes']))
        ? $cust['additional_attributes']
        : [];

    $c2Name  = trim((string)($storeFallback['contact_2_name'] ?? ''));
    $c2Phone = trim((string)($storeFallback['contact_2_phone'] ?? ''));

    if (defined('CUSTOM_ATTRIBUTES') && is_array(CUSTOM_ATTRIBUTES)) {
        foreach (CUSTOM_ATTRIBUTES as $splynxKey => $outputKey) {
            if ($outputKey === 'contact_2_name' && !empty($attrs[$splynxKey])) {
                $c2Name = trim((string)$attrs[$splynxKey]);
            }
            if ($outputKey === 'contact_2_phone' && !empty($attrs[$splynxKey])) {
                $c2Phone = trim((string)$attrs[$splynxKey]);
            }
        }
    }

    if ($c2Phone !== '') {
        $label = $c2Name !== '' ? "Contact 2 ({$c2Name})" : 'Contact 2';
        $addPhone($c2Phone, $label);
    }

    return $phones;
}

function normalizeMatchText(string $str): string
{
    $str = strtr($str, [
        "\xC4\x81" => 'a', "\xC4\x80" => 'a',
        "\xC4\x93" => 'e', "\xC4\x92" => 'e',
        "\xC4\xAB" => 'i', "\xC4\xAA" => 'i',
        "\xC5\x8D" => 'o', "\xC5\x8C" => 'o',
        "\xC5\xAB" => 'u', "\xC5\xAA" => 'u',
    ]);
    if (function_exists('iconv')) {
        $translit = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $str);
        if ($translit !== false && $translit !== '') {
            $str = $translit;
        }
    }
    $str = strtolower(trim($str));
    $str = preg_replace('/[^a-z0-9]+/', ' ', $str);
    return trim($str);
}

function extractIpv4List(string $text): array
{
    $ips = [];
    if (preg_match_all('/(?<![\w.])(?:\d{1,3}\.){3}\d{1,3}(?!\.?\d)(?!\w)/', $text, $matches)) {
        foreach ($matches[0] as $ip) {
            if ($ip !== '0.0.0.0' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $ips[$ip] = true;
            }
        }
    }
    return array_keys($ips);
}

function scoreDescriptionFingerprints(array $services, string $normSearch): array
{
    $stopWords = array_flip([
        'fast', 'slow', 'unlimited', 'plan', 'data', 'internet', 'broadband',
        'wireless', 'fibre', 'fiber', 'rural', 'urban', 'upload', 'download',
        'mbps', 'gbps', 'kbps', 'tb', 'gb', 'mb', 'payment', 'payments', 'dd',
        'direct', 'debit', 'monthly', 'annual', 'second', 'secondary', 'conn',
        'connection', 'service', 'account', 'install', 'installation', 'fault',
        'signal', 'dbm', 'check', 'ticket', 'customer', 'only', 'with', 'from',
        'that', 'this', 'have', 'been', 'will', 'your', 'our', 'the', 'and',
        'for', 'not', 'are', 'but', 'at', 'in', 'on', 'to', 'of', 'by', 'or',
        'rd', 'road', 'st', 'street', 'ave', 'avenue', 'dr', 'drive',
        'ln', 'lane', 'cl', 'close', 'ct', 'court', 'pl', 'place',
        'tce', 'terrace', 'hwy', 'highway', 'way', 'cres', 'crescent', 'blvd',
    ]);

    $svcTokens = [];
    $tokenDocFreq = [];
    $svcCount = count($services);

    foreach ($services as $idx => $svc) {
        $desc = trim((string)($svc['description'] ?? ''));
        $normDesc = normalizeMatchText($desc);
        $unique = [];
        if ($normDesc !== '') {
            foreach (explode(' ', $normDesc) as $tok) {
                if ($tok === '' || strlen($tok) < 3) continue;
                if (isset($stopWords[$tok])) continue;
                if (preg_match('/^\d+(?:tb|gb|mb|kbps|mbps|gbps|dbm)?$/i', $tok)) continue;
                $unique[$tok] = true;
            }
        }
        $svcTokens[$idx] = array_keys($unique);
        foreach ($svcTokens[$idx] as $tok) {
            $tokenDocFreq[$tok] = ($tokenDocFreq[$tok] ?? 0) + 1;
        }
    }

    $results = [];
    foreach ($services as $idx => $svc) {
        $score = 0;
        $uniqueHits = 0;
        foreach ($svcTokens[$idx] as $tok) {
            $df = $tokenDocFreq[$tok] ?? $svcCount;
            if ($svcCount > 1 && $df >= $svcCount) continue;
            if (preg_match('/\b' . preg_quote($tok, '/') . '\b/i', $normSearch)) {
                if ($df === 1) {
                    $score += 3;
                    $uniqueHits++;
                } else {
                    $score += 1;
                }
            }
        }
        $results[$idx] = ['score' => $score, 'uniqueHits' => $uniqueHits];
    }

    return $results;
}

function extractServiceStreet(array $svc): string
{
    $geoStreet = '';
    $svcAddrRaw = trim((string)($svc['geo']['address'] ?? ''));
    if ($svcAddrRaw !== '') {
        $addrParts = array_map('trim', explode(',', $svcAddrRaw));
        $streetPart = $addrParts[0];
        foreach ($addrParts as $part) {
            if (preg_match('/^\d+[a-z]?\s+\S+/i', $part)) {
                $streetPart = $part;
                break;
            }
        }
        $geoStreet = normalizeMatchText($streetPart);
    }

    $descStreet = '';
    $descRaw = trim((string)($svc['description'] ?? ''));
    if ($descRaw !== '') {
        $normDesc = normalizeMatchText($descRaw);
        if (preg_match('/\b(\d+[a-z]?\s+[a-z][a-z0-9\s]{3,})$/i', $normDesc, $dm)) {
            $descStreet = trim($dm[1]);
        }
    }

    if ($descStreet !== '') {
        if ($geoStreet === '') {
            return $descStreet;
        }
        $geoNum  = preg_match('/^(\d+[a-z]?)\b/i', $geoStreet, $gm) ? strtolower($gm[1]) : '';
        $descNum = preg_match('/^(\d+[a-z]?)\b/i', $descStreet, $dm2) ? strtolower($dm2[1]) : '';
        if ($descNum !== '' && $geoNum !== '' && $descNum !== $geoNum) {
            return $descStreet;
        }
    }

    return $geoStreet;
}

function findServicesByAddress(array $services, string $searchText, array $descScores): array
{
    $normSearch = normalizeMatchText($searchText);
    if ($normSearch === '') {
        return [];
    }
    $paddedSearch = ' ' . $normSearch . ' ';
    $streetSuffixes = array_flip([
        'rd', 'road', 'st', 'street', 'ave', 'avenue', 'dr', 'drive',
        'ln', 'lane', 'cl', 'close', 'ct', 'court', 'pl', 'place',
        'tce', 'terrace', 'hwy', 'highway', 'way', 'cres', 'crescent', 'blvd',
    ]);

    $addrScored = [];
    foreach ($services as $idx => $svc) {
        $normStreet = extractServiceStreet($svc);
        if (strlen($normStreet) < 5) {
            continue;
        }

        $dScore  = $descScores[$idx]['score'] ?? 0;
        $dUnique = $descScores[$idx]['uniqueHits'] ?? 0;

        if (strpos($paddedSearch, ' ' . $normStreet . ' ') !== false) {
            $addrScored[] = [
                'score'      => 100 + strlen($normStreet),
                'descScore'  => $dScore,
                'descUnique' => $dUnique,
                'svc'        => $svc,
            ];
            continue;
        }

        $rawTokens = array_values(array_filter(explode(' ', $normStreet), fn($tok) => strlen($tok) >= 2 || ctype_digit($tok)));
        if (empty($rawTokens)) {
            continue;
        }
        $hasStreetNum = (bool)preg_match('/^\d+[a-z]?$/i', $rawTokens[0]);
        if ($hasStreetNum && !preg_match('/\b' . preg_quote($rawTokens[0], '/') . '\b/i', $normSearch)) {
            continue;
        }
        $meaningful = array_values(array_filter($rawTokens, fn($tok) => !isset($streetSuffixes[$tok])));
        if (count($meaningful) < 2) {
            continue;
        }
        $matched = 0;
        foreach ($meaningful as $tok) {
            if (preg_match('/\b' . preg_quote($tok, '/') . '\b/i', $normSearch)) {
                $matched++;
            }
        }
        if ($matched >= 2) {
            $addrScored[] = [
                'score'      => $matched,
                'descScore'  => $dScore,
                'descUnique' => $dUnique,
                'svc'        => $svc,
            ];
        }
    }

    if (empty($addrScored)) {
        return [];
    }

    usort($addrScored, fn($a, $b) => ($b['descUnique'] <=> $a['descUnique']) ?: ($b['descScore'] <=> $a['descScore']) ?: ($b['score'] <=> $a['score']));
    return $addrScored;
}

function matchAllServicesFromText(array $services, string $searchText): ?array
{
    if (empty($services) || trim($searchText) === '') {
        return null;
    }

    $normSearch = normalizeMatchText($searchText);
    $descScores = $normSearch !== '' ? scoreDescriptionFingerprints($services, $normSearch) : [];
    $addrScored = $normSearch !== '' ? findServicesByAddress($services, $searchText, $descScores) : [];
    $addrCandidates = array_map(fn($entry) => $entry['svc'], $addrScored);

    $foundIps = extractIpv4List($searchText);
    if (!empty($foundIps)) {
        $ipSet = array_flip($foundIps);
        $ipMatches = [];
        foreach ($services as $svc) {
            $svcIp = trim(preg_replace('#/32$#', '', (string)($svc['ipv4'] ?? '')));
            if ($svcIp !== '' && isset($ipSet[$svcIp])) {
                $ipMatches[] = $svc;
            }
        }
        if (!empty($ipMatches)) {
            $candidates = !empty($addrCandidates) ? $addrCandidates : $ipMatches;
            return ['services' => $ipMatches, 'candidates' => $candidates, 'reason' => 'ip'];
        }
    }

    if (!empty($addrScored)) {
        if (count($addrScored) > 1) {
            $maxUnique = max(array_column($addrScored, 'descUnique'));
            if ($maxUnique > 0) {
                $winners = array_values(array_filter($addrScored, fn($e) => $e['descUnique'] === $maxUnique));
                return [
                    'services'   => array_map(fn($entry) => $entry['svc'], $winners),
                    'candidates' => $addrCandidates,
                    'reason'     => 'description',
                ];
            }
        }
        return [
            'services'   => $addrCandidates,
            'candidates' => $addrCandidates,
            'reason'     => 'address',
        ];
    }

    $descMatches = [];
    $maxDescScore = 0;
    foreach ($services as $idx => $svc) {
        $dScore = $descScores[$idx]['score'] ?? 0;
        if ($dScore >= 3) {
            $descMatches[] = ['score' => $dScore, 'svc' => $svc];
            if ($dScore > $maxDescScore) $maxDescScore = $dScore;
        }
    }
    if (!empty($descMatches)) {
        $best = array_values(array_filter($descMatches, fn($e) => $e['score'] === $maxDescScore));
        $bestSvcs = array_map(fn($entry) => $entry['svc'], $best);
        return [
            'services'   => $bestSvcs,
            'candidates' => $bestSvcs,
            'reason'     => 'description',
        ];
    }

    return null;
}

function extractServiceGeo(array $svc): array
{
    $addr = trim((string)($svc['geo']['address'] ?? ''));
    $marker = trim((string)($svc['geo']['marker'] ?? ''));
    $lat = null;
    $lng = null;
    if ($marker !== '') {
        $parts = array_map('trim', explode(',', $marker));
        if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
            $la = (float)$parts[0];
            $lo = (float)$parts[1];
            if (!($la == 0.0 && $lo == 0.0)) {
                $lat = $la;
                $lng = $lo;
            }
        }
    }
    return [
        'address' => $addr !== '' ? $addr : null,
        'lat'     => $lat,
        'lng'     => $lng,
    ];
}

function fetchCustomerLive(?SplynxApiClient $apiClient, string $customerId, array &$customerCache, bool $withAdditionalAttrs, bool &$hadApiError): ?array
{
    if (array_key_exists($customerId, $customerCache)) {
        if ($customerCache[$customerId] === null) $hadApiError = true;
        return $customerCache[$customerId];
    }
    if (!$apiClient) {
        $hadApiError = true;
        $customerCache[$customerId] = null;
        return null;
    }
    try {
        $params = $withAdditionalAttrs ? ['with_additional_attributes' => 1] : [];
        $res = $apiClient->get("admin/customers/customer/{$customerId}", $params);
        $code = $apiClient->getLastHttpCode();
        if ($code >= 200 && $code < 300 && is_array($res) && !empty($res) && !isset($res['error'])) {
            $customerCache[$customerId] = $res;
        } else {
            $hadApiError = true;
            $customerCache[$customerId] = null;
        }
    } catch (Throwable $e) {
        error_log("dispatch_info_api: failed to fetch customer {$customerId}: " . $e->getMessage());
        $hadApiError = true;
        $customerCache[$customerId] = null;
    }
    return $customerCache[$customerId];
}

function fetchCustomerServicesLive(?SplynxApiClient $apiClient, string $customerId, array &$servicesCache, array &$servicesErrorCache, bool &$hadApiError): array
{
    if (array_key_exists($customerId, $servicesCache)) {
        if (!empty($servicesErrorCache[$customerId])) $hadApiError = true;
        return $servicesCache[$customerId];
    }
    if (!$apiClient) {
        $hadApiError = true;
        $servicesErrorCache[$customerId] = true;
        $servicesCache[$customerId] = [];
        return [];
    }
    try {
        $res = $apiClient->get("admin/customers/customer/{$customerId}/internet-services", []);
        $code = $apiClient->getLastHttpCode();
        if ($code >= 200 && $code < 300 && is_array($res) && !isset($res['error'])) {
            $servicesErrorCache[$customerId] = false;
            $servicesCache[$customerId] = $res;
        } else {
            $hadApiError = true;
            $servicesErrorCache[$customerId] = true;
            $servicesCache[$customerId] = [];
        }
    } catch (Throwable $e) {
        error_log("dispatch_info_api: failed to fetch services for customer {$customerId}: " . $e->getMessage());
        $hadApiError = true;
        $servicesErrorCache[$customerId] = true;
        $servicesCache[$customerId] = [];
    }
    return $servicesCache[$customerId];
}

function fetchServiceDetailLive(?SplynxApiClient $apiClient, string $customerId, string $serviceId, bool &$hadApiError): ?array
{
    if (!$apiClient || $customerId === '' || $serviceId === '') {
        return null;
    }
    try {
        $res = $apiClient->get("admin/customers/customer/{$customerId}/internet-services--{$serviceId}", []);
        $code = $apiClient->getLastHttpCode();
        if ($code >= 200 && $code < 300 && is_array($res) && !empty($res) && !isset($res['error'])) {
            return $res;
        }
        $hadApiError = true;
        return null;
    } catch (Throwable $e) {
        error_log("dispatch_info_api: failed to fetch service detail {$customerId}/{$serviceId}: " . $e->getMessage());
        $hadApiError = true;
        return null;
    }
}

/**
 * Resolve dispatch info items for a list of "ticket:<id>" / "task:<id>" keys.
 * Optionally populates $liveMetaOut with ticket/task/customer metadata for callers
 * (such as gcal_ticket.php) when the item is not yet in TICKET_STORE_PATH / TASK_STORE_PATH.
 */
function resolveDispatchInfoItems(array $rawKeys, bool $forceRefresh = false, string $overrideSvcId = '', array &$liveMetaOut = []): array
{
    global $isSilent, $splynxBaseUrl, $apiKey, $apiSecret, $splynxCustomerURL;
    $isSilent = true;

    $validKeys = array_values(array_filter(
        array_unique(array_map('trim', $rawKeys)),
        fn($k) => (bool)preg_match('/^(ticket|task):(\d+)$/', $k)
    ));
    $validKeys = array_slice($validKeys, 0, 50);
    $now = time();
    $useSvcOverride = ($overrideSvcId !== '' && count($validKeys) === 1);

    $cacheStore = readJsonStore(DISPATCH_INFO_CACHE_PATH, []);
    if (!is_array($cacheStore)) {
        $cacheStore = [];
    }
    $cacheDirty = false;

    $itemsOut    = [];
    $keysToFetch = [];

    foreach ($validKeys as $key) {
        $cacheKey = $useSvcOverride ? "{$key}|svc:{$overrideSvcId}" : $key;
        if (!$forceRefresh && isset($cacheStore[$cacheKey]) && is_array($cacheStore[$cacheKey])) {
            $entry    = $cacheStore[$cacheKey];
            $cachedAt = (int)($entry['cached_at'] ?? 0);
            $entryVer = (int)($entry['v'] ?? 0);
            if ($entryVer === DISPATCH_INFO_CACHE_VERSION && isset($entry['data']) && is_array($entry['data']) && ($now - $cachedAt) < DISPATCH_INFO_CACHE_TTL) {
                $item = $entry['data'];
                $item['cached']    = true;
                $item['cached_at'] = $cachedAt;
                $itemsOut[$key]    = $item;
                if (isset($entry['meta']) && is_array($entry['meta'])) {
                    $liveMetaOut[$key] = $entry['meta'];
                }
                continue;
            }
        }
        $keysToFetch[] = $key;
    }

    if (empty($keysToFetch)) {
        return $itemsOut;
    }

    $ticketsRaw    = readJsonStore(TICKET_STORE_PATH, []);
    $tasksRaw      = readJsonStore(TASK_STORE_PATH, []);
    $servicesStore = readJsonStore(DATA_STORE_PATH, []);

    $ticketsById = [];
    foreach ($ticketsRaw as $t) {
        if (isset($t['ticket_id'])) {
            $ticketsById[(string)$t['ticket_id']] = $t;
        }
    }

    $tasksById = [];
    foreach ($tasksRaw as $tk) {
        if (isset($tk['task_id'])) {
            $tasksById[(string)$tk['task_id']] = $tk;
        }
    }

    $storeByCustomer = [];
    foreach ($servicesStore as $svc) {
        $cid = (string)($svc['customer_id'] ?? '');
        if ($cid !== '' && !isset($storeByCustomer[$cid])) {
            $storeByCustomer[$cid] = $svc;
        }
    }

    $apiClient = null;
    if (!empty($splynxBaseUrl) && !empty($apiKey) && !empty($apiSecret)) {
        $apiClient = new SplynxApiClient($splynxBaseUrl, $apiKey, $apiSecret);
        $apiClient->setConnectTimeout(4);
        $apiClient->setRequestTimeout(8);
    }

    $customerCache = [];
    $servicesCache = [];
    $servicesErrorCache = [];
    $needAdditionalAttrs = defined('CUSTOM_ATTRIBUTES') || !empty(getConfiguredDispatchFieldMap());

    foreach ($keysToFetch as $key) {
        if (!preg_match('/^(ticket|task):(\d+)$/', $key, $km)) {
            continue;
        }
        $kind = $km[1];
        $id   = $km[2];

        $customerId  = null;
        $serviceId   = null;
        $hadApiError = false;
        $subjectParts    = [];
        $searchTextParts = [];
        $meta = [
            'kind'          => $kind,
            'id'            => $id,
            'customer_id'   => null,
            'customer_name' => '',
            'phone'         => '',
            'subject'       => '',
            'address'       => '',
            'created_at'    => '',
            'lat'           => null,
            'lng'           => null,
            'ui_url'        => rtrim((string)($splynxCustomerURL ?? ''), '/'),
        ];

        if ($kind === 'ticket') {
            $t = $ticketsById[$id] ?? null;
            if ($t) {
                $customerId = !empty($t['customer_id']) ? (string)$t['customer_id'] : null;
                $serviceId  = !empty($t['service_id']) ? (string)$t['service_id'] : null;
                if (!empty($t['subject'])) {
                    $subjectParts[]    = (string)$t['subject'];
                    $searchTextParts[] = (string)$t['subject'];
                }
                $meta['customer_id']   = $customerId;
                $meta['customer_name'] = (string)($t['customer_name'] ?? '');
                $meta['phone']         = (string)($t['customer_phone'] ?? '');
                $meta['subject']       = (string)($t['subject'] ?? '');
                $meta['address']       = (string)($t['service_address'] ?? '');
                $meta['created_at']    = (string)($t['created_at'] ?? '');
                $meta['lat']           = empty($t['no_address']) && empty($t['_clamped']) && is_numeric($t['lat'] ?? null) ? (float)$t['lat'] : null;
                $meta['lng']           = empty($t['no_address']) && empty($t['_clamped']) && is_numeric($t['lng'] ?? null) ? (float)$t['lng'] : null;
                if (!empty($t['ui_url'])) {
                    $meta['ui_url'] = rtrim((string)$t['ui_url'], '/');
                }
            }
            if ((!$customerId || !$serviceId) && $apiClient) {
                try {
                    $liveTicket = $apiClient->get("admin/support/tickets/{$id}", []);
                    $tCode = $apiClient->getLastHttpCode();
                    if ($tCode >= 200 && $tCode < 300 && is_array($liveTicket) && !empty($liveTicket) && !isset($liveTicket['error'])) {
                        if (!$customerId && !empty($liveTicket['customer_id'])) {
                            $customerId = (string)$liveTicket['customer_id'];
                            $meta['customer_id'] = $customerId;
                        }
                        $liveSid = $liveTicket['additional_attributes']['service_id'] ?? null;
                        if (!$serviceId && !empty($liveSid)) {
                            $serviceId = (string)$liveSid;
                        }
                        if (!empty($liveTicket['subject'])) {
                            if ($meta['subject'] === '') $meta['subject'] = (string)$liveTicket['subject'];
                            $subjectParts[]    = (string)$liveTicket['subject'];
                            $searchTextParts[] = (string)$liveTicket['subject'];
                        }
                        if ($meta['created_at'] === '' && !empty($liveTicket['created_at'])) {
                            $meta['created_at'] = (string)$liveTicket['created_at'];
                        }
                    } else {
                        $hadApiError = true;
                    }
                } catch (Throwable $e) {
                    error_log("dispatch_info_api: failed to fetch ticket {$id}: " . $e->getMessage());
                    $hadApiError = true;
                }
            }
        } else {
            $tk = $tasksById[$id] ?? null;
            if ($tk) {
                $customerId = !empty($tk['related_customer_id']) ? (string)$tk['related_customer_id'] : null;
                $serviceId  = !empty($tk['service_id']) ? (string)$tk['service_id'] : null;
                if (!empty($tk['title']))   { $subjectParts[] = (string)$tk['title']; $searchTextParts[] = (string)$tk['title']; }
                if (!empty($tk['address'])) { $subjectParts[] = (string)$tk['address']; $searchTextParts[] = (string)$tk['address']; }
                $meta['customer_id']   = $customerId;
                $meta['customer_name'] = (string)($tk['customer_name'] ?? '');
                $meta['phone']         = (string)($tk['customer_phone'] ?? '');
                $meta['subject']       = (string)($tk['title'] ?? '');
                $meta['address']       = (string)($tk['address'] ?? '');
                $meta['created_at']    = (string)($tk['created_at'] ?? ($tk['last_status_changed'] ?? ($tk['scheduled_from'] ?? '')));
                $meta['lat']           = empty($tk['no_address']) && empty($tk['_clamped']) && is_numeric($tk['lat'] ?? null) ? (float)$tk['lat'] : null;
                $meta['lng']           = empty($tk['no_address']) && empty($tk['_clamped']) && is_numeric($tk['lng'] ?? null) ? (float)$tk['lng'] : null;
                if (!empty($tk['ui_url'])) {
                    $meta['ui_url'] = rtrim((string)$tk['ui_url'], '/');
                }
            }
            if ((!$customerId || !$serviceId) && $apiClient) {
                try {
                    $liveTask = $apiClient->get("admin/scheduling/tasks/{$id}", []);
                    $kCode = $apiClient->getLastHttpCode();
                    if ($kCode >= 200 && $kCode < 300 && is_array($liveTask) && !empty($liveTask) && !isset($liveTask['error'])) {
                        if (!$customerId && !empty($liveTask['related_customer_id'])) {
                            $customerId = (string)$liveTask['related_customer_id'];
                            $meta['customer_id'] = $customerId;
                        }
                        if (!$serviceId && !empty($liveTask['related_service_id'])) {
                            $serviceId = (string)$liveTask['related_service_id'];
                        }
                        if (!empty($liveTask['title']))       { if ($meta['subject'] === '') $meta['subject'] = (string)$liveTask['title']; $subjectParts[] = (string)$liveTask['title']; $searchTextParts[] = (string)$liveTask['title']; }
                        if (!empty($liveTask['description'])) $searchTextParts[] = implode("\n", normalizeNoteLines((string)$liveTask['description']));
                        if (!empty($liveTask['address']))     { if ($meta['address'] === '') $meta['address'] = (string)$liveTask['address']; $subjectParts[] = (string)$liveTask['address']; $searchTextParts[] = (string)$liveTask['address']; }
                        if ($meta['created_at'] === '') {
                            $meta['created_at'] = (string)($liveTask['created_at'] ?? ($liveTask['last_status_changed'] ?? ($liveTask['scheduled_from'] ?? '')));
                        }
                    } else {
                        $hadApiError = true;
                    }
                } catch (Throwable $e) {
                    error_log("dispatch_info_api: failed to fetch task {$id}: " . $e->getMessage());
                    $hadApiError = true;
                }
            }
        }

        if (!$apiClient) {
            $hadApiError = true;
        }

        $cacheKey = $useSvcOverride ? "{$key}|svc:{$overrideSvcId}" : $key;
        if (!$customerId) {
            $liveMetaOut[$key] = $meta;
            if ($forceRefresh && $hadApiError && isset($cacheStore[$cacheKey]['data']) && is_array($cacheStore[$cacheKey]['data']) && (int)($cacheStore[$cacheKey]['v'] ?? 0) === DISPATCH_INFO_CACHE_VERSION) {
                $fallback = $cacheStore[$cacheKey]['data'];
                $fallback['cached']         = true;
                $fallback['cached_at']      = (int)($cacheStore[$cacheKey]['cached_at'] ?? 0);
                $fallback['refresh_failed'] = true;
                $itemsOut[$key]             = $fallback;
                continue;
            }
            $itemData = [
                'type'                    => 'none',
                'ssid'                    => null,
                'primary_ssid'            => null,
                'all_ssids'               => [],
                'password'                => null,
                'all_passwords'           => [],
                'service_note'            => '',
                'note_source'             => 'none',
                'wifi_conflict'           => false,
                'units_wifi'              => null,
                'units'                   => [],
                'phones'                  => [],
                'service_id'              => null,
                'ipv4'                    => null,
                'services'                => [],
                'match_reason'            => null,
                'match_unique'            => true,
                'matched_address'         => null,
                'matched_lat'             => null,
                'matched_lng'             => null,
                'detail_fetched'          => false,
                'debug_service_keys'      => [],
                'debug_service_attr_keys' => [],
            ];
            if (!$hadApiError) {
                $cacheStore[$cacheKey] = ['v' => DISPATCH_INFO_CACHE_VERSION, 'cached_at' => $now, 'data' => $itemData, 'meta' => $meta];
                $cacheDirty = true;
            }
            $itemData['cached']    = false;
            $itemData['cached_at'] = $hadApiError ? null : $now;
            $itemsOut[$key]        = $itemData;
            continue;
        }

        $services = fetchCustomerServicesLive($apiClient, $customerId, $servicesCache, $servicesErrorCache, $hadApiError);
        $nonDeleted = array_values(array_filter($services, function ($s) {
            return is_array($s)
                && (string)($s['deleted'] ?? '0') !== '1'
                && strtolower((string)($s['status'] ?? '')) === 'active';
        }));

        $matchedService   = null;
        $matchedServiceId = $serviceId;
        $matchReason      = null;
        $matchUnique      = false;

        if ($useSvcOverride) {
            foreach ($nonDeleted as $svc) {
                if ((string)($svc['id'] ?? '') === $overrideSvcId) {
                    $matchedService   = $svc;
                    $matchedServiceId = $overrideSvcId;
                    $matchReason      = 'manual';
                    $matchUnique      = true;
                    break;
                }
            }
        }

        if (!$matchedService && $serviceId) {
            foreach ($nonDeleted as $svc) {
                if ((string)($svc['id'] ?? '') === $serviceId) {
                    $matchedService = $svc;
                    $matchReason = 'service_id';
                    $matchUnique = true;
                    break;
                }
            }
        }

        $candidateServices = $nonDeleted;
        if (count($nonDeleted) > 1) {
            if ($kind === 'ticket' && $apiClient) {
                try {
                    $msgs = $apiClient->get('admin/support/ticket-messages', [
                        'main_attributes' => ['ticket_id' => $id],
                        'limit'           => 50,
                    ]);
                    $mCode = $apiClient->getLastHttpCode();
                    if ($mCode >= 200 && $mCode < 300 && is_array($msgs) && !isset($msgs['error'])) {
                        foreach ($msgs as $msg) {
                            if (!is_array($msg)) continue;
                            $mText = implode("\n", normalizeNoteLines((string)($msg['message'] ?? '')));
                            if ($mText !== '') {
                                $searchTextParts[] = $mText;
                            }
                        }
                    } else {
                        $hadApiError = true;
                    }
                } catch (Throwable $e) {
                    error_log("dispatch_info_api: failed to fetch messages for ticket {$id}: " . $e->getMessage());
                    $hadApiError = true;
                }
            }

            $subjectText  = implode("\n", $subjectParts);
            $combinedText = implode("\n", $searchTextParts);
            $textMatch = ($subjectText !== '') ? matchAllServicesFromText($nonDeleted, $subjectText) : null;
            if (!$textMatch) {
                $textMatch = matchAllServicesFromText($nonDeleted, $combinedText);
            }
            if ($textMatch && !empty($textMatch['services'])) {
                $candidateServices = !empty($textMatch['candidates']) ? $textMatch['candidates'] : $textMatch['services'];
                if (!$matchedService) {
                    $matchedService   = $textMatch['services'][0];
                    $matchedServiceId = isset($matchedService['id']) ? (string)$matchedService['id'] : null;
                    $matchReason      = $textMatch['reason'];
                    $matchUnique      = (count($textMatch['services']) === 1);
                }
                // Ensure all tied winning services (and any explicit/manual selection) stay in the dropdown
                $seenCandIds = [];
                foreach ($candidateServices as $cs) {
                    $seenCandIds[(string)($cs['id'] ?? '')] = true;
                }
                foreach ($textMatch['services'] as $ws) {
                    $wid = (string)($ws['id'] ?? '');
                    if ($wid !== '' && !isset($seenCandIds[$wid])) {
                        $candidateServices[] = $ws;
                        $seenCandIds[$wid] = true;
                    }
                }
                if ($matchedService && $matchedServiceId !== null && !isset($seenCandIds[$matchedServiceId])) {
                    array_unshift($candidateServices, $matchedService);
                }
            }
        }

        if (!$matchedService && !empty($nonDeleted)) {
            foreach ($nonDeleted as $svc) {
                $rawNotes = buildRawServiceNoteText($svc);
                if ($rawNotes !== '' && parseWifiFromNotes($rawNotes) !== null) {
                    $matchedService   = $svc;
                    $matchedServiceId = isset($svc['id']) ? (string)$svc['id'] : null;
                    $matchReason      = 'wifi_note';
                    break;
                }
            }
            if (!$matchedService) {
                foreach ($nonDeleted as $svc) {
                    if (buildRawServiceNoteText($svc) !== '') {
                        $matchedService   = $svc;
                        $matchedServiceId = isset($svc['id']) ? (string)$svc['id'] : null;
                        $matchReason      = 'default';
                        break;
                    }
                }
            }
            if (!$matchedService) {
                $matchedService   = $nonDeleted[0];
                $matchedServiceId = isset($matchedService['id']) ? (string)$matchedService['id'] : null;
                $matchReason      = 'default';
            }
        }

        $detailFetched = false;
        $rawNotes = $matchedService ? buildRawServiceNoteText($matchedService) : '';
        if ($rawNotes === '' && $matchedServiceId) {
            $detail = fetchServiceDetailLive($apiClient, $customerId, $matchedServiceId, $hadApiError);
            $detailFetched = true;
            if (is_array($detail)) {
                $matchedService = array_merge($matchedService ?? [], $detail);
                $rawNotes = buildRawServiceNoteText($matchedService);
            }
        }

        $serviceWifi = $rawNotes !== '' ? parseWifiFromNotes($rawNotes) : null;
        $noteInfo = $matchedService ? buildServiceNoteText($matchedService) : ['text' => '', 'source' => 'none'];

        $matchedGeo = $matchedService ? extractServiceGeo($matchedService) : ['address' => null, 'lat' => null, 'lng' => null];
        $exposeMatchedGeo = ($matchReason === 'manual' || $matchReason === 'ip' || $matchReason === 'address' || $matchReason === 'description' || $matchReason === 'service_id' || count($nonDeleted) === 1);

        $serviceIpv4 = null;
        if ($matchedService && !empty($matchedService['ipv4'])) {
            $cleanIp = trim(preg_replace('#/32$#', '', (string)$matchedService['ipv4']));
            if ($cleanIp !== '' && $cleanIp !== '0.0.0.0' && filter_var($cleanIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $serviceIpv4 = $cleanIp;
            }
        }

        $cust = fetchCustomerLive($apiClient, $customerId, $customerCache, $needAdditionalAttrs, $hadApiError);
        $storeFallback = $storeByCustomer[$customerId] ?? null;

        if ($meta['customer_name'] === '') {
            $meta['customer_name'] = (string)($cust['name'] ?? ($storeFallback['customer_name'] ?? ''));
        }
        if ($meta['phone'] === '') {
            $meta['phone'] = (string)($cust['phone'] ?? ($storeFallback['customer_phone'] ?? ''));
        }
        if ($meta['address'] === '') {
            $cStreet = trim((string)($cust['street_1'] ?? ''));
            $cCity   = trim((string)($cust['city'] ?? ''));
            $cAddr   = trim($cStreet . ($cCity !== '' ? ', ' . $cCity : ''));
            $meta['address'] = $cAddr !== '' ? $cAddr : (string)($storeFallback['service_address'] ?? '');
        }
        if ($meta['lat'] === null && $meta['lng'] === null && !empty($cust['gps'])) {
            $gpsParts = array_map('trim', explode(',', (string)$cust['gps']));
            if (count($gpsParts) === 2 && is_numeric($gpsParts[0]) && is_numeric($gpsParts[1])) {
                $la = (float)$gpsParts[0];
                $lo = (float)$gpsParts[1];
                if (!($la == 0.0 && $lo == 0.0)) {
                    $meta['lat'] = $la;
                    $meta['lng'] = $lo;
                }
            }
        }
        $liveMetaOut[$key] = $meta;

        $liveAttrs = (isset($cust['additional_attributes']) && is_array($cust['additional_attributes']))
            ? $cust['additional_attributes']
            : [];
        $units  = extractConfiguredCustomFields($liveAttrs, $storeFallback);
        $phones = extractCustomerPhones($cust, $storeFallback);

        $unitsWifi = !empty($units) ? parseWifiFromNotes(implode("\n", array_values($units))) : null;
        $wifi = $serviceWifi ?: $unitsWifi;

        $wifiConflict = false;
        if ($serviceWifi && $unitsWifi) {
            $sSsid = strtolower(trim((string)($serviceWifi['primary_ssid'] ?? '')));
            $uSsid = strtolower(trim((string)($unitsWifi['primary_ssid'] ?? '')));
            $sPass = strtolower(trim((string)($serviceWifi['password'] ?? '')));
            $uPass = strtolower(trim((string)($unitsWifi['password'] ?? '')));
            if (($sSsid !== '' && $uSsid !== '' && $sSsid !== $uSsid) ||
                ($sPass !== '' && $uPass !== '' && $sPass !== $uPass)) {
                $wifiConflict = true;
            }
        }

        $serviceChoices = [];
        foreach ($candidateServices as $svc) {
            $sid = isset($svc['id']) ? (string)$svc['id'] : '';
            if ($matchedService && (string)($matchedService['id'] ?? '') === $sid) {
                $svc = $matchedService;
            }
            $sGeo = extractServiceGeo($svc);
            $sIp = null;
            if (!empty($svc['ipv4'])) {
                $candIp = trim(preg_replace('#/32$#', '', (string)$svc['ipv4']));
                if ($candIp !== '' && $candIp !== '0.0.0.0' && filter_var($candIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                    $sIp = $candIp;
                }
            }
            $sRaw = buildRawServiceNoteText($svc);
            $sWifi = $sRaw !== '' ? parseWifiFromNotes($sRaw) : null;
            $sNoteInfo = buildServiceNoteText($svc);
            $serviceChoices[] = [
                'id'            => $sid,
                'status'        => (string)($svc['status'] ?? ''),
                'description'   => trim((string)($svc['description'] ?? '')),
                'ipv4'          => $sIp,
                'address'       => $sGeo['address'],
                'lat'           => $sGeo['lat'],
                'lng'           => $sGeo['lng'],
                'ssid'          => $sWifi ? $sWifi['ssid'] : null,
                'primary_ssid'  => $sWifi ? $sWifi['primary_ssid'] : null,
                'all_ssids'     => $sWifi ? $sWifi['all_ssids'] : [],
                'password'      => $sWifi ? $sWifi['password'] : null,
                'all_passwords' => $sWifi ? $sWifi['all_passwords'] : [],
                'has_wifi'      => $sWifi !== null,
                'service_note'  => $sNoteInfo['text'],
                'note_source'   => $sNoteInfo['source'],
            ];
        }

        $displayType = $wifi ? 'wifi' : (!empty($units) ? 'units' : 'none');

        $debugSvcKeys = $matchedService ? array_values(array_map('strval', array_keys($matchedService))) : [];
        $debugSvcAttrKeys = ($matchedService && isset($matchedService['additional_attributes']) && is_array($matchedService['additional_attributes']))
            ? array_values(array_map('strval', array_keys($matchedService['additional_attributes'])))
            : [];

        if ($matchReason === null || in_array($matchReason, ['wifi_note', 'default'], true)) {
            $matchUnique = (count($nonDeleted) <= 1);
        }

        $itemData = [
            'type'                    => $displayType,
            'ssid'                    => $wifi ? $wifi['ssid'] : null,
            'primary_ssid'            => $wifi ? $wifi['primary_ssid'] : null,
            'all_ssids'               => $wifi ? $wifi['all_ssids'] : [],
            'password'                => $wifi ? $wifi['password'] : null,
            'all_passwords'           => $wifi ? $wifi['all_passwords'] : [],
            'service_note'            => $noteInfo['text'],
            'note_source'             => $noteInfo['source'],
            'wifi_conflict'           => $wifiConflict,
            'units_wifi'              => $unitsWifi,
            'units'                   => $units,
            'phones'                  => $phones,
            'service_id'              => $matchedServiceId,
            'services'                => $serviceChoices,
            'ipv4'                    => $exposeMatchedGeo ? $serviceIpv4 : null,
            'match_reason'            => $matchReason,
            'match_unique'            => $matchUnique,
            'matched_address'         => $exposeMatchedGeo ? $matchedGeo['address'] : null,
            'matched_lat'             => $exposeMatchedGeo ? $matchedGeo['lat'] : null,
            'matched_lng'             => $exposeMatchedGeo ? $matchedGeo['lng'] : null,
            'detail_fetched'          => $detailFetched,
            'debug_service_keys'      => $debugSvcKeys,
            'debug_service_attr_keys' => $debugSvcAttrKeys,
        ];

        if ($forceRefresh && $hadApiError && isset($cacheStore[$cacheKey]['data']) && is_array($cacheStore[$cacheKey]['data']) && (int)($cacheStore[$cacheKey]['v'] ?? 0) === DISPATCH_INFO_CACHE_VERSION) {
            $fallback = $cacheStore[$cacheKey]['data'];
            $fallback['cached']         = true;
            $fallback['cached_at']      = (int)($cacheStore[$cacheKey]['cached_at'] ?? 0);
            $fallback['refresh_failed'] = true;
            $itemsOut[$key]             = $fallback;
            continue;
        }

        if (!$hadApiError) {
            $cacheStore[$cacheKey] = ['v' => DISPATCH_INFO_CACHE_VERSION, 'cached_at' => $now, 'data' => $itemData, 'meta' => $meta];
            $cacheDirty = true;
        }

        $itemData['cached']    = false;
        $itemData['cached_at'] = $hadApiError ? null : $now;
        $itemsOut[$key]        = $itemData;
    }

    if ($cacheDirty) {
        foreach ($cacheStore as $ck => $cv) {
            if (!is_array($cv) || ($now - (int)($cv['cached_at'] ?? 0)) > (2 * 86400)) {
                unset($cacheStore[$ck]);
            }
        }
        atomicWriteJson(DISPATCH_INFO_CACHE_PATH, $cacheStore, JSON_PRETTY_PRINT, 0600);
    }

    return $itemsOut;
}
