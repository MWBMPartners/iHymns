<?php

declare(strict_types=1);

/**
 * iHymns — An administrator removing somebody's uploaded photo (#2300 W11)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * If a photo should not be on the site, an administrator can take it down. They must write down why.
 * The picture itself is wiped (the row stays, saying who removed it, when and why), the person simply
 * shows as their initials again, and the removal is written to the activity log. The person may
 * upload a different picture later.
 *
 * ONE SHARED CORE (rule #22): both `/manage/users` (the "Remove photo" pop-up) and the API action
 * `admin_avatar_remove` call `userAvatarAdminRemove()`. Neither writes SQL of its own. The caller
 * checks who is allowed (the `edit_users` entitlement and the role-level rule, as for every other
 * account edit); this function checks the reason and the photo.
 *
 * @see appWeb/public_html/includes/avatar.php  the photo core
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'avatar.php';
require_once __DIR__ . DIRECTORY_SEPARATOR . 'activity_log.php';

/** The shortest reason accepted (a single word is not an explanation). */
const USER_AVATAR_REASON_MIN = 3;

/**
 * Remove a person's photo.
 *
 * @return array{ok:true}|array{ok:false,reason:string,message:string,status:int}
 *         reasons: reason_required, reason_too_long, no_photo, not_available
 */
function userAvatarAdminRemove(\mysqli $db, int $targetUserId, int $actingUserId, string $reason): array
{
    $reason = trim((string)preg_replace('/\s+/u', ' ', $reason));
    $len = mb_strlen($reason, 'UTF-8');
    if ($len < USER_AVATAR_REASON_MIN) {
        return ['ok' => false, 'reason' => 'reason_required', 'message' => 'Please say why the photo is being removed.', 'status' => 400];
    }
    if ($len > USER_AVATAR_REASON_MAX) {
        return ['ok' => false, 'reason' => 'reason_too_long', 'message' => 'The reason must be ' . USER_AVATAR_REASON_MAX . ' characters or fewer.', 'status' => 400];
    }
    if ($targetUserId <= 0 || !userAvatarPhotoTableReady($db)) {
        return ['ok' => false, 'reason' => 'not_available', 'message' => 'Photos are not switched on for this site yet.', 'status' => 503];
    }

    $stmt = $db->prepare(
        "UPDATE tblUserAvatars
            SET ImageData = NULL, ByteSize = 0, Sha256 = '',
                RemovedAt = UTC_TIMESTAMP(), RemovedBy = ?, RemovedReason = ?
          WHERE UserId = ? AND ImageData IS NOT NULL AND RemovedAt IS NULL"
    );
    $stmt->bind_param('isi', $actingUserId, $reason, $targetUserId);
    $stmt->execute();
    $changed = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$changed) {
        return ['ok' => false, 'reason' => 'no_photo', 'message' => 'That person has no photo to remove.', 'status' => 404];
    }

    logActivity('admin.avatar.remove', 'user', (string)$targetUserId, ['reason' => $reason], 'success', $actingUserId);
    return ['ok' => true];
}
