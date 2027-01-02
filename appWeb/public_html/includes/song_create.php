<?php

declare(strict_types=1);

/**
 * iHymns — the one INSERT that creates a new, empty song row in the v2 editor
 * (#2137 review, #2132)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * "New song" and "Duplicate song" in the v2 editor both start by inserting a
 * bare row: an id, a title, a songbook. This file is that insert, in one
 * place, and it always says what the new song's language is: `und`, "not
 * known yet".
 *
 * WHY (#2137 review)
 * ------------------
 * The insert used to leave the Language column out, so the column's default
 * applied — and on a server that has not yet run the "Song language: default
 * to not known (und)" card, that default is still `en`. Every song created
 * there was quietly recorded as English: a guess that looks like a fact
 * (policy LANG-003). Writing the value explicitly makes the result the same
 * on every server, whatever its default. (Duplicate then copies the source
 * song's real language over this, through ed2_applySongSnapshot().)
 *
 * The PublicId permalink is minted when that column exists (#1343-B) and left
 * out when it does not, exactly as the two inserts this replaces did; and the
 * row's permanent IL-id is minted straight after the insert (#1860 go-live,
 * ilidStampNewRow() — a no-op on an install without that column), which the
 * two callers used to do themselves. One place creates the row, so one place
 * stamps it (tests/php/test-ilid-golive.php checks every such insert).
 *
 * @see appWeb/public_html/manage/editor/api2.php  create_song, duplicate_song
 * @see tests/php/test-song-create-language.php     (run against the old column default)
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_public_id.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'ilyrics_id.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';

/**
 * Insert a new song row whose language is not known yet.
 *
 * Runs inside the caller's transaction; throws what mysqli throws.
 *
 * @param \mysqli $db
 * @param string  $songId          Already allocated (ed2_allocateSongId()).
 * @param string  $title
 * @param string  $normalizedTitle ed2_normalizeTitle($title).
 * @param string  $songbookAbbr
 */
function songbookAbbrAsStored(\mysqli $db, string $abbr): string
{
    /* ELI5: a songbook may be written "Misc". Typing or sending "MISC" still
       finds it (the database ignores capitals), so a new song must be stored with
       the songbook's own spelling, or it shows up as a second, unknown book. */
    /* @disabled-visible: song creation (#1765) — a publicly disabled book is
       still a valid place for an admin to create a song. */
    $stmt = $db->prepare('SELECT Abbreviation FROM tblSongbooks WHERE Abbreviation = ? LIMIT 1');
    $stmt->bind_param('s', $abbr);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_row();
    $stmt->close();
    return $row ? (string)$row[0] : $abbr;
}

function songInsertNewRow(\mysqli $db, string $songId, string $title, string $normalizedTitle, string $songbookAbbr): void
{
    $songbookAbbr = songbookAbbrAsStored($db, $songbookAbbr);
    $language = mediaLanguageOrUnknown(null);   // a brand-new song: nobody has said yet → und
    if (songPublicId_columnReady($db)) {
        $publicId = songPublicId_mintUnique($db);
        $ins = $db->prepare(
            'INSERT INTO tblSongs (SongId, PublicId, Title, NormalizedTitle, SongbookAbbr, Language) VALUES (?, ?, ?, ?, ?, ?)'
        );
        $ins->bind_param('ssssss', $songId, $publicId, $title, $normalizedTitle, $songbookAbbr, $language);
    } else {
        $ins = $db->prepare(
            'INSERT INTO tblSongs (SongId, Title, NormalizedTitle, SongbookAbbr, Language) VALUES (?, ?, ?, ?, ?)'
        );
        $ins->bind_param('sssss', $songId, $title, $normalizedTitle, $songbookAbbr, $language);
    }
    $ins->execute();
    $ins->close();
    /* #1860 go-live — the song's permanent IL-id (ILS…), minted AFTER the row
       exists (see ilidStampNewRow()'s own doc comment for why never inside
       the INSERT). */
    ilidStampNewRow($db, 'song', $songId, 'SongId');
}

/**
 * Check and tidy the body of `create_song_from_draft` (#2287, #2288, plan P9).
 *
 * ELI5: a new song is first only a draft in the editor. When the person presses
 * Save for the first time, the browser sends the whole draft in one go. This
 * function is the front door for it: it trims the words, refuses nonsense, and
 * keeps ONLY the five parts of a song we know about, so a browser cannot slip
 * extra fields into the database through the draft.
 *
 * Detail: pure (no database, no globals), so tests can call it. It returns either
 * `['ok' => true, ...]` with the tidy values, or `['ok' => false, 'status' => int,
 * 'reason' => string, 'error' => string]`. Callers branch on the status and the
 * `reason` word, never on the sentence (rule #35). Songbook existence and "number
 * already used" need the database, so they are checked by the caller inside the
 * transaction.
 *
 * Limits (so one request cannot be huge): title 500 characters, 20 alternative
 * titles, 200 sections.
 *
 * @param array<string,mixed> $body
 * @return array<string,mixed>
 */
function songDraftNormalise(array $body): array
{
    $fail = static fn(int $status, string $reason, string $error): array
        => ['ok' => false, 'status' => $status, 'reason' => $reason, 'error' => $error];

    $abbr = strtoupper(trim((string)($body['songbook'] ?? '')));
    if ($abbr === '' || mb_strlen($abbr) > 10) {
        return $fail(400, 'songbook_required', 'Choose a songbook.');
    }

    $title = mb_substr(trim((string)($body['title'] ?? '')), 0, 500);
    if ($title === '') { $title = 'New Song'; }

    $number = null;
    $rawNumber = $body['number'] ?? null;
    if ($rawNumber !== null && $rawNumber !== '') {
        if (!is_int($rawNumber) && !(is_string($rawNumber) && ctype_digit($rawNumber))) {
            return $fail(422, 'number_invalid', 'The song number must be a whole number of 1 or more.');
        }
        $number = (int)$rawNumber;
        if ($number < 1 || $number > 2147483647) {
            return $fail(422, 'number_invalid', 'The song number must be a whole number of 1 or more.');
        }
    }

    $altTitles = [];
    $rawAlts = $body['altTitles'] ?? [];
    if (!is_array($rawAlts) || count($rawAlts) > 20) {
        return $fail(422, 'alt_titles_invalid', 'At most 20 alternative titles can be saved with a new song.');
    }
    foreach ($rawAlts as $alt) {
        if (!is_string($alt)) { return $fail(422, 'alt_titles_invalid', 'Alternative titles must be text.'); }
        $alt = trim($alt);
        if ($alt !== '' && !in_array($alt, $altTitles, true)) { $altTitles[] = $alt; }
    }

    /* Only these five parts of the snapshot are accepted (the shape
       ed2_buildSongSnapshot() produces); anything else is dropped. */
    $snapshot = [];
    $rawSnap  = $body['snapshot'] ?? [];
    if (!is_array($rawSnap)) { return $fail(422, 'snapshot_invalid', 'The draft could not be read.'); }
    foreach (['song', 'credits'] as $key) {
        if (isset($rawSnap[$key])) {
            if (!is_array($rawSnap[$key])) { return $fail(422, 'snapshot_invalid', 'The draft could not be read.'); }
            $snapshot[$key] = $rawSnap[$key];
        }
    }
    foreach (['components', 'tags', 'links'] as $key) {
        if (isset($rawSnap[$key])) {
            if (!is_array($rawSnap[$key]) || count($rawSnap[$key]) > 200) {
                return $fail(422, 'snapshot_invalid', 'The draft could not be read.');
            }
            $snapshot[$key] = array_values($rawSnap[$key]);
        }
    }
    /* A language code the site cannot read is refused, never stored as typed or cut short (#2137).
       The shared helper judges text only, so the shape is checked first. */
    $isTag = static fn($v): bool => $v === null || is_string($v);
    foreach ($snapshot['components'] ?? [] as $component) {
        if (!is_array($component)) { continue; }
        $lines = $component['languages'] ?? null;
        if (!$isTag($component['language'] ?? null)
            || ($lines !== null && (!is_array($lines) || count(array_filter($lines, $isTag)) !== count($lines)))) {
            return $fail(422, 'language_invalid', 'A language in the draft could not be read.');
        }
    }
    $refusal = mediaLanguageFirstRefusalInComponents($snapshot['components'] ?? null);
    if ($refusal !== null) { return $fail(422, 'language_invalid', $refusal); }

    /* The identity is decided here, never by the browser's copy of it. */
    $song = isset($snapshot['song']) && is_array($snapshot['song']) ? $snapshot['song'] : [];
    /* TitleTyped is the server's to write (D-232): songCreateFromDraft() sets it. */
    unset($song['SongId'], $song['SongbookAbbr'], $song['IsDeleted'], $song['PublicId'], $song['TitleTyped']);
    /* The song's own language decides how its title is cased, so it is checked and
       tidied first. None given = leave the column at its default. */
    $language = $song['Language'] ?? null;
    if (!$isTag($language)) { return $fail(422, 'language_invalid', 'The language of the song could not be read.'); }
    $language = $language === null ? null : mediaLanguageTagForStorage($language);
    if ($language === false) { return $fail(422, 'language_invalid', 'The language of the song could not be read.'); }
    if ($language === null) { unset($song['Language']); } else { $song['Language'] = $language; }
    /* #2544, D-227: the title is put into Title Case HERE, before it feeds the
       snapshot, so applying the draft cannot undo the conversion. A ticked
       draft keeps what was typed. */
    $asTyped = !empty($body['titleAsTyped']) || !empty($song['TitleAsTyped']);
    $typed   = $title;
    $title   = songTitleForSave($title, (string)($song['Language'] ?? ''), $asTyped);
    unset($song['TitleAsTyped']);
    if ($asTyped) { $song['TitleAsTyped'] = 1; }
    $song['Title']  = $title;
    $song['Number'] = $number;
    $snapshot['song'] = $song;

    return ['ok' => true, 'songbook' => $abbr, 'title' => $title, 'typedTitle' => $typed, 'titleAsTyped' => $asTyped,
        'number' => $number, 'altTitles' => $altTitles, 'snapshot' => $snapshot];
}

/**
 * Save a whole new song from a checked draft (#1766 step 3e).
 *
 * ELI5: the editor's first Save and book import's "accept" both make a song
 * here, so the two cannot drift apart.
 *
 * Detail: moved out of api2's `create_song_from_draft`. **The caller owns the
 * transaction**: on a refusal (`ok` false) or anything thrown it must roll
 * back; on success it commits, then calls songCreateAfterCommit(), recounts
 * the songbook and writes its own log line. `$draft` is the answer of songDraftNormalise().
 *
 * @param array<string,mixed> $draft
 * @param array{strictRevision?:bool,numberedId?:bool} $opts
 *   strictRevision: the first history copy must be saved, or this throws.
 *   numberedId: use the usual `ABBR-0123` id when the number is known and that
 *   id is free, otherwise the normal next one.
 * @return array<string,mixed> `['ok' => true, 'songId' => string, 'title' => string as saved]`, or
 *   `['ok' => false, 'status', 'reason', 'error', 'existingSongId'?]`
 */
function songCreateFromDraft(\mysqli $db, array $draft, ?int $userId, array $opts = []): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_editor_core.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_alt_titles.php';
    $abbr   = (string)$draft['songbook'];
    $title  = (string)$draft['title'];
    $number = $draft['number'];

    /* @disabled-visible: admin editor API (#1765) — a publicly-disabled
       book is still a valid admin create target (same as create_song). */
    $sb = $db->prepare('SELECT Abbreviation FROM tblSongbooks WHERE Abbreviation = ? LIMIT 1');
    $sb->bind_param('s', $abbr);
    $sb->execute();
    $sbOk = (bool)$sb->get_result()->fetch_row();
    $sb->close();
    if (!$sbOk) {
        return ['ok' => false, 'status' => 400, 'reason' => 'songbook_not_found', 'error' => "Songbook '{$abbr}' not found."];
    }

    if ($number !== null) {
        /* The (songbook, number) pair is deliberately NOT unique in the
           schema, so this is a race guard, not a constraint: FOR UPDATE
           makes two saves of the same number take turns. */
        /* @deleted-visible: slot occupancy — a hidden (soft-deleted) song still holds its number, so a
           new song cannot take it and then clash the moment the hidden one is restored (same rule as
           the Missing Numbers list). */
        $nt = $db->prepare('SELECT SongId FROM tblSongs WHERE SongbookAbbr = ? AND Number = ? LIMIT 1 FOR UPDATE');
        $nt->bind_param('si', $abbr, $number);
        $nt->execute();
        $takenRow = $nt->get_result()->fetch_row();
        $nt->close();
        if ($takenRow) {
            return ['ok' => false, 'status' => 409, 'reason' => 'number_taken', 'existingSongId' => (string)$takenRow[0],
                'error' => "Song {$number} already exists in {$abbr}."];
        }
    }

    if (!empty($draft['titleAsTyped']) && !songTitleAsTypedReady($db)) {
        return ['ok' => false, 'status' => 409, 'reason' => 'not_migrated',
            'error' => 'This site has not run the "Title Case song titles" card yet, so capitals cannot be kept as typed.'];
    }

    $songId = null;
    if (!empty($opts['numberedId']) && $number !== null) {
        $usual = sprintf('%s-%04d', $abbr, $number);   // $abbr is upper case here, as every song ID prefix is
        if (strlen($usual) <= 20 && !songRelocateIdTaken($db, $usual, true)) { $songId = $usual; }   // an import: D-268
    }
    $songId ??= ed2_allocateSongId($db, $abbr);

    /* #2544, D-232 — what to save, and the typed wording to keep beside it. Decided
       here, with the database, because it depends on whether this site can keep it. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_title_store.php';
    $save  = songTitleToSave($db, 'tblSongs', (string)$draft['typedTitle'],
        (string)($draft['snapshot']['song']['Language'] ?? ''), !empty($draft['titleAsTyped']));
    $title = $save['title'];
    $draft['snapshot']['song']['Title']      = $title;
    $draft['snapshot']['song']['TitleTyped'] = $save['typed'];

    songInsertNewRow($db, $songId, $title, ed2_normalizeTitle($title), $abbr);   // also mints the IL-id (#1860)
    if (!empty($opts['numberedId'])) {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_redirects.php';
        songRedirectReleaseRemoved($db, $songId);
    }
    ed2_applySongSnapshot($db, $songId, $draft['snapshot'], true);
    foreach ($draft['altTitles'] as $altTitle) {
        songAltTitleAdd($db, $songId, (string)$altTitle, null, null);
    }
    $strict = !empty($opts['strictRevision']);
    ed2_touchRevision($db, $songId, $userId, 'create', $strict, $strict);
    return ['ok' => true, 'songId' => $songId, 'title' => $title, 'songbook' => songbookAbbrAsStored($db, $abbr)];
}

/**
 * What a new song needs once it is safely saved.
 *
 * ELI5: work out the "may be out of copyright from year N" hint from its writers
 * (a hint only: it confirms nothing, #2280), and file the song in its Work by its
 * CCLI number and ISWC (#2604; the browser's own later request is not relied on).
 * It never fails the save: both swallow their own errors, so this must run after
 * the commit (#1862).
 */
function songCreateAfterCommit(\mysqli $db, string $songId): void
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_editor_core.php';
    ed2_songWorkAutolink($db, $songId);
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_suggest.php';
    pdRecomputeForSong($db, $songId);
}
