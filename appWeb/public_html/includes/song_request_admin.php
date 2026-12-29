<?php

declare(strict_types=1);

/**
 * iHymns — song-request updates: the ONE core (#2300, plan phase W13)
 * ============================================================================
 *
 * ELI5
 * ----
 * A person asks for a song. A curator answers. This file is the single place that
 * (a) lets a curator change a request, (b) tells the person who asked, and (c) shows
 * the person their own requests. The staff page and the API both call it, so they
 * cannot behave differently (rule #22), and the private staff notes can only leave
 * through one door that does not know how to send them.
 *
 * Detailed
 * --------
 *  - THE GATE is the `review_song_requests` permission, checked INSIDE the core with
 *    userHasEntitlement() (never a typed role list: a site that changed its
 *    permissions would otherwise let the page and the API disagree - rule #1587).
 *  - TWO TEXT BOXES, TWO COLUMNS: `AdminNotes` (private, staff only) and
 *    `MessageToRequester` (shown to the person). The requester functions below never
 *    select `AdminNotes`; the email template is handed an explicit short list of
 *    fields, so a private note cannot reach a reply or an email by accident.
 *  - THE SONG IS CHECKED: a "resolved song" must exist and not be hidden or deleted
 *    (songVisibleSql). The person only gets "Open song" when they may see that song
 *    themselves (rule #57: public-domain rules, same helpers the rest of the site uses).
 *  - TELLING THE PERSON happens only on a REAL change (a different status, or a new
 *    non-empty message), only when the person ticked "Tell me when this changes" AND
 *    left an email, and at most once per change: a conditional UPDATE of NotifiedAt
 *    "claims" the change before anything is sent, so a second call for the same change
 *    finds the claim taken and sends nothing. Signed-in people also get a bell notice.
 *  - UN-MIGRATED INSTALLS: the five new columns are probed once (songRequestColsReady).
 *    Without them everything behaves as before; asking to save a message then answers
 *    409 `not_ready` (rule #35: status plus reason word, never a sentence).
 *  - EVERY result is `{ok, status (HTTP), reason (machine word), message (plain words)}`.
 *
 * @see https://www.php.net/manual/en/mysqli-stmt.bind-param.php
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'entitlements.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';

/** The status words a request may hold (VARCHAR vocabulary, rule #20). */
const SONG_REQUEST_STATUSES = ['pending', 'reviewed', 'added', 'declined'];

/** The one permission that lets someone review requests (the page and the API both use it). */
const SONG_REQUEST_ENTITLEMENT = 'review_song_requests';

/** Longest private note / message we store. */
const SONG_REQUEST_NOTES_MAX   = 4000;
const SONG_REQUEST_MESSAGE_MAX = 2000;

/**
 * Do the five W13 columns exist yet? Probed once per request, never throws.
 */
function songRequestColsReady(\mysqli $db): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    try {
        $stmt = $db->prepare(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSongRequests'
                AND COLUMN_NAME IN ('MessageToRequester','NotifyRequester','StatusChangedAt','RequesterSeenAt','NotifiedAt')"
        );
        $stmt->execute();
        $n = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        $ready = ($n === 5);
    } catch (\Throwable $e) {
        $ready = false;
    }
    return $ready;
}

/** May this role review song requests? The permission, never a typed list. */
function songRequestStaffMayReview(?string $role): bool
{
    return userHasEntitlement(SONG_REQUEST_ENTITLEMENT, $role);
}

/** @return array{ok:bool,status:int,reason:string,message:string} */
function songRequestResult(bool $ok, int $status, string $reason, string $message, array $extra = []): array
{
    return ['ok' => $ok, 'status' => $status, 'reason' => $reason, 'message' => $message] + $extra;
}

/** Cut to a length on a character boundary. */
function songRequestClip(string $s, int $max): string
{
    return mb_substr(trim($s), 0, $max);
}

/**
 * The tick is only honoured with a usable email (the form disables it otherwise;
 * this is the server's own answer, and clients read it back).
 */
function songRequestNotifyFlag(bool $ticked, string $email): int
{
    return ($ticked && trim($email) !== '' && filter_var(trim($email), FILTER_VALIDATE_EMAIL) !== false) ? 1 : 0;
}

/**
 * Record the person's "tell me" choice on a new request. Returns what was stored.
 * No-op (0) on an un-migrated install.
 */
function songRequestStoreNotify(\mysqli $db, int $requestId, bool $ticked, string $email): int
{
    $flag = songRequestNotifyFlag($ticked, $email);
    if ($flag === 1 && $requestId > 0 && songRequestColsReady($db)) {
        try {
            $stmt = $db->prepare('UPDATE `tblSongRequests` SET `NotifyRequester` = 1 WHERE `Id` = ?');
            $stmt->bind_param('i', $requestId);
            $stmt->execute();
            $stmt->close();
        } catch (\Throwable $e) {
            error_log('[song_request_admin] notify flag: ' . $e->getMessage());
            return 0;
        }
    }
    return $flag === 1 && songRequestColsReady($db) ? 1 : 0;
}

/* =========================================================================
 * STAFF SIDE
 * ========================================================================= */

/**
 * Does this song exist and is it visible (not hidden or soft-deleted)?
 */
function songRequestSongExists(\mysqli $db, string $songId): bool
{
    /* @disabled-visible: admin surface - a curator may resolve a request to a song in a disabled songbook (same as the page this replaced).
       @pd-scope-exempt: staff check that a resolved song exists; staff are not shown public-domain-filtered lists. */
    $stmt = $db->prepare('SELECT 1 FROM `tblSongs` WHERE `SongId` = ? AND ' . songVisibleSql($db, '') . ' LIMIT 1');
    $stmt->bind_param('s', $songId);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_row() !== null;
    $stmt->close();
    return $found;
}

/**
 * The ONE staff update. Called by manage/requests.php and by the API.
 *
 * $in keys (an ABSENT key means "leave as it is"):
 *   status (string, required), adminNotes (string), messageToRequester (string),
 *   resolvedSongId (string; '' clears it)
 *
 * @param array<string,mixed> $in
 * @return array{ok:bool,status:int,reason:string,message:string,changed?:bool,notified?:bool,emailed?:bool}
 */
function songRequestStaffUpdate(\mysqli $db, ?string $actorRole, int $actorUserId, int $requestId, array $in): array
{
    if (!songRequestStaffMayReview($actorRole)) {
        return songRequestResult(false, 403, 'forbidden', 'You do not have permission to review song requests.');
    }
    $newStatus = trim((string)($in['status'] ?? ''));
    if ($requestId <= 0 || !in_array($newStatus, SONG_REQUEST_STATUSES, true)) {
        return songRequestResult(false, 400, 'invalid_request', 'A valid request and status are needed.');
    }
    $ready = songRequestColsReady($db);
    $hasMsg = array_key_exists('messageToRequester', $in);
    if ($hasMsg && !$ready && trim((string)$in['messageToRequester']) !== '') {
        return songRequestResult(false, 409, 'not_ready', 'Messages to requesters need the latest database update.');
    }

    try {
        $sel = $ready
            ? 'SELECT `Id`, `Title`, `Status`, `AdminNotes`, `ResolvedSongId`, `UserId`, `ContactEmail`, `MessageToRequester`, `NotifyRequester`
                 FROM `tblSongRequests` WHERE `Id` = ?'
            : 'SELECT `Id`, `Title`, `Status`, `AdminNotes`, `ResolvedSongId`, `UserId`, `ContactEmail`
                 FROM `tblSongRequests` WHERE `Id` = ?';
        $stmt = $db->prepare($sel);
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $old = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$old) {
            return songRequestResult(false, 404, 'not_found', 'That request could not be found.');
        }

        $notes    = array_key_exists('adminNotes', $in) ? songRequestClip((string)$in['adminNotes'], SONG_REQUEST_NOTES_MAX) : (string)$old['AdminNotes'];
        $oldMsg   = $ready ? trim((string)($old['MessageToRequester'] ?? '')) : '';
        $message  = $hasMsg ? songRequestClip((string)$in['messageToRequester'], SONG_REQUEST_MESSAGE_MAX) : $oldMsg;

        $resolved = $old['ResolvedSongId'] !== null ? (string)$old['ResolvedSongId'] : null;
        if (array_key_exists('resolvedSongId', $in)) {
            $want = trim((string)$in['resolvedSongId']);
            if ($want === '') {
                $resolved = null;
            } else {
                if (!songRequestSongExists($db, $want)) {
                    return songRequestResult(false, 422, 'song_not_found', 'That song could not be found.');
                }
                $resolved = $want;
            }
        }

        $statusChanged  = $newStatus !== (string)$old['Status'];
        $messageChanged = $hasMsg && $message !== $oldMsg;
        $realChange     = $ready && ($statusChanged || $messageChanged);

        if ($ready) {
            $msgOrNull = $message === '' ? null : $message;
            $stmt = $db->prepare(
                'UPDATE `tblSongRequests`
                    SET `Status` = ?, `AdminNotes` = ?, `ResolvedSongId` = ?, `MessageToRequester` = ?,
                        `StatusChangedAt` = IF(?, UTC_TIMESTAMP(), `StatusChangedAt`),
                        `RequesterSeenAt` = IF(?, NULL, `RequesterSeenAt`)
                  WHERE `Id` = ?'
            );
            $flag = $realChange ? 1 : 0;
            $stmt->bind_param('ssssiii', $newStatus, $notes, $resolved, $msgOrNull, $flag, $flag, $requestId);
        } else {
            $stmt = $db->prepare('UPDATE `tblSongRequests` SET `Status` = ?, `AdminNotes` = ?, `ResolvedSongId` = ? WHERE `Id` = ?');
            $stmt->bind_param('sssi', $newStatus, $notes, $resolved, $requestId);
        }
        $stmt->execute();
        $stmt->close();
    } catch (\Throwable $e) {
        error_log('[song_request_admin] update: ' . $e->getMessage());
        return songRequestResult(false, 500, 'server_error', 'The request could not be saved.');
    }

    $told = ['notified' => false, 'emailed' => false];
    if ($realChange && ($statusChanged || $message !== '')) {
        $told = songRequestTellRequester($db, $requestId);
    }

    return songRequestResult(true, 200, 'updated', 'Request #' . $requestId . ' updated.', ['changed' => $realChange] + $told);
}

/**
 * Tell the person about a change: at most once per change.
 *
 * Needs the tick (NotifyRequester = 1). The email also needs a usable address; a signed-in
 * person also gets a bell notice. The change is CLAIMED first (NotifiedAt moves forward only
 * if it is behind StatusChangedAt), so calling this twice for one change sends nothing the
 * second time. Reads only the fields the person may see: never AdminNotes.
 *
 * @return array{notified:bool,emailed:bool}
 */
function songRequestTellRequester(\mysqli $db, int $requestId): array
{
    $none = ['notified' => false, 'emailed' => false];
    if (!songRequestColsReady($db)) {
        return $none;
    }
    try {
        $stmt = $db->prepare(
            'UPDATE `tblSongRequests` SET `NotifiedAt` = UTC_TIMESTAMP()
              WHERE `Id` = ? AND `NotifyRequester` = 1 AND `StatusChangedAt` IS NOT NULL
                AND (`NotifiedAt` IS NULL OR `NotifiedAt` < `StatusChangedAt`)'
        );
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $claimed = $stmt->affected_rows === 1;
        $stmt->close();
        if (!$claimed) {
            return $none;
        }

        $stmt = $db->prepare(
            'SELECT `Title`, `Status`, `MessageToRequester`, `UserId`, `ContactEmail`
               FROM `tblSongRequests` WHERE `Id` = ?'
        );
        $stmt->bind_param('i', $requestId);
        $stmt->execute();
        $r = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$r) {
            return $none;
        }

        $title   = preg_replace('/[\r\n\t]+/', ' ', (string)$r['Title']) ?? '';
        $status  = (string)$r['Status'];
        $message = trim((string)($r['MessageToRequester'] ?? ''));
        $bodyLine = songRequestStatusSentence($status) . ($message !== '' ? ' Message from the curators: ' . $message : '');

        $notified = false;
        $userId = $r['UserId'] !== null ? (int)$r['UserId'] : 0;
        if ($userId > 0) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'notifications.php';
            $notified = notifyUser($db, $userId, 'song_request_update', 'Update on your song request: ' . $title, $bodyLine, '/request');
        }

        $emailed = false;
        $to = trim((string)$r['ContactEmail']);
        if ($to !== '' && filter_var($to, FILTER_VALIDATE_EMAIL) !== false) {
            require_once __DIR__ . DIRECTORY_SEPARATOR . 'EmailService.php';
            if (EmailService::isConfigured()) {
                $res = EmailService::sendTemplate('song-request-update', $to, [
                    'title'   => $title,
                    'status'  => $status,
                    'message' => $message,
                    'link'    => songRequestAbsoluteUrl('/request'),
                ]);
                $emailed = $res->ok;
            }
        }
        return ['notified' => $notified, 'emailed' => $emailed];
    } catch (\Throwable $e) {
        error_log('[song_request_admin] tell: ' . $e->getMessage());
        return $none;
    }
}

/** One plain sentence for a status (used by the bell notice and the email). */
function songRequestStatusSentence(string $status): string
{
    switch ($status) {
        case 'reviewed': return 'A curator has looked at your request.';
        case 'added':    return 'Your request has been added.';
        case 'declined': return 'We were not able to add this one.';
        case 'pending':  return 'Your request is waiting to be looked at.';
        default:         return 'Your request was updated.';
    }
}

/** Absolute link for the email (the bell notice uses the local path). */
function songRequestAbsoluteUrl(string $path): string
{
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($host === '' || !preg_match('/^[A-Za-z0-9.\-:]+$/', $host)) {
        return $path;
    }
    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    return ($https ? 'https://' : 'http://') . $host . $path;
}

/* =========================================================================
 * REQUESTER SIDE
 * ========================================================================= */

/**
 * The person's own requests, in the shape they are allowed to see. NEVER selects AdminNotes.
 *
 * `canOpenSong` is true only for an Added request whose song this person may see (exists, not
 * hidden, and passes the public-domain rule for THIS viewer); `resolvedSongId` is withheld
 * otherwise, so a hidden song's id is not handed out.
 *
 * @return list<array<string,mixed>>
 */
function songRequestListForPerson(\mysqli $db, int $userId): array
{
    $ready = songRequestColsReady($db);
    $sql = 'SELECT `Id`, `Title`, `Songbook`, `SongNumber`, `Language`, `Details`, `Status`, `ResolvedSongId`, `CreatedAt`, `UpdatedAt`'
         . ($ready ? ', `MessageToRequester`, `NotifyRequester`, `StatusChangedAt`, `RequesterSeenAt`' : '')
         . ' FROM `tblSongRequests` WHERE `UserId` = ? ORDER BY `CreatedAt` DESC LIMIT 200';
    $stmt = $db->prepare($sql);
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();

    $ids = [];
    foreach ($rows as $r) {
        if ((string)$r['Status'] === 'added' && $r['ResolvedSongId'] !== null && (string)$r['ResolvedSongId'] !== '') {
            $ids[] = (string)$r['ResolvedSongId'];
        }
    }
    $openable = songRequestOpenableSongIds($db, $ids);

    $out = [];
    foreach ($rows as $r) {
        $sid = $r['ResolvedSongId'] !== null ? (string)$r['ResolvedSongId'] : '';
        $can = $sid !== '' && (string)$r['Status'] === 'added' && isset($openable[$sid]);
        $changedAt = $ready ? ($r['StatusChangedAt'] ?? null) : null;
        $seenAt    = $ready ? ($r['RequesterSeenAt'] ?? null) : null;
        $msg       = $ready ? trim((string)($r['MessageToRequester'] ?? '')) : '';
        $out[] = [
            'id'                 => (int)$r['Id'],
            'title'              => (string)$r['Title'],
            'songbook'           => (string)$r['Songbook'],
            'songNumber'         => (string)$r['SongNumber'],
            'language'           => (string)$r['Language'],
            'details'            => (string)$r['Details'],
            'status'             => (string)$r['Status'],
            'resolvedSongId'     => $can ? $sid : null,
            'canOpenSong'        => $can,
            'messageToRequester' => $msg === '' ? null : $msg,
            'updated'            => $changedAt !== null && ($seenAt === null || $seenAt < $changedAt),
            'notifyRequester'    => $ready && (int)($r['NotifyRequester'] ?? 0) === 1,
            'createdAt'          => (string)$r['CreatedAt'],
            'updatedAt'          => (string)$r['UpdatedAt'],
        ];
    }
    return $out;
}

/**
 * Of these song ids, the ones THIS viewer may open: they exist, are not hidden or deleted, and
 * pass the public-domain rule (rule #57). Fails closed: an error means none.
 *
 * @param  string[] $ids
 * @return array<string,true>
 */
function songRequestOpenableSongIds(\mysqli $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter($ids, static fn($v) => $v !== '')));
    if ($ids === []) {
        return [];
    }
    try {
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'songbook_visibility.php';
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
        $ok = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            $ph = implode(',', array_fill(0, count($chunk), '?'));
            /* The same three predicates the rest of the site uses for "may this viewer see this song":
               not hidden or deleted, not in a disabled songbook, and the public-domain rule (rule #57). */
            $stmt = $db->prepare(
                'SELECT s.`SongId` FROM `tblSongs` s WHERE s.`SongId` IN (' . $ph . ') AND '
                . songVisibleSql($db, 's') . ' AND ' . songServableSql($db, 's') . ' AND ' . songAudienceSql($db, 's')
            );
            $stmt->bind_param(str_repeat('s', count($chunk)), ...$chunk);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_row()) {
                $ok[(string)$row[0]] = true;
            }
            $stmt->close();
        }
        return $ok;
    } catch (\Throwable $e) {
        error_log('[song_request_admin] openable: ' . $e->getMessage());
        return [];
    }
}

/**
 * The person opened their updates: clear the "Updated" dot. Only ever touches their own rows.
 * $ids empty = all of theirs. Returns how many rows changed.
 *
 * @param int[] $ids
 */
function songRequestMarkSeen(\mysqli $db, int $userId, array $ids = []): int
{
    if (!songRequestColsReady($db) || $userId <= 0) {
        return 0;
    }
    $ids = array_slice(array_values(array_unique(array_filter(array_map('intval', $ids), static fn($v) => $v > 0))), 0, 200);
    try {
        if ($ids === []) {
            $stmt = $db->prepare('UPDATE `tblSongRequests` SET `RequesterSeenAt` = UTC_TIMESTAMP() WHERE `UserId` = ? AND `StatusChangedAt` IS NOT NULL');
            $stmt->bind_param('i', $userId);
        } else {
            $ph = implode(',', array_fill(0, count($ids), '?'));
            $stmt = $db->prepare('UPDATE `tblSongRequests` SET `RequesterSeenAt` = UTC_TIMESTAMP() WHERE `UserId` = ? AND `StatusChangedAt` IS NOT NULL AND `Id` IN (' . $ph . ')');
            $stmt->bind_param('i' . str_repeat('i', count($ids)), $userId, ...$ids);
        }
        $stmt->execute();
        $n = $stmt->affected_rows;
        $stmt->close();
        return max(0, (int)$n);
    } catch (\Throwable $e) {
        error_log('[song_request_admin] seen: ' . $e->getMessage());
        return 0;
    }
}

/**
 * The staff listing for the API (and a place the page may reuse). Includes AdminNotes: STAFF ONLY.
 *
 * @return array{ok:bool,status:int,reason:string,message:string,requests?:list<array<string,mixed>>}
 */
function songRequestStaffList(\mysqli $db, ?string $actorRole, string $statusFilter = ''): array
{
    if (!songRequestStaffMayReview($actorRole)) {
        return songRequestResult(false, 403, 'forbidden', 'You do not have permission to review song requests.');
    }
    $ready = songRequestColsReady($db);
    $sql = 'SELECT r.`Id` AS id, r.`Title` AS title, r.`Songbook` AS songbook, r.`SongNumber` AS songNumber,
                   r.`Language` AS language, r.`Details` AS details, r.`ContactEmail` AS contactEmail,
                   r.`Status` AS status, r.`AdminNotes` AS adminNotes, r.`ResolvedSongId` AS resolvedSongId,
                   r.`CreatedAt` AS createdAt, r.`UpdatedAt` AS updatedAt, u.`Username` AS submittedBy'
         . ($ready ? ', r.`MessageToRequester` AS messageToRequester, r.`NotifyRequester` AS notifyRequester, r.`StatusChangedAt` AS statusChangedAt' : '')
         . ' FROM `tblSongRequests` r LEFT JOIN `tblUsers` u ON u.`Id` = r.`UserId`'
         . ($statusFilter !== '' ? ' WHERE r.`Status` = ?' : '')
         . ' ORDER BY r.`CreatedAt` DESC LIMIT 200';
    $stmt = $db->prepare($sql);
    if ($statusFilter !== '') {
        $stmt->bind_param('s', $statusFilter);
    }
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
    return songRequestResult(true, 200, 'ok', 'ok', ['requests' => $rows]);
}

/**
 * What to store as a song request's language (#2134).
 *
 * ELI5: the person may type a code (`pt-BR`), words ("Welsh") or nothing. Nothing is
 * "not known" (`und`), never English. A code is tidied; words are kept as typed.
 * Nothing is ever cut short, because a cut value can read as a different language:
 * anything too long for the column is stored as `und` and handed back as a note for
 * the request's details.
 *
 * @param mixed $typed The raw `language` value from the request.
 * @return array{language:string, note:string} note is '' unless the words did not fit
 */
function songRequestLanguage(mixed $typed): array
{
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'media_language.php';
    $text = is_string($typed) ? trim($typed) : '';
    try {
        $tag = $text === '' ? null : mediaLanguageTagForStorage($text);
    } catch (\RuntimeException $e) {
        error_log('[song request language] ' . $e->getMessage());
        $tag = false;   /* the shared rules are missing: keep what was typed, unchecked (report-only free text) */
    }
    if (is_string($tag)) {
        return ['language' => $tag, 'note' => ''];
    }
    if ($text === '') {
        return ['language' => IHYMNS_LANGUAGE_UNKNOWN, 'note' => ''];
    }
    if (mb_strlen($text) <= IHYMNS_LANGUAGE_TAG_MAX_LENGTH) {
        return ['language' => $text, 'note' => ''];
    }
    return ['language' => IHYMNS_LANGUAGE_UNKNOWN, 'note' => 'Language as typed: ' . mb_substr($text, 0, 200)];
}
