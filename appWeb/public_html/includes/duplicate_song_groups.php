<?php

declare(strict_types=1);

/**
 * iHymns — grouping for Find Duplicates, without chains (#2441 step 3)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: if song A is the same as B, and B the same as C, that does not make A
 * the same as C. Songs are put in one block only when EVERY two of them are
 * known to agree; anything less certain shares a card, side by side, for a
 * person to look at. Nothing is linked or merged here.
 *
 * DETAILED: pure functions, no database. A "block" is songs treated as one; a
 * "card" is a list of blocks. The page feeds in one answer per pair (the
 * ihymns_sim_kind() of it) and gets back three lists:
 *   agree  — one block each, of two or more songs whose words agree;
 *   check  — blocks connected by a "cannot tell" pair, never joined;
 *   differ — same exact title, different words, one card for each title.
 * The result does not depend on the order the pairs arrive in.
 *
 * @link https://en.wikipedia.org/wiki/Disjoint-set_data_structure
 * @see docs/plans/title-and-words-matching-2441.md  step 3
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/** The key of an unordered pair, as tblSongLinkSuggestions stores it: lower id first. */
function duplicateSongPairKey(string $a, string $b): string
{
    return strcmp($a, $b) > 0 ? $b . '|' . $a : $a . '|' . $b;
}

/**
 * Put songs into cards.
 *
 * @param list<array{a:string,b:string,kind?:?string,score?:float,title?:string}> $pairs
 *        `kind` is agree, check, differ or none; a pair with no answer is
 *        check, never agree. A pair that is not listed, or not `agree`, is not
 *        proven: its two songs never share a block (except already-linked
 *        songs, which a person put together). `title` is the exact title both songs have (the
 *        ihymns_normalize_title() fold), or '' when they do not share one.
 * @param list<list<string>>  $linkedSets Songs already linked together.
 * @param array<string,mixed> $dismissed  Keys from duplicateSongPairKey().
 * @return array{agree:list<list<list<string>>>, check:list<list<list<string>>>, differ:list<list<list<string>>>}
 */
function duplicateSongGroups(array $pairs, array $linkedSets, array $dismissed): array
{
    /* One entry per pair: a definite "differ" wins, then "agree", then "check". */
    $rank = ['check' => 1, 'agree' => 2, 'differ' => 3];
    $edges = [];
    foreach ($pairs as $p) {
        $a = (string)$p['a'];
        $b = (string)$p['b'];
        $kind = (string)($p['kind'] ?? 'check');
        if ($a === $b || !isset($rank[$kind])) { continue; }
        $key = duplicateSongPairKey($a, $b);
        [$a, $b] = explode('|', $key, 2);
        $e = $edges[$key] ?? ['a' => $a, 'b' => $b, 'kind' => 'check', 'score' => 0.0, 'title' => ''];
        if ($rank[$kind] > $rank[$e['kind']]) { $e['kind'] = $kind; }
        $e['score'] = max($e['score'], (float)($p['score'] ?? 0.0));
        if ((string)($p['title'] ?? '') !== '') { $e['title'] = (string)$p['title']; }
        $edges[$key] = $e;
    }
    /* Best first, then by song ids, so the answer never depends on the database's order. */
    ksort($edges, SORT_STRING);
    uasort($edges, static fn(array $x, array $y): int => $y['score'] <=> $x['score']);

    $blockOf = [];   // song id => block id
    $blocks  = [];   // block id => song ids
    $block = static function (string $id) use (&$blockOf, &$blocks): int {
        if (!isset($blockOf[$id])) {
            $blockOf[$id] = count($blockOf);
            $blocks[$blockOf[$id]] = [$id];
        }
        return $blockOf[$id];
    };
    $join = static function (int $x, int $y) use (&$blockOf, &$blocks): void {
        if ($x === $y) { return; }
        foreach ($blocks[$y] as $id) { $blockOf[$id] = $x; $blocks[$x][] = $id; }
        unset($blocks[$y]);
    };

    $linkedIn = [];   // song id => linked set
    foreach (array_values($linkedSets) as $n => $set) {
        foreach ($set as $id) {
            $linkedIn[(string)$id] = $n;
            $join($block((string)$set[0]), $block((string)$id));
        }
    }

    /* 1. Join what agrees, only when EVERY song of one block is known to agree with every song of the other.
       A copy holding two languages agrees with each text; the two texts never agree with each other. */
    $check = [];
    foreach ($edges as $key => $e) {
        if ($e['kind'] !== 'agree' || isset($dismissed[$key])) { continue; }
        $x = $block($e['a']);
        $y = $block($e['b']);
        if ($x === $y) { continue; }
        $apart = false;
        foreach ($blocks[$x] as $p) {
            foreach ($blocks[$y] as $q) {
                $k = duplicateSongPairKey($p, $q);
                if (isset($dismissed[$k]) || (($edges[$k]['kind'] ?? '') !== 'agree')) { $apart = true; break 2; }
            }
        }
        if ($apart) { $check[] = $e; continue; }
        $join($x, $y);
    }

    /* 2. "Cannot tell" pairs put blocks side by side on one card. */
    $differ = [];
    foreach ($edges as $key => $e) {
        if (isset($dismissed[$key])) { continue; }
        if ($e['kind'] === 'check') { $block($e['a']); $block($e['b']); $check[] = $e; }
        if ($e['kind'] === 'differ' && $e['title'] !== '') { $block($e['a']); $block($e['b']); $differ[$e['title']][] = $e; }
    }

    $parent = [];
    $root = static function (int $x) use (&$parent): int {
        while (($parent[$x] ?? $x) !== $x) { $x = $parent[$x]; }
        return $x;
    };
    foreach ($check as $e) {
        $x = $root($blockOf[$e['a']]);
        $y = $root($blockOf[$e['b']]);
        if ($x !== $y) { $parent[$y] = $x; }
    }

    $best = [];   // block id => highest score of a pair touching it
    foreach ($edges as $e) {
        foreach ([$e['a'], $e['b']] as $id) {
            if (isset($blockOf[$id])) { $best[$blockOf[$id]] = max($best[$blockOf[$id]] ?? 0.0, $e['score']); }
        }
    }

    /* A card is left out when its songs are all linked already, or every pair a
       curator would be looking at has been dismissed. */
    $keep = static function (array $card) use ($linkedIn, $dismissed): bool {
        $songs = array_merge(...$card);
        $sets = array_unique(array_map(static fn(string $id) => $linkedIn[$id] ?? 'none:' . $id, $songs));
        if (count($sets) === 1) { return false; }
        $one = count($card) === 1;
        foreach ($card as $i => $members) {
            foreach ($one ? $members : array_merge(...array_slice($card, $i + 1)) as $q) {
                foreach ($members as $p) {
                    if ($p !== $q && !isset($dismissed[duplicateSongPairKey($p, $q)])) { return true; }
                }
            }
        }
        return false;
    };
    /* Songs in order inside a block, blocks in order inside a card, cards best first. */
    $finish = static function (array $lists) use (&$blocks, $best, $keep): array {
        $cards = [];
        foreach ($lists as $ids) {
            $score = 0.0;
            $card = [];
            foreach ($ids as $id) {
                $members = $blocks[$id];
                sort($members, SORT_STRING);
                $card[] = $members;
                $score = max($score, $best[$id] ?? 0.0);
            }
            usort($card, static fn(array $x, array $y): int => strcmp($x[0], $y[0]));
            if ($keep($card)) { $cards[] = [$score, $card]; }
        }
        usort($cards, static fn(array $x, array $y): int => ($y[0] <=> $x[0]) ?: strcmp($x[1][0][0], $y[1][0][0]));
        return array_column($cards, 1);
    };

    $agreeLists = [];
    $checkLists = [];
    foreach ($blocks as $id => $members) {
        if (count($members) >= 2) { $agreeLists[] = [$id]; }
        $checkLists[$root($id)][] = $id;
    }
    $checkLists = array_filter($checkLists, static fn(array $ids): bool => count($ids) >= 2);

    $differLists = [];
    foreach ($differ as $list) {
        $ids = [];
        foreach ($list as $e) {
            $x = $blockOf[$e['a']];
            $y = $blockOf[$e['b']];
            if ($x !== $y) { $ids[$x] = true; $ids[$y] = true; }
        }
        $ids = array_keys($ids);
        if (count($ids) < 2) { continue; }
        /* Already side by side on one "cannot tell" card: not listed twice. */
        if (count(array_unique(array_map($root, $ids))) === 1) { continue; }
        $differLists[] = $ids;
    }

    return ['agree' => $finish($agreeLists), 'check' => $finish($checkLists), 'differ' => $finish($differLists)];
}

/**
 * The line beside a song on a card, comparing it with the card's first copy.
 *
 * ELI5: say in words what matches and what does not.
 *
 * DETAILED: built from the parts of ihymns_sim_compare()'s result, never by
 * reading its reason sentences (rule #35). Missing words are never "the same"
 * and never "different"; the line says which copy has none. Plain text: the
 * page escapes it.
 *
 * @param array $cmp ihymns_sim_compare() of this song and the first copy.
 */
function duplicateSongLabel(array $cmp, bool $empty, bool $firstEmpty, bool $sameBook): string
{
    $words = (string)$cmp['words'];
    $roles = array_column($cmp['people'], 'role');
    $code = $cmp['identifier'] ? ' They share a code (ISWC, CCLI or ISRC).' : '';
    if ($words === 'different') {
        $alike = $roles;
        if ($cmp['music'] === 'same') { $alike[] = 'tune'; }
        $last = array_pop($alike);
        $head = $cmp['sameTitle'] ? ['same title'] : [];
        if ($last !== null) { $head[] = 'same ' . ($alike === [] ? $last : implode(', ', $alike) . ' and ' . $last); }
        $line = ucfirst(implode(', ', array_merge($head, ['different words']))) . '.' . $code;
    } else {
        $part = $cmp['wordsWhy'] === 'partial' ? ', though one copy holds only part of the other' : '';
        if ($words === 'same') {
            $line = "Same words{$part}.";
        } elseif ($words === 'altered') {
            $line = "Some of the words are the same{$part}.";
        } elseif ($words === 'translation') {
            $line = 'One is a translation of the other.';
        } else {
            $line = ($cmp['sameTitle'] ? 'Same title. ' : '') . match (true) {
                $empty && $firstEmpty => 'Neither copy has words, so they could not be compared.',
                $empty => 'This copy has no words, so they could not be compared.',
                $firstEmpty => 'The first copy has no words, so they could not be compared.',
                $cmp['wordsWhy'] === 'too_short' => 'Too few words to compare.',
                default => 'The words overlap only partly, so it is not clear whether they are the same.',
            };
        }
        foreach ($cmp['people'] as $p) { $line .= " Same {$p['role']} ({$p['name']})."; }
        if ($cmp['music'] !== 'unknown') { $line .= $cmp['music'] === 'same' ? ' Same tune.' : ' Different tune.'; }
        $line .= $code;
    }
    return $line . ($sameBook ? ' Both are in this songbook.' : '');
}
