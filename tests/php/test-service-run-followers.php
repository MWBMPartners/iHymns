<?php

/**
 * iHymns — Service run block for followers (#2305 W5, D-037 / D-038)
 *
 * The leader's place in a running service ("song 3 of 7, next: ...") rides in
 * the broadcast state. This guard proves, with no database:
 *   - serviceMode_cleanRun() keeps only the allowed shape and drops a bad block whole
 *   - serviceMode_followerRunShape() NEVER carries a song id, and gives a title only when handed one
 *   - serviceMode_followerState() fails closed (no title) when the lookup cannot run
 *   - a state without `run` passes through byte-identical
 *   - TREE-DERIVED: no follower-facing code in api.php decodes StateJson by hand (every
 *     session read goes through serviceMode_followerState), each of the four follower
 *     responses uses it, and the title lookup uses the public-domain audience predicate
 * The real-database half (a restricted viewer given no title for a song that is not
 * confirmed public domain) needs a test database: NOT RUN here.
 *
 *   php tests/php/test-service-run-followers.php
 */

declare(strict_types=1);

$root = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $root . '/includes/service_mode.php';

$failures = 0;
$passed = 0;
function _srfAssert(bool $cond, string $label): void
{
    global $failures, $passed;
    if ($cond) { $passed++; echo "PASS: $label\n"; }
    else { $failures++; fwrite(STDERR, "FAIL: $label\n"); }
}

/* ---- 1. cleaner ------------------------------------------------------- */
_srfAssert(serviceMode_cleanRun(null) === null, 'null run -> null');
_srfAssert(serviceMode_cleanRun('x') === null, 'non-array run -> null');
_srfAssert(serviceMode_cleanRun(['position' => 3]) === null, 'missing total -> dropped whole');
_srfAssert(serviceMode_cleanRun(['position' => 0, 'total' => 7]) === null, 'position 0 -> dropped');
_srfAssert(serviceMode_cleanRun(['position' => 8, 'total' => 7]) === null, 'position past total -> dropped');
_srfAssert(serviceMode_cleanRun(['position' => 1, 'total' => 10000]) === null, 'total over 9999 -> dropped');
$ok = serviceMode_cleanRun(['position' => '3', 'total' => 7, 'evil' => '<x>',
    'next' => ['kind' => 'song', 'songId' => 'MP-1008', 'title' => 'Leak me'],
    'current' => ['kind' => 'cue', 'label' => "  Pray\x00er\u{202E}  "]]);
_srfAssert($ok === ['position' => 3, 'total' => 7, 'showOrder' => true,
    'current' => ['kind' => 'cue', 'label' => 'Prayer'],
    'next' => ['kind' => 'song', 'songId' => 'MP-1008']], 'good block kept, unknown keys, control and format characters removed');
_srfAssert(serviceMode_cleanRun(['position' => 1, 'total' => 2, 'showOrder' => false])['showOrder'] === false, 'showOrder false kept');
_srfAssert(!isset(serviceMode_cleanRun(['position' => 1, 'total' => 2, 'next' => ['kind' => 'song', 'songId' => "a b';--"]])['next']), 'bad song id -> next dropped');
_srfAssert(!isset(serviceMode_cleanRun(['position' => 1, 'total' => 2, 'next' => ['kind' => 'wat']])['next']), 'unknown kind dropped');
_srfAssert(mb_strlen(serviceMode_cleanRun(['position' => 1, 'total' => 2, 'next' => ['kind' => 'cue', 'label' => str_repeat('é', 200)]])['next']['label']) === 60, 'cue label cut to 60');
$viaState = serviceMode_cleanState(['displayState' => 'live', 'run' => ['position' => 2, 'total' => 5]]);
_srfAssert(json_decode((string)$viaState, true)['run']['position'] === 2, 'cleanState carries run');
_srfAssert(serviceMode_cleanState(['run' => ['position' => 9, 'total' => 5]]) === null, 'cleanState: bad run alone -> null');

/* ---- 2. follower shape: never an id; title only when given ------------- */
$stored = ['position' => 3, 'total' => 7, 'showOrder' => true, 'current' => ['kind' => 'song'], 'next' => ['kind' => 'song', 'songId' => 'MP-1008']];
$noTitle = serviceMode_followerRunShape($stored, null);
_srfAssert($noTitle['next'] === ['kind' => 'song', 'available' => false], 'no title -> available:false, nothing else');
$withTitle = serviceMode_followerRunShape($stored, 'Amazing Grace');
_srfAssert($withTitle['next'] === ['kind' => 'song', 'available' => true, 'title' => 'Amazing Grace'], 'title given -> shown');
_srfAssert(!str_contains(json_encode([$noTitle, $withTitle]), 'MP-1008') && !str_contains(json_encode([$noTitle, $withTitle]), 'songId'), 'follower shape never contains the song id');
_srfAssert(serviceMode_followerRunShape(['position' => 1, 'total' => 2, 'next' => ['kind' => 'cue', 'label' => 'Sermon']], 'ignored')['next'] === ['kind' => 'cue', 'label' => 'Sermon'], 'cue next passes its label');
_srfAssert(serviceMode_followerRunShape(['position' => 2, 'total' => 2], 'x') === ['position' => 2, 'total' => 2, 'showOrder' => true], 'last step has no next');


/* ---- 2b. #2423: what a leader's set-list controls send reaches followers as position + total, never the next id ---- */
$leaderBody = ['displayState' => 'live', 'run' => ['position' => 4, 'total' => 7, 'showOrder' => true,
    'current' => ['kind' => 'song'], 'next' => ['kind' => 'song', 'songId' => 'CP-0099']]];
$stored2 = serviceMode_cleanState($leaderBody);
$view2 = serviceMode_followerState($unconnectedEarly = new mysqli(), $stored2);
_srfAssert($view2['run']['position'] === 4 && $view2['run']['total'] === 7, 'followers get the position and the total');
_srfAssert(!str_contains(json_encode($view2), 'CP-0099'), "followers never get the next song's id");
_srfAssert($view2['run']['next'] === ['kind' => 'song', 'available' => false], 'a title that cannot be shown leaves only "available: false", which the app words as "Next: song 5 of 7"');

/* ---- 3. followerState ------------------------------------------------- */
$unconnected = new mysqli();   // a database object that cannot run anything
_srfAssert(serviceMode_followerState($unconnected, null) === null, 'null state -> null');
_srfAssert(serviceMode_followerState($unconnected, 'not json') === null, 'bad json -> null');
$plain = '{"displayState":"live","blank":false,"lineIndex":2}';
_srfAssert(serviceMode_followerState($unconnected, $plain) === json_decode($plain, true), 'state without run is unchanged');
$withRun = serviceMode_cleanState(['displayState' => 'live', 'run' => ['position' => 3, 'total' => 7, 'next' => ['kind' => 'song', 'songId' => 'MP-1008']]]);
$seen = serviceMode_followerState($unconnected, $withRun);
_srfAssert($seen['run']['next'] === ['kind' => 'song', 'available' => false], 'lookup that cannot run -> fails closed, no title');
_srfAssert(!str_contains(json_encode($seen), 'MP-1008'), 'followerState output never holds the song id');
_srfAssert(serviceMode_followerNextTitle($unconnected, 'MP-1008') === null, 'next-title lookup fails closed');

/* ---- 4. tree-derived wiring guard ------------------------------------- */
$api = (string)file_get_contents($root . '/api.php');
$apiNoComments = preg_replace('~/\*.*?\*/~s', '', $api) ?? $api;
_srfAssert(preg_match('/json_decode\([^;]*StateJson/', $apiNoComments) === 0, 'api.php never decodes a stored StateJson by hand');
foreach (['live_follow_join', 'live_follow_poll', 'service_join', 'service_poll'] as $action) {
    $start = strpos($apiNoComments, "case '$action': {");
    $end = $start === false ? false : strpos($apiNoComments, "\n        case '", $start + 10);
    $block = ($start === false || $end === false) ? '' : substr($apiNoComments, $start, $end - $start);
    _srfAssert($block !== '' && str_contains($block, 'serviceMode_followerState('), "$action sends state through serviceMode_followerState");
}
$sm = (string)file_get_contents($root . '/includes/service_mode.php');
$fn = (string)(preg_match('/function serviceMode_followerNextTitle.*?\n}\n/s', $sm, $m) ? $m[0] : '');
_srfAssert(str_contains($fn, 'songAudienceSql(') && str_contains($fn, 'songVisibleSql(') && str_contains($fn, 'songServableSql('), 'title lookup uses the visible, servable and public-domain predicates');
$fs = (string)(preg_match('/function serviceMode_followerState.*?\n}\n/s', $sm, $m2) ? $m2[0] : '');
_srfAssert(!str_contains($fs, "'songId'") || str_contains(preg_replace('/\/\*.*?\*\//s', '', $fs) ?? '', 'serviceMode_followerRunShape'), 'followerState builds run only through the pure shaper');

echo "\nservice-run-followers: {$passed} passed, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
