<?php

/**
 * Splynx API Client Script
 *
 * This script retrieves a list of all Splynx customers and their
 * internet services, along with their total upload and download traffic counters.
 * It generates a CSV file of the output data.
 *
 * This version of the script calculates the date range dynamically for each
 * service based on its billing start date, and includes services that were
 * active during the report period.
 */

// Include the configuration file
// IMPORTANT: Make a file named 'config.php' in the same directory.
// It should contain:
// $splynxBaseUrl = 'https://your.splynx.url/api/2.0';
// $apiKey = 'your_splynx_api_key';
// $apiSecret = 'your_splynx_api_secret';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/SplynxApiClient.php';

$isSilent = true;

function clampedBillingDate(DateTime $ref, int $billingDay, int $monthOffset = 0): DateTime
{
    $dt = clone $ref;
    $dt->setDate((int)$dt->format('Y'), (int)$dt->format('m'), 1);
    if ($monthOffset !== 0) {
        $dt->modify(($monthOffset > 0 ? '+' : '') . $monthOffset . ' month');
    }
    $maxDay = (int)$dt->format('t');
    $dt->setDate((int)$dt->format('Y'), (int)$dt->format('m'), min(max(1, $billingDay), $maxDay));
    return $dt;
}

// Parse command line arguments
$options = getopt('', ['end:', 'limit:']);

$endDate = null;
if (isset($options['end'])) {
    try {
        $endDate = DateTime::createFromFormat('d/m/Y', $options['end']);
        if (!$endDate) {
            throw new Exception("Invalid date format. Please use DD/MM/YYYY.");
        }
    } catch (Exception $e) {
        die("Error: " . $e->getMessage() . "\n");
    }
} else {
    // No end date specified, default to yesterday
    $endDate = new DateTime('yesterday');
}

$customerLimit = isset($options['limit']) ? (int)$options['limit'] : null;

// Define the name of the output CSV file with the end date appended
$csvFileName = 'splynx_customers_traffic_data_' . $endDate->format('Y-m-d') . '.csv';

echo "Splynx Whole Month Traffic Report\n";
echo "End date: " . $endDate->format('Y-m-d') . "\n";
if ($customerLimit) {
    echo "Customer limit: {$customerLimit}\n";
}
echo "\n";

$splynx = new SplynxApiClient($splynxBaseUrl, $apiKey, $apiSecret);
$splynx->setRequestTimeout(120);

// Fetch all customers with pagination and seen-ID dedupe
$customers = [];
$seenCustIds = [];
$custPageSize = 5000;
$custOffset = 0;
$custFetchFailed = false;
while (true) {
    $batch = $splynx->getWithRetry('admin/customers/customer', ['limit' => $custPageSize, 'offset' => $custOffset], 4, 10);
    if ($batch === false || !is_array($batch) || isset($batch['error'])) {
        if ($custOffset === 0) {
            $custFetchFailed = true;
        } else {
            fwrite(STDERR, "WARNING: Customer pagination stopped early at offset {$custOffset}; report may be partial.\n");
        }
        break;
    }
    if (empty($batch)) {
        break;
    }
    $added = 0;
    foreach ($batch as $c) {
        $cid = $c['id'] ?? null;
        if ($cid === null || isset($seenCustIds[$cid])) {
            break 2;
        }
        $seenCustIds[$cid] = true;
        $customers[] = $c;
        $added++;
        if ($customerLimit && count($customers) >= $customerLimit) {
            break 2;
        }
    }
    if (count($batch) < $custPageSize || $added === 0) {
        break;
    }
    $custOffset += $custPageSize;
}

$tariffCache = [];
$routerCache = [];

if ($customers !== null && !empty($customers)) {
    if ($customerLimit) {
        $customers = array_slice($customers, 0, $customerLimit);
    }
    echo "Processing " . count($customers) . " customer(s)...\n\n";
} 

// Open the CSV file for writing
$csvFile = fopen($csvFileName, 'w');
if ($csvFile === false) {
    die("Error: Could not open the CSV file '{$csvFileName}' for writing.\n");
}

// Define the CSV header row
$csvHeader = [
    'Customer ID', 'Name', 'Login', 'Email', 'Status',
    'Internet Plan Name', 'Internet Plan Status',
    'Service ID', 'Service Start Date', 'Service End Date',
    'IPv4', 'Router', 'Street', 'Town',
    'Total Upload (GB)', 'Total Download (GB)',
    'Calculated Stats Start Date', 'Calculated Stats End Date'
];
fputcsv($csvFile, $csvHeader);

if (!$custFetchFailed) {
    if (!empty($customers)) {
        $totalCustomers = count($customers);
        $customersProcessed = 0;
        
        foreach ($customers as $customer) {
            if (isset($customer['id'])) {
                $customersProcessed++;
                echo "  [{$customersProcessed}/{$totalCustomers}] Customer #{$customer['id']}: " . ($customer['name'] ?? 'Unknown') . "\n";
                $serviceEndpoint = 'admin/customers/customer/' . $customer['id'] . '/internet-services';
                $internetServices = $splynx->getWithRetry($serviceEndpoint, [], 3, 5);

                if (is_array($internetServices) && !empty($internetServices)) {
                    foreach ($internetServices as $service) {
                        $serviceStartDate = null;
                        if (!empty($service['start_date']) && $service['start_date'] !== '-0001-11-30' && $service['start_date'] !== '0000-00-00') {
                            $serviceStartDate = new DateTime($service['start_date']);
                        }
                        
                        // Handle the case where the end_date is an empty string or the invalid dates from the API
                        $serviceEndDate = null;
                        if (!empty($service['end_date']) && $service['end_date'] !== '-0001-11-30' && $service['end_date'] !== '0000-00-00') {
                            $serviceEndDate = new DateTime($service['end_date']);
                        }
                        
                        if ($serviceStartDate !== null) {
                            $billingDay = (int) $serviceStartDate->format('d');
                            
                            // Clamp billing day to each month's length (avoids 29/30/31 overflow)
                            $currentBillingPeriodStart = clampedBillingDate($endDate, $billingDay, 0);
                            if ($endDate < $currentBillingPeriodStart) {
                                $currentBillingPeriodStart = clampedBillingDate($endDate, $billingDay, -1);
                            }
                            
                            // Calculate the previous full billing cycle for traffic stats
                            $statsPeriodEnd = clone $currentBillingPeriodStart;
                            $statsPeriodEnd->modify('-1 day');
                            
                            $statsPeriodStart = clampedBillingDate($currentBillingPeriodStart, $billingDay, -1);

                            // Check if the service's lifetime overlaps with the period we are gathering stats for
                            $serviceIsRelevant = false;
                            // Case 1: Service has no end date (ongoing)
                            if ($serviceEndDate === null) {
                                // Overlap if service started before or on the end of the stats period
                                if ($serviceStartDate <= $statsPeriodEnd) {
                                    $serviceIsRelevant = true;
                                }
                            } else {
                                // Case 2: Service has an end date. Check for overlap of [serviceStartDate, serviceEndDate] and [statsPeriodStart, statsPeriodEnd]
                                if ($serviceEndDate >= $statsPeriodStart && $serviceStartDate <= $statsPeriodEnd) {
                                    $serviceIsRelevant = true;
                                }
                            }
                            
                            if ($serviceIsRelevant) {

                                // Initialize variables for the CSV row
                                $planName = 'N/A';
                                $routerTitle = 'N/A';

                                // Fetch Internet Plan details (cached)
                                if (isset($service['tariff_id'])) {
                                    $tid = $service['tariff_id'];
                                    if (!array_key_exists($tid, $tariffCache)) {
                                        $td = $splynx->getWithRetry('admin/tariffs/internet/' . $tid, [], 2, 3);
                                        $tariffCache[$tid] = (is_array($td) && !empty($td['title'])) ? $td['title'] : 'Plan no longer available';
                                    }
                                    $planName = $tariffCache[$tid];
                                }
                                
                                // Fetch Router details (cached)
                                if (isset($service['router_id'])) {
                                    $rid = $service['router_id'];
                                    if (!array_key_exists($rid, $routerCache)) {
                                        $rd = $splynx->getWithRetry('admin/networking/routers/' . $rid, [], 2, 3);
                                        $routerCache[$rid] = (is_array($rd) && !empty($rd['title'])) ? $rd['title'] : 'N/A';
                                    }
                                    $routerTitle = $routerCache[$rid];
                                }

                                // Fetch address information from the geo-internet-service endpoint
                                $geoServiceEndpoint = 'admin/customers/customer/' . $customer['id'] . '/geo-internet-service--' . $service['id'];
                                $geoService = $splynx->getWithRetry($geoServiceEndpoint, [], 2, 3);

                                $installStreetDisplay = 'N/A';
                                $installTownDisplay = 'N/A';

                                if ($geoService && isset($geoService['address'])) {
                                    $address = $geoService['address'];
                                    $addressParts = explode(',', $address);
                                    
                                    if (count($addressParts) > 1) {
                                        $installStreetDisplay = trim($addressParts[0]);
                                        $installTownDisplay = trim($addressParts[1]);
                                    } else {
                                        $installStreetDisplay = trim($address);
                                        // Fallback to customer city if no town in address
                                        $installTownDisplay = $customer['city'] ?? 'N/A';
                                    }
                                } else {
                                    // Fallback to customer address if geo data is not available
                                    $installStreetDisplay = $customer['street_1'] ?? 'N/A';
                                    $installTownDisplay = $customer['city'] ?? 'N/A';
                                }
                                
                                // Initialize byte counters for the date range
                                $totalUploadBytes = 0;
                                $totalDownloadBytes = 0;
                                
                                // Use API BETWEEN date filter with pagination to fetch all relevant traffic counters
                                $tcPageSize = 5000;
                                $tcOffset = 0;
                                $tcCount = 0;
                                $seenCounterKeys = [];
                                while (true) {
                                    $trafficParams = [
                                        'main_attributes' => [
                                            'service_id' => $service['id'],
                                            'date' => ['BETWEEN', $statsPeriodStart->format('Y-m-d'), $statsPeriodEnd->format('Y-m-d')],
                                        ],
                                        'limit' => $tcPageSize,
                                        'offset' => $tcOffset,
                                    ];
                                    $trafficCounters = $splynx->getWithRetry('admin/customers/customer-traffic-counter', $trafficParams, 3, 5);
                                    if (!is_array($trafficCounters) || empty($trafficCounters)) {
                                        break;
                                    }
                                    $pageAdded = 0;
                                    foreach ($trafficCounters as $counter) {
                                        $cKey = ($counter['date'] ?? '') . '|' . ($counter['service_id'] ?? '') . '|' . ($counter['up'] ?? '') . '|' . ($counter['down'] ?? '');
                                        if (isset($seenCounterKeys[$cKey])) {
                                            break 2;
                                        }
                                        $seenCounterKeys[$cKey] = true;
                                        $totalUploadBytes += $counter['up'] ?? 0;
                                        $totalDownloadBytes += $counter['down'] ?? 0;
                                        $tcCount++;
                                        $pageAdded++;
                                    }
                                    if (count($trafficCounters) < $tcPageSize || $pageAdded === 0) {
                                        break;
                                    }
                                    $tcOffset += $tcPageSize;
                                }

                                if ($tcCount > 0) {
                                    echo "    Service #{$service['id']}: {$tcCount} counters for period " . $statsPeriodStart->format('Y-m-d') . " to " . $statsPeriodEnd->format('Y-m-d') . "\n";
                                } else {
                                    echo "    Service #{$service['id']}: No traffic data for period\n";
                                }

                                // Convert bytes to gigabytes and format to 2 decimal places
                                $totalUploadGB = number_format($totalUploadBytes / 1073741824, 2);
                                $totalDownloadGB = number_format($totalDownloadBytes / 1073741824, 2);

                                // Prepare data for the CSV row
                                $rowData = [
                                    $customer['id'] ?? '',
                                    $customer['name'] ?? '',
                                    $customer['login'] ?? '',
                                    $customer['email'] ?? '',
                                    $customer['status'] ?? '',
                                    $planName,
                                    $service['status'] ?? '',
                                    $service['id'] ?? '',
                                    ($serviceStartDate ? $serviceStartDate->format('Y-m-d') : 'N/A'),
                                    ($serviceEndDate ? $serviceEndDate->format('Y-m-d') : 'N/A'),
                                    $service['ipv4'] ?? '',
                                    $routerTitle,
                                    $installStreetDisplay,
                                    $installTownDisplay,
                                    $totalUploadGB,
                                    $totalDownloadGB,
                                    $statsPeriodStart->format('Y-m-d'),
                                    $statsPeriodEnd->format('Y-m-d')
                                ];
                                
                                // Write the row to the CSV file
                                fputcsv($csvFile, $rowData);
                            }
                        }
                    }
                }
            }
        }
    } else {
        echo "No customers found.\n";
    }
} else {
    echo "Failed to retrieve customer data. Please check your API Key, Secret, and Splynx API URL.\n";
}

// Close the CSV file
fclose($csvFile);
echo "\nData successfully written to '{$csvFileName}'.\n";

?>