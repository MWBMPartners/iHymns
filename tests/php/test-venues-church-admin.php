<?php
/**
 * iHymns - church admins manage THEIR OWN church's venues, and nobody else's (#2423 item 3)
 * ============================================================================
 * ELI5: the Venues page used to be for iHymns staff only, so it trusted whatever church the web address named.
 * Now a church admin can open it, so every list and every save/delete must stay inside their own church.
 * This test makes real requests: an admin of church A must not be able to list, open, change, delete or
 * move church B's venues or service times (including by naming church A but church B's venue number).
 * Service leaders and ordinary members are refused. Staff keep working. The address search works for a church admin.
 *
 * Needs IHYMNS_TEST_DSN (like the other database tests); prints SKIP (NOT RUN) loudly without it.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; } else { $fail++; echo "FAIL: $m\n"; } }

$ctx = lh_boot('ihymns_t2423_venues');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = lh_seed($ctx);
$db = $ctx['db'];
$staff = $seed['token'];             /* user 1: site admin (staff) */
$mk = static function (int $id, string $name) use ($db): string {
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES ($id, '$name', '$name', '$name@example.test', 'h', 'user', 1)");
    $t = apiTokenMint($db, $id, null, 'password');
    return (string)(is_array($t) ? ($t['token'] ?? $t['Token'] ?? reset($t)) : $t);
};
$venueName = static function (int $id) use ($db): ?string { $r = $db->query("SELECT Name FROM tblOrgVenues WHERE Id=$id")->fetch_row(); return $r ? (string)$r[0] : null; };
$venueOrg  = static function (int $id) use ($db): ?int { $r = $db->query("SELECT OrgId FROM tblOrgVenues WHERE Id=$id")->fetch_row(); return $r ? (int)$r[0] : null; };
$schedRow  = static function (int $id) use ($db): ?array { $r = $db->query("SELECT VenueId, OrgId, Title FROM tblOrgServiceSchedules WHERE Id=$id")->fetch_assoc(); return $r ?: null; };
try {
    $db->query("INSERT INTO tblOrganisations (Id, Name, Slug) VALUES (2, 'Rival Fellowship', 'rival-fellowship')");
    $db->query("INSERT INTO tblOrgVenues (Id, OrgId, Name, TimeZone) VALUES (2, 2, 'Rival Hall', 'UTC')");
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, DayOfWeek, StartTime, DurationMins, RecurrenceKind, TimeZone, IsActive) VALUES (1,1,1,'Own Service',7,'10:00:00',90,'weekly','UTC',1),(2,2,2,'Rival Service',7,'11:00:00',90,'weekly','UTC',1)");
    $adminA  = $mk(20, 'adminchurcha');   /* admin of church 1 */
    $leaderA = $mk(21, 'leaderchurcha');  /* Service leader of church 1 */
    $member  = $mk(22, 'plainmember');
    $adminB  = $mk(23, 'adminchurchb');   /* admin of church 2 */
    $db->query("INSERT INTO tblOrganisationMembers (UserId, OrgId, Role) VALUES (20,1,'admin'),(21,1,'service_leader'),(22,1,'member'),(23,2,'admin')");
    $P = static fn(string $path, array $o) => lh_page($GLOBALS['ctx'], 'alpha', $path, $o);
    $GLOBALS['ctx'] = $ctx;

    /* ---- who may open the page ---- */
    $g = $P('/manage/venues.php', ['cookie' => $adminA]);
    ok($g['status'] === 200, 'a church admin can open Venues (status ' . $g['status'] . ')');
    ok(str_contains($g['raw'], 'Main Hall') && !str_contains($g['raw'], 'Rival Hall'), 'a church admin sees their own venue and not the other church\'s');
    ok(!str_contains($g['raw'], 'Rival Fellowship'), 'the church list holds only their own church');
    foreach (['leader' => $leaderA, 'member' => $member] as $who => $tok) {
        $r = $P('/manage/venues.php', ['cookie' => $tok]);
        ok($r['status'] === 403, "a $who is refused the Venues page (status " . $r['status'] . ')');
    }
    $s = $P('/manage/venues.php', ['cookie' => $staff]);
    ok($s['status'] === 200 && str_contains($s['raw'], 'Rival Fellowship') && str_contains($s['raw'], 'Test Church'), 'staff still see every church');
    $s2 = $P('/manage/venues.php', ['cookie' => $staff, 'query' => '?org=2']);
    ok(str_contains($s2['raw'], 'Rival Hall'), 'staff can still open any church with ?org=');

    /* ---- listing / opening another church ---- */
    $o = $P('/manage/venues.php', ['cookie' => $adminA, 'query' => '?org=2']);
    ok($o['status'] === 200 && !str_contains($o['raw'], 'Rival Hall') && !str_contains($o['raw'], 'Rival Service'), '?org= naming another church shows none of its venues');
    ok(str_contains($o['raw'], 'You can only manage venues for your own church.'), 'a refused ?org= says so in plain words');
    $e = $P('/manage/venues.php', ['cookie' => $adminA, 'query' => '?org=2&venue=2&edit_venue=2&edit_schedule=2']);
    ok(!str_contains($e['raw'], 'Rival Hall') && !str_contains($e['raw'], 'Rival Service'), 'opening another church\'s venue or time for editing shows nothing of it');

    /* ---- page writes aimed at church B ---- */
    $own = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'org_id' => 1, 'name' => 'New Own Hall', 'timezone' => 'UTC']]);
    ok($db->query("SELECT 1 FROM tblOrgVenues WHERE Name='New Own Hall' AND OrgId=1")->num_rows === 1, 'a church admin CAN add a venue to their own church');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'org_id' => 2, 'name' => 'Sneaky Hall', 'timezone' => 'UTC']]);
    ok($db->query("SELECT 1 FROM tblOrgVenues WHERE Name='Sneaky Hall'")->num_rows === 0, 'cannot add a venue to another church');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'venue_id' => 2, 'org_id' => 1, 'name' => 'Hijacked', 'timezone' => 'UTC']]);
    ok($venueName(2) === 'Rival Hall' && $venueOrg(2) === 2, 'naming MY church but THEIR venue number changes nothing');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'venue_id' => 1, 'org_id' => 2, 'name' => 'Main Hall', 'timezone' => 'UTC']]);
    ok($venueOrg(1) === 1, 'cannot move my venue into another church');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_delete', 'venue_id' => 2]]);
    ok($venueName(2) === 'Rival Hall', 'cannot delete another church\'s venue');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_save', 'venue_id' => 2, 'title' => 'Intruder', 'start_time' => '09:00', 'day_of_week' => 1]]);
    ok($db->query("SELECT 1 FROM tblOrgServiceSchedules WHERE Title='Intruder'")->num_rows === 0, 'cannot add a service time to another church\'s venue');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_save', 'schedule_id' => 2, 'venue_id' => 1, 'title' => 'Stolen', 'start_time' => '09:00', 'day_of_week' => 1]]);
    $r = $schedRow(2);
    ok($r !== null && $r['VenueId'] === '2' && (int)$r['OrgId'] === 2 && $r['Title'] === 'Rival Service', 'pointing at my venue but THEIR service time does not move or change it');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_delete', 'schedule_id' => 2]]);
    ok($schedRow(2) !== null, 'cannot delete another church\'s service time');
    $own2 = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_save', 'venue_id' => 1, 'title' => 'Evening', 'start_time' => '18:00', 'day_of_week' => 7]]);
    ok($db->query("SELECT 1 FROM tblOrgServiceSchedules WHERE Title='Evening' AND OrgId=1")->num_rows === 1, 'a church admin CAN add a service time to their own venue');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_delete', 'venue_id' => 1]]);
    ok($venueName(1) === null, 'a church admin CAN delete their own venue');

    /* ---- leaders and members cannot write either ---- */
    $x = $P('/manage/venues.php', ['cookie' => $leaderA, 'post' => ['action' => 'venue_save', 'org_id' => 1, 'name' => 'Leader Hall', 'timezone' => 'UTC']]);
    ok($db->query("SELECT 1 FROM tblOrgVenues WHERE Name='Leader Hall'")->num_rows === 0, 'a Service leader cannot add a venue');
    $x = $P('/manage/venues.php', ['cookie' => $member, 'post' => ['action' => 'venue_delete', 'venue_id' => 2]]);
    ok($venueName(2) === 'Rival Hall', 'a plain member cannot delete a venue');

    /* ---- staff unchanged: may act on any church ---- */
    $x = $P('/manage/venues.php', ['cookie' => $staff, 'post' => ['action' => 'venue_save', 'org_id' => 2, 'name' => 'Staff Added', 'timezone' => 'UTC']]);
    ok($db->query("SELECT 1 FROM tblOrgVenues WHERE Name='Staff Added' AND OrgId=2")->num_rows === 1, 'staff can still add a venue to any church');
    $x = $P('/manage/venues.php', ['cookie' => $staff, 'post' => ['action' => 'schedule_delete', 'schedule_id' => 2]]);
    ok($schedRow(2) === null, 'staff can still delete any church\'s service time');

    /* ---- the four API twins use the same check ---- */
    $db->query("INSERT INTO tblOrgVenues (Id, OrgId, Name, TimeZone) VALUES (30, 2, 'Api Hall', 'UTC')");
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, DayOfWeek, StartTime, DurationMins, RecurrenceKind, TimeZone, IsActive) VALUES (30,30,2,'Api Service',7,'11:00:00',90,'weekly','UTC',1)");
    $a1 = lh_call($ctx, 'alpha', 'org_admin_venue_save', ['bearer' => $adminA, 'body' => ['venue_id' => 30, 'org_id' => 1, 'name' => 'Hijack', 'timezone' => 'UTC']]);
    ok($a1['status'] === 403 && $venueName(30) === 'Api Hall', 'API: venue_save with my church but their venue is refused (status ' . $a1['status'] . ')');
    $a2 = lh_call($ctx, 'alpha', 'org_admin_venue_delete', ['bearer' => $adminA, 'body' => ['venue_id' => 30]]);
    ok($a2['status'] === 403 && $venueName(30) === 'Api Hall', 'API: venue_delete of their venue is refused');
    $a3 = lh_call($ctx, 'alpha', 'org_admin_schedule_save', ['bearer' => $adminA, 'body' => ['schedule_id' => 30, 'venue_id' => 1000, 'title' => 'x', 'start_time' => '09:00', 'day_of_week' => 1]]);
    ok($a3['status'] === 404 && ($schedRow(30)['Title'] ?? '') === 'Api Service', 'API: schedule_save on an unknown venue is a 404 and changes nothing');
    $db->query("INSERT INTO tblOrgVenues (Id, OrgId, Name, TimeZone) VALUES (31, 1, 'Own Api Hall', 'UTC')");
    $a4 = lh_call($ctx, 'alpha', 'org_admin_schedule_save', ['bearer' => $adminA, 'body' => ['schedule_id' => 30, 'venue_id' => 31, 'title' => 'Stolen', 'start_time' => '09:00', 'day_of_week' => 1]]);
    ok($a4['status'] === 403 && ($schedRow(30)['Title'] ?? '') === 'Api Service', 'API: schedule_save onto my venue but their time is refused');
    $a5 = lh_call($ctx, 'alpha', 'org_admin_schedule_delete', ['bearer' => $adminA, 'body' => ['schedule_id' => 30]]);
    ok($a5['status'] === 403 && $schedRow(30) !== null, 'API: schedule_delete of their time is refused');
    $a6 = lh_call($ctx, 'alpha', 'org_admin_venue_save', ['bearer' => $adminA, 'body' => ['org_id' => 1, 'name' => 'Api Own', 'timezone' => 'UTC']]);
    ok($a6['status'] === 200, 'API: a church admin can still save a venue for their own church (status ' . $a6['status'] . ')');

    /* ---- D-139 (#2423): a picked address is copied into the venue itself; the shared places list is never written ---- */
    $placesBefore = (int)$db->query('SELECT COUNT(*) FROM tblPlaces')->fetch_row()[0];
    $venueRow = static function (string $name) use ($db): ?array { $st = $db->prepare('SELECT AddressLine, City, Postcode, CountryCode, Latitude, Longitude, PlaceId FROM tblOrgVenues WHERE Name = ?'); $st->bind_param('s', $name); $st->execute(); $r = $st->get_result()->fetch_assoc(); return $r ?: null; };
    $pick = ['address_line' => '1 High Street', 'city' => 'Leeds', 'postcode' => 'LS1 1AA', 'country_code' => 'gb', 'latitude' => '53.8008', 'longitude' => '-1.5491'];
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'org_id' => 1, 'name' => 'Pinned Page Hall', 'timezone' => 'UTC'] + $pick]);
    $r = $venueRow('Pinned Page Hall');
    ok($r !== null && $r['AddressLine'] === '1 High Street' && $r['City'] === 'Leeds' && $r['Postcode'] === 'LS1 1AA' && $r['CountryCode'] === 'GB'
        && abs((float)$r['Latitude'] - 53.8008) < 1e-6 && abs((float)$r['Longitude'] + 1.5491) < 1e-6 && $r['PlaceId'] === null,
        'page: a church admin saves a venue with the address and map pin in the venue itself (no shared place linked)');
    $a9 = lh_call($ctx, 'alpha', 'org_admin_venue_save', ['bearer' => $adminA, 'body' => ['org_id' => 1, 'name' => 'Pinned Api Hall', 'timezone' => 'UTC', 'address_line' => '2 Low Road', 'city' => 'York', 'postcode' => 'YO1 1AA', 'country_code' => 'GB', 'latitude' => 53.96, 'longitude' => -1.08]]);
    $r = $venueRow('Pinned Api Hall');
    ok($a9['status'] === 200 && $r !== null && $r['City'] === 'York' && abs((float)$r['Latitude'] - 53.96) < 1e-6 && abs((float)$r['Longitude'] + 1.08) < 1e-6,
        'API: a church admin saves a venue with the address and map pin (status ' . $a9['status'] . ')');
    foreach ([['latitude' => 91, 'longitude' => 0], ['latitude' => 0, 'longitude' => 181], ['latitude' => 'abc', 'longitude' => 1], ['latitude' => 10, 'longitude' => '']] as $i => $bad) {
        $nm = 'Bad Pin Hall ' . $i;
        $b1 = lh_call($ctx, 'alpha', 'org_admin_venue_save', ['bearer' => $adminA, 'body' => ['org_id' => 1, 'name' => $nm, 'timezone' => 'UTC'] + $bad]);
        ok($b1['status'] === 400 && $venueRow($nm) === null, "API: a bad map position #$i is refused and nothing is saved (status " . $b1['status'] . ')');
        $b2 = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'org_id' => 1, 'name' => $nm . 'p', 'timezone' => 'UTC'] + $bad]);
        ok($venueRow($nm . 'p') === null, "page: a bad map position #$i is refused and nothing is saved");
    }
    ok((int)$db->query('SELECT COUNT(*) FROM tblPlaces')->fetch_row()[0] === $placesBefore, 'saving picked addresses never writes to the shared places list');

    /* ---- S2: a venue MOVE carries its service times, and a time is judged by its venue's church ---- */
    $schedOrg = static function (int $id) use ($db): ?int { $r = $db->query("SELECT OrgId FROM tblOrgServiceSchedules WHERE Id=$id")->fetch_row(); return $r ? (int)$r[0] : null; };
    $schedTitle = static function (int $id) use ($db): ?string { $r = $db->query("SELECT Title FROM tblOrgServiceSchedules WHERE Id=$id")->fetch_row(); return $r ? (string)$r[0] : null; };
    $db->query("INSERT INTO tblOrgVenues (Id, OrgId, Name, TimeZone) VALUES (40, 2, 'Moving Hall', 'UTC')");
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, DayOfWeek, StartTime, DurationMins, RecurrenceKind, TimeZone, IsActive) VALUES (40,40,2,'Move Service',7,'09:00:00',90,'weekly','UTC',1)");
    $x = $P('/manage/venues.php', ['cookie' => $staff, 'post' => ['action' => 'venue_save', 'venue_id' => 40, 'org_id' => 1, 'name' => 'Moving Hall', 'timezone' => 'UTC']]);
    ok($venueOrg(40) === 1 && $schedOrg(40) === 1, 'staff moving a venue to another church moves its service times too');
    $x = $P('/manage/venues.php', ['cookie' => $adminB, 'post' => ['action' => 'schedule_save', 'schedule_id' => 40, 'venue_id' => 40, 'title' => 'OldChurchEdit', 'start_time' => '09:00', 'day_of_week' => 7]]);
    ok($schedTitle(40) === 'Move Service', 'after the move, the OLD church admin cannot edit its times');
    $x = $P('/manage/venues.php', ['cookie' => $adminB, 'post' => ['action' => 'schedule_delete', 'schedule_id' => 40]]);
    ok($schedTitle(40) === 'Move Service', 'after the move, the OLD church admin cannot delete its times');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_save', 'schedule_id' => 40, 'venue_id' => 40, 'title' => 'NewChurchEdit', 'start_time' => '09:00', 'day_of_week' => 7]]);
    ok($schedTitle(40) === 'NewChurchEdit', 'after the move, the NEW church admin can edit its times');
    $x = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_delete', 'schedule_id' => 40]]);
    ok($schedTitle(40) === null, 'after the move, the NEW church admin can delete its times');
    /* an old drifted row: the time still says church 2 but its venue is church 1 */
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, DayOfWeek, StartTime, DurationMins, RecurrenceKind, TimeZone, IsActive) VALUES (41,31,2,'Drifted',7,'09:00:00',90,'weekly','UTC',1)");
    $x = $P('/manage/venues.php', ['cookie' => $adminB, 'post' => ['action' => 'schedule_delete', 'schedule_id' => 41]]);
    ok($schedTitle(41) === 'Drifted', 'a drifted time is judged by its venue: the church named on the stale row cannot delete it');
    $a7 = lh_call($ctx, 'alpha', 'org_admin_schedule_delete', ['bearer' => $adminA, 'body' => ['schedule_id' => 41]]);
    ok($a7['status'] === 200 && $schedTitle(41) === null, 'a drifted time is judged by its venue: the venue\'s church can delete it (API)');
    $a8 = lh_call($ctx, 'alpha', 'org_admin_schedule_save', ['bearer' => $adminA, 'body' => ['schedule_id' => 0, 'venue_id' => 30, 'title' => 'x', 'start_time' => '09:00', 'day_of_week' => 1]]);
    ok($a8['status'] === 403, 'schedule save onto another church\'s venue is refused (API)');
    /* the repair migration fixes old drifted rows */
    $db->query("INSERT INTO tblOrgServiceSchedules (Id, VenueId, OrgId, Title, DayOfWeek, StartTime, DurationMins, RecurrenceKind, TimeZone, IsActive) VALUES (42,31,2,'Drifted2',7,'09:00:00',90,'weekly','UTC',1)");
    $hasCredentials = false;   /* the registry file reads this while building one unrelated card */
    if (!function_exists('_migProbe_tableExists')) {
        function _migProbe_tableExists(\mysqli $db, string $t): bool { return (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}'")->fetch_row()[0] > 0; }
    }
    $registry = require dirname(__DIR__, 2) . '/appWeb/public_html/manage/includes/migration-registry.php';
    $probe = $registry['repair-schedule-org']['probe'] ?? null;
    ok(is_callable($probe) && $probe($db) === true, 'the repair card shows pending while a drifted time exists');
    $db->query('UPDATE tblOrgServiceSchedules s JOIN tblOrgVenues v ON v.Id = s.VenueId SET s.OrgId = v.OrgId WHERE s.OrgId <> v.OrgId');
    ok(is_callable($probe) && $probe($db) === false && $schedOrg(42) === 1, 'after the repair statement the card is done and the row is fixed');

    /* ---- not-found message and bad bodies ---- */
    $nf = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'schedule_save', 'schedule_id' => 99999, 'venue_id' => 31, 'title' => 'Ghost', 'start_time' => '09:00', 'day_of_week' => 1]]);
    ok(str_contains($nf['raw'], 'could not be found') && !str_contains($nf['raw'], 'Service time updated.'), 'saving a service time that does not exist says so, not "updated"');
    $nv = $P('/manage/venues.php', ['cookie' => $adminA, 'post' => ['action' => 'venue_save', 'venue_id' => 99999, 'org_id' => 1, 'name' => 'Ghost', 'timezone' => 'UTC']]);
    ok(str_contains($nv['raw'], 'could not be found') && !str_contains($nv['raw'], 'Venue updated.'), 'saving a venue that does not exist says so, not "updated"');
    foreach (['org_admin_venue_save', 'org_admin_venue_delete', 'org_admin_schedule_save', 'org_admin_schedule_delete'] as $act) {
        $b = lh_call($ctx, 'alpha', $act, ['bearer' => $adminA, 'body' => 5]);
        ok($b['status'] === 400 && ($b['data']['reason'] ?? '') === 'invalid_body', "API: $act with a non-object body is 400 invalid_body (status " . $b['status'] . ')');
    }

    /* ---- address search ---- */
    $ps = lh_page($ctx, 'alpha', '/manage/places-api.php', ['cookie' => $adminA, 'query' => '?action=search&q=a']);
    ok($ps['status'] === 200, 'address search works for a church admin (status ' . $ps['status'] . ')');
    $pl = lh_page($ctx, 'alpha', '/manage/places-api.php', ['cookie' => $leaderA, 'query' => '?action=search&q=a']);
    ok($pl['status'] === 403, 'address search is refused to a Service leader (status ' . $pl['status'] . ')');
    $pw = lh_page($ctx, 'alpha', '/manage/places-api.php', ['cookie' => $adminA, 'query' => '?action=upsert', 'method' => 'POST', 'post' => ['x' => 1]]);
    ok($pw['status'] === 403, 'saving a place (a write) is still refused to a church admin (status ' . $pw['status'] . ')');
    $pm = lh_page($ctx, 'alpha', '/manage/places-api.php', ['cookie' => $member, 'query' => '?action=search&q=a']);
    ok($pm['status'] === 403, 'address search is refused to a plain member');
} finally {
    lh_stop($ctx);
}
echo "venues church admin: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
