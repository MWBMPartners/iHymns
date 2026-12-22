<?php

declare(strict_types=1);

/**
 * iHymns — the leader's private notes on set list songs (#2305, D-037, plan phase W8)
 *
 * ELI5
 * ----
 * A leader's note belongs to the leader. This test proves, with the real PHP
 * functions: a note is kept when it is sent, cleared when sent empty and left
 * alone when the key is missing (so an older app can never wipe it); a
 * collaborator or an edit-link holder can neither see nor change a note; and a
 * song that is in the list twice never gets a note by guesswork (rule #51).
 * It then reads the real source to prove where notes must NOT go (share links,
 * followers, projector) and that they ARE in the account export.
 *
 * Real: setlistCollabSanitiseSongs, setlistCollabFinaliseNotes, setlistCollabStripNotes,
 * setlistLeaderNoteClean, accountExportColumnAllowed. Source reads are comment-stripped
 * and the file lists come from the tree (rule #34). Each source rule is re-run against
 * a deliberately broken copy and must go red (mutation proofs at the bottom).
 *
 *   php tests/php/test-setlist-leader-notes.php
 *
 * Exit 0 = clean, 1 = at least one check failed.
 */

$repoRoot = dirname(__DIR__, 2);
$web      = $repoRoot . '/appWeb/public_html';
require_once $web . '/includes/setlist_collab.php';
require_once $web . '/includes/account_export.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond): void
{
    global $fail, $pass;
    if ($cond) { $pass++; echo "  ok    $label\n"; return; }
    $fail++; echo "  FAIL  $label\n";
}
function stripComments(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $tok) {
        if (is_array($tok)) {
            $out .= ($tok[0] === T_COMMENT || $tok[0] === T_DOC_COMMENT) ? "\n" : $tok[1];
        } else {
            $out .= $tok;
        }
    }
    return $out;
}
function fnBody(string $code, string $name): string
{
    if (!preg_match('/function\s+' . preg_quote($name, '/') . '\s*\(/', $code, $m, PREG_OFFSET_CAPTURE)) { return ''; }
    $i = strpos($code, '{', $m[0][1]);
    if ($i === false) { return ''; }
    $depth = 0; $n = strlen($code);
    for ($j = $i; $j < $n; $j++) {
        if ($code[$j] === '{') { $depth++; }
        elseif ($code[$j] === '}') { $depth--; if ($depth === 0) { return substr($code, $i, $j - $i + 1); } }
    }
    return '';
}

echo "1 - cleaning a note\n";
chk('line breaks are kept and normalised', setlistLeaderNoteClean("a\r\nb\rc") === "a\nb\nc");
chk('control characters are removed', setlistLeaderNoteClean("a\x01b\x7Fc") === 'abc');
chk('trimmed, and whitespace only means no note', setlistLeaderNoteClean("  \n ") === '' && setlistLeaderNoteClean(' x ') === 'x');
chk('cut at the limit by whole characters', mb_strlen(setlistLeaderNoteClean(str_repeat("\u{1F3B5}", 2500))) === setlistLeaderNoteMax());
chk('HTML is not touched (it is only ever drawn as text)', setlistLeaderNoteClean('<b>x</b>') === '<b>x</b>');

echo "\n2 - the sanitiser keeps a note only when it was sent as text\n";
$in = [
    ['id' => 'A-1', 'title' => 'One', 'songbook' => 'A', 'number' => 1, 'notes' => " Key of G \r\n"],
    ['id' => 'B-2', 'title' => 'Two', 'songbook' => 'B', 'number' => 2],
    ['id' => 'C-3', 'title' => 'Three', 'songbook' => 'C', 'number' => 3, 'notes' => ''],
    ['id' => 'D-4', 'title' => 'Four', 'songbook' => 'D', 'number' => 4, 'notes' => ['x']],
];
$clean = setlistCollabSanitiseSongs($in);
chk('a sent note is cleaned and kept', $clean[0]['notes'] === 'Key of G');
chk('a missing key stays missing', !array_key_exists('notes', $clean[1]));
chk('an empty note is kept as the clear marker', array_key_exists('notes', $clean[2]) && $clean[2]['notes'] === '');
chk('a non-text note is ignored', !array_key_exists('notes', $clean[3]));

echo "\n3 - settling notes against the stored copy, by song id\n";
$stored = json_encode([
    ['id' => 'A-1', 'title' => 'One', 'songbook' => 'A', 'number' => 1, 'notes' => 'old A'],
    ['id' => 'B-2', 'title' => 'Two', 'songbook' => 'B', 'number' => 2, 'notes' => 'old B'],
    ['id' => 'C-3', 'title' => 'Three', 'songbook' => 'C', 'number' => 3, 'notes' => 'old C'],
    ['id' => 'E-5', 'title' => 'Five', 'songbook' => 'E', 'number' => 5, 'notes' => 'old E'],
]);
$fin = setlistCollabFinaliseNotes([
    ['id' => 'C-3', 'title' => 'Three', 'songbook' => 'C', 'number' => 3, 'notes' => ''],
    ['id' => 'A-1', 'title' => 'One', 'songbook' => 'A', 'number' => 1, 'notes' => 'new A'],
    ['id' => 'B-2', 'title' => 'Two', 'songbook' => 'B', 'number' => 2],
    ['id' => 'Z-9', 'title' => 'Nine', 'songbook' => 'Z', 'number' => 9],
], $stored);
chk('reordered: the note follows the song, not the place', $fin[1]['id'] === 'A-1' && $fin[1]['notes'] === 'new A');
chk('a missing key keeps the stored note (an older app cannot wipe it)', $fin[2]['id'] === 'B-2' && $fin[2]['notes'] === 'old B');
chk('an empty note clears and leaves no key', $fin[0]['id'] === 'C-3' && !array_key_exists('notes', $fin[0]));
chk('a song new to the list gets no note', !array_key_exists('notes', $fin[3]));
chk('a removed song takes its note with it (E-5 is gone)', strpos(json_encode($fin), 'old E') === false);
$dupNew = setlistCollabFinaliseNotes([
    ['id' => 'A-1', 'title' => 'One', 'songbook' => 'A', 'number' => 1],
    ['id' => 'A-1', 'title' => 'One', 'songbook' => 'A', 'number' => 1],
], $stored);
chk('a song twice in the new list gets no carried note (no guessing)', !array_key_exists('notes', $dupNew[0]) && !array_key_exists('notes', $dupNew[1]));
$dupStored = json_encode([
    ['id' => 'A-1', 'notes' => 'first'], ['id' => 'A-1', 'notes' => 'second'],
]);
$dupOld = setlistCollabFinaliseNotes([['id' => 'A-1', 'title' => 'One', 'songbook' => 'A', 'number' => 1]], $dupStored);
chk('a song twice in the stored list gets no carried note (no guessing)', !array_key_exists('notes', $dupOld[0]));
chk('no stored copy, bad JSON, empty: no note, no error',
    !array_key_exists('notes', setlistCollabFinaliseNotes([['id' => 'A-1']], null)[0])
    && !array_key_exists('notes', setlistCollabFinaliseNotes([['id' => 'A-1']], '{bad')[0])
    && !array_key_exists('notes', setlistCollabFinaliseNotes([['id' => 'A-1']], '')[0]));

echo "\n4 - other people never get notes\n";
$stripped = setlistCollabStripNotes(json_decode($stored, true));
chk('strip removes every note and keeps the rest', count($stripped) === 4 && strpos(json_encode($stripped), 'notes') === false && $stripped[0]['id'] === 'A-1');

$collabSrc = stripComments((string)file_get_contents($web . '/includes/setlist_collab.php'));
$apiSrc    = stripComments((string)file_get_contents($web . '/api.php'));

/** Judge: the collaborative write core strips incoming notes and carries stored ones. */
function judgeCollabWrite(string $collab): array
{
    $b = fnBody($collab, 'setlistCollabPerformUpdate');
    $p = [];
    if ($b === '') { return ['setlistCollabPerformUpdate not found']; }
    if (strpos($b, 'setlistCollabStripNotes(') === false) { $p[] = 'incoming notes are not stripped'; }
    if (strpos($b, 'setlistCollabFinaliseNotes(') === false) { $p[] = 'stored notes are not carried'; }
    if (!preg_match('/SELECT\s+SongsJson\s+FROM\s+tblUserSetlists/i', $b)) { $p[] = 'the stored copy is not read'; }
    if (!preg_match('/return\s*\[[^\]]*\'songs\'\s*=>\s*\$cleanSongs/', $b)) { $p[] = 'the returned songs are not the stripped ones'; }
    return $p;
}
/** Judge: the owner sync settles notes, and the collaborator list strips them. */
function judgeApi(string $api): array
{
    $p = [];
    if (!preg_match('/\$cleanSongs\s*=\s*setlistCollabSanitiseSongs\(\$songsIn\);\s*\$cleanSongs\s*=\s*setlistCollabFinaliseNotes\(/s', $api)) { $p[] = 'user_setlists_sync does not settle notes after sanitising'; }
    if (!preg_match("/'songs'\s*=>\s*setlistCollabStripNotes\(json_decode\(\(string\)\(\\\$r\['songsJson'\]/", $api)) { $p[] = 'the shared-with-me list does not strip notes'; }
    return $p;
}
chk('the collaborative write strips incoming notes, carries stored notes, returns the stripped songs', judgeCollabWrite($collabSrc) === []);
chk('the owner sync settles notes; the shared-with-me list strips them', judgeApi($apiSrc) === []);

echo "\n5 - where notes must never appear (files found from the tree)\n";
$neverFiles = [];
foreach (glob($web . '/includes/*.php') as $f) {
    $base = basename($f);
    if (in_array($base, ['SharedSetlist.php', 'service_mode.php', 'og_image.php'], true)) { $neverFiles[] = $f; }
}
foreach (glob($web . '/js/modules/{service-broadcast,service-follow,service-follow-run,present-mode}.js', GLOB_BRACE) as $f) { $neverFiles[] = $f; }
chk('the never-notes list found real files', count($neverFiles) >= 5);
$leaks = [];
foreach ($neverFiles as $f) {
    $code = stripComments((string)file_get_contents($f));
    if (preg_match('/[\'"\.]notes[\'"]|->notes\b|\.notes\b|entryNote/', $code) === 1) { $leaks[] = basename($f); }
}
chk('share, follower and projector code never read a note (' . implode(',', $leaks) . ')', $leaks === []);

echo "\n6 - the account export carries notes (they are inside the set list)\n";
chk('SongsJson is not withheld from the export', accountExportColumnAllowed('SongsJson'));
chk('the set list table is not on the excluded list', !array_key_exists('tblusersetlists', accountExportExcludedTables()));
chk('the excluded list is real (it names other tables)', array_key_exists('tblsongs', accountExportExcludedTables()));

echo "\n7 - mutation proofs (break, see red)\n";
function mustFail(string $label, array $problems): void
{
    chk('mutation caught: ' . $label, $problems !== []);
}
mustFail('strip removed from the write core', judgeCollabWrite(str_replace('setlistCollabStripNotes(', 'noop(', $collabSrc)));
mustFail('carry removed from the write core', judgeCollabWrite(str_replace('setlistCollabFinaliseNotes(', 'noop(', $collabSrc)));
mustFail('returned songs not the stripped ones', judgeCollabWrite(preg_replace('/\'songs\'\s*=>\s*\$cleanSongs/', "'songs' => \$writeSongs", $collabSrc)));
mustFail('sync does not settle notes', judgeApi(str_replace('setlistCollabFinaliseNotes(', 'noop(', $apiSrc)));
mustFail('shared-with-me list not stripped', judgeApi(str_replace('setlistCollabStripNotes(json_decode', '(json_decode', $apiSrc)));
$fake = stripComments("<?php \$x = ['notes' => \$s['notes']];");
chk('mutation caught: a leak pattern in a share file', preg_match('/[\'"\.]notes[\'"]|->notes\b|\.notes\b|entryNote/', $fake) === 1);

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
