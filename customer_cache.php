<?php
/**
 * Simple customer data cache for inactive/missing customers.
 * Stores in /dev/shm for fast access with a configurable TTL.
 * Avoids repeated API calls for customers not in the service data store.
 */

require_once __DIR__ . '/store_helpers.php';

const CUSTOMER_CACHE_TTL     = 2592000; // 30 days in seconds
const CUSTOMER_NEG_CACHE_TTL = 3600;    // 1 hour for 404/missing customers

function loadCustomerCache() {
    return readJsonStore(CUSTOMER_CACHE_PATH, []);
}

function saveCustomerCache($cache) {
    atomicWriteJson(CUSTOMER_CACHE_PATH, $cache);
}

/**
 * Look up a customer by ID, using cache first, then API fallback.
 * Returns a match-compatible array or null if not resolvable.
 */
function getCachedCustomer($customerId, $apiClient) {
    $cache = loadCustomerCache();
    $key = (string)$customerId;
    $now = time();

    // Check cache and TTL (including negative cache entries)
    if (isset($cache[$key])) {
        if (!empty($cache[$key]['_not_found'])) {
            if (($now - ($cache[$key]['_cached_at'] ?? 0)) < CUSTOMER_NEG_CACHE_TTL) {
                return null;
            }
        } elseif (($now - ($cache[$key]['_cached_at'] ?? 0)) < CUSTOMER_CACHE_TTL) {
            return $cache[$key]['data'];
        }
    }

    // Cache miss or expired — fetch from API
    $custData = $apiClient->get('admin/customers/customer/' . $customerId, []);
    if (!$custData || !is_array($custData) || isset($custData['error'])) {
        $cache[$key] = ['_cached_at' => $now, '_not_found' => true, 'data' => null];
        saveCustomerCache($cache);
        return null;
    }

    $cStreet = trim($custData['street_1'] ?? '');
    $cCity   = trim($custData['city'] ?? '');
    $cAddr   = trim($cStreet . ($cCity ? ', ' . $cCity : ''));
    $cGps    = $custData['gps'] ?? '';
    $cLat    = 0;
    $cLng    = 0;

    if (!empty($cGps)) {
        $parts = array_map('trim', explode(',', $cGps));
        if (count($parts) === 2) {
            $cLat = (float)$parts[0];
            $cLng = (float)$parts[1];
        }
    }

    $match = [
        'customer_name'             => $custData['name'] ?? 'Unknown',
        'customer_phone'            => $custData['phone'] ?? 'N/A',
        'service_latitude'          => $cLat,
        'service_longitude'         => $cLng,
        'service_address'           => $cAddr ?: 'No address',
        'customer_address_fallback' => $cAddr ?: 'No address',
        'customer_lat_fallback'     => $cLat,
        'customer_lng_fallback'     => $cLng,
    ];

    // Store in cache
    $cache[$key] = ['_cached_at' => $now, 'data' => $match];
    saveCustomerCache($cache);

    return $match;
}

// --- SHARED GEOCODING HELPER ---
$geocodeCache = null;
$geocodeCacheDirty = false;
$geocodeCount = 0;

function initGeocodeCache() {
    global $geocodeCache, $geocodeCacheDirty;
    if ($geocodeCache !== null) return;
    $geocodeCache = readJsonStore(GEOCODE_CACHE_PATH, []);
    register_shutdown_function(function () {
        global $geocodeCache, $geocodeCacheDirty;
        if ($geocodeCacheDirty && is_array($geocodeCache)) {
            // Merge with any concurrent writer and never persist null misses
            $existing = readJsonStore(GEOCODE_CACHE_PATH, []);
            $hits = array_filter($geocodeCache, fn($v) => $v !== null);
            $merged = array_merge($existing, $hits);
            atomicWriteJson(GEOCODE_CACHE_PATH, $merged);
            $geocodeCacheDirty = false;
        }
    });
}

function geocodeAddress($address, $region = 'nz') {
    global $googleApiKey, $geocodeCache, $geocodeCacheDirty, $geocodeCount;

    $address = trim((string)$address);
    if ($address === '' || $address === 'No address') return null;

    // Direct coordinate string (e.g. "-40.975120, 175.753290")
    if (preg_match('/^(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)$/', $address, $m)) {
        return ['lat' => (float)$m[1], 'lng' => (float)$m[2]];
    }

    initGeocodeCache();
    if (array_key_exists($address, $geocodeCache)) {
        return $geocodeCache[$address];
    }

    // Attempt 1: Nominatim (free, rate-limited to 1/sec regardless of hit/miss)
    $url = 'https://nominatim.openstreetmap.org/search?' . http_build_query([
        'q' => $address . ', ' . strtoupper($region),
        'format' => 'json',
        'limit' => 1,
    ]);
    $opts = ['http' => ['header' => "User-Agent: SplynxExporter/1.0\r\n", 'timeout' => 5]];
    $ctx = stream_context_create($opts);
    $json = @file_get_contents($url, false, $ctx);
    usleep(1100000); // Nominatim usage policy: max 1 req/sec (hits and misses)
    if ($json) {
        $results = json_decode($json, true);
        if (!empty($results[0]['lat']) && !empty($results[0]['lon'])) {
            $result = ['lat' => (float)$results[0]['lat'], 'lng' => (float)$results[0]['lon']];
            $geocodeCache[$address] = $result;
            $geocodeCacheDirty = true;
            $geocodeCount++;
            return $result;
        }
    }

    // Attempt 2: Google Geocoding API (with timeout)
    if (!empty($googleApiKey)) {
        $url = 'https://maps.googleapis.com/maps/api/geocode/json?' . http_build_query([
            'address' => $address,
            'region' => $region,
            'key' => $googleApiKey,
        ]);
        $gCtx = stream_context_create(['http' => ['timeout' => 5]]);
        $json = @file_get_contents($url, false, $gCtx);
        if ($json) {
            $data = json_decode($json, true);
            if (($data['status'] ?? '') === 'OK' && !empty($data['results'][0]['geometry']['location'])) {
                $loc = $data['results'][0]['geometry']['location'];
                $result = ['lat' => (float)$loc['lat'], 'lng' => (float)$loc['lng']];
                $geocodeCache[$address] = $result;
                $geocodeCacheDirty = true;
                $geocodeCount++;
                return $result;
            }
        }
    }

    $geocodeCache[$address] = null;
    $geocodeCacheDirty = true;
    return null;
}
