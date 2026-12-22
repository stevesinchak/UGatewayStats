<?php
require_once '../vendor/autoload.php';
require_once '../config.php';

// The API client reuses the controller login cookie kept in $_SESSION['unificookie'], so requests don't log in every time (UniFi OS rate-limits logins)
session_start();

function CustomErrorHandler($errno, $errstr, $errfile, $errline) {
    // do nothing, handle errors a different way for now
}

set_error_handler("CustomErrorHandler");

// Network 11+ statistics engine: returns rows in the legacy shape the front end reads, or false on error
function fetch_modern_wan_stats($unifi_connection, $site_id, $mode)
{
    $now = time() * 1000;
    // There is no daily bucket: 'daily' sums the 8-hour buckets of a 30-day window per day
    $windows = [
        'minutes' => 'period=DAY',                                // 5-minute buckets
        'hourly'  => 'period=WEEK',                               // hourly buckets
        'daily'   => 'period=MONTH',                              // 8-hour buckets
    ];
    if ($mode == 'monthly') {
        // Calendar-month buckets (Network 11.0.89+) must start and end at midnight on the 1st in the controller's time zone, or the query is rejected
        $sysinfo = $unifi_connection->stat_sysinfo();
        $tz = @timezone_open(!empty($sysinfo[0]->timezone) ? $sysinfo[0]->timezone : '') ?: timezone_open(date_default_timezone_get());
        $first = new DateTime('first day of this month midnight', $tz);
        $windows['monthly'] = 'start=' . ($first->modify('-11 months')->getTimestamp() * 1000);
        $now = (new DateTime('first day of next month midnight', $tz))->getTimestamp() * 1000; // includes the current, partial month
    }
    if (!isset($windows[$mode])) return false;

    // The series filter needs the site _id, not the short name in config.php
    $site_uuid = null;
    foreach ((array)$unifi_connection->list_sites() as $site) {
        if (isset($site->name) && $site->name === $site_id) $site_uuid = $site->_id;
    }
    if ($site_uuid === null) return false;

    $series = $unifi_connection->custom_api_request('/v2/api/stats/recent/series?' . $windows[$mode]
        . '&end=' . $now
        . '&schema=wanBySite'
        . '&projection=' . rawurlencode('values(rxBytes,txBytes)')
        . '&filter=' . rawurlencode("siteId.eq('" . $site_uuid . "')"));
    if (!is_array($series)) return false;

    $rows = [];
    foreach ($series as $key) {
        foreach ((isset($key->series) ? $key->series : []) as $bucket) {
            $time = $bucket->timestamp;
            if ($mode == 'daily') $time = strtotime(date('Y-m-d', $time / 1000)) * 1000;
            // Month buckets start at local midnight; the mid-month point gives the right UTC month label in any timezone
            if ($mode == 'monthly') $time += (int)($bucket->duration / 2);
            if (!isset($rows[$time])) $rows[$time] = ['time' => $time, 'wan-rx_bytes' => 0, 'wan-tx_bytes' => 0];
            $rows[$time]['wan-rx_bytes'] += isset($bucket->rxBytes) ? $bucket->rxBytes : 0;
            $rows[$time]['wan-tx_bytes'] += isset($bucket->txBytes) ? $bucket->txBytes : 0;
        }
    }
    ksort($rows);
    return array_values($rows);
}

// If exists, grab query string to determine what to do
if (!empty($_GET['m']))
{
    $mode = $_GET['m'];
}

if (!empty($mode))
{
    $unifi_connection = new UniFi_API\Client($controller_user, $controller_password, $controller_url, $site_id, $controller_version);
    $set_debug_mode = $unifi_connection->set_debug($debug);
    $login_result = $unifi_connection->login();

    // Ensure login was a success
    if ($login_result==FALSE || $login_result != 200)
    {
        echo '[{"error":"Unable to access or login to UniFi Network Controller. Check the URL, user, pass in the config.php file and validate the account is not locked out by manually logging into the Unifi Network controller with it. "}]';
    }
    else{

        // Need to request additional attributes to get from server that are not included in the default stat_X_gateway() API call
        $extra_attribs = [
            'wan-tx_bytes',
            'wan-rx_bytes',
        ];

        // Network 11+ moved stats to a new engine; there the legacy stat/report endpoints always return empty arrays
        $stats_source = $unifi_connection->custom_api_request('/v2/api/stats/source');
        $no_permission = $stats_source === false && $unifi_connection->get_last_error_message() == 'No permission';
        $is_modern = strpos(json_encode($stats_source), 'MODERN') !== false; // reply may be a bare string or an object

        if ($no_permission) {
            $unifi_api_data = false;
        }
        elseif ($is_modern) {
            $unifi_api_data = fetch_modern_wan_stats($unifi_connection, $site_id, $mode);
        }
        else {
        // Call appropriate API based on query string
        switch($mode) {
            case 'minutes':
                $unifi_api_data = $unifi_connection->stat_5minutes_gateway(null, null, $extra_attribs); 
                break;
            case 'hourly':
                $unifi_api_data = $unifi_connection->stat_hourly_gateway(null, null, $extra_attribs);
                break;
            case 'daily':
                $unifi_api_data = $unifi_connection->stat_daily_gateway(null, null, $extra_attribs);
                break;
            case 'monthly':
                $unifi_api_data = $unifi_connection->stat_monthly_gateway(null, null, $extra_attribs);
                break;
        }
        }

        // Saved after the API calls so a cookie refreshed by an automatic re-login is kept
        $_SESSION['unificookie'] = $unifi_connection->get_cookie();

        if ($no_permission)
        {
            echo '[{"error":"Account login successful but UniFi Network 11 or newer requires the account to have the Network \'Full Management\' (Admin) role. \'View Only\' no longer has access to traffic statistics."}]';
        }
        elseif (is_array($unifi_api_data) && count($unifi_api_data) == 0)
        {
            echo '[{"error":"The UniFi Network controller returned no WAN statistics for this time range. On UniFi Network 11 or newer, statistics history starts at the upgrade to 11, so check back later."}]';
        }
        elseif (empty($unifi_api_data) && $unifi_connection->get_last_error_message())
        {
            echo json_encode([['error' => 'The UniFi Network controller returned an error: ' . $unifi_connection->get_last_error_message()]]);
        }
        elseif (empty($unifi_api_data))
        {
            echo '[{"error":"Account login successful but the account does not have the correct privileges/roles.  Please adjust or use a different account. Network \'View Only\' or \'Full Management\' is required. \'Site admin\' permission alone does not provide the necessary access!"}]';
        }
        else {
            // Return API response as JSON
            header('Content-Type: application/json');
            echo json_encode($unifi_api_data);
        } 
    }
}
else
{
    // No query string passed, nothing to do
    echo '[]';
}
?>