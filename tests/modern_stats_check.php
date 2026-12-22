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
    function stat_sysinfo() { return [(object)['timezone'=>'America/Chicago']]; }
    function list_sites() { return [(object)['name'=>'other','_id'=>'x'], (object)['name'=>'default','_id'=>'abc123']]; }
    function custom_api_request($p) {
        $this->paths[] = $p;
        $t = strtotime('2026-12-20 00:00') * 1000; $h8 = 8*3600*1000;
        return [(object)['siteId'=>'abc123','series'=>[
            (object)['timestamp'=>$t+3*$h8,'duration'=>$h8,'rxBytes'=>5,'txBytes'=>1],
            (object)['timestamp'=>$t,'duration'=>$h8,'rxBytes'=>10,'txBytes'=>2],
            (object)['timestamp'=>$t+$h8,'duration'=>$h8,'rxBytes'=>20,'txBytes'=>3],
            (object)['timestamp'=>$t+2*$h8,'duration'=>$h8],  // gap bucket, no values
        ]]];
    }
}
$c = new Stub();
$d = fetch_modern_wan_stats($c, 'default', 'daily');
assert(count($d) == 2);
assert($d[0]['wan-rx_bytes'] == 30 && $d[0]['wan-tx_bytes'] == 5 && $d[0]['time'] == strtotime('2026-12-20')*1000);
assert($d[1]['wan-rx_bytes'] == 5 && $d[1]['time'] == strtotime('2026-12-21')*1000);
assert(strpos($c->paths[0], "period=MONTH") !== false && strpos($c->paths[0], rawurlencode("siteId.eq('abc123')")) !== false);
assert(count(fetch_modern_wan_stats($c, 'default', 'hourly')) == 4);
assert(fetch_modern_wan_stats($c, 'nosuchsite', 'daily') === false);
assert(fetch_modern_wan_stats($c, 'default', 'bogus') === false);
fetch_modern_wan_stats($c, 'default', 'monthly');
preg_match('/start=(\d+)/', end($c->paths), $sm);
$start = (new DateTime('@' . ($sm[1] / 1000)))->setTimezone(new DateTimeZone('America/Chicago'));
assert($start->format('d H:i:s') == '01 00:00:00');  // controller rejects month buckets not aligned to its local midnight
preg_match('/end=(\d+)/', end($c->paths), $em);
$end = (new DateTime('@' . ($em[1] / 1000)))->setTimezone(new DateTimeZone('America/Chicago'));
assert($end->format('d H:i:s') == '01 00:00:00' && $end->getTimestamp() > time());
echo "selfcheck OK\n";
