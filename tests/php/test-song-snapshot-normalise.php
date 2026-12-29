<?php

declare(strict_types=1);

/**
 * iHymns — the song snapshot normaliser (#1601, D-144, plan section A)
 *
 * ELI5: three kinds of saved copy exist. This checks that each one is turned into the one shape
 * the restore understands, that a key a copy never mentioned stays "not mentioned" (never becomes
 * "empty"), and that the list of editable fields is read from the editor's own list
 * (ED2_META_FIELDS), not typed again here (rule #34).
 *
 *   php tests/php/test-song-snapshot-normalise.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
$pass = 0; $fail = 0;
function ok(string $label, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}\n"; }
}

require_once $web . '/includes/song_snapshot.php';

/* The field list comes from the editor's own constant, cut out of api2.php. */
/* #2441: the single writers moved to includes/song_editor_core.php, so read both as one source. */
$api2 = (string)file_get_contents($web . '/manage/editor/api2.php')
    . preg_replace('/^<\?php/', '', (string)file_get_contents($web . '/includes/song_editor_core.php'));
$p = strpos($api2, 'const ED2_META_FIELDS = [');
eval(substr($api2, $p, strpos($api2, "\n];", $p) - $p + 3));
ok('the editable field list was read from api2.php (' . count(ED2_META_FIELDS) . ' fields)', count(ED2_META_FIELDS) > 15);

echo "1. shapes\n";
$v2 = songSnapshotNormalise(['song' => ['Title' => 'A'], 'components' => [], 'credits' => ['writers' => []], 'tags' => [], 'links' => []], ED2_META_FIELDS);
ok('a whole-song copy is recognised and passed through', $v2['shape'] === 'v2' && $v2['snapshot']['song']['Title'] === 'A' && array_key_exists('tags', $v2['snapshot']));
$row = songSnapshotNormalise(['SongId' => 'X-1', 'Title' => 'B', 'ArrangementJson' => '[0]'], ED2_META_FIELDS);
ok('a bare database row is wrapped as the song part', $row['shape'] === 'row' && $row['snapshot']['song']['ArrangementJson'] === '[0]' && !isset($row['snapshot']['credits']));
$pl = songSnapshotNormalise(['id' => 'X-1', 'title' => 'C'], ED2_META_FIELDS);
ok('the old editor\'s form is recognised', $pl['shape'] === 'payload' && $pl['snapshot']['song']['Title'] === 'C');
foreach ([[], ['foo' => 1], ['song' => 'x'], ['songbook' => 'MP']] as $bad) {
    ok('an unreadable copy is refused: ' . json_encode($bad), songSnapshotNormalise($bad, ED2_META_FIELDS)['shape'] === 'unknown');
}

echo "\n2. every editable field maps to its column, and absence stays absence\n";
$all = ['title' => 'T'];
foreach (ED2_META_FIELDS as $field => [$col, $type]) { $all[$field] = ($field === 'language') ? 'en' : ($type === 'i' ? 1 : 'v'); }
$res = songSnapshotNormalise($all, ED2_META_FIELDS)['snapshot']['song'];
$missing = [];
foreach (ED2_META_FIELDS as $field => [$col, $type]) { if (!array_key_exists($col, $res)) { $missing[] = $field; } }
ok('every field in ED2_META_FIELDS reaches its column (missing: ' . implode(',', $missing) . ')', $missing === []);
$few = songSnapshotNormalise(['title' => 'T'], ED2_META_FIELDS)['snapshot']['song'];
ok('a field the copy never mentioned is not in the result (not "emptied")', array_keys($few) === ['Title']);
ok('an explicit empty string IS kept (it was said)', array_key_exists('Copyright', songSnapshotNormalise(['title' => 'T', 'copyright' => ''], ED2_META_FIELDS)['snapshot']['song']));

echo "\n3. the running order\n";
$none = songSnapshotNormalise(['title' => 'T'], ED2_META_FIELDS)['snapshot']['song'];
ok('no arrangement key -> no ArrangementJson key', !array_key_exists('ArrangementJson', $none));
$nul = songSnapshotNormalise(['title' => 'T', 'arrangement' => null], ED2_META_FIELDS)['snapshot']['song'];
ok('arrangement null -> ArrangementJson key present and null ("no running order")', array_key_exists('ArrangementJson', $nul) && $nul['ArrangementJson'] === null);
ok('an empty list also means no running order', songSnapshotNormalise(['title' => 'T', 'arrangement' => []], ED2_META_FIELDS)['snapshot']['song']['ArrangementJson'] === null);
ok('a list is stored as text', songSnapshotNormalise(['title' => 'T', 'arrangement' => [0, 1, 0]], ED2_META_FIELDS)['snapshot']['song']['ArrangementJson'] === '[0,1,0]');

echo "\n4. credits, links, tags\n";
$c = songSnapshotNormalise(['title' => 'T', 'writers' => ['A', ['name' => 'B'], 5], 'artists' => []], ED2_META_FIELDS)['snapshot'];
ok('only the roles present are returned, strings and name objects kept, junk dropped', array_keys($c['credits']) === ['writers', 'artists'] && $c['credits']['writers'] === ['A', ['name' => 'B']] && $c['credits']['artists'] === []);
ok('no credit keys -> no credits part at all', !isset(songSnapshotNormalise(['title' => 'T'], ED2_META_FIELDS)['snapshot']['credits']));
$l = songSnapshotNormalise(['title' => 'T', 'externalLinks' => [['typeId' => 1, 'url' => 'u']], 'links' => [['typeId' => 2]]], ED2_META_FIELDS)['snapshot'];
ok('externalLinks wins over a raw links key', count($l['links']) === 1 && $l['links'][0]['typeId'] === 1);
ok('a raw links key is used only when externalLinks is absent', songSnapshotNormalise(['title' => 'T', 'links' => [['typeId' => 2]]], ED2_META_FIELDS)['snapshot']['links'][0]['typeId'] === 2);
$t = songSnapshotNormalise(['title' => 'T', 'tags' => [3, 'Grace', ['id' => 4, 'slug' => 'x']]], ED2_META_FIELDS)['snapshot']['tags'];
ok('tags may be ids, names or {id,name,slug}', $t[0] === ['id' => 3] && $t[1]['slug'] === 'Grace' && $t[2]['id'] === 4);
ok('no tags key -> no tags part', !isset(songSnapshotNormalise(['title' => 'T'], ED2_META_FIELDS)['snapshot']['tags']));
$tr = songSnapshotNormalise(['title' => 'T', 'translations' => [['songId' => 'X']]], ED2_META_FIELDS);
ok('translation links are reported as not part of a restore', count($tr['notRestorable']) === 1 && str_contains($tr['notRestorable'][0]['field'], 'translation'));

echo "\n5. sections\n";
$sec = songSnapshotNormalise(['title' => 'T', 'components' => [
    ['type' => 'verse', 'number' => 1, 'lines' => ['a', 'b'], 'language' => 'en-gb', 'lineLanguages' => ['en-GB', 'fr']],
    ['type' => 'chorus', 'number' => 0, 'lines' => ['c'], 'notes' => ['n'], 'languages' => [null], 'label' => 'Kyrie'],
]], ED2_META_FIELDS)['snapshot']['components'];
ok('order and sort order kept', $sec[0]['sortOrder'] === 0 && $sec[1]['sortOrder'] === 1);
ok('section language is tidied', $sec[0]['language'] === 'en-GB');
ok('line languages become overrides: null where equal to the section, tag where different', $sec[0]['languages'] === [null, 'fr']);
ok('languages given as such are kept as they are', $sec[1]['languages'] === [null]);
ok('notes and label are carried only when present', $sec[1]['notes'] === ['n'] && $sec[1]['label'] === 'Kyrie' && !array_key_exists('notes', $sec[0]) && !array_key_exists('label', $sec[0]) && !array_key_exists('chords', $sec[0]));
$bad = songSnapshotNormalise(['title' => 'T', 'language' => 'not a language!!', 'components' => [['type' => 'verse', 'language' => '###']]], ED2_META_FIELDS);
ok('a language code that cannot be stored is reported, never written', !array_key_exists('Language', $bad['snapshot']['song']) && count($bad['notRestorable']) === 2);
ok('an empty song language in an old copy means "not known", not English', songSnapshotNormalise(['title' => 'T', 'language' => ''], ED2_META_FIELDS)['snapshot']['song']['Language'] === 'und');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
