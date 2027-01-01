<?php

declare(strict_types=1);

/**
 * org_export_defaults.php — a church's export defaults (#2486, D-197)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a church can say what goes in ProPresenter's Album box for its members,
 * and how many lines go on each slide. This checks what was sent, saves it and
 * reads it back.
 *
 * The only reader and writer of `tblOrganisations.ExportDefaultsJson`
 * ({"pp7Album":{"on":true,"parts":[...]},"linesPerSlide":{"lines":2,"leftover":"join"}};
 * the lines half is #2569). It does NOT decide who may save:
 * each caller checks userCanActOnOrg() first. A value is refused whole, never
 * tidied, so what is stored is what the church chose. The tags and limits are
 * the twins of manage/editor/pp7-album-text.js
 * (tests/php/test-pp7-album-validate.php holds them together).
 */

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    http_response_code(403);
    exit;
}

const ORG_EXPORT_PP7_TAGS = [
    'songbook.name', 'songbook.abbr', 'song.number', 'songbook.publisher', 'songbook.year',
    'song.title', 'song.subtitle', 'song.tune', 'song.metre', 'song.key',
    'song.firstPublished', 'song.copyrightYears', 'song.copyrightHolder', 'song.ccli', 'song.id',
];

const ORG_EXPORT_PP7_LIMITS = ['parts' => 12, 'affix' => 12, 'text' => 60, 'bytes' => 4096];

/* The twins of LIMITS.max and LEFTOVERS in manage/editor/slide-lines.js. */
const ORG_EXPORT_LINES_MAX = 20;
const ORG_EXPORT_LEFTOVERS = ['strict', 'even', 'join'];

/** Is the column there? (The database change is run by hand.) */
function orgExportDefaultsReady(\mysqli $db): bool
{
    $res = $db->query("SHOW COLUMNS FROM `tblOrganisations` LIKE 'ExportDefaultsJson'");
    return $res !== false && $res->num_rows > 0;
}

/** A short piece of text with no control characters. */
function orgExportDefaultsText(mixed $value, int $max): bool
{
    return is_string($value)
        && mb_check_encoding($value, 'UTF-8')
        && preg_match('/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{2028}\x{2029}]/u', $value) === 0
        && mb_strlen($value, 'UTF-8') <= $max;
}

/**
 * A church's Album default made safe to store, or null when anything in it is
 * unknown or over a limit.
 *
 * @return array{on: false}|array{on: true, parts: list<array<string,string>>}|null
 */
function orgExportDefaultsCheckPp7Album(mixed $value): ?array
{
    if (!is_array($value) || !is_bool($value['on'] ?? null) || array_diff(array_keys($value), ['on', 'parts'])) {
        return null;
    }
    if ($value['on'] === false) {
        return ['on' => false];
    }
    $parts = $value['parts'] ?? null;
    if (!is_array($parts) || !array_is_list($parts) || $parts === [] || count($parts) > ORG_EXPORT_PP7_LIMITS['parts']) {
        return null;
    }
    $out = [];
    foreach ($parts as $part) {
        if (!is_array($part) || array_diff(array_keys($part), ['k', 'join', 'before', 'after', 'v'])) {
            return null;
        }
        $key = $part['k'] ?? null;
        if (!is_string($key) || ($key !== 'text' && !in_array($key, ORG_EXPORT_PP7_TAGS, true))) {
            return null;
        }
        $copy = ['k' => $key];
        foreach (['join', 'before', 'after'] as $affix) {
            $text = $part[$affix] ?? '';
            if (!orgExportDefaultsText($text, ORG_EXPORT_PP7_LIMITS['affix'])) {
                return null;
            }
            if ($text !== '') {
                $copy[$affix] = $text;
            }
        }
        if ($key === 'text') {
            $words = $part['v'] ?? '';
            if (!orgExportDefaultsText($words, ORG_EXPORT_PP7_LIMITS['text']) || $words === '') {
                return null;
            }
            $copy['v'] = $words;
        } elseif (isset($part['v'])) {
            return null;
        }
        $out[] = $copy;
    }
    $clean = ['on' => true, 'parts' => $out];
    return strlen((string)json_encode($clean, JSON_UNESCAPED_UNICODE)) <= ORG_EXPORT_PP7_LIMITS['bytes'] ? $clean : null;
}

/** Every export default the church has stored; anything unreadable is none. */
function orgExportDefaultsStored(\mysqli $db, int $orgId): array
{
    $stmt = $db->prepare('SELECT `ExportDefaultsJson` FROM `tblOrganisations` WHERE `Id` = ?');
    $stmt->bind_param('i', $orgId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    $all = json_decode((string)($row[0] ?? ''), true);
    return is_array($all) ? $all : [];
}

/** The church's Album default, checked again on the way out, or null for none. */
function orgExportDefaultsPp7Album(\mysqli $db, int $orgId): ?array
{
    return orgExportDefaultsCheckPp7Album(orgExportDefaultsStored($db, $orgId)['pp7Album'] ?? null);
}

/**
 * A church's lines-per-slide default made safe to store, or null when anything
 * in it is unknown or out of range. 0 is the whole section. `leftover` is kept
 * only when it says something: not the default, and 2 lines or more (D-241).
 *
 * @return array{lines: int, leftover?: string}|null
 */
function orgExportDefaultsCheckLinesPerSlide(mixed $value): ?array
{
    if (!is_array($value) || array_diff(array_keys($value), ['lines', 'leftover'])) {
        return null;
    }
    $lines = $value['lines'] ?? null;
    if (!is_int($lines) || $lines < 0 || $lines > ORG_EXPORT_LINES_MAX) {
        return null;
    }
    $leftover = array_key_exists('leftover', $value) ? $value['leftover'] : 'strict';
    if (!in_array($leftover, ORG_EXPORT_LEFTOVERS, true)) {
        return null;
    }
    return $lines >= 2 && $leftover !== 'strict' ? ['lines' => $lines, 'leftover' => $leftover] : ['lines' => $lines];
}

/** The church's lines-per-slide default, checked again on the way out, or null for none. */
function orgExportDefaultsLinesPerSlide(\mysqli $db, int $orgId): ?array
{
    return orgExportDefaultsCheckLinesPerSlide(orgExportDefaultsStored($db, $orgId)['linesPerSlide'] ?? null);
}

/**
 * Save (or, with null, remove) the named export defaults and leave the others
 * as they are. Read and written under one lock, so two settings saved at the
 * same moment cannot wipe each other. The caller has already checked the person
 * may act on this church, passes only values from the Check functions above,
 * and is not inside a transaction of its own.
 *
 * @param array{pp7Album?: array|null, linesPerSlide?: array|null} $changes
 */
function orgExportDefaultsSave(\mysqli $db, int $orgId, array $changes): void
{
    $db->begin_transaction();
    try {
        $stmt = $db->prepare('SELECT `ExportDefaultsJson` FROM `tblOrganisations` WHERE `Id` = ? FOR UPDATE');
        $stmt->bind_param('i', $orgId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        $all = json_decode((string)($row[0] ?? ''), true);
        $all = is_array($all) ? $all : [];
        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($all[$key]);
            } else {
                $all[$key] = $value;
            }
        }
        $json = $all === [] ? null : json_encode($all, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $stmt = $db->prepare('UPDATE `tblOrganisations` SET `ExportDefaultsJson` = ? WHERE `Id` = ?');
        $stmt->bind_param('si', $json, $orgId);
        $stmt->execute();
        $stmt->close();
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollback();
        throw $e;
    }
}
