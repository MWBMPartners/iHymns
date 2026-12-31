<?php

declare(strict_types=1);

/**
 * iHymns — the "Title Case song titles" database card, with a real database (#2544, D-232)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: takes away the card's columns, runs the card, and checks the tables end up
 * exactly as a fresh install has them. Also over the card's earlier version, and twice.
 *
 * Needs IHYMNS_TEST_DSN. Without it, says NOT RUN.
 *   php tests/php/test-title-case-card-db.php
 */

require_once __DIR__ . '/lib/live_http_harness.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $ok, mixed $detail = ''): void
{
    global $fail, $pass;
    if ($ok) { $pass++; echo "  PASS  {$label}\n"; return; }
    $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : ' - ' . (is_string($detail) ? $detail : json_encode($detail))) . "\n";
}

$ctx = lh_boot('ihymns_t2544_card_' . getmypid());
if ($ctx === null) {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
$repo = $ctx['repo'];
$db = $ctx['db'];
$d = $ctx['dsn'];

/* A throwaway copy of the script beside its own credentials file; never one in the repository. */
$tmp = sys_get_temp_dir() . '/ihymns-titlecard-' . bin2hex(random_bytes(6));
mkdir($tmp . '/.sql', 0700, true);
mkdir($tmp . '/.auth', 0700);
copy($repo . '/appWeb/.sql/migrate-title-case.php', $tmp . '/.sql/migrate-title-case.php');
$creds = "<?php\n";
foreach (['DB_HOST' => $d['h'], 'DB_PORT' => $d['p'], 'DB_USER' => $d['u'], 'DB_PASS' => $d['w'], 'DB_NAME' => $ctx['dbName']] as $k => $v) {
    $creds .= 'define(' . var_export($k, true) . ', ' . var_export($v, true) . ");\n";
}
file_put_contents($tmp . '/.auth/db_credentials.php', $creds);
register_shutdown_function(static function () use ($ctx, $tmp): void {
    @unlink($tmp . '/.sql/migrate-title-case.php');
    @unlink($tmp . '/.auth/db_credentials.php');
    @rmdir($tmp . '/.sql');
    @rmdir($tmp . '/.auth');
    @rmdir($tmp);
    lh_stop($ctx);
});
$run = static fn(): string => (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp . '/.sql/migrate-title-case.php') . ' 2>&1');

const TABLES = ['tblSongs', 'tblSongAlternativeTitles', 'tblWorks'];
/** Column name, type, null, default and comment, in order. */
$shape = static function () use ($db): array {
    $out = [];
    foreach (TABLES as $t) {
        foreach ($db->query("SHOW FULL COLUMNS FROM `{$t}`")->fetch_all(MYSQLI_ASSOC) as $c) {
            $out[$t][] = [$c['Field'], $c['Type'], $c['Null'], $c['Default'], $c['Comment']];
        }
    }
    return $out;
};
$fresh = $shape();
foreach (TABLES as $t) {
    $names = array_column($fresh[$t], 0);
    chk("schema.sql: {$t} has TitleTyped straight after TitleAsTyped",
        array_search('TitleTyped', $names, true) === array_search('TitleAsTyped', $names, true) + 1, $names);
}

echo "Over the card's earlier version (the tick is there, the typed wording is not)\n";
foreach (TABLES as $t) { $db->query("ALTER TABLE `{$t}` DROP COLUMN IF EXISTS `TitleTyped`"); }
$out = $run();
chk('it adds the column and reports no error', !str_contains($out, 'ERROR') && str_contains($out, 'Done'), $out);
chk('the tables match a fresh install', $shape() === $fresh, $shape());

echo "Twice\n";
$out = $run();
chk('a second run changes nothing and reports no error', !str_contains($out, 'ERROR') && !str_contains($out, '[OK]') && $shape() === $fresh, $out);

echo "From before the card\n";
foreach (TABLES as $t) { $db->query("ALTER TABLE `{$t}` DROP COLUMN IF EXISTS `TitleTyped`, DROP COLUMN IF EXISTS `TitleAsTyped`"); }
$db->query('DROP TABLE tblTitleCaseChanges');
$out = $run();
chk('it adds both columns and the list', !str_contains($out, 'ERROR') && $shape() === $fresh
    && $db->query("SHOW TABLES LIKE 'tblTitleCaseChanges'")->num_rows === 1, $out);

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
