<?php
declare(strict_types=1);
/**
 * iHymns - every venue / service-time write checks WHOSE church it is (#2423 item 3, rules #34 and #35)
 * ============================================================================
 * ELI5: the Venues page now lets church admins in, so every save and delete must first check that the church
 * is the person's own. This guard reads the page and the API from the source and fails if any write action
 * skips that check. The list of actions comes from the source itself, never from a list typed here.
 *
 * Usage: php tests/php/test-venues-ownership-guard.php   (exit 0 = pass)
 */
$root = getenv('IHYMNS_GUARD_ROOT') ?: dirname(__DIR__, 2);   /* the env override lets the mutation proofs run on a COPY of the tree */
$page = (string)file_get_contents($root . '/appWeb/public_html/manage/venues.php');
$api  = (string)file_get_contents($root . '/appWeb/public_html/api.php');
$core = (string)file_get_contents($root . '/appWeb/public_html/includes/venue_admin.php');
$strip = static fn(string $s): string => preg_replace(['~/\*.*?\*/~s', '~^\s*//.*$~m'], '', $s) ?? $s;
$page = $strip($page); $api = $strip($api); $core = $strip($core);

$fail = []; $checked = 0;

/* 1. The page: take the POST switch from the source; every case that writes must call the check for ITSELF. */
if (!preg_match("~switch\s*\(\s*\\\$action\s*\)\s*\{(.*?)\n\s{8}\}\s*\} catch~s", $page, $sw)) {
    fwrite(STDERR, "FAIL: could not find the POST switch in venues.php - the shape changed and this guard would check nothing.\n"); exit(1);
}
preg_match_all("~case\s+'([a-z_]+)'\s*:\s*\{(.*?)\n\s{12}\}~s", $sw[1], $cases, PREG_SET_ORDER);
if (count($cases) < 4) { fwrite(STDERR, "FAIL: found " . count($cases) . " POST actions in venues.php (expected at least 4).\n"); exit(1); }
foreach ($cases as [$_, $name, $body]) {
    $checked++;
    $writes = (bool)preg_match('~venueAdmin(Save|Delete)\w*\(~', $body);
    if (!$writes) { $fail[] = "venues.php case '$name' calls no venueAdmin write - add it to this guard's reading or remove it."; continue; }
    $callPos  = strpos($body, "venuesRequireOwnership(\$db, '$name'");
    $writePos = preg_match('~venueAdmin(Save|Delete)\w*\(~', $body, $m, PREG_OFFSET_CAPTURE) ? $m[0][1] : -1;
    if ($callPos === false) { $fail[] = "venues.php case '$name' writes without venuesRequireOwnership(\$db, '$name', ...)."; }
    elseif ($callPos > $writePos) { $fail[] = "venues.php case '$name' checks ownership AFTER writing."; }
}
if (!preg_match('~function venuesRequireOwnership\b.*?venueAdminOwnershipRefusal\(~s', $page)) { $fail[] = 'venuesRequireOwnership() does not call venueAdminOwnershipRefusal().'; }
if (!preg_match("~venueAdminOwnershipRefusal\(\\\$db,\s*\\\$action,\s*\\\$_POST~", $page)) { $fail[] = 'venuesRequireOwnership() must pass the action and the posted fields to the shared check.'; }
if (str_contains($page, 'userCanLeadServicesOf')) { $fail[] = 'venues.php uses userCanLeadServicesOf(): Service leaders must not manage venues (D-135).'; }
if (!str_contains($page, 'userIsOrgAdminOf(')) { $fail[] = 'venues.php does not use userIsOrgAdminOf() for its gate.'; }

/* 2. The shared check must know every action the page has (a case it does not know is refused, but then the page breaks). */
foreach ($cases as [$_, $name]) {
    if (!str_contains($core, "case '$name':")) { $fail[] = "venueAdminOwnershipRefusal() has no case for '$name'."; }
}

/* 3. The four API twins: derived from the source (every case 'org_admin_venue_*' / 'org_admin_schedule_*' that writes). */
preg_match_all("~case\s+'(org_admin_(?:venue|schedule)_(?:save|delete))'\s*:\s*\{(.*?)\n        \}~s", $api, $apiCases, PREG_SET_ORDER);
if (count($apiCases) !== 4) { $fail[] = 'api.php: expected 4 org_admin_venue_* / org_admin_schedule_* write cases, found ' . count($apiCases) . '.'; }
foreach ($apiCases as [$_, $name, $body]) {
    $checked++;
    $short = substr($name, strlen('org_admin_'));   /* org_admin_venue_save -> venue_save */
    if (!str_contains($body, "venueAdminOwnershipRefusal(\$db, '$short'")) { $fail[] = "api.php case '$name' does not call venueAdminOwnershipRefusal(\$db, '$short', ...)."; }
    if (!str_contains($body, 'userCanActOnOrg(')) { $fail[] = "api.php case '$name' no longer shows userCanActOnOrg() (rule #1587)."; }
    $callPos = strpos($body, 'venueAdminOwnershipRefusal(');
    if (preg_match('~venueAdmin(Save|Delete)\w*\(~', $body, $m, PREG_OFFSET_CAPTURE) && $callPos !== false && $callPos > $m[0][1]) {
        $fail[] = "api.php case '$name' checks ownership AFTER writing.";
    }
}

/* 4. Inside the shared check, every branch must really consult the person's right to act (review S2 hardening):
      each action's case calls $mayActOn(, EVERY row it loads (venueAdminGetVenue / venueAdminGetSchedule) is followed by
      $mayActOn((int)$row['OrgId']) and a missing-row answer, venue_save also checks the posted org_id, and a time is
      judged by its VENUE's church. Removing a branch's check turns this red. */
if (!preg_match('~function venueAdminOwnershipRefusal\b.*?switch\s*\(\s*\$action\s*\)\s*\{(.*?)\n    \}\n~s', $core, $rf)) {
    $fail[] = 'could not read the switch inside venueAdminOwnershipRefusal().';
} else {
    preg_match_all("~case\s+'([a-z_]+)'\s*:(.*?)(?=\n        case\s+'|\z)~s", $rf[1], $rc, PREG_SET_ORDER);
    if (count($rc) < 4) { $fail[] = 'venueAdminOwnershipRefusal() has fewer than 4 action cases.'; }
    foreach ($rc as [$_, $name, $body]) {
        $checked++;
        if (substr_count($body, '$mayActOn(') < 1) { $fail[] = "venueAdminOwnershipRefusal() case '$name' never calls \$mayActOn()."; }
        if (preg_match_all('~\$(\w+)\s*=\s*venueAdminGet(?:Venue|Schedule)\(~', $body, $loads)) {
            foreach ($loads[1] as $var) {
                if (!preg_match('~\$mayActOn\(\s*\(int\)\s*\$' . $var . '\[\'OrgId\'\]\s*\)~', $body)) {
                    $fail[] = "venueAdminOwnershipRefusal() case '$name' loads \${$var} but never checks mayActOn on its OrgId.";
                }
                if (!preg_match('~\$' . $var . '\s*===\s*null~', $body)) { $fail[] = "case '$name' does not handle \$$var being missing."; }
            }
        }
        if ($name === 'venue_save' && !preg_match("~\\\$mayActOn\(\s*\(int\)\(\\\$input\['org_id'\]~", $body)) { $fail[] = "case 'venue_save' no longer checks the posted org_id."; }
        if ($name === 'schedule_delete' && !str_contains($body, 'venueAdminGetSchedule(')) { $fail[] = "case 'schedule_delete' no longer loads the existing time."; }
        if ($name === 'venue_delete' && !str_contains($body, 'venueAdminGetVenue(')) { $fail[] = "case 'venue_delete' no longer loads the existing venue."; }
        if ($name === 'schedule_save' && (!str_contains($body, 'venueAdminGetSchedule(') || !str_contains($body, 'venueAdminGetVenue('))) { $fail[] = "case 'schedule_save' must check both the venue and the existing time."; }
        if (!str_contains($body, '$deny()')) { $fail[] = "case '$name' can never refuse."; }
    }
    if (!preg_match('~An action this check does not know is refused[^\n]*\n\s*return \$deny\(\);~', (string)file_get_contents($root . '/appWeb/public_html/includes/venue_admin.php'))) { $fail[] = 'an unknown action is no longer refused at the end of venueAdminOwnershipRefusal().'; }
}
if (!preg_match('~function venueAdminGetSchedule\b.*?v\.OrgId\s+AS\s+OrgId~s', $core)) { $fail[] = 'venueAdminGetSchedule() must report the VENUE\'s church as OrgId (a time is judged by its venue).'; }
if (!preg_match('~function venueAdminSaveVenue\b.*?UPDATE tblOrgServiceSchedules SET OrgId~s', $core)) { $fail[] = 'venueAdminSaveVenue() must move a venue\'s service times with it.'; }

/* 5. The "may this person act on this church?" answers themselves must not be hollow. */
if (!preg_match('~\$mayActOnOrg\s*=\s*static function \(int \$orgId\)[^{]*\{\s*return\s+\$isStaff\s*\|\|\s*\(\$orgId\s*>\s*0\s*&&\s*in_array\(\$orgId,\s*\$myOrgIds,\s*true\)\);~s', $page)) {
    $fail[] = 'venues.php: $mayActOnOrg is no longer "staff, or one of my own churches" (it must not be a constant true).';
}
if (!preg_match('~function venuesRequireOwnership\b.*?if\s*\(\$refusal\s*===\s*null\)\s*\{\s*return;\s*\}.*?throw\s+new~s', $page)) {
    $fail[] = 'venuesRequireOwnership() no longer throws on a refusal.';
}
foreach ($apiCases as [$_, $name, $body]) {
    if (!preg_match('~if\s*\(\$refusal\s*!==\s*null\)\s*\{.*?sendJson\(.*?break;~s', $body)) { $fail[] = "api.php case '$name' ignores \$refusal (it must answer and stop when it is not null)."; }
    if (!preg_match('~static function \(int \$o\) use \(\$authUser\): bool \{\s*return userCanActOnOrg\(\$authUser,\s*\$o\);~s', $body)) { $fail[] = "api.php case '$name': the \$mayActOn closure no longer returns userCanActOnOrg(\$authUser, \$o)."; }
    if (!preg_match('~if\s*\(!is_array\(\$body\)\)\s*\{\s*sendJson\([^;]*400\)~s', $body)) { $fail[] = "api.php case '$name' no longer answers 400 to a body that is not a JSON object."; }
}

if ($fail) { fwrite(STDERR, "FAIL: venue ownership guard (#2423):\n"); foreach ($fail as $f) { fwrite(STDERR, "  - $f\n"); } exit(1); }
echo "PASS: $checked write action(s) (page and API) check church ownership before writing.\n";
exit(0);
