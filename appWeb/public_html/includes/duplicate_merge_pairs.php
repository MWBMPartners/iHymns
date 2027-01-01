<?php

declare(strict_types=1);

/**
 * iHymns — which line and section of one copy is which of the other (#2508, D-238)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: two copies of a song are merged and something was attached to a line of one
 * of them (a note, a Bible reference). To move the note onto the other copy's line we
 * must be certain which line is the same one. Where we are not certain, we say so and
 * carry nothing.
 *
 * DETAILED: pure functions, no database. A version is one entry of
 * duplicateMergeVersions(): `rows` in stored order, each `{id, section, text}`.
 * Two levels of certainty:
 *   exact  both copies hold exactly the same lines in the same sections, so lines and
 *          sections pair one to one;
 *   twin   not exact, but a non-blank line whose stored text is byte-identical and
 *          occurs once in each copy is the same line, and a section whose whole list
 *          of lines does so is the same section;
 *   none   nothing pairs.
 * Nothing is ever paired by likeness, by counting, or by a normalised form of the
 * words (rule #51): a wrong pair puts a note on the wrong words and looks correct.
 *
 * @see duplicate_merge_words.php  duplicateMergeVersions() / duplicateMergeShape()
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'duplicate_merge_words.php';   /* duplicateMergeShape() */

/**
 * @param array<string,mixed> $kept a version of the kept song
 * @param array<string,mixed> $gone the version of the other song with the same Source
 * @param list<int> $keptSections the ids of the kept song's sections
 * @return array{kind:string, lines:array<int,int>, sections:array<int,int>} `lines` and
 *         `sections` map the other copy's id to the kept copy's.
 */
function duplicateMergePairs(array $kept, array $gone, array $keptSections): array
{
    $none = ['kind' => 'none', 'lines' => [], 'sections' => []];
    if ($kept['rows'] === [] || $gone['rows'] === []) { return $none; }

    $blank = static fn(array $r): bool => trim((string)$r['text']) === '';
    $exact = duplicateMergeShape($kept) === duplicateMergeShape($gone)
        && array_filter($kept['rows'], $blank) === []
        && array_diff(array_column($kept['rows'], 'section'), $keptSections) === [];
    if ($exact) {
        $lines = [];
        $sections = [];
        foreach ($gone['rows'] as $i => $r) {
            $lines[(int)$r['id']] = (int)$kept['rows'][$i]['id'];
            $sections[(int)$r['section']] = (int)$kept['rows'][$i]['section'];
        }
        return ['kind' => 'exact', 'lines' => $lines, 'sections' => $sections];
    }

    /* Stored text (or a section's whole list of lines) => its one id, or null when repeated. */
    $once = static function (array $pairs): array {
        $out = [];
        foreach ($pairs as [$key, $id]) { $out[$key] = array_key_exists($key, $out) ? null : $id; }
        return $out;
    };
    $lineKeys = static fn(array $v): array => $once(array_map(
        static fn(array $r): array => [(string)$r['text'], (int)$r['id']],
        array_values(array_filter($v['rows'], static fn(array $r): bool => trim((string)$r['text']) !== ''))
    ));
    $sectionKeys = static function (array $v) use ($once): array {
        $bySection = [];
        foreach ($v['rows'] as $r) { $bySection[(int)$r['section']][] = (string)$r['text']; }
        $pairs = [];
        foreach ($bySection as $id => $texts) {
            if ($id > 0 && array_filter($texts, static fn(string $t): bool => trim($t) !== '') !== []) {
                $pairs[] = [json_encode($texts, JSON_THROW_ON_ERROR), $id];   /* never one key for two */
            }
        }
        return $once($pairs);
    };
    $match = static function (array $keptMap, array $goneMap): array {
        $out = [];
        foreach ($goneMap as $key => $id) {
            if ($id !== null && isset($keptMap[$key])) { $out[$id] = $keptMap[$key]; }
        }
        return $out;
    };
    $lines = $match($lineKeys($kept), $lineKeys($gone));
    $sections = array_filter($match($sectionKeys($kept), $sectionKeys($gone)),
        static fn(int $id): bool => in_array($id, $keptSections, true));
    if ($lines === [] && $sections === []) { return $none; }
    return ['kind' => 'twin', 'lines' => $lines, 'sections' => $sections];
}
