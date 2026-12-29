<?php

declare(strict_types=1);

/**
 * iHymns - restore keeps numbers as numbers
 *
 * A restore, a duplicate and a new draft all write a song's whole-number columns through
 * ed2_snapshotIntValue(). Treating "First published year" as a yes/no tick turned 1779 into 1.
 * The columns are taken from ED2_META_FIELDS in api2.php and their types from schema.sql, so a
 * new number column that is treated as a tick fails here. The real function is cut out of
 * api2.php, so there is no second copy to drift. No database needed.
 */

$repo = dirname(__DIR__, 2);
$api  = (string)file_get_contents($repo . '/appWeb/public_html/manage/editor/api2.php');
$sql  = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
$fail = 0;
function chk(string $label, bool $ok): void
{
    global $fail;
    if (!$ok) { $fail++; }
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $label . "\n";
}

chk('found the function', preg_match('/^function ed2_snapshotIntValue\(.*?^\}/ms', $api, $fn) === 1);
eval($fn[0] ?? 'function ed2_snapshotIntValue(string $f, mixed $r): array { return [false, null]; }');

chk('the restore uses it', substr_count($api, 'ed2_snapshotIntValue($field, $raw)') === 1);

chk('found the field list', preg_match('/const ED2_META_FIELDS = \[(.*?)^\];/ms', $api, $list) === 1);
preg_match_all("/'(\w+)'\s*=>\s*\['(\w+)',\s*'i'\]/", $list[1] ?? '', $fields, PREG_SET_ORDER);
chk('found whole-number fields', count($fields) >= 3);
chk('found the songs table', preg_match('/CREATE TABLE IF NOT EXISTS `?tblSongs`?\s*\((.*?)^\)/ms', $sql, $table) === 1);

foreach ($fields as [, $field, $column]) {
    $found = preg_match('/^\s*`?' . $column . '`?\s+([A-Z]+(?:\(\d+\))?)/m', $table[1] ?? '', $type) === 1;
    chk("$column is in the schema", $found);
    if (!$found) { continue; }
    if ($type[1] === 'TINYINT(1)' || $type[1] === 'BOOLEAN') {
        chk("$column (tick) stays 0 or 1", ed2_snapshotIntValue($field, '1') === [true, 1] && ed2_snapshotIntValue($field, '0') === [true, 0]);
    } else {
        chk("$column (number) keeps its value", ed2_snapshotIntValue($field, '1779') === [true, 1779]);
        chk("$column (number) keeps a blank blank", ed2_snapshotIntValue($field, null) === [true, null] && ed2_snapshotIntValue($field, '') === [true, null]);
    }
}
foreach ([1, 499, 2101] as $bad) {
    chk("a year of $bad is not written", ed2_snapshotIntValue('firstPublishedYear', $bad) === [false, null]);
}

exit($fail === 0 ? 0 : 1);
