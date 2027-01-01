<?php

declare(strict_types=1);

/**
 * tests/php/test-admin-organisation-update-db.php — leaving something out means keep (#2581)
 *
 * Copyright (c) 2027 MWBM Partners Ltd.
 *
 * ELI5: a program that changes only an organisation's name must not, by saying
 * nothing else, wipe its licences, its description or switch it off.
 *
 * Detail: runs the real api.php `admin_organisation_update` against a throw-away
 * database built from schema.sql. Left out = keep; null, '' or [] = clear.
 * Needs IHYMNS_TEST_DSN; without it nothing is checked and it says so.
 *
 * USAGE: php tests/php/test-admin-organisation-update-db.php
 */

require __DIR__ . '/lib/live_http_harness.php';

$passed = 0; $failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  \xE2\x9C\x85 {$label}\n"; }
    else { $failed++; echo "  \xE2\x9D\x8C {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

$ctx = lh_boot('ihymns_t2581_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - the organisation update checks did NOT run. Set IHYMNS_TEST_DSN.\n";
    exit(0);
}
register_shutdown_function(static function () use ($ctx): void { lh_stop($ctx); });
$db    = $ctx['db'];
$token = lh_seed($ctx)['token'];
$db->query("UPDATE `tblUsers` SET `Role` = 'global_admin' WHERE `Id` = 1");
$db->query("UPDATE `tblLicenceTypes` SET `Enabled` = 0 WHERE `LicenceKey` = 'custom'");
$db->query("INSERT INTO `tblOrganisations` (`Id`, `Name`, `Slug`) VALUES (2, 'Parent Body', 'parent-body')");

$reset = static function () use ($db): void {
    $db->query('DELETE FROM `tblOrganisationLicences` WHERE `OrganisationId` = 1');
    $db->query("UPDATE `tblOrganisations` SET `Name` = 'Test Church', `Slug` = 'old-link', `ParentOrgId` = 2,
        `Description` = 'A small church', `LicenceType` = 'ccli', `LicenceNumber` = 'L-1', `IsActive` = 1 WHERE `Id` = 1");
    $db->query("INSERT INTO `tblOrganisationLicences` (`OrganisationId`, `LicenceType`, `LicenceNumber`, `IsActive`) VALUES
        (1, 'ccli', 'L-1', 1), (1, 'mrl', 'M-2', 1), (1, 'custom', 'C-3', 1), (1, 'ihymns_pro', 'P-4', 0)");
};
$org = static function () use ($db): string {
    $r = $db->query('SELECT `Name`, `Slug`, `ParentOrgId`, `Description`, `LicenceType`, `LicenceNumber`, `IsActive`
                       FROM `tblOrganisations` WHERE `Id` = 1')->fetch_row();
    return implode('|', array_map(static fn($v): string => $v === null ? 'NULL' : (string)$v, $r));
};
$held = static function () use ($db): string {
    $rows = $db->query('SELECT `LicenceType`, `LicenceNumber` FROM `tblOrganisationLicences`
                         WHERE `OrganisationId` = 1 ORDER BY `LicenceType`')->fetch_all(MYSQLI_NUM);
    return implode(',', array_map(static fn(array $r): string => $r[0] . ':' . $r[1], $rows));
};
$api = static function (array $body) use ($ctx, $token): int {
    return lh_call($ctx, 'alpha', 'admin_organisation_update', ['bearer' => $token,
        'body' => ['id' => 1] + $body])['status'];
};
$ALL = 'ccli:L-1,custom:C-3,ihymns_pro:P-4,mrl:M-2';
$ROW = 'Test Church|old-link|2|A small church|ccli|L-1|1';

echo "\n(1) left out means keep:\n";
$reset();
$s = $api(['name' => 'New Name']);
ok('a new name alone changes only the name', $s === 200 && $org() === 'New Name|old-link|2|A small church|ccli|L-1|1', "{$s} " . $org());
ok('and every licence stays, switched off or not', $held() === $ALL, $held());

echo "\n(2) sent but empty means clear:\n";
$reset();
$s = $api(['name' => 'Test Church', 'description' => '', 'parent_org_id' => null, 'is_active' => false, 'licence_number' => '']);
ok('empty description, parent, switch and number are cleared', $s === 200 && $org() === 'Test Church|old-link|NULL||ccli||0', "{$s} " . $org());
ok("the main licence's own number is cleared too", $held() === 'ccli:,custom:C-3,ihymns_pro:P-4,mrl:M-2', $held());
$reset();
$s = $api(['name' => 'Renamed', 'slug' => '']);
ok('an empty web address is made again from the name', $s === 200 && str_starts_with($org(), 'Renamed|renamed|'), "{$s} " . $org());
$reset();
$s = $api(['name' => 'Test Church', 'additional_licences' => []]);
ok('an empty list of extra licences clears them, keeping the main and a switched-off one',
    $s === 200 && $held() === 'ccli:L-1,custom:C-3' && $org() === $ROW, "{$s} " . $held() . ' ' . $org());

echo "\n(3) the main licence on its own:\n";
$reset();
$s = $api(['name' => 'Test Church', 'licence_type' => 'mrl']);
ok('a new main licence keeps the others, and their numbers', $s === 200 && $held() === $ALL
    && str_contains($org(), '|mrl|M-2|'), "{$s} " . $held() . ' ' . $org());
$reset();
$s = $api(['name' => 'Test Church', 'licence_type' => 'ihymns_basic']);
ok("a type not held yet never gets the old type's number", $s === 200 && str_contains($org(), '|ihymns_basic||')
    && str_contains($held(), 'ihymns_basic:,') && str_contains($held(), 'ccli:L-1'), "{$s} " . $held() . ' ' . $org());
$reset();
$s = $api(['name' => 'Test Church', 'licence_type' => 'none']);
ok('no main licence means no number', $s === 200 && str_contains($org(), '|none||'), "{$s} " . $org());
$reset();
$s = $api(['name' => 'Test Church', 'licence_type' => 'ccli']);
ok('the same type sent again keeps its number', $s === 200 && str_contains($org(), '|ccli|L-1|'), "{$s} " . $org());
$reset();
foreach (['none', '', null] as $i => $empty) {
    $reset();
    $s = $api(['name' => 'Test Church', 'licence_type' => $empty, 'licence_number' => '']);
    ok("clearing the main licence removes it and only it ({$i})", $s === 200
        && $held() === 'custom:C-3,ihymns_pro:P-4,mrl:M-2' && str_contains($org(), '|none||'), "{$s} " . $held() . ' ' . $org());
}
$reset();
$s = $api(['name' => 'Test Church', 'licence_number' => 'L-9']);
ok('a new number alone reaches the main licence', $s === 200 && $held() === 'ccli:L-9,custom:C-3,ihymns_pro:P-4,mrl:M-2'
    && str_contains($org(), '|ccli|L-9|'), "{$s} " . $held() . ' ' . $org());

echo "\n" . ($failed === 0 ? 'PASS' : 'FAIL') . ": {$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
