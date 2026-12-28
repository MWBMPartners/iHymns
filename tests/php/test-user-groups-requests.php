<?php
/**
 * iHymns - user groups and the Access page, proved over REAL requests (#2419, D-131 review items 1 and 2)
 * ============================================================================
 * ELI5: starts a real copy of the site on a test database and signs in as an ordinary admin, a global admin and a
 * plain member, the way a browser or the app would. It checks that:
 *   - an ordinary admin who tries to put somebody in a group that gives the screenshot exception is refused with
 *     403 by BOTH the API (api.php) and the web page (manage/groups.php), and nothing is saved;
 *   - the same admin can still use an ordinary group, and a global admin can use both;
 *   - the Access page (manage/access.php) refuses each tab to a person who lacks that tab's own permission.
 *
 * Needs IHYMNS_TEST_DSN (like the other database tests); prints SKIP (NOT RUN) loudly without it.
 * Mutation-proven (rule #34): remove userGroupMembershipChangeAllowed() or the per-tab check and these go red.
 */
require_once __DIR__ . '/lib/live_http_harness.php';

$pass = 0; $fail = 0;
function ok(bool $c, string $m): void { global $pass, $fail; if ($c) { $pass++; echo "  PASS  $m\n"; } else { $fail++; echo "  FAIL  $m\n"; } }

$ctx = lh_boot('ihymns_t2419_user_group_requests');
if ($ctx === null) { echo "SKIP (NOT RUN): no IHYMNS_TEST_DSN or database unreachable.\n"; exit(0); }
$seed = lh_seed($ctx);
$db = $ctx['db'];
$adminTok  = $seed['token'];     /* user 1: role admin (an ordinary admin) */
$memberTok = $seed['token2'];    /* user 2: role user */
try {
    $db->query("INSERT INTO tblUsers (Id, Username, DisplayName, Email, PasswordHash, Role, IsActive) VALUES (30, 'gadmin', 'Global', 'g@example.test', 'h', 'global_admin', 1), (31, 'target', 'Target', 't@example.test', 'h', 'user', 1)");
    $t = apiTokenMint($db, 30, null, 'password');
    $gaTok = (string)(is_array($t) ? ($t['token'] ?? $t['Token'] ?? reset($t)) : $t);
    $db->query("INSERT INTO tblUserGroups (Name, Description) VALUES ('Choir', 'Singers')");
    $choir = (int)$db->query("SELECT Id FROM tblUserGroups WHERE Name = 'Choir'")->fetch_row()[0];
    $insiders = (int)$db->query("SELECT Id FROM tblUserGroups WHERE GroupKey = 'mwbm-insiders'")->fetch_row()[0];
    $count = static fn(int $g, int $u): int => (int)$db->query("SELECT COUNT(*) FROM tblUserGroupMemberships WHERE GroupId = $g AND UserId = $u")->fetch_row()[0];

    echo "1. the API (api.php)\n";
    $r = lh_call($ctx, 'alpha', 'admin_group_member_add', ['bearer' => $adminTok, 'body' => ['group_id' => $insiders, 'user_id' => 31]]);
    ok($r['status'] === 403 && $count($insiders, 31) === 0, 'an ordinary admin adding to the screenshot group gets 403 and nothing is saved (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_member_add', ['bearer' => $adminTok, 'body' => ['group_id' => $choir, 'user_id' => 31]]);
    ok($r['status'] === 200 && $count($choir, 31) === 1, 'the same admin CAN add to an ordinary group (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_member_add', ['bearer' => $memberTok, 'body' => ['group_id' => $choir, 'user_id' => 2]]);
    ok($r['status'] === 403, 'a plain member is refused outright (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_member_add', ['bearer' => $gaTok, 'body' => ['group_id' => $insiders, 'user_id' => 31]]);
    ok($r['status'] === 200 && $count($insiders, 31) === 1, 'a global admin can add to the screenshot group (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_capabilities_set', ['bearer' => $adminTok, 'body' => ['group_id' => $choir, 'capabilities' => ['CanCaptureProtected' => true], 'sites' => ['alpha']]]);
    ok($r['status'] === 403, 'an ordinary admin cannot give a group the screenshot ability (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_capabilities_set', ['bearer' => $gaTok, 'body' => ['group_id' => $choir, 'capabilities' => ['CanCaptureProtected' => true], 'sites' => []]]);
    ok($r['status'] === 400, 'an ability with no site ticked is refused with 400 (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_capabilities_set', ['bearer' => $gaTok, 'body' => ['group_id' => $choir, 'capabilities' => ['CanCaptureProtected' => true], 'sites' => ['nowhere']]]);
    ok($r['status'] === 400, 'an ability with only unknown site names is refused with 400 (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_capabilities_set', ['bearer' => $gaTok, 'body' => ['group_id' => $choir, 'capabilities' => ['CanCaptureProtected' => true], 'sites' => ['alpha', 'beta']]]);
    ok($r['status'] === 200, 'a global admin can set it with real sites (status ' . $r['status'] . ')');
    /* now Choir carries the ability: the ordinary admin may no longer add to it */
    $db->query("DELETE FROM tblUserGroupMemberships WHERE GroupId = $choir");
    $r = lh_call($ctx, 'alpha', 'admin_group_member_add', ['bearer' => $adminTok, 'body' => ['group_id' => $choir, 'user_id' => 31]]);
    ok($r['status'] === 403 && $count($choir, 31) === 0, 'once a group carries the ability the same admin is refused (status ' . $r['status'] . ')');
    $db->query("UPDATE tblUserGroups SET Capabilities = NULL, CapSites = NULL WHERE Id = $choir");

    echo "2. the web page (manage/groups.php)\n";
    $post = static fn(string $tok, array $f) => lh_page($ctx, 'alpha', '/manage/groups.php', ['cookie' => $tok, 'post' => $f]);
    $r = $post($adminTok, ['action' => 'add_member', 'group_id' => $insiders, 'user_id' => 2]);
    ok($r['status'] === 403 && $count($insiders, 2) === 0, 'an ordinary admin adding to the screenshot group on the PAGE gets 403 and nothing is saved (status ' . $r['status'] . ')');
    $r = $post($adminTok, ['action' => 'add_member', 'group_id' => $choir, 'user_id' => 2]);
    ok($r['status'] === 200 && $count($choir, 2) === 1, 'the same admin CAN add to an ordinary group on the page (status ' . $r['status'] . ')');
    $r = $post($gaTok, ['action' => 'add_member', 'group_id' => $insiders, 'user_id' => 2]);
    ok($r['status'] === 200 && $count($insiders, 2) === 1, 'a global admin can add to the screenshot group on the page (status ' . $r['status'] . ')');
    $r = $post($adminTok, ['action' => 'set_capabilities', 'id' => $choir, 'cap_CanCaptureProtected' => '1', 'cap_sites' => ['alpha']]);
    ok($r['status'] === 403 && (string)$db->query("SELECT Capabilities FROM tblUserGroups WHERE Id = $choir")->fetch_row()[0] === '', 'an ordinary admin cannot give a group the ability on the page (status ' . $r['status'] . ')');
    $r = $post($gaTok, ['action' => 'set_capabilities', 'id' => $choir, 'cap_CanCaptureProtected' => '1']);
    ok($r['status'] === 400, 'the page refuses an ability with no site ticked (status ' . $r['status'] . ')');

    echo "2b. renaming or deleting a group that carries the screenshot exception needs a global admin (plan 4.3, #2418 review)\n";
    $nameOf = static fn(int $g): string => (string)$db->query("SELECT Name FROM tblUserGroups WHERE Id = $g")->fetch_row()[0];
    $before = $nameOf($insiders);
    $r = lh_call($ctx, 'alpha', 'admin_group_update', ['bearer' => $adminTok, 'body' => ['id' => $insiders, 'name' => 'Renamed by admin']]);
    ok($r['status'] === 403 && $nameOf($insiders) === $before, 'API: an ordinary admin cannot rename the screenshot group (status ' . $r['status'] . ')');
    $r = $post($adminTok, ['action' => 'update', 'id' => $insiders, 'name' => 'Renamed by admin']);
    ok($r['status'] === 403 && $nameOf($insiders) === $before, 'page: an ordinary admin cannot rename the screenshot group (status ' . $r['status'] . ')');
    $db->query("DELETE FROM tblUserGroupMemberships WHERE GroupId = $insiders");
    $r = lh_call($ctx, 'alpha', 'admin_group_delete', ['bearer' => $adminTok, 'body' => ['id' => $insiders]]);
    ok($r['status'] === 403 && (int)$db->query("SELECT COUNT(*) FROM tblUserGroups WHERE Id = $insiders")->fetch_row()[0] === 1, 'API: an ordinary admin cannot delete the screenshot group even when it is empty (status ' . $r['status'] . ')');
    $r = $post($adminTok, ['action' => 'delete', 'id' => $insiders]);
    ok($r['status'] === 403 && (int)$db->query("SELECT COUNT(*) FROM tblUserGroups WHERE Id = $insiders")->fetch_row()[0] === 1, 'page: an ordinary admin cannot delete the screenshot group even when it is empty (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_update', ['bearer' => $adminTok, 'body' => ['id' => $choir, 'name' => 'Choir renamed']]);
    ok($r['status'] === 200 && $nameOf($choir) === 'Choir renamed', 'API: the same admin CAN rename an ordinary group (status ' . $r['status'] . ')');
    $r = lh_call($ctx, 'alpha', 'admin_group_update', ['bearer' => $gaTok, 'body' => ['id' => $insiders, 'name' => 'Insiders renamed']]);
    ok($r['status'] === 200 && $nameOf($insiders) === 'Insiders renamed', 'API: a global admin can rename the screenshot group (status ' . $r['status'] . ')');
    $r = $post($gaTok, ['action' => 'delete', 'id' => $insiders]);
    ok($r['status'] === 200 && (int)$db->query("SELECT COUNT(*) FROM tblUserGroups WHERE Id = $insiders")->fetch_row()[0] === 0, 'page: a global admin can delete the (empty) screenshot group (status ' . $r['status'] . ')');

    echo "3. the Access page (manage/access.php): each tab needs its own permission\n";
    $acc = static fn(string $tok, string $q) => lh_page($ctx, 'alpha', '/manage/access.php', ['cookie' => $tok, 'query' => $q]);
    $r = $acc($adminTok, '?tab=overview');
    ok($r['status'] === 403, 'an ordinary admin is refused the Overview tab (manage_configuration is global-admin only) (status ' . $r['status'] . ')');
    $r = $acc($adminTok, '?tab=who&view=features');
    ok($r['status'] === 403, 'an ordinary admin is refused the Feature access view (status ' . $r['status'] . ')');
    $r = $acc($adminTok, '?tab=who&view=levels');
    ok($r['status'] === 200, 'an ordinary admin can open Membership levels (status ' . $r['status'] . ')');
    $r = $acc($adminTok, '?tab=groups');
    ok($r['status'] === 200, 'an ordinary admin can open Groups and testers (status ' . $r['status'] . ')');
    $r = $acc($gaTok, '?tab=overview');
    ok($r['status'] === 200, 'a global admin can open the Overview tab (status ' . $r['status'] . ')');
    $r = $acc($gaTok, '?tab=who&view=features');
    ok($r['status'] === 200, 'a global admin can open Feature access (status ' . $r['status'] . ')');
    $r = $acc($memberTok, '?tab=groups');
    ok($r['status'] === 403, 'a plain member is refused every tab (status ' . $r['status'] . ')');
} finally {
    lh_stop($ctx);
}
echo "user group requests: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
