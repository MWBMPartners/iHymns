<?php

declare(strict_types=1);

/**
 * iHymns - several groups per person: the real database steps (#2419 phase 2a, D-131)
 * ============================================================================
 *
 * ELI5
 * ----
 * Builds a real copy of the database from schema.sql, turns it back into the OLD one-group-per-person shape
 * with real people in it, runs the real migration, and then runs the real group code on real rows: adding and
 * removing members, end dates, the screenshot ability, and who is allowed to hand it out.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass=" php tests/php/test-user-groups-core.php
 *
 * Without IHYMNS_TEST_DSN this prints SKIP loudly and exits 0 (a gap, never a quiet pass): NOT RUN.
 *
 * Mutation-proven (rule #34): each check below was broken on purpose once and watched going red; the list is in
 * the commit that added this file.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - the real-rows checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
mysqli_report(MYSQLI_REPORT_OFF);
$db = @new mysqli($hh, $us, $pw, '', $pt);
if ($db->connect_errno) {
    echo "  SKIP  cannot connect - the real-rows checks did NOT run.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2419_user_groups';
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$_SERVER['HTTP_HOST'] = 'example.test';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/db_mysql.php';
require_once $web . '/includes/user_groups.php';
$GLOBALS['_mysqliConnection'] = $db;   // after the requires: loading db_mysql.php resets the shared handle

function q(\mysqli $db, string $sql): array { return $db->query($sql)->fetch_all(MYSQLI_ASSOC); }
function one(\mysqli $db, string $sql) { $r = $db->query($sql)->fetch_row(); return $r ? $r[0] : null; }

/* ===== 1. a FRESH install already has the new shape and the three starting groups, empty ===== */
echo "1. fresh install from schema.sql\n";
userGroupsResetCache();
chk('the multi-group storage is in place', userGroupsReady($db));
foreach (['mwbm-team' => 'alpha,beta,production', 'developers' => 'alpha,beta,production', 'mwbm-insiders' => 'alpha,beta'] as $key => $sites) {
    $g = q($db, "SELECT Id, Name, Capabilities, CapSites FROM tblUserGroups WHERE GroupKey = '{$key}'");
    chk("group '{$key}' is seeded", count($g) === 1);
    chk("group '{$key}' carries the screenshot ability on {$sites}", count($g) === 1 && !empty(userGroupCapsParse($g[0]['Capabilities'])['CanCaptureProtected']) && (string)$g[0]['CapSites'] === $sites);
}
chk('nobody is in any group on a fresh install', (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships') === 0);
chk('the seed marker is set so the probe is green', one($db, "SELECT SettingValue FROM tblAppSettings WHERE SettingKey = 'user_groups_multi_seeded'") === '1');

/* ===== 2. turn it back into the OLD shape with real people, then run the REAL migration ===== */
echo "2. migrating an old one-group-per-person database\n";
$db->query('DROP TABLE tblUserGroupMemberships');
$db->query('ALTER TABLE tblUserGroups DROP INDEX uq_GroupKey, DROP COLUMN GroupKey, DROP COLUMN Capabilities, DROP COLUMN CapSites');
$db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'user_groups_multi_seeded'");
$db->query("DELETE FROM tblUserGroups WHERE Name IN ('MWBM Team', 'MWBM Insiders')");
$db->query("INSERT INTO tblUserGroups (Name, Description) VALUES ('Choir', 'Singers')");
$choir = (int)one($db, "SELECT Id FROM tblUserGroups WHERE Name = 'Choir'");
$dev   = (int)one($db, "SELECT Id FROM tblUserGroups WHERE Name = 'Developers'");
function mkUser(\mysqli $db, int $id, string $role, ?int $group): void
{
    $g = $group === null ? 'NULL' : (string)$group;
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive, GroupId)
                VALUES ({$id}, 'u{$id}', 'User {$id}', 'u{$id}@example.test', 'h', '{$role}', 1, {$g})");
}
mkUser($db, 1, 'global_admin', null);
mkUser($db, 2, 'admin', null);
mkUser($db, 3, 'user', $choir);
mkUser($db, 4, 'user', $choir);
mkUser($db, 5, 'user', $dev);      // already in Developers BEFORE the migration
mkUser($db, 6, 'user', null);
userGroupsResetCache();
chk('before the migration the new storage is NOT ready (old behaviour is used)', !userGroupsReady($db));
chk('before the migration nobody is granted the ability', !userHasGroupCapability($db, 5, 'CanCaptureProtected'));
chk('before the migration the old single group is still read', array_column(userGroupsOf($db, 3), 'name') === ['Choir']);

define('DB_HOST', $hh); define('DB_USER', $us); define('DB_PASS', $pw); define('DB_NAME', $name); define('DB_PORT', $pt);
define('IHYMNS_SETUP_DASHBOARD', true);   // the runner's own flag: keeps the script from sending headers
function runMigration(): string { ob_start(); include dirname(__DIR__, 2) . '/appWeb/.sql/migrate-user-groups-multi.php'; return (string)ob_get_clean(); }
$out1 = runMigration();
userGroupsResetCache();
chk('the migration ran without an ERROR', stripos($out1, 'ERROR') === false, $out1);
chk('the storage is ready after the migration', userGroupsReady($db));
chk('nobody lost their group: 3 memberships copied (users 3, 4, 5)', (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships') === 3);
chk('the old column is untouched (users 3 and 4 still point at Choir)', (int)one($db, "SELECT COUNT(*) FROM tblUsers WHERE GroupId = {$choir}") === 2);
chk('the new groups exist, with nobody in them',
    (int)one($db, "SELECT COUNT(*) FROM tblUserGroups WHERE GroupKey IN ('mwbm-team','mwbm-insiders')") === 2
    && (int)one($db, "SELECT COUNT(*) FROM tblUserGroupMemberships m JOIN tblUserGroups g ON g.Id = m.GroupId WHERE g.GroupKey IN ('mwbm-team','mwbm-insiders')") === 0);
chk("the pre-existing 'Developers' (which already had a member) was NOT given the ability",
    one($db, "SELECT Capabilities FROM tblUserGroups WHERE Id = {$dev}") === null
    && !userHasGroupCapability($db, 5, 'CanCaptureProtected'));
chk("'Developers' got its fixed key", one($db, "SELECT GroupKey FROM tblUserGroups WHERE Id = {$dev}") === 'developers');
chk('the migration says it left Developers alone, in plain words', str_contains($out1, 'NO ability was added'));
$insiders = (int)one($db, "SELECT Id FROM tblUserGroups WHERE GroupKey = 'mwbm-insiders'");
chk('Insiders carry the ability on alpha and beta only', (string)one($db, "SELECT CapSites FROM tblUserGroups WHERE Id = {$insiders}") === 'alpha,beta');

$members1 = (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships');
$groups1  = (int)one($db, 'SELECT COUNT(*) FROM tblUserGroups');
$out2 = runMigration();
userGroupsResetCache();
chk('running it twice changes nothing (memberships)', (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships') === $members1);
chk('running it twice changes nothing (groups)', (int)one($db, 'SELECT COUNT(*) FROM tblUserGroups') === $groups1);
chk('the second run reports skips, not errors', stripos($out2, 'ERROR') === false && str_contains($out2, '[SKIP]'));
/* A group an admin deletes afterwards is not quietly re-created by a re-run. */
$team = (int)one($db, "SELECT Id FROM tblUserGroups WHERE GroupKey = 'mwbm-team'");
$db->query("DELETE FROM tblUserGroups WHERE Id = {$team}");
runMigration();
chk('a deleted starting group is not re-created by a later run', (int)one($db, "SELECT COUNT(*) FROM tblUserGroups WHERE GroupKey = 'mwbm-team'") === 0);

/* ===== 3. several groups per person, mirror, end dates ===== */
echo "3. several groups, the mirror and end dates\n";
$r = userGroupAddMember($db, $insiders, 3, null, 1);
chk('adding a second group works', $r['ok']);
chk('the person is now in BOTH groups', array_column(userGroupsOf($db, 3), 'name') === ['Choir', 'MWBM Insiders']);
chk('the old column still holds the first group (mirror)', (int)one($db, 'SELECT GroupId FROM tblUsers WHERE Id = 3') === $choir);
chk('userInGroup works by fixed key and by id', userInGroup($db, 3, 'mwbm-insiders') && userInGroup($db, 3, $choir) && !userInGroup($db, 4, 'mwbm-insiders'));
chk('re-adding is allowed and does not duplicate', userGroupAddMember($db, $insiders, 3, null, 1)['ok'] && (int)one($db, "SELECT COUNT(*) FROM tblUserGroupMemberships WHERE UserId = 3 AND GroupId = {$insiders}") === 1);
chk('a made-up user is refused with 404', userGroupAddMember($db, $insiders, 999, null, 1)['status'] === 404);
chk('a made-up group is refused with 404', userGroupAddMember($db, 99999, 3, null, 1)['status'] === 404);

chk('end date: not a date is refused', userGroupAddMember($db, $insiders, 4, 'next week', 1)['status'] === 400);
chk('end date: 30 February is refused', userGroupAddMember($db, $insiders, 4, '2099-02-30', 1)['status'] === 400);
chk('end date: the past is refused', userGroupAddMember($db, $insiders, 4, '2001-01-01', 1)['status'] === 400);
chk('end date: a future date is accepted and stored as the end of that day (UTC)',
    userGroupAddMember($db, $insiders, 4, '2099-01-01', 1)['ok'] && (string)one($db, "SELECT EndsAt FROM tblUserGroupMemberships WHERE UserId = 4 AND GroupId = {$insiders}") === '2099-01-01 23:59:59');

/* ===== 4. the screenshot ability: from groups only, fails closed, ends on removal and on the end date ===== */
echo "4. the ability\n";
chk('a member of Insiders gets it on alpha', userHasGroupCapability($db, 3, 'CanCaptureProtected', 'alpha'));
chk('...on beta', userHasGroupCapability($db, 3, 'CanCaptureProtected', 'beta'));
chk('...but NOT on the live site', !userHasGroupCapability($db, 3, 'CanCaptureProtected', 'production'));
chk('...and on "any site" it is yes', userHasGroupCapability($db, 3, 'CanCaptureProtected'));
chk('a person in no ability group does not get it', !userHasGroupCapability($db, 6, 'CanCaptureProtected') && !userHasGroupCapability($db, 1, 'CanCaptureProtected'));
chk('a global admin does NOT get it from this function (that rule belongs to the screenshot feature, not here)', !userHasGroupCapability($db, 1, 'CanCaptureProtected', 'alpha'));
chk('an unknown ability is never granted', !userHasGroupCapability($db, 3, 'CanDoAnything'));
chk('an unknown site is never granted', !userHasGroupCapability($db, 3, 'CanCaptureProtected', 'staging'));
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE UserId = 4 AND GroupId = {$insiders}");
chk('an ended membership gives nothing and is not listed as a group', !userHasGroupCapability($db, 4, 'CanCaptureProtected') && !userInGroup($db, 4, 'mwbm-insiders'));
chk('the group page still shows the ended membership, marked ended', (int)(array_values(array_filter(userGroupMembers($db, $insiders), static fn($m) => (int)$m['Id'] === 4))[0]['Ended'] ?? 0) === 1);
$db->query("UPDATE tblUsers SET Role = 'user' WHERE Id = 3");
$rm = userGroupRemoveMember($db, 3, $insiders);
chk('removal succeeds and ends the ability at once', $rm['ok'] && $rm['removed'] === 1 && !userHasGroupCapability($db, 3, 'CanCaptureProtected'));
chk('removing from one group keeps the other, and the mirror follows', array_column(userGroupsOf($db, 3), 'name') === ['Choir'] && (int)one($db, 'SELECT GroupId FROM tblUsers WHERE Id = 3') === $choir);
userGroupAddMember($db, $insiders, 3, null, 1);
$rm = userGroupRemoveMember($db, 3, null);
chk('removing with no group leaves every group and clears the mirror', $rm['ok'] && $rm['removed'] === 2 && userGroupsOf($db, 3) === [] && one($db, 'SELECT GroupId FROM tblUsers WHERE Id = 3') === null);
chk('removing a made-up user is a 404', userGroupRemoveMember($db, 999, null)['status'] === 404);

$db->query('RENAME TABLE tblUserGroupMemberships TO tblUGM_hidden');
userGroupsResetCache();
userGroupAddMember($db, $insiders, 3, null, 1);   // legacy path: sets the one old column
chk('FAILS CLOSED: with the table missing nobody gets the ability', !userHasGroupCapability($db, 3, 'CanCaptureProtected'));
$db->query('RENAME TABLE tblUGM_hidden TO tblUserGroupMemberships');
userGroupsResetCache();
$db->query('UPDATE tblUserGroups SET Capabilities = \'"not-an-object"\' WHERE Id = ' . $insiders);
userGroupAddMember($db, $insiders, 3, null, 1);
chk('FAILS CLOSED: an unreadable ability value gives nothing', !userHasGroupCapability($db, 3, 'CanCaptureProtected'));
userGroupSetCapabilities($db, $insiders, ['CanCaptureProtected' => 1], ['alpha', 'beta']);
chk('...and saving a good value brings it back', userHasGroupCapability($db, 3, 'CanCaptureProtected', 'alpha'));

/* ===== 5. WHO may hand out the exception: one rule for the page and the API ===== */
echo "5. who may add people to a group that carries the exception\n";
$ord = userGroupMembershipChangeAllowed($db, 'admin', $insiders);
chk('an ordinary admin is REFUSED (403) for a group with the screenshot ability', !$ord['ok'] && $ord['status'] === 403);
chk('the refusal is in plain words', str_contains($ord['error'], 'global admin'));
chk('an editor is refused too', !userGroupMembershipChangeAllowed($db, 'editor', $insiders)['ok']);
chk('no role at all is refused', !userGroupMembershipChangeAllowed($db, null, $insiders)['ok']);
chk('a global admin is allowed', userGroupMembershipChangeAllowed($db, 'global_admin', $insiders)['ok']);
chk('an ordinary admin CAN add to an ordinary group', userGroupMembershipChangeAllowed($db, 'admin', $choir)['ok']);
chk('a group that does not exist is a 404', userGroupMembershipChangeAllowed($db, 'global_admin', 99999)['status'] === 404);
$new = [];
chk('an ordinary admin cannot GIVE the ability to a group', !userGroupCapsChangeAllowed($db, 'admin', $choir, ['CanCaptureProtected' => 1])['ok']);
chk('an ordinary admin cannot TAKE it away or re-aim it either', !userGroupCapsChangeAllowed($db, 'admin', $insiders, [])['ok']);
chk('an ordinary admin can leave an ordinary group with no abilities', userGroupCapsChangeAllowed($db, 'admin', $choir, [])['ok']);
chk('a global admin can give it', userGroupCapsChangeAllowed($db, 'global_admin', $choir, ['CanCaptureProtected' => 1])['ok']);
chk('GROUP_CAPS marks the screenshot ability as protected', !empty(GROUP_CAPS['CanCaptureProtected']['protected']));
chk('the permission is global-admin only', userHasEntitlement('manage_capture_exceptions', 'global_admin') && !userHasEntitlement('manage_capture_exceptions', 'admin') && !userHasEntitlement('manage_capture_exceptions', 'editor'));

/* Saving abilities */
chk('saving ignores unknown ability names', userGroupSetCapabilities($db, $choir, ['Nonsense' => 1], [])['ok'] && one($db, "SELECT Capabilities FROM tblUserGroups WHERE Id = {$choir}") === null);
chk('saving all three sites stores NULL (= every site)', userGroupSetCapabilities($db, $choir, ['CanCaptureProtected' => 1], ['alpha', 'beta', 'production', 'bogus'])['ok'] && one($db, "SELECT CapSites FROM tblUserGroups WHERE Id = {$choir}") === null);
chk('saving two sites stores them', userGroupSetCapabilities($db, $choir, ['CanCaptureProtected' => 1], ['beta', 'alpha'])['ok'] && one($db, "SELECT CapSites FROM tblUserGroups WHERE Id = {$choir}") === 'beta,alpha');

/* Review item 4: an ability with no known site ticked must be REFUSED, not stored as "every site". */
$beforeSites = one($db, "SELECT CapSites FROM tblUserGroups WHERE Id = {$choir}");
$noSites = userGroupSetCapabilities($db, $choir, ['CanCaptureProtected' => 1], []);
chk('item 4: an ability with no site ticked is refused (400), not saved as every site', !$noSites['ok'] && $noSites['status'] === 400 && one($db, "SELECT CapSites FROM tblUserGroups WHERE Id = {$choir}") === $beforeSites);
$bogusSites = userGroupSetCapabilities($db, $choir, ['CanCaptureProtected' => 1], ['nowhere', 'mars']);
chk('item 4: only unknown site names is refused too', !$bogusSites['ok'] && $bogusSites['status'] === 400 && one($db, "SELECT CapSites FROM tblUserGroups WHERE Id = {$choir}") === $beforeSites);
chk('item 4: clearing every ability needs no site', userGroupSetCapabilities($db, $choir, [], [])['ok'] && one($db, "SELECT Capabilities FROM tblUserGroups WHERE Id = {$choir}") === null);
userGroupSetCapabilities($db, $choir, ['CanCaptureProtected' => 1], ['beta', 'alpha']);

/* Review item 3: an error while reading a group's abilities must REFUSE, never read as "carries nothing". */
$dead = new mysqli($hh, $us, $pw, $name, $pt);
$dead->close();
chk('item 3: reading abilities on a broken connection gives null (an error), not an empty list', userGroupCapsOf($dead, $choir) === null);
$denied = userGroupCapsChangeAllowed($dead, 'admin', $choir, []);
chk('item 3: "may I change this group" is refused when the abilities cannot be read', !$denied['ok']);
$deniedAdd = userGroupMembershipChangeAllowed($dead, 'admin', $choir);
chk('item 3: "may I add a member" is refused when the group cannot be read', !$deniedAdd['ok']);

/* ===== 6. counts, cascades ===== */
echo "6. counts and clean-up\n";
userGroupRemoveMember($db, 3, null);
userGroupAddMember($db, $choir, 3, null, 1);
userGroupAddMember($db, $choir, 4, null, 1);
chk('the member count is the real number of memberships (users 3 and 4)', userGroupMemberCount($db, $choir) === 2);
chk('deleting a person removes their memberships', $db->query('DELETE FROM tblUsers WHERE Id = 4') && (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships WHERE UserId = 4') === 0);
chk('deleting a group removes its memberships and leaves the people', $db->query("DELETE FROM tblUserGroups WHERE Id = {$choir}") && (int)one($db, "SELECT COUNT(*) FROM tblUserGroupMemberships WHERE GroupId = {$choir}") === 0 && (int)one($db, 'SELECT COUNT(*) FROM tblUsers WHERE Id = 3') === 1);

/* ===== 8. readers use ALL live groups, not the old single column (review items 5 and 6) ===== */
echo "8. every reader counts all of a person's groups\n";
require_once $web . '/includes/card_layout.php';
$db->query("INSERT INTO tblUserGroups (Name, Description, AllowCardReorder) VALUES ('NoReorder', 'x', 0), ('YesReorder', 'x', 1)");
$gNo  = (int)one($db, "SELECT Id FROM tblUserGroups WHERE Name = 'NoReorder'");
$gYes = (int)one($db, "SELECT Id FROM tblUserGroups WHERE Name = 'YesReorder'");
mkUser($db, 20, 'user', null);
userGroupAddMember($db, $gNo, 20, null, 1);
chk('item 5: one group that forbids reordering: the person may not reorder', cardLayoutUserCanCustomise(['id' => 20, 'role' => 'user']) === false);
userGroupAddMember($db, $gYes, 20, null, 1);
chk('item 5: a SECOND group that allows it wins (everything any group allows)', cardLayoutUserCanCustomise(['id' => 20, 'role' => 'user']) === true);
chk('item 5: the old single column still points at the first group (mirror), yet the answer used both', (int)one($db, 'SELECT GroupId FROM tblUsers WHERE Id = 20') === $gNo);
chk('item 5: user_access lists BOTH groups', array_column(userGroupAccessRowsOf($db, 20), 'name') === ['NoReorder', 'YesReorder']);
chk('item 5: the admin list names both groups', (userGroupNamesByUser($db)[20] ?? '') === 'NoReorder, YesReorder');
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = '2001-01-01 00:00:00' WHERE UserId = 20 AND GroupId = {$gYes}");
chk('item 6: when the allowing group ENDS by date, the answer follows (not the stale mirror)', cardLayoutUserCanCustomise(['id' => 20, 'role' => 'user']) === false);
$db->query("UPDATE tblUserGroupMemberships SET EndsAt = '2001-01-01 00:00:00' WHERE UserId = 20 AND GroupId = {$gNo}");
chk('item 6: an ended group is not listed by user_access or the admin list', userGroupAccessRowsOf($db, 20) === [] && !isset(userGroupNamesByUser($db)[20]));
chk('item 6: with no live group nothing can veto', cardLayoutUserCanCustomise(['id' => 20, 'role' => 'user']) === true);
userGroupsResetCache();

/* ===== 7. the registry card's probe reads the live database ===== */
echo "7. the Database-setup probe\n";
function _migProbe_tableExists(\mysqli $db, string $t): bool { return (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}'")->fetch_row()[0] > 0; }
function _migProbe_columnExists(\mysqli $db, string $t, string $c): bool { return (int)$db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{$t}' AND COLUMN_NAME = '{$c}'")->fetch_row()[0] > 0; }
$hasCredentials = true;   // the registry file reads this runner flag
$registry = (static function () use ($web, $hasCredentials) { return require $web . '/manage/includes/migration-registry.php'; })();
$probe = $registry['user-groups-multi']['probe'] ?? null;
chk('the registry has the card with a real probe', is_callable($probe));
if (is_callable($probe)) {
    chk('probe: nothing pending once applied', $probe($db) === false);
    /* Review S1: an old site that still sets the single column to ANY group must NOT turn into a real membership
       when "Apply all" re-runs the card. The copy happens once, and never into a group with a protected ability. */
    $insidersId = (int)one($db, "SELECT Id FROM tblUserGroups WHERE GroupKey = 'mwbm-insiders'");
    chk('(setup) the Insiders group carries the screenshot ability', $insidersId > 0 && userGroupCapsOf($db, $insidersId) !== []);
    $db->query("UPDATE tblUsers SET GroupId = {$insidersId} WHERE Id = 6");
    $beforeRerun = (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships');
    $outEsc = runMigration();
    userGroupsResetCache();
    chk('S1: a re-run does NOT copy an old-site group choice into memberships', (int)one($db, 'SELECT COUNT(*) FROM tblUserGroupMemberships') === $beforeRerun && !userInGroup($db, 6, 'mwbm-insiders'));
    chk('S1: so an ordinary person set to a screenshot group by an old site does NOT gain the ability', !userHasGroupCapability($db, 6, 'CanCaptureProtected'));
    chk('S1: the re-run says it copies only once', str_contains($outEsc, 'already copied once') && stripos($outEsc, 'ERROR') === false);
    chk('probe: still green (the old choice is not a reason to run again)', $probe($db) === false);
    /* The first run itself: a group choice that points at an ability group is skipped, with a note, and the rest copy. */
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'user_groups_multi_seeded'");
    $outFirst = runMigration();
    userGroupsResetCache();
    chk('S1: on a first run a protected group is skipped and the note says so', !userInGroup($db, 6, 'mwbm-insiders') && str_contains($outFirst, 'NOT copied'), $outFirst);
    chk('S1: on a first run nobody is in a screenshot group they were not properly added to', !userHasGroupCapability($db, 6, 'CanCaptureProtected'));
    $db->query('UPDATE tblUsers SET GroupId = NULL WHERE Id = 6');
    $db->query("DELETE FROM tblAppSettings WHERE SettingKey = 'user_groups_multi_seeded'");
    chk('probe: pending when the one-time seed marker is missing', $probe($db) === true);
    runMigration();
    chk('probe: green after the marker is back', $probe($db) === false);
    $db->query('ALTER TABLE tblUserGroups DROP INDEX uq_GroupKey, DROP COLUMN CapSites');
    chk('probe: pending when a column is missing', $probe($db) === true);
}

$db->query("DROP DATABASE IF EXISTS `{$name}`");
echo "\n" . ($fail === 0 ? 'All user-group assertions passed.' : "{$fail} FAILED.") . "\n";
exit($fail === 0 ? 0 : 1);
