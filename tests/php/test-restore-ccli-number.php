<?php

declare(strict_types=1);

/**
 * iHymns - restoring in the old editor keeps the CCLI number
 *
 * The old editor's restore_revision read the saved copy's key as 'CCLI'. A saved copy is a
 * tblSongs row, whose column is `Ccli` (`ccli` on older installs), so every restore blanked
 * the number. This checks the reader, that a copy without the key changes nothing, and that
 * every other key the restore reads is spelled as schema.sql spells the column. The real
 * function is cut out of api.php, so there is no second copy to drift. No database needed.
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 */

$repo = dirname(__DIR__, 2);
$api  = (string)file_get_contents($repo . '/appWeb/public_html/manage/editor/api.php');
$sql  = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
$fail = 0;
function chk(string $label, bool $ok): void
{
    global $fail;
    if (!$ok) { $fail++; }
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

chk('found the function', preg_match('/^function ed1_snapshotCcli\(.*?^\}/ms', $api, $fn) === 1);
eval($fn[0] ?? 'function ed1_snapshotCcli(array $p): ?string { return null; }');

chk('found the restore', preg_match("/case 'restore_revision':(.*?)case 'credit_search':/s", $api, $case) === 1
    || preg_match("/case 'restore_revision':(.*?)\n    case '/s", $api, $case) === 1);
$restore = $case[1] ?? '';

chk('found the songs table', preg_match('/CREATE TABLE IF NOT EXISTS `?tblSongs`?\s*\((.*?)^\)/ms', $sql, $table) === 1);
preg_match_all('/^\s+`?([A-Z]\w*)`?\s+(?:INT|TINYINT|SMALLINT|BIGINT|VARCHAR|CHAR|TEXT|MEDIUMTEXT|DATETIME|TIMESTAMP|JSON|BOOLEAN)/m', $table[1] ?? '', $cols);
$columns = $cols[1];
$ccliColumn = current(preg_grep('/^ccli$/i', $columns) ?: ['']);
chk('the CCLI column is in the schema', $ccliColumn !== '');

foreach ([$ccliColumn, 'ccli', 'CCLI'] as $key) {
    chk("a copy with the key '$key' gives the number", ed1_snapshotCcli(['Title' => 'x', $key => '22025']) === '22025');
}
chk('a copy with a blank number restores the blank', ed1_snapshotCcli([$ccliColumn => '']) === '');
chk('a copy with no key changes nothing', ed1_snapshotCcli(['Title' => 'x']) === null);
chk('a copy with an empty (null) value changes nothing', ed1_snapshotCcli([$ccliColumn => null]) === null);

chk('the restore uses the function', substr_count($restore, 'ed1_snapshotCcli($restorePayload)') === 1);
chk('no value keeps the current number', preg_match('/\bCCLI\s*=\s*COALESCE\(\?,\s*CCLI\)/i', $restore) === 1);

preg_match_all("/\\\$restorePayload\['(\w+)'\]/", $restore, $keys);
chk('found the keys the restore reads', count($keys[1]) >= 5);
foreach (array_unique($keys[1]) as $key) {
    /* 'song' is the wrapper of a whole-record copy, not a column. */
    if ($key === 'song') { continue; }
    chk("the key '$key' is spelled as the column is", in_array($key, $columns, true));
}

exit($fail === 0 ? 0 : 1);
