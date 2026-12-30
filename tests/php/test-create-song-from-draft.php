<?php

declare(strict_types=1);

/**
 * iHymns — api2 `create_song_from_draft`: a new song is made on its first Save (#2287, #2288, plan P9)
 *
 * ELI5
 * ----
 * The editor now keeps a new song as a draft on screen. When the person presses
 * Save for the first time it sends the whole draft to the server in one request.
 * This test checks that request's front door (what it accepts and refuses) and that
 * the server's handler makes the song in ONE all-or-nothing step, in the right order,
 * through the shared code (no second copy of the insert, the copy loop or the alt
 * title rules).
 *
 * WHAT IT ASSERTS (rule #34: parsed from the source, then proven able to fail)
 *  1. PURE: songDraftNormalise() — songbook required and upper-cased, title trimmed/cut/
 *     defaulted, number whole and >= 1 (422 number_invalid), at most 20 alternative titles,
 *     duplicates removed, only the five snapshot parts kept, the browser cannot choose the
 *     id/songbook/deleted flag, at most 200 sections.
 *  2. CONTRACT SCAN of the case body: the edit_songs entitlement comes first; ONE
 *     begin_transaction with a rollback on every refusal and on Throwable; songInsertNewRow ->
 *     ed2_applySongSnapshot -> songAltTitleAdd -> ed2_touchRevision happen in that order,
 *     all before the single commit; no INSERT of its own; the number check is FOR UPDATE and
 *     answers 409 with reason number_taken; the missing-table case answers 409 not_migrated;
 *     the song count is recomputed after the commit; success response carries songId.
 *  3. The action is POST-only (not on the GET-safe list) and the client posts it.
 *  4. REAL DATABASE: NOT RUN here — the repo has no database harness for api2 (the account
 *     export test builds its own schema; api2 needs the whole bootstrap). Printed as SKIP below.
 *
 * Mutation log (made, seen red, restored):
 *   a. move `$db->commit();` above ed2_applySongSnapshot      -> "all writes come before the single commit" red
 *   b. delete `$db->rollback();` from the number-taken branch -> "every refusal rolls back" red
 *   c. drop `FOR UPDATE` from the number check                -> "the number check locks the rows" red
 *   d. remove ed2_requireEntitlement('edit_songs')            -> "the entitlement check is the first statement" red
 *   e. in songDraftNormalise raise the alt-title cap to 99    -> "21 alternative titles refused" red
 *
 *   php tests/php/test-create-song-from-draft.php
 */

$root = dirname(__DIR__, 2);
$pub  = $root . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';

$passed = 0; $failed = 0;
function ok(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  PASS  {$label}\n"; } else { $failed++; echo "  FAIL  {$label}\n"; }
}

/** Remove PHP comments (block, line, hash) so a comment that DESCRIBES a call cannot satisfy or trip a check. */
function stripPhpComments(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= str_repeat("\n", substr_count($t[1], "\n")); continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
}
/** The text of one `case 'name': { … }` block, found by walking braces. */
function caseBlock(string $src, string $name): string
{
    $p = strpos($src, "case '{$name}': {");
    if ($p === false) { return ''; }
    $i = strpos($src, '{', $p);
    $d = 0;
    for ($k = $i, $n = strlen($src); $k < $n; $k++) {
        if ($src[$k] === '{') { $d++; }
        elseif ($src[$k] === '}') { $d--; if ($d === 0) { return substr($src, $i, $k - $i + 1); } }
    }
    return '';
}

require_once $pub . '/includes/song_create.php';

echo "1. songDraftNormalise (pure)\n";
$base = ['songbook' => ' mp ', 'title' => '  Amazing Grace  ', 'number' => 12];
$r = songDraftNormalise($base);
ok('accepts a normal draft', $r['ok'] === true);
ok('songbook upper-cased and trimmed, title trimmed, number kept', $r['songbook'] === 'MP' && $r['title'] === 'Amazing Grace' && $r['number'] === 12);
ok('a blank title becomes New Song', songDraftNormalise(['songbook' => 'MP', 'title' => '   '])['title'] === 'New Song');
ok('a title is cut at 500 characters', mb_strlen(songDraftNormalise(['songbook' => 'MP', 'title' => str_repeat('é', 600)])['title']) === 500);
ok('no songbook -> 400 songbook_required', ($x = songDraftNormalise(['title' => 'x'])) && $x['ok'] === false && $x['status'] === 400 && $x['reason'] === 'songbook_required');
ok('a songbook longer than 10 characters -> 400', songDraftNormalise(['songbook' => 'ABCDEFGHIJK'])['status'] === 400);
ok('no number is fine (null)', songDraftNormalise(['songbook' => 'MP'])['number'] === null && songDraftNormalise(['songbook' => 'MP', 'number' => ''])['number'] === null);
ok('a digit string is a number', songDraftNormalise(['songbook' => 'MP', 'number' => '7'])['number'] === 7);
foreach ([0, -3, 'abc', '1.5', 1.5, 2147483648, true, [1]] as $bad) {
    $rr = songDraftNormalise(['songbook' => 'MP', 'number' => $bad]);
    ok('number ' . json_encode($bad) . ' -> 422 number_invalid', $rr['ok'] === false && $rr['status'] === 422 && $rr['reason'] === 'number_invalid');
}
$alts = songDraftNormalise(['songbook' => 'MP', 'altTitles' => ['A', ' A ', '', 'B']]);
ok('alternative titles are trimmed, de-duplicated and blanks dropped', $alts['altTitles'] === ['A', 'B']);
ok('21 alternative titles refused', songDraftNormalise(['songbook' => 'MP', 'altTitles' => array_fill(0, 21, 'x')])['reason'] === 'alt_titles_invalid');
foreach (['language' => 'not a language!', 'languages' => ['en', 'not a language!']] as $key => $bad) {
    ok("a section {$key} that cannot be read is refused", (songDraftNormalise(['songbook' => 'MP',
        'snapshot' => ['components' => [['type' => 'verse', 'lines' => ['a'], $key => $bad]]]])['reason'] ?? '') === 'language_invalid');
}
ok('a readable or blank section language is accepted', songDraftNormalise(['songbook' => 'MP',
    'snapshot' => ['components' => [['type' => 'verse', 'lines' => ['a'], 'language' => '', 'languages' => [null, 'cy']]]]])['ok'] === true);
ok('a non-text alternative title refused', songDraftNormalise(['songbook' => 'MP', 'altTitles' => [['x']]])['reason'] === 'alt_titles_invalid');
$snap = songDraftNormalise([
    'songbook' => 'MP', 'title' => 'T', 'number' => 3,
    'snapshot' => ['song' => ['SongId' => 'ZZ-1', 'SongbookAbbr' => 'ZZ', 'IsDeleted' => 1, 'PublicId' => 'x', 'Ccli' => '123', 'Title' => 'EVIL', 'Number' => 99],
                   'components' => [['type' => 'verse', 'lines' => ['a']]], 'junk' => ['x'], 'SongId' => 'ZZ-2'],
])['snapshot'];
ok('the browser cannot choose the id, songbook, deleted flag or permalink', !isset($snap['song']['SongId']) && !isset($snap['song']['SongbookAbbr']) && !isset($snap['song']['IsDeleted']) && !isset($snap['song']['PublicId']));
ok('title and number come from the request, not from the snapshot copy', $snap['song']['Title'] === 'T' && $snap['song']['Number'] === 3);
ok('other allowed scalars pass through to the shared apply engine', ($snap['song']['Ccli'] ?? '') === '123');
ok('unknown snapshot parts are dropped', !isset($snap['junk']) && !isset($snap['SongId']) && isset($snap['components']));
ok('201 sections refused', songDraftNormalise(['songbook' => 'MP', 'snapshot' => ['components' => array_fill(0, 201, ['type' => 'verse'])]])['reason'] === 'snapshot_invalid');
ok('a snapshot that is not an object refused', songDraftNormalise(['songbook' => 'MP', 'snapshot' => 'x'])['reason'] === 'snapshot_invalid');

echo "\n2. the api2 case (contract scan)\n";
$api2raw = (string)file_get_contents($pub . '/manage/editor/api2.php');
$api2    = stripPhpComments($api2raw);
$case    = caseBlock($api2, 'create_song_from_draft');
ok('the case exists and was isolated', strlen($case) > 500);
$pos = static fn(string $needle): int => ($p = strpos($case, $needle)) === false ? -1 : $p;
/* #1766 step 3e — the save itself moved to songCreateFromDraft(), shared with book import, so the
   write-order and number checks read that function. Its behaviour is run for real in
   test-song-create-from-draft-db.php. */
$coreRaw = (string)file_get_contents($pub . '/includes/song_create.php');
$core    = stripPhpComments($coreRaw);
$core    = substr($core, (int)strpos($core, 'function songCreateFromDraft('));
$inCore  = static fn(string $needle): int => ($p = strpos($core, $needle)) === false ? -1 : $p;
ok('the shared function was isolated', strlen($core) > 500);
ok("the entitlement check is the first statement", preg_match("/^\{\s*ed2_requireEntitlement\('edit_songs'\);/", $case) === 1);
ok('the draft is checked by songDraftNormalise before anything touches the database', $pos('songDraftNormalise($body)') > 0 && $pos('songDraftNormalise($body)') < $pos('begin_transaction'));
ok('exactly one transaction is opened and one commit made', substr_count($case, 'begin_transaction()') === 1 && substr_count($case, '$db->commit()') === 1);
ok('the shared function never opens or ends a transaction of its own', !preg_match('/begin_transaction|->commit\(|->rollback\(/', $core));
$order = ['songInsertNewRow(', 'ed2_applySongSnapshot(', 'songAltTitleAdd(', "ed2_touchRevision(\$db, \$songId, \$userId, 'create'"];
$ps = array_map($inCore, $order);
ok('insert -> apply the draft -> alternative titles -> first revision, in that order', !in_array(-1, $ps, true) && $ps === array_values(array_unique($ps)) && $ps === (function ($a) { sort($a); return $a; })($ps));
ok('all writes come before the single commit', $pos('songCreateFromDraft($db, $draft, $ed2UserId)') > $pos('begin_transaction') && $pos('songCreateFromDraft($db, $draft, $ed2UserId)') < $pos('$db->commit()'));
ok('the bare row is made by the shared songInsertNewRow(), with no INSERT INTO tblSongs of its own', !preg_match('/INSERT\s+INTO\s+tblSongs\b/i', $case . $core) && substr_count($core, 'songInsertNewRow(') === 1);
ok('the draft is applied through the ONE shared engine (no second copy loop)', substr_count($core, 'ed2_applySongSnapshot(') === 1 && !preg_match('/ed2_persistComponents\(|INSERT\s+INTO\s+tblSong(Components|Writers|Tags)/i', $case . $core));
ok('the id is allocated by the server', $inCore('ed2_allocateSongId($db, $abbr)') > 0);
ok('the number check locks the rows (FOR UPDATE) and counts hidden songs as holding their number', (bool)preg_match('/SongbookAbbr = \? AND Number = \? LIMIT 1 FOR UPDATE/', $core) && str_contains($coreRaw, '@deleted-visible: slot occupancy'));
ok("a taken number answers 409 with reason number_taken and names the song", (bool)preg_match("/'status' => 409, 'reason' => 'number_taken', 'existingSongId'/", $core));
ok('a missing table answers 409 not_migrated', (bool)preg_match("/'reason' => 'not_migrated'\], 409\)/", $case));
ok('a real database error (mysqli_sql_exception) is rolled back and rethrown, never reported as not_migrated', (bool)preg_match('/catch \\(\\\\mysqli_sql_exception \$e\) \{\s*\$db->rollback\(\);\s*throw \$e;\s*\} catch \\(\\\\RuntimeException/', $case) && $pos('catch (\\mysqli_sql_exception') < $pos("'reason' => 'not_migrated'"));
ok('only the missing-table RuntimeException gives 409; any other RuntimeException is rethrown (500)', (bool)preg_match('/catch \(\\\\RuntimeException \$e\) \{\s*\$db->rollback\(\);\s*if \(!str_contains\(\$e->getMessage\(\), \'does not exist on this install\'\)\) \{ throw \$e; \}/', $case));
ok('a bad alternative title answers 422', (bool)preg_match("/'reason' => 'alt_titles_invalid'\], 422\)/", $case));
ok('an unknown songbook answers 400 songbook_not_found', (bool)preg_match("/'status' => 400, 'reason' => 'songbook_not_found'/", $core));
ok('a refusal from the shared function rolls back, then answers with its status and reason', (bool)preg_match("/if \(!\\\$made\['ok'\]\) \{\s*\\\$db->rollback\(\);\s*ed2_respond\(\['ok' => false, 'error' => \\\$made\['error'\], 'reason' => \\\$made\['reason'\]\]/", $case) && str_contains($case, "(int)\$made['status']"));
ok('any other failure rolls back and rethrows', (bool)preg_match('/catch \(\\\\Throwable \$e\) \{\s*\$db->rollback\(\);\s*throw \$e;/', $case));
ok('the year hint is worked out after the commit', $pos('songCreateAfterCommit($db, $songId)') > $pos('$db->commit()'));
ok('the song count is recomputed after the commit, best-effort', $pos('songbookRecomputeSongCount($db, $abbr)') > $pos('$db->commit()'));
ok('success answers songId, title, songbook and number', (bool)preg_match("/'ok' => true, 'songId' => \\\$songId, 'title' => \\\$title, 'songbook' => \\\$abbr, 'number' => \\\$number/", $case));
ok('the activity log records it as a song.create from a draft', str_contains($case, "logActivity('song.create', 'song', \$songId,") && str_contains($case, "'fromDraft' => true"));

echo "\n3. method and client\n";
preg_match('/const ED2_GET_SAFE_ACTIONS = \[(.*?)\];/s', $api2, $gm);
ok('the GET-safe list was parsed', isset($gm[1]) && str_contains($gm[1], 'load_song'));
ok('the action is NOT GET-safe, so it needs a POST (and the same-origin header)', isset($gm[1]) && !str_contains($gm[1], 'create_song_from_draft'));
$client = stripPhpComments("<?php\n") . (string)file_get_contents($pub . '/manage/editor/v2/api-client.js');
ok('the client posts create_song_from_draft', str_contains($client, "postJson('create_song_from_draft'"));
ok('the old create-at-once action is no longer called by any client file', (function () use ($pub) {
    foreach (glob($pub . '/manage/editor/v2/*.js') as $f) { if (preg_match("/postJson\('create_song'/", (string)file_get_contents($f))) { return false; } }
    return true;
})());

/* A refused language code is a 422 too, and both descriptions of this action must name it. */
$yaml = (string)file_get_contents($pub . '/api-docs.yaml');
$from = (int)strpos($yaml, 'operationId: editorCreateSongFromDraft');
$block = substr($yaml, $from, (int)strpos($yaml, 'action=duplicate_song', $from) - $from);
ok('api-docs names language_invalid in the summary and the 422 answer', $from > 0 && substr_count($block, 'language_invalid') === 2);
ok('the api2 comment names it', str_contains((string)file_get_contents($pub . '/manage/editor/api2.php'), 'snapshot_invalid / language_invalid'));

echo "\n4. real database\n";
echo "  SKIP  NOT RUN here — the api2 case itself is read, not run; the shared save it calls runs for real in test-song-create-from-draft-db.php.\n";

echo "\n{$passed} passed, {$failed} failed.\n";
exit($failed > 0 ? 1 : 0);
