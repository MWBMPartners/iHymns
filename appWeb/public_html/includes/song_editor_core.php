<?php

declare(strict_types=1);

/**
 * iHymns — the single writers for one song (#2441, plan step 2)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the code that saves a song's safety copy, puts a copy back, and writes
 * its tune, copyright holder and people lives here, so any page can use it.
 *
 * DETAILED: these functions were moved, unchanged, out of
 * manage/editor/api2.php, which is an endpoint and cannot be loaded by another
 * page. Their names keep the `ed2_` prefix so no caller changes. There is one
 * copy of each write: add behaviour here, never in a second place (CLAUDE.md
 * rules 20, 22). The only addition is ed2_creditApply()/ed2_creditRemove(),
 * the SQL that used to sit inside the credit_upsert / credit_delete cases.
 *
 * The caller owns the transaction, the sign-in and permission checks, and any
 * after-commit work (public-domain recompute, tidy-up of musician rows).
 *
 * @link https://www.php.net/manual/en/mysqli.begin-transaction.php
 */

/* @pd-scope-exempt-file: staff song editing (#2280). */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

/* Everything these writers call, so a new caller cannot forget one. */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'db_mysql.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ilyrics_id.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_relocate.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'musician_helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'identifier_normalize.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_external_ids.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'external_link_helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_translations_panel.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'line_enrichment.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'tune_helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'publisher_helpers.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_copyright_holders.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'work_admin.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'arrangement.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_suggest.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_media_flags.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_match_index.php';

/** Credit role -> child table. The only valid roles; anything else 400s. */
const ED2_CREDIT_TABLES = [
    'writers'     => 'tblSongWriters',
    'composers'   => 'tblSongComposers',
    'arrangers'   => 'tblSongArrangers',
    'adaptors'    => 'tblSongAdaptors',
    'translators' => 'tblSongTranslators',
    'artists'     => 'tblSongArtists',
];

/** Editable scalar field -> [column, bind-type]. Allow-list (CLAUDE.md #5): the
 *  column name is the only non-bound SQL fragment and comes from this constant,
 *  never from input. */
const ED2_META_FIELDS = [
    'title'              => ['Title', 's'],
    /* #2544 — the "keep my capitals exactly as typed" tick; needs its database card. */
    'titleAsTyped'       => ['TitleAsTyped', 'i'],
    'number'             => ['Number', 'i'],
    'songbook'           => ['SongbookAbbr', 's'],
    'language'           => ['Language', 's'],
    'copyright'          => ['Copyright', 's'],
    'ccli'               => ['Ccli', 's'],
    'iswc'               => ['Iswc', 's'],
    /* #1741 P5a — isrc predates the P1 batch (#1064: Isrc VARCHAR(15) NULL is
       already on every install), so it needs no existence gate — but it DOES
       get its own coercion branch below (canonicalise + shape-validate +
       #1749 P5d mirror), never the plain trim-or-empty-to-null generic path. */
    'isrc'               => ['Isrc', 's'],
    /* #1741 P5c — 'tuneName' is RETIRED-BY-ALIAS (rule #33): the KEY stays
       here so a stale Service-Worker-cached metadata-tab.js can still send
       it, but metadata_field_update no longer lets it reach the generic
       coercion + UPDATE below — a dedicated branch (mirroring the
       SongbookAbbr branch's shape) delegates to the SAME shared lockstep
       core (ed2_songTuneApply()) song_tune_set uses, so TuneName can never
       again be written without TuneId (the drift this phase retires). */
    'tuneName'           => ['TuneName', 's'],
    /* #1741 P1 — the five identity columns below may not exist on an
       un-migrated install (the "song-identity-fields" migration card);
       metadata_field_update 409s via ed2_songIdentityColsPresent() before
       writing any of them, and ed2_applySongSnapshot() silently skips a
       restore of one that isn't there. Kept in ED2_META_FIELDS unconditionally
       (not behind a runtime check) because the ALLOW-LIST itself is static —
       it is the WRITE that is gated, exactly like every other existence-gated
       column probe in this file (rule #5). */
    'subtitle'           => ['Subtitle', 's'],
    'disambiguation'     => ['Disambiguation', 's'],
    'firstPublishedYear' => ['FirstPublishedYear', 'i'],
    'copyrightYears'     => ['CopyrightYears', 's'],
    'copyrightHolder'    => ['CopyrightHolder', 's'],
    'originCity'         => ['OriginCity', 's'],
    'originCityId'       => ['OriginCityId', 'i'],   // FK to tblPlaces (nullable int, NOT a flag)
    'verified'           => ['Verified', 'i'],
    'lyricsPublicDomain' => ['LyricsPublicDomain', 'i'],
    'musicPublicDomain'  => ['MusicPublicDomain', 'i'],
    'hasAudio'           => ['HasAudio', 'i'],
    'hasSheetMusic'      => ['HasSheetMusic', 'i'],
    /* #1769 P4 — per-song RIGHTS FACTS (the licence a song's lyrics / music are
       covered by). Both columns ship dormant in the P1 gating-facts batch and
       may be absent on an un-migrated install, so — like the identity columns
       above — the KEY stays in this static allow-list while the WRITE is gated
       (ed2_rightsColsPresent() 409, metadata_field_update below). They take a
       DEDICATED validation branch (value must be '' → NULL or a live licence
       key, else 422) rather than the generic string coercion, and land their
       own audit key (admin.song.rights_set). Nothing ENFORCES on them until P6
       — see .claude/gating-p4-design.md. */
    'lyricsRightsLicenceKey' => ['LyricsRightsLicenceKey', 's'],
    'musicRightsLicenceKey'  => ['MusicRightsLicenceKey', 's'],
];

/** The song details that can also be copied between songbooks' copies of a hymn (#2441). Field
 *  name -> column. Each must also be in ED2_META_FIELDS, which gives its type. */
const ED2_SHARED_FIELDS = [
    'firstPublishedYear' => 'FirstPublishedYear',
    'iswc'               => 'Iswc',
    'ccli'               => 'Ccli',
    'copyright'          => 'Copyright',
    'copyrightYears'     => 'CopyrightYears',
    'originCity'         => 'OriginCity',
    'originCityId'       => 'OriginCityId',
];

/**
 * Tidy a typed (or stored) value for one shared detail, or refuse it. Touches no database.
 *
 * ELI5: "1779" becomes the number 1779, an empty box becomes "nothing", and a year like 2101
 * is turned away.
 *
 * @return array{ok:bool, value:mixed, status?:int, error?:string} On refusal `value` holds
 *         what was read, so a caller can name it.
 * @throws \InvalidArgumentException For a field that is not in ED2_SHARED_FIELDS.
 */
function ed2_songSharedFieldClean(string $field, mixed $raw): array {
    if (!isset(ED2_SHARED_FIELDS[$field])) {
        throw new \InvalidArgumentException('Not a shared song detail: ' . $field);
    }
    if ($field === 'firstPublishedYear' || $field === 'originCityId') {
        /* Both are numbers, not ticks; empty or 0 or less means "none". */
        $value = ($raw === null || $raw === '' || (int)$raw <= 0) ? null : (int)$raw;
        /* #1741 P1 — 500 to 2100 (hymns predate 1901, where MySQL's YEAR type starts). */
        if ($field === 'firstPublishedYear' && $value !== null && ($value < 500 || $value > 2100)) {
            return ['ok' => false, 'value' => $value, 'status' => 422, 'error' => 'First published year must be a year between 500 and 2100.'];
        }
        return ['ok' => true, 'value' => $value];
    }
    $value = $raw === null ? '' : trim((string)$raw);
    /* These two columns hold NULL for "none"; the other text columns hold ''. */
    if (($field === 'iswc' || $field === 'originCity') && $value === '') { $value = null; }
    return ['ok' => true, 'value' => $value];
}

/**
 * The ONE write of a shared detail on tblSongs. `$value` is one already tidied by
 * ed2_songSharedFieldClean(). Any other field name is refused, so this can never write the
 * title, number, songbook or a public-domain tick. The caller owns the transaction,
 * permission and history row.
 */
function ed2_songSharedFieldApply(\mysqli $db, string $songId, string $field, mixed $value): void {
    /* One fixed statement each: a column name built at run time could not be told apart from
       a songbook write (test-song-relocate-funnels.php), and these can never be one. */
    $sql = match ($field) {
        'firstPublishedYear' => 'UPDATE `tblSongs` SET `FirstPublishedYear` = ? WHERE `SongId` = ?',
        'iswc'               => 'UPDATE `tblSongs` SET `Iswc` = ? WHERE `SongId` = ?',
        'ccli'               => 'UPDATE `tblSongs` SET `Ccli` = ? WHERE `SongId` = ?',
        'copyright'          => 'UPDATE `tblSongs` SET `Copyright` = ? WHERE `SongId` = ?',
        'copyrightYears'     => 'UPDATE `tblSongs` SET `CopyrightYears` = ? WHERE `SongId` = ?',
        'originCity'         => 'UPDATE `tblSongs` SET `OriginCity` = ? WHERE `SongId` = ?',
        'originCityId'       => 'UPDATE `tblSongs` SET `OriginCityId` = ? WHERE `SongId` = ?',
        default              => throw new \InvalidArgumentException('Not a shared song detail: ' . $field),
    };
    $type = ED2_META_FIELDS[$field][1];
    $u = $db->prepare($sql);
    if ($value === null) { $np = null; $u->bind_param('ss', $np, $songId); }
    else { $u->bind_param($type . 's', $value, $songId); }
    $u->execute();
    $u->close();
}

/**
 * Link a song to its Work from the CCLI and ISWC numbers now stored on it (#1860). Call AFTER
 * the transaction commits: it runs its own, and a failure is logged and swallowed.
 *
 * ELI5: after the numbers are saved, this files the song with other versions of the same work.
 *
 * $before holds the numbers as they were, ['ccli'=>, 'iswc'=>]; without it no Work's
 * number is ever replaced.
 *
 * DETAILED: it reads the stored values back rather than trusting what the caller meant to
 * write (rule #35).
 */
function ed2_songWorkAutolink(\mysqli $db, string $songId, ?array $before = null): ?array {
    /* @deleted-visible: identifier read by direct SongId on an editor write path (#1694);
       a soft-deleted song is still a row the editor writes to. */
    /* @disabled-visible: same reasoning (#1765) — a song in a hidden book is still editable. */
    $s = $db->prepare('SELECT `Ccli`, `Iswc` FROM `tblSongs` WHERE `SongId` = ? LIMIT 1');
    $s->bind_param('s', $songId);
    $s->execute();
    $row = $s->get_result()->fetch_assoc() ?: ['Ccli' => '', 'Iswc' => null];
    $s->close();
    return workAutolinkSafe($db, $songId, (string)($row['Ccli'] ?? ''), (string)($row['Iswc'] ?? ''), true, $before);
}

/** Put one theme on one song. True when it was added; false when the song already had it, or
 *  the song or theme does not exist (INSERT IGNORE passes over those quietly). */
function ed2_songTagAdd(\mysqli $db, string $songId, int $tagId, ?int $userId): bool {
    /* TaggedBy is NULL, never 0, when no person is known, so fk_TagMap_User holds. */
    $s = $db->prepare('INSERT IGNORE INTO `tblSongTagMap` (`SongId`, `TagId`, `TaggedBy`) VALUES (?, ?, ?)');
    $s->bind_param('sii', $songId, $tagId, $userId);
    $s->execute();
    $added = $s->affected_rows > 0;
    $s->close();
    return $added;
}

/** Take one theme off one song. True when it was there. The theme itself stays. */
function ed2_songTagRemove(\mysqli $db, string $songId, int $tagId): bool {
    $s = $db->prepare('DELETE FROM `tblSongTagMap` WHERE `SongId` = ? AND `TagId` = ?');
    $s->bind_param('si', $songId, $tagId);
    $s->execute();
    $removed = $s->affected_rows > 0;
    $s->close();
    return $removed;
}

/** App-maintained NormalizedTitle fold (best-effort; '' if the normalizer
 *  isn't loadable, matching the column's NOT NULL DEFAULT ''). #1908 D6: capped
 *  to the column width — NFKD can EXPAND a title (Hangul decomposes to 2-3
 *  jamo per syllable), so an uncapped write of a long non-Latin title could
 *  exceed VARCHAR(500) and throw under STRICT mysqli. */
function ed2_normalizeTitle(string $t): string {
    static $loaded = null;
    if ($loaded === null) {
        $p = __DIR__ . DIRECTORY_SEPARATOR . 'title_normalize.php';
        $loaded = is_file($p);
        if ($loaded) { require_once $p; }
    }
    $folded = ($loaded && function_exists('ihymns_normalize_title')) ? ihymns_normalize_title($t) : '';
    return mb_substr($folded, 0, 500);
}

/**
 * Per-column present-map for the #1741 P1 tblSongs identity columns — ONE
 * INFORMATION_SCHEMA.COLUMNS query (IN-list of hardcoded constants, rule #5),
 * memoised like ed2_songMediaTableExists() just above. `Isrc` (#1064) is
 * deliberately NOT in this map — it predates the P1 batch and every install
 * already has it; see the dedicated ISRC branch inside metadata_field_update
 * instead of this gate.
 *
 * ELI5: "which of the five new song-identity columns does THIS install
 * actually have yet?" — an install that hasn't run the migration card gets
 * `false` for all five; metadata_field_update uses that to 409 instead of
 * throwing a raw mysqli_sql_exception under STRICT (rule #5's "never treat a
 * query as returning false on error" also cuts the other way: check BEFORE
 * writing to an absent column, don't rely on the throw).
 *
 * @return array<string,bool> e.g. ['Subtitle'=>true, 'Disambiguation'=>false, …]
 * @link .claude/catalogue-1741-P5-plan.md §1.2 item 3
 */
function ed2_songIdentityColsPresent(\mysqli $db): array {
    static $presence = null;
    if ($presence !== null) { return $presence; }
    $cols = ['Subtitle', 'Disambiguation', 'FirstPublishedYear', 'CopyrightYears', 'CopyrightHolder'];
    $presence = array_fill_keys($cols, false);
    try {
        $r = $db->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongs'
                AND COLUMN_NAME IN ('Subtitle','Disambiguation','FirstPublishedYear','CopyrightYears','CopyrightHolder')"
        );
        if ($r) {
            while ($row = $r->fetch_row()) { $presence[$row[0]] = true; }
            $r->close();
        }
    } catch (\Throwable $_e) {
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        /* Degrade to "not migrated" (all false) on any probe failure — the
           safe direction, matching every other existence probe in this file. */
    }
    return $presence;
}

/**
 * Memoised probe: do the per-song RIGHTS-FACT columns exist on this install
 * (#1769 P4 / P1 gating-facts batch)? A dedicated sibling of
 * ed2_songIdentityColsPresent() — same shape, same degrade-to-false-on-failure
 * posture — so metadata_field_update can 409 a rights write (and the restore
 * loop can skip a rights restore) on an un-migrated install rather than throw a
 * raw mysqli_sql_exception under STRICT.
 *
 * @return array<string,bool> column name => present
 */
function ed2_rightsColsPresent(\mysqli $db): array {
    static $presence = null;
    if ($presence !== null) { return $presence; }
    $presence = ['LyricsRightsLicenceKey' => false, 'MusicRightsLicenceKey' => false];
    try {
        $r = $db->query(
            "SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongs'
                AND COLUMN_NAME IN ('LyricsRightsLicenceKey','MusicRightsLicenceKey')"
        );
        if ($r) {
            while ($row = $r->fetch_row()) { $presence[$row[0]] = true; }
            $r->close();
        }
    } catch (\Throwable $_e) {
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        /* Degrade to "not migrated" — the safe direction (rule #9). */
    }
    return $presence;
}

/**
 * The licence each song names for its words and for its music (#2508). Null where it
 * names none, or this install does not have the column. Kept here so the merge can
 * use the two short names: the columns are named only by the rights surfaces
 * (test-gating-pipeline-structure.php).
 *
 * @param list<string> $songIds
 * @return array<string, array{lyrics:?string, music:?string}> by SongId
 */
function ed2_songRightsFacts(\mysqli $db, array $songIds): array {
    if ($songIds === []) { return []; }
    $cols = ed2_rightsColsPresent($db);
    $select = ($cols['LyricsRightsLicenceKey'] ? 'LyricsRightsLicenceKey' : 'NULL') . ' AS lyrics, '
        . ($cols['MusicRightsLicenceKey'] ? 'MusicRightsLicenceKey' : 'NULL') . ' AS music';
    $marks = implode(',', array_fill(0, count($songIds), '?'));
    /* @deleted-visible: a merge reads both songs whatever their state.
       @disabled-visible: the same, whatever their songbook. */
    $st = $db->prepare("SELECT SongId, {$select} FROM tblSongs WHERE SongId IN ({$marks})");
    $st->bind_param(str_repeat('s', count($songIds)), ...$songIds);
    $st->execute();
    $out = [];
    foreach ($st->get_result()->fetch_all(MYSQLI_ASSOC) as $r) {
        $out[(string)$r['SongId']] = ['lyrics' => $r['lyrics'], 'music' => $r['music']];
    }
    $st->close();
    return $out;
}

/**
 * Give a song the licence its words or music need (#2508). For the merge, on the curator's
 * yes; the key is checked again here, and the log is written by ed2_songRightsFactLog()
 * after the merge is committed.
 *
 * @throws \RuntimeException when the key is not a licence type, or $part is unknown.
 */
function ed2_songRightsFactApply(\mysqli $db, string $songId, string $part, string $key): void {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'licence_registry.php';
    /* One fixed statement each, as in ed2_songSharedFieldApply(). */
    $sql = match ($part) {
        'lyrics' => 'UPDATE `tblSongs` SET `LyricsRightsLicenceKey` = ? WHERE `SongId` = ?',
        'music'  => 'UPDATE `tblSongs` SET `MusicRightsLicenceKey` = ? WHERE `SongId` = ?',
        default  => throw new \RuntimeException('Not a part of a song: ' . $part),
    };
    if (!in_array($key, licenceTypeKeys($db), true)) {
        throw new \RuntimeException('Not a licence type any more: ' . $key);
    }
    $u = $db->prepare($sql);
    $u->bind_param('ss', $key, $songId);
    $u->execute();
    $u->close();
}

/** The same log line the editor writes when a curator sets a licence (admin.song.rights_set). */
function ed2_songRightsFactLog(string $songId, string $part, string $key, ?int $userId): void {
    if (!function_exists('logActivity')) { return; }
    $part = $part === 'music' ? 'music' : 'lyrics';
    logActivity('admin.song.rights_set', 'song', $songId, [
        'field'  => $part . 'RightsLicenceKey',
        'column' => ucfirst($part) . 'RightsLicenceKey',
        'from'   => null,
        'to'     => $key,
    ], 'success', $userId);
}

/**
 * Memoised probe: does `tblSongs.TuneId` exist on this install (#1090 tune-
 * registry migration)? A dedicated, SELF-CONTAINED probe — rather than
 * reaching for `includes/places.php`'s generic `placeColumnExists()` — so
 * this file doesn't pull that include in at module scope just for one
 * column (same reasoning as `ed2_songIdentityColsPresent()` just above, P5
 * plan §1.3 item 3). `save_song_core.php` already loads places.php for its
 * own OriginCityId gate, so IT reuses `placeColumnExists()` for its own
 * TuneId lockstep block (P5c §3.4) instead of duplicating this probe.
 *
 * ELI5: "does this install have the TuneId column yet?" — an install that
 * hasn't run the #1090 tune-registry migration card gets `false`, and every
 * tune write in this file then degrades to a TuneName-only UPDATE (the same
 * asymmetry `manage/works.php`'s lockstep block documents: TuneName-only is
 * safe ONLY because there is then no TuneId column left to strand).
 *
 * @link .claude/catalogue-1741-P5-plan.md §3.2 / §3.3
 */
function ed2_tuneIdColumnExists(\mysqli $db): bool {
    static $exists = null;
    if ($exists !== null) { return $exists; }
    try {
        $r = $db->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongs' AND COLUMN_NAME = 'TuneId' LIMIT 1"
        );
        $exists = $r && $r->fetch_row() !== null;
        if ($r) { $r->close(); }
    } catch (\Throwable $_e) {
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        $exists = false;
    }
    return $exists;
}

/**
 * Memoised probe: does `tblWorks` exist at all (#1860 Phase 3)? Deliberately
 * NOT `workAdminReady()` (which also requires `tblWorks.Ccli` + `tblWorkSongs`
 * and answers a different question — "is the WRITE core usable") — a
 * pre-works-identity install still has plain `tblWorks` with `Iswc` only, and
 * `work_search` should keep returning ISWC-based results on such an install
 * rather than degrading to `tableMissing`. Same `static`-memoised idiom as
 * `ed2_tuneAliasesTableExists()` immediately above.
 */
function ed2_worksTableExists(\mysqli $db): bool {
    static $exists = null;
    if ($exists !== null) { return $exists; }
    try {
        $r = $db->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblWorks' LIMIT 1"
        );
        $exists = $r && $r->fetch_row() !== null;
        if ($r) { $r->close(); }
    } catch (\Throwable $_e) {
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        $exists = false;
    }
    return $exists;
}

/**
 * The ONE tblSongs tune write: TuneName + TuneId in lockstep (#1741 P5c,
 * parent plan §3B). Consumes `tuneFindOrCreateByName()` (P4b, rule #22 —
 * never a second lookup fork). `case 'song_tune_set'`, the `TuneName` alias
 * branch inside `metadata_field_update`, AND `ed2_applySongSnapshot()`'s
 * revision-restore all delegate here, so there is exactly ONE place in this
 * editor a song's tune can be written from — mirroring `manage/works.php`'s
 * :307-313 Work-side lockstep.
 *
 * ELI5: a curator types (or picks) a tune name; this function finds or
 * creates that tune's registry row and writes BOTH the display name and
 * the registry link onto the song in one go, so the two columns can never
 * fall out of sync the way a bare `UPDATE ... SET TuneName = ?` would let
 * them (tune.php's page would then link the WRONG tune, or none at all).
 *
 * DETAILED: empty/whitespace `$rawName` clears both columns — a legal "no
 * tune set", not an error. A non-empty name is capped to 120 chars
 * (`tblSongs.TuneName` is VARCHAR(120), schema.sql:280 — the SAME cap
 * `tuneFindOrCreateByName()` applies internally, tune_helpers.php:185, so
 * this is belt-and-braces rather than load-bearing). When `tblSongs.TuneId`
 * doesn't exist yet (pre-#1090 install), the write degrades to a
 * TuneName-only UPDATE — safe ONLY because there is then no id column to
 * strand (the works.php asymmetry, P4 plan §2.5's last row). On a resolved
 * id, one extra bound SELECT fetches the tune's Slug + MeterCode so the
 * caller can update its meter affordance without a second round-trip.
 *
 * @param \mysqli $db
 * @param string  $songId
 * @param string  $rawName Curator-typed or picked tune name, any whitespace.
 * @param ?int    $knownId #2441 - null (the editor): find or create the record by name.
 *                         Above 0: link that record, if it still exists. 0: keep the name
 *                         only, linked to no record (undo puts back exactly what was there).
 * @return array{tuneId:?int, tuneName:?string, slug:?string, meterCode:?string}
 * @link .claude/catalogue-1741-P5-plan.md §3.3
 * @link appWeb/public_html/manage/works.php:307-313 the sibling Work-side lockstep this mirrors
 */
function ed2_songTuneApply(\mysqli $db, string $songId, string $rawName, ?int $knownId = null): array {
    $name = trim($rawName);
    if ($name !== '') { $name = mb_substr($name, 0, 120); }
    $tuneName = $name === '' ? null : $name;
    if ($name === '' || $knownId === 0) {
        $tuneId = null;
    } elseif ($knownId !== null) {
        $k = $db->prepare('SELECT `Id` FROM `tblTunes` WHERE `Id` = ? LIMIT 1');
        $k->bind_param('i', $knownId);
        $k->execute();
        $tuneId = $k->get_result()->fetch_row() !== null ? $knownId : null;
        $k->close();
    } else {
        $tuneId = tuneFindOrCreateByName($db, $name);
    }

    if (ed2_tuneIdColumnExists($db)) {
        $u = $db->prepare('UPDATE tblSongs SET TuneName = ?, TuneId = ? WHERE SongId = ?');
        $u->bind_param('sis', $tuneName, $tuneId, $songId);
        $u->execute();
        $u->close();
    } else {
        $u = $db->prepare('UPDATE tblSongs SET TuneName = ? WHERE SongId = ?');
        $u->bind_param('ss', $tuneName, $songId);
        $u->execute();
        $u->close();
    }

    $slug = null;
    $meterCode = null;
    if ($tuneId !== null) {
        $s = $db->prepare('SELECT Slug, MeterCode FROM tblTunes WHERE Id = ? LIMIT 1');
        $s->bind_param('i', $tuneId);
        $s->execute();
        $row = $s->get_result()->fetch_assoc();
        $s->close();
        if ($row) {
            $slug      = (string)$row['Slug'];
            $meterCode = $row['MeterCode'] !== null ? (string)$row['MeterCode'] : null;
        }
    }

    return ['tuneId' => $tuneId, 'tuneName' => $tuneName, 'slug' => $slug, 'meterCode' => $meterCode];
}

/**
 * Memoised probe: does `tblSongs.CopyrightHolderId` exist on this install
 * (#1864's dormant column, activated by #1862)? Same shape as
 * `ed2_tuneIdColumnExists()` just above — a dedicated, self-contained probe
 * rather than reaching into publisher_helpers.php for a generic one, since
 * that file's own probes are about `tblPublishers` existing, not this
 * specific `tblSongs` column.
 */
function ed2_copyrightHolderIdColPresent(\mysqli $db): bool {
    static $exists = null;
    if ($exists !== null) { return $exists; }
    try {
        $r = $db->query(
            "SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongs' AND COLUMN_NAME = 'CopyrightHolderId' LIMIT 1"
        );
        $exists = $r && $r->fetch_row() !== null;
        if ($r) { $r->close(); }
    } catch (\Throwable $_e) {
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }   /* #2137 review round 7: never swallow an error that has ended the transaction */
        $exists = false;
    }
    return $exists;
}

/**
 * The ONE tblSongs copyright-holder write: CopyrightHolder + CopyrightHolderId
 * in lockstep (#1862, activating the #1864 dormant column). Mirrors
 * `ed2_songTuneApply()` immediately above — same shape, same reasoning:
 * `case 'song_copyright_holder_set'` and the `CopyrightHolder` alias branch
 * inside `metadata_field_update` both delegate here, so there is exactly ONE
 * place in this editor a song's copyright holder can be written from.
 *
 * ELI5: a curator types (or picks) a publisher name; this finds or creates
 * that publisher's registry row and writes BOTH the display name and the
 * registry link onto the song in one go — the same TuneName/TuneId shape,
 * applied to publishers.
 *
 * #1900 WAVE 4 C8 — SINGLE-WRITER UNIFICATION (A.7). On a MIGRATED install
 * (`tblSongCopyrightHolders` exists), this function no longer writes
 * `tblSongs.CopyrightHolder`/`CopyrightHolderId` itself — it hands the ONE
 * curator-typed/picked name off to the multi-holder core
 * (`songCopyrightHoldersReplace()`, includes/song_copyright_holders.php) as a
 * single-row list `[{name, publisherId, role:'holder'}]` (or `[]` to clear).
 * That core is now the SOLE writer of the denorm pair — it re-syncs
 * `CopyrightHolder`/`CopyrightHolderId` to the FIRST-listed holder (rule #37)
 * after every write, single-pick or multi-pick, so the two UI surfaces
 * (this function's single text field, and metadata-tab.js's chip list
 * calling `song_copyright_holders_set` directly) can never disagree about
 * what the denorm mirror should hold. `$ownTransaction=false` is passed
 * because EVERY caller of this function already holds an open transaction
 * (+ its own `ed2_touchRevision()` snapshot) — the core borrows it and
 * RE-THROWS on a write failure, so this function's own caller's `catch` rolls
 * back the whole unit (see `songCopyrightHoldersReplace()`'s doc-block).
 *
 * On an UN-MIGRATED install (no `tblSongCopyrightHolders` yet), this keeps
 * the pre-#1900 behaviour byte-for-byte: a direct `tblSongs` UPDATE, so a
 * single-holder save never regresses on an install that has run the #1864
 * `CopyrightHolderId` column migration but not yet the #1900
 * `tblSongCopyrightHolders` one.
 *
 * DETAILED: empty/whitespace `$rawName` clears BOTH columns — a legal "no
 * holder set", not an error (`CopyrightHolder` is `NOT NULL DEFAULT ''`, so
 * it's set to `''`, never left NULL). A non-empty name is capped to 255
 * chars (`tblSongs.CopyrightHolder` is VARCHAR(255) — the same cap
 * `publisherResolvePickedOrCreate()`/`publisherFindOrCreateByName()` apply
 * internally, belt-and-braces). `$claimedId` is TRUSTED-BUT-VERIFIED —
 * `publisherResolvePickedOrCreate()` on the un-migrated path, or the core's
 * own equivalent resolution on the migrated path — never a raw
 * client-supplied id written unverified (rule #43's find-or-create
 * contract). When `tblSongs.CopyrightHolderId` doesn't exist yet (pre-#1864
 * install), the un-migrated branch degrades to a CopyrightHolder-only
 * UPDATE — safe ONLY because there is then no id column to strand (the
 * works.php / ed2_songTuneApply() asymmetry, restated for publishers).
 *
 * @param \mysqli  $db
 * @param string   $songId
 * @param string   $rawName   Curator-typed or picked holder name, any whitespace.
 * @param ?int     $claimedId The picker's claimed `tblPublishers.Id`, or null
 *                            when nothing was picked (free-typed / cleared).
 * @param ?int     $userId    The signed-in curator (`$ed2UserId`) — threaded
 *                            through to `songCopyrightHoldersReplace()`'s own
 *                            reserved `$userId` param (rule #44 — not read by
 *                            anything yet, but this call site is where a
 *                            future audit-log wiring would need it, so the
 *                            plumbing goes in now rather than as a second
 *                            signature change later).
 * @return array{holderName: string, publisherId: ?int}
 * @link appWeb/public_html/includes/publisher_helpers.php        publisherResolvePickedOrCreate() (un-migrated path)
 * @link appWeb/public_html/includes/song_copyright_holders.php   songCopyrightHoldersReplace() (migrated path, THE single writer)
 * @link appWeb/public_html/manage/works.php:294-360               the sibling Work-side lockstep this mirrors
 */
function ed2_songCopyrightHolderApply(\mysqli $db, string $songId, string $rawName, ?int $claimedId, ?int $userId = null): array {
    $name = trim($rawName);
    if ($name !== '') { $name = mb_substr($name, 0, 255); }

    /* MIGRATED install — the #1900 multi-holder core is the ONE denorm
       writer (A.7). A single-holder set collapses to exactly this one row
       (or an empty list, to clear); the core resolves + re-syncs the denorm
       from its OWN read-back, so we must not also write CopyrightHolder/
       CopyrightHolderId here — that would be a second writer, the exact
       drift rule #37 exists to forbid. */
    if (function_exists('songCopyrightHoldersTableExists') && songCopyrightHoldersTableExists($db)) {
        $rows  = $name === '' ? [] : [['name' => $name, 'publisherId' => $claimedId, 'role' => 'holder']];
        $res   = songCopyrightHoldersReplace($db, $songId, $rows, $userId, false);
        $first = $res['holders'][0] ?? null;
        return [
            'holderName'  => (string)($first['name'] ?? ''),
            'publisherId' => $first['publisherId'] ?? null,
        ];
    }

    /* UN-MIGRATED install — the pre-#1900 direct denorm UPDATE, unchanged. */
    if (ed2_copyrightHolderIdColPresent($db)) {
        $publisherId = $name === '' ? null : publisherResolvePickedOrCreate($db, $name, $claimedId);
        $u = $db->prepare('UPDATE tblSongs SET CopyrightHolder = ?, CopyrightHolderId = ? WHERE SongId = ?');
        $u->bind_param('sis', $name, $publisherId, $songId);
        $u->execute();
        $u->close();
    } else {
        $publisherId = null;
        $u = $db->prepare('UPDATE tblSongs SET CopyrightHolder = ? WHERE SongId = ?');
        $u->bind_param('ss', $name, $songId);
        $u->execute();
        $u->close();
    }

    return ['holderName' => $name, 'publisherId' => $publisherId];
}

/** True if the SongId exists. */
function ed2_songExists(\mysqli $db, string $songId): bool {
    /* @deleted-visible: write-path existence check (#1694) — "does the row
       exist?" is an FK/identity question; a soft-deleted row exists, and a
       write into it is harmless and restore-preserving. */
    /* @disabled-visible: same reasoning, one predicate over (#1765) — existence
       is an identity question; a song in a publicly-disabled book still exists
       and the admin editor still writes to it. */
    $s = $db->prepare('SELECT 1 FROM tblSongs WHERE SongId = ? LIMIT 1');
    $s->bind_param('s', $songId);
    $s->execute();
    $exists = (bool)$s->get_result()->fetch_row();
    $s->close();
    return $exists;
}

/** Recompute tblSongs.LyricsText (the FULLTEXT mirror) from the song's lines, in
 *  display order. Called after any component mutation.
 *
 *  #1235 P4/C5 — sourced from the AUTHORITATIVE tblLyricLines (drop-safe), NOT
 *  tblSongComponents.LinesJson. The v2 mutators now write the lines themselves via
 *  the shared inverted write path (lyricLinesWriteComponents), so this is purely the
 *  text-mirror rebuild — there is NO lyricLinesProjectSong() reproject here anymore
 *  (it re-read LinesJson, which is not drop-safe). LinesJson survives only as the
 *  un-migrated-install fallback. */
function ed2_rebuildLyricsText(\mysqli $db, string $songId): void {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_read.php';
    $lines = [];
    if (lyricLinesMirrorPresent($db)) {
        foreach (lyricLinesFetchPrimary($db, $songId) as $r) { $lines[] = (string)$r['text']; }
    } else {
        /* lines-json-fallback (#1235 P4): un-migrated install (no mirror) — concat the
           component LinesJson, which provably still exists pre-mirror. */
        $s = $db->prepare('SELECT LinesJson FROM tblSongComponents WHERE SongId = ? ORDER BY SortOrder ASC, Id ASC');
        $s->bind_param('s', $songId);
        $s->execute();
        $res = $s->get_result();
        while ($r = $res->fetch_assoc()) {
            $arr = json_decode((string)$r['LinesJson'], true);
            if (is_array($arr)) { foreach ($arr as $ln) { $lines[] = (string)$ln; } }
        }
        $s->close();
    }
    $text = implode("\n", $lines);
    $u = $db->prepare('UPDATE tblSongs SET LyricsText = ? WHERE SongId = ?');
    $u->bind_param('ss', $text, $songId);
    $u->execute();
    $u->close();

    /* #1039 Part A — keep the diacritic-folded search mirror in lockstep with
       the LyricsText we just rebuilt (and repair NormalizedTitle). The rebuild
       only has $songId, so read back the CURRENT Title for the fold; every v2
       title change funnels through its own NormalizedTitle write, so this
       Title is authoritative at this instant. Dormant + fail-open no-op on an
       un-migrated install. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'search_fold.php';
    /* Gated so an un-migrated install does the ONE memoised readiness probe and
       nothing more — no extra Title read-back until the feature is live. */
    if (searchFoldReady($db)) {
        /* @deleted-visible: editor LyricsText rebuild (#1039) — this runs after a
           component mutation on the song the curator is actively editing; a
           soft-deleted song under review is still edited (restore-first), so its
           fold mirror must be kept current too.
           @disabled-visible: same reasoning, one predicate over (#1765) — a song in
           a publicly-disabled book is still edited in the admin editor; this is a
           write-support read-back of the CURRENT Title, not a public read. */
        $ts = $db->prepare('SELECT Title FROM tblSongs WHERE SongId = ?');
        $ts->bind_param('s', $songId);
        $ts->execute();
        $trow = $ts->get_result()->fetch_row();
        $ts->close();
        searchFoldSyncSong($db, $songId, $trow ? (string)$trow[0] : '', $text);
    }
}

/**
 * Build a validated, null-padded LanguagesJson string (#1235 P3 / #1253) from a
 * per-line `languages` array (parallel to a component's lines), or null when no
 * line carries a real override. Each entry is validated as BCP 47 via the shared
 * validator (canonical _ietfBcp47Validate when loaded); empty/invalid → null
 * (that line inherits the component language). Returning null when there are no
 * overrides keeps the column NULL rather than storing an all-null array.
 *
 * @param mixed $languages  raw per-line languages (expected list aligned to lines)
 * @param int   $lineCount  the component's line count (the array is padded to it)
 */
function ed2_buildLanguagesJson(mixed $languages, int $lineCount): ?string {
    /* Thin wrapper over the shared builder (line_enrichment.php) so api.php +
       api2.php store per-line language identically. */
    return lineEnrichmentBuildLanguagesJson($languages, $lineCount);
}

/** Write a component's LanguagesJson (#1235 P3) — a no-op when the column is not
 *  migrated yet, so per-line language degrades gracefully to component language. */
function ed2_writeComponentLanguages(\mysqli $db, int $compId, string $songId, ?string $languagesJson): void {
    if ($compId <= 0 || !lyricLinesComponentsLangReady($db)) { return; }
    $u = $db->prepare('UPDATE tblSongComponents SET LanguagesJson = ? WHERE Id = ? AND SongId = ?');
    $u->bind_param('sis', $languagesJson, $compId, $songId);
    $u->execute();
    $u->close();
}

/**
 * #1235 P4/C5 — a song's components in the editor shape
 * ({id,type,number,sortOrder,lines,chords,notes,language,languages,label,sourceWorkId}),
 * drop-safely. The ONE read for the v2 mutators' read-modify-write +
 * ed2_buildSongSnapshot. Sourced from the authoritative tblLyricLines (assembler)
 * when the mirror exists; the legacy LinesJson read is the un-migrated-install
 * fallback only. Since #1860 Phase 5 (SD4), the fallback branch ALSO reads
 * Label/SourceWorkId (gated per-column, mirroring the LanguagesJson `$langCol`
 * treatment) — without this, an install with the Label column but no
 * tblLyricLines mirror yet would silently no-op the Structure-tab Label input
 * (rule #30's silent-partial class).
 *
 * #2072 — on the mirrored branch this now ALSO carries `notes` (always-present
 * key, null default), because lyricLinesEditableComponents() emits it; no code
 * change was needed HERE for that branch, since this function already returns
 * that shape verbatim. The legacy (un-migrated) fallback branch below does NOT
 * carry `notes` — `tblLyricLines.Note` (the column #2072 is about) is part of
 * the SAME mirror migration this fallback exists to work around, so an install
 * old enough to be on this branch has no Note column to read from either;
 * fixing that column's own long-standing sibling gap (`NotesJson` shadow on
 * `tblSongComponents`, never re-read anywhere) is out of scope for this fix.
 *
 * @return list<array<string,mixed>>
 */
function ed2_currentComponents(\mysqli $db, string $songId): array {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_read.php';
    if (lyricLinesMirrorPresent($db)) {
        return lyricLinesEditableComponents($db, $songId);
    }
    /* lines-json-fallback (#1235 P4): un-migrated install — LanguagesJson optional
       (hardcoded column name, never input — rule #5). #1860 Phase 5 §2.4 (SD4):
       Label/SourceWorkId are gated the SAME way, independently of each other and
       of LanguagesJson. */
    $out = [];
    $langCol    = lyricLinesComponentsLangReady($db) ? 'LanguagesJson' : 'NULL AS LanguagesJson';
    $extras     = lyricLinesComponentExtrasPresent($db);
    $labelCol   = $extras['Label'] ? 'Label' : 'NULL AS Label';
    $srcWorkCol = $extras['SourceWorkId'] ? 'SourceWorkId' : 'NULL AS SourceWorkId';
    $cs = $db->prepare("SELECT Id, Type, Number, SortOrder, LinesJson, ChordsJson, Language, {$langCol}, {$labelCol}, {$srcWorkCol}
                          FROM tblSongComponents WHERE SongId = ? ORDER BY SortOrder ASC, Id ASC");
    $cs->bind_param('s', $songId);
    $cs->execute();
    $cr = $cs->get_result();
    /* lines-json-fallback (#1235 P4) continued from above — LinesJson/ChordsJson/
       LanguagesJson here are the SAME column-existence-gated un-migrated-install
       read the doc-block + $langCol above describe. */
    while ($row = $cr->fetch_assoc()) {
        $out[] = [
            'id'        => (int)$row['Id'],
            'type'      => (string)$row['Type'],
            'number'    => (int)$row['Number'],
            'sortOrder' => (int)$row['SortOrder'],
            'lines'     => is_array($d = json_decode((string)$row['LinesJson'], true)) ? $d : [],
            'chords'    => $row['ChordsJson'] !== null ? json_decode((string)$row['ChordsJson'], true) : null,
            'language'  => $row['Language'],
            'languages' => $row['LanguagesJson'] !== null ? json_decode((string)$row['LanguagesJson'], true) : null,
            'label'        => ($row['Label'] !== null && $row['Label'] !== '') ? (string)$row['Label'] : null,
            'sourceWorkId' => $row['SourceWorkId'] !== null ? (int)$row['SourceWorkId'] : null,
        ];
    }
    $cs->close();
    return $out;
}

/**
 * #1235 P4/C5 — persist a FULL component set (editor shape, in display order) for a song
 * and rebuild the LyricsText mirror. The ONE write for every v2 component mutation. When
 * the tblLyricLines mirror exists, delegates to the shared inverted write path
 * (lyricLinesWriteComponents): lines become authoritative, the JSON columns are
 * shadow-written from the same payload while they exist, and component rows are upserted
 * Id-stably (drop-safe + revertable). The legacy DELETE+reinsert is the un-migrated-only
 * fallback. SortOrder is the array position; pass components already in display order, each
 * with its `id` where it has one (lyricLinesWriteComponents() explains the matching).
 * `$newSong`: true only when the caller's own transaction inserted the song.
 *
 * @param list<array<string,mixed>> $components
 */
function ed2_persistComponents(\mysqli $db, string $songId, array $components, bool $newSong = false): void {
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';
    $components = array_values(array_filter($components, 'is_array'));
    if (lyricLinesSyncReady($db)) {
        lyricLinesWriteComponents($db, $songId, $components, $newSong);
    } else {
        /* lines-json-fallback (#1235 P4): un-migrated install (no mirror) — legacy
           DELETE + reinsert of the JSON columns, which provably still exist here. */
        /* A section keeps its id across the delete + reinsert, or the id on an editor's screen would
           stop meaning anything after every save. */
        $have = $db->prepare('SELECT Id FROM tblSongComponents WHERE SongId = ?');
        $have->bind_param('s', $songId);
        $have->execute();
        $own = array_flip(array_map('intval', array_column($have->get_result()->fetch_all(MYSQLI_ASSOC), 'Id')));
        $have->close();
        $del = $db->prepare('DELETE FROM tblSongComponents WHERE SongId = ?');
        $del->bind_param('s', $songId);
        $del->execute();
        $del->close();
        /* #1860 Phase 5 §3.5 (SD4) — Label/SourceWorkId are appended to the legacy
           INSERT ONLY when each column exists (the ONE shared probe, rule #35),
           independently of the tblLyricLines mirror itself: an install can have run
           the Label/SourceWorkId migration cards without yet running the mirror
           migration, and this branch is exactly what runs there. Without this gate,
           an install with the column but still on the legacy write path would
           silently drop every Label/SourceWorkId write (rule #30's silent-partial
           class) — the very install SD4 exists to protect. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_read.php';
        $extras     = lyricLinesComponentExtrasPresent($db);
        $extraCols  = [];
        $extraTypes = '';
        if ($extras['Label'])        { $extraCols[] = 'Label';        $extraTypes .= 's'; }
        if ($extras['SourceWorkId']) { $extraCols[] = 'SourceWorkId'; $extraTypes .= 'i'; }
        /* lines-json-fallback (#1235 P4) continued from above — LinesJson/
           ChordsJson below are the SAME un-migrated-install columns named in
           this branch's opening comment. */
        $insCols  = array_merge(['Id', 'SongId', 'Type', 'Number', 'SortOrder', 'LinesJson', 'ChordsJson', 'Language'], $extraCols);
        /* MySQL 8.0 keeps a re-used statement's parameter type: after a NULL, a later string arrives
           as "binary" and a JSON column refuses it. */
        $insPlace = implode(',', array_map(static fn($c) => str_ends_with($c, 'Json') ? 'CONVERT(? USING utf8mb4)' : '?', $insCols));
        $insTypes = 'issiisss' . $extraTypes;
        $ins = $db->prepare('INSERT INTO tblSongComponents (' . implode(',', $insCols) . ") VALUES ({$insPlace})");
        foreach ($components as $i => $comp) {
            $type      = mb_substr(trim((string)($comp['type'] ?? 'verse')), 0, 20) ?: 'verse';
            $number    = max(0, (int)($comp['number'] ?? 0));
            $sortOrder = (int)$i;
            $lines     = is_array($comp['lines'] ?? null) ? array_values(array_map('strval', $comp['lines'])) : [];
            $linesJson = json_encode($lines, JSON_UNESCAPED_UNICODE);
            $chordsJson = (isset($comp['chords']) && is_array($comp['chords'])) ? json_encode($comp['chords'], JSON_UNESCAPED_UNICODE) : null;
            $language  = (isset($comp['language']) && trim((string)$comp['language']) !== '') ? trim((string)$comp['language']) : null;
            $id = (int)($comp['id'] ?? 0);
            $keep = isset($own[$id]) ? $id : null;   /* NULL = a new number */
            unset($own[$id]);
            $vals = [$keep, $songId, $type, $number, $sortOrder, $linesJson, $chordsJson, $language];
            if ($extras['Label']) {
                $vals[] = (isset($comp['label']) && trim((string)$comp['label']) !== '')
                    ? mb_substr(trim((string)$comp['label']), 0, 100)
                    : null;
            }
            if ($extras['SourceWorkId']) {
                $vals[] = (isset($comp['sourceWorkId']) && (int)$comp['sourceWorkId'] > 0) ? (int)$comp['sourceWorkId'] : null;
            }
            $ins->bind_param($insTypes, ...$vals);
            $ins->execute();
            ed2_writeComponentLanguages($db, (int)$db->insert_id, $songId, ed2_buildLanguagesJson($comp['languages'] ?? null, count($lines)));
        }
        $ins->close();
    }
    ed2_rebuildLyricsText($db, $songId);
}

/**
 * #1860 Phase 5 Commit 9 (D6, design §3.7 items 1-3) — a song's Work
 * membership(s) in the LEAN shape Editor2's "Part of work" line needs:
 * {id,title,slug,iswc,isCanonical,songCount,constituents}. Deliberately NOT
 * `SongData::_worksMap()`'s heavier public-page shape (sibling members +
 * work-level external links, `SongData.php:5650`) — this consumer only ever
 * renders the badge text + a read-only "Medley of: A, B, C" line, never the
 * member list, so pulling that extra data here would be dead weight on
 * every editor load. `songCount` mirrors `work_search`'s `UsageCount`
 * (`:3612` above) — a live count of every song the Work is linked to, not
 * just "1" for the row just fetched.
 *
 * ELI5: "which Work(s), if any, does this song belong to, and what does
 * each contain if it's a medley?" — just enough to draw one line per Work.
 *
 * Gated on `ed2_worksTableExists()` (mirrors `SongData::_hasWorksSchema()`'s
 * bare-`tblWorks`-existence probe, `SongData.php:5406`) — `tblWorkSongs` is
 * created BY THE SAME "works" migration card as `tblWorks`
 * (`work_admin.php`'s `workAdminReady()` doc-block), so the one probe is
 * enough to guarantee the JOIN below won't throw under STRICT on an
 * un-migrated install; `[]` there, same as `_worksMap()`. Constituents are
 * attached via the SHARED bulk `workMedleyConstituentsMap()` core the
 * public song page (Commit 7) and `/manage/works` (Commit 6) both use
 * (rule #22 — never a second inline medley query), itself gated on
 * `workMedleyReady()` (a SEPARATE migration card from `tblWorks`/
 * `tblWorkSongs` — an install can have one without the other).
 *
 * @return list<array{id:int,title:string,slug:string,iswc:?string,
 *                     isCanonical:bool,songCount:int,
 *                     constituents:list<array{id:int,title:string,slug:string,sortOrder:int}>}>
 */
function ed2_songWorksLean(\mysqli $db, string $songId): array {
    if (!ed2_worksTableExists($db)) { return []; }

    $wq = $db->prepare(
        'SELECT w.Id AS Id, w.Title AS Title, w.Slug AS Slug, w.Iswc AS Iswc,
                ws.IsCanonical AS IsCanonical,
                (SELECT COUNT(*) FROM tblWorkSongs ws2 WHERE ws2.WorkId = w.Id) AS SongCount
           FROM tblWorkSongs ws
           JOIN tblWorks w ON w.Id = ws.WorkId
          WHERE ws.SongId = ?
          ORDER BY w.Title ASC'
    );
    $wq->bind_param('s', $songId);
    $wq->execute();
    $wr = $wq->get_result();
    $works   = [];   // Id -> shaped row, so step 2 below can key back in by id
    $workIds = [];
    while ($row = $wr->fetch_assoc()) {
        $wid = (int)$row['Id'];
        $workIds[] = $wid;
        $works[$wid] = [
            'id'           => $wid,
            'title'        => (string)$row['Title'],
            'slug'         => (string)$row['Slug'],
            'iswc'         => $row['Iswc'] !== null ? (string)$row['Iswc'] : null,
            'isCanonical'  => (bool)$row['IsCanonical'],
            'songCount'    => (int)$row['SongCount'],
            'constituents' => [],
        ];
    }
    $wq->close();
    if (!$works) { return []; }

    /* Step 2 — medley constituents, batched across every Work surfaced above
       in ONE query (the same N+1-avoidance the bulk map's own doc-block
       names, `work_admin.php:1230-1236`). A medley id with no constituent
       rows is simply absent from the map — `?? []` below leaves that
       Work's `constituents` at the [] it was seeded with. */
    if (workMedleyReady($db)) {
        $constMap = workMedleyConstituentsMap($db, $workIds);
        foreach ($constMap as $mid => $list) {
            if (!isset($works[$mid])) { continue; }
            $works[$mid]['constituents'] = array_map(static fn(array $c): array => [
                'id'        => $c['workId'],
                'title'     => $c['title'],
                'slug'      => $c['slug'],
                'sortOrder' => $c['sortOrder'],
            ], $list);
        }
    }

    return array_values($works);
}

/**
 * Build the full editable song record — { song, components, credits, tags, links }
 * — in the SAME shapes load_song returns (minus media, which is a separate file
 * lifecycle). The single source for BOTH the load_song hydration and the
 * tblSongRevisions snapshot, so a restored snapshot re-hydrates the editor
 * identically. Returns null if the song is gone.
 *
 * `$song['works']` (#1860 Phase 5 Commit 9) mirrors `SongData::getSongById()`'s
 * OWN exact attach convention (`$row['works'] = $worksMap[$songId] ?? [];`,
 * `SongData.php:4442-4443`) rather than a new sibling top-level snapshot key —
 * so `store.set('song', data.song)` (editor2.php's existing `loadSong()`,
 * unchanged) already carries it to the client with no new store wiring, and
 * metadata-tab.js's existing `store.subscribe('song', render)` already
 * re-renders on it. RESTORE-SAFETY: `ed2_applySongSnapshot()` below writes
 * `tblSongs` scalars ONLY for the columns named in `ED2_META_FIELDS`
 * (`:464-` above) via `array_key_exists($column, $songRow)` per named
 * column — 'works' is not, and never will be, one of those keys, so this
 * extra array on `$songRow` is silently ignored on every restore/duplicate
 * path (`ed2_applySongSnapshot()`, `duplicate_song`) exactly like the
 * un-plumbed `IsDeleted`/every other non-ED2_META_FIELDS column already is.
 */
function ed2_buildSongSnapshot(\mysqli $db, string $songId): ?array {
    /* @deleted-visible: editor load + revision snapshot (#1694) — a curator
       repairing or reviewing a hidden song's record must still be able to
       load it by direct id; discovery goes dark instead (the sidebar's
       getSongsSlimIndex() is filtered — restore-first workflow). */
    /* @disabled-visible: same reasoning, one predicate over (#1765) — a curator
       loads a song by direct id for repair regardless of its book's public
       disabled state; discovery (the filtered sidebar index) goes dark. */
    $s = $db->prepare('SELECT * FROM tblSongs WHERE SongId = ? LIMIT 1');
    $s->bind_param('s', $songId);
    $s->execute();
    $song = $s->get_result()->fetch_assoc();
    $s->close();
    if (!$song) { return null; }

    /* #1235 P4/C5 — components in the editor/snapshot shape from the AUTHORITATIVE
       tblLyricLines (drop-safe), so the revision NewData + v2 load are line-sourced. */
    $components = ed2_currentComponents($db, $songId);

    /* #1860 Phase 5 Commit 9 (D6) — this song's Work membership(s), read-only
       in Editor2's "Part of work" line. See ed2_songWorksLean()'s doc-block
       for the shape + gating; see THIS function's own doc-block for why it
       is attached onto $song rather than as a new sibling snapshot key. */
    $song['works'] = ed2_songWorksLean($db, $songId);

    $credits = [];
    $creditNames = [];   // distinct names credited on this song, any role
    foreach (ED2_CREDIT_TABLES as $role => $table) {
        $credits[$role] = [];
        $q = $db->prepare("SELECT Id, Name FROM `{$table}` WHERE SongId = ? ORDER BY Id ASC");
        $q->bind_param('s', $songId);
        $q->execute();
        $qr = $q->get_result();
        while ($row = $qr->fetch_assoc()) {
            $credits[$role][] = ['id' => (int)$row['Id'], 'name' => (string)$row['Name']];
            $creditNames[(string)$row['Name']] = true;
        }
        $q->close();
    }

    /* #960 (plan §4 item 3, closing the gap left by e430dfbc) — attach
       first/surname/suffix to every credit BEFORE it reaches the client.
       ELI5: when the editor opens a song, each Writer/Composer/etc. name
       needs to arrive already split into its three boxes — the browser is
       never allowed to guess the split itself.
       DETAILED / WHY: credit_upsert (the SAVE path) has returned the
       registry's authoritative parts since e430dfbc, but this function
       (the LOAD path — load_song AND the revision-snapshot builder) still
       emitted {id, name} only. A v2 UI built to "never decompose a name in
       JS, only display what the server sends" (the explicit #960 design —
       see musician_helpers.php's doc-block) would therefore render
       every EXISTING credit's First/Surname/Suffix fields blank on open,
       which is indistinguishable from data loss to a curator. One batch
       SELECT covers every distinct name credited on this song (rule #5:
       placeholders built via array_fill, never string-interpolated
       values); a registry row with any non-empty curated part wins,
       otherwise decomposePersonName() — the SAME heuristic
       creditEntryNormalise() already applies to a flat-name credit_upsert
       — supplies a same-shaped fallback split, never a second drifting
       client-side copy of that maths. Gated on
       musicianNamePartsColumnsExist() so an un-migrated install keeps
       emitting {id, name} exactly as before this change. */
    if ($creditNames && musicianNamePartsColumnsExist($db)) {
        $names        = array_keys($creditNames);
        $placeholders = implode(',', array_fill(0, count($names), '?'));
        $rp = $db->prepare("SELECT Name, FirstNames, Surname, Suffix FROM tblMusicians WHERE Name IN ({$placeholders})");
        $rp->bind_param(str_repeat('s', count($names)), ...$names);
        $rp->execute();
        $rpr = $rp->get_result();
        $registryParts = [];
        while ($row = $rpr->fetch_assoc()) {
            $registryParts[(string)$row['Name']] = [
                (string)($row['FirstNames'] ?? ''),
                (string)($row['Surname']    ?? ''),
                (string)($row['Suffix']     ?? ''),
            ];
        }
        $rp->close();
        foreach ($credits as $role => $list) {
            foreach ($list as $i => $c) {
                $reg = $registryParts[$c['name']] ?? null;
                [$first, $surname, $suffix] = ($reg !== null && ($reg[0] !== '' || $reg[1] !== '' || $reg[2] !== ''))
                    ? $reg
                    : decomposePersonName($c['name']);
                $credits[$role][$i]['first']   = $first;
                $credits[$role][$i]['surname'] = $surname;
                $credits[$role][$i]['suffix']  = $suffix;
            }
        }
    }

    $tags = [];
    $tg = $db->prepare('SELECT t.Id, t.Name, t.Slug, t.Description
                          FROM tblSongTagMap m JOIN tblSongTags t ON t.Id = m.TagId
                         WHERE m.SongId = ? ORDER BY t.Name ASC');
    $tg->bind_param('s', $songId);
    $tg->execute();
    $tgr = $tg->get_result();
    while ($row = $tgr->fetch_assoc()) {
        $tags[] = ['id' => (int)$row['Id'], 'name' => (string)$row['Name'], 'slug' => (string)$row['Slug'], 'description' => (string)($row['Description'] ?? '')];
    }
    $tg->close();

    $links = loadExternalLinksForRow($db, 'tblSongExternalLinks', 'SongId', $songId);

    $out = ['song' => $song, 'components' => $components, 'credits' => $credits, 'tags' => $tags, 'links' => $links];
    /* The whole copyright holder list (names and roles) is part of a copy, so a restore or a
       duplicate can put all of it back and not only the first name kept on the song row. Left
       out where the site has no holder table yet. */
    if (songCopyrightHoldersTableExists($db)) { $out['copyrightHolders'] = songCopyrightHoldersList($db, $songId); }
    return $out;
}

/**
 * Apply a full song snapshot (a revision's NewData) onto the live song —
 * scalars + components + credits + tags + links — replacing each. The caller
 * owns the transaction. Tolerates an old scalar-only snapshot (the bare tblSongs
 * row with no 'song' key) by restoring scalars only. Mirrors the relational
 * write paths so a restore lands identical to having re-typed everything.
 *
 * ONE DELIBERATE EXCLUSION — `SongbookAbbr` (#1679).
 *
 * ELI5: restoring an old version of the words must not silently pick the song up
 * and drop it back into a songbook it left.
 *
 * Detail: the abbreviation IS the SongId prefix (rule #27). A restore writes
 * SCALARS only — it cannot re-key the id, cascade the ~25 FK children or leave a
 * permalink redirect — so restoring an old `SongbookAbbr` would recreate exactly
 * the SongId↔SongbookAbbr mismatch #1679 exists to kill, as a SIDE EFFECT of an
 * action the curator asked for on a completely different field. A restore
 * therefore keeps the song's CURRENT home; moving books stays an explicit act
 * (`metadata_field_update` with field=songbook → songRelocate()).
 *
 * TUNE IS RESTORED IN LOCKSTEP (#1741 P5c) — `TuneName` is NOT restored by the
 * generic scalar loop (writing it alone would strand `TuneId`, the drift P5c
 * retires); it funnels through `ed2_songTuneApply()`, the same ONE write core
 * the live edit paths use, so a restore re-links the tune registry row exactly
 * as re-typing the name would (re-resolving via find-or-create, never trusting
 * a snapshot's stale id).
 */
function ed2_applySongSnapshot(\mysqli $db, string $songId, array $snap, bool $newSong = false): array {
    /* #1601 / D-144 — what this call kept, cleared or could not carry over, in plain
       words, for revision_restore to hand back. The other callers (duplicate_song,
       create_song_from_draft) ignore it. */
    $report = ['kept' => [], 'cleared' => [], 'skipped' => []];
    /* A v2 full snapshot has a 'song' key; an old scalar-only snapshot IS the row. */
    $songRow = is_array($snap['song'] ?? null) ? $snap['song'] : $snap;

    /* #1601 — a restore never moves a song to another songbook, so a number from another book's
       copy must not be written here: it would give this book's song the old book's number, which
       another song may already hold. */
    $copyBook = trim((string)($songRow['SongbookAbbr'] ?? ''));
    if ($copyBook !== '' && array_key_exists('Number', $songRow)) {
        /* @deleted-visible: restore of a song by direct id (#1694), same posture as ed2_songExists(). */
        /* @disabled-visible: same reasoning, one predicate over (#1765). */
        $hb = $db->prepare('SELECT SongbookAbbr, Number FROM tblSongs WHERE SongId = ? LIMIT 1');
        $hb->bind_param('s', $songId);
        $hb->execute();
        $home = $hb->get_result()->fetch_assoc();
        $hb->close();
        if ($home && strcasecmp($copyBook, (string)$home['SongbookAbbr']) !== 0) {
            if ((int)$songRow['Number'] !== (int)$home['Number']) {
                $report['skipped'][] = ['field' => 'number', 'reason' => 'That version was numbered in songbook ' . $copyBook . ', so the song keeps its current number in ' . (string)$home['SongbookAbbr'] . '.'];
            }
            unset($songRow['Number']);
        }
    }

    /* Scalars — only the allow-listed editable columns (same coercion as
       metadata_field_update). */
    $ed2IdentityPresence = ed2_songIdentityColsPresent($db);   // #1741 P1 gate
    $ed2RightsPresence   = ed2_rightsColsPresent($db);          // #1769 P4 gate
    $ed2WroteIsrc = false;
    /* #1741 P5c — captured in the scalar loop, restored AFTER it through the
       ONE tune write core so TuneId lands in lockstep with TuneName. */
    $ed2TuneRestore    = false;
    $ed2TuneRestoreRaw = null;
    /* The copyright holder is captured the same way and restored after the loop, so the text,
       the publisher link and the holder list stay in step. */
    $ed2HolderRestore    = false;
    $ed2HolderRestoreRaw = null;
    foreach (ED2_META_FIELDS as $field => [$column, $type]) {
        /* #1679 — never restore the songbook (see the doc-block above). */
        if ($column === 'SongbookAbbr') { continue; }
        /* #1741 P5c — TuneName is NOT a scalar restore: writing it alone here
           would strand TuneId (the exact drift this phase retires). Capture
           the snapshot's value (only when the key is present — an old
           scalar-only snapshot without it leaves the current tune untouched)
           and skip the generic write; ed2_songTuneApply() restores BOTH
           columns in lockstep after the loop (gated there: an un-migrated
           install with no TuneId column degrades to a TuneName-only UPDATE,
           byte-identical to the pre-P5c restore behaviour). */
        if ($column === 'TuneName') {
            if (array_key_exists($column, $songRow)) {
                $ed2TuneRestore    = true;
                $ed2TuneRestoreRaw = $songRow[$column];
            }
            continue;
        }
        /* #1741 P1 — silently skip an absent identity column so the REST of
           the snapshot still restores; never abort a whole restore over one
           optional field on an un-migrated install (mirrors works.php's
           partial-apply posture, P4 plan §2 gating note). */
        if (array_key_exists($column, $ed2IdentityPresence) && !$ed2IdentityPresence[$column]) { continue; }
        /* #1769 P4 — same partial-apply posture for the rights-fact columns:
           skip a restore of one that doesn't exist on this un-migrated install
           rather than throw under STRICT (the identity-column precedent above).
           No key VALIDATION on restore — the snapshot's value was valid when
           saved and a stale registry mustn't block a whole revision restore. */
        if (array_key_exists($column, $ed2RightsPresence) && !$ed2RightsPresence[$column]) { continue; }
        if (!array_key_exists($column, $songRow)) { continue; }
        if ($column === 'TitleAsTyped') {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';
            if (!songTitleAsTypedReady($db)) { continue; }
        }
        $raw = $songRow[$column];
        if ($column === 'CopyrightHolder') {
            $ed2HolderRestore    = true;
            $ed2HolderRestoreRaw = $raw;
            continue;
        }
        /* #2441 — the shared details are tidied and written by the same two functions the
           editor's single-field save uses. */
        if (isset(ED2_SHARED_FIELDS[$field])) {
            $clean = ed2_songSharedFieldClean($field, $raw);
            /* Only the year can be refused. Outside 500 to 2100 in an old copy it is damage
               from when a restore wrote the year as a tick, so it is not written back. */
            if (!$clean['ok']) {
                $report['skipped'][] = ['field' => $field, 'reason' => 'That version holds "' . $clean['value'] . '" as the first published year, which is not a real year, so the current year was kept. Please check it.'];
                continue;
            }
            ed2_songSharedFieldApply($db, $songId, $field, $clean['value']);
            continue;
        }
        if ($type === 'i') {
            /* The song number is a number; the other 'i' columns left here are yes/no ticks. */
            $value = $field === 'number'
                ? (($raw === null || $raw === '' || (int)$raw <= 0) ? null : (int)$raw)
                : (int)((bool)$raw);
        } else {
            $value = $raw === null ? '' : trim((string)$raw);
            /* 'TuneName' deliberately absent (#1741 P5c) — it is captured and
               skipped above, then restored via ed2_songTuneApply() after the
               loop; it can never reach this generic scalar path. The two #1769
               P4 rights-fact columns are nullable too ('' → NULL = no fact). */
            if (in_array($column, ['Isrc', 'Subtitle', 'LyricsRightsLicenceKey', 'MusicRightsLicenceKey'], true) && $value === '') { $value = null; }
        }
        /* #2280 — a revision restore never confirms: it keeps the stamp only if the flag
           did not change (pdConfirmDecide with canConfirm=false). */
        $ed2RestorePd = ($column === 'LyricsPublicDomain' || $column === 'MusicPublicDomain');
        if ($ed2RestorePd) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_confirm.php';
            $ed2RestorePrev = pdConfirmFlagsFor($db, $songId);
        }
        $u = $db->prepare("UPDATE tblSongs SET `{$column}` = ? WHERE SongId = ?");
        if ($value === null) { $np = null; $u->bind_param('ss', $np, $songId); }
        else { $u->bind_param($type . 's', $value, $songId); }
        $u->execute();
        $u->close();
        if ($ed2RestorePd) { pdConfirmReconcileAfterFlagWrite($db, $songId, $ed2RestorePrev, null, false); }
        if ($column === 'Isrc') { $ed2WroteIsrc = true; }
    }
    if (array_key_exists('Title', $songRow)) {
        $norm = ed2_normalizeTitle((string)$songRow['Title']);
        $un = $db->prepare('UPDATE tblSongs SET NormalizedTitle = ? WHERE SongId = ?');
        $un->bind_param('ss', $norm, $songId);
        $un->execute();
        $un->close();
        /* D-232 — the typed wording goes back with the title it belongs to; an older
           copy without it leaves none, so the title itself is the wording. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';
        $typed = $songRow['TitleTyped'] ?? null;
        songTitleSetTyped($db, 'tblSongs', $songId, $typed === null ? null : (string)$typed);
    }
    /* #1749 P5d / full unification — a revision restore is an Isrc write
       funnel too: when the scalar loop actually wrote Isrc (i.e. the
       snapshot carried the key — Isrc is never gate-skipped, it predates
       P1), mirror the SAME canonical value into tblSongExternalIds so the
       store never drifts from a restored tblSongs.Isrc. Canonicalise again
       here rather than trusting the snapshot's stored text is already
       canonical — an OLD revision (pre-#1741 P5a) could carry a
       pre-canonicalisation raw value. #1749 — this ALSO now HEALS the 0.10
       class of pre-cutover drift: the scalar loop above wrote the
       snapshot's RAW Isrc text into the column a few lines up, but this
       mirror call's embedded store->column sync (songExternalIdSyncIsrcDenorm(),
       its "last word") re-projects the CANONICAL fold back over it — so an
       old `US-ABC-…`-shaped snapshot restore no longer leaves the column and
       the store's marker row disagreeing. */
    if ($ed2WroteIsrc) {
        $isrcRestoreRaw   = $songRow['Isrc'] === null ? '' : (string)$songRow['Isrc'];
        $isrcRestoreCanon = ihymns_canonical_isrc($isrcRestoreRaw);
        songExternalIdMirrorIsrc($db, $songId, $isrcRestoreCanon === '' ? null : $isrcRestoreCanon);
    }
    /* #1741 P5c — restore the tune through the ONE write core (the same
       ed2_songTuneApply() metadata_field_update's TuneName branch and
       song_tune_set delegate to), so TuneId is restored in lockstep with
       TuneName. An OLD snapshot may carry TuneName with no TuneId, or a TuneId
       since merged away — funnelling through the find-or-create core re-resolves
       the CURRENT registry row rather than trusting a stale id. Only runs when
       the snapshot actually carried TuneName (captured in the scalar loop
       above); an empty/whitespace value clears both columns, as elsewhere. */
    if ($ed2TuneRestore) {
        ed2_songTuneApply($db, $songId, $ed2TuneRestoreRaw === null ? '' : (string)$ed2TuneRestoreRaw);
    }
    if ($ed2HolderRestore) {
        ed2_restoreCopyrightHolders(
            $db, $songId, trim((string)($ed2HolderRestoreRaw ?? '')),
            (int)($songRow['CopyrightHolderId'] ?? 0) ?: null,
            is_array($snap['copyrightHolders'] ?? null) ? $snap['copyrightHolders'] : null,
            $report
        );
    }

    /* Components — replace the whole set (only if the snapshot carries them). #1235
       P4/C5 — restore through the shared write path (drop-safe; lines authoritative +
       JSON shadow). Works for OLD revisions too — their NewData carries
       components[].lines/chords/languages. Order by the snapshot's sortOrder so the
       position-keyed write lands them in their saved display order. */
    if (isset($snap['components']) && is_array($snap['components'])) {
        $snapComps = array_values(array_filter($snap['components'], 'is_array'));
        usort($snapComps, static fn($a, $b) => ((int)($a['sortOrder'] ?? 0)) <=> ((int)($b['sortOrder'] ?? 0)));

        /* #1601 / D-144 — a section name or "taken from work" mark the snapshot never
           mentioned is CLEARED, with an explicit null. Leaving the key out would keep
           whatever the section in that position had, which can be a different section
           by now (rule #51). Say so, so nobody is surprised. */
        $hadLabels = false;
        $current = ed2_currentComponents($db, $songId);
        foreach ($current as $cur) {
            if (($cur['label'] ?? null) !== null || ($cur['sourceWorkId'] ?? null) !== null) { $hadLabels = true; break; }
        }
        $omitted = false;
        foreach ($snapComps as $k => $sc) {
            if (!array_key_exists('label', $sc))        { $snapComps[$k]['label'] = null;        $omitted = true; }
            if (!array_key_exists('sourceWorkId', $sc)) { $snapComps[$k]['sourceWorkId'] = null; $omitted = true; }
        }
        if ($hadLabels && $omitted) {
            $report['cleared'][] = 'Section names (and any "taken from another work" marks) were not in that version, so they were cleared.';
        }
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'lyric_lines_sync.php';
        /* #2489 — the stored running orders follow their sections. Worked out before the sections are
           written, while the old positions still mean something. A running order in the copy wins over
           the moved one. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'running_orders.php';
        [$matched, $sameWords] = runningOrderMatch($current, $snapComps);
        $orders = runningOrdersPlan($db, $songId, $current, $matched, 'clear', $sameWords);
        /* Where the main order cannot be moved (its sections cannot be matched), the rule below decides:
           it is kept when it still fits, and the person is told to check it. */
        if (array_key_exists('ArrangementJson', $songRow) || ($orders['main'] !== null && $orders['main']['order'] === null)) { $orders['main'] = null; }
        lyricLinesDroppedDataTally(null, true);
        ed2_persistComponents($db, $songId, $snapComps, $newSong);
        /* Say what went with the lines this restore removed (the safety copy does not hold these). */
        $dropped = lyricLinesDroppedDataTally();
        if ($dropped['counts'] !== []) {
            $words = [
                'translations' => ['line translation', 'line translations'],
                'notes'        => ['note on a line', 'notes on lines'],
                'voices'       => ['voice part mark', 'voice part marks'],
                'words'        => ['timed word', 'timed words'],
                'times'        => ['timed line', 'timed lines'],
                'slides'       => ['slide adjustment', 'slide adjustments'],
                'rounds'       => ['round', 'rounds'],
            ];
            $bits = [];
            foreach ($dropped['counts'] as $k => $n) { $bits[] = $n . ' ' . $words[$k][$n === 1 ? 0 : 1]; }
            $report['cleared'][] = 'This restore removed some lines, and what was attached to them went too or changed: ' . implode(', ', $bits) . '. '
                . ($dropped['recorded']
                    ? 'A record was kept in the activity log, so an administrator can put them back by hand.'
                    : 'A record of them could NOT be saved.');
        } elseif (!$dropped['recorded']) {
            /* The look for attached data failed itself, so there is nothing to count. */
            $report['cleared'][] = 'This restore removed some lines. Whether anything was attached to them could not be checked, and a record of it could NOT be saved.';
        }

        /* ArrangementJson — restore it TOO (#1627).
         *
         * ELI5: the running order is part of the song, so restoring an old
         * version has to bring the running order back with it.
         *
         * Detail: this column is not in ED2_META_FIELDS (nothing in v2 could
         * write it until arrangement_update, above), so the scalar loop skips
         * it — yet the snapshot row is a `SELECT *` and has carried the value
         * all along. Restore therefore rebuilt every section and silently left
         * the arrangement pointing at the CURRENT set. Harmless while no v2
         * editor could create one; a live data-loss bug the moment one can.
         *
         * Deliberately inside the components branch: ordinals index the section
         * list, so restoring an order without restoring the sections it indexes
         * is how you get ordinals pointing past the end. Re-validated against
         * the snapshot's own component count through the shared rule rather
         * than trusted — an old revision may predate a section being deleted,
         * and an out-of-range ordinal must clear to NULL, never be written back
         * for gate G4 to find later.
         *
         * #1601 / D-144 — WRITTEN ONLY WHEN THE SNAPSHOT MENTIONS IT. A copy made by
         * the old editor, or any older copy, may never have carried a running order;
         * "never mentioned" is not "no running order", so the current one is kept when
         * it still fits the restored sections and cleared (with a plain note — the
         * safety copy taken just before holds it) only when it would point past the
         * last section. */
        if (arrangementColumnExists($db)) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'arrangement.php';
            if (array_key_exists('ArrangementJson', $songRow)) {
                $arrRaw = $songRow['ArrangementJson'];
                $arrOrd = is_string($arrRaw) ? json_decode($arrRaw, true) : $arrRaw;
                $arrJson = arrangementSanitise($arrOrd, count($snapComps));
                /* Say so when a running order goes away, or the copy's own one could not be used. */
                if ($arrJson === null) {
                    /* @deleted-visible: restore of a song by direct id (#1694), same posture as ed2_songExists(). */
                    /* @disabled-visible: same reasoning, one predicate over (#1765). */
                    $pa = $db->prepare('SELECT ArrangementJson FROM tblSongs WHERE SongId = ? LIMIT 1');
                    $pa->bind_param('s', $songId);
                    $pa->execute();
                    $paRow = $pa->get_result()->fetch_row();
                    $pa->close();
                    if (is_array($arrOrd) && $arrOrd !== []) {
                        $report['cleared'][] = 'The running order in that version did not fit its sections, so the song now has no running order.';
                    } elseif ((string)($paRow[0] ?? '') !== '') {
                        $report['cleared'][] = 'That version had no running order, so the current running order was cleared.';
                    }
                }
                $ua = $db->prepare('UPDATE tblSongs SET ArrangementJson = ? WHERE SongId = ?');
                $ua->bind_param('ss', $arrJson, $songId);
                $ua->execute();
                $ua->close();
            } elseif ($orders['main'] !== null) {
                $report['kept'][] = 'The running order was not in that version. The current one was kept and moved with its sections: please check it.';
            } else {
                /* @deleted-visible: restore of a song by direct id (#1694), same posture as ed2_songExists(). */
                /* @disabled-visible: same reasoning, one predicate over (#1765). */
                $ca = $db->prepare('SELECT ArrangementJson FROM tblSongs WHERE SongId = ? LIMIT 1');
                $ca->bind_param('s', $songId);
                $ca->execute();
                $caRow = $ca->get_result()->fetch_row();
                $ca->close();
                $curArrRaw = $caRow !== null ? $caRow[0] : null;
                if ($curArrRaw !== null && $curArrRaw !== '') {
                    $curArr = json_decode((string)$curArrRaw, true);
                    if (is_array($curArr) && arrangementViolations(array_map('intval', $curArr), count($snapComps)) === []) {
                        $report['kept'][] = 'The running order was not in that version. The current one was kept: please check it.';
                    } else {
                        $uc = $db->prepare('UPDATE tblSongs SET ArrangementJson = NULL WHERE SongId = ?');
                        $uc->bind_param('s', $songId);
                        $uc->execute();
                        $uc->close();
                        $report['cleared'][] = 'The running order was not in that version and no longer fitted the restored sections, so it was cleared. The copy saved just before this restore still holds it.';
                    }
                }
            }
        }

        runningOrdersWrite($db, $songId, $orders);
        $report['runningOrdersWas'] = runningOrdersWas($orders);
        $note = runningOrdersClearedNote($orders);
        if ($note !== null) { $report['cleared'][] = $note; }
    }

    /* Credits — replace each role table from the snapshot. */
    if (isset($snap['credits']) && is_array($snap['credits'])) {
        foreach (ED2_CREDIT_TABLES as $role => $table) {
            /* #1601 / D-144 — only the roles the snapshot MENTIONS are replaced; a role it
               never listed keeps the song's current names (a partial list used to wipe the rest). */
            if (!array_key_exists($role, $snap['credits'])) { continue; }
            $d = $db->prepare("DELETE FROM `{$table}` WHERE SongId = ?");
            $d->bind_param('s', $songId);
            $d->execute();
            $d->close();
            $roleList = is_array($snap['credits'][$role] ?? null) ? $snap['credits'][$role] : [];
            if ($roleList) {
                $ci = $db->prepare("INSERT INTO `{$table}` (SongId, Name) VALUES (?, ?)");
                foreach ($roleList as $credit) {
                    /* #960 — normalise + promote, same as every other credit
                       write path (credit_upsert, save_song). A restore can
                       resurrect a name whose registry row was since merged
                       or deleted away; without this the role table comes
                       back but the person page/registry stays gone. */
                    $entry = creditEntryNormalise($credit);
                    if ($entry === null) { continue; }
                    $name = mb_substr($entry['name'], 0, 255);
                    $ci->bind_param('ss', $songId, $name);
                    $ci->execute();
                    musicianPromote($db, $name, [
                        'first'   => $entry['first'],
                        'surname' => $entry['surname'],
                        'suffix'  => $entry['suffix'],
                    ]);
                }
                $ci->close();
            }
        }
    }

    /* Tags — replace the map from the snapshot's tags (the tags themselves are
       global registry rows).
       #1601 / D-144 — each entry is resolved to a tag that STILL exists: by its id when
       it has one and that tag is still there, otherwise by its slug (the old editor's
       tags arrive as {id,name,slug}, some with no id). An entry that cannot be found is
       reported. If a list was given but NOTHING in it can be found, the song's current
       tags are left alone (never wiped on a guess); an explicitly empty list does clear. */
    if (isset($snap['tags']) && is_array($snap['tags'])) {
        $wantTagIds = [];
        $lostTags   = [];
        $byId = $db->prepare('SELECT Id FROM tblSongTags WHERE Id = ? LIMIT 1');
        $bySlug = $db->prepare('SELECT Id FROM tblSongTags WHERE Slug = ? LIMIT 1');
        foreach ($snap['tags'] as $tag) {
            if (!is_array($tag)) { continue; }
            $found = 0;
            $tid = (int)($tag['id'] ?? 0);
            if ($tid > 0) {
                $byId->bind_param('i', $tid);
                $byId->execute();
                $r = $byId->get_result()->fetch_row();
                if ($r !== null) { $found = (int)$r[0]; }
            }
            if ($found === 0) {
                $slug = trim((string)($tag['slug'] ?? ''));
                if ($slug !== '') {
                    $bySlug->bind_param('s', $slug);
                    $bySlug->execute();
                    $r = $bySlug->get_result()->fetch_row();
                    if ($r !== null) { $found = (int)$r[0]; }
                }
            }
            if ($found > 0) { $wantTagIds[$found] = true; }
            else { $lostTags[] = (string)($tag['name'] ?? $tag['slug'] ?? ('#' . $tid)); }
        }
        $byId->close();
        $bySlug->close();
        if ($lostTags !== []) {
            $report['skipped'][] = ['field' => 'tags', 'reason' => 'These tags no longer exist, so they were not put back: ' . implode(', ', array_slice($lostTags, 0, 10)) . '.'];
        }
        if ($snap['tags'] !== [] && $wantTagIds === []) {
            $report['kept'][] = 'None of the tags in that version exist any more, so the current tags were kept.';
        } else {
            $dt = $db->prepare('DELETE FROM tblSongTagMap WHERE SongId = ?');
            $dt->bind_param('s', $songId);
            $dt->execute();
            $dt->close();
            foreach (array_keys($wantTagIds) as $tid) {
                ed2_songTagAdd($db, $songId, (int)$tid, null);
            }
        }
    }

    /* Links — reconcile via the shared helper (DELETE-then-INSERT).
       #1601 — a link whose type has since been deleted would break the whole restore on the
       database's own check, so it is left out and reported; so is a link with no type or web
       address. If a list was given but NOTHING in it can be used, the current links are kept. */
    if (isset($snap['links']) && is_array($snap['links'])) {
        $typeIds = []; $urls = []; $notes = []; $verified = [];
        $goneType = []; $unusable = [];
        $hasType = $db->prepare('SELECT 1 FROM tblExternalLinkTypes WHERE Id = ? LIMIT 1');
        foreach ($snap['links'] as $ln) {
            if (!is_array($ln)) { continue; }
            $tid = (int)($ln['typeId'] ?? 0);
            $url = (string)($ln['url'] ?? '');
            $name = mb_substr(trim($url), 0, 200);
            if (!externalLinkRowUsable($tid, $url)) { $unusable[] = $name !== '' ? $name : '(no address)'; continue; }
            $hasType->bind_param('i', $tid);
            $hasType->execute();
            if ($hasType->get_result()->fetch_row() === null) { $goneType[] = $name; continue; }
            $typeIds[]  = $tid;
            $urls[]     = $url;
            $notes[]    = (string)($ln['note'] ?? '');
            $verified[] = !empty($ln['verified']) ? 1 : 0;
        }
        $hasType->close();
        if ($goneType !== []) {
            $report['skipped'][] = ['field' => 'links', 'reason' => 'These links use a link type that no longer exists, so they were not put back: ' . implode(', ', array_slice($goneType, 0, 10)) . '.'];
        }
        if ($unusable !== []) {
            $report['skipped'][] = ['field' => 'links', 'reason' => 'These links have no link type or web address, so they were not put back: ' . implode(', ', array_slice($unusable, 0, 10)) . '.'];
        }
        if ($snap['links'] !== [] && $typeIds === []) {
            $report['kept'][] = 'None of the links in that version could be used, so the current links were kept.';
            $report['linksRestored'] = false;
        } else {
            saveExternalLinksForRow($db, 'tblSongExternalLinks', 'SongId', $songId, $typeIds, $urls, $notes, $verified);
            $report['linksRestored'] = true;
        }
    }
    return $report;
}

/**
 * Put a copy's copyright holder back: the text, the publisher link and the holder list together.
 *
 * A copy saved with its holder list gets that list back. An older copy has only the first
 * holder's name: if the song already agrees with it, nothing changes (other holders are kept);
 * otherwise the list becomes that one name, and any holders removed are named in the report.
 *
 * @param ?list<array<string,mixed>> $list  the copy's holder list, or null if it was saved without one
 * @param array{kept:list<string>,cleared:list<string>,skipped:list<array{field:string,reason:string}>} $report
 */
function ed2_restoreCopyrightHolders(\mysqli $db, string $songId, string $name, ?int $claimedId, ?array $list, array &$report): void {
    if ($list !== null && $list !== [] && songCopyrightHoldersTableExists($db)) {
        $res = songCopyrightHoldersReplace($db, $songId, $list, null, false);
        if ($res['ok']) { return; }
        $report['skipped'][] = ['field' => 'copyrightHolder', 'reason' => 'The holder list in that version could not be used, so only the first holder was put back.'];
    }
    $current = songCopyrightHoldersList($db, $songId);
    if ($list === null) {
        /* @deleted-visible: restore of a song by direct id (#1694), same posture as ed2_songExists(). */
        /* @disabled-visible: same reasoning, one predicate over (#1765). */
        $s = $db->prepare('SELECT CopyrightHolder FROM tblSongs WHERE SongId = ? LIMIT 1');
        $s->bind_param('s', $songId);
        $s->execute();
        $now = (string)($s->get_result()->fetch_row()[0] ?? '');
        $s->close();
        if ($now === $name && ($current === [] || $current[0]['name'] === $name)) { return; }
        if (count($current) > 1) {
            $gone = array_values(array_filter(array_column($current, 'name'), static fn($n) => $n !== $name));
            if ($gone !== []) {
                $report['cleared'][] = 'That version kept only one copyright holder, so these were removed: ' . implode(', ', $gone) . '. The copy saved just before this restore still holds them.';
            }
        }
    }
    ed2_songCopyrightHolderApply($db, $songId, $name, $claimedId);
}

/**
 * The names of the details a restore put back: what the copy mentioned, less what was left alone.
 *
 * @param array<string,mixed> $songPart  the copy's song row (column => value)
 * @param array{skipped:list<array{field:string,reason:string}>} $report
 * @return list<string>
 */
function ed2_restoredDetailFields(array $songPart, array $report): array {
    $colToField = [];
    foreach (ED2_META_FIELDS as $field => [$column, $_t]) { $colToField[$column] = $field; }
    $left = array_column($report['skipped'], 'field');
    $names = [];
    foreach ($songPart as $column => $_v) {
        if ($column === 'SongbookAbbr' || !isset($colToField[$column]) || in_array($colToField[$column], $left, true)) { continue; }
        $names[] = $colToField[$column];
    }
    return $names;
}

/** Add a "not restored" line unless that thing is already listed. */
function ed2_restoreNoteOnce(array &$notRestored, string $field, string $reason): void {
    if (in_array($field, array_column($notRestored, 'field'), true)) { return; }
    $notRestored[] = ['field' => $field, 'reason' => $reason];
}

/**
 * Write a COALESCED revision snapshot (#400): one row per song per ~15s burst,
 * not one per keystroke. NewData is the FULL hydrated record (ed2_buildSongSnapshot)
 * so a revision can be restored in full. $force=true bypasses the coalesce window
 * (used for restores, which must always land in the audit trail). Best-effort —
 * a revision failure never breaks the edit; the precise per-edit trail lives in
 * tblActivityLog via logActivity().
 *
 * ELI5: every time we save a snapshot of the song, we now also remember what the
 * PREVIOUS snapshot looked like, so "undo" has something real to go back to.
 *
 * DETAILED — #1743 THE CHAIN RULE: revision N's PreviousData := revision N-1's
 * NewData, copied verbatim, in WHATEVER shape that prior row's NewData happens to
 * be stored in (editor-payload lowercase-keys, the v2 full-snapshot {song:{...}},
 * or a bare tblSongs-row — see api.php's restore_revision, #1743-C3, for the
 * consumer that tolerates all three). This function never inspects or reshapes
 * the prior value — it is a pure "what came immediately before" pointer, one link
 * in the chain. Because this function COALESCES writes into ~15s bursts (the
 * check just above), "the previous revision's NewData" is not literally the
 * state one keystroke ago — it IS the last state that was actually audited, i.e.
 * the correct pre-state at the audit trail's own granularity. A song that has no
 * prior row in tblSongRevisions yet (legacy data saved before the revision table
 * existed, or this song's genuine first save) legitimately keeps PreviousData
 * NULL — there is nothing before it to chain to, and that NULL is itself
 * meaningful downstream (api.php's restore_revision reads a NULL PreviousData as
 * "this is the initial create, there is nothing to restore back to").
 */
function ed2_touchRevision(\mysqli $db, string $songId, ?int $userId, string $actionTag, bool $force = false, bool $strict = false): ?int {
    /* #2441 — every editor save passes here: compare the song with others once the
       response has gone. Cheap when nothing it is compared on changed. */
    if (function_exists('songMatchQueueRefresh')) { songMatchQueueRefresh($songId); }
    try {
        if (!$force) {
            $chk = $db->prepare(
                /* `baseline` is the copy from BEFORE the first change, so it must not make
                   that change's own row look like part of a burst (#1601). */
                'SELECT 1 FROM tblSongRevisions
                  WHERE SongId = ? AND CreatedAt > (NOW() - INTERVAL 15 SECOND)
                    AND COALESCE(Action, \'\') <> \'baseline\'
                  LIMIT 1'
            );
            $chk->bind_param('s', $songId);
            $chk->execute();
            $recent = (bool)$chk->get_result()->fetch_row();
            $chk->close();
            if ($recent) { return null; }
        }

        /* #1743 — chain PreviousData from the immediately preceding revision row's
           NewData (verbatim, whatever shape it is stored in — see the doc-block
           above). NULL when there is no prior row for this song at all, OR when
           the prior row's own NewData was itself NULL (fetch_row() returning a
           row whose single column is null already collapses to that). */
        $prev = $db->prepare(
            'SELECT NewData FROM tblSongRevisions
              WHERE SongId = ?
              ORDER BY Id DESC
              LIMIT 1'
        );
        $prev->bind_param('s', $songId);
        $prev->execute();
        $prevRow = $prev->get_result()->fetch_row();
        $prev->close();
        $previousData = $prevRow !== null ? $prevRow[0] : null;

        $snapshot = ed2_buildSongSnapshot($db, $songId);
        /* #1601 / D-144 — the saved copy also lists the translation links (outward from this song), so
           a person can see what they were; a restore never changes them (the normaliser says so). */
        if ($snapshot !== null && _songTranslationsTableExists($db)) {
            $snapshot['translations'] = array_map(
                static fn(array $t): array => ['songId' => $t['songId'], 'language' => $t['language']],
                songTranslationsPanelList($db, $songId)
            );
        }
        $newData  = $snapshot !== null ? json_encode($snapshot, JSON_UNESCAPED_UNICODE) : null;
        /* A caller that needs the copy to exist must not get an empty one. */
        if ($strict && !is_string($newData)) { throw new \RuntimeException('No copy of the song could be made.'); }

        $rev = $db->prepare(
            'INSERT INTO tblSongRevisions (SongId, UserId, Action, PreviousData, NewData, Status)
             VALUES (?, ?, ?, ?, ?, "approved")'
        );
        $rev->bind_param('sisss', $songId, $userId, $actionTag, $previousData, $newData);
        $rev->execute();
        $newRevId = (int)$db->insert_id;
        $rev->close();
        return $newRevId;
    } catch (\Throwable $_e) {
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }
        /* #1601 / D-144 — a caller that needs the copy to EXIST (the safety copy a restore
           takes first) passes $strict and gets the error instead of a quiet nothing. */
        if ($strict) { throw $_e; }
        /* #1679 A1 — the ONE exception this must NOT swallow. Every caller runs
           this INSIDE its own transaction, immediately before commit(); a MySQL
           error that already rolled that transaction back (deadlock victim) turns
           the swallow into a FALSE SUCCESS — commit() then succeeds trivially and
           the endpoint answers ok:true naming a songId that does not exist. The
           songbook-move case is the sharpest instance: songRelocate() carefully
           re-throws those codes from its own best-effort step, and this catch,
           two lines later, ate them again. The test is the shared predicate, not
           a copy of the code list (rule #35). */
        if (songRelocateIsTransactionFatal($_e)) { throw $_e; }
        /* swallow — auditing must not break the edit */
        return null;
    }
}

/**
 * Allocate a server-owned canonical SongId for a NEW numberless song:
 * `<ABBR>-<NNNNNN>` (6-digit per-songbook sequence; fits VARCHAR(20); same
 * grammar as official `<ABBR>-<NNNN>`). Call INSIDE a transaction — the source
 * of truth is the live data (no counter table), locked FOR UPDATE.
 */
function ed2_allocateSongId(\mysqli $db, string $abbr): string {
    /* @disabled-visible: id-allocation (#1765) — the MAX(SongId) scan must span
       every song in the book regardless of public disabled state so a newly
       minted id never collides with an existing (possibly hidden) song. */
    $abbr = strtoupper(trim($abbr));
    /* Allow-list: abbreviation is [A-Z0-9]{1,10}; this validates the only value
       that ends up in the REGEXP fragment below. */
    if (!preg_match('/^[A-Z0-9]{1,10}$/', $abbr)) {
        throw new \RuntimeException('Invalid songbook abbreviation for id allocation.');
    }
    $prefix    = $abbr . '-';
    $regex     = '^' . $abbr . '-[0-9]+$';
    $tailStart = strlen($prefix) + 1;   // 1-based SUBSTRING position

    /* @deleted-visible: id MINT SEED (#1694) — a soft-deleted song keeps its
       SongId reserved (the row still holds the UNIQUE key), so the sequence
       seed must see it or the mint would propose a taken id and 500 on the
       duplicate key. songRelocateIdTaken() below is unfiltered for the same
       reason. */
    $stmt = $db->prepare(
        'SELECT SongId FROM tblSongs
          WHERE SongbookAbbr = ? AND SongId REGEXP ?
          ORDER BY CAST(SUBSTRING(SongId, ?) AS UNSIGNED) DESC
          LIMIT 1 FOR UPDATE'
    );
    $stmt->bind_param('ssi', $abbr, $regex, $tailStart);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();

    $next = ($row && isset($row['SongId'])) ? ((int)substr((string)$row['SongId'], strlen($prefix)) + 1) : 1;

    /* Skip any already-taken value (a numbered song could occupy the range).
       #1679 A9 — "taken" is the SHARED songRelocateIdTaken(), which also asks
       tblSongRedirects. This loop used to probe tblSongs only, so a brand-new
       song could be handed an id that a live redirect still forwards away from;
       getSongById() matches exactly before it consults the redirect layer, so an
       old bookmark then resolves to a DIFFERENT song — 200 OK with the wrong
       content, which is worse than the 404 the redirect existed to prevent.
       The 6-digit tail here (vs the mint's 4) is why the CHECK is shared and the
       loop is not. */
    for ($i = 0; $i < 8; $i++) {
        $candidate = sprintf('%s-%06d', $abbr, $next);
        if (!songRelocateIdTaken($db, $candidate)) { return $candidate; }
        $next++;
    }
    throw new \RuntimeException('Could not allocate a unique SongId.');
}

/**
 * Keep a copy of a song as it was before its FIRST change (#1601, D-173).
 *
 * ELI5: the history list saves a song AFTER each change. A song nobody had ever edited therefore
 * had no copy of its original words once you changed it. This saves that copy first.
 *
 * DETAILED: the old editor stored the pre-edit song in `PreviousData`; ed2_touchRevision() leaves
 * that NULL when there is no earlier row. So, for a song with no history, one forced and strict
 * `baseline` row is written and COMMITTED before the action runs (a spare copy left behind by a
 * write that then fails is harmless; a change with no copy is not). UserId is NULL: nobody made
 * that state, so it must not count as anybody's edit. The song row is locked while we look, so
 * two first edits at once cannot save the second person's copy after the first one's change.
 * Throws when the copy cannot be saved.
 */
function ed2_ensureBaselineRevision(\mysqli $db, string $songId): void
{
    $has = static function () use ($db, $songId): bool {
        $q = $db->prepare('SELECT 1 FROM tblSongRevisions WHERE SongId = ? LIMIT 1');
        $q->bind_param('s', $songId);
        $q->execute();
        $found = (bool)$q->get_result()->fetch_row();
        $q->close();
        return $found;
    };
    if ($has() || !ed2_songExists($db, $songId)) { return; }
    $db->begin_transaction();
    try {
        /* @deleted-visible: a write by direct id (#1694), same posture as ed2_songExists(). */
        /* @disabled-visible: same reasoning, one predicate over (#1765). */
        $lock = $db->prepare('SELECT SongId FROM tblSongs WHERE SongId = ? LIMIT 1 FOR UPDATE');
        $lock->bind_param('s', $songId);
        $lock->execute();
        $lock->get_result()->fetch_row();
        $lock->close();
        if (!$has()) { ed2_touchRevision($db, $songId, null, 'baseline', true, true); }
        $db->commit();
    } catch (\Throwable $e) {
        try { $db->rollback(); } catch (\Throwable $_r) { /* already closed */ }
        throw $e;
    }
}

/**
 * Write one credit row (a writer, composer and so on) and register the person.
 *
 * ELI5: add or rename one name on a song, without listing the same person twice.
 *
 * DETAILED: the caller holds the transaction, then saves the revision. With a
 * credit id the row is renamed; without one, a row for the same name is reused
 * (#1744-A5). `$table` must come from ED2_CREDIT_TABLES, never from input.
 *
 * @param array<string,mixed> $entry creditEntryNormalise() result.
 * @return array{creditId:int, oldName:string, registryPersonId:int}
 */
function ed2_creditApply(\mysqli $db, string $songId, string $table, int $creditId, string $name, array $entry): array {
    $oldName = '';
    if ($creditId > 0) {
        /* #1843 — capture the spelling this credit row held BEFORE the
           edit, FOR UPDATE (serialises overlapping debounced upserts on
           the same row), so the post-commit reap can clean up the junk
           registry row an earlier partial keystroke ("Joh" → "John")
           minted. */
        $old = $db->prepare("SELECT Name FROM `{$table}` WHERE Id = ? AND SongId = ? FOR UPDATE");
        $old->bind_param('is', $creditId, $songId);
        $old->execute();
        $oldRow = $old->get_result()->fetch_row();
        $old->close();
        $oldName = $oldRow ? (string)$oldRow[0] : '';

        $u = $db->prepare("UPDATE `{$table}` SET Name = ? WHERE Id = ? AND SongId = ?");
        $u->bind_param('sis', $name, $creditId, $songId);
        $u->execute();
        $u->close();
    } else {
        /* #1744-A5 — same-name dedup, mirroring the v1 whole-song
           save's $seenCredit set (manage/editor/save_song_core.php,
           #1178): a "new credit" call for a name that ALREADY sits
           in this role's table for this song must update the
           existing row's spelling rather than insert a duplicate
           link — a client accumulation bug (or a curator re-adding
           a name that autocomplete already offered) would otherwise
           list the same person twice in the same role. Scoped to
           (songId, table) exactly like v1's per-role-key
           $seenCredit reset.
           ELI5: before adding "John Newton" as a Writer, check
           whether this song already HAS a Writer named that —
           if so, just touch up the existing row instead of adding
           a second one.
           Case-insensitive comparison comes for free from the
           table's utf8mb4_unicode_ci collation (schema.sql) — the
           SAME bare `WHERE Name = ?` idiom
           registerMusicianByName() already uses against
           tblMusicians (includes/musician_helpers.php) — never a
           second, re-forked name-matching rule (rule #22).
           `FOR UPDATE` serialises this against a concurrent
           debounced add for the same name, the same reason the
           $creditId > 0 branch above locks its row. */
        $dupe = $db->prepare("SELECT Id, Name FROM `{$table}` WHERE SongId = ? AND Name = ? FOR UPDATE");
        $dupe->bind_param('ss', $songId, $name);
        $dupe->execute();
        $dupeRow = $dupe->get_result()->fetch_assoc();
        $dupe->close();

        if ($dupeRow) {
            $creditId = (int)$dupeRow['Id'];
            $oldName  = (string)$dupeRow['Name'];

            $u = $db->prepare("UPDATE `{$table}` SET Name = ? WHERE Id = ? AND SongId = ?");
            $u->bind_param('sis', $name, $creditId, $songId);
            $u->execute();
            $u->close();
        } else {
            $i = $db->prepare("INSERT INTO `{$table}` (SongId, Name) VALUES (?, ?)");
            $i->bind_param('ss', $songId, $name);
            $i->execute();
            $creditId = (int)$db->insert_id;
            $i->close();
        }
    }
    /* #960 — the ACTUAL regression fix: promote the name into the
       tblMusicians registry in the SAME transaction as the
       role-table write, so a v2 credit save can never leave the two
       out of sync (the pre-#960 bug: this endpoint wrote Name-only
       to the role table and never touched the registry at all). */
    $registryPersonId = musicianPromote($db, $name, [
        'first'   => $entry['first'],
        'surname' => $entry['surname'],
        'suffix'  => $entry['suffix'],
    ]);
    return ['creditId' => $creditId, 'oldName' => $oldName, 'registryPersonId' => $registryPersonId];
}

/**
 * Remove one credit row. The caller holds the transaction.
 *
 * ELI5: take one name off a song and say which name it was.
 *
 * @return array{deleted:int, oldName:string}
 */
function ed2_creditRemove(\mysqli $db, string $songId, string $table, int $creditId): array {
    /* #1843 — capture the credited name before deleting the row so the
       post-commit reap can clean up the junk registry row it minted. */
    $nameSel = $db->prepare("SELECT Name FROM `{$table}` WHERE Id = ? AND SongId = ?");
    $nameSel->bind_param('is', $creditId, $songId);
    $nameSel->execute();
    $nameRow = $nameSel->get_result()->fetch_row();
    $nameSel->close();
    $oldName = $nameRow ? (string)$nameRow[0] : '';

    $d = $db->prepare("DELETE FROM `{$table}` WHERE Id = ? AND SongId = ?");
    $d->bind_param('is', $creditId, $songId);
    $d->execute();
    $deleted = $d->affected_rows;
    $d->close();
    return ['deleted' => (int)$deleted, 'oldName' => $oldName];
}
