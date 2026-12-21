# Splynx Service Tools

A suite of ISP network operations tools built on top of the Splynx billing platform. Originally started as [splynx_ticket_map](https://github.com/scracha/splynx_ticket_map), this has grown into a comprehensive toolkit for customer lookup, dispatch mapping, messaging, and traffic reporting.

![Alt text](screenshots/1.png?raw=true "Filters_screenshot")


## Core Components

### Fast Lookup & Data Store

The foundation of all tools. A cron job exports customer and service data from Splynx into a shared-memory JSON file (`/dev/shm/splynx_active_services.json`) for sub-millisecond lookups without hitting the Splynx API.

- **`splynx_exporter_cli.php`** — Cron job that pulls all customers and services from Splynx, fetches `contact_person` from the bulk `/customer-info` endpoint, geocodes addresses, and writes the data store. Features exponential backoff retry for connection errors and carry-forward of previous data for any customers whose service fetch fails.
- **`api.php`** — Single IP lookup endpoint (returns customer/service details for a given IPv4)
- **`batch_lookup.php`** — Web UI for batch IP lookups with Google Maps plotting, CSV/KML export, and customer messaging
- **`customer_cache.php`** — Caches customer data for IPs not in the main data store (inactive customers)

### NOC Dispatch Map

Displays all open Splynx tickets and tasks on an interactive Google Map with filtering, sorting, route planning, and dispatch tools.

- **`ticket_map.php`** — Full-featured dispatch dashboard with ticket/task markers, filters by agent/priority/type/status, navigation links, and print support:
  - **Smart Dispatch Suggestions**: Recommends nearby open tickets/tasks along your route corridor, with optional weighting for jobs far from your start depot.
  - **Live Drive Times & Road Polylines**: Computes total driving time/distance and draws actual road paths via the Google Routes API, showing the incremental `+X min / +Y km` added per stop.
  - **Customizable Start Depot**: Defaults to Work (`$workLat`, `$workLng`), with options to set a custom start via "Pick on map" (free click-to-pin), search pin, or address.
  - **Interactive Route Staging**: Slots newly added stops into the optimal route position without reshuffling existing stops; drag-and-drop stops to reorder manually or click "Auto-Order" to re-optimize.
  - **Ticket & Task Deep-Linking**: Accepts `?ticket_id=<id>` or `?task_id=<id>` to automatically select the item, open Smart Dispatch suggestions, and focus the map pin.
- **`ticket_exporter_cli.php`** — Cron job that exports open tickets with geocoded locations
- **`task_exporter_cli.php`** — Cron job that exports open tasks with geocoded locations
- **`ticket_api.php`** / **`task_api.php`** — JSON endpoints serving exported ticket/task data

### Splynx Admin Integration ("Nearby Tickets" & "+GCal" Buttons)

You can add "Nearby Tickets" and "+GCal" buttons directly into the Splynx ticket view header so technicians and dispatchers can launch the dispatch map or add the ticket straight to Google Calendar in one click.

1. In Splynx Admin, navigate to **Config** &rarr; **Main** &rarr; **Site customization** &rarr; **Admin portal** &rarr; **Custom JavaScript**.
2. Paste the contents of [`splynx_admin_custom.js.example`](splynx_admin_custom.js.example) (also shown below), updating `BASE_URL` to your `splynx-service` URL:

```javascript
(function () {
    // Set this to your splynx-service base URL (no trailing slash)
    var BASE_URL = 'https://dispatch.yourisp.com';
    var DISPATCH_MAP_URL = BASE_URL + '/ticket_map.php';
    var GCAL_TICKET_URL  = BASE_URL + '/gcal_ticket.php';

    function injectTicketButtons() {
        var path = window.location.pathname || '';
        if (path.indexOf('/admin/tickets/') === -1) return;

        var ticketId = null;
        var search = window.location.search || '';
        var qMatch = search.match(/[?&]id=(\d+)/);
        if (qMatch) {
            ticketId = qMatch[1];
        } else {
            var pMatch = path.match(/--view\/(\d+)/) || path.match(/\/view\/(\d+)/);
            if (pMatch) ticketId = pMatch[1];
        }

        if (!ticketId) return;

        // Target the Splynx ticket action bar
        var toolbar = document.querySelector('.ticket-info-head .panel-actions')
                   || document.querySelector('.page-header .pull-right, .ticket-actions, .content-header .btn-group');
        if (!toolbar) return;

        if (!document.getElementById('wiz-nearby-tickets-btn')) {
            var btn = document.createElement('a');
            btn.id = 'wiz-nearby-tickets-btn';
            btn.className = 'btn btn-warning btn-sm';
            btn.href = DISPATCH_MAP_URL + '?ticket_id=' + encodeURIComponent(ticketId);
            btn.textContent = 'Nearby Tickets';
            btn.title = 'Open Smart Dispatch Map for this ticket';
            btn.onclick = function (e) {
                e.preventDefault();
                // Using a named target reuses and focuses the existing dispatch tab
                window.open(btn.href, 'splynx_dispatch_map');
                return false;
            };
            toolbar.appendChild(btn);
        }

        if (!document.getElementById('wiz-gcal-ticket-btn')) {
            var gbtn = document.createElement('a');
            gbtn.id = 'wiz-gcal-ticket-btn';
            gbtn.className = 'btn btn-primary btn-sm';
            gbtn.style.marginLeft = '4px';
            gbtn.href = GCAL_TICKET_URL + '?ticket_id=' + encodeURIComponent(ticketId);
            gbtn.target = '_blank';
            gbtn.rel = 'noopener noreferrer';
            gbtn.textContent = '+GCal';
            gbtn.title = 'Add this ticket to Google Calendar';
            toolbar.appendChild(gbtn);
        }
    }

    function startObserver() {
        injectTicketButtons();
        if (window.MutationObserver && document.body) {
            var obs = new MutationObserver(function () {
                injectTicketButtons();
            });
            obs.observe(document.body, { childList: true, subtree: true });
        }
        if (window.jQuery) {
            window.jQuery(document).on('pjax:end ajaxComplete', function () {
                setTimeout(injectTicketButtons, 150);
            });
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', startObserver);
    } else {
        startObserver();
    }
})();
```

3. Save the configuration. When viewing any ticket in Splynx, both **Nearby Tickets** and **+GCal** appear in the action toolbar next to *Reply* / *Add note*:
   - **Nearby Tickets** opens (or focuses) the dispatch map, selects the ticket, and opens the Smart Dispatch drawer.
   - **+GCal** opens `gcal_ticket.php` to create a pre-filled Google Calendar event (+30 min default, WiFi/notes/custom fields/redaction applied); if multiple active services match ambiguously, it prompts you to pick which service to add.

### Customer Communication

- **`message_customers.php`** — Send SMS/email to customers from batch lookup results
  - SMS is sent via Splynx `send-documents` API (sends to the customer's registered phone only)
  - Contact 2 phone numbers are parsed and displayed for reference (NZ mobile validation, landline detection)
  - **TODO:** Integrate a 3rd party SMS gateway (Twilio, MessageMedia, ClickSend) to send SMS to arbitrary numbers including Contact 2 mobiles
- **`send_email.php`** — Email sending endpoint via Splynx API
- **`close_tickets_by_email.php`** — Auto-close tickets based on email patterns

### Utilities

- **`ticket_verify_service.php`** — Validates ticket-to-service associations
- **`splynx_whole_month_traffic.php`** — Exports monthly traffic data per customer to CSV
- **`transcribe.php`** — Audio transcription (WIP)
- **`render_map.php`** — Renders a single-point Google Map for a given lat/lng
- **`googleMapsApi.php`** — Shared Google Maps rendering helper

## Architecture

```
Splynx API ──→ splynx_exporter_cli.php (cron, 2am daily)
                        │
                        ├── admin/customers/customer (bulk)
                        ├── admin/customers/customer-info (contact_person)
                        ├── admin/customers/customer/{id}/internet-services (per customer)
                        └── admin/networking/routers
                        │
                        ▼
              /dev/shm/splynx_active_services.json
                        │
          ┌─────────────┼─────────────────┐
          ▼             ▼                 ▼
       api.php    batch_lookup.php    (other tools)
    (single IP)   (batch + map)      (is-radio-up, radio-ticket, etc.)

Splynx API ──→ ticket_exporter_cli.php (cron, every 15 min)
                        │
                        ▼
              /dev/shm/splynx_open_tickets.json
                        │
                        ▼
                  ticket_map.php (NOC Dispatch)
```

### Exporter Resilience

- **Exponential backoff**: Connection errors (SSL failures, timeouts, refused) are retried with doubling delays (10s→20s→40s→80s per customer, 30s→60s→120s→240s for bulk calls)
- **Carry-forward**: If a customer's service fetch fails after all retries, their previous data store entries are preserved (never dropped)
- **Bulk contact_person**: Fetched in one call via `admin/customers/customer-info` endpoint, merged by customer_id

## Requirements

- PHP 7.4+ with cURL and SQLite3
- Splynx instance with API access
- Google Maps API key (for geocoding and map display)
- `fping` (optional, for ping checks)
- Cron access for scheduled exports

## Setup

1. Copy `config.php.example` to `config.php` and fill in your credentials:
   - Ensure your Google Cloud API key has the **Maps JavaScript API**, **Geocoding API**, and **Routes API** enabled (under API restrictions).
   - Configure `$workLat`, `$workLng`, and `$workLabel` for your main office/depot dispatch origin.
2. Set up cron jobs (as `www-data`):

```
# Export customer/service data daily at 2am
0 2 * * * /usr/bin/php /var/www/html/splynx-service/splynx_exporter_cli.php > /dev/null 2>&1

# Export tickets every 15 minutes (business hours)
*/15 7-17 * * * cd /var/www/html/splynx-service && /usr/bin/php ticket_exporter_cli.php > /dev/null 2>&1

# Export tasks every 16 minutes (offset from tickets)
*/16 7-17 * * * /usr/bin/php /var/www/html/splynx-service/task_exporter_cli.php > /dev/null 2>&1
```

3. (Optional) Run the automated Playwright smoke tests from a development workstation:

```powershell
pip install playwright
playwright install chromium
python tests/test_browser_to_navigate.py --url http://your-splynx-host/splynx-service/ --headed
```

## Files

| File | Purpose |
|------|---------|
| `config.php` | All credentials and configuration (git-ignored) |
| `config.php.example` | Template for config.php |
| `store_helpers.php` | Shared `/dev/shm` paths and atomic JSON file writer |
| `SplynxApiClient.php` | Splynx API client library |
| `splynx_exporter_cli.php` | Customer/service data exporter (cron) |
| `api.php` | Single IP lookup JSON endpoint |
| `batch_lookup.php` | Batch lookup web UI with map |
| `ticket_map.php` | NOC Dispatch map dashboard |
| `ticket_exporter_cli.php` | Ticket exporter (cron) |
| `task_exporter_cli.php` | Task exporter (cron) |
| `ticket_api.php` | Ticket data JSON endpoint |
| `task_api.php` | Task data JSON endpoint |
| `dispatch_info_helpers.php` | Shared service/WiFi/notes/custom-fields resolver & 24h cache |
| `dispatch_info_api.php` | JSON endpoint returning service WiFi/notes/custom-fields for Dispatch List |
| `gcal_ticket.php` | Direct Google Calendar redirect (with service picker when ambiguous) |
| `splynx_admin_custom.js.example` | Example Splynx Admin Custom JS adding Nearby Tickets and +GCal buttons |
| `customer_cache.php` | Inactive customer cache with geocoding |
| `message_customers.php` | Bulk SMS/email sender |
| `send_email.php` | Email endpoint |
| `close_tickets_by_email.php` | Auto-close tickets by email |
| `ticket_verify_service.php` | Ticket-service validation |
| `splynx_whole_month_traffic.php` | Monthly traffic CSV export |
| `transcribe.php` | Audio transcription (WIP) |
| `googleMapsApi.php` | Google Maps rendering helper |
| `render_map.php` | Single-point map renderer |
| `index.html` | Landing page |
| `tests/test_browser_to_navigate.py` | Read-only Playwright end-to-end browser smoke tests |

## Related Projects

- [splynx-fast-lookup](https://github.com/scracha/splynx-fast-lookup) — The original fast lookup concept this builds on
- [splynx_ticket_map](https://github.com/scracha/splynx_ticket_map) — The original ticket map this evolved from

## License

GNU General Public License v3.0 — see [LICENSE.TXT](LICENSE.TXT)
