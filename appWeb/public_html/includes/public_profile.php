<?php

declare(strict_types=1);

/**
 * iHymns — The optional public profile page (#2300, plan phase W12)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * A person may switch on a small public page at /profile/<handle>. It shows their display name, their
 * picture and the set lists they chose to show. It is OFF until they switch it on, and they pick the
 * handle (the name in the address). Anybody who is not allowed to see it (unknown handle, switched off,
 * hidden by an administrator) gets exactly the same "not found" answer, so nobody can tell which it is.
 *
 * ONE CORE (rule #22)
 * -------------------
 * The page fragment, the three API actions (`public_profile`, `public_profile_update`,
 * `admin_public_profile_hide`), the Settings card and `/manage/users` all call the functions here.
 * Nobody else writes `tblUserPublicProfiles`, and nothing else sets `tblSharedSetlists.ShowOnProfile`.
 *
 * WHAT A PUBLIC READER MAY SEE (an allow-list, never a deny-list)
 * ---------------------------------------------------------------
 * `publicProfileShapePublic()` is the only function that builds the public answer, and it copies named
 * fields into a fresh array. Anything else in a row (the account number, the email, the sign-in name,
 * the hidden reason, who hid it) cannot reach the reader because it is never copied. The picture is the
 * uploaded photo or initials: an outside-service picture is shown as initials here, because its address
 * holds a fingerprint of the person's email address, which should not be on a public page.
 *
 * SET LISTS
 * ---------
 * Only existing VIEW share links the person ticked "Show on my profile" (`ShowOnProfile`). Each one is
 * read through the share core (`sharedSetlistResolveWire()`, rule #40), which already refuses revoked
 * and expired links and gives the live set list. An edit link is never listed, whatever its flag says.
 * Songs the reader may not see are shown as "Song not available" (rule #57): the check is the shared
 * `songAudienceSql()` inside the same query, never a hand-written predicate.
 *
 * @see appWeb/public_html/includes/SharedSetlist.php  the share core
 * @see appWeb/public_html/includes/pd_scope.php        public-domain scope (rule #57)
 * @see appWeb/public_html/includes/avatar.php          the picture core (W11)
 * @see docs/plans/accounts-ux-2300.md                  phase W12
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'avatar.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';

/** Shortest and longest handle (the column holds 40; 30 keeps the address tidy). */
const PUBLIC_PROFILE_HANDLE_MIN = 3;
const PUBLIC_PROFILE_HANDLE_MAX = 30;
/** Longest reason an administrator may give for hiding a page (the column holds 255). */
const PUBLIC_PROFILE_REASON_MAX = 255;
/** The most set lists one page shows, and the most songs listed under each. */
const PUBLIC_PROFILE_MAX_SETLISTS = 25;
const PUBLIC_PROFILE_MAX_SONGS    = 60;

/**
 * THE ONE LIST of handles nobody may take, because they would look official or clash with the site.
 *
 * `exact` words are refused as a whole handle. `contains` words are refused anywhere inside a handle
 * (so "ihymns-support" and "the_admin" cannot be used to look official). Add to this list, nowhere else.
 *
 * @return array{exact:list<string>,contains:list<string>}
 */
function publicProfileReservedHandles(): array
{
    return [
        'exact' => [
            'root', 'system', 'security', 'abuse', 'postmaster', 'webmaster', 'info', 'contact', 'help',
            'team', 'owner', 'editor', 'curator', 'api', 'www', 'manage', 'login', 'logout', 'signin', 'signup',
            'register', 'settings', 'setlist', 'setlists', 'song', 'songs', 'songbook', 'songbooks', 'search',
            'profile', 'profiles', 'user', 'users', 'me', 'you', 'null', 'undefined', 'anonymous', 'guest',
            'noreply', 'no-reply', 'mail', 'email', 'privacy', 'terms', 'about', 'new', 'edit', 'delete',
        ],
        'contains' => ['admin', 'support', 'official', 'ihymns', 'staff', 'moderator'],
    ];
}

/** PURE: the handle as it is stored and compared (lower case, no surrounding spaces). */
function publicProfileNormaliseHandle(string $handle): string
{
    return strtolower(trim($handle));
}

/**
 * PURE: is this handle acceptable? Letters, digits, "-" and "_"; 3 to 30 long; starts and ends with a
 * letter or digit; not reserved. (Whether it is already taken is the database's job.)
 *
 * @return array{ok:true,handle:string}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileCheckHandle(string $raw): array
{
    $handle = publicProfileNormaliseHandle($raw);
    $len = strlen($handle);
    if ($len < PUBLIC_PROFILE_HANDLE_MIN) {
        return ['ok' => false, 'reason' => 'handle_too_short', 'message' => 'The handle must be at least ' . PUBLIC_PROFILE_HANDLE_MIN . ' characters.', 'status' => 400];
    }
    if ($len > PUBLIC_PROFILE_HANDLE_MAX) {
        return ['ok' => false, 'reason' => 'handle_too_long', 'message' => 'The handle must be ' . PUBLIC_PROFILE_HANDLE_MAX . ' characters or fewer.', 'status' => 400];
    }
    if (preg_match('/^[a-z0-9](?:[a-z0-9_-]*[a-z0-9])?$/', $handle) !== 1) {
        return ['ok' => false, 'reason' => 'handle_invalid', 'message' => 'Use only letters, numbers, hyphens and underscores, starting and ending with a letter or number.', 'status' => 400];
    }
    $reserved = publicProfileReservedHandles();
    $hit = in_array($handle, $reserved['exact'], true);
    foreach ($reserved['contains'] as $word) {
        if (str_contains($handle, $word)) { $hit = true; }
    }
    if ($hit) {
        return ['ok' => false, 'reason' => 'handle_reserved', 'message' => 'That handle is not available. Please choose another.', 'status' => 400];
    }
    return ['ok' => true, 'handle' => $handle];
}

/** PURE: does the handle match the person's sign-in username (compared without regard to capitals)? */
function publicProfileHandleMatchesUsername(string $handle, string $username): bool
{
    return $username !== '' && publicProfileNormaliseHandle($handle) === strtolower(trim($username));
}

/** Is `tblUserPublicProfiles` present on this install? (The migration may not have run.) */
function publicProfileTableReady(\mysqli $db): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $r = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserPublicProfiles' LIMIT 1");
            $ready = $r && $r->fetch_row() !== null;
            if ($r) { $r->close(); }
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/** Are the share-link columns this feature needs there (`ShowOnProfile` and the #1791 capability columns)? */
function publicProfileShareColumnsReady(\mysqli $db): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $r = $db->query("SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblSharedSetlists'
                               AND COLUMN_NAME IN ('ShowOnProfile','Scope','RevokedAt','ExpiresAt','OwnerUserId')");
            $row = $r ? $r->fetch_row() : null;
            $ready = $row !== null && (int)$row[0] === 5;
            if ($r) { $r->close(); }
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * PURE: build the PUBLIC answer from named inputs. An allow-list: every key is copied by name into a new
 * array, so no other field of any input can appear. Strings are cut to a sane length.
 *
 * @param array $row      a profile row (may hold private columns; only `Handle` and `DisplayName` are read)
 * @param array $avatar   as userAvatarResolve() returns
 * @param array $setlists list of ['name','url','songs'=>[['title','label','unavailable'], ...],'songCount','more']
 * @return array{handle:string,displayName:string,avatar:array{type:string,url:?string,initials:string,colour:string},setlists:list<array>}
 */
function publicProfileShapePublic(array $row, array $avatar, array $setlists): array
{
    $type = (string)($avatar['type'] ?? 'initials');
    $isPhoto = $type === 'photo' && is_string($avatar['url'] ?? null);
    $out = [
        'handle'      => mb_substr((string)($row['Handle'] ?? ''), 0, PUBLIC_PROFILE_HANDLE_MAX),
        'displayName' => mb_substr((string)($row['DisplayName'] ?? ''), 0, 100),
        'avatar'      => [
            'type'     => $isPhoto ? 'photo' : 'initials',
            'url'      => $isPhoto ? (string)$avatar['url'] : null,
            'initials' => mb_substr((string)($avatar['initials'] ?? ''), 0, 4),
            'colour'   => mb_substr((string)($avatar['colour'] ?? ''), 0, 20),
        ],
        'setlists'    => [],
    ];
    foreach (array_slice($setlists, 0, PUBLIC_PROFILE_MAX_SETLISTS) as $sl) {
        $songs = [];
        foreach (array_slice((array)($sl['songs'] ?? []), 0, PUBLIC_PROFILE_MAX_SONGS) as $s) {
            $unavailable = !empty($s['unavailable']);
            $songs[] = [
                'unavailable' => $unavailable,
                'title'       => $unavailable ? '' : mb_substr((string)($s['title'] ?? ''), 0, 300),
                'label'       => $unavailable ? '' : mb_substr((string)($s['label'] ?? ''), 0, 40),
                'url'         => $unavailable ? '' : mb_substr((string)($s['url'] ?? ''), 0, 60),
            ];
        }
        $out['setlists'][] = [
            'name'      => mb_substr((string)($sl['name'] ?? ''), 0, 200),
            'url'       => mb_substr((string)($sl['url'] ?? ''), 0, 90),
            'songCount' => max(0, (int)($sl['songCount'] ?? 0)),
            'songs'     => $songs,
        ];
    }
    return $out;
}

/**
 * The ONE place that decides whether a handle shows a page. Unknown, switched off, hidden by an
 * administrator, and an account that is not active all give null, so every caller answers them the same.
 *
 * @return array{UserId:int,Handle:string,DisplayName:string,Username:string,Email:string,AvatarService:?string}|null
 */
function publicProfileFindVisible(\mysqli $db, string $handleRaw): ?array
{
    $check = publicProfileCheckHandle($handleRaw);
    if (!$check['ok']) {
        return null;
    }
    $handle = $check['handle'];
    try {
        if (!publicProfileTableReady($db)) { return null; }
        $svcCol = userAvatarServiceColumnPresent($db) ? 'u.AvatarService' : 'NULL';
        /* A person whose 30-day deletion is waiting has no public page (#2300); the column check keeps this safe before the migration. */
        require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_deletion.php';
        $waitingClause = accountDeletionColumnsReady($db) ? ' AND u.DeletionDueAt IS NULL' : '';
        $stmt = $db->prepare(
            "SELECT p.UserId, p.Handle, u.DisplayName, u.Username, u.Email, $svcCol AS AvatarService
               FROM tblUserPublicProfiles p
               JOIN tblUsers u ON u.Id = p.UserId
              WHERE p.Handle = ? AND p.IsPublic = 1 AND p.HiddenAt IS NULL AND u.IsActive = 1$waitingClause
              LIMIT 1"
        );
        $stmt->bind_param('s', $handle);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        return $row ? [
            'UserId'        => (int)$row['UserId'],
            'Handle'        => (string)$row['Handle'],
            'DisplayName'   => (string)$row['DisplayName'],
            'Username'      => (string)$row['Username'],
            'Email'         => (string)$row['Email'],
            'AvatarService' => $row['AvatarService'] !== null ? (string)$row['AvatarService'] : null,
        ] : null;
    } catch (\Throwable $e) {
        error_log('[public_profile] lookup failed: ' . $e->getMessage());
        return null;
    }
}

/** Does `tblUsers.AvatarService` exist? (Added by an earlier migration; mysqli is strict, so ask first.) */
function userAvatarServiceColumnPresent(\mysqli $db): bool
{
    static $has = null;
    if ($has === null) {
        try {
            $r = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUsers' AND COLUMN_NAME = 'AvatarService' LIMIT 1");
            $has = $r && $r->fetch_row() !== null;
            if ($r) { $r->close(); }
        } catch (\Throwable $e) {
            $has = false;
        }
    }
    return $has;
}

/**
 * The set lists a person ticked "Show on my profile", read through the share core.
 * View links only; a revoked, expired or deleted-underneath link is dropped by the resolver.
 *
 * @return list<array{shareId:string,name:string,songIds:list<string>}>
 */
function publicProfileShownSetlists(\mysqli $db, int $ownerUserId, bool $onlyShown = true): array
{
    if (!publicProfileShareColumnsReady($db)) { return []; }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'SharedSetlist.php';
    $out = [];
    try {
        $flag = $onlyShown ? ' AND ShowOnProfile = 1' : '';
        $stmt = $db->prepare(
            "SELECT ShareId FROM tblSharedSetlists
              WHERE OwnerUserId = ? AND Scope = 'view' AND RevokedAt IS NULL $flag
              ORDER BY CreatedAt DESC LIMIT " . (PUBLIC_PROFILE_MAX_SETLISTS * 2)
        );
        $stmt->bind_param('i', $ownerUserId);
        $stmt->execute();
        $ids = array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC), 'ShareId');
        $stmt->close();
        foreach ($ids as $shareId) {
            $wire = sharedSetlistResolveWire($db, (string)$shareId);
            if ($wire === null || !empty($wire['unavailable']) || ($wire['scope'] ?? 'view') !== 'view') { continue; }
            $out[] = ['shareId' => (string)$shareId, 'name' => (string)$wire['name'], 'songIds' => array_values((array)$wire['songs'])];
            if (count($out) >= PUBLIC_PROFILE_MAX_SETLISTS) { break; }
        }
    } catch (\Throwable $e) {
        error_log('[public_profile] set list read failed: ' . $e->getMessage());
    }
    return $out;
}

/**
 * Title and number for the songs the READER may see. A song not in the answer is "Song not available".
 * `songAudienceSql()` is the public-domain rule (rule #57): it is `1=1` for a licensed reader and
 * fails closed (`0=1`) on any error.
 *
 * @param  list<string> $songIds
 * @return array<string,array{title:string,label:string}>
 */
function publicProfileVisibleSongs(\mysqli $db, array $songIds): array
{
    $songIds = array_values(array_unique(array_filter(array_map('strval', $songIds), static fn($v) => $v !== '')));
    if ($songIds === []) { return []; }
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'song_soft_delete.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'songbook_visibility.php';
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'pd_scope.php';
    $found = [];
    try {
        foreach (array_chunk($songIds, 200) as $chunk) {
            $ph  = implode(',', array_fill(0, count($chunk), '?'));
            $sql = 'SELECT s.`SongId`, s.`Title`, s.`Number`, s.`SongbookAbbr` FROM `tblSongs` s WHERE s.`SongId` IN (' . $ph . ') AND '
                 . songVisibleSql($db, 's') . ' AND ' . songServableSql($db, 's') . ' AND ' . songAudienceSql($db, 's');
            $st = $db->prepare($sql);
            $st->bind_param(str_repeat('s', count($chunk)), ...$chunk);
            $st->execute();
            $res = $st->get_result();
            while ($r = $res->fetch_assoc()) {
                $label = (string)$r['SongbookAbbr'] . ($r['Number'] !== null ? ' ' . (int)$r['Number'] : '');
                $found[(string)$r['SongId']] = ['title' => (string)$r['Title'], 'label' => trim($label)];
            }
            $st->close();
        }
    } catch (\Throwable $e) {
        error_log('[public_profile] song lookup failed, showing every song as unavailable: ' . $e->getMessage());
        return [];
    }
    return $found;
}

/**
 * The public page for a handle, or null (the one 404). Used by the page fragment and `public_profile`.
 *
 * @return array|null as publicProfileShapePublic() returns
 */
function publicProfilePageData(\mysqli $db, string $handleRaw): ?array
{
    $row = publicProfileFindVisible($db, $handleRaw);
    if ($row === null) { return null; }

    $photoId = userAvatarPhotoPublicId($db, (int)$row['UserId']);
    $avatar  = userAvatarResolve(
        ['username' => $row['Username'], 'display_name' => $row['DisplayName'], 'email' => $row['Email'], 'avatar_service' => $row['AvatarService']],
        $photoId
    );

    $lists = publicProfileShownSetlists($db, (int)$row['UserId']);
    $allIds = [];
    foreach ($lists as $l) { array_push($allIds, ...array_slice($l['songIds'], 0, PUBLIC_PROFILE_MAX_SONGS)); }
    $visible = publicProfileVisibleSongs($db, $allIds);

    $shaped = [];
    foreach ($lists as $l) {
        $songs = [];
        foreach (array_slice($l['songIds'], 0, PUBLIC_PROFILE_MAX_SONGS) as $sid) {
            $songs[] = isset($visible[$sid])
                ? ['unavailable' => false, 'title' => $visible[$sid]['title'], 'label' => $visible[$sid]['label'], 'url' => '/song/' . rawurlencode($sid)]
                : ['unavailable' => true];
        }
        $shaped[] = ['name' => $l['name'], 'url' => '/setlist/shared/' . rawurlencode($l['shareId']), 'songCount' => count($l['songIds']), 'songs' => $songs];
    }
    return publicProfileShapePublic($row, $avatar, $shaped);
}

/**
 * What the signed-in person sees about their OWN page (Settings card): the handle, whether it is on,
 * whether an administrator hid it (and why: it is theirs to know), and their view links with a tick.
 *
 * @return array{available:bool,handle:?string,isPublic:bool,hidden:bool,hiddenReason:?string,url:?string,links:list<array{shareId:string,name:string,url:string,shown:bool,songCount:int}>}
 */
function publicProfileOwnState(\mysqli $db, int $userId): array
{
    $state = ['available' => false, 'handle' => null, 'isPublic' => false, 'hidden' => false, 'hiddenReason' => null, 'url' => null, 'links' => []];
    if (!publicProfileTableReady($db)) { return $state; }
    $state['available'] = true;
    try {
        $stmt = $db->prepare('SELECT Handle, IsPublic, HiddenAt, HiddenReason FROM tblUserPublicProfiles WHERE UserId = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $state['handle']       = (string)$row['Handle'];
            $state['isPublic']     = (int)$row['IsPublic'] === 1;
            $state['hidden']       = $row['HiddenAt'] !== null;
            $state['hiddenReason'] = $row['HiddenAt'] !== null ? (string)($row['HiddenReason'] ?? '') : null;
            $state['url']          = '/profile/' . rawurlencode((string)$row['Handle']);
        }
        if (publicProfileShareColumnsReady($db)) {
            $shown = [];
            $s2 = $db->prepare("SELECT ShareId FROM tblSharedSetlists WHERE OwnerUserId = ? AND ShowOnProfile = 1");
            $s2->bind_param('i', $userId);
            $s2->execute();
            foreach ($s2->get_result()->fetch_all(MYSQLI_ASSOC) as $r) { $shown[(string)$r['ShareId']] = true; }
            $s2->close();
            foreach (publicProfileShownSetlists($db, $userId, false) as $l) {
                $state['links'][] = [
                    'shareId'   => $l['shareId'],
                    'name'      => $l['name'],
                    'url'       => '/setlist/shared/' . rawurlencode($l['shareId']),
                    'shown'     => isset($shown[$l['shareId']]),
                    'songCount' => count($l['songIds']),
                ];
            }
        }
    } catch (\Throwable $e) {
        error_log('[public_profile] own state failed: ' . $e->getMessage());
    }
    return $state;
}

/**
 * Save the person's own profile settings. Every key is optional: an omitted key is left alone.
 *
 *   handle         the chosen handle
 *   isPublic       true switches the page on, false switches it off
 *   acceptUsername true confirms the person really wants their sign-in username as the handle
 *   shareIds       list of the person's own VIEW share ids to show (replaces the whole selection)
 *
 * @return array{ok:true}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileSave(\mysqli $db, int $userId, string $username, array $in): array
{
    if ($userId <= 0 || !publicProfileTableReady($db)) {
        return ['ok' => false, 'reason' => 'not_available', 'message' => 'Public profiles are not switched on for this site yet.', 'status' => 503];
    }
    try {
        $stmt = $db->prepare('SELECT Handle, IsPublic FROM tblUserPublicProfiles WHERE UserId = ?');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $existing = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        $handle = $existing ? (string)$existing['Handle'] : null;
        if (array_key_exists('handle', $in) && $in['handle'] !== null && trim((string)$in['handle']) !== '') {
            $check = publicProfileCheckHandle((string)$in['handle']);
            if (!$check['ok']) { return $check; }
            if (publicProfileHandleMatchesUsername($check['handle'], $username) && empty($in['acceptUsername'])
                && ($existing === null || $check['handle'] !== strtolower((string)$existing['Handle']))) {
                return ['ok' => false, 'reason' => 'handle_is_username', 'message' => 'That handle is the same as your sign-in username, which would tell everyone part of how to sign in to your account. Please choose a different handle, or confirm you want it anyway.', 'status' => 409];
            }
            $handle = $check['handle'];
        }
        $isPublic = array_key_exists('isPublic', $in) ? (bool)$in['isPublic'] : ($existing !== null && (int)$existing['IsPublic'] === 1);
        if ($handle === null) {
            if ($isPublic) {
                return ['ok' => false, 'reason' => 'handle_required', 'message' => 'Choose a handle before switching your page on.', 'status' => 400];
            }
        } else {
            $pub = $isPublic ? 1 : 0;
            if ($existing) {
                $up = $db->prepare('UPDATE tblUserPublicProfiles SET Handle = ?, IsPublic = ?, UpdatedAt = UTC_TIMESTAMP() WHERE UserId = ?');
                $up->bind_param('sii', $handle, $pub, $userId);
                $up->execute();
                $up->close();
            } else {
                $ins = $db->prepare('INSERT INTO tblUserPublicProfiles (UserId, Handle, IsPublic, CreatedAt, UpdatedAt) VALUES (?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
                $ins->bind_param('isi', $userId, $handle, $pub);
                $ins->execute();
                $ins->close();
            }
        }
    } catch (\mysqli_sql_exception $e) {
        if ((int)$e->getCode() === 1062) {
            return ['ok' => false, 'reason' => 'handle_taken', 'message' => 'That handle is already taken. Please choose another.', 'status' => 409];
        }
        error_log('[public_profile] save failed: ' . $e->getMessage());
        return ['ok' => false, 'reason' => 'save_failed', 'message' => 'Your profile could not be saved. Please try again.', 'status' => 500];
    }

    if (array_key_exists('shareIds', $in) && is_array($in['shareIds'])) {
        $r = publicProfileSetShown($db, $userId, $in['shareIds']);
        if (!$r['ok']) { return $r; }
    }
    logActivity('public_profile.save', 'user', (string)$userId, ['isPublic' => $isPublic ?? null], 'success', $userId);
    return ['ok' => true];
}

/**
 * Set which of the person's own VIEW links appear on their page. The whole selection is replaced:
 * everything of theirs is cleared, then the ids given (that are theirs, view, not revoked) are ticked.
 * Nothing else writes `ShowOnProfile`.
 *
 * @param  array $shareIds
 * @return array{ok:true}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileSetShown(\mysqli $db, int $userId, array $shareIds): array
{
    if (!publicProfileShareColumnsReady($db)) {
        return ['ok' => false, 'reason' => 'not_available', 'message' => 'Showing set lists on a profile is not switched on for this site yet.', 'status' => 503];
    }
    $clean = [];
    foreach ($shareIds as $id) {
        if (is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id) === 1) { $clean[$id] = true; }
        if (count($clean) >= PUBLIC_PROFILE_MAX_SETLISTS) { break; }
    }
    $clean = array_keys($clean);
    try {
        $clr = $db->prepare('UPDATE tblSharedSetlists SET ShowOnProfile = 0 WHERE OwnerUserId = ? AND ShowOnProfile = 1');
        $clr->bind_param('i', $userId);
        $clr->execute();
        $clr->close();
        if ($clean !== []) {
            $ph  = implode(',', array_fill(0, count($clean), '?'));
            $set = $db->prepare("UPDATE tblSharedSetlists SET ShowOnProfile = 1
                                  WHERE OwnerUserId = ? AND Scope = 'view' AND RevokedAt IS NULL AND ShareId IN ($ph)");
            $set->bind_param('i' . str_repeat('s', count($clean)), $userId, ...$clean);
            $set->execute();
            $set->close();
        }
    } catch (\Throwable $e) {
        error_log('[public_profile] set shown failed: ' . $e->getMessage());
        return ['ok' => false, 'reason' => 'save_failed', 'message' => 'Your choice could not be saved. Please try again.', 'status' => 500];
    }
    return ['ok' => true];
}

/**
 * An administrator hides, or shows again, somebody's public page. Hiding needs a written reason, which
 * is stored with the page and written to the activity log. The person may still change their own
 * handle, but cannot clear the hide.
 *
 * @return array{ok:true}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileAdminHide(\mysqli $db, int $targetUserId, int $actingUserId, bool $hide, string $reason): array
{
    $reason = trim((string)preg_replace('/\s+/u', ' ', $reason));
    $len = mb_strlen($reason, 'UTF-8');
    if ($hide && $len < 3) {
        return ['ok' => false, 'reason' => 'reason_required', 'message' => 'Please say why the page is being hidden.', 'status' => 400];
    }
    if ($len > PUBLIC_PROFILE_REASON_MAX) {
        return ['ok' => false, 'reason' => 'reason_too_long', 'message' => 'The reason must be ' . PUBLIC_PROFILE_REASON_MAX . ' characters or fewer.', 'status' => 400];
    }
    if ($targetUserId <= 0 || !publicProfileTableReady($db)) {
        return ['ok' => false, 'reason' => 'not_available', 'message' => 'Public profiles are not switched on for this site yet.', 'status' => 503];
    }
    if ($hide) {
        $stmt = $db->prepare('UPDATE tblUserPublicProfiles SET HiddenAt = UTC_TIMESTAMP(), HiddenBy = ?, HiddenReason = ? WHERE UserId = ?');
        $stmt->bind_param('isi', $actingUserId, $reason, $targetUserId);
    } else {
        $stmt = $db->prepare('UPDATE tblUserPublicProfiles SET HiddenAt = NULL, HiddenBy = NULL, HiddenReason = NULL WHERE UserId = ? AND HiddenAt IS NOT NULL');
        $stmt->bind_param('i', $targetUserId);
    }
    $stmt->execute();
    $changed = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$changed) {
        $exists = $db->prepare('SELECT 1 FROM tblUserPublicProfiles WHERE UserId = ?');
        $exists->bind_param('i', $targetUserId);
        $exists->execute();
        $has = $exists->get_result()->fetch_row() !== null;
        $exists->close();
        if (!$has) {
            return ['ok' => false, 'reason' => 'no_profile', 'message' => 'That person has no public page.', 'status' => 404];
        }
    }
    logActivity($hide ? 'admin.public_profile.hide' : 'admin.public_profile.show', 'user', (string)$targetUserId, ['reason' => $reason], 'success', $actingUserId);
    return ['ok' => true];
}
