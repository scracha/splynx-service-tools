<?php
/**
 * Shared store path defaults and atomic JSON I/O helpers.
 * Uses defined() guards so live config.php files remain backwards-compatible
 * while allowing overrides in config.php.
 */

if (!defined('DATA_STORE_PATH')) {
    define('DATA_STORE_PATH', '/dev/shm/splynx_active_services.json');
}
if (!defined('TICKET_STORE_PATH')) {
    define('TICKET_STORE_PATH', '/dev/shm/splynx_open_tickets.json');
}
if (!defined('TASK_STORE_PATH')) {
    define('TASK_STORE_PATH', '/dev/shm/splynx_open_tasks.json');
}
if (!defined('CUSTOMER_CACHE_PATH')) {
    define('CUSTOMER_CACHE_PATH', '/dev/shm/splynx_customer_cache.json');
}
if (!defined('EMAIL_LOOKUP_PATH')) {
    define('EMAIL_LOOKUP_PATH', '/dev/shm/splynx_email_lookup.json');
}
if (!defined('GEOCODE_CACHE_PATH')) {
    define('GEOCODE_CACHE_PATH', '/dev/shm/splynx_geocode_cache.json');
}

/**
 * Safely read and decode a JSON array file.
 */
function readJsonStore(string $path, $default = [])
{
    if (!file_exists($path)) {
        return $default;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return $default;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $default;
}

/**
 * Atomically write JSON via a temp file in the target directory.
 * Sets permissions before rename() so readers never see a half-written
 * or wrong-mode inode.
 */
function atomicWriteJson(string $path, $data, int $flags = JSON_PRETTY_PRINT, int $mode = 0666): bool
{
    $json = json_encode($data, $flags);
    if ($json === false) {
        error_log("atomicWriteJson: json_encode failed for {$path}: " . json_last_error_msg());
        return false;
    }

    $dir = dirname($path);
    $tmp = $dir . '/.' . basename($path) . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);

    $written = file_put_contents($tmp, $json);
    if ($written === false || $written !== strlen($json)) {
        $err = error_get_last();
        error_log("atomicWriteJson: failed/short write to {$tmp}: " . ($err['message'] ?? 'short write'));
        @unlink($tmp);
        return false;
    }

    @chmod($tmp, $mode);

    if (!rename($tmp, $path)) {
        $err = error_get_last();
        error_log("atomicWriteJson: rename({$tmp}, {$path}) failed: " . ($err['message'] ?? 'unknown error'));
        @unlink($tmp);
        return false;
    }

    return true;
}
