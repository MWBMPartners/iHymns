<?php

declare(strict_types=1);

/**
 * iHymns - an uploaded photo goes with the account: erased on deletion, named in the export (accounts plan W11, #2300)
 * ============================================================================
 *
 * ELI5
 * ----
 * A photo is personal data. When somebody deletes their account the photo must go, and when they ask for
 * "everything you hold about me" the file must at least say that a photo is held. Both rest on the way the
 * photo table is joined to the account, so this guard reads that join from schema.sql and runs the real rules
 * that act on it. (The whole-database erasure and export paths themselves are covered by the real-database
 * tests, which do not run without MySQL: NOT RUN here.)
 *
 *  1. schema.sql ties tblUserAvatars.UserId to tblUsers with ON DELETE CASCADE, and the removal-admin column
 *     with SET NULL (a removed admin never blocks anything).
 *  2. The real erasure rule (accountEraseActionFor) turns that CASCADE into "delete the row".
 *  3. The real export plan keeps tblUserAvatars exported (not excluded), the picture bytes are a binary column
 *     (left out of a text file and named), and no deny-list or secret-looking name hides the table.
 *  4. The migration and schema.sql declare the same table (so a fresh install equals a migrated one), and the
 *     only code that writes the table lives in includes/avatar.php and includes/user_avatar_admin.php.
 *
 *   php tests/php/test-avatar-account-data.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/account_lifecycle.php';
require_once $web . '/includes/account_export.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$schemaPath = getenv('IHYMNS_AVATAR_GUARD_SCHEMA') ?: $repo . '/appWeb/.sql/schema.sql';
$schema = (string)file_get_contents($schemaPath);
preg_match('/CREATE TABLE IF NOT EXISTS tblUserAvatars \((.*?)\n\) ENGINE/s', $schema, $m);
$body = $m[1] ?? '';

echo "1. how the photo table is joined to the account\n";
chk('tblUserAvatars is in schema.sql', $body !== '');
chk('UserId is tied to tblUsers(Id) ON DELETE CASCADE', preg_match('/FOREIGN KEY \(UserId\) REFERENCES tblUsers\(Id\) ON DELETE CASCADE/', $body) === 1);
chk('RemovedBy is tied to tblUsers(Id) ON DELETE SET NULL (a deleted administrator never blocks anything)', preg_match('/FOREIGN KEY \(RemovedBy\) REFERENCES tblUsers\(Id\) ON DELETE SET NULL/', $body) === 1);

echo "2. the real erasure rule\n";
chk('a CASCADE link means "delete the row" for the photo table', accountEraseActionFor('tblUserAvatars', 'UserId', 'CASCADE') === 'delete');
chk('...and a RESTRICT link would refuse, not guess (so a drifted database cannot silently keep a photo)', accountEraseActionFor('tblUserAvatars', 'UserId', 'RESTRICT') === 'refuse');

echo "3. the real export plan\n";
$plan = accountExportPlan([['table' => 'tblUserAvatars', 'column' => 'UserId'], ['table' => 'tblUserAvatars', 'column' => 'RemovedBy']]);
$exported = array_map(fn($e) => $e['table'] . '.' . $e['column'], $plan['export']);
chk('tblUserAvatars.UserId is exported', in_array('tblUserAvatars.UserId', $exported, true));
chk('...and not listed as excluded', !isset(accountExportExcludedTables()['tbluseravatars']));
chk('the picture bytes are a binary column, which the export carries ONLY as the owner\'s own base64 copy (D-046)', preg_match('/ImageData\s+MEDIUMBLOB/i', $body) === 1 && in_array('mediumblob', accountExportBinaryTypes(), true)
    && accountExportBinaryFor('tblUserAvatars', 'UserId') === ['ImageData']);
chk('...never when the row was reached through another link (the administrator who removed somebody else\'s photo)', accountExportBinaryFor('tblUserAvatars', 'RemovedBy') === []);
chk('...and no other binary column is carried (the list names only the photo)', array_keys(accountExportIncludedBinary()) === ['tbluseravatars']);
$jpeg = random_bytes(2000);
$enc = accountExportEncodeBinary(['UserId' => 5, 'ImageData' => $jpeg, 'ContentType' => 'image/jpeg'], ['ImageData']);
chk('the photo is written as base64 and decodes back to the same bytes', $enc['ImageData'] === base64_encode($jpeg) && base64_decode($enc['ImageData'], true) === $jpeg);
chk('a removed photo (bytes wiped) exports null, the note only', accountExportEncodeBinary(['ImageData' => null], ['ImageData'])['ImageData'] === null && accountExportEncodeBinary(['ImageData' => ''], ['ImageData'])['ImageData'] === null);
chk('a row that is not the owner\'s read carries no bytes to encode (nothing selected, key absent stays absent)', !array_key_exists('ImageData', accountExportEncodeBinary(['UserId' => 5], [])));
$big = str_repeat('x', ACCOUNT_EXPORT_MAX_TABLE_BYTES);
$m = fopen('php://temp', 'w+b');
$srcExp = (string)file_get_contents($web . '/includes/account_export.php');
chk('an over-limit photo is cut by the table limit and marked truncated (the encoded row is measured against the table limit)',
    strlen(json_encode(accountExportEncodeBinary(['ImageData' => $big], ['ImageData']), ACCOUNT_EXPORT_JSON_FLAGS)) > ACCOUNT_EXPORT_MAX_TABLE_BYTES
    && preg_match('/\$enc\s*=\s*json_encode\(\$copy.*?if \(\$bytes \+ \$size > \$tableLimit\) \{ \$truncated = true; break; \}/s', $srcExp) === 1
    && preg_match('/accountExportEncodeBinary\(\$copy, \$binaryKeep\).*?json_encode\(\$copy/s', $srcExp) === 1);
fclose($m);
chk('no secret-looking column name in the photo table (every column is allowed into the file)', array_reduce(
    preg_match_all('/^\s+(\w+)\s+(?:INT|VARCHAR|CHAR|MEDIUMBLOB|DATETIME)\b/m', $body, $cols) ? $cols[1] : [],
    fn($ok, $c) => $ok && accountExportColumnAllowed($c), true));

echo "4. one definition, one writer\n";
$mig = (string)file_get_contents($repo . '/appWeb/.sql/migrate-accounts-ux.php');
chk('the migration declares the same table, column by column (names and types)', (function () use ($mig, $body) {
    if (!preg_match("/CREATE TABLE tblUserAvatars \((.*?)\) ENGINE=InnoDB/s", $mig, $mm)) { return false; }
    $norm = static fn(string $t): array => (preg_match_all('/^\s+(\w+)\s+([A-Z]+(?:\(\d+\))?)/m', $t, $c) ? array_combine($c[1], $c[2]) : []);
    $a = $norm($mm[1]); $b = $norm($body);
    unset($a['UNIQUE'], $a['INDEX'], $a['CONSTRAINT'], $b['UNIQUE'], $b['INDEX'], $b['CONSTRAINT'], $a['FOREIGN'], $b['FOREIGN']);
    return $a !== [] && $a === $b;
})());
$writers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if (!str_ends_with($rel, '.php') || str_contains($rel, 'vendor/') || str_starts_with($rel, 'lib/')) { continue; }
    $src = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($f->getPathname()));
    if (preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+tblUserAvatars\b/i', $src)) { $writers[] = $rel; }
}
sort($writers);
chk('only the two avatar cores write the table (' . implode(', ', $writers) . ')', $writers === ['includes/avatar.php', 'includes/user_avatar_admin.php']);
echo "  NOT RUN  the real-database erasure and export of a photo row (no MySQL here); the rules above ARE run.\n";

exit($fail === 0 ? 0 : 1);
