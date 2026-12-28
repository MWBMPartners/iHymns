<?php

declare(strict_types=1);

/**
 * iHymns — offline manifest and batch rules (#2416 step S2)
 *
 * Proves the pure rules (id list, manifest fingerprint, per-song "not in your
 * list" results) and that api.php's two new actions and the song_detail action
 * all go through the shared pieces instead of copying them.
 *
 *   php tests/php/test-offline-batch-core.php
 */

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $root . '/includes/offline_download.php';

$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

echo "1. the id list\n";
t('plain list kept in order, upper-cased, de-duplicated', offlineParseSongIds('mp-1, MP-2,mp-1') === ['MP-1', 'MP-2']);
t('empty is refused', offlineParseSongIds('') === null && offlineParseSongIds('  ') === null);
t('an empty entry is refused', offlineParseSongIds('MP-1,,MP-2') === null);
t('odd characters are refused', offlineParseSongIds('MP-1,a b') === null && offlineParseSongIds("MP-1;DROP") === null && offlineParseSongIds('../x') === null);
$fifty = implode(',', array_map(fn($n) => 'MP-' . $n, range(1, 50)));
$fiftyOne = $fifty . ',MP-51';
t('exactly 50 is allowed', count(offlineParseSongIds($fifty) ?? []) === 50);
t('51 is refused', offlineParseSongIds($fiftyOne) === null);
t('51 asks that repeat one id still count unique ids', count(offlineParseSongIds($fifty . ',MP-1') ?? []) === 50);

echo "2. the manifest\n";
$rows = [['id' => 'MP-1', 'version' => 100], ['id' => 'MP-2', 'version' => 200]];
$a = offlineManifestBuild('MP', $rows, 'public-domain');
t('count and shape', $a['body']['count'] === 2 && $a['body']['songs'][1] === ['id' => 'MP-2', 'version' => 200] && $a['body']['songbook'] === 'MP');
t('same list and scope => same ETag', $a['etag'] === offlineManifestBuild('MP', $rows, 'public-domain')['etag']);
t('a song swapped for another (same count) => different ETag', $a['etag'] !== offlineManifestBuild('MP', [['id' => 'MP-1', 'version' => 100], ['id' => 'MP-3', 'version' => 200]], 'public-domain')['etag']);
t('an edited song (new version) => different ETag', $a['etag'] !== offlineManifestBuild('MP', [['id' => 'MP-1', 'version' => 101], ['id' => 'MP-2', 'version' => 200]], 'public-domain')['etag']);
t('a different reading scope => different ETag', $a['etag'] !== offlineManifestBuild('MP', $rows, 'everything')['etag']);
t('a different order => different ETag', $a['etag'] !== offlineManifestBuild('MP', array_reverse($rows), 'public-domain')['etag']);

echo "3. a requested song that is not in the reader's list\n";
$none = ['redirected' => false, 'target' => null];
t('other songbook (by id prefix) => whole request refused', offlineMissingResult('CP-1', 'MP', $none, false) === false);
t('never existed or hidden from this reader => unavailable (cannot tell which)', offlineMissingResult('MP-9', 'MP', $none, false) === ['id' => 'MP-9', 'status' => 'unavailable']);
t('soft-deleted => gone', offlineMissingResult('MP-9', 'mp', $none, true) === ['id' => 'MP-9', 'status' => 'gone']);
t('redirect to a live song => moved', offlineMissingResult('MP-9', 'MP', ['redirected' => true, 'target' => 'MP-10'], false) === ['id' => 'MP-9', 'status' => 'moved', 'to' => 'MP-10']);
t('a song moved in from another book still resolves by its redirect', offlineMissingResult('CP-1', 'MP', ['redirected' => true, 'target' => 'MP-2'], false) === ['id' => 'CP-1', 'status' => 'moved', 'to' => 'MP-2']);
t('tombstone => gone', offlineMissingResult('MP-9', 'MP', ['redirected' => true, 'target' => null], false) === ['id' => 'MP-9', 'status' => 'gone']);

echo "4. wiring\n";
$api = (string)file_get_contents($root . '/api.php');
$block = function (string $from, string $to) use ($api): string {
    $s = strpos($api, $from); $e = strpos($api, $to, $s === false ? 0 : $s + 10);
    return ($s !== false && $e !== false) ? substr($api, $s, $e - $s) : '';
};
$man  = $block("case 'offline_manifest':", "case 'offline_songs':");
$songs = $block("case 'offline_songs':", "case 'bulk_audio':");
t('manifest case found', $man !== '' && $songs !== '');
t('manifest reads the list through SongData (rule #57, one rule)', str_contains($man, 'getSongbookOfflineList('));
t('manifest builds through offlineManifestBuild()', str_contains($man, 'offlineManifestBuild('));
t('manifest is private, never shared', str_contains($man, "'private, no-cache'") && !str_contains($man, "'public"));
t('manifest answers 304 on a matching ETag', str_contains($man, 'HTTP_IF_NONE_MATCH') && str_contains($man, '304'));
t('both actions have their own allowance', str_contains($man, "enforceReadRateLimitKeyed('offline', 240)") && str_contains($songs, "enforceReadRateLimitKeyed('offline', 240)"));
t('batch is private, no-store', str_contains($songs, "'private, no-store'") && !str_contains($songs, "'public"));
t('batch limits ids through offlineParseSongIds()', str_contains($songs, 'offlineParseSongIds('));
t('batch uses the same builder as song_detail', str_contains($songs, 'songDetailBuildForReader('));
t('batch decides missing songs through offlineMissingResult()', str_contains($songs, 'offlineMissingResult('));
t('batch never looks a song up outside the reader\'s list', !str_contains($songs, 'FROM `tblSongs`'));
t('batch never loads a whole book (no getSongs()/songs_index)', !str_contains($songs, '->getSongs(') && !str_contains($songs, 'getSongsSlimIndex('));
$sd = $block("case 'song_detail':", "case 'print_templates':");
t('song_detail uses the shared builder, not its own gating call', str_contains($sd, 'songDetailBuildForReader(') && !str_contains($sd, 'contentGatingApply('));

echo $fail === 0 ? "\nAll offline batch assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
