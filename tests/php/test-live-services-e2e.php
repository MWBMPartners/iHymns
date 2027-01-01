<?php
/**
 * iHymns - live services, start to finish, over real HTTP (#2423, phase 0)
 *
 * ELI5: starts two real copies of the site (alpha and live) on a throw-away database
 * and plays both kinds of live session the way people do: a leader starts, phones join
 * with the code, the leader changes song, the phones see it, the leader ends. It also
 * tries the wrong turns (wrong kind of code, bad letters, old code, the other site)
 * and checks that each one gets a plain message with a machine reason word.
 *
 * Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 * USAGE: IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-live-services-e2e.php
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

$ctx = lh_boot('ihymns_t2423_e2e');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = lh_seed($ctx);
$T = $seed['token'];
$today = gmdate('Y-m-d');
try {
    /* ---- Go Live (quick) ---- */
    $c = lh_call($ctx, 'alpha', 'live_follow_create', ['bearer' => $T, 'body' => ['songId' => 'CP-1']]);
    $goCode = (string)($c['data']['code'] ?? '');
    ok($c['status'] === 200 && strlen($goCode) === 6, 'Go Live: create gives a 6-character code');
    $j = lh_call($ctx, 'alpha', 'live_follow_join', ['query' => '&code=' . rawurlencode($goCode), 'ip' => '10.1.1.1']);
    ok($j['status'] === 200 && !empty($j['data']['ok']), 'Go Live: a phone joins with the code');
    $jl = lh_call($ctx, 'alpha', 'live_follow_join', ['query' => '&code=' . rawurlencode(' ' . strtolower(substr($goCode, 0, 3)) . ' ' . strtolower(substr($goCode, 3))), 'ip' => '10.1.1.2']);
    ok($jl['status'] === 200, 'Go Live: lower case and spaces are accepted');
    /* A session nobody has changed yet is at revision 0: a joiner must still be able to ask for it (since=-1). */
    $p0 = lh_call($ctx, 'alpha', 'live_follow_poll', ['query' => '&code=' . $goCode . '&since=-1', 'ip' => '10.1.1.1']);
    ok(($p0['data']['changed'] ?? false) === true && ($p0['data']['revision'] ?? null) === 0 && ($p0['data']['currentSongId'] ?? '') === 'CP-1', 'Go Live: since=-1 gives the first song at revision 0');
    $u = lh_call($ctx, 'alpha', 'live_follow_update', ['bearer' => $T, 'body' => ['code' => $goCode, 'songId' => 'CP-2']]);
    ok($u['status'] === 200, 'Go Live: the leader changes song');
    $p = lh_call($ctx, 'alpha', 'live_follow_poll', ['query' => '&code=' . $goCode . '&since=0', 'ip' => '10.1.1.1']);
    ok(($p['data']['currentSongId'] ?? '') === 'CP-2', 'Go Live: the phone sees the new song');
    $wc = lh_call($ctx, 'production', 'live_follow_join', ['query' => '&code=' . rawurlencode($goCode), 'ip' => '10.1.1.3']);
    ok($wc['status'] === 404 && ($wc['data']['reason'] ?? '') === 'wrong_channel', 'Go Live: a code from the other site says wrong site');
    $e = lh_call($ctx, 'alpha', 'live_follow_leave', ['bearer' => $T, 'body' => ['code' => $goCode]]);
    $after = lh_call($ctx, 'alpha', 'live_follow_join', ['query' => '&code=' . rawurlencode($goCode), 'ip' => '10.1.1.4']);
    ok($after['status'] === 404, 'Go Live: joining after the end fails');

    /* ---- Church service ---- */
    $s = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    $sid = (int)($s['data']['sessionId'] ?? 0); $svcCode = (string)($s['data']['code'] ?? '');
    ok($s['status'] === 200 && $sid > 0 && strlen($svcCode) === 6, 'Service: start gives a session and a 6-character code');
    $dev1 = 'dev-aaaaaaaa-0001'; $dev2 = 'dev-aaaaaaaa-0002';
    $a = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $svcCode, 'presenceDeviceId' => $dev1], 'ip' => '10.2.2.2']);
    $b = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $svcCode, 'presenceDeviceId' => $dev2], 'ip' => '10.2.2.2']);
    $tokA = (string)($a['data']['presenceToken'] ?? ''); $tokB = (string)($b['data']['presenceToken'] ?? '');
    ok($a['status'] === 200 && strlen($tokA) === 43 && $b['status'] === 200 && strlen($tokB) === 43, 'Service: two phones on one network address both join');
    $p0 = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tokA . '&since=-1', 'ip' => '10.2.2.2']);
    ok(($p0['data']['changed'] ?? false) === true && ($p0['data']['revision'] ?? null) === 0, 'Service: since=-1 gives the first picture at revision 0');
    $bc = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);
    ok($bc['status'] === 200, 'Service: the leader changes song (status ' . $bc['status'] . ')');
    foreach ([[$tokA, 'A'], [$tokB, 'B']] as [$tk, $n]) {
        $pp = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tk . '&since=0', 'ip' => '10.2.2.2']);
        ok(($pp['data']['currentSongId'] ?? '') === 'CP-3', "Service: phone $n sees the new song");
    }
    $x = lh_call($ctx, 'production', 'service_poll', ['query' => '&presenceToken=' . $tokA . '&since=0', 'ip' => '10.2.2.2']);
    ok(($x['data']['active'] ?? null) === false, 'Service: the other site cannot follow this session');
    $xj = lh_call($ctx, 'production', 'service_join', ['body' => ['code' => $svcCode, 'presenceDeviceId' => 'dev-aaaaaaaa-0009'], 'ip' => '10.2.2.9']);
    ok($xj['status'] === 404 && ($xj['data']['reason'] ?? '') === 'wrong_channel', 'Service: the other site says wrong site');

    /* per-phone poll limit: one phone cannot use up another phone's budget on the same network address */
    /* 90 polls: the limit is 40 a minute in a counter that resets on the minute, so even if the run straddles
       a minute change at least one of them is refused (two windows of 40 admit at most 80). */
    $sawLimit = false;
    for ($i = 0; $i < 90; $i++) { $r = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tokA . '&since=0', 'ip' => '10.2.2.2']); if ($r['status'] === 429) { $sawLimit = true; } }
    $other = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tokB . '&since=0', 'ip' => '10.2.2.2']);
    ok($sawLimit && $other['status'] === 200, 'Service: polling limit is per phone, not per network address');

    /* ---- #2423: the big screen (a projector) joins on its own pass and sees a change made by a second leader ---- */
    $pj = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $svcCode, 'presenceDeviceId' => 'dev-aaaaaaaa-0100-screen', 'role' => 'projector'], 'ip' => '10.6.6.6']);
    $tokP = (string)($pj['data']['presenceToken'] ?? '');
    ok($pj['status'] === 200 && strlen($tokP) === 43, 'Screen: a projector joins with the code and gets its own pass');
    ok(($pj['data']['currentSongId'] ?? '') === 'CP-3', 'Screen: it starts on the song the service is on');
    $rev0 = (int)($pj['data']['revision'] ?? 0);
    /* a second leader's device (the same signed-in person, a different device) moves the service on, with the set-list place */
    $lead2 = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-2', 'componentIndex' => 0,
        'state' => ['run' => ['position' => 2, 'total' => 5, 'showOrder' => true, 'current' => ['kind' => 'song'], 'next' => ['kind' => 'song', 'songId' => 'CP-1']]]]]);
    ok($lead2['status'] === 200, 'Screen: the second leader changes song with a set-list place');
    $pp2 = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tokP . '&since=' . $rev0, 'ip' => '10.6.6.6']);
    ok(($pp2['data']['changed'] ?? false) === true && ($pp2['data']['currentSongId'] ?? '') === 'CP-2', 'Screen: the projector sees the second leader\'s change');
    ok((($pp2['data']['state']['run']['position'] ?? 0) === 2) && (($pp2['data']['state']['run']['total'] ?? 0) === 5), 'Screen: and the place (song 2 of 5)');
    ok(!str_contains(json_encode($pp2['data']['state'] ?? []), 'CP-1'), 'Screen: the next song\'s id is never sent to a screen');
    $cue = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => null, 'componentIndex' => null,
        'state' => ['run' => ['position' => 3, 'total' => 5, 'current' => ['kind' => 'cue', 'label' => 'Prayer']]]]]);
    $pp3 = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tokP . '&since=' . (int)($pp2['data']['revision'] ?? 0), 'ip' => '10.6.6.6']);
    ok($cue['status'] === 200 && ($pp3['data']['changed'] ?? false) === true && array_key_exists('currentSongId', $pp3['data']) && $pp3['data']['currentSongId'] === null && ($pp3['data']['state']['run']['current']['label'] ?? '') === 'Prayer', 'Screen: a step card (no song) reaches the projector');
    $bcBack = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);

    /* ---- #2436: two leaders at once. A change that says which state number it is based on is refused when the service
       has moved; one that sends no number works as before (a new song always wins). ---- */
    $row = fn() => $ctx['db']->query("SELECT CurrentSongId, CurrentComponentIndex, StateJson, StateRevision, ExpiresAt, LastHeartbeatAt FROM tblLiveFollowSessions WHERE Id = $sid")->fetch_assoc();
    $send = fn(array $extra, string $song = 'CP-3') => lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => $song] + $extra]);
    $rv = (int)$row()['StateRevision'];
    sleep(1); /* so a wrongly made write would show in LastHeartbeatAt */
    $before = $row();
    $stale = $send(['expectedRevision' => $rv - 1], 'CP-1');
    ok($stale['status'] === 409 && ($stale['data']['reason'] ?? '') === 'state_moved' && ($stale['data']['ok'] ?? null) === false, 'Two leaders: an out-of-date number is refused with 409 state_moved (got ' . $stale['status'] . ')');
    ok($row() === $before, 'Two leaders: and the refused change alters nothing on the row');
    $future = $send(['expectedRevision' => $rv + 5], 'CP-1');
    ok($future['status'] === 409 && $row() === $before, 'Two leaders: a number ahead of the service is refused too');
    $right = $send(['expectedRevision' => $rv], 'CP-1');
    ok($right['status'] === 200 && ($right['data']['revision'] ?? 0) === $rv + 1 && $row()['CurrentSongId'] === 'CP-1', 'Two leaders: the right number works');
    $none = $send([], 'CP-2');
    ok($none['status'] === 200 && ($none['data']['revision'] ?? 0) === $rv + 2, 'Two leaders: no number works as before');
    $before = $row();
    foreach ([['a word', 'x'], ['a number in quotes', (string)($rv + 2)], ['a fraction', 1.5], ['a negative number', -1], ['nothing (null)', null], ['true', true], ['a list', [1]]] as [$what, $bad]) {
        $b2 = $send(['expectedRevision' => $bad], 'CP-1');
        ok($b2['status'] === 400 && ($b2['data']['reason'] ?? '') === 'bad_revision' && $row() === $before, "Two leaders: $what is a 400 bad_revision and changes nothing (got " . $b2['status'] . ')');
    }
    /* the leader screen reads the number with the rest of "where is the service" (only while the extras are on) */
    $off = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $T, 'query' => '&sessionId=' . $sid]);
    ok($off['status'] === 200 && !isset($off['data']['current']), 'Two leaders: with the church service extras off the answer is unchanged');
    $ctx['db']->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('church_service_extras_channels', 'alpha') ON DUPLICATE KEY UPDATE SettingValue = 'alpha'");
    $on = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $T, 'query' => '&sessionId=' . $sid]);
    ok(($on['data']['current']['revision'] ?? null) === $rv + 2, 'Two leaders: service_code_current gives the state number (got ' . json_encode($on['data']['current']['revision'] ?? null) . ')');
    $ctx['db']->query("DELETE FROM tblAppSettings WHERE SettingKey = 'church_service_extras_channels'");
    $send([], 'CP-3');

    /* ---- wrong turns ---- */
    $cases = [
        ['', 400, 'empty'], ['ABC', 400, 'wrong_length'], ['ABCDEFG', 400, 'wrong_length'], ['AB1OIL', 400, 'bad_characters'],
    ];
    foreach ($cases as [$code, $st, $why]) {
        $g = lh_call($ctx, 'alpha', 'live_follow_join', ['query' => '&code=' . rawurlencode($code), 'ip' => '10.3.3.3']);
        $v = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $code, 'presenceDeviceId' => 'dev-bbbbbbbb-0001'], 'ip' => '10.3.3.3']);
        ok($g['status'] === $st && ($g['data']['reason'] ?? '') === $why && ($g['data']['error'] ?? '') !== '', "Go Live join, code '$code' -> $why");
        ok($v['status'] === $st && ($v['data']['reason'] ?? '') === $why && ($v['data']['error'] ?? '') !== '', "Service join, code '$code' -> $why");
    }
    $cross = lh_call($ctx, 'alpha', 'live_follow_join', ['query' => '&code=' . rawurlencode($svcCode), 'ip' => '10.3.3.4']);
    ok($cross['status'] === 404 && ($cross['data']['reason'] ?? '') === 'service_code', 'A church-service code typed into Go Live is recognised');
    $nope = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => 'ZZZZZZ', 'presenceDeviceId' => 'dev-bbbbbbbb-0002'], 'ip' => '10.3.3.5']);
    ok($nope['status'] === 404 && ($nope['data']['reason'] ?? '') === 'code_not_active', 'An unknown church-service code says it is not active');

    /* an old code after two rotations */
    $r1 = lh_call($ctx, 'alpha', 'service_code_rotate', ['bearer' => $T, 'body' => ['sessionId' => $sid]]);
    $r2 = lh_call($ctx, 'alpha', 'service_code_rotate', ['bearer' => $T, 'body' => ['sessionId' => $sid]]);
    $old = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $svcCode, 'presenceDeviceId' => 'dev-bbbbbbbb-0003'], 'ip' => '10.3.3.6']);
    ok($old['status'] === 404 && ($old['data']['reason'] ?? '') === 'code_not_active', 'Service: an old rotated-away code says it is not active');
    $newCode = (string)($r2['data']['code'] ?? '');
    $okNew = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $newCode, 'presenceDeviceId' => 'dev-bbbbbbbb-0004'], 'ip' => '10.3.3.7']);
    ok($okNew['status'] === 200, 'Service: the current code still works after rotating');

    /* a service past its planned end */
    $pastEnd = gmdate('Y-m-d H:i:s', time() - 600);
    $ctx['db']->query("UPDATE tblLiveFollowSessions SET ExpiresAt = '$pastEnd' WHERE Id = $sid");
    $late = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $newCode, 'presenceDeviceId' => 'dev-bbbbbbbb-0005'], 'ip' => '10.3.3.8']);
    ok($late['status'] === 410 && ($late['data']['reason'] ?? '') === 'service_ended', 'Service: joining past the planned end says the service has ended');
    $ctx['db']->query("UPDATE tblLiveFollowSessions SET ExpiresAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE Id = $sid");

    /* many successful joins from one network address never use up the limit (R12) */
    $allOk = true;
    for ($i = 0; $i < 130; $i++) {
        $g = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $newCode, 'presenceDeviceId' => sprintf('dev-cccccccc-%04d', $i)], 'ip' => '10.4.4.4']);
        if ($g['status'] !== 200) { $allOk = false; break; }
    }
    ok($allOk, 'Service: 130 phones on one network address all join');
    $c2 = lh_call($ctx, 'alpha', 'live_follow_create', ['bearer' => $T, 'body' => ['songId' => 'CP-1']]);
    $code2 = (string)($c2['data']['code'] ?? '');
    $allOk = true;
    for ($i = 0; $i < 130; $i++) {
        $g = lh_call($ctx, 'alpha', 'live_follow_join', ['query' => '&code=' . rawurlencode($code2), 'ip' => '10.5.5.5']);
        if ($g['status'] !== 200) { $allOk = false; break; }
    }
    ok($allOk, 'Go Live: 130 phones on one network address all join');

    $end = lh_call($ctx, 'alpha', 'service_session_end', ['bearer' => $T, 'body' => ['sessionId' => $sid]]);
    ok($end['status'] === 200, 'Service: the leader ends the service');
    $pe = lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tokB . '&since=0', 'ip' => '10.2.2.8']);
    ok(($pe['data']['active'] ?? null) === false, 'Service: phones see that it ended');
} finally {
    lh_stop($ctx);
}
echo "live services e2e: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
