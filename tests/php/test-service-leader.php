<?php
/**
 * iHymns - "Service leader" church role, proved over real requests (#2423, D-135)
 * ============================================================================
 * ELI5: a church admin can mark a member "Service leader". That person may start, drive and end that church's
 * services and nothing else. Admins keep working; ordinary members, and leaders of another church, are refused.
 *
 * Needs IHYMNS_TEST_DSN (like the other database tests); prints SKIP (NOT RUN) loudly without it.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

/* ---- Part A: the one role list and its labels (no database) ---- */
$repo = dirname(__DIR__, 2);
require_once $repo . '/appWeb/public_html/includes/organisation_validation.php';
ok(in_array('service_leader', ORG_MEMBER_ROLES, true), 'the role list names service_leader');
ok(orgMemberRoleLabel('service_leader') === 'Service leader', 'the plain label is "Service leader"');
ok(orgMemberRoleLabel('owner') === 'Owner' && orgMemberRoleLabel('nonsense') === 'nonsense', 'other labels, and unknown values pass through');
ok(str_contains((string)file_get_contents($repo . '/appWeb/public_html/js/modules/user-auth.js'), 'can_lead_services'), 'the web menu reads auth_me can_lead_services to show the Manage link to a Service leader');
ok(strlen('service_leader') <= 20, 'the value fits the Role column (VARCHAR(20))');

$ctx = lh_boot('ihymns_t2423_leader');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable. Part A: $pass passed, $fail failed.\n"; exit($fail ? 1 : 0); }
$seed = lh_seed($ctx);
$db = $ctx['db'];
$A = $seed['token'];                 /* user 1: site admin */
$today = gmdate('Y-m-d');
$mk = static function (int $id, string $name) use ($db): string {
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES ($id, '$name', '$name', '$name@example.test', 'h', 'user', 1)");
    $t = apiTokenMint($db, $id, null, 'password');
    return (string)(is_array($t) ? ($t['token'] ?? $t['Token'] ?? reset($t)) : $t);
};
try {
    $db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (2, 'Other Church', 'other-church')");
    $db->query("INSERT INTO tblOrgVenues (Id, OrgId, Name, TimeZone) VALUES (2, 2, 'Other Hall', 'UTC')");
    $adminTok  = $mk(10, 'churchadmin');
    $leaderTok = $mk(11, 'leaderone');
    $memberTok = $mk(12, 'plainmember');
    $otherTok  = $mk(13, 'otherleader');
    $db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId, Role) VALUES (10,1,'admin'),(11,1,'service_leader'),(12,1,'member'),(13,2,'service_leader')");

    /* ---- the shared core ---- */
    $GLOBALS['_mysqliConnection'] = $db;
    require_once $repo . '/appWeb/public_html/includes/db_mysql.php';
    $GLOBALS['_mysqliConnection'] = $db;
    require_once $repo . '/appWeb/public_html/includes/entitlements.php';
    ok(userIsServiceLeaderOf(11) === [1] && userIsServiceLeaderOf(12) === [] && userIsServiceLeaderOf(0) === [], 'userIsServiceLeaderOf: only the marked person, only their church');
    ok(userIsOrgAdminOf(11) === [], 'a Service leader is NOT an admin (no admin rights come with the mark)');
    ok(userCanLeadServicesOf(10) === [1] && userCanLeadServicesOf(11) === [1] && userCanLeadServicesOf(12) === [], 'userCanLeadServicesOf: admins and leaders, not members');

    /* ---- start ---- */
    $s = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $leaderTok, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    $sid = (int)($s['data']['sessionId'] ?? 0);
    ok($s['status'] === 200 && $sid > 0, 'a Service leader can start a service at their own church (status ' . $s['status'] . ')');
    $m = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $memberTok, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    ok($m['status'] === 403, 'an ordinary member is refused (status ' . $m['status'] . ')');
    $o = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $otherTok, 'body' => ['venueId' => 1, 'occurrenceDate' => $today]]);
    ok($o['status'] === 403, 'a leader of ANOTHER church is refused (status ' . $o['status'] . ')');
    $ad = lh_call($ctx, 'alpha', 'service_session_start', ['bearer' => $adminTok, 'body' => ['venueId' => 2, 'occurrenceDate' => $today]]);
    ok($ad['status'] === 403, 'a church admin still cannot start another church\'s service (status ' . $ad['status'] . ')');

    /* ---- drive, rotate, extend ---- */
    $b = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $leaderTok, 'body' => ['sessionId' => $sid, 'songId' => 'CP-2']]);
    ok($b['status'] === 200, 'the leader changes song (status ' . $b['status'] . ')');
    $bm = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $memberTok, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);
    ok($bm['status'] === 401 || $bm['status'] === 403, 'a member cannot change the song (status ' . $bm['status'] . ')');
    $bo = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $otherTok, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);
    ok($bo['status'] === 401 || $bo['status'] === 403, 'another church\'s leader cannot change the song (status ' . $bo['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'service_code_rotate', ['bearer' => $leaderTok, 'body' => ['sessionId' => $sid]]);
    ok($r['status'] === 200, 'the leader can rotate the code (status ' . $r['status'] . ')');
    $rm = lh_call($ctx, 'alpha', 'service_code_rotate', ['bearer' => $memberTok, 'body' => ['sessionId' => $sid]]);
    ok($rm['status'] === 403, 'a member cannot rotate the code');
    $ex = lh_call($ctx, 'alpha', 'service_session_extend', ['bearer' => $leaderTok, 'body' => ['sessionId' => $sid, 'minutes' => 15]]);
    ok($ex['status'] === 200 || $ex['status'] === 409, 'the leader can ask to add time (status ' . $ex['status'] . ')');
    $exm = lh_call($ctx, 'alpha', 'service_session_extend', ['bearer' => $memberTok, 'body' => ['sessionId' => $sid, 'minutes' => 15]]);
    ok($exm['status'] === 403, 'a member cannot add time');

    /* ---- the leader must NOT get admin-only powers ---- */
    $dk = lh_call($ctx, 'alpha', 'service_driver_key_mint', ['bearer' => $leaderTok, 'body' => ['orgId' => 1, 'label' => 'x']]);
    ok($dk['status'] === 403, 'a leader cannot make software keys (admin only) (status ' . $dk['status'] . ')');
    $ma = lh_call($ctx, 'alpha', 'org_admin_member_role_change', ['bearer' => $leaderTok, 'body' => ['org_id' => 1, 'user_id' => 12, 'member_role' => 'service_leader']]);
    ok($ma['status'] === 403, 'a leader cannot mark other leaders (status ' . $ma['status'] . ')');

    /* ---- marking someone: the API twin of the admin page ---- */
    $mark = lh_call($ctx, 'alpha', 'org_admin_member_role_change', ['bearer' => $adminTok, 'body' => ['org_id' => 1, 'user_id' => 12, 'member_role' => 'service_leader']]);
    ok($mark['status'] === 200, 'a church admin can mark a member as Service leader (status ' . $mark['status'] . ')');
    $nowLeader = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $memberTok, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);
    ok($nowLeader['status'] === 200, 'the newly marked person can drive the service at once (status ' . $nowLeader['status'] . ')');
    $unmark = lh_call($ctx, 'alpha', 'org_admin_member_role_change', ['bearer' => $adminTok, 'body' => ['org_id' => 1, 'user_id' => 12, 'member_role' => 'member']]);
    $gone = lh_call($ctx, 'alpha', 'service_broadcast', ['bearer' => $memberTok, 'body' => ['sessionId' => $sid, 'songId' => 'CP-3']]);
    ok($unmark['status'] === 200 && ($gone['status'] === 401 || $gone['status'] === 403), 'taking the mark away takes the power away at once (status ' . $gone['status'] . ')');
    $bad = lh_call($ctx, 'alpha', 'org_admin_member_role_change', ['bearer' => $adminTok, 'body' => ['org_id' => 1, 'user_id' => 12, 'member_role' => 'super_leader']]);
    ok($bad['status'] === 400, 'an unknown role is refused');
    $mk2 = lh_call($ctx, 'alpha', 'org_admin_member_role_change', ['bearer' => $memberTok, 'body' => ['org_id' => 1, 'user_id' => 12, 'member_role' => 'service_leader']]);
    ok($mk2['status'] === 403, 'a member cannot mark themselves');

    /* ---- the venue list (review S4): the API twin of the Lead a service page uses the SAME lookup ---- */
    $ov = lh_call($ctx, 'alpha', 'org_venues', ['bearer' => $leaderTok]);
    $ovIds = array_map(static fn($o) => (int)($o['id'] ?? $o['orgId'] ?? $o['Id'] ?? 0), $ov['data']['organisations'] ?? []);
    ok($ov['status'] === 200 && $ovIds === [1], 'a Service leader sees their own church and its venues in org_venues (got ' . json_encode($ovIds) . ')');
    $ovo = lh_call($ctx, 'alpha', 'org_venues', ['bearer' => $otherTok]);
    $ovoIds = array_map(static fn($o) => (int)($o['id'] ?? $o['orgId'] ?? $o['Id'] ?? 0), $ovo['data']['organisations'] ?? []);
    ok($ovoIds === [2], "another church's leader sees only their own church (got " . json_encode($ovoIds) . ')');
    $ovm = lh_call($ctx, 'alpha', 'org_venues', ['bearer' => $memberTok]);
    ok(($ovm['data']['organisations'] ?? null) === [], 'an ordinary member gets an empty list');

    /* ---- the Manage link and the dashboard door (review S3) ---- */
    $me = lh_call($ctx, 'alpha', 'auth_me', ['bearer' => $leaderTok]);
    ok(($me['data']['user']['can_lead_services'] ?? null) === true, 'auth_me tells a Service leader (plain user role) they can lead services');
    $mm = lh_call($ctx, 'alpha', 'auth_me', ['bearer' => $memberTok]);
    ok(($mm['data']['user']['can_lead_services'] ?? null) === false, 'auth_me says false for an ordinary member');
    $pl = lh_page($ctx, 'alpha', '/manage/index.php', ['cookie' => $leaderTok]);
    ok($pl['status'] === 200, 'a Service leader can open /manage/ (status ' . $pl['status'] . ')');
    $pm = lh_page($ctx, 'alpha', '/manage/index.php', ['cookie' => $memberTok]);
    ok($pm['status'] === 403, 'an ordinary member still gets 403 on /manage/ (status ' . $pm['status'] . ')');
    $pll = lh_page($ctx, 'alpha', '/manage/service-lead.php', ['cookie' => $leaderTok]);
    ok($pll['status'] === 200, 'a Service leader can open the Lead a church service page (status ' . $pll['status'] . ')');

    /* ---- end ---- */
    $en = lh_call($ctx, 'alpha', 'service_session_end', ['bearer' => $leaderTok, 'body' => ['sessionId' => $sid]]);
    ok($en['status'] === 200, 'the leader can end the service (status ' . $en['status'] . ')');
} finally {
    lh_stop($ctx);
}
echo "service leader: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
