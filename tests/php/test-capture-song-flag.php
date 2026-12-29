<?php

declare(strict_types=1);

/**
 * iHymns - screenshot protection: every reply that carries song words carries the flag (#2418, plan section 9)
 * ============================================================================
 *
 * ELI5
 * ----
 * The apps decide what to hide from the `captureProtection` flag on a song. If one reply hands over song words with
 * no flag, an app reading it would have nothing to go on. This guard finds, FROM THE CODE, every api.php reply that
 * builds a full song through the one builder, and checks the builder adds the flag, and that the batch asks for the
 * facts of all its songs in one query. It also finds every OTHER reply that reads song bodies, and requires each to
 * be named below with a reason (so a new one cannot slip in unnoticed).
 *
 * Mutation-proven (rule #34), each broken on purpose once and watched going red:
 *   M1 remove the `captureProtection` assignment from songDetailBuildForReader()  -> check 1 fails
 *   M2 remove captureSongFlagsPrime() from the offline_songs case                 -> check 3 fails
 *   M3 add a new `case` that calls getSongById() with no flag and no allow-list   -> check 4 fails
 *   M4 delete the captureProtection property from api-docs.yaml                    -> check 5 fails
 *   M5 remove captureAttachFlags() from random or songbook_export                   -> check 4 / 4b fails
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

$builder = (string)file_get_contents($web . '/includes/song_detail_build.php');
$api     = (string)file_get_contents($web . '/api.php');
$yaml    = (string)file_get_contents($web . '/api-docs.yaml');

echo "1. the one builder adds the flag\n";
chk('songDetailBuildForReader() assigns captureProtection from captureSongFlag()',
    preg_match('/\$built\[\'captureProtection\'\]\s*=\s*captureSongFlag\(/', $builder) === 1);
chk('...and falls back to protected for BOTH on an error', preg_match("/catch \(\\\\Throwable[^}]*'captureProtection'\]\s*=\s*\['words' => true, 'music' => true\]/s", $builder) === 1);

echo "2. the replies that use the builder (found from api.php)\n";
/* Split api.php into its top-level `case` blocks (8-space indent), keeping every label that falls through. */
preg_match_all('/^        case \'([a-z_0-9]+)\':(.*?)(?=^        case \'|\z)/ms', $api, $cm, PREG_SET_ORDER);
$cases = [];
foreach ($cm as $c) { $cases[$c[1]] = ($cases[$c[1]] ?? '') . $c[2]; }
chk('the case splitter found api.php\'s cases (not a stale pattern)', count($cases) > 200, (string)count($cases));
$builderCases = [];
foreach ($cases as $name => $body) {
    if (str_contains($body, 'songDetailBuildForReader(')) { $builderCases[] = $name; }
}
sort($builderCases);
chk('at least the single-song reply and the offline batch use the builder', in_array('song_data', $builderCases, true) && in_array('offline_songs', $builderCases, true), implode(',', $builderCases));

echo "3. the batch asks for every song's facts in one query\n";
chk('offline_songs primes the facts for the whole batch before its per-song loop',
    isset($cases['offline_songs']) && preg_match('/captureSongFlagsPrime\(\$osDb, \$osIds\);.*?foreach \(\$osIds as \$osId\)/s', $cases['offline_songs']) === 1);
$core = (string)file_get_contents($web . '/includes/capture_protection.php');
chk('the song facts come from the ONE public-domain core (no second copy of the rule)',
    str_contains($core, 'pdScopeSongFactsMany(') && !preg_match('/PdConfirmedAt/', $core));

chk('bulk_songs primes the facts of the whole book before the page loop (not one query per song)',
    isset($cases['bulk_songs']) && preg_match('/captureSongFlagsPrime\(getDbMysqli\(\), .*?\);.*?foreach \(\$bulkSongs as \$bulkSong\)/s', $cases['bulk_songs']) === 1);
chk('the one-statement reader reads in chunks, so a big book cannot break it', preg_match('/array_chunk\(.*?500\)/s', (string)file_get_contents($web . '/includes/pd_scope.php')) === 1);

echo "4. every OTHER reply that reads song bodies is named, with a reason\n";
/* Replies that read song bodies WITHOUT the builder. Plan section 3 puts the flag on the single-song reply and the offline
   batch, because those are what the apps read words from. Each other one is named here with why it is not flagged; a new one
   fails until somebody decides. Count-exact: a stale entry also fails. */
$allow = [
    'songs'           => 'a songbook list of SUMMARIES only (number, title, songbook): no words, so nothing to protect',
    'bulk_songs'      => 'the website offline-save bundle of finished HTML pages (made by the song page itself), which carry the copyright notice themselves',
    'bulk_audio'      => 'a manifest of audio files, no words',
];
$readers = '/->getSongById\(|->getSongs\(|->getRandomSong\(/';
$unflagged = [];
foreach ($cases as $name => $body) {
    if (preg_match($readers, $body) === 1 && !str_contains($body, 'songDetailBuildForReader(') && !str_contains($body, 'captureAttachFlags(')) { $unflagged[] = $name; }
}
sort($unflagged);
$new   = array_values(array_diff($unflagged, array_keys($allow)));
$stale = array_values(array_diff(array_keys($allow), $unflagged));
chk('no reply reads song bodies without the flag unless it is named above', $new === [], 'unnamed: ' . implode(', ', $new));
chk('no stale entry in the named list', $stale === [], 'stale: ' . implode(', ', $stale));

echo "4b. the replies that hand over words by another route attach the flag through the ONE helper\n";
chk('random attaches the flag with captureAttachFlags()', isset($cases['random']) && str_contains($cases['random'], 'captureAttachFlags('));
chk('songbook_export attaches the flag with captureAttachFlags() AFTER the gating (so it is not stripped away)',
    isset($cases['songbook_export']) && ($p1 = strrpos($cases['songbook_export'], 'exportPartition(')) !== false && ($p2 = strpos($cases['songbook_export'], 'captureAttachFlags(')) !== false && $p2 > $p1);
chk('captureAttachFlags() asks for the facts of the whole list in one query (prime) and falls back to protected',
    preg_match('/function captureAttachFlags\(.*?captureSongFlagsPrime\(.*?\x27words\x27 => true, \x27music\x27 => true/s', $core) === 1);

echo "5. the API description\n";
chk('api-docs.yaml documents captureProtection (words and music)', preg_match('/captureProtection:.*?words:.*?music:/s', $yaml) === 1);
chk('api-docs.yaml documents captureAllowedUntil and captureProtectionPaused on app_status', str_contains($yaml, 'captureAllowedUntil:') && str_contains($yaml, 'captureProtectionPaused:'));

echo ($fail === 0 ? "\nPASS: capture song flag guard\n" : "\nFAIL: {$fail} check(s) failed\n");
exit($fail === 0 ? 0 : 1);
