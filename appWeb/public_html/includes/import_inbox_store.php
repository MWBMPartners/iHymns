<?php

declare(strict_types=1);

/**
 * iHymns — the book import inbox: putting runs, pages and songs in (#1766 step 3d)
 * Copyright (c) 2026 MWBM Partners Ltd.
 *
 * ELI5: a "run" is one go at reading a book. Its pages and the songs cut from
 * them are stored here. Nothing is stored for a book nobody has checked, sending
 * the same thing twice does no harm, and a second reading never throws away work
 * a person has done.
 *
 * Every storing function asks importSourceIsOpen() inside its own transaction.
 * Permissions are the caller's job (`import_scanned_books`, D-172).
 *
 * Plan: docs/plans/book-import-inbox-1766.md section 4.4.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(403);
    exit('Access denied.');
}

require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_inbox.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'import_draft.php'; /* also loads the splitters and the scorer */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_match_index.php';   /* songMatchLoad() */
require_once __DIR__ . DIRECTORY_SEPARATOR . 'site_ready.php';

const IMPORT_CLAIM_MINUTES     = 15;
const IMPORT_PAGES_PER_CALL    = 20;
const IMPORT_PIECES_PER_RUN    = 2000;
/* A new piece that shares only a title or number with an older one must also
   share this much of its words before it may retire it. */
const IMPORT_SAME_WORDS_SHARE  = 0.5;
/* How many stored songs one piece is compared with (#2441). */
const IMPORT_MATCH_CANDIDATES  = 20;
/* A new piece with fewer words than this share of an older item's is much
   shorter, and retires nothing. */
const IMPORT_MUCH_SHORTER_SHARE = 0.75;
const IMPORT_PAGE_TEXT_MAX     = 4000000; /* bytes, for the words and for the word positions */

function _importNotChecked(): array
{
    return importRefusal(409, 'not_checked', 'Nothing can be stored until the book has been checked.');
}

/** Run work on one run: source held and checked first, then the run held. */
function _importWithRun(\mysqli $db, int $runId, callable $work): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $noRun = importRefusal(404, 'no_run', 'That reading of the book does not exist.');
    $s = $db->prepare('SELECT `SourceId` FROM `tblImportRuns` WHERE `Id` = ?');
    $s->bind_param('i', $runId);
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    if ($row === null) { return $noRun; }
    $sourceId = (int)$row[0];

    return importTransaction($db, static function () use ($db, $runId, $sourceId, $work, $noRun): array {
        if (!importSourceIsOpen($db, $sourceId)) { return _importNotChecked(); }
        $s = $db->prepare('SELECT * FROM `tblImportRuns` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $runId);
        $s->execute();
        $run = $s->get_result()->fetch_assoc();
        $s->close();
        return $run ? $work($run) : $noRun;
    });
}

/** ELI5: a claimed run listens only to the holder of its key. */
function _importClaimRefusal(array $run, ?string $claimKey): ?array
{
    if ($run['ClaimKeyHash'] === null) { return null; }
    if ($claimKey !== null && hash_equals((string)$run['ClaimKeyHash'], hash('sha256', $claimKey))) { return null; }
    return importRefusal(409, 'claim_lost', 'Someone else has taken over this reading.');
}

/**
 * @param array{route?:string,engine?:string,splitter?:string,clientRef?:string,pageFrom?:?int,pageTo?:?int,oneAtATime?:bool} $data
 *   `oneAtATime` refuses (409 `already_reading`, with its `runId`) when another reading of this source is open.
 */
function importRunStart(\mysqli $db, int $sourceId, array $data, int $userId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $route = (string)($data['route'] ?? '');
    $ref = (string)($data['clientRef'] ?? '');
    $from = isset($data['pageFrom']) ? (int)$data['pageFrom'] : null;
    $to = isset($data['pageTo']) ? (int)$data['pageTo'] : null;
    if (!in_array($route, IMPORT_RUN_ROUTES, true) || preg_match('/^[A-Za-z0-9-]{16,36}$/', $ref) !== 1
        || ($from !== null && $from < 1) || ($to !== null && ($to < 1 || ($from !== null && $to < $from)))) {
        return importRefusal(422, 'bad_run', 'The reading could not be started with those details.');
    }
    $engine = mb_substr((string)($data['engine'] ?? ''), 0, 100);
    $splitter = mb_substr((string)($data['splitter'] ?? ''), 0, 40);

    /* #2459: a site without the switch-on rule could show a half-imported book. */
    try {
        $notReady = siteReadyMissing($db, 'import_guard');
    } catch (\Throwable $e) {
        error_log('[import inbox] site check: ' . $e->getMessage());
        return importRefusal(500, 'check_failed', 'We could not check the other sites. Nothing was started.');
    }
    if ($notReady !== []) {
        return importRefusal(409, 'sites_not_ready', siteReadySentence($notReady), ['sites' => $notReady]);
    }

    $alone = ($data['oneAtATime'] ?? false) === true;
    return importTransaction($db, static function () use ($db, $sourceId, $route, $engine, $splitter, $ref, $from, $to, $userId, $alone): array {
        if (!importSourceIsOpen($db, $sourceId)) { return _importNotChecked(); }
        if ($alone) {
            /* The source row is held, so nobody else can start one while we look. */
            $s = $db->prepare("SELECT `Id` FROM `tblImportRuns` WHERE `SourceId` = ? AND `ClientRef` <> ?
                                  AND `Status` IN ('queued', 'running') ORDER BY `Id` LIMIT 1 FOR UPDATE");
            $s->bind_param('is', $sourceId, $ref);
            $s->execute();
            $open = $s->get_result()->fetch_row();
            $s->close();
            if ($open !== null) {
                return importRefusal(409, 'already_reading', 'This book is already being read.', ['runId' => (int)$open[0]]);
            }
        }
        $s = $db->prepare('INSERT INTO `tblImportRuns` (`SourceId`, `Route`, `Engine`, `Splitter`, `ClientRef`, `PageFrom`, `PageTo`, `StartedBy`)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE `Id` = LAST_INSERT_ID(`Id`)');
        $s->bind_param('issssiii', $sourceId, $route, $engine, $splitter, $ref, $from, $to, $userId);
        $s->execute();
        $created = $s->affected_rows === 1;
        $runId = (int)$db->insert_id;
        $s->close();
        return importAnswer(200, ['runId' => $runId, 'created' => $created]);
    });
}

/** ELI5: "this run is mine for the next 15 minutes". The key is shown once; only its fingerprint is kept. */
function importRunClaim(\mysqli $db, int $runId): array
{
    return _importWithRun($db, $runId, static function (array $run) use ($db, $runId): array {
        if (in_array($run['Status'], ['finished', 'cancelled'], true)) {
            return importRefusal(409, 'run_closed', 'That reading has already ended.');
        }
        $held = $db->query('SELECT COALESCE((SELECT `ClaimedUntil` > UTC_TIMESTAMP() FROM `tblImportRuns` WHERE `Id` = ' . $runId . '), 0)')->fetch_row();
        if ($run['ClaimKeyHash'] !== null && (int)$held[0] === 1) {
            return importRefusal(409, 'claimed', 'Someone else is doing this reading.');
        }
        $key = bin2hex(random_bytes(32));
        $hash = hash('sha256', $key);
        $minutes = IMPORT_CLAIM_MINUTES;
        $s = $db->prepare("UPDATE `tblImportRuns` SET `ClaimKeyHash` = ?, `ClaimedUntil` = UTC_TIMESTAMP() + INTERVAL ? MINUTE,
                `Status` = 'running' WHERE `Id` = ?");
        $s->bind_param('sii', $hash, $minutes, $runId);
        $s->execute();
        $s->close();
        return importAnswer(200, ['runId' => $runId, 'claimKey' => $key]);
    });
}

/**
 * ELI5: stop a reading that will not finish. Pages already stored stay.
 *
 * DETAILED: this does not ask whether the book is still checked: an abandoned
 * reading stops the songbook being switched on, so it must be possible to end it
 * after the check is taken back. It stores no words.
 *
 * @param string $status 'failed' or 'cancelled'
 */
function importRunEnd(\mysqli $db, int $runId, string $status, string $why, int $userId): array
{
    if (!importInboxReady($db)) { return importNotReady(); }
    $noRun = importRefusal(404, 'no_run', 'That reading of the book does not exist.');
    if (!in_array($status, ['failed', 'cancelled'], true)) {
        return importRefusal(422, 'bad_run', 'A reading can only be ended as failed or cancelled.');
    }
    $why = mb_substr($why, 0, 500);
    $s = $db->prepare('SELECT `SourceId` FROM `tblImportRuns` WHERE `Id` = ?');
    $s->bind_param('i', $runId);
    $s->execute();
    $row = $s->get_result()->fetch_row();
    $s->close();
    if ($row === null) { return $noRun; }
    $sourceId = (int)$row[0];

    return importTransaction($db, static function () use ($db, $runId, $sourceId, $status, $why, $noRun): array {
        if (importSourceLock($db, $sourceId) === null) { return $noRun; }
        $s = $db->prepare('SELECT `Status` FROM `tblImportRuns` WHERE `Id` = ? FOR UPDATE');
        $s->bind_param('i', $runId);
        $s->execute();
        $run = $s->get_result()->fetch_row();
        $s->close();
        if ($run === null) { return $noRun; }
        if ($run[0] === 'finished') { return importRefusal(409, 'run_closed', 'That reading has already finished.'); }
        if (in_array($run[0], ['queued', 'running'], true)) {
            $s = $db->prepare('UPDATE `tblImportRuns` SET `Status` = ?, `ErrorText` = ?, `FinishedAt` = UTC_TIMESTAMP(),
                    `ClaimKeyHash` = NULL, `ClaimedUntil` = NULL WHERE `Id` = ?');
            $s->bind_param('ssi', $status, $why, $runId);
            $s->execute();
            $s->close();
        }
        return importAnswer(200, ['runId' => $runId]);
    });
}

/**
 * ELI5: a picture reference is a name inside the Archive item, never a web
 * address or a way out of its folder (the server fetches it later).
 */
function _importRemoteRefOk(mixed $ref): bool
{
    if (!is_string($ref) || !mb_check_encoding($ref, 'UTF-8')) { return false; }
    $ref = trim($ref);
    return mb_strlen($ref, 'UTF-8') <= 500
        && preg_match('~^[a-z][a-z0-9+.-]*:|^/|\\\\|[\x00-\x1F\x7F]|(^|/)\.\.?(/|$)~i', $ref) !== 1;
}

/**
 * ELI5: keep what was read on up to 20 pages.
 *
 * @param list<array{page?:int,text?:string,words?:?array,confidence?:?float,printedLabel?:?string,remoteRef?:?string}> $pages
 */
function importPageStore(\mysqli $db, int $runId, array $pages, ?string $claimKey = null): array
{
    $bad = importRefusal(422, 'bad_pages', 'The pages could not be read.');
    if ($pages === [] || count($pages) > IMPORT_PAGES_PER_CALL) { return $bad; }
    $rows = [];
    foreach ($pages as $p) {
        $number = is_array($p) ? (int)($p['page'] ?? 0) : 0;
        $text = is_array($p) && is_string($p['text'] ?? null) ? $p['text'] : null;
        if ($number < 1 || $text === null || !mb_check_encoding($text, 'UTF-8')) { return $bad; }
        $words = null;
        if (isset($p['words'])) {
            $words = json_encode($p['words'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($words === false) { return $bad; }
        }
        if (strlen($text) > IMPORT_PAGE_TEXT_MAX || strlen((string)$words) > IMPORT_PAGE_TEXT_MAX) { return $bad; }
        $confidence = isset($p['confidence']) && is_numeric($p['confidence']) ? max(0.0, min(1.0, (float)$p['confidence'])) : null;
        $label = $p['printedLabel'] ?? '';
        $remote = $p['remoteRef'] ?? '';
        if (!is_scalar($label) || !mb_check_encoding((string)$label, 'UTF-8') || !_importRemoteRefOk($remote)) { return $bad; }
        $label = trim((string)$label) === '' ? null : mb_substr(trim((string)$label), 0, 20);
        $remote = trim($remote) === '' ? null : trim($remote);
        $rows[] = [$number, $text, $words, $confidence, $label, $remote, hash('sha256', $text . "\0" . (string)$words)];
    }

    return _importWithRun($db, $runId, static function (array $run) use ($db, $runId, $rows, $claimKey): array {
        $closed = in_array($run['Status'], ['finished', 'cancelled'], true);
        if (!$closed && ($lost = _importClaimRefusal($run, $claimKey)) !== null) { return $lost; }
        $sourceId = (int)$run['SourceId'];
        $stored = 0;
        $already = 0;
        foreach ($rows as [$number, $text, $words, $confidence, $label, $remote, $sha]) {
            $s = $db->prepare('INSERT INTO `tblImportPages` (`SourceId`, `PageNumber`, `PrintedLabel`, `RemoteRef`)
                VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE `Id` = LAST_INSERT_ID(`Id`),
                    `PrintedLabel` = COALESCE(NULLIF(`PrintedLabel`, \'\'), VALUES(`PrintedLabel`)),
                    `RemoteRef` = COALESCE(NULLIF(`RemoteRef`, \'\'), VALUES(`RemoteRef`))');
            $s->bind_param('iiss', $sourceId, $number, $label, $remote);
            $s->execute();
            $pageId = (int)$db->insert_id;
            $s->close();

            $s = $db->prepare('SELECT `Sha256` FROM `tblImportPageTexts` WHERE `PageId` = ? AND `RunId` = ? FOR UPDATE');
            $s->bind_param('ii', $pageId, $runId);
            $s->execute();
            $have = $s->get_result()->fetch_row();
            $s->close();
            if ($have !== null) {
                if ($have[0] !== $sha) {
                    return importRefusal(409, 'page_differs', 'That page was already sent with different words. Nothing was changed.', ['page' => $number]);
                }
                $already++;
                continue;
            }
            if ($closed) { return importRefusal(409, 'run_closed', 'That reading has already ended.'); }
            $s = $db->prepare('INSERT INTO `tblImportPageTexts` (`PageId`, `RunId`, `PageText`, `WordsJson`, `Confidence`, `Sha256`)
                VALUES (?, ?, ?, ?, ?, ?)');
            $s->bind_param('iissds', $pageId, $runId, $text, $words, $confidence, $sha);
            $s->execute();
            $s->close();
            $stored++;
        }
        if (!$closed) {
            $minutes = IMPORT_CLAIM_MINUTES;
            $s = $db->prepare("UPDATE `tblImportRuns` SET `Status` = 'running',
                    `PagesDone` = (SELECT COUNT(*) FROM `tblImportPageTexts` WHERE `RunId` = ?),
                    `ClaimedUntil` = IF(`ClaimKeyHash` IS NULL, NULL, UTC_TIMESTAMP() + INTERVAL ? MINUTE) WHERE `Id` = ?");
            $s->bind_param('iii', $runId, $minutes, $runId);
            $s->execute();
            $s->close();
        }
        return importAnswer(200, ['stored' => $stored, 'alreadyHad' => $already]);
    });
}

/** Do two page spans share a page? Unknown pages share nothing. */
function _importPagesOverlap(?int $aFrom, ?int $aTo, ?int $bFrom, ?int $bTo): bool
{
    return $aFrom !== null && $bFrom !== null && $aFrom <= ($bTo ?? $bFrom) && $bFrom <= ($aTo ?? $aFrom);
}

/**
 * ELI5: what should probably happen to each piece. Only a suggestion; a person decides.
 *
 * DETAILED: each piece is compared, words and all (importMatchOutcome()), with
 * every song of the target book that shares its title, first line or number, and
 * with the old title scorer's strong choice (a misread title), up to
 * IMPORT_MATCH_CANDIDATES. The songs are loaded once for the whole run, so the
 * number of queries does not grow with the number of pieces.
 *
 * @param list<array> $drafts
 * @return list<array{action:string,songId:?string,score:?float,flags:list<string>,matches:list<array>}>
 */
function _importPropose(\mysqli $db, int $sourceId, array $drafts): array
{
    $none = ['action' => 'unsure', 'songId' => null, 'score' => null, 'flags' => [], 'matches' => []];
    /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
    $s = $db->prepare('SELECT b.`Abbreviation` FROM `tblImportSources` s JOIN `tblSongbooks` b ON b.`Id` = s.`TargetSongbookId` WHERE s.`Id` = ?');
    $s->bind_param('i', $sourceId);
    $s->execute();
    $book = $s->get_result()->fetch_row();
    $s->close();
    if ($book === null || $drafts === []) { return array_fill(0, count($drafts), $none); }
    $abbr = (string)$book[0];

    $firstLineOf = static fn(array $d): string => (string)($d['components'][0]['lines'][0] ?? '');
    $candidates = array_map(static fn(array $d): array => ['rawTitle' => $d['title'], 'firstLine' => $firstLineOf($d)], $drafts);
    $features = iaRecSongFeatures($db, $abbr);
    $scored = iaRecScoreCandidates($candidates, $features)['candidates'];

    /* The book's songs, found by exact title, loose title, first line and number. */
    $exact = $title = $first = $byNumber = $numberOf = [];
    foreach ($features as $f) {
        $id = (string)$f['songId'];
        $numberOf[$id] = $f['number'];
        if ($f['normExact'] !== '') { $exact[$f['normExact']][] = $id; }
        if ($f['normTitle'] !== '') { $title[$f['normTitle']][] = $id; }
        if ($f['normFirstLine'] !== '') { $first[$f['normFirstLine']][] = $id; }
        if ($f['number'] !== null) { $byNumber[$f['number']][] = $id; }
    }
    $s = $db->prepare("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongAlternativeTitles'");
    $s->execute();
    $hasOther = $s->get_result()->fetch_row() !== null;
    $s->close();
    if ($hasOther) {
        /* Removed songs are not in $numberOf, so their other titles are passed over. */
        /* @disabled-visible: staff import (#1766) — a hidden book is the normal target of a new import. */
        /* @pd-scope-exempt: staff import matching; nothing here is served to the public. */
        $s = $db->prepare('SELECT a.`SongId`, a.`Title` FROM `tblSongAlternativeTitles` a JOIN `tblSongs` s ON s.`SongId` = a.`SongId`
            WHERE s.`SongbookAbbr` = ? AND ' . songVisibleSql($db, 's'));
        $s->bind_param('s', $abbr);
        $s->execute();
        foreach ($s->get_result()->fetch_all(MYSQLI_NUM) as [$id, $other]) {
            $exact[ihymns_normalize_title((string)$other)][] = (string)$id;
            $title[ihymns_sim_normalise((string)$other)][] = (string)$id;
        }
        $s->close();
    }
    unset($exact[''], $title['']);

    $wanted = [];
    foreach ($drafts as $i => $d) {
        $best = in_array($scored[$i]['verdict'], ['exact', 'strong'], true) ? [(string)$scored[$i]['bestSongId']] : [];
        $wanted[$i] = array_slice(array_values(array_unique(array_merge(
            $exact[ihymns_normalize_title((string)$d['title'])] ?? [],
            $best,
            $title[ihymns_sim_normalise((string)$d['title'])] ?? [],
            $first[ihymns_sim_normalise($firstLineOf($d))] ?? [],
            $d['number'] === null ? [] : ($byNumber[$d['number']] ?? []),
        ))), 0, IMPORT_MATCH_CANDIDATES);
    }
    $songs = [];
    foreach (array_chunk(array_values(array_unique(array_merge([], ...$wanted))), SONG_MATCH_BATCH) as $chunk) {
        $songs += songMatchLoad($db, $chunk);
    }
    foreach ($songs as $id => $song) { $songs[$id]['number'] = $numberOf[(string)$id] ?? null; }

    $out = [];
    foreach ($drafts as $i => $d) {
        $found = importMatchOutcome($d, array_intersect_key($songs, array_flip($wanted[$i])));
        if ($found['action'] === null) {
            /* Nothing matches by title, first line or words. */
            $gap = $scored[$i]['verdict'] === 'gap';
            $songId = $gap ? null : $scored[$i]['bestSongId'];
            $found = ['action' => $gap ? 'new_song' : 'unsure', 'songId' => $songId,
                'score' => $songId === null ? null : (float)$scored[$i]['bestScore']] + $found;
        }
        $out[] = $found;
    }
    return $out;
}

/**
 * ELI5: store every song cut from one reading, all together or not at all.
 *
 * @param list<array> $pieces  the splitters' candidates, with `bodyLines`
 * @param array{claimKey?:?string,dropped?:?array,splitter?:string} $options
 */
function importItemsStore(\mysqli $db, int $runId, array $pieces, array $options = []): array
{
    $bad = importRefusal(422, 'bad_pieces', 'The songs found in that reading could not be read.');
    if (count($pieces) > IMPORT_PIECES_PER_RUN) { return $bad; }
    $text = static fn($v): bool => is_string($v) && mb_check_encoding($v, 'UTF-8');
    foreach ($pieces as $piece) {
        if (!is_array($piece) || !is_array($piece['bodyLines'] ?? null)) { return $bad; }
        $doubtful = $piece['doubtful'] ?? [];
        if (!is_array($doubtful)) { return $bad; }
        $number = $piece['headingNumber'] ?? '';
        $rawLines = $piece['rawLines'] ?? [];
        if (!is_array($rawLines)) { return $bad; }
        $strings = [...array_values($piece['bodyLines']), ...array_values($rawLines), ...array_values($doubtful),
            $piece['rawTitle'] ?? '', is_int($number) ? '' : $number];
        if (count(array_filter($strings, $text)) !== count($strings)) { return $bad; }
    }
    $pieces = array_values($pieces);
    /* No song was found, but words were read: keep them as one flagged item. */
    $leftover = $options['dropped']['leftover'] ?? [];
    if ($pieces === [] && is_array($leftover) && $leftover !== []) {
        if (count(array_filter($leftover, $text)) !== count($leftover)) { return $bad; }
        $pieces = [['rawTitle' => '', 'headingNumber' => null, 'bodyLines' => array_values($leftover), 'rawLines' => array_values($leftover)]];
    }

    return _importWithRun($db, $runId, static function (array $run) use ($db, $runId, $pieces, $options): array {
        if ($run['Status'] === 'finished') {
            $n = (int)$db->query('SELECT COUNT(*) FROM `tblImportItems` WHERE `FromItemId` IS NULL AND `RunId` = ' . $runId)->fetch_row()[0];
            return importAnswer(200, ['alreadyStored' => true, 'items' => $n, 'replaced' => 0]);
        }
        if ($run['Status'] === 'cancelled') { return importRefusal(409, 'run_closed', 'That reading has already ended.'); }
        if (($lost = _importClaimRefusal($run, $options['claimKey'] ?? null)) !== null) { return $lost; }
        $sourceId = (int)$run['SourceId'];

        /* What is already there, held so nobody edits it while we decide. */
        $s = $db->prepare("SELECT `Id`, `PageStart`, `PageEnd`, `SongNumber`, `TitleKey`, `MachineTitle`, `MachineJson`, `State`, `Version`, `CheckFlags`,
                `DraftJson`, `DraftJson` IS NOT NULL AS `HasDraft`, `FromItemId` FROM `tblImportItems` WHERE `SourceId` = ? AND `State` <> 'replaced' FOR UPDATE");
        $s->bind_param('i', $sourceId);
        $s->execute();
        $older = $s->get_result()->fetch_all(MYSQLI_ASSOC);
        $s->close();
        /* A piece a person made by splitting or joining is never "untouched". */
        $untouched = static fn(array $o): bool => $o['State'] === 'waiting' && $o['FromItemId'] === null
            && (int)$o['HasDraft'] === 0 && (int)$o['Version'] === 1;

        $drafts = [];
        $summaries = [];
        foreach ($pieces as $piece) {
            $d = importDraftFromMachine($piece);
            $d['doubtful'] = $piece['doubtful'] ?? null;
            $drafts[] = $d;
            $summaries[] = ['number' => $d['number'], 'titleKey' => ihymns_normalize_title($d['title']), 'textKey' => importDraftTextKey($d)];
        }
        /* The words of an older item, read the way they were first read. */
        $oldLines = static function (array $o): array {
            $sections = json_decode((string)$o['MachineJson'], true)['sections'] ?? [];
            return array_merge([], ...array_values(array_column((array)$sections, 'lines')));
        };
        $oldTextKey = static fn(array $o): string => importDraftTextKey(['components' => [['lines' => $oldLines($o)]]]);
        /* Work a person has done, so a second copy of the same song is pointed out. */
        $kept = [];
        foreach ($older as $o) {
            if ($untouched($o)) { continue; }
            $kept[] = ['number' => $o['SongNumber'] === null ? null : (int)$o['SongNumber'], 'titleKey' => (string)$o['TitleKey'], 'textKey' => $oldTextKey($o)];
            /* A split or joined piece keeps the whole machine text, so its own words are compared too. */
            if ($o['FromItemId'] !== null && $o['DraftJson'] !== null) {
                $mine = importDraftTextKey(json_decode((string)$o['DraftJson'], true) ?: []);
                $kept[] = ['number' => null, 'titleKey' => '', 'textKey' => $mine];
            }
        }

        $proposals = _importPropose($db, $sourceId, $drafts);
        $perPage = [];
        $spans = [];
        $added = []; /* per new piece: its item id and its check flags */
        foreach ($pieces as $i => $piece) {
            $d = $drafts[$i];
            $pageStart = isset($piece['pageGuess']) && (int)$piece['pageGuess'] > 0 ? (int)$piece['pageGuess'] : null;
            $pageEnd = $pageStart === null ? null : max($pageStart, (int)($piece['pageEnd'] ?? $pageStart));
            $others = $summaries;
            unset($others[$i]);
            $check = importItemCheck($d, [
                'previous' => $summaries[$i - 1] ?? null,
                'next'     => $summaries[$i + 1] ?? null,
                'others'   => array_merge(array_values($others), $kept),
            ], $proposals[$i]['songId'] === null ? null : $proposals[$i]);

            /* Book order: by page, then by place on that page, in steps of 1000. */
            $onPage = $perPage[$pageStart ?? 0] = ($perPage[$pageStart ?? 0] ?? 0) + 1;
            $sort = min($pageStart ?? 0, 40000) * 100000 + $onPage * 1000;
            $key = (string)($i + 1);
            $printed = $d['printedNumber'] === null ? null : mb_substr($d['printedNumber'], 0, 20);
            $number = $d['number'];
            $title = mb_substr($d['title'], 0, 500);
            $firstLine = mb_substr((string)($d['components'][0]['lines'][0] ?? ''), 0, 500);
            $text = implode("\n", $piece['rawLines'] ?? $piece['bodyLines']);
            $machine = json_encode(['sections' => $d['components'], 'hints' => $d['hints'], 'flags' => $d['flags'], 'doubtful' => $d['doubtful'], 'leftOut' => $d['leftOut']], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $titleKey = mb_substr($summaries[$i]['titleKey'], 0, 500);
            $flags = json_encode($check['flags'], JSON_THROW_ON_ERROR);
            ['action' => $action, 'songId' => $match, 'score' => $score, 'matches' => $matches] = $proposals[$i];
            $itemMeta = $matches === [] ? null : json_encode(['matches' => $matches], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $s = $db->prepare('INSERT INTO `tblImportItems` (`SourceId`, `RunId`, `PieceKey`, `SortOrder`, `PrintedNumber`, `SongNumber`,
                    `PageStart`, `PageEnd`, `MachineTitle`, `MachineFirstLine`, `MachineText`, `MachineJson`, `TitleKey`, `CheckResult`,
                    `CheckFlags`, `ProposedAction`, `MatchSongId`, `MatchScore`, `MetaJson`)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CONVERT(? USING utf8mb4), ?, ?, CONVERT(? USING utf8mb4), ?, ?, ?, CONVERT(? USING utf8mb4))');
            $s->bind_param('iisisiiisssssssssds', $sourceId, $runId, $key, $sort, $printed, $number, $pageStart, $pageEnd, $title,
                $firstLine, $text, $machine, $titleKey, $check['result'], $flags, $action, $match, $score, $itemMeta);
            $s->execute();
            $added[] = [(int)$db->insert_id, $check['flags']];
            $s->close();
            $spans[] = [$pageStart, $pageEnd, $number, $titleKey, $summaries[$i]['textKey'],
                ihymns_sim_words(array_merge([], ...array_column($d['components'], 'lines')))['phrases']];
        }

        /* Only now retire the older, untouched items this reading has read again. */
        $from = $run['PageFrom'] === null ? null : (int)$run['PageFrom'];
        $to = $run['PageTo'] === null ? null : (int)$run['PageTo'];
        /* Which new piece reads which older item again. One new piece retires at
           most one older item, the likeliest pairs first. */
        $inRun = [];
        $pairs = [];
        $held = []; /* alike, but not safe to retire: [older, new] */
        $wordCount = static fn(string $key): int => $key === '' ? 0 : count(explode(' ', $key));
        foreach ($older as $k => $o) {
            if (!$untouched($o)) { continue; }
            $start = $o['PageStart'] === null ? null : (int)$o['PageStart'];
            $end = $o['PageEnd'] === null ? $start : (int)$o['PageEnd'];
            /* Never one that reaches outside the pages this run read. */
            if (($from !== null && ($start === null || $start < $from)) || ($to !== null && ($end === null || $end > $to))) { continue; }
            $textKey = $oldTextKey($o);
            $phrases = ihymns_sim_words($oldLines($o))['phrases'];
            $inRun[$k] = false; /* were its pages read? */
            foreach ($spans as $j => [$a, $b, $number, $titleKey, $words, $newPhrases]) {
                /* Where both have pages they must overlap. When unsure, keep both. */
                $paged = $start !== null && $a !== null;
                $overlap = $paged && _importPagesOverlap($start, $end, $a, $b);
                $inRun[$k] = $inRun[$k] || $overlap || !$paged;
                if ($paged && !$overlap) { continue; }
                $sameWords = $textKey !== '' && $textKey === $words;
                $sameTitle = $o['TitleKey'] !== '' && $o['TitleKey'] === $titleKey;
                $sameNumber = $o['SongNumber'] !== null && $number !== null && (int)$o['SongNumber'] === $number;
                if (!$sameWords && !$sameTitle && !$sameNumber) { continue; }
                /* A title or a number alone is not enough: the words must be alike. */
                $shorter = min(count($phrases), count($newPhrases));
                $share = $shorter > 0 ? count(array_intersect_key($phrases, $newPhrases)) / $shorter : 0.0;
                if (!$sameWords && $share < IMPORT_SAME_WORDS_SHARE) { continue; }
                /* Another number, or far fewer words: keep both and ask a person. */
                if (($o['SongNumber'] !== null && $number !== null && (int)$o['SongNumber'] !== $number)
                    || $wordCount($words) < $wordCount($textKey) * IMPORT_MUCH_SHORTER_SHARE) {
                    $held[] = [$k, $j];
                    continue;
                }
                $pairs[] = [($sameWords ? 2.0 : $share) + ($sameTitle ? 0.02 : 0.0) + ($sameNumber ? 0.01 : 0.0), $k, $j];
            }
        }
        usort($pairs, static fn(array $x, array $y): int => $y[0] <=> $x[0]);
        $readAgainBy = [];
        $used = [];
        foreach ($pairs as [, $k, $j]) {
            if (isset($readAgainBy[$k]) || isset($used[$j])) { continue; }
            $readAgainBy[$k] = $j;
            $used[$j] = true;
        }

        /* The new piece of a held pair is pointed out; the older one is flagged below. */
        foreach ($held as [$k, $j]) {
            if (isset($readAgainBy[$k])) { continue; }
            [$id, $flags] = $added[$j];
            $list = json_encode(array_values(array_unique([...$flags, 'looks_repeated'])), JSON_THROW_ON_ERROR);
            $s = $db->prepare("UPDATE `tblImportItems` SET `CheckResult` = 'look', `CheckFlags` = CONVERT(? USING utf8mb4) WHERE `Id` = ?");
            $s->bind_param('si', $list, $id);
            $s->execute();
            $s->close();
        }

        $replaced = 0;
        $missed = 0;
        foreach ($older as $k => $o) {
            if (!isset($inRun[$k])) { continue; }
            $samePages = $inRun[$k];
            $readAgain = isset($readAgainBy[$k]);
            if (!$readAgain) {
                /* Its pages were read and it was not found: keep it and ask a person.
                   No new Version, so a later reading that finds it can still retire it. */
                if ($samePages) {
                    $old = json_decode((string)($o['CheckFlags'] ?? ''), true);
                    $list = json_encode(array_values(array_unique(array_merge(is_array($old) ? $old : [], ['not_read_again']))), JSON_THROW_ON_ERROR);
                    $id = (int)$o['Id'];
                    $s = $db->prepare("UPDATE `tblImportItems` SET `CheckResult` = 'look', `CheckFlags` = CONVERT(? USING utf8mb4) WHERE `Id` = ?");
                    $s->bind_param('si', $list, $id);
                    $s->execute();
                    $s->close();
                    $missed++;
                }
                continue;
            }
            $id = (int)$o['Id'];
            $db->query("UPDATE `tblImportItems` SET `State` = 'replaced', `Version` = `Version` + 1 WHERE `Id` = {$id}");
            $by = $run['StartedBy'] === null ? null : (int)$run['StartedBy'];
            $s = $db->prepare("INSERT INTO `tblImportItemEvents` (`ItemId`, `Action`, `FromState`, `ToState`, `MadeBy`, `MadeAt`)
                VALUES (?, 'replaced', 'waiting', 'replaced', ?, UTC_TIMESTAMP())");
            $s->bind_param('ii', $id, $by);
            $s->execute();
            $s->close();
            $replaced++;
        }

        $meta = json_decode((string)($run['MetaJson'] ?? ''), true) ?: [];
        if (is_array($options['dropped'] ?? null)) {
            $d = $options['dropped'];
            $meta['dropped'] = ['short' => (int)($d['short'] ?? 0), 'long' => (int)($d['long'] ?? 0),
                'overLimit' => (int)($d['overLimit'] ?? 0), 'pages' => array_values(array_map('intval', (array)($d['pages'] ?? [])))];
        }
        $metaJson = $meta === [] ? null : json_encode($meta, JSON_THROW_ON_ERROR);
        /* Which splitter cut the songs is only known once the whole book is read. */
        $splitter = mb_substr((string)($options['splitter'] ?? $run['Splitter']), 0, 40);
        $s = $db->prepare("UPDATE `tblImportRuns` SET `Status` = 'finished', `FinishedAt` = UTC_TIMESTAMP(), `ClaimKeyHash` = NULL,
                `ClaimedUntil` = NULL, `Splitter` = ?, `MetaJson` = CONVERT(? USING utf8mb4) WHERE `Id` = ?");
        $s->bind_param('ssi', $splitter, $metaJson, $runId);
        $s->execute();
        $s->close();

        return importAnswer(200, ['alreadyStored' => false, 'items' => count($pieces), 'replaced' => $replaced, 'notReadAgain' => $missed]);
    });
}
