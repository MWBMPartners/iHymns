<?php

declare(strict_types=1);

/**
 * iHymns - "Recently deleted": keep before delete, restore, delete for good (#2300 W7, D-036)
 * ============================================================================
 *
 * ELI5
 * ----
 * A deleted set list's last copy is kept for 30 days. "Restore" makes a NEW
 * set list from it and moves the people it was shared with, its schedule and
 * its share links across, in one go. A share link the person had switched off
 * must stay switched off. Restoring twice must make ONE list. "Delete for
 * good" throws the copies away, and refuses a list that is live.
 *
 * Detailed (rule #34)
 *  1. SOURCE CHECKS (always run, no database): the three API actions exist, are
 *     gated (sign-in, the accounts "saving is paused" brake on the two writes,
 *     the public-domain rule on the list); every delete path keeps the copy
 *     BEFORE it deletes (the explicit delete, the legacy delete, the expiry);
 *     the restore is one transaction that moves the three kinds of attached
 *     data, never writes a link's revoked time or an expiry, and never removes
 *     the old id's death marker.
 *  2. A REAL DATABASE (IHYMNS_TEST_DSN; a SKIP is printed loudly, never a
 *     silent pass): collaborators, schedule and BOTH a live and a revoked share
 *     link follow the restore; the revoked one stays revoked; an expired list
 *     comes back with no expiry; restoring twice makes one list; another
 *     person's list is untouchable; "Delete for good" works and refuses a live
 *     list.
 *
 * Mutation proofs are in the W7 commit (each turned exactly the named rows
 * red): dropping the share-link move, writing RevokedAt in the restore,
 * moving the keep-before-delete below the DELETE, dropping the brake from
 * setlist_restore, and restoring without the transaction.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-setlist-restore-core.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/setlist_versions.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/** Source with comments removed (so a sentence that MENTIONS a call cannot satisfy a check). */
function swr_strip(string $src): string
{
    $o = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            $o .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($t[1], "\n")) : $t[1];
        } else {
            $o .= $t;
        }
    }
    return $o;
}

/** The body of the named function (brace-matched), or '' when absent. */
function swr_body(string $src, string $fn): string
{
    $p = strpos($src, 'function ' . $fn . '(');
    if ($p === false) { return ''; }
    $b = strpos($src, '{', (int)strpos($src, ')', $p));
    if ($b === false) { return ''; }
    $depth = 0;
    for ($i = $b, $n = strlen($src); $i < $n; $i++) {
        if ($src[$i] === '{') { $depth++; }
        if ($src[$i] === '}') { $depth--; if ($depth === 0) { return substr($src, $b, $i - $b + 1); } }
    }
    return '';
}

/** The text of one `case 'x':` block of api.php, up to its closing `break;` at case depth. */
function swr_case(string $api, string $action): string
{
    $p = strpos($api, "case '" . $action . "':");
    if ($p === false) { return ''; }
    $next = strpos($api, "\n        case '", $p + 10);
    $def  = strpos($api, "\n        default:", $p + 10);
    $end  = min(array_filter([$next === false ? null : $next, $def === false ? null : $def]) ?: [strlen($api)]);
    return substr($api, $p, $end - $p);
}

echo "1. source checks\n";
$api   = swr_strip((string)file_get_contents($web . '/api.php'));
$sync  = swr_strip((string)file_get_contents($web . '/includes/user_sync.php'));
$vers  = swr_strip((string)file_get_contents($web . '/includes/setlist_versions.php'));

foreach (['setlists_deleted', 'setlist_restore', 'setlist_delete_forever'] as $action) {
    $c = swr_case($api, $action);
    chk("api.php answers the $action action", $c !== '');
    chk("$action needs a signed-in person (401 otherwise)", strpos($c, 'getAuthenticatedUser()') !== false && strpos($c, '401') !== false);
    chk("$action only ever touches the signed-in person's own lists (the id comes from the sign-in, not the request)",
        strpos($c, "(int)\$authUser['Id']") !== false && strpos($c, '$_GET[\'userId\'') === false && strpos($c, "['userId']") === false);
}
chk('setlist_restore is behind the accounts "saving is paused" brake',
    strpos(swr_case($api, 'setlist_restore'), 'accountWritesRefuseIfOff()') !== false);
chk('setlist_delete_forever is behind the accounts "saving is paused" brake',
    strpos(swr_case($api, 'setlist_delete_forever'), 'accountWritesRefuseIfOff()') !== false);
chk('setlist_restore and setlist_delete_forever are POST only',
    substr_count(swr_case($api, 'setlist_restore'), "REQUEST_METHOD'] !== 'POST'") === 1
    && substr_count(swr_case($api, 'setlist_delete_forever'), "REQUEST_METHOD'] !== 'POST'") === 1);
chk('setlists_deleted applies the public-domain rule to its titles (#57) through the shared helper',
    strpos(swr_case($api, 'setlists_deleted'), 'setlistVersionsBlankUnavailable(') !== false
    && strpos(swr_body($vers, 'setlistVersionsBlankUnavailable'), 'pdScopeUnavailableSongIds(') !== false);
chk('the restore answer names no songs (the app fetches them through the sync, which applies the public-domain rule)',
    strpos(swr_body($vers, 'setlistVersionsRestoreDeleted'), "'songs'") === false);
chk('the machine word, not the sentence, tells the app what happened (rule #35)',
    strpos(swr_case($api, 'setlist_restore'), "'reason'") !== false && strpos(swr_case($api, 'setlist_delete_forever'), "'reason'") !== false);

echo "2. every delete path keeps the copy BEFORE it deletes\n";
$explicit = strpos($api, 'setlistVersionsKeepBeforeDelete($db, $userId, (string)$keepId');
$tomb     = strpos($api, 'userSyncTombstoneWrite($db, $userId, $deletedIds');
chk('explicit delete (protocol 2): the copy is kept before the death marker and the DELETE',
    $explicit !== false && $tomb !== false && $explicit < $tomb);
$legacyKeep = strpos($api, "setlistVersionsKeepBeforeDelete(\$db, \$userId, (string)\$delId, 'deleted')");
$legacyDel  = $legacyKeep === false ? false : strpos($api, '$del->execute();', $legacyKeep);
chk('legacy delete: the copy is kept inside the loop, before this id is deleted, and a failed keep skips the id',
    $legacyKeep !== false && $legacyDel !== false && $legacyDel > $legacyKeep
    && strpos(substr($api, $legacyKeep, $legacyDel - $legacyKeep), 'continue;') !== false);
$expKeep = strpos($sync, "setlistVersionsKeepBeforeDelete(\$db, \$userId, (string)\$setlistId, 'expired')");
$expDel  = $expKeep === false ? false : strpos($sync, '$del->execute();', $expKeep);
chk('expiry: the copy is kept (reason expired) before the row is deleted, and a failed keep leaves the list alone',
    $expKeep !== false && $expDel !== false && $expDel > $expKeep
    && strpos(substr($sync, $expKeep, $expDel - $expKeep), 'continue;') !== false);
chk('the explicit delete does NOT swallow a failed keep (the request fails and the device keeps the delete waiting)',
    (static function () use ($api): bool {
        $p = strpos($api, 'setlistVersionsKeepBeforeDelete($db, $userId, (string)$keepId');
        $q = $p === false ? false : strrpos(substr($api, 0, $p), 'foreach');
        $seg = ($p === false || $q === false) ? '' : substr($api, $q, $p - $q + 120);
        return $seg !== '' && strpos($seg, 'catch') === false;
    })());

echo "3. the restore is one transaction that moves what belonged to the list\n";
$rb = swr_body($vers, 'setlistVersionsRestoreDeleted');
chk('the restore body was found', $rb !== '');
chk('one transaction, committed once, rolled back on any failure',
    substr_count($rb, 'begin_transaction()') === 1 && substr_count($rb, '->commit()') === 1 && strpos($rb, 'rollback()') !== false);
chk('it locks the kept copy first (two taps cannot both win)', strpos($rb, 'FOR UPDATE') !== false);
chk('the collaborators move to the new id', (bool)preg_match('/UPDATE tblSetlistCollaborators SET SetlistId = \?/', $rb));
chk('the schedule moves to the new id', (bool)preg_match('/UPDATE tblSetlistSchedule SET SetlistId = \?/', $rb));
chk('the share links move to the new id (pointer only)', (bool)preg_match('/UPDATE tblSharedSetlists SET SourceSetlistId = \?/', $rb));
chk('a link the person had switched off stays switched off: the restore never writes RevokedAt (or any link expiry)',
    stripos($rb, 'RevokedAt') === false && stripos($rb, 'ExpiresAt') === false);
chk('the restored list has no expiry: its INSERT names no ExpiresAt column', stripos($rb, 'ExpiresAt') === false);
chk('the old id stays dead for ever: the restore never touches the death markers', stripos($rb, 'Tombstone') === false);
chk('the new id is made fresh, never the old one', strpos($rb, 'setlistVersionsNewId()') !== false);
chk('the kept copies of the old id are used up in the same transaction (restoring twice makes one list)',
    (bool)preg_match("/DELETE FROM tblUserSetlistVersions WHERE UserId = \? AND SetlistId = \? AND Reason IN \('deleted','expired'\)/", $rb));
chk('a live list with the old id is refused (409 setlist_live)', strpos($rb, "'setlist_live'") !== false);
$df = swr_body($vers, 'setlistVersionsDeleteForever');
chk('delete for good refuses a live list and only touches this person\'s own rows',
    strpos($df, "'setlist_live'") !== false && (bool)preg_match('/DELETE FROM tblUserSetlistVersions WHERE UserId = \? AND SetlistId = \?/', $df));

echo "4. a real database\n";
$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
$hh = '127.0.0.1'; $pt = 3306; $us = 'root'; $pw = '';
foreach (explode(';', $dsn) as $kv) {
    [$k, $val] = array_pad(explode('=', $kv, 2), 2, '');
    if ($k === 'host') { $hh = $val; } if ($k === 'port') { $pt = (int)$val; } if ($k === 'user') { $us = $val; } if ($k === 'pass') { $pw = $val; }
}
$db = null;
if ($dsn !== '') {
    try { mysqli_report(MYSQLI_REPORT_OFF); $db = @new mysqli($hh, $us, $pw, '', $pt); if ($db->connect_errno) { $db = null; } } catch (\Throwable $_e) { $db = null; }
}
if ($db === null) {
    echo "  SKIP  no database - the storage checks did NOT run. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit($fail === 0 ? 0 : 1);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$name = 'ihymns_t2300_w7_' . getmypid();   /* two runs at once must not drop each other's */
$db->query("DROP DATABASE IF EXISTS `{$name}`");
$db->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->select_db($name);
$db->set_charset('utf8mb4');
try {
    $sql = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
    $db->multi_query($sql);
    do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

    require_once $web . '/includes/user_sync.php';
    require_once $web . '/includes/setlist_templates.php';

    $db->query('SET FOREIGN_KEY_CHECKS = 0');
    $db->query("INSERT INTO tblUsers (Id, Username, PasswordHash, DisplayName) VALUES (1, 'ann', 'x', 'Ann'), (2, 'bob', 'x', 'Bob')");
    $songs = json_encode([['id' => 'MP-1', 'title' => 'Original words', 'songbook' => 'MP', 'number' => 1]]);
    $esc = $db->real_escape_string($songs);

    /** Delete a list the way the sync does: keep the copy, then the row, then the death marker. */
    $deleteLikeSync = static function (int $uid, string $id, string $reason) use ($db): void {
        setlistVersionsKeepBeforeDelete($db, $uid, $id, $reason);
        $db->query("DELETE FROM tblUserSetlists WHERE UserId = $uid AND SetlistId = '$id'"); /* @setlist-version-exempt: test fixture standing in for the sync's delete after the copy was kept */
        $db->query("INSERT INTO tblUserSetlistTombstones (UserId, SetlistId, DeletedAt, Reason) VALUES ($uid, '$id', NOW(), '$reason')");
    };

    chk('the versions table is ready on a schema.sql install', setlistVersionsReady($db));

    /* A list with everything attached to it. */
    $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt) VALUES (1, 'sl-x', 'Sunday', '$esc', NOW(), NOW())");
    $db->query("INSERT INTO tblSetlistCollaborators (SetlistOwnerId, SetlistId, CollaboratorId, Permission) VALUES (1, 'sl-x', 2, 'edit')");
    $db->query("INSERT INTO tblSetlistSchedule (SetlistId, UserId, ScheduledDate) VALUES ('sl-x', 1, '2027-01-03')");
    $db->query("INSERT INTO tblSharedSetlists (ShareId, Data, OwnerUserId, SourceSetlistId, RevokedAt) VALUES
        ('live0001', '{}', 1, 'sl-x', NULL), ('revoked1', '{}', 1, 'sl-x', UTC_TIMESTAMP() - INTERVAL 2 DAY)");

    $deleteLikeSync(1, 'sl-x', 'deleted');
    $list = setlistVersionsDeletedList($db, 1);
    chk('the deleted list is listed once, reason deleted, with its songs', count($list) === 1 && $list[0]['setlistId'] === 'sl-x'
        && $list[0]['reason'] === 'deleted' && strpos($list[0]['songsJson'], 'Original words') !== false);
    chk('another person sees nothing of it', setlistVersionsDeletedList($db, 2) === []);

    $res = setlistVersionsRestoreDeleted($db, 1, 'sl-x');
    chk('restore answers 200 with a NEW id', $res['status'] === 200 && $res['setlist']['id'] !== 'sl-x' && $res['setlist']['oldId'] === 'sl-x'
        && $res['setlist']['name'] === 'Sunday' && $res['setlist']['songCount'] === 1);
    $newId = (string)($res['setlist']['id'] ?? '');
    $live = $db->query("SELECT Name, SongsJson, " . (userSyncExpiryReady($db) ? 'ExpiresAt' : 'NULL AS ExpiresAt') . " FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = '" . $db->real_escape_string($newId) . "'")->fetch_assoc();
    chk('the new list holds the kept name and songs, with no expiry', $live !== null && $live['Name'] === 'Sunday'
        && strpos((string)$live['SongsJson'], 'Original words') !== false && $live['ExpiresAt'] === null);
    $q = fn(string $s) => (int)$db->query($s)->fetch_row()[0];
    $nid = $db->real_escape_string($newId);
    chk('the collaborator followed', $q("SELECT COUNT(*) FROM tblSetlistCollaborators WHERE SetlistOwnerId = 1 AND SetlistId = '$nid' AND CollaboratorId = 2") === 1
        && $q("SELECT COUNT(*) FROM tblSetlistCollaborators WHERE SetlistId = 'sl-x'") === 0);
    chk('the schedule followed', $q("SELECT COUNT(*) FROM tblSetlistSchedule WHERE UserId = 1 AND SetlistId = '$nid'") === 1
        && $q("SELECT COUNT(*) FROM tblSetlistSchedule WHERE SetlistId = 'sl-x'") === 0);
    chk('the live share link followed', $q("SELECT COUNT(*) FROM tblSharedSetlists WHERE ShareId = 'live0001' AND SourceSetlistId = '$nid' AND RevokedAt IS NULL") === 1);
    chk('the share link the person had switched off followed too, and is STILL switched off',
        $q("SELECT COUNT(*) FROM tblSharedSetlists WHERE ShareId = 'revoked1' AND SourceSetlistId = '$nid' AND RevokedAt IS NOT NULL") === 1);
    chk('the old id is still dead (its death marker is untouched)', $q("SELECT COUNT(*) FROM tblUserSetlistTombstones WHERE UserId = 1 AND SetlistId = 'sl-x'") === 1);
    chk('it is no longer in Recently deleted', setlistVersionsDeletedList($db, 1) === []);

    $again = setlistVersionsRestoreDeleted($db, 1, 'sl-x');
    chk('restoring the same list twice is refused (404 deleted_not_found)', $again['status'] === 404 && $again['reason'] === 'deleted_not_found');
    chk('...and it made exactly ONE set list', $q("SELECT COUNT(*) FROM tblUserSetlists WHERE UserId = 1 AND Name = 'Sunday'") === 1);
    chk('another person cannot restore it', setlistVersionsRestoreDeleted($db, 2, 'sl-x')['reason'] === 'deleted_not_found');

    /* An expired list comes back with no expiry. */
    if (userSyncExpiryReady($db)) {
        $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt, ExpiresAt) VALUES (1, 'sl-e', 'Old service', '$esc', NOW(), NOW(), UTC_TIMESTAMP() - INTERVAL 1 DAY)");
        $deleteLikeSync(1, 'sl-e', 'expired');
        $el = setlistVersionsDeletedList($db, 1);
        chk('an expired list is listed, reason expired', count($el) === 1 && $el[0]['reason'] === 'expired');
        $er = setlistVersionsRestoreDeleted($db, 1, 'sl-e');
        $ex = $db->query("SELECT ExpiresAt FROM tblUserSetlists WHERE UserId = 1 AND SetlistId = '" . $db->real_escape_string((string)($er['setlist']['id'] ?? '')) . "'")->fetch_row();
        chk('it comes back with NO expiry', $er['status'] === 200 && $ex !== null && $ex[0] === null);
    } else {
        echo "  SKIP  the expiry column is absent on this schema - expired-list checks did NOT run.\n";
    }

    /* Delete for good. */
    $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt) VALUES (1, 'sl-f', 'Forever', '$esc', NOW(), NOW())");
    $deleteLikeSync(1, 'sl-f', 'deleted');
    chk('another person cannot delete it for good', setlistVersionsDeleteForever($db, 2, 'sl-f')['status'] === 404);
    $fr = setlistVersionsDeleteForever($db, 1, 'sl-f');
    chk('delete for good removes the kept copy', $fr['status'] === 200 && $fr['removed'] >= 1 && setlistVersionsDeletedList($db, 1) === []);
    chk('and the list can no longer be restored', setlistVersionsRestoreDeleted($db, 1, 'sl-f')['reason'] === 'deleted_not_found');
    $liveForever = setlistVersionsDeleteForever($db, 1, $newId);
    chk('a LIVE list is refused (409 setlist_live) and its versions are left alone', $liveForever['status'] === 409 && $liveForever['reason'] === 'setlist_live');

    /* Expired copies (past their 30 days) are not listed. */
    $db->query("INSERT INTO tblUserSetlists (UserId, SetlistId, Name, SongsJson, CreatedAt, UpdatedAt) VALUES (1, 'sl-t', 'Too old', '$esc', NOW(), NOW())");
    $deleteLikeSync(1, 'sl-t', 'deleted');
    $db->query("UPDATE tblUserSetlistVersions SET KeepUntil = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE UserId = 1 AND SetlistId = 'sl-t'");
    chk('a copy past its 30 days is neither listed nor restorable',
        setlistVersionsDeletedList($db, 1) === [] && setlistVersionsRestoreDeleted($db, 1, 'sl-t')['reason'] === 'deleted_not_found');
} finally {
    $db->query("DROP DATABASE IF EXISTS `{$name}`");
}

exit($fail === 0 ? 0 : 1);
