<?php

declare(strict_types=1);

/**
 * iHymns — Avatars: initials, an uploaded photo, or an outside service (#581, #2300 W11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Everybody gets a round picture. Unless a person chooses otherwise it is their initials on
 * a coloured circle, drawn on their own device: nothing is sent to anyone. A person may instead
 * upload a photo (kept on this site) or choose one of three outside services, each of which is
 * sent a scrambled form (a hash) of the email address.
 *
 * THE ONE LIST
 * ------------
 * `userAvatarServices()` is the only list of choices. The Settings page, the API check and the
 * resolver all read it. `js/modules/avatar-services.js` is its single twin for the browser, and
 * `tests/php/test-avatar-services-lockstep.php` fails if they disagree (rule #35).
 *
 * NO CHOICE MEANS INITIALS. Before W11 a person who never chose got Gravatar. They now get
 * initials, so they stop contacting Gravatar. Anyone who chose a service keeps it.
 *
 * THE PHOTO
 * ---------
 * `userAvatarPhotoProcess()` accepts JPEG, PNG or WebP up to 5 MB. It checks the size and the
 * picture's stated dimensions BEFORE decoding, then REDRAWS the picture as a 512 pixel square
 * JPEG. A redraw copies only the pixels, so location data (EXIF), hidden comments and anything
 * tacked on after the picture are gone. SVG is never accepted. Stored in `tblUserAvatars`, one
 * row per person; served by `avatar.php` through `/avatar?id=<random id>`.
 *
 * @see appWeb/public_html/avatar.php                 serves the stored photo
 * @see appWeb/public_html/includes/user_avatar_admin.php  an administrator removing a photo
 */

/** Largest upload accepted, in bytes (checked before anything is decoded). */
const USER_AVATAR_PHOTO_MAX_BYTES = 5 * 1024 * 1024;
/** The stored picture is this many pixels square. */
const USER_AVATAR_PHOTO_SIZE = 512;
/** No side of an uploaded picture may be longer than this (a "decompression bomb" guard, checked before decoding). */
const USER_AVATAR_PHOTO_MAX_SIDE = 8000;
/** Width x height may not exceed this many pixels (about 64 MB once decoded). */
const USER_AVATAR_PHOTO_MAX_PIXELS = 16000000;
/** The reason an administrator gives for a removal may be at most this long. */
const USER_AVATAR_REASON_MAX = 255;

/**
 * The colours initials are drawn on. All are dark enough for white text (4.5:1 or better, guarded by
 * tests/php/test-avatar-services-lockstep.php). The browser twin holds the same list.
 */
const USER_AVATAR_COLOURS = [
    '#1d4ed8', '#047857', '#b45309', '#be123c', '#6d28d9',
    '#0e7490', '#a21caf', '#3f6212', '#9a3412', '#334155',
];

/**
 * THE one list of avatar choices.
 *
 *   label      what the Settings page shows
 *   note       one plain sentence saying what the choice does with the person's data
 *   external   true when choosing it sends a hash of the email address to an outside service
 *   selectable true when the Settings page offers it ('none' only survives for older apps)
 *   url        template for an outside service ({hash} and {size}); null otherwise
 *
 * @return array<string,array{label:string,note:string,external:bool,selectable:bool,url:?string}>
 */
function userAvatarServices(): array
{
    return [
        'initials' => [
            'label' => 'Initials',
            'note' => 'Your initials on a coloured circle. Nothing is sent to anyone.',
            'external' => false, 'selectable' => true, 'url' => null,
        ],
        'upload' => [
            'label' => 'Upload a photo',
            'note' => 'A picture you choose, kept on this site. It is redrawn as a small square, which removes any location data hidden in it.',
            'external' => false, 'selectable' => true, 'url' => null,
        ],
        'gravatar' => [
            'label' => 'Gravatar',
            'note' => 'Gravatar is sent a scrambled form of your email address. It sends back the picture you registered with them, or a generated pattern.',
            'external' => true, 'selectable' => true,
            'url' => 'https://www.gravatar.com/avatar/{hash}?s={size}&d=identicon&r=g',
        ],
        'libravatar' => [
            'label' => 'Libravatar',
            'note' => 'Libravatar is sent a scrambled form of your email address. It is a community-run service that works like Gravatar.',
            'external' => true, 'selectable' => true,
            'url' => 'https://seccdn.libravatar.org/avatar/{hash}?s={size}&d=identicon&r=g',
        ],
        'dicebear' => [
            'label' => 'DiceBear pattern',
            'note' => 'DiceBear is sent a scrambled form of your email address and draws a geometric pattern from it. It has no picture of you.',
            'external' => true, 'selectable' => true,
            'url' => 'https://api.dicebear.com/7.x/identicon/svg?seed={hash}&size={size}',
        ],
        /* Older apps and older saved choices. Treated as initials; never offered. */
        'none' => [
            'label' => 'None',
            'note' => 'The same as Initials.',
            'external' => false, 'selectable' => false, 'url' => null,
        ],
    ];
}

/**
 * Allowed values for the per-user choice. Kept as a constant for the code that already names it; it is
 * always the keys of the one list above.
 */
const USER_AVATAR_SERVICES = ['initials', 'upload', 'gravatar', 'libravatar', 'dicebear', 'none'];

/** Every key of the one list. */
function userAvatarServiceKeys(): array
{
    return array_keys(userAvatarServices());
}

/**
 * Clean a stored or posted choice. '' and null both mean "no choice made".
 *
 * @return string|null|false null = no choice; false = not a recognised choice
 */
function userAvatarNormaliseService(mixed $value): string|null|false
{
    if ($value === null) {
        return null;
    }
    if (!is_string($value)) {
        return false;
    }
    $v = strtolower(trim($value));
    if ($v === '') {
        return null;
    }
    return array_key_exists($v, userAvatarServices()) ? $v : false;
}

/**
 * What a stored choice actually means today: no choice, an unknown value and the legacy 'none' all mean initials.
 */
function userAvatarEffectiveService(?string $stored): string
{
    $n = userAvatarNormaliseService($stored);
    if ($n === null || $n === false || $n === 'none') {
        return 'initials';
    }
    return $n;
}

/** The 32-bit hash both sides use to pick a colour (djb2 over the UTF-8 bytes). The browser twin is identical. */
function userAvatarSeedHash(string $seed): int
{
    $h = 5381;
    $n = strlen($seed);
    for ($i = 0; $i < $n; $i++) {
        $h = (($h * 33) + ord($seed[$i])) & 0xFFFFFFFF;
    }
    return $h;
}

/** The circle colour for a person, chosen from the username so it never changes when the display name does. */
function userAvatarColour(string $username): string
{
    $colours = USER_AVATAR_COLOURS;
    return $colours[userAvatarSeedHash(mb_strtolower(trim($username), 'UTF-8')) % count($colours)];
}

/**
 * Up to two capital letters for the circle: the first letters of the first and last words of the display
 * name, or the first two characters of a single word. Falls back to the username, then to "?".
 */
function userAvatarInitials(string $displayName, string $username): string
{
    foreach ([$displayName, $username] as $source) {
        $words = preg_split('/\s+/u', trim($source), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || $words === []) {
            continue;
        }
        if (count($words) === 1) {
            $chars = preg_split('//u', $words[0], -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $out = implode('', array_slice($chars, 0, 2));
        } else {
            $first = preg_split('//u', $words[0], 2, PREG_SPLIT_NO_EMPTY) ?: [];
            $last  = preg_split('//u', $words[count($words) - 1], 2, PREG_SPLIT_NO_EMPTY) ?: [];
            $out = ($first[0] ?? '') . ($last[0] ?? '');
        }
        $out = mb_strtoupper($out, 'UTF-8');
        $chars = preg_split('//u', $out, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $out = implode('', array_slice($chars, 0, 2));
        if ($out !== '') {
            return $out;
        }
    }
    return '?';
}

/**
 * The address of an outside service's picture for an email address, or null when the choice is not an outside
 * service or there is no email address.
 */
function userAvatarExternalUrl(string $service, ?string $email, int $size = 64): ?string
{
    $def = userAvatarServices()[$service] ?? null;
    $email = trim((string)$email);
    if ($def === null || $def['url'] === null || $email === '') {
        return null;
    }
    $size = max(16, min(512, $size));
    return strtr($def['url'], ['{hash}' => hash('sha256', strtolower($email)), '{size}' => (string)$size]);
}

/**
 * Compute the avatar URL for a user.
 *
 * Kept for the older callers: it answers with an outside service's address when that is what the person chose,
 * and otherwise with the static fallback picture. New code should use userAvatarResolve().
 *
 * @param string|null $email        The user's email address.
 * @param int         $size         Pixel size requested from the resolver.
 * @param string|null $userOverride The stored choice. NULL (no choice) now means initials, not Gravatar.
 */
function userAvatarUrl(?string $email, int $size = 64, ?string $userOverride = null): string
{
    $svc = userAvatarEffectiveService($userOverride);
    return userAvatarExternalUrl($svc, $email, $size) ?? '/assets/avatar-fallback.svg';
}

/**
 * Decide what to draw for a person.
 *
 * @param array{username?:string,display_name?:string,email?:string,avatar_service?:?string} $user
 * @param string|null $photoPublicId the id of the person's stored photo, or null when there is none
 * @return array{type:string,url:?string,initials:string,colour:string}
 *         type is 'photo', 'external' or 'initials'. A person who chose "photo" with no photo stored gets initials.
 */
function userAvatarResolve(array $user, ?string $photoPublicId, int $size = 64): array
{
    $username = (string)($user['username'] ?? '');
    $initials = userAvatarInitials((string)($user['display_name'] ?? ''), $username);
    $colour   = userAvatarColour($username);
    $svc      = userAvatarEffectiveService($user['avatar_service'] ?? null);

    if ($svc === 'upload' && $photoPublicId !== null && $photoPublicId !== '') {
        return ['type' => 'photo', 'url' => userAvatarPhotoUrl($photoPublicId), 'initials' => $initials, 'colour' => $colour];
    }
    $ext = userAvatarExternalUrl($svc, (string)($user['email'] ?? ''), $size);
    if ($ext !== null) {
        return ['type' => 'external', 'url' => $ext, 'initials' => $initials, 'colour' => $colour];
    }
    return ['type' => 'initials', 'url' => null, 'initials' => $initials, 'colour' => $colour];
}

/**
 * Markup for one avatar (used by the admin pages; the public site draws the same thing in JavaScript).
 * Decorative: the person's name is always beside it.
 */
function userAvatarHtml(array $resolved, int $px): string
{
    $px = max(16, min(256, $px));
    if ($resolved['url'] !== null) {
        $fallback = $resolved['type'] === 'photo' || $resolved['type'] === 'external' ? ' onerror="this.onerror=null;this.src=\'/assets/avatar-fallback.svg\';"' : '';
        return '<img src="' . htmlspecialchars((string)$resolved['url'], ENT_QUOTES) . '" alt="" width="' . $px . '" height="' . $px
            . '" class="rounded-circle" loading="lazy" referrerpolicy="no-referrer"' . $fallback . '>';
    }
    return '<span class="avatar-initials rounded-circle d-inline-flex align-items-center justify-content-center text-white fw-semibold" '
        . 'style="width:' . $px . 'px;height:' . $px . 'px;background:' . htmlspecialchars((string)$resolved['colour'], ENT_QUOTES)
        . ';font-size:' . (int)round($px * 0.4) . 'px;line-height:1;" aria-hidden="true">'
        . htmlspecialchars((string)$resolved['initials'], ENT_QUOTES) . '</span>';
}

/* ======================================================================
 * THE UPLOADED PHOTO
 * ====================================================================== */

/** The address of a stored photo. The id is random, so the address never shows an account number. */
function userAvatarPhotoUrl(string $publicId): string
{
    return '/avatar?id=' . rawurlencode($publicId);
}

/** Is `tblUserAvatars` present on this install? (The migration may not have run.) */
function userAvatarPhotoTableReady(\mysqli $db): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $r = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblUserAvatars' LIMIT 1");
            $ready = $r && $r->fetch_row() !== null;
            if ($r) { $r->close(); }
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Check an uploaded picture and redraw it. Every refusal is a machine reason plus a plain sentence.
 *
 * Order matters (rule: size BEFORE decoding): file size, then the first bytes (what it really is),
 * then the stated dimensions, then the memory it would need, and only then the decode.
 *
 * @param string $path the uploaded temporary file
 * @return array{ok:true,bytes:string,mime:string}|array{ok:false,reason:string,message:string,status:int}
 */
function userAvatarPhotoProcess(string $path): array
{
    $fail = static fn(string $reason, string $message, int $status = 422): array
        => ['ok' => false, 'reason' => $reason, 'message' => $message, 'status' => $status];

    $size = @filesize($path);
    if ($size === false || $size <= 0) {
        return $fail('photo_empty', 'That file is empty.', 400);
    }
    if ($size > USER_AVATAR_PHOTO_MAX_BYTES) {
        return $fail('photo_too_large', 'That picture is larger than 5 MB. Please choose a smaller one.', 413);
    }
    $fh = @fopen($path, 'rb');
    $head = $fh ? (string)fread($fh, 16) : '';
    if ($fh) { fclose($fh); }
    $type = null;
    if (strncmp($head, "\xFF\xD8\xFF", 3) === 0) {
        $type = IMAGETYPE_JPEG;
    } elseif (strncmp($head, "\x89PNG\r\n\x1a\n", 8) === 0) {
        $type = IMAGETYPE_PNG;
    } elseif (strlen($head) >= 12 && substr($head, 0, 4) === 'RIFF' && substr($head, 8, 4) === 'WEBP') {
        $type = IMAGETYPE_WEBP;
    }
    if ($type === null) {
        return $fail('photo_type', 'Please choose a JPEG, PNG or WebP picture.', 415);
    }
    if ($type === IMAGETYPE_WEBP && !function_exists('imagecreatefromwebp')) {
        return $fail('photo_type', 'This site cannot read WebP pictures. Please choose a JPEG or PNG.', 415);
    }

    $info = @getimagesize($path);
    if (!is_array($info) || ($info[2] ?? null) !== $type) {
        /* The first bytes said one thing and the picture's own header another (or the header is broken). */
        return $fail('photo_invalid', 'That file is not a valid picture.');
    }
    $w = (int)$info[0];
    $h = (int)$info[1];
    if ($w < 1 || $h < 1 || $w > USER_AVATAR_PHOTO_MAX_SIDE || $h > USER_AVATAR_PHOTO_MAX_SIDE || $w * $h > USER_AVATAR_PHOTO_MAX_PIXELS) {
        return $fail('photo_dimensions', 'That picture has too many pixels. Please choose one that is smaller than 16 megapixels.', 413);
    }
    /* Enough memory to decode it? (About four bytes a pixel, plus the square we draw.) */
    $limit = userAvatarMemoryLimitBytes();
    if ($limit > 0 && memory_get_usage(true) + ($w * $h * 5) + 8 * 1024 * 1024 > $limit) {
        return $fail('photo_dimensions', 'That picture is too large for this site to process. Please choose a smaller one.', 413);
    }

    $data = @file_get_contents($path);
    $src = is_string($data) ? @imagecreatefromstring($data) : false;
    unset($data);
    if ($src === false) {
        return $fail('photo_invalid', 'That file is not a valid picture.');
    }

    /* A phone photo carries its "which way up" in hidden data, which the redraw drops, so apply it first. */
    if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
        $exif = @exif_read_data($path);
        $o = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
        $angle = [3 => 180, 6 => -90, 8 => 90][$o] ?? 0;
        if ($angle !== 0) {
            $rot = @imagerotate($src, $angle, 0);
            if ($rot !== false) { $src = $rot; }
        }
    }
    $sw = imagesx($src);
    $sh = imagesy($src);
    $side = min($sw, $sh);
    $dst = imagecreatetruecolor(USER_AVATAR_PHOTO_SIZE, USER_AVATAR_PHOTO_SIZE);
    /* Flatten any see-through parts onto white: the stored picture is a JPEG. */
    imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));
    imagecopyresampled($dst, $src, 0, 0, intdiv($sw - $side, 2), intdiv($sh - $side, 2), USER_AVATAR_PHOTO_SIZE, USER_AVATAR_PHOTO_SIZE, $side, $side);
    ob_start();
    $ok = imagejpeg($dst, null, 85);
    $bytes = (string)ob_get_clean();
    if (!$ok || $bytes === '') {
        return $fail('photo_invalid', 'That picture could not be processed.');
    }
    return ['ok' => true, 'bytes' => $bytes, 'mime' => 'image/jpeg'];
}

/** The PHP memory limit in bytes, or 0 for "no limit". */
function userAvatarMemoryLimitBytes(): int
{
    $v = trim((string)ini_get('memory_limit'));
    if ($v === '' || $v === '-1') {
        return 0;
    }
    $n = (int)$v;
    return match (strtolower(substr($v, -1))) {
        'g' => $n * 1024 * 1024 * 1024,
        'm' => $n * 1024 * 1024,
        'k' => $n * 1024,
        default => $n,
    };
}

/**
 * Store (or replace) a person's photo. A new random id is made every time, so an old address stops working and
 * browsers never show a stale picture. Clears any earlier administrator removal (the person has chosen a new picture).
 *
 * @return string the new public id
 */
function userAvatarPhotoSave(\mysqli $db, int $userId, string $bytes, string $mime): string
{
    $publicId = bin2hex(random_bytes(16));
    $sha = hash('sha256', $bytes);
    $size = strlen($bytes);
    $stmt = $db->prepare(
        'INSERT INTO tblUserAvatars (UserId, PublicId, ImageData, ContentType, Sha256, ByteSize, UploadedAt, RemovedAt, RemovedBy, RemovedReason)
         VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), NULL, NULL, NULL)
         ON DUPLICATE KEY UPDATE PublicId = VALUES(PublicId), ImageData = VALUES(ImageData), ContentType = VALUES(ContentType),
             Sha256 = VALUES(Sha256), ByteSize = VALUES(ByteSize), UploadedAt = VALUES(UploadedAt),
             RemovedAt = NULL, RemovedBy = NULL, RemovedReason = NULL'
    );
    $null = null;
    $stmt->bind_param('issssi', $userId, $publicId, $null, $mime, $sha, $size);
    $stmt->send_long_data(2, $bytes);
    $stmt->execute();
    $stmt->close();
    return $publicId;
}

/** Delete a person's photo (their own choice). Returns true when there was one. */
function userAvatarPhotoDelete(\mysqli $db, int $userId): bool
{
    $stmt = $db->prepare('DELETE FROM tblUserAvatars WHERE UserId = ?');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $had = $stmt->affected_rows > 0;
    $stmt->close();
    return $had;
}

/** The public id of a person's photo, or null when there is none or an administrator removed it. */
function userAvatarPhotoPublicId(\mysqli $db, int $userId): ?string
{
    try {
        if (!userAvatarPhotoTableReady($db)) {
            return null;
        }
        $stmt = $db->prepare('SELECT PublicId FROM tblUserAvatars WHERE UserId = ? AND ImageData IS NOT NULL AND RemovedAt IS NULL');
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_row();
        $stmt->close();
        return $row ? (string)$row[0] : null;
    } catch (\Throwable $e) {
        return null;
    }
}

/**
 * The ONE read of photo bytes (avatar.php calls only this). Nothing for a removed or missing photo.
 *
 * @return array{ImageData:string,ContentType:string,Sha256:string}|null
 */
function userAvatarPhotoFetchServeRow(\mysqli $db, string $publicId): ?array
{
    if (preg_match('/^[a-f0-9]{32}$/', $publicId) !== 1) {
        return null;
    }
    /* While a 30-day deletion is waiting the photo is not shown (#2300). The column check keeps this safe before the migration. */
    require_once __DIR__ . DIRECTORY_SEPARATOR . 'account_deletion.php';
    $waitingClause = accountDeletionColumnsReady($db)
        ? ' AND UserId NOT IN (SELECT `Id` FROM tblUsers WHERE `DeletionDueAt` IS NOT NULL)'
        : '';
    $stmt = $db->prepare('SELECT ImageData, ContentType, Sha256 FROM tblUserAvatars WHERE PublicId = ? AND ImageData IS NOT NULL AND RemovedAt IS NULL' . $waitingClause);
    $stmt->bind_param('s', $publicId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}
