<?php
// Run: php -d zend.assertions=1 -d assert.exception=1 tests/modern_stats_check.php
if (PHP_SAPI !== 'cli') exit;
// Pull only the function out of unifi_api.php (the rest needs config + a live controller)
$src = file_get_contents(__DIR__ . '/../json/unifi_api.php');
preg_match('/function fetch_modern_wan_stats.*?\n}\n/s', $src, $m);
eval($m[0]);
date_default_timezone_set('America/Chicago');
class Stub {
    public $paths = [];
    function list_sites() { return [(object)['name'=>'other','_id'=>'x'], (object)['name'=>'default','_id'=>'abc123']]; }
    function custom_api_request($p) {
        $this->paths[] = $p;
        $t = strtotime('2026-12-20 00:00') * 1000; $h8 = 8*3600*1000;
        $all = [
            (object)['timestamp'=>$t+3*$h8,'duration'=>$h8,'rxBytes'=>5,'txBytes'=>1],
            (object)['timestamp'=>$t,'duration'=>$h8,'rxBytes'=>10,'txBytes'=>2],
            (object)['timestamp'=>$t+$h8,'duration'=>$h8,'rxBytes'=>20,'txBytes'=>3],
            (object)['timestamp'=>$t+2*$h8,'duration'=>$h8],  // gap bucket, no values
            (object)['timestamp'=>strtotime('2026-11-25 08:00')*1000,'duration'=>$h8,'rxBytes'=>100,'txBytes'=>50],
        ];
        // Like the controller: only buckets up to the requested end
        preg_match('/end=(\d+)/', $p, $em);
        return [(object)['siteId'=>'abc123','series'=>array_values(array_filter($all, function ($b) use ($em) { return $b->timestamp <= $em[1]; }))]];
    }
}
$c = new Stub();
$d = fetch_modern_wan_stats($c, 'default', 'daily');
assert(count($d) == 3);
assert($d[0]['wan-rx_bytes'] == 100 && $d[0]['time'] == strtotime('2026-11-25')*1000);
assert($d[1]['wan-rx_bytes'] == 30 && $d[1]['wan-tx_bytes'] == 5 && $d[1]['time'] == strtotime('2026-12-20')*1000);
assert($d[2]['wan-rx_bytes'] == 5 && $d[2]['time'] == strtotime('2026-12-21')*1000);
assert(count($c->paths) == 1 && strpos($c->paths[0], "period=MONTH") !== false && strpos($c->paths[0], rawurlencode("siteId.eq('abc123')")) !== false);
assert(count(fetch_modern_wan_stats($c, 'default', 'hourly')) == 5);
assert(fetch_modern_wan_stats($c, 'nosuchsite', 'daily') === false);
assert(fetch_modern_wan_stats($c, 'default', 'bogus') === false);
$c->paths = [];
$mo = fetch_modern_wan_stats($c, 'default', 'monthly');
assert(count($c->paths) == 2);  // second page holds only the shared edge bucket, so paging stops
assert(count($mo) == 2 && $mo[0]['wan-rx_bytes'] == 100 && $mo[1]['wan-rx_bytes'] == 35 && $mo[1]['wan-tx_bytes'] == 6);
assert($mo[1]['time'] == strtotime('2026-12-15')*1000);
echo "selfcheck OK\n";
