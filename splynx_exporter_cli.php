<?php

/**
 * Splynx Background Data Exporter (CLI Script)
 *
 * This script runs via cron/timer, fetches ALL customers and their services from Splynx,
 * and compiles services with status 'active' or 'stopped' into a single JSON file
 * indexed by IPv4 address for fast lookup.
 */

require_once __DIR__ . '/config.php';

// Load the Splynx API Client class and shared store helpers
require_once __DIR__ . '/SplynxApiClient.php';
require_once __DIR__ . '/store_helpers.php';

// Silence all output during background operation
$isSilent = !in_array('--verbose', $argv ?? []); 

// 🚨 DEBUG CODE: Set to 0 for no limit.
$SERVICE_EXPORT_LIMIT = 0; 
$serviceCount = 0;
// --- End Debug Code ---

/**
 * Fetch data from Splynx API with exponential backoff retry logic
 * 
 * @param SplynxApiClient $apiClient The API client instance
 * @param string $endpoint The API endpoint to call
 * @param array $params Query parameters
 * @param int $maxRetries Maximum number of retry attempts (default: 4)
 * @param int $retryDelay Initial delay in seconds (doubles each attempt: 10, 20, 40, 80...)
 * @return array|bool The API response or false on failure
 */
function fetchWithRetry($apiClient, $endpoint, $params = [], $maxRetries = 4, $retryDelay = 10) {
    return $apiClient->getWithRetry($endpoint, $params, $maxRetries, $retryDelay);
}

// --- Main Execution ---

// 1. Initialize API Client
// Access the API configuration variables globally from config.php
global $splynxBaseUrl, $apiKey, $apiSecret; 
$apiClient = new SplynxApiClient($splynxBaseUrl, $apiKey, $apiSecret);

// Use a longer timeout for the large customer fetch (50k records)
$apiClient->setRequestTimeout(120);

// --- Fetch all routers for name lookup ---
$routerMap = [];
$routersRaw = fetchWithRetry($apiClient, 'admin/networking/routers', ['limit' => 5000], 4, 10);
if (is_array($routersRaw) && !isset($routersRaw['error'])) {
    foreach ($routersRaw as $router) {
        if (isset($router['id'])) {
            $routerMap[$router['id']] = $router['title'] ?? ('Router ' . $router['id']);
        }
    }
}
if (!$isSilent) echo "Loaded " . count($routerMap) . " routers.\n";

// 2. Define search parameters. No filtering to fetch ALL customers.
$customerSearchParams = [
    // Request all required customer-level fields
    'fields' => 'id,name,status,email,phone,address,lat,lng,additional_attributes', 
    'with_additional_attributes' => 1,
    'limit' => 50000,
];

// --- Fetch all customer-info records (contains contact_person for business customers) ---
$contactPersonMap = [];
$customerInfoRaw = fetchWithRetry($apiClient, 'admin/customers/customer-info', ['limit' => 50000], 4, 30);
if (is_array($customerInfoRaw) && !isset($customerInfoRaw['error'])) {
    foreach ($customerInfoRaw as $info) {
        $cp = trim($info['contact_person'] ?? '');
        if ($cp !== '') {
            $contactPersonMap[$info['customer_id']] = $cp;
        }
    }
}
if (!$isSilent) echo "Loaded " . count($contactPersonMap) . " contact persons.\n";

// --- STEP 1: Fetch all customers (up to limit) with retry logic ---
$customers = fetchWithRetry($apiClient, 'admin/customers/customer', $customerSearchParams, 4, 30);
$activeServicesData = [];

// Load existing data store and index by customer_id for O(1) carry-forward
$previousData = readJsonStore(DATA_STORE_PATH, []);
$prevByCustomerId = [];
foreach ($previousData as $prevIp => $prevEntry) {
    $pCid = $prevEntry['customer_id'] ?? '';
    if ($pCid !== '') {
        $prevByCustomerId[$pCid][$prevIp] = $prevEntry;
    }
}

// 3. Process data
if ($customers) {
    if (empty($customers)) {
          error_log("CRON WARNING: Splynx returned zero customers. Data file not updated.");
    } else {
        $customerTotal = count($customers);
        $customerProcessed = 0;
        if (!$isSilent) echo "Processing $customerTotal customers...\n";
        
        foreach ($customers as $customer) {
            $customerProcessed++;
            if (!$isSilent && $customerProcessed % 100 === 0) {
                echo "  Progress: $customerProcessed / $customerTotal customers ($serviceCount services)\n";
            }
            
            // --- STEP 1: Define Customer-level data once (includes customer_id and fallbacks) ---

			// 1. Construct the address fallback from individual address components (street_1 and city only)
			$street = trim($customer['street_1'] ?? '');
			$city = trim($customer['city'] ?? '');
			$fullAddress = trim($street . ($city ? ', ' . $city : ''));

			// 2. Parse the GPS string (e.g., "34.0522,-118.2437")
			$gpsString = $customer['gps'] ?? null;
			$customerCoords = [];

			if (!empty($gpsString)) {
				$customerCoords = array_map('trim', explode(',', $gpsString));
			}
			$fallbackLat = (float)($customerCoords[0] ?? 0.0);
			$fallbackLng = (float)($customerCoords[1] ?? 0.0);

			// 3. Define the final customer data array
			$customerData = [
				'customer_id'       => $customer['id'] ?? '',
				'customer_name'     => $customer['name'] ?? 'N/A',
				'customer_status'   => $customer['status'] ?? 'N/A',
				'customer_phone'    => $customer['phone'] ?? '',
				'customer_email'    => $customer['email'] ?? '',
				'contact_person'    => $contactPersonMap[$customer['id']] ?? '',
				
				// **FIXED FALLBACK EXTRACTION:**
				'customer_address_fallback' => $fullAddress, 
				'customer_lat_fallback'     => $fallbackLat,
				'customer_lng_fallback'     => $fallbackLng,
			];
			// --- End STEP 1 ---
           // --- Extract Custom Attributes (Customer-level) ---
			$customAttrs = [];
			if (defined('CUSTOM_ATTRIBUTES')) { 
				// Splynx has returned the raw attributes in a simple associative array
				$customerAdditionalAttrs = $customer['additional_attributes'] ?? [];
				
				foreach (CUSTOM_ATTRIBUTES as $splynxKey => $outputKey) { 
					// Directly check if the Splynx key exists in the raw array
					if (isset($customerAdditionalAttrs[$splynxKey]) && $customerAdditionalAttrs[$splynxKey] !== '') {
						$customAttrs[$outputKey] = $customerAdditionalAttrs[$splynxKey]; 
					}
				}
			}
			// --- End Custom Attribute Extraction ---
            
            // --- STEP 2: Retrieve services for the specific customer with retry logic ---
            if (isset($customer['id'])) {
                $services = fetchWithRetry($apiClient, 'admin/customers/customer/' . $customer['id'] . '/internet-services');
                
                // If fetch failed, carry forward any previous entries for this customer
                if ($services === false) {
                    $carriedCount = 0;
                    foreach ($prevByCustomerId[$customer['id']] ?? [] as $prevIp => $prevEntry) {
                        if (isset($activeServicesData[$prevIp]) && ($activeServicesData[$prevIp]['service_status'] ?? '') === 'active' && ($prevEntry['service_status'] ?? '') !== 'active') {
                            continue;
                        }
                        $activeServicesData[$prevIp] = $prevEntry;
                        $activeServicesData[$prevIp]['contact_person'] = $contactPersonMap[$customer['id']] ?? ($prevEntry['contact_person'] ?? '');
                        $serviceCount++;
                        $carriedCount++;
                    }
                    if ($carriedCount > 0) {
                        error_log("CRON WARNING: Carried forward {$carriedCount} service(s) for customer {$customer['id']} ({$customer['name']}) from previous data store.");
                    }
                    continue;
                }
                
                foreach ($services as $service) {
                    $ipv4 = trim($service['ipv4'] ?? ''); 
                    $serviceStatus = $service['status'] ?? '';
                    
                    if (($serviceStatus === 'active' || $serviceStatus === 'stopped') && !empty($ipv4)) { 

                        // Get location string: Service Marker is preferred
                        $latLngString = $service['geo']['marker'] ?? null;
                        $coordinates = [];

                        if (!empty($latLngString)) {
                            $coordinates = array_map('trim', explode(',', $latLngString));
                        }
                        
                        // Assign location values (Service location preferred, fallback to Customer data)
                        $serviceAddress   = $service['geo']['address'] ?? $customerData['customer_address_fallback'];
                        $serviceLatitude  = (float)($coordinates[0] ?? $customerData['customer_lat_fallback']); 
                        $serviceLongitude = (float)($coordinates[1] ?? $customerData['customer_lng_fallback']);
                        
                        if (filter_var($ipv4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {

                            $serviceCount++;

                            $serviceData = [
                                'service_status'    => $serviceStatus,
                                'service_id'        => $service['id'] ?? '',
                                'service_ipv4'      => $ipv4,
                                'service_address'   => $serviceAddress,
                                'service_latitude'  => $serviceLatitude,
                                'service_longitude' => $serviceLongitude,
                                'service_description' => $service['description'] ?? '',
                                'router_name'       => $routerMap[$service['router_id'] ?? 0] ?? 'Unknown',
                                'mac'               => $service['mac'] ?? '',
                            ];
                            
                            // Prefer active service over stopped if both share an IPv4
                            if (isset($activeServicesData[$ipv4]) && ($activeServicesData[$ipv4]['service_status'] ?? '') === 'active' && $serviceStatus !== 'active') {
                                continue;
                            }

                            // Merge Customer Data, Service Data, and Custom Attributes
                            $activeServicesData[$ipv4] = array_merge($customerData, $serviceData, $customAttrs);
                            
                            // Stop exporting if limit is reached (for debugging)
                            if ($SERVICE_EXPORT_LIMIT > 0 && $serviceCount >= $SERVICE_EXPORT_LIMIT) {
                                break 2; // Exit the service loop and the customer loop
                            }
                        }
                    }
                }
            }
        } // End customer loop 
    }
} else {
    error_log("CRON ERROR: Failed to retrieve customer data from Splynx. Check API key/secret and URL in config.php.");
}



// 4. Save the compiled IP data atomically as JSON to shared memory
if (!empty($activeServicesData)) {
    $finalCount = count($activeServicesData);
    $logMessage = "Splynx data updated at " . DATA_STORE_PATH . " with " . $finalCount . " services.";

    if (!atomicWriteJson(DATA_STORE_PATH, $activeServicesData)) {
        error_log("CRON ERROR: Could not write data to " . DATA_STORE_PATH);
    } else {
        if (!$isSilent) {
             echo "SUCCESS: $logMessage\n";
        }
        error_log("CRON SUCCESS: $logMessage");
    }
} else {
    error_log("CRON WARNING: Zero services found for the filtered criteria. Data file not updated."); 
}

?>