<?php

declare(strict_types=1);

/**
 * iHymns — the shape of api2 `revision_restore` (#1601, D-144, plan section A)
 *
 * ELI5: the restore step order matters. Before anything is replaced a copy of the current song
 * must be saved; if that copy cannot be saved nothing may be restored; an unreadable saved copy is
 * refused before the database is touched; and the answer must say what was and was not restored.
 * The database behaviour itself is proven by test-revision-restore-db.php; this reads the case body.
 *
 *   php tests/php/test-revision-restore-endpoint.php
 */
$web = dirname(__DIR__, 2) . '/appWeb/public_html';
$pass = 0; $fail = 0;
function ok(string $label, bool $cond): void { global $pass, $fail; if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}\n"; } }
function stripPhpComments(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
}
function caseBlock(string $src, string $name): string
{
    $p = strpos($src, "case '{$name}': {");
    if ($p === false) { return ''; }
    $i = strpos($src, '{', $p); $d = 0;
    for ($k = $i, $n = strlen($src); $k < $n; $k++) {
        if ($src[$k] === '{') { $d++; } elseif ($src[$k] === '}') { $d--; if ($d === 0) { return substr($src, $i, $k - $i + 1); } }
    }
    return '';
}
$src  = stripPhpComments((string)file_get_contents(getenv('IHYMNS_TEST_API2') ?: ($web . '/manage/editor/api2.php')));
$case = caseBlock($src, 'revision_restore');
$pos = static fn(string $n): int => ($p = strpos($case, $n)) === false ? -1 : $p;
ok('the case was found', strlen($case) > 1000);
ok('an unreadable copy is refused (422 snapshot_unrecognised) BEFORE the transaction opens', $pos('songSnapshotNormalise(') > 0 && $pos("'snapshot_unrecognised'") > $pos('songSnapshotNormalise(') && $pos("'snapshot_unrecognised'") < $pos('begin_transaction'));
ok('one transaction, one commit for the restore itself', substr_count($case, 'begin_transaction()') === 1 && substr_count($case, '$db->commit()') === 1);
$order = ['begin_transaction', "FOR UPDATE", "'before-restore', true, true", 'ed2_applySongSnapshot(', "'restore', true", '$db->commit()'];
$ps = array_map($pos, $order);
ok('lock the song -> safety copy -> apply -> restore revision -> commit, in that order', !in_array(-1, $ps, true) && $ps === (function ($a) { sort($a); return $a; })($ps));
ok('the safety copy is forced AND strict', (bool)preg_match("/ed2_touchRevision\(\\\$db, \\\$songId, \\\$ed2UserId, 'before-restore', true, true\)/", $case));
ok('a safety copy that fails or comes back empty rolls back and answers 500 safety_copy_failed (nothing restored)', substr_count($case, "'safety_copy_failed'") === 2 && preg_match_all('/rollback\(\);\s*ed2_respond\(\[[^;]*safety_copy_failed/s', $case) === 2);
ok('the restore uses the normalised snapshot, never the raw one', (bool)preg_match('/ed2_applySongSnapshot\(\$db, \$songId, \$normSnap\)/', $case));
foreach (['restored', 'kept', 'cleared', 'notRestored', 'safetyRevisionId', 'songId'] as $k) {
    ok("the answer carries '{$k}'", (bool)preg_match("/ed2_respond\(\[\s*'ok'\s*=> true[\s\S]*'{$k}'/", $case));
}
ok('the answer is built after the commit from the stored song (read back)', $pos('ed2_buildSongSnapshot($db, $songId)') > $pos('$db->commit()'));
ok('a move to another songbook is reported, not performed', str_contains($case, "'field' => 'songbook'") && !str_contains($case, 'songRelocate('));
ok('translation links are said to be left alone', str_contains($case, "'translation links'"));
echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
