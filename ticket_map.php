<?php
/**
 * Splynx Ticket Map Dashboard
 * Version: 5.2.0 - Modular assets + Smart Dispatch + Tasks + Tickets on Map
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/store_helpers.php';
global $googleApiKey, $googleMapsBrowserKey, $googleMapId, $dashboardTitle, $defaultLat, $defaultLng, $geoBoundary, $geocodeRegion, $workLat, $workLng, $workLabel;
$browserMapsKey = !empty($googleMapsBrowserKey) ? (string)$googleMapsBrowserKey : (string)($googleApiKey ?? '');

$dispatchOriginLat = isset($workLat) && is_numeric($workLat) ? (float)$workLat : (float)$defaultLat;
$dispatchOriginLng = isset($workLng) && is_numeric($workLng) ? (float)$workLng : (float)$defaultLng;
$dispatchOriginLabel = !empty($workLabel) ? (string)$workLabel : 'Work';

$hasDispatchCustomFields = (defined('DISPATCH_EXTRA_FIELDS') && is_array(DISPATCH_EXTRA_FIELDS) && !empty(DISPATCH_EXTRA_FIELDS))
    || (defined('UNIT_ATTRIBUTES') && is_array(UNIT_ATTRIBUTES) && !empty(UNIT_ATTRIBUTES))
    || (defined('CUSTOM_ATTRIBUTES') && is_array(CUSTOM_ATTRIBUTES) && count(array_diff(array_values(CUSTOM_ATTRIBUTES), ['contact_2_name', 'contact_2_phone'])) > 0);
$dispatchInfoColLabel = $hasDispatchCustomFields ? 'WiFi / Unit' : 'WiFi';

$dispatchRedactWords = [];
if (defined('DISPATCH_REDACT_WORDS')) {
    $rawRedact = DISPATCH_REDACT_WORDS;
    if (is_string($rawRedact)) {
        $rawRedact = explode(',', $rawRedact);
    }
    if (is_array($rawRedact)) {
        foreach ($rawRedact as $rw) {
            $rw = trim((string)$rw);
            if ($rw !== '') {
                $dispatchRedactWords[] = $rw;
            }
        }
    }
}

$tickets = readJsonStore(TICKET_STORE_PATH, []);
$tasks   = readJsonStore(TASK_STORE_PATH, []);

// Clamp out-of-bounds coordinates to default location (safety net)
// Flag clamped items so "No Address" filter still works
foreach ($tickets as &$t) {
    $la = (float)($t['lat'] ?? 0); $lo = (float)($t['lng'] ?? 0);
    if ($la < $geoBoundary['lat_min'] || $la > $geoBoundary['lat_max'] ||
        $lo < $geoBoundary['lng_min'] || $lo > $geoBoundary['lng_max']) {
        $t['lat'] = $defaultLat; $t['lng'] = $defaultLng;
        $t['_clamped'] = true;
    }
}
unset($t);

foreach ($tasks as &$tk) {
    $la = (float)($tk['lat'] ?? 0); $lo = (float)($tk['lng'] ?? 0);
    if ($la < $geoBoundary['lat_min'] || $la > $geoBoundary['lat_max'] ||
        $lo < $geoBoundary['lng_min'] || $lo > $geoBoundary['lng_max']) {
        $tk['lat'] = $defaultLat; $tk['lng'] = $defaultLng;
        $tk['_clamped'] = true;
    }
}
unset($tk);

$lastSyncTime = file_exists(TICKET_STORE_PATH) ? filemtime(TICKET_STORE_PATH) : null;
$taskSyncTime = file_exists(TASK_STORE_PATH) ? filemtime(TASK_STORE_PATH) : null;
$syncDisplay = $lastSyncTime ? date("g:i A", $lastSyncTime) : "Never";
$taskSyncDisplay = $taskSyncTime ? date("g:i A", $taskSyncTime) : "Never";

function priorityMeta(string $priority): array {
    $p = strtolower(trim($priority));
    if ($p === 'urgent') {
        return [
            'border' => 'border-red-600',
            'badge'  => 'bg-red-100 text-red-700',
            'text'   => 'text-red-600 font-bold',
        ];
    }
    if ($p === 'high' || $p === 'medium') {
        return [
            'border' => 'border-amber-500',
            'badge'  => 'bg-amber-100 text-amber-800',
            'text'   => 'text-amber-600 font-bold',
        ];
    }
    return [
        'border' => 'border-emerald-500',
        'badge'  => 'bg-emerald-100 text-emerald-700',
        'text'   => 'text-emerald-600 font-bold',
    ];
}

$priorityMap = ['urgent', 'high', 'medium', 'normal', 'low'];
$priorityOrder = ['urgent' => 1, 'high' => 2, 'medium' => 3, 'normal' => 4, 'low' => 5];

usort($tickets, function($a, $b) use ($priorityOrder) {
    $pA = $priorityOrder[strtolower($a['priority'] ?? 'normal')] ?? 6;
    $pB = $priorityOrder[strtolower($b['priority'] ?? 'normal')] ?? 6;
    return ($pA !== $pB) ? $pA <=> $pB : $b['ticket_id'] <=> $a['ticket_id'];
});

$agents = array_unique(array_column($tickets, 'assigned_to')); sort($agents);
$statuses = array_unique(array_column($tickets, 'status_label')); sort($statuses);
$types = array_unique(array_column($tickets, 'type_label')); sort($types);
$routers = array_unique(array_filter(array_column($tickets, 'router_name'))); sort($routers);
$rawPriorities = array_unique(array_column($tickets, 'priority'));
usort($rawPriorities, function($a, $b) use ($priorityMap) {
    $posA = array_search(strtolower($a), $priorityMap);
    $posB = array_search(strtolower($b), $priorityMap);
    return ($posA === false ? 99 : $posA) <=> ($posB === false ? 99 : $posB);
});

$typeConfig = [
    'Order service request' => ['icon' => 'flight',          'color' => '#8b5cf6'],
    'Service change'        => ['icon' => 'local_atm',       'color' => '#10b981'],
    'Problem'               => ['icon' => 'local_taxi',      'color' => '#f59e0b'],
    'FAULT'                 => ['icon' => 'report',          'color' => '#ef4444'],
    'Accounts'              => ['icon' => 'account_balance', 'color' => '#0ea5e9'],
    'Feature Request'       => ['icon' => 'rate_review',     'color' => '#3b82f6'],
    'Installation'          => ['icon' => 'home',            'color' => '#ec4899'],
    'Question'              => ['icon' => 'emoji_people',    'color' => '#f97316'],
    'Incident'              => ['icon' => 'agriculture',     'color' => '#f43f5e'],
    'default'               => ['icon' => 'push_pin',        'color' => '#64748b']
];

$projectConfig = [
    'Tower Work'              => ['icon' => 'cell_tower',     'color' => '#ef4444'],
    'Customer Faults'         => ['icon' => 'report_problem', 'color' => '#f59e0b'],
    'Customer Signal Faults'  => ['icon' => 'signal_wifi_bad','color' => '#f97316'],
    'Customer Swapout'        => ['icon' => 'swap_horiz',     'color' => '#8b5cf6'],
    'Customer - New Router'   => ['icon' => 'router',         'color' => '#10b981'],
    'Disconnect/Terminate'    => ['icon' => 'cancel',         'color' => '#64748b'],
    'Override migration'      => ['icon' => 'sync_alt',       'color' => '#0ea5e9'],
    'Rangitumau Repairs'      => ['icon' => 'build',          'color' => '#ec4899'],
    'No Project'              => ['icon' => 'task_alt',       'color' => '#94a3b8'],
    'default'                 => ['icon' => 'task_alt',       'color' => '#d97706'],
];

// --- Task data prep ---
$taskPriorityOrder = ['urgent' => 1, 'high' => 2, 'medium' => 3, 'normal' => 4, 'low' => 5];
usort($tasks, function($a, $b) use ($taskPriorityOrder) {
    $pA = $taskPriorityOrder[strtolower($a['priority'] ?? 'normal')] ?? 6;
    $pB = $taskPriorityOrder[strtolower($b['priority'] ?? 'normal')] ?? 6;
    return ($pA !== $pB) ? $pA <=> $pB : ($b['task_id'] ?? 0) <=> ($a['task_id'] ?? 0);
});

$taskAssignees = array_unique(array_filter(array_column($tasks, 'assignee'))); sort($taskAssignees);
$taskProjects = array_unique(array_filter(array_column($tasks, 'project'))); sort($taskProjects);
$taskLocations = array_unique(array_filter(array_column($tasks, 'location'))); sort($taskLocations);
$taskPriorities = array_unique(array_column($tasks, 'priority'));
usort($taskPriorities, function($a, $b) use ($priorityMap) {
    $posA = array_search(strtolower($a), $priorityMap);
    $posB = array_search(strtolower($b), $priorityMap);
    return ($posA === false ? 99 : $posA) <=> ($posB === false ? 99 : $posB);
});

$dispatchClientConfig = [
    'workOrigin'           => ['lat' => $dispatchOriginLat, 'lng' => $dispatchOriginLng, 'label' => $dispatchOriginLabel],
    'geocodeRegion'        => $geocodeRegion ?? 'nz',
    'mapId'                => !empty($googleMapId) ? (string)$googleMapId : 'DEMO_MAP_ID',
    'dispatchInfoColLabel' => $dispatchInfoColLabel,
    'dispatchRedactWords'  => array_values($dispatchRedactWords),
    'tickets'              => array_values($tickets),
    'tasks'                => array_values($tasks),
    'typeConfig'           => $typeConfig,
    'projectConfig'        => $projectConfig,
];

function assetVersion(string $relPath): int {
    $full = __DIR__ . '/' . $relPath;
    return file_exists($full) ? (int)filemtime($full) : time();
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?php echo htmlspecialchars($dashboardTitle); ?></title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link rel="stylesheet" href="assets/tailwind_dispatch.css?v=<?php echo assetVersion('assets/tailwind_dispatch.css'); ?>">
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
    <script src="https://unpkg.com/@googlemaps/markerclusterer/dist/index.min.js"></script>
    <link rel="stylesheet" href="assets/ticket_map.css?v=<?php echo assetVersion('assets/ticket_map.css'); ?>">
</head>
<body class="h-screen flex flex-col overflow-hidden">

    <header id="appHeader" class="bg-slate-900 text-white p-4 shadow-lg flex flex-wrap justify-between items-center gap-2 z-10 no-print">
        <div class="header-brand-row flex items-center justify-between gap-2">
            <div class="flex items-center space-x-3 min-w-0">
                <div class="p-2 bg-blue-600 rounded-lg font-bold shrink-0">WB</div>
                <div class="min-w-0">
                    <h1 class="text-lg font-bold truncate"><?php echo htmlspecialchars($dashboardTitle); ?></h1>
                    <div class="text-[10px] text-slate-400 font-bold truncate">TICKETS: <span class="text-emerald-400 uppercase"><?php echo $syncDisplay; ?></span> &middot; TASKS: <span class="text-amber-400 uppercase"><?php echo $taskSyncDisplay; ?></span></div>
                </div>
            </div>
            <div class="mobile-only items-center gap-1.5 shrink-0">
                <button type="button" id="mobileSearchBtn" onclick="toggleMobileSearch()" class="mobile-icon-btn" aria-label="Search map" title="Search address or lat, lng">
                    <span class="material-icons">search</span>
                </button>
                <button type="button" id="mobileToolsBtn" onclick="toggleMobileHeaderMenu()" class="mobile-icon-btn" aria-label="Toggle tools menu" title="Tools &amp; toggles">
                    <span class="material-icons">menu</span>
                </button>
            </div>
        </div>

        <div id="headerControlsGroup" class="mobile-header-extras flex flex-wrap items-center bg-slate-800 px-3 py-1.5 rounded-full border border-slate-700 gap-3">
            <div class="flex items-center space-x-2">
                <label class="flex items-center cursor-pointer"><input type="checkbox" id="showTicketsToggle" checked onchange="onTicketToggle()" class="w-4 h-4 accent-emerald-500 mr-1"><span class="text-[10px] font-bold text-emerald-400 uppercase">Tickets</span></label>
                <label class="flex items-center cursor-pointer"><input type="checkbox" id="showTasksToggle" checked onchange="onTaskToggle()" class="w-4 h-4 accent-amber-500 mr-1"><span class="text-[10px] font-bold text-amber-400 uppercase">Tasks</span></label>
            </div>
            <div class="hidden sm:block h-4 w-px bg-slate-600"></div>
            <div class="flex items-center">
                <span class="material-icons text-emerald-400 text-sm mr-1">location_on</span>
                <span class="text-xs font-bold tracking-widest uppercase">Visible: <span id="headerMarkerCount" class="text-emerald-400 ml-1">0</span></span>
            </div>
            <div class="hidden sm:block h-4 w-px bg-slate-600"></div>
            <div class="flex items-center">
                <span class="material-icons text-red-400 text-sm mr-1">location_off</span>
                <span class="text-xs font-bold tracking-widest uppercase mr-2">No Address: <span id="headerNoAddressCount" class="text-red-400 ml-1">0</span></span>
                <input type="checkbox" id="noAddressOnlyToggle" class="w-4 h-4 cursor-pointer accent-red-500" onchange="applyFilters()">
            </div>
            <div class="hidden sm:block h-4 w-px bg-slate-600"></div>
            <label class="flex items-center cursor-pointer" title="Toggle popup transparency">
                <input type="checkbox" id="transparentPopupsToggle" checked onchange="togglePopupTransparency()" class="w-4 h-4 accent-blue-400 mr-1">
                <span class="text-[10px] font-bold text-slate-300 uppercase">Transparent</span>
            </label>
        </div>

        <div id="headerActionsGroup" class="mobile-header-extras flex items-center space-x-2">
            <button id="refreshBannerBtn" onclick="window.location.reload()" class="hidden bg-amber-500 hover:bg-amber-600 text-slate-900 px-3 py-2 rounded text-xs font-black shadow-md animate-pulse">UPDATES AVAILABLE - RELOAD</button>
            <button onclick="fitToVisibleMarkers()" class="bg-purple-600 px-3 py-2 rounded text-xs font-bold shadow-md" title="Zoom to visible tickets">FIT MAP</button>
            <button id="recommendBtn" onclick="toggleRecommendPanel()" class="bg-amber-600 hover:bg-amber-500 px-3 py-2 rounded text-xs font-bold shadow-md" title="Show/Hide Smart Dispatch Suggestions">SUGGEST</button>
            <button onclick="getDirections()" class="bg-blue-600 px-3 py-2 rounded text-xs font-bold shadow-md">NAVIGATE</button>
            <button onclick="printSelected()" class="bg-emerald-600 px-3 py-2 rounded text-xs font-bold shadow-md">PRINT (<span id="selectedCount">0</span>)</button>
            <button id="clearSelectionBtn" onclick="clearSelections()" class="bg-slate-700 hover:bg-slate-600 px-2.5 py-2 rounded text-xs font-bold shadow-md" title="Clear selected items">CLEAR</button>
        </div>
    </header>

    <div class="flex flex-1 overflow-hidden min-h-0 min-w-0">
        <!-- Left toggle button -->
        <button class="panel-toggle-btn left-toggle no-print" onclick="toggleFilterPanel()" id="filterToggle" title="Toggle filters">
            <span class="material-icons" id="filterToggleIcon">chevron_left</span>
        </button>

        <!-- LEFT PANEL: Filters -->
        <aside class="w-72 bg-white shadow-2xl z-10 flex flex-col no-print transition-all duration-300 filter-panel" id="filterPanel">
            <!-- Layer Tabs -->
            <div class="flex border-b bg-slate-50">
                <button onclick="switchLayer('tickets')" id="tabTickets" class="flex-1 py-3 text-xs font-black uppercase tracking-wider border-b-2 border-blue-600 text-blue-600 bg-white">
                    <span class="material-icons text-[14px] align-middle mr-1">confirmation_number</span>Tickets <span class="text-[9px] font-bold bg-blue-100 px-1.5 py-0.5 rounded ml-1"><?php echo count($tickets); ?></span>
                </button>
                <button onclick="switchLayer('tasks')" id="tabTasks" class="flex-1 py-3 text-xs font-black uppercase tracking-wider border-b-2 border-transparent text-slate-400 hover:text-amber-600">
                    <span class="material-icons text-[14px] align-middle mr-1">task_alt</span>Tasks <span class="text-[9px] font-bold bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded ml-1"><?php echo count($tasks); ?></span>
                </button>
            </div>

            <div class="filter-scroll">
            <!-- TICKET FILTERS -->
            <div class="p-4 bg-slate-50 border-b layer-filters" id="ticketFilters">
                <div class="flex justify-between items-center mb-3">
                    <h2 class="text-[10px] font-black text-slate-400 uppercase">Filters</h2>
                    <button type="button" onclick="resetAllFilters()" class="text-[9px] text-blue-600 hover:underline font-bold uppercase">Reset Filters</button>
                </div>

                <!-- Sort Controls -->
                <div class="mb-3 p-2 bg-white rounded border border-slate-200 filter-section">
                    <label class="text-[10px] font-bold text-slate-500 uppercase block mb-1">Sort By</label>
                    <select id="sortBy" onchange="applySorting()" class="w-full text-xs p-1.5 border rounded">
                        <option value="priority">Priority (Default)</option>
                        <option value="created_newest">Created (Newest First)</option>
                        <option value="created_oldest">Created (Oldest First)</option>
                        <option value="customer_name">Customer Name (A-Z)</option>
                        <option value="ticket_id">Ticket ID (Highest First)</option>
                    </select>
                </div>

                <!-- Date Filter -->
                <div class="mb-3 p-2 bg-white rounded border border-slate-200 filter-section">
                    <div class="flex items-center justify-between mb-2">
                        <label class="text-[10px] font-bold text-slate-500 uppercase">Hide Tickets Before</label>
                        <input type="checkbox" id="dateFilterEnabled" onchange="applyFilters()" class="w-4 h-4 cursor-pointer accent-blue-600">
                    </div>
                    <input type="date" id="dateFilterValue" onchange="applyFilters()" class="w-full text-xs p-1.5 border rounded" disabled>
                    <p class="text-[9px] text-slate-400 mt-1">Default: 30 days ago</p>
                </div>

                <div id="filterContainer" class="space-y-3">
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Personnel <span id="agentCount" class="text-blue-600"></span></span><button onclick="toggleGroup('agent-checkbox')" class="toggle-btn text-[9px] text-blue-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box" id="agentFilterBox">
                            <?php foreach ($agents as $a): ?><label class="flex items-center text-[11px] p-0.5"><input type="checkbox" value="<?php echo htmlspecialchars($a); ?>" checked class="mr-2 agent-checkbox filter-cb"><?php echo htmlspecialchars($a); ?></label><?php endforeach; ?>
                        </div>
                    </div>
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Priority <span id="priorityCount" class="text-blue-600"></span></span><button onclick="toggleGroup('priority-checkbox')" class="toggle-btn text-[9px] text-blue-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box" id="priorityFilterBox">
                            <?php foreach ($rawPriorities as $p): $pm = priorityMeta($p); ?>
                            <label class="flex items-center text-[11px] p-0.5"><input type="checkbox" value="<?php echo htmlspecialchars($p); ?>" checked class="mr-2 priority-checkbox filter-cb"><span class="<?php echo $pm['text']; ?>"><?php echo ucfirst(htmlspecialchars($p)); ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Ticket Type <span id="typeCount" class="text-blue-600"></span></span><button onclick="toggleGroup('type-checkbox')" class="toggle-btn text-[9px] text-blue-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box" id="typeFilterBox">
                            <?php foreach ($types as $tType):
                                $cfg = $typeConfig[$tType] ?? $typeConfig['default'];
                            ?>
                            <label class="flex items-center text-[11px] p-0.5 cursor-pointer hover:bg-slate-50">
                                <input type="checkbox" value="<?php echo htmlspecialchars($tType); ?>" checked class="mr-2 type-checkbox filter-cb">
                                <span class="material-icons text-[14px] mr-1" style="color:<?php echo $cfg['color']; ?>"><?php echo $cfg['icon']; ?></span>
                                <?php echo htmlspecialchars($tType); ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Status <span id="statusCount" class="text-blue-600"></span></span><button onclick="toggleGroup('status-checkbox')" class="toggle-btn text-[9px] text-blue-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box" id="statusFilterBox">
                            <?php foreach ($statuses as $s): ?><label class="flex items-center text-[11px] p-0.5"><input type="checkbox" value="<?php echo htmlspecialchars($s); ?>" checked class="mr-2 status-checkbox filter-cb"><?php echo htmlspecialchars($s); ?></label><?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <input type="text" id="tSearch" placeholder="Search customer or subject..." class="w-full mt-3 p-2 border rounded text-xs outline-none focus:ring-2 focus:ring-blue-500">

                <!-- Router Filter -->
                <div class="mt-3 p-2 bg-white rounded border border-slate-200 filter-section">
                    <div class="flex justify-between mb-1">
                        <span class="text-[10px] font-bold text-slate-500 uppercase">Router</span>
                        <button onclick="toggleGroup('router-checkbox')" class="text-[9px] text-blue-600 font-bold">Toggle All</button>
                    </div>
                    <input type="text" id="routerSearch" placeholder="Type to filter routers..." class="w-full text-xs p-1.5 border rounded mb-1 outline-none focus:ring-2 focus:ring-blue-500" oninput="filterRouterList()">
                    <div class="multi-select-box" id="routerFilterBox" style="max-height:120px;">
                        <?php foreach ($routers as $r): ?>
                        <label class="flex items-center text-[11px] p-0.5 router-option"><input type="checkbox" value="<?php echo htmlspecialchars($r); ?>" checked class="mr-2 router-checkbox filter-cb"><?php echo htmlspecialchars($r); ?></label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <!-- TASK FILTERS -->
            <div class="p-4 bg-slate-50 border-b layer-filters hidden" id="taskFilters">
                <div class="flex justify-between items-center mb-3">
                    <h2 class="text-[10px] font-black text-amber-600 uppercase">Task Filters</h2>
                    <button type="button" onclick="resetAllFilters()" class="text-[9px] text-amber-600 hover:underline font-bold uppercase">Reset Filters</button>
                </div>

                <div class="mb-3 p-2 bg-white rounded border border-slate-200 task-filter-section">
                    <label class="text-[10px] font-bold text-slate-500 uppercase block mb-1">Sort By</label>
                    <select id="taskSortBy" onchange="applyTaskSorting()" class="w-full text-xs p-1.5 border rounded">
                        <option value="priority">Priority (Default)</option>
                        <option value="scheduled_newest">Status Changed (Newest)</option>
                        <option value="scheduled_oldest">Status Changed (Oldest)</option>
                        <option value="customer_name">Customer Name (A-Z)</option>
                        <option value="task_id">Task ID (Highest First)</option>
                    </select>
                </div>

                <!-- Task Date Filter -->
                <div class="mb-3 p-2 bg-white rounded border border-slate-200 task-filter-section">
                    <div class="flex items-center justify-between mb-2">
                        <label class="text-[10px] font-bold text-slate-500 uppercase">Hide Tasks with Status change before</label>
                        <input type="checkbox" id="taskDateFilterEnabled" onchange="applyTaskFilters()" class="w-4 h-4 cursor-pointer accent-amber-600">
                    </div>
                    <input type="date" id="taskDateFilterValue" onchange="applyTaskFilters()" class="w-full text-xs p-1.5 border rounded" disabled>
                    <p class="text-[9px] text-slate-400 mt-1">Default: 30 days ago</p>
                </div>

                <div id="taskFilterContainer" class="space-y-3">
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Project</span><button onclick="toggleGroup('task-project-checkbox')" class="toggle-btn text-[9px] text-amber-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box">
                            <?php foreach ($taskProjects as $proj):
                                $pcfg = $projectConfig[$proj] ?? $projectConfig['default'];
                            ?>
                            <label class="flex items-center text-[11px] p-0.5 cursor-pointer hover:bg-slate-50">
                                <input type="checkbox" value="<?php echo htmlspecialchars($proj); ?>" checked class="mr-2 task-project-checkbox task-filter-cb">
                                <span class="material-icons text-[14px] mr-1" style="color:<?php echo $pcfg['color']; ?>"><?php echo $pcfg['icon']; ?></span>
                                <?php echo htmlspecialchars($proj); ?>
                            </label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Assignee</span><button onclick="toggleGroup('task-assignee-checkbox')" class="toggle-btn text-[9px] text-amber-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box">
                            <?php foreach ($taskAssignees as $a): ?><label class="flex items-center text-[11px] p-0.5"><input type="checkbox" value="<?php echo htmlspecialchars($a); ?>" checked class="mr-2 task-assignee-checkbox task-filter-cb"><?php echo htmlspecialchars($a); ?></label><?php endforeach; ?>
                        </div>
                    </div>
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Priority</span><button onclick="toggleGroup('task-priority-checkbox')" class="toggle-btn text-[9px] text-amber-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box">
                            <?php foreach ($taskPriorities as $p): $pm = priorityMeta($p); ?>
                            <label class="flex items-center text-[11px] p-0.5"><input type="checkbox" value="<?php echo htmlspecialchars($p); ?>" checked class="mr-2 task-priority-checkbox task-filter-cb"><span class="<?php echo $pm['text']; ?>"><?php echo ucfirst(htmlspecialchars($p)); ?></span></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="filter-group">
                        <div class="flex justify-between mb-1"><span class="text-[10px] font-bold text-slate-500 uppercase">Location</span><button onclick="toggleGroup('task-location-checkbox')" class="toggle-btn text-[9px] text-amber-600 font-bold">Toggle All</button></div>
                        <div class="multi-select-box">
                            <?php foreach ($taskLocations as $loc): ?>
                            <label class="flex items-center text-[11px] p-0.5"><input type="checkbox" value="<?php echo htmlspecialchars($loc); ?>" checked class="mr-2 task-location-checkbox task-filter-cb"><?php echo htmlspecialchars($loc); ?></label>
                            <?php endforeach; ?>
                        </div>
                    </div>
                </div>
                <input type="text" id="taskSearch" placeholder="Search task title or customer..." class="w-full mt-3 p-2 border rounded text-xs outline-none focus:ring-2 focus:ring-amber-500">
            </div>
            </div><!-- end filter-scroll -->
        </aside>

        <!-- CENTER: Map -->
        <main class="flex-1 relative min-h-0 min-w-0 overflow-hidden" id="mapContainer">
            <div id="mapSearchContainer" class="map-search-container no-print">
                <div class="flex bg-white rounded-lg shadow-xl border border-slate-300 overflow-hidden p-1">
                    <input type="text" id="mapSearchInput" placeholder="Enter address or lat, lng..."
                           class="flex-1 px-3 py-2 text-sm outline-none" onkeypress="if(event.key === 'Enter') searchMapLocation()">
                    <button onclick="searchMapLocation()" class="bg-slate-800 text-white px-3 flex items-center justify-center rounded-md hover:bg-slate-700">
                        <span class="material-icons text-sm">search</span>
                    </button>
                </div>
            </div>
            <div id="map"></div>
            <button type="button" id="locateMeBtn" onclick="locateMe()" class="locate-me-btn no-print" aria-label="Zoom to my location" title="Zoom to my current location">
                <span class="material-icons">my_location</span>
            </button>

            <!-- Draggable / Minifiable / Maximizable Smart Dispatch Panel -->
            <div id="recommendPanel" class="hidden no-print absolute rounded-xl shadow-2xl border border-slate-300 z-20 flex flex-col">
                <div id="recommendHeader" class="shrink-0 flex items-center justify-between px-3 py-2 text-white rounded-t-xl cursor-move select-none">
                    <div class="flex items-center gap-2 pointer-events-none">
                        <span class="material-icons text-amber-400 text-base">alt_route</span>
                        <span class="text-xs font-black uppercase tracking-wider">Smart Dispatch Suggestions</span>
                    </div>
                    <div class="recommend-win-btns flex items-center gap-1">
                        <button type="button" id="recommendMinBtn" onclick="toggleMinimizeRecommend()" class="text-slate-300 hover:text-white text-xs font-bold px-2 py-1 rounded hover:bg-slate-700" title="Minimize / Restore">_</button>
                        <button type="button" id="recommendMaxBtn" onclick="toggleMaximizeRecommend()" class="text-slate-300 hover:text-white text-xs font-bold px-2 py-1 rounded hover:bg-slate-700" title="Maximize / Restore">&#9633;</button>
                        <button type="button" id="recommendCloseBtn" onclick="closeRecommendPanel()" class="text-slate-300 hover:text-white text-sm font-bold px-2 py-1 rounded hover:bg-slate-700" title="Close">&times;</button>
                    </div>
                </div>
                <div id="recommendBody" class="flex-1 flex flex-col min-h-0">
                    <div id="recommendControls" class="shrink-0 px-3 py-2 border-b border-slate-200 text-[11px] space-y-1.5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div class="min-w-0">
                                <span class="font-bold text-slate-500 uppercase">Start:</span>
                                <span id="dispatchStartLabel" class="font-bold text-slate-800"></span>
                            </div>
                            <div class="recommend-origin-btns flex flex-wrap items-center gap-1">
                                <button type="button" id="nearMeOriginBtn" onclick="useCurrentLocationForDispatch()" class="text-[10px] bg-blue-600 text-white border border-blue-600 hover:bg-blue-700 px-2 py-0.5 rounded font-bold" title="Find nearest jobs from your current GPS location">Near Me</button>
                                <button type="button" id="pickOriginBtn" onclick="togglePickOriginMode()" class="text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-emerald-700" title="Click on map to set start (free)">Pick on map</button>
                                <button type="button" onclick="useSearchAsOrigin()" class="text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-blue-700" title="Use last map search pin as start">Use Search Pin</button>
                                <button type="button" onclick="toggleStartEditor()" class="text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-slate-700">Set Start</button>
                                <button type="button" id="resetStartBtn" onclick="resetDispatchOrigin()" class="hidden text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-amber-700">Reset to Work</button>
                            </div>
                        </div>
                        <div class="mobile-origin-row items-center gap-2">
                            <select id="mobileOriginSelect" onchange="onMobileOriginChange(this.value)" class="flex-1 border border-slate-300 rounded px-2 py-1 bg-white text-xs font-semibold text-slate-800" aria-label="Choose start point">
                                <option value="">Set start...</option>
                                <option value="nearme">Near Me (GPS)</option>
                                <option value="work">Work (Default)</option>
                                <option value="pick">Tap Map Pin</option>
                                <option value="search">Search Pin</option>
                                <option value="custom">Enter Address / Coords...</option>
                            </select>
                            <button type="button" id="recommendSettingsBtn" onclick="toggleRecommendOptions()" class="recommend-cog-btn" aria-label="Smart Dispatch options" title="Options">
                                <span class="material-icons">settings</span>
                            </button>
                        </div>
                        <div id="startEditorRow" class="hidden flex gap-1.5 pt-1">
                            <input type="text" id="customStartInput" placeholder="lat, lng (free) or address..." class="flex-1 px-2 py-1 border border-slate-300 rounded text-xs" onkeypress="if(event.key==='Enter') applyCustomStart()">
                            <button type="button" onclick="applyCustomStart()" class="bg-slate-800 text-white px-2.5 py-1 rounded text-[10px] font-bold">Set</button>
                        </div>
                        <div id="recommendOptionsRow" class="flex flex-wrap items-center gap-3 pt-0.5">
                            <label class="flex items-center gap-1 cursor-pointer">
                                <input type="checkbox" id="returnToWorkToggle" checked onchange="scheduleRecalcSuggestions()" class="accent-blue-600">
                                <span class="font-semibold text-slate-700">Return to start</span>
                            </label>
                            <label class="flex items-center gap-1">
                                <span class="text-slate-500 font-semibold">Far bonus:</span>
                                <select id="farWeightSelect" onchange="scheduleRecalcSuggestions()" class="border border-slate-300 rounded px-1 py-0.5 bg-white text-[11px]">
                                    <option value="0">Off</option>
                                    <option value="0.10">0.10 (Slight)</option>
                                    <option value="0.20" selected>0.20 (Balanced)</option>
                                    <option value="0.40">0.40 (Strong)</option>
                                </select>
                            </label>
                            <label class="flex items-center gap-1">
                                <span class="text-slate-500 font-semibold">Max detour:</span>
                                <select id="recommendMaxDetour" onchange="scheduleRecalcSuggestions()" class="border border-slate-300 rounded px-1 py-0.5 bg-white text-[11px]">
                                    <option value="10">10 km</option>
                                    <option value="25" selected>25 km</option>
                                    <option value="50">50 km</option>
                                    <option value="9999">Any</option>
                                </select>
                            </label>
                            <label class="flex items-center gap-1">
                                <span class="text-slate-500 font-semibold">Pool:</span>
                                <select id="recommendScope" onchange="scheduleRecalcSuggestions()" class="border border-slate-300 rounded px-1 py-0.5 bg-white text-[11px]">
                                    <option value="visible" selected>Visible</option>
                                    <option value="all">All open</option>
                                </select>
                            </label>
                        </div>
                        <div id="routeSummary" class="text-xs text-slate-900 font-bold bg-slate-100/90 px-2 py-1 rounded"></div>
                    </div>
                    <div id="selectedRouteSection" class="hidden shrink-0 px-3 py-1.5 bg-white/70 border-b border-slate-200 max-h-36 overflow-y-auto">
                        <div class="flex items-center justify-between mb-1">
                            <span class="text-[9px] font-black uppercase text-slate-500">Assigned Route Stops <span class="font-normal normal-case text-slate-400">(drag to reorder)</span></span>
                            <button type="button" onclick="optimizeCurrentOrder()" class="text-[9px] font-bold text-blue-600 hover:underline uppercase" title="Re-optimize all stops from Work">Auto-Order</button>
                        </div>
                        <div id="selectedRouteList" class="space-y-1"></div>
                    </div>
                    <div id="recommendList" class="min-h-0 overflow-y-auto divide-y divide-slate-100 p-2 space-y-1"></div>
                </div>
            </div>
        </main>

        <!-- Right toggle button -->
        <button class="panel-toggle-btn right-toggle no-print" onclick="toggleListPanel()" id="listToggle" title="Toggle list">
            <span class="material-icons" id="listToggleIcon">chevron_right</span>
        </button>

        <!-- Dispatch List & Calendar Modal -->
        <div id="dispatchPrintModal" class="hidden fixed inset-0 z-50 bg-slate-900/60 backdrop-blur-sm items-center justify-center p-4 no-print">
            <div class="bg-white rounded-xl shadow-2xl border border-slate-300 w-full max-w-[96vw] max-h-[90vh] flex flex-col overflow-hidden">
                <div class="flex flex-wrap items-center justify-between gap-2 px-4 py-3 bg-slate-900 text-white">
                    <div class="flex items-center gap-2">
                        <span class="material-icons text-emerald-400 text-lg">print</span>
                        <h2 class="text-sm font-black uppercase tracking-wider">Dispatch List (<span id="dispatchModalCount">0</span>)</h2>
                        <span id="dispatchInfoStatus" class="text-[11px] text-amber-300 font-medium ml-2"></span>
                    </div>
                    <button type="button" id="dispatchModalCloseBtn" onclick="closeDispatchPrintModal()" class="text-slate-300 hover:text-white text-lg font-bold px-2 leading-none" title="Close">&times;</button>
                </div>
                <div class="px-4 py-2.5 bg-slate-50 border-b border-slate-200 flex flex-wrap items-center justify-between gap-2 text-xs">
                    <div class="flex flex-wrap items-center gap-2">
                        <label for="dispatchCalDateSelect" class="font-bold text-slate-600 uppercase text-[10px]">Calendar Date:</label>
                        <select id="dispatchCalDateSelect" onchange="onDispatchCalDateChange()" class="border border-slate-300 rounded px-2 py-1 bg-white text-xs font-medium text-slate-800"></select>
                        <input type="date" id="dispatchCalCustomDate" onchange="onDispatchCalDateChange()" class="hidden border border-slate-300 rounded px-2 py-1 bg-white text-xs font-medium text-slate-800">
                        <label for="dispatchCalTimeSelect" class="font-bold text-slate-600 uppercase text-[10px] ml-1" title="Start time of the first job (subsequent jobs cascade +30 min + drive time)">First Job:</label>
                        <select id="dispatchCalTimeSelect" onchange="onDispatchCalTimeChange()" class="border border-slate-300 rounded px-2 py-1 bg-white text-xs font-medium text-slate-800"></select>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <button type="button" id="dispatchIcsBtn" onclick="downloadDispatchIcs()" class="bg-indigo-600 hover:bg-indigo-700 text-white px-3 py-1.5 rounded text-xs font-bold shadow-sm flex items-center gap-1" title="Download .ics calendar file with separate 30-min events for all stops">
                            <span class="material-icons text-sm">calendar_month</span>Download .ics
                        </button>
                        <button type="button" id="dispatchCopyBtn" onclick="copyDispatchSummary()" class="bg-slate-600 hover:bg-slate-700 text-white px-3 py-1.5 rounded text-xs font-bold shadow-sm flex items-center gap-1" title="Copy Dispatch summary and route link">
                            <span class="material-icons text-sm">content_copy</span>Copy
                        </button>
                        <button type="button" id="dispatchPrintBtn" onclick="executeDispatchPrint()" class="bg-emerald-600 hover:bg-emerald-700 text-white px-3 py-1.5 rounded text-xs font-bold shadow-sm flex items-center gap-1">
                            <span class="material-icons text-sm">print</span>Print
                        </button>
                    </div>
                </div>
                <div class="flex-1 overflow-auto p-4 dispatch-modal-scroll">
                    <div id="dispatchDesktopTableWrap">
                        <table class="min-w-full border border-slate-300 border-collapse text-xs">
                            <thead>
                                <tr class="bg-slate-100 text-slate-700 text-left">
                                    <th class="border border-slate-300 px-2.5 py-2">ID</th>
                                    <th class="border border-slate-300 px-2.5 py-2">Customer</th>
                                    <th class="border border-slate-300 px-2.5 py-2">Subject/Title</th>
                                    <th class="border border-slate-300 px-2.5 py-2">Address</th>
                                    <th class="border border-slate-300 px-2.5 py-2"><?php echo htmlspecialchars($dispatchInfoColLabel); ?></th>
                                    <th class="border border-slate-300 px-2.5 py-2">Ticket Age</th>
                                    <th class="border border-slate-300 px-2.5 py-2">Cal Time</th>
                                    <th class="border border-slate-300 px-2.5 py-2 text-center">Cal</th>
                                </tr>
                            </thead>
                            <tbody id="dispatchModalTableBody"></tbody>
                        </table>
                    </div>
                    <div id="dispatchMobileCards" class="dispatch-mobile-cards"></div>
                </div>
            </div>
        </div>

        <!-- RIGHT PANEL: Ticket/Task List -->
        <aside class="w-96 bg-white shadow-2xl z-10 flex flex-col no-print transition-all duration-300 list-panel" id="listPanel">
            <div class="sidebar-scroll" id="ticketList">
                <?php foreach ($tickets as $t):
                    $baseUrl = rtrim($t['ui_url'] ?? '', '/');
                    $p = strtolower($t['priority'] ?? 'normal');
                    $pm = priorityMeta($p);
                    $hasAddress = empty($t['no_address']) && empty($t['_clamped']);

                    $createdDate = 'N/A';
                    if (isset($t['created_at'])) {
                        $createdTimestamp = strtotime($t['created_at']);
                        $now = time();
                        $daysDiff = floor(($now - $createdTimestamp) / (60 * 60 * 24));
                        $monthsDiff = (date('Y', $now) - date('Y', $createdTimestamp)) * 12 + (date('n', $now) - date('n', $createdTimestamp));
                        if ($monthsDiff >= 12) {
                            $createdDate = date("d M, 'y", $createdTimestamp);
                        } elseif ($daysDiff > 5) {
                            $createdDate = date("d M", $createdTimestamp);
                        } else {
                            $createdDate = date("d M, g:i A", $createdTimestamp);
                        }
                    }
                ?>
                <div class="ticket-card p-4 border-b hover:bg-slate-50 cursor-pointer border-l-4 transition-all <?php echo $pm['border']; ?>"
                     id="card-<?php echo $t['ticket_id']; ?>"
                     data-agent="<?php echo htmlspecialchars($t['assigned_to']); ?>"
                     data-status="<?php echo htmlspecialchars($t['status_label']); ?>"
                     data-type="<?php echo htmlspecialchars($t['type_label']); ?>"
                     data-priority="<?php echo htmlspecialchars($t['priority']); ?>"
                     data-has-address="<?php echo $hasAddress ? '1' : '0'; ?>"
                     data-created-at="<?php echo htmlspecialchars($t['created_at'] ?? ''); ?>"
                     data-router="<?php echo htmlspecialchars($t['router_name'] ?? ''); ?>"
                     data-customer-name="<?php echo htmlspecialchars($t['customer_name'] ?? ''); ?>"
                     onclick="handleSidebarCardClick('<?php echo $t['ticket_id']; ?>', event)">

                    <div class="flex justify-between items-start mb-1">
                        <div class="flex items-center gap-1.5">
                            <a href="<?php echo $baseUrl; ?>/admin/tickets/opened--view?id=<?php echo $t['ticket_id']; ?>"
                               target="_blank" onclick="event.stopPropagation();"
                               class="text-[10px] font-bold text-blue-600 bg-blue-50 px-1.5 py-0.5 rounded uppercase">#<?php echo $t['ticket_id']; ?></a>
                            <span class="text-[9px] font-black uppercase px-1.5 py-0.5 rounded <?php echo $pm['badge']; ?>"><?php echo htmlspecialchars($p); ?></span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-[9px] text-slate-600 font-bold uppercase italic"><?php echo $createdDate; ?></span>
                            <input type="checkbox" id="check-<?php echo $t['ticket_id']; ?>" class="w-4 h-4 cursor-pointer" onclick="event.stopPropagation(); toggleHighlight('<?php echo $t['ticket_id']; ?>')">
                        </div>
                    </div>

                    <div class="font-bold text-sm text-slate-800 leading-snug truncate mb-0.5"><?php echo htmlspecialchars($t['subject']); ?></div>
                    <a href="<?php echo $baseUrl; ?>/admin/customers/view?id=<?php echo $t['customer_id']; ?>"
                       target="_blank" onclick="event.stopPropagation();"
                       class="text-sm font-black text-blue-700 hover:underline block truncate mb-1">
                        <?php echo htmlspecialchars($t['customer_name']); ?>
                    </a>
                    <div class="flex flex-wrap gap-1 mb-1.5">
                        <?php if (!empty($t['status_label'])): ?>
                        <span class="text-[9px] font-bold bg-slate-100 text-slate-700 px-1.5 py-0.5 rounded"><?php echo htmlspecialchars($t['status_label']); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($t['type_label'])): ?>
                        <span class="text-[9px] font-bold bg-blue-50 text-blue-700 px-1.5 py-0.5 rounded"><?php echo htmlspecialchars($t['type_label']); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($t['router_name']) && $t['router_name'] !== 'Unknown'): ?>
                        <span class="text-[9px] font-bold bg-purple-50 text-purple-700 px-1.5 py-0.5 rounded"><?php echo htmlspecialchars($t['router_name']); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="space-y-2 mt-2">
                        <div class="flex items-center text-slate-600 text-[11px]">
                            <span class="material-icons text-[14px] mr-1.5 text-slate-400">person</span>
                            <span class="font-bold"><?php echo htmlspecialchars($t['assigned_to'] ?: 'Unassigned'); ?></span>
                        </div>
                        <div class="flex items-start text-slate-600">
                            <span class="material-icons text-[16px] mr-1.5 text-blue-500 mt-0.5">location_on</span>
                            <span class="text-sm leading-tight font-medium"><?php echo htmlspecialchars($t['service_address']); ?></span>
                        </div>
                        <div class="flex items-center text-slate-900">
                            <span class="material-icons text-[16px] mr-1.5 text-emerald-600">phone</span>
                            <?php if (!empty($t['customer_phone']) && $t['customer_phone'] !== 'N/A'): ?>
                                <a href="tel:<?php echo preg_replace('/[^0-9+]/', '', $t['customer_phone']); ?>"
                                   class="text-sm font-black hover:text-blue-600 underline decoration-slate-300 underline-offset-2">
                                    <?php echo htmlspecialchars($t['customer_phone']); ?>
                                </a>
                            <?php else: ?>
                                <span class="text-sm font-bold text-slate-400">No Phone</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <!-- TASK LIST (hidden by default) -->
            <div class="sidebar-scroll hidden" id="taskList">
                <?php foreach ($tasks as $tk):
                    $baseUrl = rtrim($tk['ui_url'] ?? '', '/');
                    $p = strtolower($tk['priority'] ?? 'normal');
                    $pm = priorityMeta($p);
                    $hasAddress = empty($tk['no_address']) && empty($tk['_clamped']);

                    $schedDate = 'No Date';
                    $displayDate = $tk['last_status_changed'] ?? $tk['created_at'] ?? null;
                    if (!empty($displayDate)) {
                        $ts = strtotime($displayDate);
                        $now = time();
                        $daysDiff = floor(($now - $ts) / (60 * 60 * 24));
                        if ($daysDiff > 5) {
                            $schedDate = date("d M", $ts);
                        } else {
                            $schedDate = date("d M, g:i A", $ts);
                        }
                    }
                ?>
                <div class="task-card p-4 border-b hover:bg-amber-50 cursor-pointer border-l-4 transition-all <?php echo $pm['border']; ?>"
                     id="task-card-<?php echo $tk['task_id']; ?>"
                     data-assignee="<?php echo htmlspecialchars($tk['assignee']); ?>"
                     data-priority="<?php echo htmlspecialchars($tk['priority']); ?>"
                     data-project="<?php echo htmlspecialchars($tk['project'] ?? ''); ?>"
                     data-location="<?php echo htmlspecialchars($tk['location'] ?? ''); ?>"
                     data-has-address="<?php echo $hasAddress ? '1' : '0'; ?>"
                     data-scheduled="<?php echo htmlspecialchars($tk['last_status_changed'] ?? $tk['created_at'] ?? ''); ?>"
                     data-customer-name="<?php echo htmlspecialchars($tk['customer_name'] ?? ''); ?>"
                     onclick="handleTaskCardClick('<?php echo $tk['task_id']; ?>', event)">

                    <div class="flex justify-between items-start mb-1">
                        <div class="flex items-center gap-1.5">
                            <a href="<?php echo $baseUrl; ?>/admin/scheduling/tasks--view?id=<?php echo $tk['task_id']; ?>"
                               target="_blank" onclick="event.stopPropagation();"
                               class="text-[10px] font-bold text-amber-700 bg-amber-50 px-1.5 py-0.5 rounded uppercase">
                               <span class="material-icons text-[10px] align-middle">task_alt</span> #<?php echo $tk['task_id']; ?></a>
                            <span class="text-[9px] font-black uppercase px-1.5 py-0.5 rounded <?php echo $pm['badge']; ?>"><?php echo htmlspecialchars($p); ?></span>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="text-[9px] text-slate-600 font-bold uppercase italic"><?php echo $schedDate; ?></span>
                            <input type="checkbox" id="task-check-<?php echo $tk['task_id']; ?>" class="w-4 h-4 cursor-pointer" onclick="event.stopPropagation(); toggleTaskHighlight('<?php echo $tk['task_id']; ?>')">
                        </div>
                    </div>

                    <div class="font-bold text-sm text-slate-800 leading-snug truncate mb-0.5"><?php echo htmlspecialchars($tk['title']); ?></div>

                    <?php if ($tk['related_customer_id']): ?>
                    <a href="<?php echo $baseUrl; ?>/admin/customers/view?id=<?php echo $tk['related_customer_id']; ?>"
                       target="_blank" onclick="event.stopPropagation();"
                       class="text-sm font-black text-amber-700 hover:underline block truncate mb-1">
                        <?php echo htmlspecialchars($tk['customer_name']); ?>
                    </a>
                    <?php else: ?>
                    <span class="text-sm text-slate-400 block mb-1">No linked customer</span>
                    <?php endif; ?>
                    <div class="flex flex-wrap gap-1 mb-1.5">
                        <?php if (!empty($tk['project'])): ?>
                        <span class="text-[9px] font-bold bg-amber-50 text-amber-800 px-1.5 py-0.5 rounded"><?php echo htmlspecialchars($tk['project']); ?></span>
                        <?php endif; ?>
                        <?php if (!empty($tk['location']) && $tk['location'] !== 'No Location'): ?>
                        <span class="text-[9px] font-bold bg-slate-100 text-slate-700 px-1.5 py-0.5 rounded"><?php echo htmlspecialchars($tk['location']); ?></span>
                        <?php endif; ?>
                    </div>

                    <div class="space-y-2 mt-2">
                        <div class="flex items-center text-slate-600 text-[11px]">
                            <span class="material-icons text-[14px] mr-1.5 text-slate-400">person</span>
                            <span class="font-bold"><?php echo htmlspecialchars($tk['assignee'] ?: 'Unassigned'); ?></span>
                        </div>
                        <div class="flex items-start text-slate-600">
                            <span class="material-icons text-[16px] mr-1.5 text-amber-500 mt-0.5">location_on</span>
                            <span class="text-sm leading-tight font-medium"><?php echo htmlspecialchars($tk['address']); ?></span>
                        </div>
                        <div class="flex items-center text-slate-900">
                            <span class="material-icons text-[16px] mr-1.5 text-emerald-600">phone</span>
                            <?php if (!empty($tk['customer_phone']) && $tk['customer_phone'] !== 'N/A'): ?>
                                <a href="tel:<?php echo preg_replace('/[^0-9+]/', '', $tk['customer_phone']); ?>"
                                   class="text-sm font-black hover:text-blue-600 underline decoration-slate-300 underline-offset-2">
                                    <?php echo htmlspecialchars($tk['customer_phone']); ?>
                                </a>
                            <?php else: ?>
                                <span class="text-sm font-bold text-slate-400">No Phone</span>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </aside>
    </div>

    <!-- Mobile-only thumb-friendly bottom navigation bar (hidden on desktop) -->
    <nav id="mobileBottomBar" class="mobile-bottom-bar no-print" aria-label="Mobile quick actions">
        <button type="button" onclick="toggleFilterPanel()" class="mobile-nav-btn">
            <span class="material-icons">filter_list</span>
            <span>Filters</span>
        </button>
        <button type="button" onclick="toggleListPanel()" class="mobile-nav-btn">
            <span class="material-icons">list</span>
            <span>List</span>
        </button>
        <button type="button" onclick="useCurrentLocationForDispatch()" class="mobile-nav-btn mobile-nav-primary">
            <span class="material-icons">near_me</span>
            <span>Near Me</span>
        </button>
        <button type="button" onclick="toggleRecommendPanel()" class="mobile-nav-btn">
            <span class="material-icons">alt_route</span>
            <span>Suggest</span>
        </button>
        <button type="button" onclick="printSelected()" class="mobile-nav-btn">
            <span class="material-icons">event_note</span>
            <span>Schedule (<span id="mobileSelectedCount">0</span>)</span>
        </button>
    </nav>

    <script>
        window.DISPATCH_CONFIG = <?php echo json_encode($dispatchClientConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    </script>
    <script src="assets/ticket_map_core.js?v=<?php echo assetVersion('assets/ticket_map_core.js'); ?>"></script>
    <script src="assets/smart_dispatch.js?v=<?php echo assetVersion('assets/smart_dispatch.js'); ?>"></script>
    <script src="assets/dispatch_modal.js?v=<?php echo assetVersion('assets/dispatch_modal.js'); ?>"></script>
    <script async defer src="https://maps.googleapis.com/maps/api/js?key=<?php echo htmlspecialchars($browserMapsKey, ENT_QUOTES, 'UTF-8'); ?>&amp;libraries=geocoding,marker&amp;loading=async&amp;callback=initMap" onerror="if(typeof showMapErrorBanner==='function')showMapErrorBanner('Failed to load maps.googleapis.com (DNS/VPN/ad-blocker)')"></script>
</body>
</html>
