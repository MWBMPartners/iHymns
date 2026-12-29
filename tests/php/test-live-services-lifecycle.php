<?php
/**
 * iHymns - church service length and ending, over real HTTP (#2423, phases 1 and 2, D-135)
 *
 * ELI5: plays the awkward parts of a service's life: no planned time, set up early, set up for a time
 * that has already gone, the leader's phone going to sleep, the service running past its planned end while
 * the leader is still at it, 30 quiet minutes, the three-hour hard stop, "Add time", and the "ending soon"
 * warning phones get. Needs IHYMNS_TEST_DSN; prints SKIP loudly without it.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

$ctx = lh_boot('ihymns_t2423_life');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = lh_seed($ctx); $T = $seed['token']; $db = $ctx['db'];
$today = gmdate('Y-m-d');
$q = static function (string $sql) use ($db) { return $db->query($sql)->fetch_assoc(); };
$joinPhone = static function (string $code, string $dev, string $ip = '10.9.9.9') use ($ctx): string {
    $r = lh_call($ctx, 'alpha', 'service_join', ['body' => ['code' => $code, 'presenceDeviceId' => $dev], 'ip' => $ip]);
    return (string)($r['data']['presenceToken'] ?? '');
};
$poll = static fn(string $tok) => lh_call($ctx, 'alpha', 'service_poll', ['query' => '&presenceToken=' . $tok . '&since=0', 'ip' => '10.9.9.' . random_int(1, 200)]);
try {
    /* R1: no planned time = about 2 hours from now (was 90 minutes counted from a 10:00 placeholder) */
    $s = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    $sid = (int)$s['data']['sessionId']; $mins = (strtotime($s['data']['occurrenceEnd'] . ' UTC') - time()) / 60;
    ok($mins > 115 && $mins <= 121, "R1: an unplanned service runs about 2 hours (got " . round($mins) . " min)");
    $s2 = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'occurrenceDate' => $today, 'durationMins' => 45]]);
    $m2 = (strtotime($s2['data']['occurrenceEnd'] . ' UTC') - time()) / 60;
    ok($m2 > 40 && $m2 <= 46, 'R1: the leader can choose a different length');

    /* R3: set up early for a service that ends 6 hours from now - not cut to 4 hours */
    $startLocal = gmdate('H:i:s', time() + 5 * 3600);
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, StartTime, DurationMins, RecurrenceKind, TimeZone) VALUES (1, 1, 1, 'Evening', '$startLocal', 60, 'one_off', 'UTC')");
    $dateOfStart = gmdate('Y-m-d', time() + 5 * 3600);
    $e = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'scheduleId' => 1, 'occurrenceDate' => $dateOfStart]]);
    $hrs = (strtotime($e['data']['occurrenceEnd'] . ' UTC') - time()) / 3600;
    ok($e['status'] === 200 && $hrs > 5.9 && $hrs < 6.1, "R3: early set-up keeps the real planned end (got " . round($hrs, 2) . " h)");

    /* R4: a service whose time is long past is refused in plain words */
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, StartTime, DurationMins, RecurrenceKind, TimeZone) VALUES (2, 1, 1, 'Morning', '09:00:00', 60, 'one_off', 'UTC')");
    $old = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'scheduleId' => 2, 'occurrenceDate' => gmdate('Y-m-d', time() - 3 * 86400)]]);
    ok($old['status'] === 422 && ($old['data']['reason'] ?? '') === 'occurrence_past' && ($old['data']['error'] ?? '') !== '', 'R4: a past scheduled service is refused with occurrence_past');
    $oldAd = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'occurrenceDate' => gmdate('Y-m-d', time() - 5 * 86400)]]);
    ok($oldAd['status'] === 422, 'R4: an unplanned start for an old date is refused');

    /* the service we run the rest of the test on */
    $s = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    $sid = (int)$s['data']['sessionId']; $code = (string)$s['data']['code'];
    $tok = $joinPhone($code, 'dev-life-00000001'); $tok2 = $joinPhone($code, 'dev-life-00000002');
    ok(strlen($tok) === 43, 'a phone joins');

    /* R8: the leader's device being quiet for ten minutes does not end the service for phones */
    $db->query("UPDATE tblLiveFollowSessions SET LastHeartbeatAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE Id = $sid");
    ok(($poll($tok)['data']['active'] ?? null) === true, 'R8: a sleeping leader device does not end the service');

    /* ending soon: 90 seconds left */
    $db->query("UPDATE tblLiveFollowSessions SET ExpiresAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 90 SECOND), PlannedEndAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 90 SECOND) WHERE Id = $sid");
    $db->query("UPDATE tblServicePresence SET ExpiresAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 90 SECOND) WHERE SessionId = $sid");
    $p = $poll($tok);
    ok(($p['data']['endingSoon'] ?? false) === true && isset($p['data']['endsAt']) && ($p['data']['endsInSeconds'] ?? 999) <= 90, 'phones are told the service is ending soon');

    /* the leader acts near the planned end: the service moves on 30 minutes, phones with it */
    $b = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-2']]);
    $row = $q("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), ExpiresAt) AS m FROM tblLiveFollowSessions WHERE Id = $sid");
    $prow = $q("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), ExpiresAt) AS m FROM tblServicePresence WHERE PresenceToken = '$tok'");
    ok($b['status'] === 200 && (int)$row['m'] >= 28 && (int)$row['m'] <= 30, 'an active leader keeps the service open for 30 more minutes');
    ok((int)$prow['m'] >= 28, 'joined phones move on with it');
    $p = $poll($tok);
    ok(($p['data']['active'] ?? null) === true && ($p['data']['endingSoon'] ?? true) === false, 'phones stop seeing ending soon after the extension');

    /* #2423 review fixes (D-141): service_code_current carries the place and the church's licence number ONLY with the
       church service extras ON for the site, and the number only when the screen asks for it (&licence=1). */
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'church_service_extras_channels'");
    $c0 = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $T, 'query' => '&sessionId=' . $sid . '&licence=1']);
    ok($c0['status'] === 200 && !array_key_exists('current', $c0['data']) && !array_key_exists('ccliNumber', $c0['data']), 'extras OFF: the answer has no place and no licence number, even when asked');
    $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('church_service_extras_channels', 'alpha') ON DUPLICATE KEY UPDATE SettingValue = 'alpha'");
    $c1 = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $T, 'query' => '&sessionId=' . $sid]);
    ok($c1['status'] === 200 && isset($c1['data']['current']) && !array_key_exists('ccliNumber', $c1['data']), 'extras ON: the place is there, the licence number is NOT sent unless asked for');
    $c2 = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $T, 'query' => '&sessionId=' . $sid . '&licence=1']);
    ok($c2['status'] === 200 && array_key_exists('ccliNumber', $c2['data']), 'extras ON and asked: the licence number field is there (null when the church holds none)');
    $c3 = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $seed['token2'], 'query' => '&sessionId=' . $sid . '&licence=1']);
    ok($c3['status'] === 403 && !array_key_exists('ccliNumber', $c3['data']), 'a non-leader never gets the licence number');
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'church_service_extras_channels'");

    /* far from the end the leader's actions change nothing */
    $before = $q("SELECT ExpiresAt FROM tblLiveFollowSessions WHERE Id = $sid")['ExpiresAt'];
    lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);
    ok($q("SELECT ExpiresAt FROM tblLiveFollowSessions WHERE Id = $sid")['ExpiresAt'] === $before, 'a change far from the end does not move the end');

    /* hard stop: never beyond 3 hours after the planned end */
    $db->query("UPDATE tblLiveFollowSessions SET PlannedEndAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 170 MINUTE), ExpiresAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE Id = $sid");
    lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-1']]);
    $row = $q("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), ExpiresAt) AS m FROM tblLiveFollowSessions WHERE Id = $sid");
    ok((int)$row['m'] >= 8 && (int)$row['m'] <= 10, 'the hard stop (3 hours after the plan) caps the extension (got ' . $row['m'] . ' min)');

    /* Add time: moves on, capped at the hard stop */
    $add = lh_call($ctx, 'alpha', 'service_session_extend', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'minutes' => 60]]);
    ok($add['status'] === 200 && !empty($add['data']['atHardStop']), 'Add time is capped at the hard stop and says so');
    $db->query("UPDATE tblLiveFollowSessions SET PlannedEndAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), ExpiresAt = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE) WHERE Id = $sid");
    $add = lh_call($ctx, 'alpha', 'service_session_extend', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'minutes' => 30]]);
    $row = $q("SELECT TIMESTAMPDIFF(MINUTE, UTC_TIMESTAMP(), ExpiresAt) AS m FROM tblLiveFollowSessions WHERE Id = $sid");
    ok($add['status'] === 200 && (int)$row['m'] >= 38 && (int)$row['m'] <= 40 && empty($add['data']['atHardStop']), 'Add time moves the end on by the minutes asked');
    $stranger = lh_call($ctx, 'alpha', 'service_session_extend', ['bearer' => $seed['token2'], 'body' => ['sessionId' => $sid, 'minutes' => 30]]);
    ok($stranger['status'] === 403 && ($stranger['data']['reason'] ?? '') === 'not_authorised', 'someone who is not a leader cannot add time');

    /* 30 quiet minutes: it has ended. Phones and leader both get a clear answer */
    $db->query("UPDATE tblLiveFollowSessions SET ExpiresAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE Id = $sid");
    $db->query("UPDATE tblServicePresence SET ExpiresAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE SessionId = $sid");
    $p = $poll($tok2);
    ok(($p['data']['active'] ?? null) === false && ($p['data']['reason'] ?? '') === 'service_ended', 'phones are told the service has ended (reason service_ended)');
    $b = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'songId' => 'CP-2']]);
    ok($b['status'] === 404 && ($b['data']['reason'] ?? '') === 'session_ended', 'the leader\'s change is refused with session_ended once it is over');
    $cur = lh_call($ctx, 'alpha', 'service_code_current', ['bearer' => $T, 'query' => '&sessionId=' . $sid]);
    ok($cur['status'] === 409 && ($cur['data']['reason'] ?? '') === 'session_ended', 'the leader\'s screen is told it ended (not left looking live)');
    $act = $q("SELECT IsActive FROM tblLiveFollowSessions WHERE Id = $sid");
    ok((int)$act['IsActive'] === 0, 'a service past its end is closed');
    $add = lh_call($ctx, 'alpha', 'service_session_extend', ['bearer' => $T, 'body' => ['sessionId' => $sid, 'minutes' => 30]]);
    ok($add['status'] === 409 && ($add['data']['reason'] ?? '') === 'session_ended', 'an ended service cannot be extended');

    /* other refusals are NOT "ended" */
    $s = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $T, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    $sid2 = (int)$s['data']['sessionId'];
    $bad = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $T, 'body' => ['sessionId' => $sid2, 'songId' => 'ZZ-999']]);
    ok($bad['status'] === 400 && ($bad['data']['reason'] ?? '') === 'unknown_song', 'an unknown song is a 400 unknown_song, not "ended"');
    $np = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $seed['token2'], 'body' => ['sessionId' => $sid2, 'songId' => 'CP-1']]);
    ok($np['status'] === 403 && ($np['data']['reason'] ?? '') === 'not_authorised', 'a non-leader is a 403 not_authorised, not "ended"');
} finally {
    lh_stop($ctx);
}
echo "live services lifecycle: $pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
