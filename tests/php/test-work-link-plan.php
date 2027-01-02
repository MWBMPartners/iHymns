<?php

declare(strict_types=1);

/**
 * iHymns — Work identity model: workLinkPlan() decision-table test (#1860 Phase 3)
 * ================================================================================
 *
 * ELI5
 * ----
 * `workLinkPlan()` (includes/work_admin.php) is the pure brain that decides
 * what database writes should happen when a song gets a CCLI and/or an ISWC
 * — mint a work, link to an existing one, re-home a work under its ISWC
 * parent, or flag a conflict. This file feeds it every combination the
 * design doc's decision table (§3.3) names and checks the exact op list it
 * hands back — no database involved, because the function itself never
 * touches one (`song_relocate.php`'s pure-decision-core discipline,
 * CLAUDE.md rule #34: the decision is CALLED in a test, not read out of the
 * source).
 *
 * MODEL: `tests/php/test-auto-link-hard-id.php`'s `check()` harness — exit
 * 1 on any failure, no DB, plain assertions.
 *
 * SECTIONS T1-T12 call `workLinkPlan()` directly against hand-built
 * `tblWorks` row fixtures. T13/T14 exercise ORDER-INDEPENDENCE and
 * IDEMPOTENCY by replaying `workLinkPlan()` through a small, PURE, in-test
 * "apply the ops to a graph" oracle (`applyPlan()`) — deliberately a
 * SEPARATE implementation from the production executor
 * (`_workAdminExecutePlan()` in work_admin.php), so this test is an
 * independent check on the plan's meaning, not a mirror of the code that
 * consumes it. T15 pins the ISWC-fold contract this file depends on. T16
 * is a tree-derived wiring scan (the `test-qr-cuercode.js` discipline)
 * banning a second inline write path or a second ISWC-shape regex.
 *
 * MUTATION-TESTED (rule #34) — every section's "mutation -> RED" was
 * actually performed during this build (edit source, re-run this file,
 * confirm the named assertion(s) failed, revert), transcript in the commit
 * body that lands alongside this file.
 *
 *   php tests/php/test-work-link-plan.php
 *
 * Exit status 0 = all assertions pass, 1 = at least one failure.
 *
 * @see .claude/ilyrics-internal-ids-work-model-plan.md §3.3/§3.4
 * @see appWeb/public_html/includes/work_admin.php
 * @see #1860
 */

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/work_admin.php';
require_once __DIR__ . '/lib/dispatch_parser.php';

$failures = 0;
function check(string $label, bool $cond): void
{
    global $failures;
    if ($cond) {
        echo "  PASS  {$label}\n";
    } else {
        echo "  FAIL  {$label}\n";
        $failures++;
    }
}

/** A tblWorks row as found by ISWC or CCLI (plus the two extra facts the plan reads). */
function w(int $id, ?int $parentWorkId, ?string $iswc, ?string $ccli, ?string $parentIswc = null, bool $hasCcliChild = false): array
{
    return [
        'Id'           => $id,
        'ParentWorkId' => $parentWorkId,
        'Iswc'         => $iswc,
        'Ccli'         => $ccli,
        'Title'        => "Work {$id}",
        'Slug'         => "work-{$id}",
        'ParentIswc'   => $parentIswc,
        'HasCcliChild' => $hasCcliChild,
    ];
}

/** One Work the song is already in, with the facts the plan reads about it. */
function m(int $id, ?string $iswc, ?string $ccli, int $songs = 1, ?int $parentId = null, ?string $parentIswc = null, bool $children = false, bool $medley = false, ?string $iswcFromSong = null, ?string $ccliFromSong = null): array
{
    return ['WorkId' => $id, 'ParentWorkId' => $parentId, 'Iswc' => $iswc, 'Ccli' => $ccli, 'Title' => "Work {$id}",
            'ParentIswc' => $parentIswc, 'SongCount' => $songs, 'HasChildren' => $children, 'HasMedley' => $medley,
            'IswcFromSong' => $iswcFromSong, 'CcliFromSong' => $ccliFromSong];
}

/** The song's numbers before this change. */
function was(string $ccli, string $iswc): array { return ['ccli' => $ccli, 'iswc' => $iswc]; }

/** True if any op in $ops matches every key/value in $want. Uses
 *  array_key_exists() rather than `??` — an explicit `null` value (e.g.
 *  parentId => null for a standalone create) must compare equal to a
 *  wanted `null`, but `??` treats a present-and-null key as "missing" and
 *  would wrongly report no match. */
function hasOp(array $ops, array $want): bool
{
    foreach ($ops as $op) {
        $match = true;
        foreach ($want as $k => $v) {
            if (!array_key_exists($k, $op) || $op[$k] !== $v) { $match = false; break; }
        }
        if ($match) { return true; }
    }
    return false;
}

/** Count of ops whose 'op' key equals $kind. */
function opCount(array $ops, string $kind): int
{
    return count(array_filter($ops, static fn(array $o): bool => $o['op'] === $kind));
}

$ISWC  = 'T-000.000.001-0';
$ISWC2 = 'T-000.000.002-1';
$CCLI  = '1111111';
$CCLI2 = '2222222';

/** No set_parent is ever planned, whatever the row. */
function noParentMove(array $p): bool { return opCount($p['ops'], 'set_parent') === 0; }

/* Both empty: no-op. */
$p = workLinkPlan(null, null, '', '', []);
check('empty: ops === []', $p['ops'] === [] && $p['conflict'] === null);

/* Row 1 - neither exists: ONE Work with both numbers. */
$p = workLinkPlan(null, null, $CCLI, $ISWC, []);
check('row 1: one create_work with both numbers, no parent', hasOp($p['ops'], ['op' => 'create_work', 'iswc' => $ISWC, 'ccli' => $CCLI, 'parentId' => null]) && opCount($p['ops'], 'create_work') === 1);
check('row 1: links to it', hasOp($p['ops'], ['op' => 'link_song', 'targetRef' => 'new']) && count($p['ops']) === 2);
$p = workLinkPlan(null, null, $CCLI, $ISWC, [m(7, null, null)]);
check('row 1: the only Work has no numbers and no other songs - filled', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 7, 'iswc' => $ISWC, 'ccli' => $CCLI]) && opCount($p['ops'], 'create_work') === 0 && $p['targetId'] === 7);
$p = workLinkPlan(null, null, $CCLI, $ISWC, [m(7, null, null, 2)]);
check('row 1: another song in that Work - not filled, one new Work', opCount($p['ops'], 'fill_work') === 0 && opCount($p['ops'], 'create_work') === 1);
$p = workLinkPlan(null, null, $CCLI, $ISWC, [m(7, null, null), m(8, null, null)]);
check('row 1: two Works - neither filled', opCount($p['ops'], 'fill_work') === 0 && opCount($p['ops'], 'create_work') === 1);

/* Row 2 - only I, no CCLI: CCLI goes on I. */
$p = workLinkPlan(w(1, null, $ISWC, null), null, $CCLI, $ISWC, []);
check('row 2: fills CCLI on I and links', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 1, 'ccli' => $CCLI]) && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 1]) && opCount($p['ops'], 'create_work') === 0);
$p = workLinkPlan(w(1, null, $ISWC, null), null, $CCLI, $ISWC, [m(1, $ISWC, null)]);
check('row 2: already a member - fill only', count($p['ops']) === 1 && $p['targetId'] === 1);

/* Row 3 - an old pair: I has a child holding a CCLI number. */
$p = workLinkPlan(w(1, null, $ISWC, null, null, true), null, $CCLI2, $ISWC, []);
check('row 3: another child of I, I left alone', hasOp($p['ops'], ['op' => 'create_work', 'ccli' => $CCLI2, 'iswc' => null, 'parentId' => 1]) && opCount($p['ops'], 'fill_work') === 0);

/* Row 4 - I has a different CCLI: a child for the new number; the song belongs to the child only. */
$p = workLinkPlan(w(1, null, $ISWC, $CCLI), null, $CCLI2, $ISWC, []);
check('row 4: child with the new CCLI under I', hasOp($p['ops'], ['op' => 'create_work', 'ccli' => $CCLI2, 'parentId' => 1]) && hasOp($p['ops'], ['op' => 'link_song', 'targetRef' => 'new']) && opCount($p['ops'], 'fill_work') === 0);
$p = workLinkPlan(w(1, null, $ISWC, $CCLI), null, $CCLI2, $ISWC, [m(1, $ISWC, $CCLI, 2)], was('', $ISWC));
check('row 4: a song already in I stays there, warned', $p['ops'] === [] && $p['conflict'] !== null);

/* Row 5 - only C, no ISWC: ISWC goes on C. */
$p = workLinkPlan(null, w(2, null, null, $CCLI), $CCLI, $ISWC, []);
check('row 5: fills ISWC on C and links', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 2, 'iswc' => $ISWC]) && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 2]) && opCount($p['ops'], 'create_work') === 0 && $p['conflict'] === null);
$p = workLinkPlan(null, w(2, 9, null, $CCLI, $ISWC2), $CCLI, $ISWC, []);
check('row 5: C\'s parent has a different ISWC - nothing changed, warned', opCount($p['ops'], 'fill_work') === 0 && $p['conflict'] !== null && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 2]) && noParentMove($p));
$p = workLinkPlan(null, w(2, 9, null, $CCLI, null), $CCLI, $ISWC, []);
check('row 5: a parent with no ISWC is fine - filled', opCount($p['ops'], 'fill_work') === 1 && $p['conflict'] === null);

/* Row 6 - only C, with a different ISWC: change nothing, make nothing. */
$p = workLinkPlan(null, w(2, null, $ISWC2, $CCLI), $CCLI, $ISWC, []);
check('row 6: link to C only, warned', count($p['ops']) === 1 && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 2]) && $p['conflict'] !== null);
check('row 6: the warning names the Work and says nothing changed', str_contains((string)$p['conflict'], "'Work 2'") && str_contains((string)$p['conflict'], 'Nothing was changed'));

/* Row 7 - I and C the same Work. */
$B = w(1, null, $ISWC, $CCLI);
$p = workLinkPlan($B, $B, $CCLI, $ISWC, []);
check('row 7: link only', count($p['ops']) === 1 && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 1]) && $p['conflict'] === null);
$p = workLinkPlan($B, $B, $CCLI, $ISWC, [m(1, $ISWC, $CCLI)]);
check('row 7: replay is a no-op', $p['ops'] === [] && $p['targetId'] === 1);

/* Row 8 - C is under I: link to C; a song already in I stays there. */
$p = workLinkPlan(w(1, null, $ISWC, null), w(2, 1, null, $CCLI, $ISWC), $CCLI, $ISWC, []);
check('row 8: link to C', count($p['ops']) === 1 && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 2]) && $p['conflict'] === null && noParentMove($p));
$p = workLinkPlan(w(1, null, $ISWC, null), w(2, 1, null, $CCLI, $ISWC), $CCLI, $ISWC, [m(1, $ISWC, null, 2, null, null, true)]);
check('row 8: a song in I is not taken out of it', $p['ops'] === [] && $p['targetId'] === 1 && $p['conflict'] !== null);

/* Row 9 - I and C differ and are unrelated. */
$I = w(1, null, $ISWC, null);
$C = w(2, null, $ISWC2, $CCLI);
$p = workLinkPlan($I, $C, $CCLI, $ISWC, []);
check('row 9: join nothing, link to C, warn', count($p['ops']) === 1 && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 2]) && $p['conflict'] !== null && noParentMove($p));
$p = workLinkPlan($I, $C, $CCLI, $ISWC, [m(1, $ISWC, null, 3)]);
check('row 9: already in I - stays there', $p['ops'] === [] && $p['targetId'] === 1 && $p['conflict'] !== null);
$p = workLinkPlan($I, $C, $CCLI, $ISWC, [m(2, $ISWC2, $CCLI, 3)]);
check('row 9: already in C - stays there', $p['ops'] === [] && $p['targetId'] === 2 && $p['conflict'] !== null);

/* Row 10 - a corrected number follows onto the Work when this song is its only song
   and the song's previous number was the Work's. */
$W = w(3, null, $ISWC, $CCLI);
$p = workLinkPlan($W, null, $CCLI2, $ISWC, [m(3, $ISWC, $CCLI, iswcFromSong: $ISWC, ccliFromSong: $CCLI)], was($CCLI, $ISWC));
check('row 10: the Work\'s CCLI follows, no child', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 3, 'ccli' => $CCLI2, 'oldCcli' => $CCLI]) && count($p['ops']) === 1 && $p['targetId'] === 3);
$p = workLinkPlan(null, $W, $CCLI, $ISWC2, [m(3, $ISWC, $CCLI, iswcFromSong: $ISWC, ccliFromSong: $CCLI)], was($CCLI, $ISWC));
check('row 10: the Work\'s ISWC follows', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 3, 'iswc' => $ISWC2, 'oldIswc' => $ISWC]) && count($p['ops']) === 1 && $p['conflict'] === null);
$p = workLinkPlan(null, null, '', $ISWC2, [m(3, $ISWC, null, iswcFromSong: $ISWC)], was('', $ISWC));
check('row 10: ISWC only, corrected', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 3, 'iswc' => $ISWC2]) && count($p['ops']) === 1);
$p = workLinkPlan(w(1, null, $ISWC, null, null, true), null, $CCLI2, $ISWC, [m(2, null, $CCLI, 1, 1, $ISWC, ccliFromSong: $CCLI)], was($CCLI, $ISWC));
check('row 10: an old pair\'s child follows its CCLI (no second child)', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 2, 'ccli' => $CCLI2]) && count($p['ops']) === 1);

/* The Work's number was not the song's previous one (corrected by hand, or no
   previous value known): nothing is changed, and it says so. */
$nothing = static fn(array $p): bool => $p['ops'] === [] && str_contains((string)$p['conflict'], 'Nothing was changed');
check('hand-corrected: a number newly added to the song', $nothing(workLinkPlan(null, null, $CCLI, $ISWC2, [m(3, $ISWC, null)], was('', $ISWC2))));
check('hand-corrected: a save that changed no number', $nothing(workLinkPlan(null, null, $CCLI, $ISWC2, [m(3, $ISWC, $CCLI)], was($CCLI, $ISWC2))));
check('no previous value known: no follow', $nothing(workLinkPlan($W, null, $CCLI2, $ISWC, [m(3, $ISWC, $CCLI)])));
check('no previous value, shared Work: no second Work', $nothing(workLinkPlan($W, null, $CCLI2, $ISWC, [m(3, $ISWC, $CCLI, 2)])));
check('filed by hand, song never had a number', $nothing(workLinkPlan(null, null, '', $ISWC2, [m(3, $ISWC, null)], was('', ''))));

foreach ([
    'it has children'     => m(3, $ISWC, $CCLI, 1, null, null, true, false, $ISWC, $CCLI),
    'it has medley links' => m(3, $ISWC, $CCLI, 1, null, null, false, true, $ISWC, $CCLI),
] as $why => $member) {
    check("row 10: not when {$why}", $nothing(workLinkPlan($W, null, $CCLI2, $ISWC, [$member], was($CCLI, $ISWC))));
}
$p = workLinkPlan($W, null, $CCLI2, $ISWC, [], was($CCLI, $ISWC));
check('row 10: not when the song is not in the Work', opCount($p['ops'], 'fill_work') === 0);

/* Correcting to a number another Work already holds, or on a shared Work:
   nothing is linked, moved, made or changed, and it says so. */
$T = w(5, null, null, $CCLI2);
foreach ([
    'sole song, CCLI only'          => [null, $T, $CCLI2, '', m(3, null, $CCLI, ccliFromSong: $CCLI), was($CCLI, '')],
    'sole song, both numbers'       => [w(3, null, $ISWC, $CCLI), $T, $CCLI2, $ISWC, m(3, $ISWC, $CCLI, iswcFromSong: $ISWC, ccliFromSong: $CCLI), was($CCLI, $ISWC)],
    'sole song, ISWC slip'          => [w(5, null, $ISWC2, null), w(3, null, $ISWC, $CCLI), $CCLI, $ISWC2, m(3, $ISWC, $CCLI, iswcFromSong: $ISWC, ccliFromSong: $CCLI), was($CCLI, $ISWC)],
    'shared Work, right one exists' => [null, $T, $CCLI2, '', m(3, null, $CCLI, 2, ccliFromSong: $CCLI), was($CCLI, '')],
    'shared Work, nobody holds it'  => [null, null, $CCLI2, '', m(3, null, $CCLI, 2, ccliFromSong: $CCLI), was($CCLI, '')],
] as $why => [$byI, $byC, $c, $i, $member, $old]) {
    $p = workLinkPlan($byI, $byC, $c, $i, [$member], $old);
    check("nothing changed: {$why}", $nothing($p) && $p['targetId'] === 3);
}
$p = workLinkPlan(null, $T, $CCLI2, '', [m(3, null, $CCLI)], was($CCLI, ''));
check('the warning names both Works', str_contains((string)$p['conflict'], "'Work 3'") && str_contains((string)$p['conflict'], "'Work 5'"));

/* D-263 - only a number this song put on the Work may be replaced. */
$follow = static fn(array $member): array => workLinkPlan($W, null, $CCLI2, $ISWC, [$member], was($CCLI, $ISWC));
check('D-263: no record - the number is a person\'s', $nothing($follow(m(3, $ISWC, $CCLI))));
check('D-263: a record of a different value', $nothing($follow(m(3, $ISWC, $CCLI, ccliFromSong: '3333333'))));
$noKeys = m(3, $ISWC, $CCLI);
unset($noKeys['IswcFromSong'], $noKeys['CcliFromSong']);
check('D-263: the record keys missing altogether', $nothing($follow($noKeys)));
$p = workLinkPlan(null, null, $CCLI2, $ISWC2, [m(3, $ISWC, $CCLI, ccliFromSong: $CCLI)], was($CCLI, $ISWC));
check('D-263: both numbers differ, one recorded - neither changes', $nothing($p));
$p = workLinkPlan(null, null, $CCLI2, $ISWC2, [m(3, $ISWC, $CCLI, iswcFromSong: $ISWC, ccliFromSong: $CCLI)], was($CCLI, $ISWC));
check('D-263: both numbers differ, both recorded - both follow', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 3, 'iswc' => $ISWC2, 'ccli' => $CCLI2]));
$p = $follow(m(3, $ISWC, $CCLI, ccliFromSong: $CCLI));
check('D-263: a hand-typed ISWC with a song-filled CCLI still follows a CCLI correction',
    hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 3, 'ccli' => $CCLI2, 'oldCcli' => $CCLI]) && count($p['ops']) === 1);

/* Never a second Work for a song that already has a numbered one. */
$p = workLinkPlan(w(5, null, $ISWC2, null), null, '', $ISWC2, [m(3, null, $CCLI)], was($CCLI, ''));
check('a song in a numbered Work is not filed in another', $nothing($p) && $p['targetId'] === 3);
$p = workLinkPlan($T, $T, $CCLI2, '', [m(7, null, null)], was($CCLI, ''));
check('nor is one whose number was changed', $nothing(workLinkPlan(null, $T, $CCLI2, '', [m(7, null, null)], was($CCLI, ''))));

/* Row 11 - one number only. */
$p = workLinkPlan(null, null, '', $ISWC, []);
check('row 11: ISWC only, new Work', hasOp($p['ops'], ['op' => 'create_work', 'iswc' => $ISWC, 'ccli' => null, 'parentId' => null]) && count($p['ops']) === 2);
$p = workLinkPlan(null, null, $CCLI, '', []);
check('row 11: CCLI only, new Work', hasOp($p['ops'], ['op' => 'create_work', 'ccli' => $CCLI, 'iswc' => null]) && count($p['ops']) === 2);
$p = workLinkPlan(null, null, $CCLI, '', [m(7, null, null)]);
check('row 11: the only empty Work is filled', hasOp($p['ops'], ['op' => 'fill_work', 'workId' => 7, 'ccli' => $CCLI]) && opCount($p['ops'], 'create_work') === 0);
$p = workLinkPlan(w(1, null, $ISWC, null), null, '', $ISWC, []);
check('row 11: ISWC found - link', count($p['ops']) === 1 && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 1]));
$p = workLinkPlan(w(1, null, $ISWC, null), null, '', $ISWC, [m(5, null, $CCLI, 1, 1, $ISWC)]);
check('row 11: covered by a child - no link', $p['ops'] === []);
$p = workLinkPlan(null, w(2, null, null, $CCLI), $CCLI, '', []);
check('row 11: CCLI found - link', count($p['ops']) === 1 && hasOp($p['ops'], ['op' => 'link_song', 'targetId' => 2]));

/* ============================================================================
 * T13 - every order, in one or two Saves, ends with the same single Work.
 * applyPlan() is a separate, test-local executor (not the production one).
 * ========================================================================== */
function applyPlan(array &$graph, array $plan, string $songId): void
{
    $newId = null;
    foreach ($plan['ops'] as $op) {
        if ($op['op'] === 'create_work') {
            $newId = $graph['next']++;
            $graph['works'][$newId] = ['Id' => $newId, 'ParentWorkId' => $op['parentId'], 'Iswc' => $op['iswc'], 'Ccli' => $op['ccli']];
        } elseif ($op['op'] === 'fill_work') {
            if (isset($op['iswc'])) { $graph['works'][$op['workId']]['Iswc'] = $op['iswc']; }
            if (isset($op['ccli'])) { $graph['works'][$op['workId']]['Ccli'] = $op['ccli']; }
            foreach (['iswc', 'ccli'] as $k) { if (isset($op[$k])) { $graph['from'][$songId][$op['workId']][$k] = $op[$k]; } }
        } elseif ($op['op'] === 'link_song') {
            $graph['songs'][$songId][$op['targetId'] ?? $newId] = true;
            if ($op['targetRef'] === 'new') {
                foreach (['iswc' => 'Iswc', 'ccli' => 'Ccli'] as $k => $col) { $graph['from'][$songId][$newId][$k] = $graph['works'][$newId][$col]; }
            }
        }
    }
}

function runSave(array &$graph, string $songId, string $ccli, string $iswc): void
{
    $find = static function (string $col, string $v) use ($graph): ?array {
        foreach ($graph['works'] as $work) { if ($v !== '' && ($work[$col] ?? null) === $v) { return $work + ['Title' => 'T', 'ParentIswc' => null, 'HasCcliChild' => false]; } }
        return null;
    };
    $members = [];
    foreach (array_keys($graph['songs'][$songId] ?? []) as $id) {
        $n = 0;
        foreach ($graph['songs'] as $set) { if (isset($set[$id])) { $n++; } }
        $work = $graph['works'][$id];
        $members[] = m($id, $work['Iswc'], $work['Ccli'], $n, $work['ParentWorkId'],
            iswcFromSong: $graph['from'][$songId][$id]['iswc'] ?? null, ccliFromSong: $graph['from'][$songId][$id]['ccli'] ?? null);
    }
    applyPlan($graph, workLinkPlan($find('Iswc', $iswc), $find('Ccli', $ccli), $ccli, $iswc, $members, $graph['numbers'][$songId] ?? was('', '')), $songId);
    $graph['numbers'][$songId] = was($ccli, $iswc);
}

foreach ([
    'both at once'        => [[$CCLI, $ISWC]],
    'ISWC then both'      => [['', $ISWC], [$CCLI, $ISWC]],
    'CCLI then both'      => [[$CCLI, ''], [$CCLI, $ISWC]],
    'ISWC then CCLI kept' => [['', $ISWC], [$CCLI, $ISWC], [$CCLI, $ISWC]],
] as $label => $saves) {
    $g = ['works' => [], 'songs' => [], 'next' => 1];
    foreach ($saves as [$c, $i]) { runSave($g, 'S', $c, $i); }
    $only = count($g['works']) === 1 ? reset($g['works']) : null;
    check("T13: {$label} - one Work with both numbers, no parent", $only !== null && $only['Iswc'] === $ISWC && $only['Ccli'] === $CCLI && $only['ParentWorkId'] === null);
    check("T13: {$label} - one membership", count($g['songs']['S']) === 1);
}

/* Correcting both numbers over two Saves keeps the one Work. */
$g = ['works' => [], 'songs' => [], 'next' => 1];
runSave($g, 'S', $CCLI, $ISWC);
runSave($g, 'S', $CCLI2, $ISWC);
runSave($g, 'S', $CCLI2, $ISWC2);
$only = count($g['works']) === 1 ? reset($g['works']) : null;
check('T14: corrections follow onto the one Work', $only !== null && $only['Iswc'] === $ISWC2 && $only['Ccli'] === $CCLI2);

/* ============================================================================
 * T15 — Malformed-ISWC contract pin: this file's normalisation depends on
 * ihymns_canonical_iswc() behaving exactly this way.
 * Behavioural pin — no mutation to perform (n/a per the build spec: this
 * section pins a CONTRACT this file relies on, not workLinkPlan() itself).
 * ========================================================================== */
check("T15: ihymns_canonical_iswc('garbage') === null", ihymns_canonical_iswc('garbage') === null);
check("T15: ihymns_canonical_iswc('T-345.246.800-1') === 'T-345.246.800-1'", ihymns_canonical_iswc('T-345.246.800-1') === 'T-345.246.800-1');

/* ============================================================================
 * T16 — TREE-DERIVED WIRING SCAN (the test-qr-cuercode.js discipline):
 * comment-stripped source, derived case lists, no typed file list.
 * ========================================================================== */

/** Strip PHP comments via the tokenizer (robust against `/*`/`//` inside
 *  strings, unlike a regex strip) — the same intent as test-deploy-paths.php's
 *  $loadCodeLines, implemented with token_get_all() instead. */
function stripPhpComments(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) {
            if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) { continue; }
            $out .= $t[1];
        } else {
            $out .= $t;
        }
    }
    return $out;
}

$repoRoot   = dirname(__DIR__, 2);
$api2File   = $repoRoot . '/appWeb/public_html/manage/editor/api2.php';
$workAdmin  = $repoRoot . '/appWeb/public_html/includes/work_admin.php';
$worksPage  = $repoRoot . '/appWeb/public_html/manage/works.php';

/* --- T16a: every song_work_* case in api2.php's $action switch references
       a work_admin.php helper — no second, inline write path. --- */

/* Vacuity/derivation self-test FIRST (rule #34's "wrong-but-green on first
   run" trap) — prove the pattern this scan relies on can actually match,
   independent of whatever api2.php currently contains. */
check('T16a: the song_work_* case-name pattern can match a fixture string', (bool)preg_match('/^song_work_[a-z_]+$/', 'song_work_autolink'));

$allActionCases = dispatchParserCaseTokens($api2File, '$action');
check('T16a: derived at least one case from api2.php\'s $action switch (vacuity check)', count($allActionCases) > 0);

$apiToks  = dispatchParserTokens($api2File);
$apiLines = explode("\n", (string)file_get_contents($api2File));

$workCases = [];
foreach ($allActionCases as $i => $c) {
    if (!preg_match('/^song_work_[a-z_]+$/', $c['name'])) { continue; }
    $startLine = $apiToks[$c['index']][2] ?? null;
    if ($startLine === null) { continue; }
    $endLine = isset($allActionCases[$i + 1]) ? ($apiToks[$allActionCases[$i + 1]['index']][2] ?? count($apiLines)) : count($apiLines);
    $block = implode("\n", array_slice($apiLines, $startLine - 1, max(1, $endLine - $startLine)));
    $workCases[$c['name']] = stripPhpComments("<?php\n" . $block);
}

check('T16a: at least two song_work_* cases were derived (song_work_autolink + song_work_set)', count($workCases) >= 2);

$workAdminHelperPattern = '/\b(workFindOrLinkByIdentifier|workLinkSongRow|workUnlinkSongRow|workExists|workSnapshot|workFindOrCreateByTitle|workAdminReady)\s*\(/';
foreach ($workCases as $name => $block) {
    check("T16a: case '{$name}' references a work_admin.php helper (no inline INSERT/DELETE fork)", (bool)preg_match($workAdminHelperPattern, $block));
}

/* --- T16b: work_admin.php reuses the ONE ISWC/CCLI fold, never re-forks it. --- */
$workAdminSrc = stripPhpComments((string)file_get_contents($workAdmin));
check('T16b: work_admin.php references ihymns_canonical_iswc(', str_contains($workAdminSrc, 'ihymns_canonical_iswc('));
check('T16b: work_admin.php references ihymns_canonical_ccli(', str_contains($workAdminSrc, 'ihymns_canonical_ccli('));
check(
    'T16b: work_admin.php contains NO second ISWC shape-regex fingerprint (T-?\\d{3})',
    !preg_match('/T-\?\\\\d\{3\}/', $workAdminSrc)
);

/* --- T16c: manage/works.php's $slugFor delegates to the shared fold. --- */
$worksPageSrc = stripPhpComments((string)file_get_contents($worksPage));
check('T16c: manage/works.php references workSlugify(', str_contains($worksPageSrc, 'workSlugify('));

/* ---------------------------------------------------------------------- */
if ($failures === 0) {
    echo "\nAll workLinkPlan() assertions passed.\n";
    exit(0);
}
fwrite(STDERR, "\n{$failures} assertion(s) failed.\n");
exit(1);
