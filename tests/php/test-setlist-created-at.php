<?php

declare(strict_types=1);

/**
 * iHymns — a set list's creation date with a time zone mark can be saved (#2575)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the website dates a new set list like 2027-01-01T13:01:23.546Z. A strict
 * database (MySQL 8.4 as shipped, MariaDB 11.4) refuses that spelling, so the
 * whole save answered 500. This sends real sync requests with every spelling.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-setlist-created-at.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0: NOT RUN.
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

/* The website really does send the Z form: if this stops being true, say so. */
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
ok('the website dates a new set list with toISOString()', str_contains((string)file_get_contents($web . '/js/modules/setlist.js'), 'createdAt: new Date().toISOString()'));

$ctx = lh_boot('ihymns_t2575_created_at');
if ($ctx === null) {
    echo "  SKIP  no database - the request tests are NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
$db = $ctx['db'];
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
/* Refuse bad dates whatever this server's default is, as MySQL 8.4 does out of the box. */
$db->query("SET GLOBAL sql_mode = CONCAT_WS(',', @@GLOBAL.sql_mode, 'STRICT_TRANS_TABLES')");
$seed = lh_seed($ctx);

$n = 0;
/** Push one new list with this createdAt; returns [status, what the database holds as a Unix time, raw]. */
$save = static function (mixed $createdAt) use ($ctx, $seed, $db, &$n): array {
    $id = 'list-' . (++$n);
    $r = lh_call($ctx, 'alpha', 'user_setlists_sync', ['bearer' => $seed['token'], 'body' => [
        'mode' => 'merge', 'deleted' => [],
        'setlists' => [['id' => $id, 'name' => 'Sunday', 'songs' => [], 'createdAt' => $createdAt]],
    ]]);
    $row = $db->query("SELECT UNIX_TIMESTAMP(CreatedAt), UNIX_TIMESTAMP() FROM tblUserSetlists WHERE SetlistId = '{$id}'")->fetch_row();
    return [$r['status'], $row === null ? null : (int)$row[0], $row === null ? 0 : (int)$row[1], substr($r['raw'], 0, 200)];
};

$instant = gmmktime(13, 1, 23, 1, 1, 2027);
foreach (['2027-01-01T13:01:23.546Z', '2027-01-01T13:01:23Z', '2027-01-01T13:01:23+00:00',
          '2027-01-01T14:01:23.546+01:00', '2027-01-01T08:31:23-0430'] as $sent) {
    [$status, $stored, , $raw] = $save($sent);
    ok("{$sent} is saved as that moment", $status === 200 && $stored === $instant, "status {$status}, stored " . var_export($stored, true) . " {$raw}");
}

/* The server's own spelling (what it hands back to apps) is stored unchanged. */
[$status] = $save('2026-03-04 05:06:07');
ok('the server\'s own spelling is kept as written', $status === 200
    && (string)$db->query("SELECT CreatedAt FROM tblUserSetlists WHERE SetlistId = 'list-{$n}'")->fetch_row()[0] === '2026-03-04 05:06:07');

/* Anything unreadable is dated now instead of refusing the whole save. */
foreach (['', 'yesterday', '2027-02-30T10:00:00Z', '2027-01-01T25:00:00Z', '1969-01-01T00:00:00Z', '2040-01-01 00:00:00', 12345, ['x'], null] as $sent) {
    [$status, $stored, $now, $raw] = $save($sent);
    ok(json_encode($sent) . ' is dated now', $status === 200 && $stored !== null && abs($now - $stored) < 60, "status {$status} {$raw}");
}

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
