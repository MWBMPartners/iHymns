<?php
/**
 * iHymns - the API refuses a musician link that is not http or https, with a clear message
 *
 * ELI5: starts a throw-away copy of the site and asks the API to add and to update a
 * musician with a link that is not a web address. Both must say why (400) and save
 * nothing, not answer with a blank "could not" error (500).
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

$ctx = lh_boot('ihymns_api_muslink');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$T = lh_seed($ctx)['token'];
$db = $ctx['db'];
try {
    $db->query("INSERT INTO tblMusicians (Id, Name, Slug, Notes) VALUES (900, 'Stored Person', 'stored-person', 'as stored')");
    $links = [['type' => 'website', 'url' => 'ftp://example.test/files']];
    $state = fn() => [
        $db->query('SELECT Name, Notes FROM tblMusicians ORDER BY Id')->fetch_all(MYSQLI_ASSOC),
        (int)$db->query('SELECT COUNT(*) FROM tblMusicianExternalLinks')->fetch_row()[0],
    ];
    $before = $state();
    foreach (['admin_musician_add' => ['name' => 'New Person'],
              'admin_musician_update' => ['id' => 900, 'name' => 'Stored Person', 'notes' => 'changed']] as $action => $body) {
        $r = lh_call($ctx, 'alpha', $action, ['bearer' => $T, 'body' => $body + ['links' => $links]]);
        ok($r['status'] === 400, "$action: a link that is not http or https is a 400 (got {$r['status']})");
        ok(str_contains((string)($r['data']['error'] ?? ''), 'http://') && str_contains((string)($r['data']['error'] ?? ''), 'ftp://example.test/files'), "$action: the message says what to correct");
        ok($state() === $before, "$action: nothing is saved");
    }
} finally {
    lh_stop($ctx);
}
echo "api musician link address: {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
