<?php
/**
 * Splynx Ticket Map Dashboard
 * Version: 5.1.0 - Smart Dispatch + Tasks + Tickets on Map
 */

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/store_helpers.php';
global $googleApiKey, $dashboardTitle, $defaultLat, $defaultLng, $geoBoundary, $geocodeRegion, $workLat, $workLng, $workLabel;

$dispatchOriginLat = isset($workLat) && is_numeric($workLat) ? (float)$workLat : (float)$defaultLat;
$dispatchOriginLng = isset($workLng) && is_numeric($workLng) ? (float)$workLng : (float)$defaultLng;
$dispatchOriginLabel = !empty($workLabel) ? (string)$workLabel : 'Work';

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

$mapTickets = $tickets;
$mapTasks = $tasks;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title><?php echo htmlspecialchars($dashboardTitle); ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <link href="https://fonts.googleapis.com/icon?family=Material+Icons" rel="stylesheet">
    <script src="https://unpkg.com/@googlemaps/markerclusterer/dist/index.min.js"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap');
        body { font-family: 'Inter', sans-serif; background-color: #f8fafc; }
        #map { height: 100%; width: 100%; }
        .sidebar-scroll { flex: 1; overflow-y: auto; scroll-behavior: smooth; }
        .filter-scroll { flex: 1; overflow-y: auto; scroll-behavior: smooth; }
        .multi-select-box { max-height: 100px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 0.5rem; background: white; padding: 0.4rem; }
        .ticket-card.selected { background-color: #eff6ff; border-left-width: 8px !important; }
        .ticket-card.flash-highlight { background-color: #fef08a !important; }
        .task-card.selected { background-color: #fffbeb; border-left-width: 8px !important; }
        .task-card.flash-highlight { background-color: #fef08a !important; }
        .filter-group.minimized .multi-select-box, .filter-group.minimized .toggle-btn { display: none; }
        .filter-section.minimized { display: none; }
        @media print { .no-print { display: none !important; } }
        .map-search-container { position: absolute; top: 10px; left: 50%; transform: translateX(-50%); z-index: 5; width: 350px; }
        .panel-collapsed { width: 0 !important; min-width: 0 !important; overflow: hidden; padding: 0 !important; }
        .panel-toggle-btn { position: absolute; top: 50%; transform: translateY(-50%); z-index: 20; background: #1e293b; border: 2px solid #475569; padding: 0.5rem 0.25rem; cursor: pointer; box-shadow: 2px 0 8px rgba(0,0,0,0.2); }
        .panel-toggle-btn:hover { background: #334155; }
        .panel-toggle-btn .material-icons { color: white; }
        .left-toggle { left: 0; border-left: none; border-radius: 0 0.5rem 0.5rem 0; }
        .right-toggle { right: 0; border-right: none; border-radius: 0.5rem 0 0 0.5rem; }
        @media (max-width: 1024px) {
            .filter-panel { position: absolute; left: 0; top: 0; height: 100%; z-index: 15; }
            .list-panel { position: absolute; right: 0; top: 0; height: 100%; z-index: 15; }
        }
        /* Popup transparency (default transparent; body.opaque-popups makes solid) */
        #recommendPanel {
            background-color: rgba(255, 255, 255, 0.78);
            backdrop-filter: blur(8px);
            width: 520px;
            max-width: calc(100vw - 24px);
            max-height: 54vh;
            left: 12px;
            bottom: 12px;
        }
        #recommendHeader {
            background-color: rgba(15, 23, 42, 0.85);
        }
        #recommendControls {
            background-color: rgba(248, 250, 252, 0.75);
        }
        #recommendPanel.recommend-maximized {
            width: min(900px, calc(100vw - 24px)) !important;
            max-height: 82vh !important;
        }
        body.opaque-popups #recommendPanel {
            background-color: #ffffff;
            backdrop-filter: none;
        }
        body.opaque-popups #recommendHeader {
            background-color: #0f172a;
        }
        body.opaque-popups #recommendControls {
            background-color: #f8fafc;
        }
        .gm-style-iw-c, .gm-style-iw-tc::after {
            opacity: 0.88;
        }
        body.opaque-popups .gm-style-iw-c, body.opaque-popups .gm-style-iw-tc::after {
            opacity: 1;
        }
    </style>
</head>
<body class="h-screen flex flex-col overflow-hidden">

    <header class="bg-slate-900 text-white p-4 shadow-lg flex flex-wrap justify-between items-center gap-2 z-10 no-print">
        <div class="flex items-center space-x-3">
            <div class="p-2 bg-blue-600 rounded-lg font-bold">WB</div>
            <div>
                <h1 class="text-lg font-bold"><?php echo htmlspecialchars($dashboardTitle); ?></h1>
                <div class="text-[10px] text-slate-400 font-bold">TICKETS: <span class="text-emerald-400 uppercase"><?php echo $syncDisplay; ?></span> &middot; TASKS: <span class="text-amber-400 uppercase"><?php echo $taskSyncDisplay; ?></span></div>
            </div>
        </div>
        
        <div class="flex flex-wrap items-center bg-slate-800 px-3 py-1.5 rounded-full border border-slate-700 gap-3">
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

        <div class="flex items-center space-x-2">
            <button id="refreshBannerBtn" onclick="window.location.reload()" class="hidden bg-amber-500 hover:bg-amber-600 text-slate-900 px-3 py-2 rounded text-xs font-black shadow-md animate-pulse">UPDATES AVAILABLE - RELOAD</button>
            <button onclick="fitToVisibleMarkers()" class="bg-purple-600 px-3 py-2 rounded text-xs font-bold shadow-md" title="Zoom to visible tickets">FIT MAP</button>
            <button id="recommendBtn" onclick="toggleRecommendPanel()" class="bg-amber-600 hover:bg-amber-500 px-3 py-2 rounded text-xs font-bold shadow-md" title="Show/Hide Smart Dispatch Suggestions">SUGGEST</button>
            <button onclick="getDirections()" class="bg-blue-600 px-3 py-2 rounded text-xs font-bold shadow-md">NAVIGATE</button>
            <button onclick="printSelected()" class="bg-emerald-600 px-3 py-2 rounded text-xs font-bold shadow-md">PRINT (<span id="selectedCount">0</span>)</button>
            <button id="clearSelectionBtn" onclick="clearSelections()" class="bg-slate-700 hover:bg-slate-600 px-2.5 py-2 rounded text-xs font-bold shadow-md" title="Clear selected items">CLEAR</button>
        </div>
    </header>

    <div class="flex flex-1 overflow-hidden">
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
        <main class="flex-1 relative" id="mapContainer">
            <div class="map-search-container no-print">
                <div class="flex bg-white rounded-lg shadow-xl border border-slate-300 overflow-hidden p-1">
                    <input type="text" id="mapSearchInput" placeholder="Enter address or lat, lng..." 
                           class="flex-1 px-3 py-2 text-sm outline-none" onkeypress="if(event.key === 'Enter') searchMapLocation()">
                    <button onclick="searchMapLocation()" class="bg-slate-800 text-white px-3 flex items-center justify-center rounded-md hover:bg-slate-700">
                        <span class="material-icons text-sm">search</span>
                    </button>
                </div>
            </div>
            <div id="map"></div>

            <!-- Draggable / Minifiable / Maximizable Smart Dispatch Panel -->
            <div id="recommendPanel" class="hidden no-print absolute rounded-xl shadow-2xl border border-slate-300 z-20 flex flex-col">
                <div id="recommendHeader" class="shrink-0 flex items-center justify-between px-3 py-2 text-white rounded-t-xl cursor-move select-none">
                    <div class="flex items-center gap-2 pointer-events-none">
                        <span class="material-icons text-amber-400 text-base">alt_route</span>
                        <span class="text-xs font-black uppercase tracking-wider">Smart Dispatch Suggestions</span>
                    </div>
                    <div class="flex items-center gap-1">
                        <button type="button" id="recommendMinBtn" onclick="toggleMinimizeRecommend()" class="text-slate-300 hover:text-white text-xs font-bold px-1.5 py-0.5 rounded hover:bg-slate-700" title="Minimize / Restore">_</button>
                        <button type="button" id="recommendMaxBtn" onclick="toggleMaximizeRecommend()" class="text-slate-300 hover:text-white text-xs font-bold px-1.5 py-0.5 rounded hover:bg-slate-700" title="Maximize / Restore">&#9633;</button>
                        <button type="button" onclick="closeRecommendPanel()" class="text-slate-300 hover:text-white text-sm font-bold px-1.5 py-0.5 rounded hover:bg-slate-700" title="Close">&times;</button>
                    </div>
                </div>
                <div id="recommendBody" class="flex-1 flex flex-col min-h-0">
                    <div id="recommendControls" class="shrink-0 px-3 py-2 border-b border-slate-200 text-[11px] space-y-1.5">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <div>
                                <span class="font-bold text-slate-500 uppercase">Start:</span>
                                <span id="dispatchStartLabel" class="font-bold text-slate-800"></span>
                            </div>
                            <div class="flex flex-wrap items-center gap-1">
                                <button type="button" id="pickOriginBtn" onclick="togglePickOriginMode()" class="text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-emerald-700" title="Click on map to set start (free)">Pick on map</button>
                                <button type="button" onclick="useSearchAsOrigin()" class="text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-blue-700" title="Use last map search pin as start">Use Search Pin</button>
                                <button type="button" onclick="toggleStartEditor()" class="text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-slate-700">Set Start</button>
                                <button type="button" id="resetStartBtn" onclick="resetDispatchOrigin()" class="hidden text-[10px] bg-white border border-slate-300 hover:bg-slate-100 px-2 py-0.5 rounded font-bold text-amber-700">Reset to Work</button>
                            </div>
                        </div>
                        <div id="startEditorRow" class="hidden flex gap-1.5 pt-1">
                            <input type="text" id="customStartInput" placeholder="lat, lng (free) or address..." class="flex-1 px-2 py-1 border border-slate-300 rounded text-xs" onkeypress="if(event.key==='Enter') applyCustomStart()">
                            <button type="button" onclick="applyCustomStart()" class="bg-slate-800 text-white px-2.5 py-1 rounded text-[10px] font-bold">Set</button>
                        </div>
                        <div class="flex flex-wrap items-center gap-3 pt-0.5">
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
                        <div id="routeSummary" class="text-[10px] text-slate-600 font-medium"></div>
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

    <script>
        let map; let markers = {}; let taskMarkers = {}; let selectedIds = new Set(); let selectedTaskIds = new Set(); let searchMarker = null; let markerCluster = null;
        let activeLayer = 'tickets';
        const WORK_DEFAULT = <?php echo json_encode(['lat' => $dispatchOriginLat, 'lng' => $dispatchOriginLng, 'label' => $dispatchOriginLabel], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        let customOrigin = null;
        let workMarker = null;
        let routePolyline = null;
        let routeReturnPolyline = null;
        let pickOriginListener = null;
        let suggestDebounceTimer = null;
        let routesLibPromise = null;
        const directionsCache = new Map();
        let directionsReqSeq = 0;
        let inFlightRouteKey = null;
        let inFlightMeta = null;
        let directionsDisabledReason = null;
        let orderedRouteKeys = [];
        let draggedStopKey = null;
        let lastRouteMetrics = null;
        let pendingAddedStopKey = null;
        const stopAddedDeltas = new Map();

        const tickets = <?php echo json_encode(array_values($mapTickets), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const tasks = <?php echo json_encode(array_values($mapTasks), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const typeConfig = <?php echo json_encode($typeConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const projectConfig = <?php echo json_encode($projectConfig, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
        const ticketById = new Map(tickets.map(t => [String(t.ticket_id), t]));
        const taskById = new Map(tasks.map(tk => [String(tk.task_id), tk]));
        const hasRealLoc = (o) => o && !o.no_address && !o._clamped &&
            Number.isFinite(+o.lat) && Number.isFinite(+o.lng) &&
            !(+o.lat === 0 && +o.lng === 0);

        function escapeHtml(str) {
            return String(str ?? '').replace(/[&<>"']/g, s => ({
                '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
            })[s]);
        }

        function priorityBadgeHtml(priority) {
            const p = String(priority || 'normal').toLowerCase();
            let cls = 'bg-emerald-100 text-emerald-700';
            if (p === 'urgent') cls = 'bg-red-100 text-red-700';
            else if (p === 'high' || p === 'medium') cls = 'bg-amber-100 text-amber-800';
            return `<span class="text-[9px] font-black uppercase px-1.5 py-0.5 rounded ${cls}">${escapeHtml(p)}</span>`;
        }

        function togglePopupTransparency() {
            const isTransparent = document.getElementById('transparentPopupsToggle').checked;
            document.body.classList.toggle('opaque-popups', !isTransparent);
            try {
                localStorage.setItem('transparentPopups', isTransparent ? '1' : '0');
            } catch (e) {}
        }

        function loadPopupTransparency() {
            let isTransparent = true;
            try {
                const saved = localStorage.getItem('transparentPopups');
                if (saved !== null) isTransparent = saved === '1';
            } catch (e) {}
            const cb = document.getElementById('transparentPopupsToggle');
            if (cb) cb.checked = isTransparent;
            document.body.classList.toggle('opaque-popups', !isTransparent);
        }

        function saveSelectionState() {
            try {
                const panel = document.getElementById('recommendPanel');
                localStorage.setItem('dispatchSelections', JSON.stringify({
                    tickets: Array.from(selectedIds),
                    tasks: Array.from(selectedTaskIds),
                    order: orderedRouteKeys,
                    panelOpen: panel ? !panel.classList.contains('hidden') : false
                }));
            } catch (e) {}
        }

        function restoreSelectionState() {
            try {
                const raw = localStorage.getItem('dispatchSelections');
                if (!raw) return;
                const s = JSON.parse(raw);
                if (!s || typeof s !== 'object') return;
                if (Array.isArray(s.tickets)) {
                    s.tickets.forEach(id => {
                        id = String(id);
                        if (!ticketById.has(id)) return;
                        selectedIds.add(id);
                        const card = document.getElementById(`card-${id}`);
                        const cb = document.getElementById(`check-${id}`);
                        const m = markers[id];
                        if (card) card.classList.add('selected');
                        if (cb) cb.checked = true;
                        if (m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#3b82f6', strokeWeight: 4 } });
                    });
                }
                if (Array.isArray(s.tasks)) {
                    s.tasks.forEach(id => {
                        id = String(id);
                        if (!taskById.has(id)) return;
                        selectedTaskIds.add(id);
                        const card = document.getElementById(`task-card-${id}`);
                        const cb = document.getElementById(`task-check-${id}`);
                        const m = taskMarkers[id];
                        if (card) card.classList.add('selected');
                        if (cb) cb.checked = true;
                        if (m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#d97706', strokeWeight: 4 } });
                    });
                }
                const validKeys = new Set([
                    ...Array.from(selectedIds).map(id => 'ticket:' + id),
                    ...Array.from(selectedTaskIds).map(id => 'task:' + id)
                ]);
                if (Array.isArray(s.order)) {
                    orderedRouteKeys = Array.from(new Set(s.order.filter(k => validKeys.has(k))));
                } else {
                    orderedRouteKeys = [];
                }
                validKeys.forEach(k => {
                    if (!orderedRouteKeys.includes(k)) orderedRouteKeys.push(k);
                });
                document.getElementById('selectedCount').innerText = selectedIds.size + selectedTaskIds.size;
                if (s.panelOpen && (selectedIds.size + selectedTaskIds.size) > 0) {
                    openRecommendPanel();
                }
            } catch (e) {}
        }

        const urlParams = new URLSearchParams(window.location.search);
        const deepLinkTicketId = urlParams.get('ticket_id') ? String(urlParams.get('ticket_id')).trim() : null;
        const deepLinkTaskId = urlParams.get('task_id') ? String(urlParams.get('task_id')).trim() : null;

        function applyDeepLinkSelection() {
            if (!deepLinkTicketId && !deepLinkTaskId) return false;
            selectedIds.clear();
            selectedTaskIds.clear();
            orderedRouteKeys = [];
            stopAddedDeltas.clear();
            lastRouteMetrics = null;
            pendingAddedStopKey = null;

            if (deepLinkTicketId) {
                if (ticketById.has(deepLinkTicketId)) {
                    selectedIds.add(deepLinkTicketId);
                    orderedRouteKeys.push('ticket:' + deepLinkTicketId);
                    const card = document.getElementById(`card-${deepLinkTicketId}`);
                    const cb = document.getElementById(`check-${deepLinkTicketId}`);
                    if (card) card.classList.add('selected');
                    if (cb) cb.checked = true;
                }
            } else if (deepLinkTaskId) {
                if (taskById.has(deepLinkTaskId)) {
                    selectedTaskIds.add(deepLinkTaskId);
                    orderedRouteKeys.push('task:' + deepLinkTaskId);
                    const card = document.getElementById(`task-card-${deepLinkTaskId}`);
                    const cb = document.getElementById(`task-check-${deepLinkTaskId}`);
                    if (card) card.classList.add('selected');
                    if (cb) cb.checked = true;
                }
            }

            document.getElementById('selectedCount').innerText = selectedIds.size + selectedTaskIds.size;
            saveSelectionState();
            openRecommendPanel();

            if (deepLinkTicketId && !ticketById.has(deepLinkTicketId)) {
                const sEl = document.getElementById('routeSummary');
                if (sEl) sEl.textContent = `Ticket #${deepLinkTicketId} not in latest export yet (cron runs every 15 min).`;
            } else if (deepLinkTaskId && !taskById.has(deepLinkTaskId)) {
                const sEl = document.getElementById('routeSummary');
                if (sEl) sEl.textContent = `Task #${deepLinkTaskId} not in latest export yet (cron runs every 16 min).`;
            }
            return true;
        }

        function deepLinkFocusIfAny() {
            if (deepLinkTicketId && ticketById.has(deepLinkTicketId)) {
                focusRecommendedStop('ticket', deepLinkTicketId);
            } else if (deepLinkTaskId && taskById.has(deepLinkTaskId)) {
                focusRecommendedStop('task', deepLinkTaskId);
            }
        }

        loadPopupTransparency();
        loadCustomOrigin();
        loadSuggestPrefs();
        if (!applyDeepLinkSelection()) {
            restoreSelectionState();
        }
        initRecommendDrag();

        function initMap() {
            loadFilters();
            
            const defaultDate = new Date();
            defaultDate.setDate(defaultDate.getDate() - 30);
            const dateInput = document.getElementById('dateFilterValue');
            if (dateInput && !dateInput.value) {
                dateInput.value = defaultDate.toISOString().split('T')[0];
            }
            const dateCheckbox = document.getElementById('dateFilterEnabled');
            if (dateCheckbox) {
                dateCheckbox.addEventListener('change', function() {
                    dateInput.disabled = !this.checked;
                });
            }

            const taskDateInput = document.getElementById('taskDateFilterValue');
            if (taskDateInput && !taskDateInput.value) {
                taskDateInput.value = defaultDate.toISOString().split('T')[0];
            }
            const taskDateCheckbox = document.getElementById('taskDateFilterEnabled');
            if (taskDateCheckbox) {
                taskDateCheckbox.addEventListener('change', function() {
                    taskDateInput.disabled = !this.checked;
                });
            }

            map = new google.maps.Map(document.getElementById("map"), { 
                zoom: 11, center: { lat: WORK_DEFAULT.lat, lng: WORK_DEFAULT.lng }, mapTypeId: 'roadmap',
                styles: [{ featureType: "poi", elementType: "labels", stylers: [{ visibility: "off" }] }]
            });
            const bounds = new google.maps.LatLngBounds();
            const markerArray = [];

            const usedPositions = {};
            function offsetPosition(lat, lng) {
                const key = lat.toFixed(6) + ',' + lng.toFixed(6);
                if (!usedPositions[key]) { usedPositions[key] = 0; }
                const count = usedPositions[key]++;
                if (count === 0) return { lat, lng };
                const angle = (count * 137.5) * Math.PI / 180;
                const radius = 0.0002 * Math.ceil(count / 6);
                return { lat: lat + radius * Math.cos(angle), lng: lng + radius * Math.sin(angle) };
            }
            
            tickets.forEach(t => {
                const pos = offsetPosition(parseFloat(t.lat), parseFloat(t.lng));
                const cfg = typeConfig[t.type_label] || typeConfig['default'];
                const baseUrl = (t.ui_url || '').replace(/\/$/, '');
                const cleanPhone = (t.customer_phone || '').replace(/[^0-9+]/g, '');
                
                const dateObj = t.created_at ? new Date(t.created_at) : null;
                const now = new Date();
                const daysDiff = dateObj ? Math.floor((now - dateObj) / (1000 * 60 * 60 * 24)) : 0;
                const monthsDiff = dateObj ? (now.getFullYear() - dateObj.getFullYear()) * 12 + (now.getMonth() - dateObj.getMonth()) : 0;
                
                let formattedDate = 'N/A';
                if (dateObj) {
                    if (monthsDiff >= 12) {
                        formattedDate = dateObj.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: '2-digit' });
                    } else if (daysDiff > 5) {
                        formattedDate = dateObj.toLocaleDateString('en-GB', { day: '2-digit', month: 'short' });
                    } else {
                        formattedDate = dateObj.toLocaleDateString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' });
                    }
                }

                const safeBaseUrl = escapeHtml(baseUrl);
                const safeTicketId = encodeURIComponent(t.ticket_id);
                const safeCustId = encodeURIComponent(t.customer_id);
                const phoneHtml = (t.customer_phone && t.customer_phone !== 'N/A') 
                    ? `<div class="flex items-center text-slate-900 mt-1">
                         <span class="material-icons text-[14px] mr-1 text-emerald-600">phone</span>
                         <a href="tel:${escapeHtml(cleanPhone)}" class="text-xs font-black underline hover:text-blue-600">${escapeHtml(t.customer_phone)}</a>
                       </div>`
                    : '';

                const marker = new google.maps.Marker({
                    position: pos, map: map,
                    label: { fontFamily: 'Material Icons', text: cfg.icon, color: 'white', fontSize: '14px' },
                    icon: { 
                        path: "M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z", 
                        fillColor: cfg.color, fillOpacity: 1, strokeWeight: 1, strokeColor: '#ffffff', scale: 1.8, labelOrigin: new google.maps.Point(12, 9) 
                    }
                });

                const info = new google.maps.InfoWindow({ content: `
                    <div class="p-2 min-w-[240px] font-sans">
                        <div class="flex justify-between items-center mb-1">
                            <div>${priorityBadgeHtml(t.priority)}</div>
                            <div class="text-[9px] text-slate-600 font-bold italic uppercase">${escapeHtml(formattedDate)}</div>
                        </div>
                        <a href="${safeBaseUrl}/admin/tickets/opened--view?id=${safeTicketId}" target="_blank" class="text-base font-bold text-blue-600 hover:underline block mb-0.5">${escapeHtml(t.subject)}</a>
                        <a href="${safeBaseUrl}/admin/customers/view?id=${safeCustId}" target="_blank" class="text-sm font-black text-slate-900 hover:underline block mb-2">${escapeHtml(t.customer_name)}</a>
                        <div class="space-y-1.5 mb-3">
                            <div class="text-[11px] text-slate-600"><b>Agent:</b> ${escapeHtml(t.assigned_to || 'Unassigned')}</div>
                            <div class="text-xs text-slate-800"><b>Address:</b> ${escapeHtml(t.service_address)}</div>
                            ${phoneHtml}
                        </div>
                        <button onclick="toggleHighlight('${escapeHtml(t.ticket_id)}')" class="w-full text-[10px] bg-blue-600 text-white font-black py-2 rounded uppercase shadow-sm hover:bg-blue-700">
                            Select for Dispatch
                        </button>
                    </div>` 
                });

                marker.addListener("click", () => {
                    closeAllInfoWindows();
                    info.open(map, marker);
                    scrollSidebarTo(t.ticket_id);
                });

                markers[t.ticket_id] = { marker, pos, ticket: t, infoWindow: info };
                markerArray.push(marker);
                bounds.extend(pos);
            });

            // --- TASK MARKERS ---
            tasks.forEach(tk => {
                const pos = offsetPosition(parseFloat(tk.lat), parseFloat(tk.lng));
                const baseUrl = (tk.ui_url || '').replace(/\/$/, '');
                const cleanPhone = (tk.customer_phone || '').replace(/[^0-9+]/g, '');
                const pcfg = projectConfig[tk.project] || projectConfig['default'];
                
                const schedDate = (tk.last_status_changed || tk.created_at) ? new Date(tk.last_status_changed || tk.created_at).toLocaleDateString('en-GB', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }) : 'No Date';
                
                const safeBaseUrl = escapeHtml(baseUrl);
                const safeTaskId = encodeURIComponent(tk.task_id);
                const phoneHtml = (tk.customer_phone && tk.customer_phone !== 'N/A') 
                    ? `<div class="flex items-center text-slate-900 mt-1">
                         <span class="material-icons text-[14px] mr-1 text-emerald-600">phone</span>
                         <a href="tel:${escapeHtml(cleanPhone)}" class="text-xs font-black underline hover:text-blue-600">${escapeHtml(tk.customer_phone)}</a>
                       </div>`
                    : '';

                const customerHtml = tk.related_customer_id 
                    ? `<a href="${safeBaseUrl}/admin/customers/view?id=${encodeURIComponent(tk.related_customer_id)}" target="_blank" class="text-sm font-black text-slate-900 hover:underline block mb-2">${escapeHtml(tk.customer_name)}</a>`
                    : '<span class="text-sm text-slate-400 block mb-2">No linked customer</span>';

                const marker = new google.maps.Marker({
                    position: pos, map: map,
                    label: { fontFamily: 'Material Icons', text: pcfg.icon, color: 'white', fontSize: '14px' },
                    icon: { 
                        path: "M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z", 
                        fillColor: pcfg.color, fillOpacity: 1, strokeWeight: 2, strokeColor: '#ffffff', scale: 1.8, labelOrigin: new google.maps.Point(12, 9) 
                    }
                });

                const info = new google.maps.InfoWindow({ content: `
                    <div class="p-2 min-w-[240px] font-sans">
                        <div class="flex justify-between items-center mb-1">
                            <div class="flex items-center gap-1">${priorityBadgeHtml(tk.priority)} <span class="text-[9px] font-black uppercase" style="color:${escapeHtml(pcfg.color)}">${escapeHtml(tk.project)}</span></div>
                            <div class="text-[9px] text-slate-600 font-bold italic uppercase">${escapeHtml(schedDate)}</div>
                        </div>
                        <a href="${safeBaseUrl}/admin/scheduling/tasks--view?id=${safeTaskId}" target="_blank" class="text-base font-bold text-amber-700 hover:underline block mb-0.5">${escapeHtml(tk.title)}</a>
                        ${customerHtml}
                        <div class="space-y-1.5 mb-3">
                            <div class="text-[11px] text-slate-600"><b>Assignee:</b> ${escapeHtml(tk.assignee || 'Unassigned')}</div>
                            <div class="text-xs text-slate-800"><b>Address:</b> ${escapeHtml(tk.address)}</div>
                            ${phoneHtml}
                        </div>
                        <button onclick="toggleTaskHighlight('${escapeHtml(tk.task_id)}')" class="w-full text-[10px] text-white font-black py-2 rounded uppercase shadow-sm" style="background:${escapeHtml(pcfg.color)}">
                            Select for Dispatch
                        </button>
                    </div>` 
                });

                marker.addListener("click", () => {
                    closeAllInfoWindows();
                    info.open(map, marker);
                    scrollTaskSidebarTo(tk.task_id);
                });

                taskMarkers[tk.task_id] = { marker, pos, task: tk, infoWindow: info };
                markerArray.push(marker);
                bounds.extend(pos);
            });

            if (typeof markerClusterer !== 'undefined' && markerClusterer.MarkerClusterer) {
                markerCluster = new markerClusterer.MarkerClusterer({ 
                    map, 
                    markers: markerArray,
                    renderer: {
                        render: ({ count, position }) => {
                            return new google.maps.Marker({
                                position,
                                icon: {
                                    url: `data:image/svg+xml;charset=UTF-8,${encodeURIComponent(`
                                        <svg xmlns="http://www.w3.org/2000/svg" width="50" height="50">
                                            <circle cx="25" cy="25" r="22" fill="#3b82f6" stroke="white" stroke-width="3"/>
                                            <text x="25" y="32" text-anchor="middle" fill="white" font-family="Arial" font-size="16" font-weight="bold">${count}</text>
                                        </svg>
                                    `)}`,
                                    scaledSize: new google.maps.Size(50, 50)
                                },
                                label: undefined,
                                zIndex: Number(google.maps.Marker.MAX_ZINDEX) + count
                            });
                        }
                    }
                });
            }
            
            if (tickets.length && !deepLinkTicketId && !deepLinkTaskId) map.fitBounds(bounds);
            loadCustomOrigin();
            restoreSelectionState();
            applyFilters();
            applySorting();
            applyTaskSorting();
            deepLinkFocusIfAny();
        }

        function saveFilters() {
            const getUnchecked = (cls) => Array.from(document.querySelectorAll('.' + cls + ':not(:checked)')).map(cb => cb.value);
            const preferences = {
                filterVersion: 2,
                uncheckedAgents: getUnchecked('agent-checkbox'),
                uncheckedStatuses: getUnchecked('status-checkbox'),
                uncheckedTypes: getUnchecked('type-checkbox'),
                uncheckedPriorities: getUnchecked('priority-checkbox'),
                noAddressOnly: document.getElementById('noAddressOnlyToggle').checked,
                sortBy: document.getElementById('sortBy') ? document.getElementById('sortBy').value : 'priority',
                dateFilterEnabled: document.getElementById('dateFilterEnabled').checked,
                dateFilterValue: document.getElementById('dateFilterValue').value,
                uncheckedRouters: getUnchecked('router-checkbox'),
                uncheckedTaskAssignees: getUnchecked('task-assignee-checkbox'),
                uncheckedTaskPriorities: getUnchecked('task-priority-checkbox'),
                uncheckedTaskProjects: getUnchecked('task-project-checkbox'),
                uncheckedTaskLocations: getUnchecked('task-location-checkbox'),
                taskSortBy: document.getElementById('taskSortBy') ? document.getElementById('taskSortBy').value : 'priority',
                taskDateFilterEnabled: document.getElementById('taskDateFilterEnabled').checked,
                taskDateFilterValue: document.getElementById('taskDateFilterValue').value,
                showTickets: document.getElementById('showTicketsToggle').checked,
                showTasks: document.getElementById('showTasksToggle').checked
            };
            localStorage.setItem('ticketMapFilters', JSON.stringify(preferences));
        }

        function resetAllFilters() {
            localStorage.removeItem('ticketMapFilters');
            document.querySelectorAll('.filter-cb, .task-filter-cb').forEach(cb => { cb.checked = true; });
            document.getElementById('tSearch').value = '';
            document.getElementById('taskSearch').value = '';
            document.getElementById('routerSearch').value = '';
            filterRouterList();
            document.getElementById('noAddressOnlyToggle').checked = false;
            document.getElementById('showTicketsToggle').checked = true;
            document.getElementById('showTasksToggle').checked = true;
            const dateCb = document.getElementById('dateFilterEnabled');
            const dateVal = document.getElementById('dateFilterValue');
            if (dateCb && dateVal) { dateCb.checked = false; dateVal.disabled = true; }
            const taskDateCb = document.getElementById('taskDateFilterEnabled');
            const taskDateVal = document.getElementById('taskDateFilterValue');
            if (taskDateCb && taskDateVal) { taskDateCb.checked = false; taskDateVal.disabled = true; }
            if (document.getElementById('sortBy')) document.getElementById('sortBy').value = 'priority';
            if (document.getElementById('taskSortBy')) document.getElementById('taskSortBy').value = 'priority';
            applySorting();
            applyTaskSorting();
            applyFilters();
        }

        function loadFilters() {
            const saved = localStorage.getItem('ticketMapFilters');
            if (!saved) return;
            let prefs;
            try {
                prefs = JSON.parse(saved);
            } catch (e) {
                localStorage.removeItem('ticketMapFilters');
                return;
            }
            if (!prefs || typeof prefs !== 'object') return;

            if (prefs.filterVersion === 2) {
                const setUncheckedBoxes = (cls, uncheckedValues) => {
                    if (!Array.isArray(uncheckedValues)) return;
                    document.querySelectorAll('.' + cls).forEach(cb => {
                        cb.checked = !uncheckedValues.includes(cb.value);
                    });
                };

                setUncheckedBoxes('agent-checkbox', prefs.uncheckedAgents);
                setUncheckedBoxes('status-checkbox', prefs.uncheckedStatuses);
                setUncheckedBoxes('type-checkbox', prefs.uncheckedTypes);
                setUncheckedBoxes('priority-checkbox', prefs.uncheckedPriorities);
                setUncheckedBoxes('router-checkbox', prefs.uncheckedRouters);

                setUncheckedBoxes('task-assignee-checkbox', prefs.uncheckedTaskAssignees);
                setUncheckedBoxes('task-priority-checkbox', prefs.uncheckedTaskPriorities);
                setUncheckedBoxes('task-project-checkbox', prefs.uncheckedTaskProjects);
                setUncheckedBoxes('task-location-checkbox', prefs.uncheckedTaskLocations);
            }

            if (prefs.noAddressOnly !== undefined) {
                document.getElementById('noAddressOnlyToggle').checked = prefs.noAddressOnly;
            }
            if (prefs.sortBy && document.getElementById('sortBy')) {
                document.getElementById('sortBy').value = prefs.sortBy;
            }
            if (prefs.dateFilterEnabled !== undefined) {
                document.getElementById('dateFilterEnabled').checked = prefs.dateFilterEnabled;
            }
            if (prefs.dateFilterValue) {
                document.getElementById('dateFilterValue').value = prefs.dateFilterValue;
            }
            const dateCheckbox = document.getElementById('dateFilterEnabled');
            const dateInput = document.getElementById('dateFilterValue');
            if (dateCheckbox && dateInput) {
                dateInput.disabled = !dateCheckbox.checked;
            }
            if (prefs.taskSortBy && document.getElementById('taskSortBy')) {
                document.getElementById('taskSortBy').value = prefs.taskSortBy;
            }
            if (prefs.taskDateFilterEnabled !== undefined) {
                document.getElementById('taskDateFilterEnabled').checked = prefs.taskDateFilterEnabled;
            }
            if (prefs.taskDateFilterValue) {
                document.getElementById('taskDateFilterValue').value = prefs.taskDateFilterValue;
            }
            const taskDateCheckbox = document.getElementById('taskDateFilterEnabled');
            const taskDateInput = document.getElementById('taskDateFilterValue');
            if (taskDateCheckbox && taskDateInput) {
                taskDateInput.disabled = !taskDateCheckbox.checked;
            }
            if (prefs.showTickets !== undefined) {
                document.getElementById('showTicketsToggle').checked = prefs.showTickets;
            }
            if (prefs.showTasks !== undefined) {
                document.getElementById('showTasksToggle').checked = prefs.showTasks;
            }
        }

        function searchMapLocation() {
            const input = document.getElementById('mapSearchInput').value;
            if (!input) return;
            const coordsRegex = /^(-?\d+(\.\d+)?),\s*(-?\d+(\.\d+)?)$/;
            const match = input.match(coordsRegex);
            if (match) {
                placeSearchMarker({ lat: parseFloat(match[1]), lng: parseFloat(match[3]) });
            } else {
                const geocoder = new google.maps.Geocoder();
                geocoder.geocode({ address: input, region: <?php echo json_encode($geocodeRegion ?? 'nz'); ?> }, (results, status) => {
                    if (status === "OK" && results.length > 0) {
                        placeSearchMarker(results[0].geometry.location);
                    } else {
                        console.error('Geocode failed:', status);
                        alert('Address not found: ' + status);
                    }
                });
            }
        }

        function placeSearchMarker(location) {
            if (searchMarker) searchMarker.setMap(null);
            map.panTo(location); map.setZoom(17);
            searchMarker = new google.maps.Marker({ position: location, map: map, animation: google.maps.Animation.DROP });
        }

        function toggleHighlight(id) {
            id = String(id);
            const card = document.getElementById(`card-${id}`);
            const checkbox = document.getElementById(`check-${id}`);
            const m = markers[id];
            let added = false;
            if (selectedIds.has(id)) {
                selectedIds.delete(id);
                removeFromOrderedRoute('ticket', id);
                stopAddedDeltas.delete('ticket:' + id);
                if(card) card.classList.remove('selected');
                if(checkbox) checkbox.checked = false;
                if(m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#ffffff', strokeWeight: 1 } });
            } else {
                selectedIds.add(id);
                insertStopAtBestPosition('ticket', id);
                added = true;
                pendingAddedStopKey = 'ticket:' + id;
                if(card) card.classList.add('selected');
                if(checkbox) checkbox.checked = true;
                if(m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#3b82f6', strokeWeight: 4 } });
            }
            document.getElementById('selectedCount').innerText = selectedIds.size + selectedTaskIds.size;
            saveSelectionState();
            if (added && document.getElementById('recommendPanel').classList.contains('hidden')) {
                openRecommendPanel();
            } else {
                scheduleRecalcSuggestions();
            }
        }

        function applyFilters() {
            const search = document.getElementById('tSearch').value.toLowerCase();
            const selRouters = Array.from(document.querySelectorAll('.router-checkbox:checked')).map(cb => cb.value);
            const allRouters = document.querySelectorAll('.router-checkbox').length;
            const routerFilterActive = selRouters.length < allRouters;
            const selAgents = Array.from(document.querySelectorAll('.agent-checkbox:checked')).map(cb => cb.value);
            const selStatuses = Array.from(document.querySelectorAll('.status-checkbox:checked')).map(cb => cb.value);
            const selTypes = Array.from(document.querySelectorAll('.type-checkbox:checked')).map(cb => cb.value);
            const selPriorities = Array.from(document.querySelectorAll('.priority-checkbox:checked')).map(cb => cb.value);
            const noAddressToggle = document.getElementById('noAddressOnlyToggle').checked;
            const showTickets = document.getElementById('showTicketsToggle').checked;
            const showTasks = document.getElementById('showTasksToggle').checked;
            
            const dateFilterEnabled = document.getElementById('dateFilterEnabled').checked;
            const dateFilterValue = document.getElementById('dateFilterValue').value;
            let filterDate = null;
            if (dateFilterEnabled && dateFilterValue) {
                filterDate = new Date(dateFilterValue);
                filterDate.setHours(0, 0, 0, 0);
            }
            
            let visibleMarkers = 0;
            let noAddressCount = 0;

            document.querySelectorAll('.ticket-card').forEach(card => {
                const ticketId = card.id.replace('card-', '');
                const m = markers[ticketId];
                const hasAddr = card.dataset.hasAddress === '1';
                
                let passesFilters = selAgents.includes(card.dataset.agent) && selStatuses.includes(card.dataset.status) && 
                              selTypes.includes(card.dataset.type) && selPriorities.includes(card.dataset.priority) &&
                              card.innerText.toLowerCase().includes(search);
                
                if (passesFilters && routerFilterActive) {
                    const cardRouter = card.dataset.router || '';
                    if (!selRouters.includes(cardRouter)) passesFilters = false;
                }
                
                if (passesFilters && dateFilterEnabled && filterDate && m && m.ticket.created_at) {
                    const ticketDate = new Date(m.ticket.created_at);
                    ticketDate.setHours(0, 0, 0, 0);
                    if (ticketDate < filterDate) passesFilters = false;
                }

                if (passesFilters && !hasAddr) noAddressCount++;

                let visible = false;
                if (passesFilters) {
                    if (hasAddr && showTickets) visible = true;
                    if (!hasAddr && noAddressToggle) visible = true;
                }

                card.style.display = visible ? 'block' : 'none';
                if(m) {
                    m.marker.setVisible(visible);
                    m.marker.setMap(visible ? map : null);
                }
                
                if (visible && hasAddr) visibleMarkers++;
            });

            Object.values(taskMarkers).forEach(m => {
                if (!showTasks && !noAddressToggle) {
                    m.marker.setVisible(false);
                    m.marker.setMap(null);
                }
            });

            applyTaskFiltersInternal(showTasks, noAddressToggle);

            document.querySelectorAll('.task-card').forEach(card => {
                const hasAddr = card.dataset.hasAddress === '1';
                if (!hasAddr && card.style.display !== 'none') noAddressCount++;
            });
            Object.values(taskMarkers).forEach(m => {
                if (m.marker.getVisible()) visibleMarkers++;
            });

            rebuildCluster();

            document.getElementById('headerMarkerCount').innerText = visibleMarkers;
            document.getElementById('headerNoAddressCount').innerText = noAddressCount;
            
            updateFilterCounts();
            saveFilters();
            scheduleRecalcSuggestions();
        }

        function updateVisibleCounts() {
            let visibleMarkers = 0;
            let noAddressCount = 0;
            Object.values(markers).forEach(m => {
                if (m.marker.getVisible()) visibleMarkers++;
            });
            Object.values(taskMarkers).forEach(m => {
                if (m.marker.getVisible()) visibleMarkers++;
            });
            document.querySelectorAll('.ticket-card').forEach(card => {
                if (card.dataset.hasAddress !== '1' && card.style.display !== 'none') noAddressCount++;
            });
            document.querySelectorAll('.task-card').forEach(card => {
                if (card.dataset.hasAddress !== '1' && card.style.display !== 'none') noAddressCount++;
            });
            document.getElementById('headerMarkerCount').innerText = visibleMarkers;
            document.getElementById('headerNoAddressCount').innerText = noAddressCount;
        }

        function scrollSidebarTo(id) {
            const card = document.getElementById(`card-${id}`);
            if (card) {
                if (activeLayer !== 'tickets') switchLayer('tickets');
                card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                card.classList.add('flash-highlight');
                setTimeout(() => card.classList.remove('flash-highlight'), 1500);
            }
        }

        function handleSidebarCardClick(id, event) {
            const m = markers[id];
            if (m) { map.panTo(m.pos); map.setZoom(16); closeAllInfoWindows(); m.infoWindow.open(map, m.marker); }
        }

        function clearSelections() {
            selectedIds.forEach(id => {
                const card = document.getElementById(`card-${id}`);
                const cb = document.getElementById(`check-${id}`);
                const m = markers[id];
                if (card) card.classList.remove('selected');
                if (cb) cb.checked = false;
                if (m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#ffffff', strokeWeight: 1 } });
            });
            selectedTaskIds.forEach(id => {
                const card = document.getElementById(`task-card-${id}`);
                const cb = document.getElementById(`task-check-${id}`);
                const m = taskMarkers[id];
                if (card) card.classList.remove('selected');
                if (cb) cb.checked = false;
                if (m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#ffffff', strokeWeight: 2 } });
            });
            selectedIds.clear();
            selectedTaskIds.clear();
            orderedRouteKeys = [];
            stopAddedDeltas.clear();
            lastRouteMetrics = null;
            pendingAddedStopKey = null;
            document.getElementById('selectedCount').innerText = '0';
            saveSelectionState();
            scheduleRecalcSuggestions();
        }

        function closeAllInfoWindows() { Object.values(markers).forEach(m => m.infoWindow.close()); Object.values(taskMarkers).forEach(m => m.infoWindow.close()); }

        function toggleGroup(cls) {
            const cbs = document.querySelectorAll('.' + cls);
            const allChecked = Array.from(cbs).every(c => c.checked);
            cbs.forEach(c => c.checked = !allChecked);
            if (cls.startsWith('task-')) {
                applyTaskFilters();
            } else {
                applyFilters();
            }
        }

        function filterRouterList() {
            const search = document.getElementById('routerSearch').value.toLowerCase();
            document.querySelectorAll('.router-option').forEach(label => {
                const text = label.textContent.toLowerCase();
                label.style.display = text.includes(search) ? '' : 'none';
            });
        }

        // --- SMART DISPATCH ENGINE ---
        function kmBetween(a, b) {
            const R = 6371.0088;
            const toRad = d => d * Math.PI / 180;
            const dLat = toRad((+b.lat) - (+a.lat));
            const dLng = toRad((+b.lng) - (+a.lng));
            const s = Math.sin(dLat / 2) ** 2 +
                      Math.cos(toRad(+a.lat)) * Math.cos(toRad(+b.lat)) * Math.sin(dLng / 2) ** 2;
            return 2 * R * Math.asin(Math.min(1, Math.sqrt(s)));
        }

        function getDispatchOrigin() {
            return customOrigin || WORK_DEFAULT;
        }

        function loadCustomOrigin() {
            try {
                const raw = localStorage.getItem('dispatchStartOrigin');
                if (raw) {
                    const parsed = JSON.parse(raw);
                    if (parsed && parsed.source === 'custom' && Number.isFinite(+parsed.lat) && Number.isFinite(+parsed.lng)) {
                        customOrigin = { lat: +parsed.lat, lng: +parsed.lng, label: String(parsed.label || 'Custom Start') };
                    }
                }
            } catch (e) {
                customOrigin = null;
            }
            updateOriginUi();
        }

        function loadSuggestPrefs() {
            try {
                const raw = localStorage.getItem('suggestPrefs');
                if (!raw) return;
                const p = JSON.parse(raw);
                if (!p || typeof p !== 'object') return;
                if (typeof p.returnToWork === 'boolean') document.getElementById('returnToWorkToggle').checked = p.returnToWork;
                if (p.farWeight !== undefined) document.getElementById('farWeightSelect').value = String(p.farWeight);
                if (p.maxDetour !== undefined) document.getElementById('recommendMaxDetour').value = String(p.maxDetour);
                if (p.scope !== undefined) document.getElementById('recommendScope').value = String(p.scope);
            } catch (e) {
                localStorage.removeItem('suggestPrefs');
            }
        }

        function saveSuggestPrefs() {
            localStorage.setItem('suggestPrefs', JSON.stringify({
                returnToWork: document.getElementById('returnToWorkToggle').checked,
                farWeight: document.getElementById('farWeightSelect').value,
                maxDetour: document.getElementById('recommendMaxDetour').value,
                scope: document.getElementById('recommendScope').value
            }));
        }

        function updateOriginUi() {
            const origin = getDispatchOrigin();
            const lbl = document.getElementById('dispatchStartLabel');
            const resetBtn = document.getElementById('resetStartBtn');
            if (lbl) lbl.textContent = `${origin.label} (${(+origin.lat).toFixed(4)}, ${(+origin.lng).toFixed(4)})`;
            if (resetBtn) resetBtn.classList.toggle('hidden', !customOrigin);
        }

        function setCustomOrigin(lat, lng, label) {
            if (!Number.isFinite(+lat) || !Number.isFinite(+lng)) return;
            customOrigin = { lat: +lat, lng: +lng, label: String(label || 'Custom Start') };
            localStorage.setItem('dispatchStartOrigin', JSON.stringify({ ...customOrigin, source: 'custom' }));
            updateOriginUi();
            recalcSuggestions();
        }

        function resetDispatchOrigin() {
            customOrigin = null;
            localStorage.removeItem('dispatchStartOrigin');
            updateOriginUi();
            recalcSuggestions();
        }

        function toggleStartEditor() {
            const row = document.getElementById('startEditorRow');
            if (row) row.classList.toggle('hidden');
        }

        function cancelPickOriginMode() {
            if (pickOriginListener) {
                google.maps.event.removeListener(pickOriginListener);
                pickOriginListener = null;
            }
            if (map) map.setOptions({ draggableCursor: null });
            const btn = document.getElementById('pickOriginBtn');
            if (btn) {
                btn.textContent = 'Pick on map';
                btn.classList.remove('bg-emerald-600', 'text-white');
                btn.classList.add('text-emerald-700');
            }
        }

        function togglePickOriginMode() {
            if (!map) return;
            if (pickOriginListener) {
                cancelPickOriginMode();
                return;
            }
            const btn = document.getElementById('pickOriginBtn');
            if (btn) {
                btn.textContent = 'Click map...';
                btn.classList.remove('text-emerald-700');
                btn.classList.add('bg-emerald-600', 'text-white');
            }
            map.setOptions({ draggableCursor: 'crosshair' });
            pickOriginListener = map.addListener('click', (e) => {
                setCustomOrigin(e.latLng.lat(), e.latLng.lng(), 'Map Pin');
                cancelPickOriginMode();
            });
        }

        function useSearchAsOrigin() {
            if (!searchMarker) {
                alert('Search for an address or coordinates in the top map search bar first.');
                return;
            }
            const pos = searchMarker.getPosition();
            const q = document.getElementById('mapSearchInput').value.trim() || 'Search Pin';
            setCustomOrigin(pos.lat(), pos.lng(), q);
        }

        function applyCustomStart() {
            const input = document.getElementById('customStartInput').value.trim();
            if (!input) return;
            const m = input.match(/^(-?\d+(?:\.\d+)?)\s*,\s*(-?\d+(?:\.\d+)?)$/);
            if (m) {
                setCustomOrigin(parseFloat(m[1]), parseFloat(m[2]), 'Custom');
                document.getElementById('startEditorRow').classList.add('hidden');
                return;
            }
            const geocoder = new google.maps.Geocoder();
            geocoder.geocode({ address: input, region: <?php echo json_encode($geocodeRegion ?? 'nz'); ?> }, (results, status) => {
                if (status === 'OK' && results.length > 0) {
                    const loc = results[0].geometry.location;
                    setCustomOrigin(loc.lat(), loc.lng(), input);
                    document.getElementById('startEditorRow').classList.add('hidden');
                } else {
                    alert('Could not geocode start location: ' + status);
                }
            });
        }

        function orderStopsFrom(origin, stops, roundTrip) {
            const rem = stops.slice();
            const ordered = [];
            let cur = origin;

            while (rem.length > 0) {
                let bi = 0, bd = Infinity;
                for (let i = 0; i < rem.length; i++) {
                    const d = kmBetween(cur, rem[i]);
                    if (d < bd) { bd = d; bi = i; }
                }
                const next = rem.splice(bi, 1)[0];
                ordered.push(next);
                cur = next;
            }

            if (ordered.length >= 3) {
                let improved = true, iter = 0;
                while (improved && iter < 50) {
                    improved = false;
                    iter++;
                    for (let i = 0; i < ordered.length - 1; i++) {
                        const prev = i === 0 ? origin : ordered[i - 1];
                        for (let j = i + 1; j < ordered.length; j++) {
                            const hasNext = j < ordered.length - 1 || roundTrip;
                            const next = j < ordered.length - 1 ? ordered[j + 1] : origin;
                            const before = kmBetween(prev, ordered[i]) + (hasNext ? kmBetween(ordered[j], next) : 0);
                            const after = kmBetween(prev, ordered[j]) + (hasNext ? kmBetween(ordered[i], next) : 0);
                            if (after + 1e-6 < before) {
                                const seg = ordered.slice(i, j + 1).reverse();
                                ordered.splice(i, j - i + 1, ...seg);
                                improved = true;
                            }
                        }
                    }
                }
            }

            let oneWayKm = 0;
            let p = origin;
            ordered.forEach(s => { oneWayKm += kmBetween(p, s); p = s; });
            const returnKm = ordered.length ? kmBetween(p, origin) : 0;
            return { orderedStops: ordered, totalOneWayKm: oneWayKm, totalRoundTripKm: oneWayKm + returnKm };
        }

        function removeFromOrderedRoute(kind, id) {
            const key = `${kind}:${id}`;
            orderedRouteKeys = orderedRouteKeys.filter(k => k !== key);
        }

        function insertStopAtBestPosition(kind, id) {
            const key = `${kind}:${id}`;
            if (orderedRouteKeys.includes(key)) return;

            const newObj = kind === 'ticket' ? ticketById.get(String(id)) : taskById.get(String(id));
            if (!hasRealLoc(newObj)) {
                orderedRouteKeys.push(key);
                return;
            }

            const origin = getDispatchOrigin();
            const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
            const validIndices = [];
            const validCoords = [];

            orderedRouteKeys.forEach((k, idx) => {
                const [kKind, kId] = k.split(':');
                const obj = kKind === 'ticket' ? ticketById.get(kId) : taskById.get(kId);
                if (hasRealLoc(obj)) {
                    validIndices.push(idx);
                    validCoords.push({ lat: +obj.lat, lng: +obj.lng });
                }
            });

            if (validCoords.length === 0) {
                orderedRouteKeys.push(key);
                return;
            }

            const newCoord = { lat: +newObj.lat, lng: +newObj.lng };
            let bestSlot = validCoords.length;
            let bestCost = Infinity;

            for (let slot = 0; slot <= validCoords.length; slot++) {
                const prev = slot === 0 ? origin : validCoords[slot - 1];
                let cost;
                if (slot === validCoords.length) {
                    cost = roundTrip
                        ? kmBetween(prev, newCoord) + kmBetween(newCoord, origin) - kmBetween(prev, origin)
                        : kmBetween(prev, newCoord);
                } else {
                    const next = validCoords[slot];
                    cost = kmBetween(prev, newCoord) + kmBetween(newCoord, next) - kmBetween(prev, next);
                }
                if (cost < bestCost) {
                    bestCost = cost;
                    bestSlot = slot;
                }
            }

            if (bestSlot >= validIndices.length) {
                orderedRouteKeys.push(key);
            } else {
                orderedRouteKeys.splice(validIndices[bestSlot], 0, key);
            }
        }

        function measureRouteKm(origin, orderedStops) {
            let oneWayKm = 0;
            let p = origin;
            orderedStops.forEach(s => { oneWayKm += kmBetween(p, s); p = s; });
            const returnKm = orderedStops.length ? kmBetween(p, origin) : 0;
            return { totalOneWayKm: oneWayKm, totalRoundTripKm: oneWayKm + returnKm };
        }

        function optimizeCurrentOrder() {
            const origin = getDispatchOrigin();
            const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
            const { valid } = getSelectedStopsForRoute();
            if (valid.length < 2) return;
            const { orderedStops } = orderStopsFrom(origin, valid, roundTrip);
            const newOrder = orderedStops.map(s => `${s.kind}:${s.id}`);
            orderedRouteKeys.forEach(k => {
                if (!newOrder.includes(k)) newOrder.push(k);
            });
            orderedRouteKeys = newOrder;
            stopAddedDeltas.clear();
            saveSelectionState();
            recalcSuggestions();
        }

        function getSelectedStopsForRoute() {
            const valid = [];
            let skippedNoAddr = 0;

            orderedRouteKeys.forEach(key => {
                const [kind, id] = key.split(':');
                if (kind === 'ticket') {
                    const t = ticketById.get(id);
                    if (!t) return;
                    if (!hasRealLoc(t)) { skippedNoAddr++; return; }
                    valid.push({ kind: 'ticket', id, lat: +t.lat, lng: +t.lng, name: `#${t.ticket_id} ${t.customer_name}` });
                } else {
                    const tk = taskById.get(id);
                    if (!tk) return;
                    if (!hasRealLoc(tk)) { skippedNoAddr++; return; }
                    valid.push({ kind: 'task', id, lat: +tk.lat, lng: +tk.lng, name: `#T${tk.task_id} ${tk.title}` });
                }
            });

            return { valid, skippedNoAddr };
        }

        function clearRouteOverlays() {
            if (routePolyline) { routePolyline.setMap(null); routePolyline = null; }
            if (routeReturnPolyline) { routeReturnPolyline.setMap(null); routeReturnPolyline = null; }
            if (workMarker) { workMarker.setMap(null); workMarker = null; }
        }

        function drawRouteOverlays(origin, orderedStops, roundTrip, roadPath = null) {
            clearRouteOverlays();
            if (!map) return;

            workMarker = new google.maps.Marker({
                position: { lat: +origin.lat, lng: +origin.lng },
                map: map,
                title: origin.label,
                label: { fontFamily: 'Material Icons', text: 'home', color: 'white', fontSize: '14px' },
                icon: {
                    path: "M12 2C8.13 2 5 5.13 5 9c0 5.25 7 13 7 13s7-7.75 7-13c0-3.87-3.13-7-7-7z",
                    fillColor: '#0f172a', fillOpacity: 1, strokeWeight: 2, strokeColor: '#f59e0b', scale: 1.8, labelOrigin: new google.maps.Point(12, 9)
                },
                zIndex: 9999
            });

            if (orderedStops.length === 0) return;

            const path = (Array.isArray(roadPath) && roadPath.length > 1)
                ? roadPath
                : [{ lat: +origin.lat, lng: +origin.lng }, ...orderedStops.map(s => ({ lat: +s.lat, lng: +s.lng }))];

            routePolyline = new google.maps.Polyline({
                path: path,
                geodesic: true,
                clickable: false,
                strokeColor: '#2563eb',
                strokeOpacity: 0.85,
                strokeWeight: 4,
                map: map
            });

            if (roundTrip && !(Array.isArray(roadPath) && roadPath.length > 1)) {
                const last = orderedStops[orderedStops.length - 1];
                routeReturnPolyline = new google.maps.Polyline({
                    path: [{ lat: +last.lat, lng: +last.lng }, { lat: +origin.lat, lng: +origin.lng }],
                    geodesic: true,
                    clickable: false,
                    strokeColor: '#64748b',
                    strokeOpacity: 0,
                    icons: [{ icon: { path: 'M 0,-1 0,1', strokeOpacity: 0.65, scale: 3 }, offset: '0', repeat: '16px' }],
                    map: map
                });
            }
        }

        function formatDurationSec(sec) {
            const totalMin = Math.round(Math.max(0, sec) / 60);
            const h = Math.floor(totalMin / 60);
            const m = totalMin % 60;
            return h > 0 ? `${h} hr ${m} min` : `${m} min`;
        }

        function removeSelectedStop(kind, id) {
            id = String(id);
            stopAddedDeltas.delete(`${kind}:${id}`);
            if (kind === 'ticket') {
                if (selectedIds.has(id)) toggleHighlight(id);
            } else {
                if (selectedTaskIds.has(id)) toggleTaskHighlight(id);
            }
        }

        function renderSelectedStopsList(orderedStops) {
            const sec = document.getElementById('selectedRouteSection');
            const list = document.getElementById('selectedRouteList');
            if (!sec || !list) return;

            if (orderedStops.length === 0) {
                sec.classList.add('hidden');
                list.innerHTML = '';
                return;
            }

            sec.classList.remove('hidden');
            list.innerHTML = orderedStops.map((s, idx) => {
                const key = `${s.kind}:${s.id}`;
                const delta = stopAddedDeltas.get(key);
                let deltaHtml = '';
                if (delta) {
                    const signSec = delta.deltaSec >= 0 ? '+' : '-';
                    const signKm = delta.deltaM >= 0 ? '+' : '-';
                    const kmText = (Math.abs(delta.deltaM) / 1000).toFixed(1);
                    deltaHtml = `<span class="text-[9px] font-bold bg-indigo-100 text-indigo-800 px-1.5 py-0.5 rounded">${signSec}${formatDurationSec(Math.abs(delta.deltaSec))} / ${signKm}${kmText} km</span>`;
                }
                const obj = s.kind === 'ticket' ? ticketById.get(s.id) : taskById.get(s.id);
                const prioHtml = obj ? priorityBadgeHtml(obj.priority) : '';
                return `
                <div draggable="true" data-stop-key="${escapeHtml(key)}"
                     ondragstart="onStopDragStart(event, '${escapeHtml(key)}')"
                     ondragover="onStopDragOver(event)"
                     ondragleave="onStopDragLeave(event)"
                     ondrop="onStopDrop(event, '${escapeHtml(key)}')"
                     ondragend="onStopDragEnd(event)"
                     class="stop-row flex items-center justify-between gap-2 text-[11px] bg-slate-50 px-2 py-1 rounded border border-slate-200 transition-colors">
                    <div class="min-w-0 flex-1 flex items-center gap-1.5 truncate cursor-pointer" onclick="focusRecommendedStop('${s.kind}', '${escapeHtml(s.id)}')">
                        <span class="material-icons text-[14px] text-slate-400 cursor-grab shrink-0" title="Drag to reorder">drag_indicator</span>
                        <span class="font-black text-slate-500">${idx + 1}.</span>
                        ${prioHtml}
                        <span class="font-semibold text-slate-800 truncate">${escapeHtml(s.name)}</span>
                        ${deltaHtml}
                    </div>
                    <button type="button" onclick="removeSelectedStop('${s.kind}', '${escapeHtml(s.id)}')" class="shrink-0 text-[10px] font-bold text-red-600 hover:text-red-800 hover:bg-red-50 px-1.5 py-0.5 rounded" title="Remove from route">Remove</button>
                </div>`;
            }).join('');
        }

        function onStopDragStart(e, key) {
            draggedStopKey = key;
            e.dataTransfer.effectAllowed = 'move';
            e.dataTransfer.setData('text/plain', key);
            e.currentTarget.classList.add('opacity-50');
        }

        function onStopDragOver(e) {
            if (!draggedStopKey) return;
            e.preventDefault();
            e.dataTransfer.dropEffect = 'move';
            const row = e.currentTarget;
            const rect = row.getBoundingClientRect();
            const isTop = (e.clientY - rect.top) < rect.height / 2;
            row.classList.toggle('border-t-2', isTop);
            row.classList.toggle('border-b-2', !isTop);
            row.classList.add('border-blue-500');
        }

        function onStopDragLeave(e) {
            if (e.currentTarget.contains(e.relatedTarget)) return;
            e.currentTarget.classList.remove('border-t-2', 'border-b-2', 'border-blue-500');
        }

        function onStopDrop(e, targetKey) {
            e.preventDefault();
            const row = e.currentTarget;
            const rect = row.getBoundingClientRect();
            const insertBefore = (e.clientY - rect.top) < rect.height / 2;
            row.classList.remove('border-t-2', 'border-b-2', 'border-blue-500');

            const srcKey = draggedStopKey || e.dataTransfer.getData('text/plain');
            if (!srcKey || srcKey === targetKey) return;

            const fromIdx = orderedRouteKeys.indexOf(srcKey);
            if (fromIdx === -1) return;
            orderedRouteKeys.splice(fromIdx, 1);

            let toIdx = orderedRouteKeys.indexOf(targetKey);
            if (toIdx === -1) {
                orderedRouteKeys.push(srcKey);
            } else {
                if (!insertBefore) toIdx++;
                orderedRouteKeys.splice(toIdx, 0, srcKey);
            }

            stopAddedDeltas.clear();
            saveSelectionState();
            recalcSuggestions();
        }

        function onStopDragEnd(e) {
            draggedStopKey = null;
            e.currentTarget.classList.remove('opacity-50');
            document.querySelectorAll('#selectedRouteList .stop-row').forEach(el => {
                el.classList.remove('border-t-2', 'border-b-2', 'border-blue-500');
            });
        }

        function cacheDirectionsResult(key, value) {
            if (directionsCache.size >= 50) {
                const firstKey = directionsCache.keys().next().value;
                directionsCache.delete(firstKey);
            }
            directionsCache.set(key, value);
        }

        function requestRouteDriveMetrics(routeKey, origin, orderedStops, roundTrip, baseSummaryText, extraSuffix, prevMetrics) {
            const summaryEl = document.getElementById('routeSummary');
            const applyMetrics = (metrics, meta) => {
                const curBase = meta ? meta.baseSummaryText : baseSummaryText;
                const curSuffix = meta ? meta.extraSuffix : extraSuffix;
                const curPrev = meta ? meta.prevMetrics : prevMetrics;
                if (metrics.unavailable) {
                    lastRouteMetrics = null;
                    pendingAddedStopKey = null;
                    if (summaryEl) summaryEl.textContent = `${curBase} (${metrics.unavailable})`;
                    return;
                }
                if (pendingAddedStopKey && curPrev && curPrev.key !== routeKey) {
                    stopAddedDeltas.set(pendingAddedStopKey, {
                        deltaSec: metrics.durationSec - curPrev.durationSec,
                        deltaM: metrics.distanceM - curPrev.distanceM
                    });
                }
                pendingAddedStopKey = null;
                lastRouteMetrics = { key: routeKey, durationSec: metrics.durationSec, distanceM: metrics.distanceM };
                const kmStr = (metrics.distanceM / 1000).toFixed(1);
                if (summaryEl) {
                    summaryEl.textContent = `${origin.label}: ${orderedStops.length} stop(s), Drive ${formatDurationSec(metrics.durationSec)} (${kmStr} km)${curSuffix || ''}`;
                }
                drawRouteOverlays(origin, orderedStops, roundTrip, metrics.roadPath);
                renderSelectedStopsList(orderedStops);
            };

            if (directionsCache.has(routeKey)) {
                directionsReqSeq++;
                inFlightRouteKey = null;
                inFlightMeta = null;
                applyMetrics(directionsCache.get(routeKey));
                return;
            }

            if (directionsDisabledReason) {
                directionsReqSeq++;
                inFlightRouteKey = null;
                inFlightMeta = null;
                lastRouteMetrics = null;
                pendingAddedStopKey = null;
                if (summaryEl) summaryEl.textContent = `${baseSummaryText} (${directionsDisabledReason})`;
                return;
            }

            if (orderedStops.length > 23 || typeof google === 'undefined' || !google.maps || typeof google.maps.importLibrary !== 'function') {
                directionsReqSeq++;
                inFlightRouteKey = null;
                inFlightMeta = null;
                pendingAddedStopKey = null;
                return;
            }

            if (inFlightRouteKey === routeKey) {
                inFlightMeta = { baseSummaryText, extraSuffix, prevMetrics };
                return;
            }

            const seq = ++directionsReqSeq;
            inFlightRouteKey = routeKey;
            inFlightMeta = { baseSummaryText, extraSuffix, prevMetrics };
            const originLatLng = { lat: +origin.lat, lng: +origin.lng };
            const destLatLng = roundTrip
                ? originLatLng
                : { lat: +orderedStops[orderedStops.length - 1].lat, lng: +orderedStops[orderedStops.length - 1].lng };
            const wpStops = roundTrip ? orderedStops : orderedStops.slice(0, -1);

            if (!routesLibPromise) {
                routesLibPromise = google.maps.importLibrary('routes').catch(err => {
                    routesLibPromise = null;
                    throw err;
                });
            }

            routesLibPromise.then(({ Route }) => {
                if (seq !== directionsReqSeq) return null;
                const req = {
                    origin: originLatLng,
                    destination: destLatLng,
                    travelMode: 'DRIVING',
                    fields: ['durationMillis', 'distanceMeters', 'path']
                };
                if (wpStops.length > 0) {
                    req.intermediates = wpStops.map(s => ({ location: { lat: +s.lat, lng: +s.lng } }));
                }
                return Route.computeRoutes(req);
            }).then((resp) => {
                if (!resp || seq !== directionsReqSeq) return;
                const meta = inFlightMeta;
                inFlightRouteKey = null;
                inFlightMeta = null;
                const routeObj = resp.routes && resp.routes[0];
                if (routeObj) {
                    const metrics = {
                        durationSec: Math.round((routeObj.durationMillis || 0) / 1000),
                        distanceM: routeObj.distanceMeters || 0,
                        roadPath: routeObj.path || null
                    };
                    cacheDirectionsResult(routeKey, metrics);
                    applyMetrics(metrics, meta);
                } else {
                    lastRouteMetrics = null;
                    pendingAddedStopKey = null;
                    const curBase = meta ? meta.baseSummaryText : baseSummaryText;
                    const errMetrics = { unavailable: 'Route ZERO_RESULTS; straight-line' };
                    cacheDirectionsResult(routeKey, errMetrics);
                    if (summaryEl) summaryEl.textContent = `${curBase} (${errMetrics.unavailable})`;
                }
            }).catch((err) => {
                if (seq !== directionsReqSeq) return;
                const meta = inFlightMeta;
                inFlightRouteKey = null;
                inFlightMeta = null;
                lastRouteMetrics = null;
                pendingAddedStopKey = null;
                const curBase = meta ? meta.baseSummaryText : baseSummaryText;
                const msg = `${err?.code || ''} ${err?.message || err || ''}`.trim();
                console.warn('Routes API fallback to straight-line:', msg);
                if (/PERMISSION_DENIED|REQUEST_DENIED|not activated|Routes API|disabled|forbidden/i.test(msg)) {
                    directionsDisabledReason = 'Enable Routes API for drive times';
                    if (summaryEl) summaryEl.textContent = `${curBase} (${directionsDisabledReason})`;
                } else if (/INVALID_ARGUMENT|NOT_FOUND|MAX_WAYPOINTS|MAX_ROUTE_LENGTH/i.test(msg)) {
                    const errMetrics = { unavailable: 'Route unavailable; straight-line' };
                    cacheDirectionsResult(routeKey, errMetrics);
                    if (summaryEl) summaryEl.textContent = `${curBase} (${errMetrics.unavailable})`;
                }
            });
        }

        function syncRecommendBtnLabel(isOpen) {
            const btn = document.getElementById('recommendBtn');
            if (btn) btn.textContent = isOpen ? 'HIDE' : 'SUGGEST';
        }

        function openRecommendPanel() {
            const panel = document.getElementById('recommendPanel');
            if (!panel) return;
            panel.classList.remove('hidden');
            syncRecommendBtnLabel(true);
            saveSelectionState();
            recalcSuggestions();
        }

        function closeRecommendPanel() {
            directionsReqSeq++;
            inFlightRouteKey = null;
            inFlightMeta = null;
            const panel = document.getElementById('recommendPanel');
            if (panel) panel.classList.add('hidden');
            syncRecommendBtnLabel(false);
            saveSelectionState();
            cancelPickOriginMode();
            clearRouteOverlays();
        }

        function toggleRecommendPanel() {
            const panel = document.getElementById('recommendPanel');
            if (!panel) return;
            if (panel.classList.contains('hidden')) {
                openRecommendPanel();
            } else {
                closeRecommendPanel();
            }
        }

        let preMaxPanelStyle = null;

        function toggleMinimizeRecommend() {
            const body = document.getElementById('recommendBody');
            const header = document.getElementById('recommendHeader');
            const btn = document.getElementById('recommendMinBtn');
            if (!body || !btn) return;
            const minimized = body.classList.toggle('hidden');
            if (header) header.classList.toggle('rounded-b-xl', minimized);
            btn.textContent = minimized ? '+' : '_';
            btn.title = minimized ? 'Restore' : 'Minimize';
        }

        function toggleMaximizeRecommend() {
            const panel = document.getElementById('recommendPanel');
            const body = document.getElementById('recommendBody');
            const header = document.getElementById('recommendHeader');
            const minBtn = document.getElementById('recommendMinBtn');
            if (!panel) return;
            if (body && body.classList.contains('hidden')) {
                body.classList.remove('hidden');
                if (header) header.classList.remove('rounded-b-xl');
                if (minBtn) { minBtn.textContent = '_'; minBtn.title = 'Minimize'; }
            }
            const isMax = panel.classList.toggle('recommend-maximized');
            if (isMax) {
                preMaxPanelStyle = {
                    left: panel.style.left,
                    top: panel.style.top,
                    bottom: panel.style.bottom,
                    right: panel.style.right
                };
                panel.style.left = '12px';
                panel.style.top = '12px';
                panel.style.bottom = 'auto';
                panel.style.right = 'auto';
            } else if (preMaxPanelStyle) {
                panel.style.left = preMaxPanelStyle.left;
                panel.style.top = preMaxPanelStyle.top;
                panel.style.bottom = preMaxPanelStyle.bottom;
                panel.style.right = preMaxPanelStyle.right;
                preMaxPanelStyle = null;
            }
        }

        function initRecommendDrag() {
            const panel = document.getElementById('recommendPanel');
            const header = document.getElementById('recommendHeader');
            const container = document.getElementById('mapContainer');
            if (!panel || !header || !container) return;

            try {
                const savedPos = localStorage.getItem('recommendPanelPos');
                if (savedPos) {
                    const pos = JSON.parse(savedPos);
                    if (pos && Number.isFinite(+pos.left) && Number.isFinite(+pos.top)) {
                        const cRect = container.getBoundingClientRect();
                        const maxLeft = Math.max(0, (cRect.width || window.innerWidth) - 240);
                        const maxTop = Math.max(0, (cRect.height || window.innerHeight) - 80);
                        panel.style.left = `${Math.min(maxLeft, Math.max(0, +pos.left))}px`;
                        panel.style.top = `${Math.min(maxTop, Math.max(0, +pos.top))}px`;
                        panel.style.bottom = 'auto';
                        panel.style.right = 'auto';
                    }
                }
            } catch (e) {}

            let dragging = false, startX = 0, startY = 0, origLeft = 0, origTop = 0;

            const onStart = (clientX, clientY) => {
                dragging = true;
                const pRect = panel.getBoundingClientRect();
                const cRect = container.getBoundingClientRect();
                origLeft = pRect.left - cRect.left;
                origTop = pRect.top - cRect.top;
                panel.style.left = `${origLeft}px`;
                panel.style.top = `${origTop}px`;
                panel.style.bottom = 'auto';
                panel.style.right = 'auto';
                startX = clientX;
                startY = clientY;
            };

            const onMove = (clientX, clientY) => {
                if (!dragging) return;
                const cRect = container.getBoundingClientRect();
                const pRect = panel.getBoundingClientRect();
                const maxLeft = Math.max(0, cRect.width - pRect.width);
                const maxTop = Math.max(0, cRect.height - pRect.height);
                const nextLeft = Math.min(maxLeft, Math.max(0, origLeft + (clientX - startX)));
                const nextTop = Math.min(maxTop, Math.max(0, origTop + (clientY - startY)));
                panel.style.left = `${nextLeft}px`;
                panel.style.top = `${nextTop}px`;
            };

            const onEnd = () => {
                if (!dragging) return;
                dragging = false;
                if (!panel.classList.contains('recommend-maximized')) {
                    try {
                        localStorage.setItem('recommendPanelPos', JSON.stringify({
                            left: parseFloat(panel.style.left) || 12,
                            top: parseFloat(panel.style.top) || 12
                        }));
                    } catch (e) {}
                }
            };

            header.addEventListener('mousedown', (e) => {
                if (e.target.closest('button')) return;
                e.preventDefault();
                onStart(e.clientX, e.clientY);
            });
            window.addEventListener('mousemove', (e) => onMove(e.clientX, e.clientY));
            window.addEventListener('mouseup', onEnd);

            header.addEventListener('touchstart', (e) => {
                if (e.target.closest('button') || !e.touches[0]) return;
                onStart(e.touches[0].clientX, e.touches[0].clientY);
            }, { passive: true });
            window.addEventListener('touchmove', (e) => {
                if (dragging && e.touches[0]) onMove(e.touches[0].clientX, e.touches[0].clientY);
            }, { passive: true });
            window.addEventListener('touchend', onEnd);
        }

        function scheduleRecalcSuggestions() {
            const panel = document.getElementById('recommendPanel');
            if (!panel || panel.classList.contains('hidden')) return;
            clearTimeout(suggestDebounceTimer);
            suggestDebounceTimer = setTimeout(recalcSuggestions, 150);
        }

        function addRecommendedStop(kind, id) {
            if (kind === 'ticket') {
                if (!selectedIds.has(id)) toggleHighlight(id);
            } else {
                if (!selectedTaskIds.has(id)) toggleTaskHighlight(id);
            }
        }

        function focusRecommendedStop(kind, id) {
            if (kind === 'ticket') {
                scrollSidebarTo(id);
            } else {
                scrollTaskSidebarTo(id);
            }
            if (!map) return;
            const m = kind === 'ticket' ? markers[id] : taskMarkers[id];
            if (!m) return;
            map.panTo(m.pos);
            map.setZoom(14);
            closeAllInfoWindows();
            if (m.marker.getMap()) {
                m.infoWindow.open(map, m.marker);
            }
        }

        function getCandidateStops(scope) {
            const candidates = [];
            tickets.forEach(t => {
                const id = String(t.ticket_id);
                if (selectedIds.has(id) || !hasRealLoc(t)) return;
                if (scope === 'visible') {
                    const card = document.getElementById(`card-${id}`);
                    if (!card || card.style.display === 'none') return;
                }
                candidates.push({
                    kind: 'ticket',
                    id,
                    label: `#${t.ticket_id}`,
                    priority: t.priority || 'normal',
                    title: t.subject || 'No Subject',
                    customer: t.customer_name || '',
                    owner: t.assigned_to || 'Unassigned',
                    address: t.service_address || '',
                    lat: +t.lat,
                    lng: +t.lng
                });
            });

            tasks.forEach(tk => {
                const id = String(tk.task_id);
                if (selectedTaskIds.has(id) || !hasRealLoc(tk)) return;
                if (scope === 'visible') {
                    const card = document.getElementById(`task-card-${id}`);
                    if (!card || card.style.display === 'none') return;
                }
                candidates.push({
                    kind: 'task',
                    id,
                    label: `#T${tk.task_id}`,
                    priority: tk.priority || 'normal',
                    title: tk.title || 'Untitled Task',
                    customer: tk.customer_name || 'No Customer',
                    owner: tk.assignee || 'Unassigned',
                    address: tk.address || '',
                    lat: +tk.lat,
                    lng: +tk.lng
                });
            });
            return candidates;
        }

        function minInsertionDetourKm(loop, cand) {
            let best = Infinity;
            for (let i = 0; i < loop.length - 1; i++) {
                const a = loop[i], b = loop[i + 1];
                const d = kmBetween(a, cand) + kmBetween(cand, b) - kmBetween(a, b);
                if (d < best) best = d;
            }
            return Math.max(0, best);
        }

        function recalcSuggestions() {
            const panel = document.getElementById('recommendPanel');
            if (!panel || panel.classList.contains('hidden')) return;

            saveSuggestPrefs();
            updateOriginUi();
            const origin = getDispatchOrigin();
            const roundTrip = document.getElementById('returnToWorkToggle').checked;
            const farWeight = parseFloat(document.getElementById('farWeightSelect').value || '0.20');
            const maxDetourKm = parseFloat(document.getElementById('recommendMaxDetour').value || '25');
            const scope = document.getElementById('recommendScope').value;

            const { valid: orderedStops, skippedNoAddr } = getSelectedStopsForRoute();
            const selected = orderedStops;
            const { totalOneWayKm, totalRoundTripKm } = measureRouteKm(origin, orderedStops);
            renderSelectedStopsList(orderedStops);
            drawRouteOverlays(origin, orderedStops, roundTrip);

            const loop = roundTrip ? [origin, ...orderedStops, origin] : [origin, ...orderedStops];
            const candidates = getCandidateStops(scope);

            const scored = candidates.map(c => {
                const fromWorkKm = kmBetween(origin, c);
                const detourKm = selected.length > 0
                    ? (roundTrip ? minInsertionDetourKm(loop, c) : Math.min(minInsertionDetourKm(loop, c), kmBetween(orderedStops[orderedStops.length - 1], c)))
                    : fromWorkKm;
                const score = detourKm - farWeight * fromWorkKm;
                return { ...c, detourKm, fromWorkKm, score };
            })
            .filter(r => maxDetourKm >= 9999 || r.detourKm <= maxDetourKm)
            .sort((a, b) => a.score - b.score || a.detourKm - b.detourKm || b.fromWorkKm - a.fromWorkKm || a.id.localeCompare(b.id));

            const summaryEl = document.getElementById('routeSummary');
            const listEl = document.getElementById('recommendList');
            const shown = scored.slice(0, 50);

            const skipNote = skippedNoAddr > 0 ? ` (${skippedNoAddr} without address excluded)` : '';
            const capNote = scored.length > 50 ? ` | Showing top 50 of ${scored.length}` : ` | ${scored.length} match(es)`;
            if (selected.length === 0) {
                directionsReqSeq++;
                inFlightRouteKey = null;
                inFlightMeta = null;
                lastRouteMetrics = null;
                pendingAddedStopKey = null;
                stopAddedDeltas.clear();
                summaryEl.textContent = `No stops selected - showing distance from ${origin.label}${skipNote}${capNote}`;
            } else {
                const distText = roundTrip ? `~${totalRoundTripKm.toFixed(1)} km straight-line round-trip` : `~${totalOneWayKm.toFixed(1)} km straight-line one-way`;
                const extraSuffix = `${skipNote}${capNote}`;
                const baseSummaryText = `${origin.label}: ${orderedStops.length} stop(s), ${distText}${extraSuffix}`;
                summaryEl.textContent = baseSummaryText;
                const routeKey = `${(+origin.lat).toFixed(5)},${(+origin.lng).toFixed(5)}|${roundTrip ? 1 : 0}|${orderedStops.map(s => `${s.kind}:${s.id}`).join(',')}`;
                const prevMetrics = lastRouteMetrics;
                requestRouteDriveMetrics(routeKey, origin, orderedStops, roundTrip, baseSummaryText, extraSuffix, prevMetrics);
            }

            if (shown.length === 0) {
                listEl.innerHTML = `<div class="text-xs text-slate-500 p-3 text-center">No matching stops within ${maxDetourKm >= 9999 ? 'any' : maxDetourKm + ' km'} detour.</div>`;
                return;
            }

            listEl.innerHTML = shown.map(item => {
                const kindBadge = item.kind === 'ticket'
                    ? '<span class="text-[9px] font-bold bg-blue-100 text-blue-700 px-1.5 py-0.5 rounded uppercase">Ticket</span>'
                    : '<span class="text-[9px] font-bold bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded uppercase">Task</span>';
                const detourBadge = selected.length > 0
                    ? `<span class="text-[9px] font-bold px-1.5 py-0.5 rounded ${item.detourKm <= 5 ? 'bg-emerald-100 text-emerald-800' : (item.detourKm <= 15 ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-700')}">+${item.detourKm.toFixed(1)} km detour</span>`
                    : '';
                return `
                <div class="flex items-center justify-between gap-2 p-2 rounded hover:bg-slate-50 cursor-pointer" onclick="focusRecommendedStop('${item.kind}', '${escapeHtml(item.id)}')">
                    <div class="min-w-0 flex-1">
                        <div class="flex flex-wrap items-center gap-1 mb-0.5">
                            ${kindBadge}
                            <span class="text-[10px] font-bold text-slate-700">${escapeHtml(item.label)}</span>
                            ${priorityBadgeHtml(item.priority)}
                            ${detourBadge}
                            <span class="text-[9px] font-bold bg-slate-100 text-slate-600 px-1.5 py-0.5 rounded">${item.fromWorkKm.toFixed(1)} km from ${escapeHtml(origin.label)}</span>
                        </div>
                        <div class="text-xs font-bold text-slate-800 truncate">${escapeHtml(item.title)}</div>
                        <div class="text-[11px] text-slate-600 truncate">${escapeHtml(item.customer)} &middot; ${escapeHtml(item.owner)} &middot; ${escapeHtml(item.address)}</div>
                    </div>
                    <button type="button" onclick="event.stopPropagation(); addRecommendedStop('${item.kind}', '${escapeHtml(item.id)}')" class="shrink-0 bg-blue-600 hover:bg-blue-700 text-white text-[10px] font-black px-2.5 py-1.5 rounded uppercase">+ Add</button>
                </div>`;
            }).join('');
        }

        function getDirections() {
            const { valid: stops, skippedNoAddr } = getSelectedStopsForRoute();
            if (!stops.length) {
                return alert(skippedNoAddr > 0
                    ? 'Selected items have no valid address/coordinates to navigate to.'
                    : 'Select tickets or tasks.');
            }

            const origin = getDispatchOrigin();
            const roundTrip = document.getElementById('returnToWorkToggle')?.checked ?? true;
            const orderedStops = stops;

            const maxStops = roundTrip ? 9 : 10;
            let capped = orderedStops;
            let truncatedNote = '';
            if (orderedStops.length > maxStops) {
                capped = orderedStops.slice(0, maxStops);
                truncatedNote = `\n(Note: Google Maps URLs cap at ${maxStops} stops; showing first ${maxStops} of ${orderedStops.length}.)`;
            }

            let url;
            if (roundTrip) {
                const wps = capped.map(c => `${c.lat},${c.lng}`);
                url = `https://www.google.com/maps/dir/?api=1&origin=${origin.lat},${origin.lng}&destination=${origin.lat},${origin.lng}&waypoints=${encodeURIComponent(wps.join('|'))}`;
            } else {
                const dest = capped[capped.length - 1];
                url = `https://www.google.com/maps/dir/?api=1&origin=${origin.lat},${origin.lng}&destination=${dest.lat},${dest.lng}`;
                if (capped.length > 1) {
                    const wps = capped.slice(0, -1).map(c => `${c.lat},${c.lng}`);
                    url += `&waypoints=${encodeURIComponent(wps.join('|'))}`;
                }
            }

            if (orderedStops.length > 1 || roundTrip) {
                const skipMsg = skippedNoAddr > 0 ? `\n(${skippedNoAddr} item(s) without address skipped)` : '';
                const msg = `Route from ${origin.label}${roundTrip ? ' (round-trip)' : ''} - ${capped.length} stop(s):${truncatedNote}${skipMsg}\n\n` +
                           capped.map((c, i) => `${i + 1}. ${c.name}`).join('\n');
                if (confirm(msg + '\n\nOpen in Google Maps?')) {
                    window.open(url, '_blank');
                }
            } else {
                window.open(url, '_blank');
            }
        }

        function printSelected() {
            if (!selectedIds.size && !selectedTaskIds.size) return alert("Select tickets or tasks.");
            const win = window.open('', '_blank');
            let content = '<!DOCTYPE html><html><head><meta charset="utf-8"><title>Dispatch List</title></head><body><h2>Dispatch List</h2><table border="1" style="border-collapse:collapse; width:100%"><tr><th>Type</th><th>ID</th><th>Customer</th><th>Subject/Title</th><th>Address</th><th>Date</th></tr>';
            const printKeys = [
                ...orderedRouteKeys,
                ...Array.from(selectedIds).map(id => 'ticket:' + id).filter(k => !orderedRouteKeys.includes(k)),
                ...Array.from(selectedTaskIds).map(id => 'task:' + id).filter(k => !orderedRouteKeys.includes(k))
            ];
            printKeys.forEach(key => {
                const [kind, id] = key.split(':');
                if (kind === 'ticket') {
                    const t = ticketById.get(id);
                    if (!t) return;
                    content += `<tr><td>Ticket</td><td>#${escapeHtml(t.ticket_id)}</td><td><b>${escapeHtml(t.customer_name)}</b><br>${escapeHtml(t.customer_phone)}</td><td>${escapeHtml(t.subject)}</td><td>${escapeHtml(t.service_address)}</td><td>${escapeHtml(t.created_at)}</td></tr>`;
                } else {
                    const tk = taskById.get(id);
                    if (!tk) return;
                    const tkDate = tk.last_status_changed || tk.created_at || tk.scheduled_from || 'Unscheduled';
                    content += `<tr style="background:#fffbeb"><td>Task</td><td>#${escapeHtml(tk.task_id)}</td><td><b>${escapeHtml(tk.customer_name)}</b><br>${escapeHtml(tk.customer_phone)}</td><td>${escapeHtml(tk.title)}</td><td>${escapeHtml(tk.address)}</td><td>${escapeHtml(tkDate)}</td></tr>`;
                }
            });
            win.document.write(content + '</table></body></html>');
            win.document.close(); win.print();
        }

        function toggleFilterPanel() {
            const panel = document.getElementById('filterPanel');
            const icon = document.getElementById('filterToggleIcon');
            const isCollapsed = panel.classList.toggle('panel-collapsed');
            icon.textContent = isCollapsed ? 'chevron_right' : 'chevron_left';
        }

        function toggleListPanel() {
            const panel = document.getElementById('listPanel');
            const icon = document.getElementById('listToggleIcon');
            const isCollapsed = panel.classList.toggle('panel-collapsed');
            icon.textContent = isCollapsed ? 'chevron_left' : 'chevron_right';
        }

        function fitToVisibleMarkers() {
            const bounds = new google.maps.LatLngBounds();
            let hasVisibleMarkers = false;
            
            Object.values(markers).forEach(m => {
                if (m.marker.getVisible()) { bounds.extend(m.pos); hasVisibleMarkers = true; }
            });
            Object.values(taskMarkers).forEach(m => {
                if (m.marker.getVisible()) { bounds.extend(m.pos); hasVisibleMarkers = true; }
            });
            
            if (hasVisibleMarkers) {
                map.fitBounds(bounds);
            } else {
                alert('No visible markers to fit.');
            }
        }

        function updateFilterCounts() {
            const countByAgent = {};
            const countByPriority = {};
            const countByType = {};
            const countByStatus = {};
            
            document.querySelectorAll('.ticket-card').forEach(card => {
                if (card.style.display !== 'none') {
                    const agent = card.dataset.agent;
                    const priority = card.dataset.priority;
                    const type = card.dataset.type;
                    const status = card.dataset.status;
                    
                    countByAgent[agent] = (countByAgent[agent] || 0) + 1;
                    countByPriority[priority] = (countByPriority[priority] || 0) + 1;
                    countByType[type] = (countByType[type] || 0) + 1;
                    countByStatus[status] = (countByStatus[status] || 0) + 1;
                }
            });
            
            const applyTicketBadges = (cls, mapObj) => {
                document.querySelectorAll('.' + cls).forEach(cb => {
                    const count = mapObj[cb.value] || 0;
                    const label = cb.parentElement;
                    const existingCount = label.querySelector('.count-badge');
                    if (existingCount) existingCount.remove();
                    if (count > 0) {
                        const badge = document.createElement('span');
                        badge.className = 'count-badge ml-auto text-[9px] bg-blue-100 text-blue-700 px-1.5 py-0.5 rounded font-bold';
                        badge.textContent = count;
                        label.appendChild(badge);
                    }
                });
            };
            applyTicketBadges('agent-checkbox', countByAgent);
            applyTicketBadges('priority-checkbox', countByPriority);
            applyTicketBadges('type-checkbox', countByType);
            applyTicketBadges('status-checkbox', countByStatus);
        }

        function applySorting() {
            const sortBy = document.getElementById('sortBy').value;
            const ticketList = document.getElementById('ticketList');
            const cards = Array.from(ticketList.querySelectorAll('.ticket-card'));
            
            cards.sort((a, b) => {
                const idA = a.id.replace('card-', '');
                const idB = b.id.replace('card-', '');
                
                switch(sortBy) {
                    case 'priority':
                        const priorityOrder = { urgent: 1, high: 2, medium: 3, normal: 4, low: 5 };
                        const pA = priorityOrder[a.dataset.priority.toLowerCase()] || 6;
                        const pB = priorityOrder[b.dataset.priority.toLowerCase()] || 6;
                        return pA !== pB ? pA - pB : parseInt(idB) - parseInt(idA);
                    case 'created_newest':
                        return (b.dataset.createdAt ? new Date(b.dataset.createdAt) : new Date(0)) - (a.dataset.createdAt ? new Date(a.dataset.createdAt) : new Date(0));
                    case 'created_oldest':
                        return (a.dataset.createdAt ? new Date(a.dataset.createdAt) : new Date(0)) - (b.dataset.createdAt ? new Date(b.dataset.createdAt) : new Date(0));
                    case 'customer_name':
                        return (a.dataset.customerName || '').localeCompare(b.dataset.customerName || '');
                    case 'ticket_id':
                        return parseInt(idB) - parseInt(idA);
                    default:
                        return 0;
                }
            });
            cards.forEach(card => ticketList.appendChild(card));
        }

        function onTicketToggle() {
            const ticketsOn = document.getElementById('showTicketsToggle').checked;
            const tasksOn = document.getElementById('showTasksToggle').checked;
            if (ticketsOn) {
                switchLayer('tickets');
            } else if (tasksOn) {
                switchLayer('tasks');
            }
            applyFilters();
        }

        function onTaskToggle() {
            const ticketsOn = document.getElementById('showTicketsToggle').checked;
            const tasksOn = document.getElementById('showTasksToggle').checked;
            if (tasksOn) {
                switchLayer('tasks');
            } else if (ticketsOn) {
                switchLayer('tickets');
            }
            applyFilters();
        }

        function switchLayer(layer) {
            activeLayer = layer;
            const tabTickets = document.getElementById('tabTickets');
            const tabTasks = document.getElementById('tabTasks');
            const ticketFilters = document.getElementById('ticketFilters');
            const taskFilters = document.getElementById('taskFilters');
            const ticketList = document.getElementById('ticketList');
            const taskList = document.getElementById('taskList');

            if (layer === 'tickets') {
                tabTickets.classList.add('border-blue-600', 'text-blue-600', 'bg-white');
                tabTickets.classList.remove('border-transparent', 'text-slate-400');
                tabTasks.classList.remove('border-amber-600', 'text-amber-600', 'bg-white');
                tabTasks.classList.add('border-transparent', 'text-slate-400');
                ticketFilters.classList.remove('hidden');
                taskFilters.classList.add('hidden');
                ticketList.classList.remove('hidden');
                taskList.classList.add('hidden');
            } else {
                tabTasks.classList.add('border-amber-600', 'text-amber-600', 'bg-white');
                tabTasks.classList.remove('border-transparent', 'text-slate-400');
                tabTickets.classList.remove('border-blue-600', 'text-blue-600', 'bg-white');
                tabTickets.classList.add('border-transparent', 'text-slate-400');
                taskFilters.classList.remove('hidden');
                ticketFilters.classList.add('hidden');
                taskList.classList.remove('hidden');
                ticketList.classList.add('hidden');
                applyTaskFilters();
            }
        }

        function applyTaskFilters() {
            const showTasks = document.getElementById('showTasksToggle').checked;
            const noAddressToggle = document.getElementById('noAddressOnlyToggle').checked;
            applyTaskFiltersInternal(showTasks, noAddressToggle);
            rebuildCluster();
            updateVisibleCounts();
            saveFilters();
            scheduleRecalcSuggestions();
        }

        function applyTaskFiltersInternal(showTasks, noAddressToggle) {
            const search = document.getElementById('taskSearch').value.toLowerCase();
            const selAssignees = Array.from(document.querySelectorAll('.task-assignee-checkbox:checked')).map(cb => cb.value);
            const selPriorities = Array.from(document.querySelectorAll('.task-priority-checkbox:checked')).map(cb => cb.value);
            const selProjects = Array.from(document.querySelectorAll('.task-project-checkbox:checked')).map(cb => cb.value);
            const selLocations = Array.from(document.querySelectorAll('.task-location-checkbox:checked')).map(cb => cb.value);

            const taskDateEnabled = document.getElementById('taskDateFilterEnabled').checked;
            const taskDateValue = document.getElementById('taskDateFilterValue').value;
            let taskFilterDate = null;
            if (taskDateEnabled && taskDateValue) {
                taskFilterDate = new Date(taskDateValue);
                taskFilterDate.setHours(0, 0, 0, 0);
            }

            document.querySelectorAll('.task-card').forEach(card => {
                const taskId = card.id.replace('task-card-', '');
                const m = taskMarkers[taskId];
                const hasAddr = card.dataset.hasAddress === '1';

                let passesFilters = selAssignees.includes(card.dataset.assignee) &&
                              selPriorities.includes(card.dataset.priority) &&
                              (selProjects.includes(card.dataset.project) || !card.dataset.project) &&
                              (selLocations.includes(card.dataset.location) || !card.dataset.location) &&
                              card.innerText.toLowerCase().includes(search);

                if (passesFilters && taskDateEnabled && taskFilterDate && card.dataset.scheduled) {
                    const taskDate = new Date(card.dataset.scheduled);
                    taskDate.setHours(0, 0, 0, 0);
                    if (taskDate < taskFilterDate) passesFilters = false;
                }

                let visible = false;
                if (passesFilters) {
                    if (hasAddr && showTasks) visible = true;
                    if (!hasAddr && noAddressToggle) visible = true;
                }

                card.style.display = visible ? 'block' : 'none';
                if (m) {
                    m.marker.setVisible(visible);
                    m.marker.setMap(visible ? map : null);
                }
            });
            updateTaskFilterCounts();
        }

        function updateTaskFilterCounts() {
            const countByProj = {}, countByAssig = {}, countByPrio = {}, countByLoc = {};
            document.querySelectorAll('.task-card').forEach(card => {
                if (card.style.display !== 'none') {
                    const p = card.dataset.project || '';
                    const a = card.dataset.assignee || '';
                    const pr = card.dataset.priority || '';
                    const l = card.dataset.location || '';
                    countByProj[p] = (countByProj[p] || 0) + 1;
                    countByAssig[a] = (countByAssig[a] || 0) + 1;
                    countByPrio[pr] = (countByPrio[pr] || 0) + 1;
                    countByLoc[l] = (countByLoc[l] || 0) + 1;
                }
            });
            const applyBadges = (cls, mapObj) => {
                document.querySelectorAll('.' + cls).forEach(cb => {
                    const count = mapObj[cb.value] || 0;
                    const label = cb.parentElement;
                    const existing = label.querySelector('.count-badge');
                    if (existing) existing.remove();
                    if (count > 0) {
                        const badge = document.createElement('span');
                        badge.className = 'count-badge ml-auto text-[9px] bg-amber-100 text-amber-800 px-1.5 py-0.5 rounded font-bold';
                        badge.textContent = count;
                        label.appendChild(badge);
                    }
                });
            };
            applyBadges('task-project-checkbox', countByProj);
            applyBadges('task-assignee-checkbox', countByAssig);
            applyBadges('task-priority-checkbox', countByPrio);
            applyBadges('task-location-checkbox', countByLoc);
        }

        function toggleTaskHighlight(id) {
            id = String(id);
            const card = document.getElementById(`task-card-${id}`);
            const checkbox = document.getElementById(`task-check-${id}`);
            const m = taskMarkers[id];
            let added = false;
            if (selectedTaskIds.has(id)) {
                selectedTaskIds.delete(id);
                removeFromOrderedRoute('task', id);
                stopAddedDeltas.delete('task:' + id);
                if(card) card.classList.remove('selected');
                if(checkbox) checkbox.checked = false;
                if(m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#ffffff', strokeWeight: 2 } });
            } else {
                selectedTaskIds.add(id);
                insertStopAtBestPosition('task', id);
                added = true;
                pendingAddedStopKey = 'task:' + id;
                if(card) card.classList.add('selected');
                if(checkbox) checkbox.checked = true;
                if(m) m.marker.setOptions({ icon: { ...m.marker.icon, strokeColor: '#d97706', strokeWeight: 4 } });
            }
            document.getElementById('selectedCount').innerText = selectedIds.size + selectedTaskIds.size;
            saveSelectionState();
            if (added && document.getElementById('recommendPanel').classList.contains('hidden')) {
                openRecommendPanel();
            } else {
                scheduleRecalcSuggestions();
            }
        }

        function handleTaskCardClick(id, event) {
            const m = taskMarkers[id];
            if (m) { map.panTo(m.pos); map.setZoom(16); closeAllInfoWindows(); m.infoWindow.open(map, m.marker); }
        }

        function scrollTaskSidebarTo(id) {
            const card = document.getElementById(`task-card-${id}`);
            if (card) {
                if (activeLayer !== 'tasks') switchLayer('tasks');
                card.scrollIntoView({ behavior: 'smooth', block: 'center' });
                card.classList.add('flash-highlight');
                setTimeout(() => card.classList.remove('flash-highlight'), 1500);
            }
        }

        async function pollForUpdates() {
            try {
                const [tRes, kRes] = await Promise.all([
                    fetch('ticket_api.php', { cache: 'no-store' }),
                    fetch('task_api.php', { cache: 'no-store' })
                ]);
                if (!tRes.ok || !kRes.ok) return;
                const [tData, kData] = await Promise.all([tRes.json(), kRes.json()]);
                if (!Array.isArray(tData) || !Array.isArray(kData)) return;
                const maxT = tData.reduce((m, x) => Math.max(m, Number(x.ticket_id) || 0), 0);
                const maxK = kData.reduce((m, x) => Math.max(m, Number(x.task_id) || 0), 0);
                const curMaxT = tickets.reduce((m, x) => Math.max(m, Number(x.ticket_id) || 0), 0);
                const curMaxK = tasks.reduce((m, x) => Math.max(m, Number(x.task_id) || 0), 0);
                if (tData.length !== tickets.length || kData.length !== tasks.length || maxT !== curMaxT || maxK !== curMaxK) {
                    const btn = document.getElementById('refreshBannerBtn');
                    if (btn) btn.classList.remove('hidden');
                }
            } catch (e) {
                // Silent ignore on transient poll errors
            }
        }
        setInterval(pollForUpdates, 60000);

        function applyTaskSorting() {
            const sortBy = document.getElementById('taskSortBy').value;
            const taskList = document.getElementById('taskList');
            const cards = Array.from(taskList.querySelectorAll('.task-card'));
            
            cards.sort((a, b) => {
                const idA = a.id.replace('task-card-', '');
                const idB = b.id.replace('task-card-', '');
                
                switch(sortBy) {
                    case 'priority':
                        const po = { urgent: 1, high: 2, medium: 3, normal: 4, low: 5 };
                        return (po[a.dataset.priority.toLowerCase()] || 6) - (po[b.dataset.priority.toLowerCase()] || 6) || parseInt(idB) - parseInt(idA);
                    case 'scheduled_newest':
                        return (b.dataset.scheduled ? new Date(b.dataset.scheduled) : new Date(0)) - (a.dataset.scheduled ? new Date(a.dataset.scheduled) : new Date(0));
                    case 'scheduled_oldest':
                        return (a.dataset.scheduled ? new Date(a.dataset.scheduled) : new Date(0)) - (b.dataset.scheduled ? new Date(b.dataset.scheduled) : new Date(0));
                    case 'customer_name':
                        return (a.dataset.customerName || '').localeCompare(b.dataset.customerName || '');
                    case 'task_id':
                        return parseInt(idB) - parseInt(idA);
                    default: return 0;
                }
            });
            cards.forEach(card => taskList.appendChild(card));
            saveFilters();
        }

        function rebuildCluster() {
            if (!markerCluster) return;
            markerCluster.clearMarkers();
            const visible = [];
            Object.values(markers).forEach(m => {
                if (m.marker.getVisible()) {
                    m.marker.setMap(map);
                    visible.push(m.marker);
                }
            });
            Object.values(taskMarkers).forEach(m => {
                if (m.marker.getVisible()) {
                    m.marker.setMap(map);
                    visible.push(m.marker);
                }
            });
            markerCluster.addMarkers(visible);
        }

        document.querySelectorAll('.filter-cb').forEach(cb => cb.addEventListener('change', applyFilters));
        document.getElementById('tSearch').addEventListener('input', function() {
            const el = this;
            const pos = el.selectionStart;
            clearTimeout(el._debounce);
            el._debounce = setTimeout(() => {
                applyFilters();
                el.focus();
                el.selectionStart = el.selectionEnd = pos;
            }, 150);
        });
        document.querySelectorAll('.task-filter-cb').forEach(cb => cb.addEventListener('change', applyTaskFilters));
        document.getElementById('taskSearch').addEventListener('input', function() {
            const el = this;
            clearTimeout(el._debounce);
            el._debounce = setTimeout(() => {
                applyTaskFilters();
            }, 150);
        });
        const sortByEl = document.getElementById('sortBy');
        if (sortByEl) {
            sortByEl.addEventListener('change', () => { applySorting(); saveFilters(); });
        }
    </script>
    <script async defer src="https://maps.googleapis.com/maps/api/js?key=<?php echo $googleApiKey; ?>&libraries=geocoding&loading=async&callback=initMap"></script>
</body>
</html>
