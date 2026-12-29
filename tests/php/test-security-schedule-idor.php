<?php
/**
 * test-security-schedule-idor.php — regression guard for the cross-tenant
 * IDOR fixed on 2026-08-29 (redo security audit finding F1).
 *
 * The `org_admin_schedule_save` API action, on an UPDATE (schedule_id > 0),
 * must re-check the caller against the EXISTING schedule row's current owning
 * org — not only the org derived from the posted venue_id — or an admin of
 * org A could re-parent org B's schedule onto their own venue.
 * `org_admin_venue_save` already guards its own existing-row case; this test
 * pins the same discipline onto schedule_save so the fix cannot silently
 * regress (rule #34: tree-derived + mutation-proven).
 *
 * DB-free: it reads the api.php source and asserts the guard is present and
 * ordered BEFORE the write core call. Mutation-proven: deleting the
 * `venueAdminGetSchedule($db, $existingScheduleId)` re-check makes this RED.
 */

declare(strict_types=1);

$apiPath = dirname(__DIR__, 2) . '/appWeb/public_html/api.php';
$src = file_get_contents($apiPath);
if ($src === false) {
    fwrite(STDERR, "FAIL: cannot read api.php\n");
    exit(1);
}

$fails = 0;
$check = static function (bool $ok, string $msg) use (&$fails): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $msg . "\n";
    if (!$ok) { $fails++; }
};

/* Isolate the org_admin_schedule_save case body (up to the next `case '`). */
$startTok = "case 'org_admin_schedule_save':";
$start = strpos($src, $startTok);
$check($start !== false, "found the org_admin_schedule_save case");
$body = '';
if ($start !== false) {
    $next = strpos($src, "case '", $start + strlen($startTok));
    $body = substr($src, $start, ($next !== false ? $next - $start : 4000));
}

/* #2423: the existing-row and posted-venue church checks moved into the ONE shared check
   (venueAdminOwnershipRefusal() in includes/venue_admin.php), used by the page AND the API. This case must
   call it for 'schedule_save' BEFORE writing, with a closure that really asks userCanActOnOrg(); the shared
   check must load the existing time, judge it by ITS church, and also judge the venue the time goes on. */
$posRefusal = strpos($body, "venueAdminOwnershipRefusal(\$db, 'schedule_save'");
$posSave    = strpos($body, 'venueAdminSaveSchedule($db, $body)');
$check($posRefusal !== false && $posSave !== false && $posRefusal < $posSave, "the shared ownership check for 'schedule_save' runs BEFORE venueAdminSaveSchedule()");
$check((bool)preg_match('/return\s+userCanActOnOrg\s*\(\s*\$authUser\s*,\s*\$o\s*\)/', $body), "the check is given a closure that asks userCanActOnOrg(\$authUser, ...)");
$core = (string)file_get_contents(dirname(__DIR__, 2) . '/appWeb/public_html/includes/venue_admin.php');
$core = (string)preg_replace('~/\*.*?\*/~s', '', $core);
$hasCase = preg_match("~case 'schedule_save':(.*?)case 'schedule_delete':~s", $core, $m) === 1;
$sb = $hasCase ? $m[1] : '';
$check($hasCase, "found the 'schedule_save' branch of the shared check");
$check((bool)preg_match('/\$existing\s*=\s*venueAdminGetSchedule\s*\(\s*\$db\s*,\s*\$scheduleId\s*\)/', $sb), "the shared check re-loads the EXISTING schedule by its own id");
$check((bool)preg_match('/\$mayActOn\s*\(\s*\(int\)\s*\$existing\[\'OrgId\'\]\s*\)/', $sb), "...and checks the person's right on the EXISTING schedule's church");
$check((bool)preg_match('/\$mayActOn\s*\(\s*\(int\)\s*\$venue\[\'OrgId\'\]\s*\)/', $sb), "...and on the posted venue's church");

if ($fails > 0) {
    fwrite(STDERR, "\n$fails assertion(s) failed — the schedule IDOR guard has regressed.\n");
    exit(1);
}
echo "\nAll org_admin_schedule_save IDOR-guard assertions passed.\n";
