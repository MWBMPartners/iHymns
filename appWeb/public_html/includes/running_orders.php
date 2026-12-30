<?php

declare(strict_types=1);

/**
 * iHymns — running orders move with their sections (#2489, #1766)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a running order says "play section 0, then 2". When sections are
 * deleted, moved or replaced, the numbers have to move with them, or different
 * words are played.
 *
 * DETAILED: the ONE place that does this, for the song editor (api2.php) and the
 * lyrics review list. Positions are counted the way readers count them
 * (lyricLinesAssembleComponents()): a section with no lines has no number.
 * A section is followed by its `id` in the two lists given (rule #51: by
 * identity, never by place); the caller puts the old id on each new section it
 * knows to be the same one. Call inside the caller's transaction.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'arrangement.php';

/** ELI5: the sections readers count: those with at least one line. */
function runningOrderSections(array $sections): array
{
    return array_values(array_filter($sections, static fn($s): bool => is_array($s) && !empty($s['lines'])));
}

/**
 * ELI5: work out what each stored running order should become. Writes nothing.
 *
 * @param list<array<string,mixed>> $before the song's sections before the change
 * @param list<array<string,mixed>> $after the sections that replace them
 * @param string $gone what to do when an order uses a section that is not there any more:
 *   'remove' takes those entries out (deleting a section); 'clear' empties that whole order,
 *   because what should be played instead cannot be known.
 * @param array<int,int> $sameWords old section id => surviving section id with the very same words
 * @return array{main:?array{order:?string,lost:bool,was:string},
 *   named:array<int,array{order:string,lost:bool,was:string,name:string}>, unlisted:int}
 *   Only orders that change are listed. `unlisted` counts new sections no surviving order plays.
 */
function runningOrdersPlan(\mysqli $db, string $songId, array $before, array $after, string $gone, array $sameWords = []): array
{
    $plan = ['main' => null, 'named' => [], 'unlisted' => 0];
    $oldIds = array_map(static fn(array $s): int => (int)($s['id'] ?? 0), runningOrderSections($before));
    $newAt = [];
    $new = runningOrderSections($after);
    foreach ($new as $position => $section) {
        if (!empty($section['id'])) { $newAt[(int)$section['id']] = $position; }
    }
    $added = 0;
    foreach ($new as $section) {
        if (empty($section['id']) || !in_array((int)$section['id'], $oldIds, true)) { $added++; }
    }
    foreach ($sameWords as $old => $kept) {
        if (isset($newAt[$kept])) { $newAt[$old] = $newAt[$kept]; }
    }
    /* The same sections in the same places, or more added after them: every number still fits. */
    $unmoved = true;
    foreach ($oldIds as $position => $id) {
        if (($newAt[$id] ?? null) !== $position) { $unmoved = false; break; }
    }
    if ($unmoved && $added === 0) { return $plan; }

    $surviving = 0;
    /* What to write for one stored order, or null to leave it alone. */
    $change = static function (mixed $json) use ($oldIds, $newAt, $gone, $unmoved, &$surviving): ?array {
        $order = json_decode((string)$json, true);
        if (!is_array($order) || $order === []) { return null; }
        if ($unmoved) { $surviving++; return null; }
        $out = [];
        $lost = false;
        foreach ($order as $position) {
            /* A number past the end plays nothing, so dropping it changes nothing. */
            $id = is_int($position) || (is_string($position) && ctype_digit($position)) ? ($oldIds[(int)$position] ?? null) : null;
            if ($id === null) { continue; }
            if (!isset($newAt[$id])) { $lost = true; continue; }
            $out[] = $newAt[$id];
        }
        if ($lost && $gone === 'clear') { $out = []; }
        if ($out !== []) { $surviving++; }
        if ($out === $order) { return null; }
        return ['order' => $out === [] ? null : json_encode($out), 'lost' => $lost, 'was' => (string)$json];
    };

    if (arrangementColumnExists($db)) {
        $plan['main'] = $change(runningOrderMainJson($db, $songId));
    }
    $table = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongArrangements'")->fetch_row();
    if ($table !== null) {
        $s = $db->prepare('SELECT `Id`, `Name`, `ComponentOrderJson` FROM `tblSongArrangements` WHERE `SongId` = ? ORDER BY `Id` FOR UPDATE');
        $s->bind_param('s', $songId);
        $s->execute();
        foreach ($s->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $to = $change($row['ComponentOrderJson']);
            if ($to === null) { continue; }
            /* The column cannot be empty, and deleting the row would lose its name and key: an empty list. */
            $plan['named'][(int)$row['Id']] = ['order' => $to['order'] ?? '[]', 'name' => (string)$row['Name']] + $to;
        }
        $s->close();
    }
    if ($surviving > 0) { $plan['unlisted'] = $added; }
    return $plan;
}

/** ELI5: the song's main running order as stored, or null. */
function runningOrderMainJson(\mysqli $db, string $songId): ?string
{
    /* @disabled-visible: staff edit or review; the book may still be hidden.
       @deleted-visible: a staff write by direct id; the caller has checked the song.
       @pd-scope-exempt: staff only (editor and review), never shown to readers. */
    $s = $db->prepare('SELECT `ArrangementJson` FROM `tblSongs` WHERE `SongId` = ?');
    $s->bind_param('s', $songId);
    $s->execute();
    $json = $s->get_result()->fetch_row()[0] ?? null;
    $s->close();
    return $json === null || $json === '' ? null : (string)$json;
}

/** ELI5: write what runningOrdersPlan() worked out. */
function runningOrdersWrite(\mysqli $db, string $songId, array $plan): void
{
    if ($plan['main'] !== null) {
        $order = $plan['main']['order'];
        $s = $db->prepare('UPDATE `tblSongs` SET `ArrangementJson` = ? WHERE `SongId` = ?');
        $s->bind_param('ss', $order, $songId);
        $s->execute();
        $s->close();
    }
    foreach ($plan['named'] as $id => $row) {
        $order = $row['order'];
        $s = $db->prepare('UPDATE `tblSongArrangements` SET `ComponentOrderJson` = CONVERT(? USING utf8mb4) WHERE `Id` = ?');
        $s->bind_param('si', $order, $id);
        $s->execute();
        $s->close();
    }
}

/** ELI5: the old values of every order that changed, for the activity log. */
function runningOrdersWas(array $plan): array
{
    $was = [];
    if ($plan['main'] !== null) { $was['main'] = $plan['main']['was']; }
    foreach ($plan['named'] as $row) { $was['named'][$row['name']] = $row['was']; }
    return $was;
}

/** ELI5: what to tell the person when orders were emptied, or null when none were. */
function runningOrdersClearedNote(array $plan): ?string
{
    $parts = [];
    if ($plan['main']['lost'] ?? false) { $parts[] = 'the running order was cleared'; }
    $names = array_column(array_filter($plan['named'], static fn(array $r): bool => $r['lost']), 'name');
    if ($names !== []) { $parts[] = 'these named running orders were emptied: ' . implode(', ', $names); }
    return $parts === [] ? null
        : 'Some sections could not be matched to the new ones, so ' . implode(', and ', $parts) . '. Please set them again.';
}
