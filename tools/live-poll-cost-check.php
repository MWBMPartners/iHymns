<?php
/**
 * iHymns - how much does a congregation of phones cost the database? (#2423, phase 4)
 *
 * ELI5: joins N pretend phones to one church service on a throw-away database, has each poll P times,
 * and reports how many rows the polling wrote and how long a poll took. A single small test server is NOT a real
 * host: use the row counts (they do not depend on the machine), treat the times as a rough guide only.
 *
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tools/live-poll-cost-check.php [phones] [polls]
 */
require_once dirname(__DIR__) . '/tests/php/lib/live_http_harness.php';
$phones = max(1, (int)($argv[1] ?? 50)); $polls = max(1, (int)($argv[2] ?? 10));
$ctx = lh_boot('ihymns_t2423_cost');
if ($ctx === null) { echo "NOT RUN: no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
try {
    $seed = lh_seed($ctx); $db = $ctx['db'];
    $s = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $seed['token'], 'body' => ['venueId' => 1, 'occurrenceDate' => gmdate('Y-m-d')]]);
    $tokens = [];
    for ($i = 0; $i < $phones; $i++) {
        $j = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $s['data']['code'], 'presenceDeviceId' => sprintf('dev-cost-%08d', $i)], 'ip' => '10.7.7.7']);
        $tokens[] = (string)($j['data']['presenceToken'] ?? '');
    }
    $count = static fn(string $t) => (int)$db->query("SELECT COUNT(*) FROM `$t`")->fetch_row()[0];
    $la0 = $count('tblLoginAttempts'); $rr0 = $count('tblReadRateLimit');
    $ms = []; $limited = 0;
    for ($p = 0; $p < $polls; $p++) {
        foreach ($tokens as $tok) {
            $t0 = microtime(true);
            $r = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tok . '&since=0', 'ip' => '10.7.7.7']);
            $ms[] = (microtime(true) - $t0) * 1000;
            if ($r['status'] === 429) { $limited++; }
        }
    }
    sort($ms);
    printf("phones=%d polls each=%d total polls=%d\n", $phones, $polls, count($ms));
    printf("rows written to the login-attempts table by polling: %d (was one per poll)\n", $count('tblLoginAttempts') - $la0);
    printf("rows in the per-minute counter: %d (about one per phone per minute)\n", $count('tblReadRateLimit') - $rr0);
    printf("polls refused as too many: %d\n", $limited);
    printf("poll time ms: median %.1f, 95th %.1f (small single-threaded test server, rough guide only)\n", $ms[(int)(count($ms) * 0.5)], $ms[(int)(count($ms) * 0.95)]);
} finally { lh_stop($ctx); }
