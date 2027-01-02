<?php

declare(strict_types=1);

/**
 * test-pd-scope-core.php — the public-domain scope core (#2280, D-017..D-020)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: proves who counts as "restricted", that BOTH settings of the free tier's
 * "copyrighted songs" ability give the right answer (it is a database setting, D-020),
 * that any error means restricted, that a words-only song loses its music, and that
 * the wiring points exist in the tree.
 *
 * NOT RUN here: anything needing a real database (IHYMNS_TEST_DSN) — this machine has none.
 *
 * MUTATIONS RUN (each fails this test, then restored):
 *   M1 pdScopeDecide: drop the tierAllows branch            -> section 1 "tier ON => licensed" fails
 *   M2 pdScopeDecide: return 'licensed' by default          -> "nothing known => restricted" fails
 *   M3 pdScopeShapeSong: keep 'media' for words-only        -> section 3 fails
 *   M4 songAudienceSql: return '1=1' when columns missing   -> section 4 fails (fail-closed)
 *   M5 remove songAudienceSql( from SongData::_visible      -> section 5 fails
 *   M6 remove pdScopeMediaAllowed( from song-media.php      -> section 5 fails
 *   M7 pdScopeHeaderRequested: accept any non-empty value   -> section 2 fails
 */

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = __FILE__;
require_once $root . '/includes/pd_scope.php';

$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }

echo "1. who is restricted (pure decision)\n";
$base = ['ruleOn' => true, 'bypass' => false, 'tierAllows' => false, 'licenceCovers' => false, 'presenceLicensed' => false];
t('rule off => off (nothing changes)',                         pdScopeDecide(['ruleOn' => false] + $base) === 'off');
t('nothing known => restricted',                               pdScopeDecide($base) === 'restricted');
t('free tier copyrighted ability OFF => restricted',           pdScopeDecide($base) === 'restricted');
t('tier copyrighted ability ON => licensed',                   pdScopeDecide(['tierAllows' => true] + $base) === 'licensed');
t('licence covering lyrics => licensed',                       pdScopeDecide(['licenceCovers' => true] + $base) === 'licensed');
t('licensed church presence (O3) => licensed',                 pdScopeDecide(['presenceLicensed' => true] + $base) === 'licensed');
t('vetted content:gated key => licensed',                      pdScopeDecide(['bypass' => true] + $base) === 'licensed');
t('empty facts => restricted, never licensed',                 pdScopeDecide(['ruleOn' => true]) === 'restricted');

echo "2. the two inputs that switch the rule on\n";
pdScopeReset();
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = 'public-domain';
t('exact header value counts',                                 pdScopeHeaderRequested() === true);
$_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE'] = 'everything';
t('any other value adds nothing',                              pdScopeHeaderRequested() === false);
unset($_SERVER['HTTP_X_IHYMNS_CONTENT_SCOPE']);
t('no header adds nothing',                                    pdScopeHeaderRequested() === false);
t('channel ticked => on',                                      pdScopeChannelListed('beta,production', 'production') === true);
t('channel not ticked => off',                                 pdScopeChannelListed('beta', 'production') === false);
t("'none' => off everywhere",                                  pdScopeChannelListed('none', 'production') === false && pdScopeChannelListed('none', 'alpha') === false);
t('tier ability unreadable (no database) => not allowed',      pdScopeTierAllowsCopyrighted('free') === false);
t('empty tier name => not allowed',                            pdScopeTierAllowsCopyrighted('') === false);

echo "2b. the room pass is ignored where the answer is about the person (#2613)\n";
pdScopeReset();
$_COOKIE['ihymns_sf_presence_token'] = str_repeat('a', 43);
t('flag off => the pass is read',                              pdScopeRequestPresenceToken() === str_repeat('a', 43));
pdScopeState('roomBlind', true);
t('flag on => the pass reads as none',                         pdScopeRequestPresenceToken() === null);
unset($_COOKIE['ihymns_sf_presence_token']);
pdScopeReset();

echo "3. a words-only song loses its music\n";
$song = ['id' => 'MP-1', 'title' => 'T', 'tune' => ['n' => 1], 'tuneName' => 'HYFRYDOL', 'tuneId' => 5, 'media' => [['kind' => 'audio']],
         'arrangements' => [['x']], 'hasAudio' => true, 'hasSheetMusic' => true, 'translations' => ['fr'], 'annotations' => ['a'],
         'components' => [['type' => 'verse', 'lines' => ['a'], 'chords' => [['G']]]]];
$words = pdScopeShapeSong($song, true, false);
t('words kept',                                                $words !== null && $words['components'][0]['lines'] === ['a'] && $words['title'] === 'T');
t('chords removed',                                            $words['components'][0]['chords'] === null);
t('tune, media, arrangements removed',                         $words['tune'] === null && $words['tuneName'] === '' && $words['tuneId'] === null && $words['media'] === [] && $words['arrangements'] === []);
t('audio and sheet-music flags false',                         $words['hasAudio'] === false && $words['hasSheetMusic'] === false);
t('translations and annotations dropped',                      !array_key_exists('translations', $words) && !array_key_exists('annotations', $words));
$both = pdScopeShapeSong($song, true, true);
t('words AND music confirmed => music kept',                   $both['media'] === [['kind' => 'audio']] && $both['components'][0]['chords'] === [['G']]);
t('lyrics not confirmed => the song does not exist (null)',    pdScopeShapeSong($song, false, true) === null && pdScopeShapeSong($song, false, false) === null);

echo "4. fails closed\n";
final class PdBrokenDb extends \mysqli { public function __construct() {} #[\ReturnTypeWillChange] public function query(string $q, int $m = MYSQLI_STORE_RESULT): mixed { throw new \mysqli_sql_exception('boom'); } #[\ReturnTypeWillChange] public function prepare(string $q): mixed { throw new \mysqli_sql_exception('boom'); } }
$broken = new PdBrokenDb();
t('columns unreadable => list is empty (0=1)',                 songAudienceSql($broken, 's', true) === '0=1');
t('music predicate also fails closed',                         songMusicAudienceSql($broken, 's', true) === '0=1');
t('facts unreadable => nothing confirmed',                     pdScopeSongFacts($broken, 'MP-1') === ['lyrics' => false, 'music' => false]);
t('not restricted => 1=1 (no-op)',                             songAudienceSql($broken, 's', false) === '1=1');

echo "5. the wiring exists in the tree\n";
$src = static fn(string $p): string => (string)file_get_contents($root . '/' . $p);
t('SongData::_visible adds the audience predicate',             str_contains($src('includes/SongData.php'), 'songAudienceSql($this->db, $alias, true)'));
t('song-media.php checks the song before serving bytes',        preg_match('/^if \(!pdScopeMediaAllowed\(/m', $src('song-media.php')) === 1);
t('audio-media.php checks the song before serving bytes',       preg_match('/\$pdAllowed = pdScopeMediaAllowed\(/', $src('audio-media.php')) === 1);
t('content gating runs the pre-pass',                           str_contains($src('includes/content_gating.php'), 'pdScopeApplyForGating('));
t('bulk_audio filters the manifest',                            str_contains($src('api.php'), 'songMusicAudienceSql('));
t('songs_index ETag carries the viewer type',                   str_contains($src('api.php'), "'|scope:'"));
t('sitemap lists only confirmed songs',                         str_contains($src('sitemap.xml.php'), 'songAudienceSql('));
t('the setting key is typed once',                              substr_count($src('includes/pd_scope.php'), "'pd_scope_channels'") === 1);
t('no migration rewrites the free tier (D-020)',                !preg_match('/UPDATE\s+tblAccessTiers/i', $src('../.sql/migrate-pd-confirmation.php')));
t('nothing in pd_scope names a tier as restricted (D-020)',     !preg_match("/'free'|\"free\"/", preg_replace('~/\*.*?\*/|//[^\n]*~s', '', $src('includes/pd_scope.php'))));

echo $fail === 0 ? "\nAll pd-scope assertions passed.\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
