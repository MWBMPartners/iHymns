<?php

declare(strict_types=1);

/**
 * iHymns — Admin User Management (#229, #260)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * PURPOSE:
 * Full user management for admins: create, edit roles, activate/deactivate,
 * reset passwords, and delete user accounts. Enforces role hierarchy so
 * admins can only manage users below their own privilege level.
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'db_mysql.php';
/* Account lifecycle (#1698) — the three-state classifier, its badge presentation
   and the erase type-to-confirm comparison. Required at the TOP, not beside the
   list query further down: the POST handler runs FIRST and calls
   userEraseConfirmMatches(), so a require placed with the read path would fatal
   on the one action that most needs to work correctly. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'user_status.php';
/* An administrator removing a photo (#2300 W11) — the one shared core, also used by the API. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'user_avatar_admin.php';
/* An administrator hiding somebody's public profile page (#2300 W12) — the one shared core, also used by the API. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile.php';
/* The private reports about public pages (#2300 W12 follow-up) — the one shared core, also used by the API. */
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile_report.php';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'time_display.php';
requireAuth();

$currentUser = getCurrentUser();
/* Gate on the entitlement the nav advertises (#1648 item 1, rule #1587).
   ELI5: the menu says this page needs "view users", so check that.
   Detail: this called requireAdmin(), a hardcoded role check, while
   admin-links.php advertises `view_users`. `view_users` defaults to
   ['admin','global_admin'] — identical to requireAdmin() — so this is a no-op
   today and only diverges once someone overrides it. Narrowing the entitlement
   previously hid the nav link while the page still admitted every admin, on a
   page listing every user account. */
if (!$currentUser || !userHasEntitlement('view_users', $currentUser['role'] ?? null)) {
    adminDenyEntitlement('view_users');
}
$activePage  = 'users';

/* =========================================================================
 * HANDLE POST ACTIONS
 * ========================================================================= */

$error   = '';
$success = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $token  = $_POST['csrf_token'] ?? '';
    $action = $_POST['action'] ?? 'create';

    /* Per-action entitlements (#1590, entitlement truth-up E1).
     *
     * ELI5: /manage/entitlements has separate checkboxes for editing users,
     * changing their roles and deleting them. Until now this page only checked
     * the "view users" one, so unticking any of the other three changed nothing
     * — an operator who took "Delete users" away from admins still had admins
     * able to delete users, silently.
     *
     * WHY A MAP RATHER THAN AN `if` PER CASE: the switch below is long and the
     * gate has to be impossible to forget on a new action. Declaring it once,
     * beside the action names it applies to, means adding a case without a gate
     * is visible in one place instead of buried 150 lines down (CLAUDE.md's
     * "hard-coded list that already exists in a central map" red flag applies to
     * the ROLE lists, not to this action→entitlement routing, which exists
     * nowhere else).
     *
     * EQUIVALENCE — no live behaviour change. Reaching this file at all already
     * requires `view_users` (line 29), whose default is exactly
     * ['admin','global_admin']; `edit_users`, `change_user_roles` and
     * `delete_users` default to that identical pair. So the added condition is
     * true for every role that could previously get here. The per-target role
     * hierarchy checks inside each case are untouched and still apply.
     *
     * `create` is deliberately absent: there is no `create_users` entitlement to
     * check, and inventing one by reusing `edit_users` would make that
     * checkbox's label ("Change profile / display name / email") untrue. Its
     * promote-to-Global-Admin branch IS gated below, on `assign_global_admin`.
     *
     * `change_tier` keeps its own inline `assign_user_tier` check (it predates
     * this pass and is checked after the target is resolved, so it can report
     * "user not found" vs "not permitted" in the existing order).
     *
     * @see appWeb/public_html/includes/entitlements.php
     */
    $ACTION_ENTITLEMENTS = [
        'change_role'    => 'change_user_roles',
        'toggle_active'  => 'edit_users',
        'reset_password' => 'edit_users',
        'update_profile' => 'edit_users',
        'rename_user'    => 'edit_users',
        'remove_avatar'  => 'edit_users',
        'cancel_deletion' => 'edit_users',
        'set_profile_hidden' => 'edit_users',
        'handle_profile_report' => 'edit_users',
        'delete'         => 'delete_users',
    ];
    $requiredEntitlement = $ACTION_ENTITLEMENTS[$action] ?? null;

    if (!validateCsrfRequest($token)) {
        $error = 'Invalid form submission. Please try again.';
    } elseif ($requiredEntitlement !== null
              && !userHasEntitlement($requiredEntitlement, $currentUser['role'] ?? null)) {
        /* No htmlspecialchars here — the single render site (line ~359 below)
           escapes $error itself, and double-escaping would print &amp;. */
        $error = 'You do not have permission to perform that action ('
               . $requiredEntitlement . ').';
    } else {
        switch ($action) {

            /* ----- Create new user ----- */
            case 'create':
                $username    = $_POST['username'] ?? '';
                $displayName = $_POST['display_name'] ?? '';
                $password    = $_POST['password'] ?? '';
                $confirm     = $_POST['password_confirm'] ?? '';
                $role        = $_POST['role'] ?? 'editor';

                if (strlen(trim($username)) < 3) {
                    $error = 'Username must be at least 3 characters.';
                } elseif (strlen($password) < 8) {
                    $error = 'Password must be at least 8 characters.';
                } elseif ($password !== $confirm) {
                    $error = 'Passwords do not match.';
                } elseif (!in_array($role, allRoles(), true)) {
                    $error = 'Invalid role.';
                /* `assign_global_admin` (#1590, E1) replaces the raw role
                   comparison that used to live here.
                   ELI5: the "Assign Global Admin" checkbox on
                   /manage/entitlements now decides this, instead of a rule
                   hardcoded in this file that no operator could change.
                   EQUIVALENCE: the old test was `role !== 'global_admin'`, i.e.
                   permit exactly the global_admin role. The default map for
                   `assign_global_admin` is `['global_admin']` — the same single
                   role, and userHasEntitlement() does an exact in_array() match
                   (not a hasRole() level comparison), so the sets are identical.
                   The message stays role-shaped because that is what the
                   operator sees; the RULE is now the entitlement. */
                } elseif ($role === 'global_admin'
                          && !userHasEntitlement('assign_global_admin', $currentUser['role'] ?? null)) {
                    $error = 'Only Global Admin can assign the Global Admin role.';
                } elseif (roleLevel($role) > roleLevel($currentUser['role'])) {
                    $error = 'Cannot assign a role higher than your own.';
                } else {
                    try {
                        createUser($username, $password, $displayName ?: $username, $role);
                        $success = 'User "' . $username . '" created successfully.';
                    } catch (\RuntimeException $e) {
                        $error = $e->getMessage();
                    }
                }
                break;

            /* ----- Change role ----- */
            case 'change_role':
                $targetId = (int)($_POST['user_id'] ?? 0);
                $newRole  = $_POST['new_role'] ?? '';
                /* Promoting TO global_admin is its own entitlement (#1590, E1) —
                   the same rule the `create` branch above now applies. Checked
                   here rather than inside updateUserRole() because that helper
                   is shared with the api.php admin surface, which has its own
                   gate; putting the check at both call sites keeps each
                   surface's refusal in its own house style, and the helper's
                   own `$actingUser['role'] !== 'global_admin'` test (auth.php
                   ~:893) stays as defence in depth.
                   EQUIVALENCE: default map is ['global_admin'] — identical to
                   the helper's exact-role test, so nothing changes today. */
                if ($newRole === 'global_admin'
                    && !userHasEntitlement('assign_global_admin', $currentUser['role'] ?? null)) {
                    $error = 'Only Global Admin can assign the Global Admin role.';
                    break;
                }
                try {
                    updateUserRole($targetId, $newRole, $currentUser);
                    $success = 'Role updated successfully.';
                } catch (\RuntimeException $e) {
                    $error = $e->getMessage();
                }
                break;

            /* ----- Toggle active status ----- */
            case 'toggle_active':
                $targetId  = (int)($_POST['user_id'] ?? 0);
                $target    = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif ($targetId === $currentUser['id']) {
                    $error = 'Cannot deactivate your own account.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin') {
                    $error = 'Cannot modify a user at or above your role level.';
                } else {
                    $newState = !$target['is_active'];
                    /* #1698 — setUserActive() REFUSES to reactivate an erased
                       account (its identity is gone), and says so by returning
                       false. Reporting success regardless would be the
                       silent-no-op class: the admin clicks Enable, the page says
                       "activated", and nothing changed. */
                    if (setUserActive($targetId, $newState)) {
                        $success = 'User ' . ($newState ? 'enabled' : 'disabled') . ' successfully.';
                    } else {
                        $error = 'That account has been erased and cannot be re-enabled — '
                               . 'its username, email and personal data are gone. Create a new account instead.';
                    }
                }
                break;

            /* ----- Reset password ----- */
            case 'reset_password':
                $targetId    = (int)($_POST['user_id'] ?? 0);
                $newPassword = $_POST['new_password'] ?? '';
                $target      = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif (strlen($newPassword) < 8) {
                    $error = 'Password must be at least 8 characters.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin' && $targetId !== $currentUser['id']) {
                    $error = 'Cannot reset password for a user at or above your role level.';
                } else {
                    changeUserPassword($targetId, $newPassword);
                    $success = 'Password reset successfully for "' . $target['username'] . '".'
                        . ($targetId === (int)$currentUser['id'] ? ' Every other sign-in was ended, including the public app on this device, which will ask you to sign in again. You stay signed in to the admin area.' : '');
                }
                break;

            /* ----- Remove somebody's uploaded photo (#2300 W11) ----- */
            case 'remove_avatar':
                $targetId = (int)($_POST['user_id'] ?? 0);
                $target   = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin' && $targetId !== $currentUser['id']) {
                    $error = 'Cannot edit a user at or above your role level.';
                } else {
                    $removal = userAvatarAdminRemove(getDbMysqli(), $targetId, (int)$currentUser['id'], (string)($_POST['reason'] ?? ''));
                    if ($removal['ok']) {
                        $success = 'The photo of "' . $target['username'] . '" was removed. They now show as their initials.';
                    } else {
                        $error = $removal['message'];
                    }
                }
                break;

            /* ----- Cancel a waiting 30-day deletion (#2300). The same core as the API action. ----- */
            case 'cancel_deletion':
                $targetId = (int)($_POST['user_id'] ?? 0);
                $target   = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin' && $targetId !== $currentUser['id']) {
                    $error = 'Cannot edit a user at or above your role level.';
                } else {
                    require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion.php';
                    $cancelRes = accountDeletionAdminCancel(getDbMysqli(), $targetId, (int)$currentUser['id'], (string)($_POST['reason'] ?? ''));
                    if ($cancelRes['ok'] && $cancelRes['cancelled']) {
                        $success = 'The deletion of "' . $target['username'] . '" was cancelled. They have been told.';
                    } elseif ($cancelRes['ok']) {
                        $error = 'That deletion was no longer waiting.';
                    } else {
                        $error = $cancelRes['reason'] === 'not_waiting' ? 'No deletion is waiting for that person.' : 'A short reason is needed (at least 3 characters).';
                    }
                }
                break;

            /* ----- Hide, or show again, somebody's public profile page (#2300 W12) ----- */
            case 'set_profile_hidden':
                $targetId = (int)($_POST['user_id'] ?? 0);
                $target   = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin' && $targetId !== $currentUser['id']) {
                    $error = 'Cannot edit a user at or above your role level.';
                } else {
                    $hideIt = ($_POST['hidden'] ?? '1') === '1';
                    $ppRes = publicProfileAdminHide(getDbMysqli(), $targetId, (int)$currentUser['id'], $hideIt, (string)($_POST['reason'] ?? ''));
                    if ($ppRes['ok']) {
                        $success = $hideIt
                            ? 'The public page of "' . $target['username'] . '" is now hidden.'
                            : 'The public page of "' . $target['username'] . '" is shown again.';
                    } else {
                        $error = $ppRes['message'];
                    }
                }
                break;

            /* ----- Mark a report about a public page as handled (#2300 W12 follow-up) ----- */
            case 'handle_profile_report':
                $ppReport = publicProfileReportMarkHandled(getDbMysqli(), (int)($_POST['report_id'] ?? 0), (int)$currentUser['id']);
                if ($ppReport['ok']) {
                    $success = 'The report was marked handled.';
                } else {
                    $error = $ppReport['message'];
                }
                break;

            /* ----- Update profile ----- */
            case 'update_profile':
                $targetId    = (int)($_POST['user_id'] ?? 0);
                $displayName = trim($_POST['display_name'] ?? '');
                $email       = trim($_POST['email'] ?? '');
                $target      = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin' && $targetId !== $currentUser['id']) {
                    $error = 'Cannot edit a user at or above your role level.';
                } elseif ($displayName === '') {
                    $error = 'Display name cannot be empty.';
                } else {
                    $profileResult = updateUserProfile($targetId, $displayName, $email, (int)$currentUser['id']);
                    if ($profileResult['ok']) {
                        $success = 'Profile updated for "' . $target['username'] . '".'
                            . (($profileResult['emailChanged'] ?? false) ? ' The new email address must be confirmed before it counts as verified.' : '');
                    } else {
                        $error = match ($profileResult['reason']) {
                            'email_in_use'        => 'Another account already uses that email address.',
                            'invalid_email'       => 'That email address is not valid.',
                            'reauth_required'     => 'To change your own email address, use your account settings.',
                            'last_sign_in_method' => 'That would remove the only way this account can sign in.',
                            default               => 'Could not update the profile.',
                        };
                    }
                }
                break;

            /* ----- Rename (username change) ----- */
            case 'rename_user':
                $targetId    = (int)($_POST['user_id'] ?? 0);
                $newUsername = trim($_POST['new_username'] ?? '');
                $target      = getUserById($targetId);
                if (!$target) {
                    $error = 'User not found.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin' && $targetId !== $currentUser['id']) {
                    $error = 'Cannot rename a user at or above your role level.';
                } else {
                    $renameError = null;
                    if (renameUser($targetId, $newUsername, $renameError)) {
                        $success = 'User "' . $target['username']
                                 . '" renamed to "' . mb_strtolower(trim($newUsername)) . '".';
                    } else {
                        $error = $renameError ?? 'Could not rename user.';
                    }
                }
                break;

            /* ----- Change access tier ----- */
            case 'change_tier':
                $targetId = (int)($_POST['user_id']    ?? 0);
                $newTier  = trim((string)($_POST['new_tier'] ?? ''));
                $target   = getUserById($targetId);
                if (!userHasEntitlement('assign_user_tier', $currentUser['role'] ?? null)) {
                    $error = 'You do not have permission to change access tiers.';
                } elseif (!$target) {
                    $error = 'User not found.';
                } elseif ($newTier === '') {
                    $error = 'Pick a tier.';
                } else {
                    $db = getDbMysqli();
                    $stmt = $db->prepare('SELECT 1 FROM tblAccessTiers WHERE Name = ?');
                    $stmt->bind_param('s', $newTier);
                    $stmt->execute();
                    $exists = $stmt->get_result()->fetch_row() !== null;
                    $stmt->close();
                    if (!$exists) {
                        $error = 'Unknown access tier.';
                    } else {
                        $stmt = $db->prepare('UPDATE tblUsers SET AccessTier = ?, UpdatedAt = CURRENT_TIMESTAMP WHERE Id = ?');
                        $stmt->bind_param('si', $newTier, $targetId);
                        $stmt->execute();
                        $stmt->close();
                        $success = 'Access tier updated for "' . $target['username'] . '".';
                    }
                }
                break;

            /* ----- Erase user (anonymised tombstone, #1698) ----- */
            case 'delete':
                $targetId = (int)($_POST['user_id'] ?? 0);
                $target   = getUserById($targetId);
                /* Type-to-confirm, the #1218 §2 pattern, decided by the shared
                   PURE `userEraseConfirmMatches()` rather than inline — the
                   comparison has a case-folding subtlety worth stating once and
                   testing once, and an inline `!==` here had no runtime handle
                   at all (a mutant that replaced it with `false` went entirely
                   unnoticed by the guard). */
                $typed = (string)($_POST['confirm_username'] ?? '');
                if (!$target) {
                    $error = 'User not found.';
                } elseif ($targetId === $currentUser['id']) {
                    $error = 'Cannot erase your own account.';
                } elseif (roleLevel($target['role']) >= roleLevel($currentUser['role']) && $currentUser['role'] !== 'global_admin') {
                    $error = 'Cannot erase a user at or above your role level.';
                } elseif (!userEraseConfirmMatches($typed, (string)$target['username'])) {
                    $error = 'Type the username exactly to confirm the erasure.';
                } else {
                    try {
                        deleteUser($targetId);
                        $success = 'Account "' . $target['username'] . '" erased. Its personal data is gone'
                                 . ' and its private content deleted; anything it had already shared stays'
                                 . ' visible but locked. This cannot be undone.';
                    } catch (\Throwable $e) {
                        /* An unrun migration or a drifted FK graph is a refusal,
                           NOT a silent fall-back to the old hard delete — see
                           includes/account_lifecycle.php. The message names the
                           card to run, and the reader of this page is exactly
                           the person who can run it. mysqli under STRICT throws
                           rather than returning false (CLAUDE.md red flag), so
                           without this catch the page would white-screen. */
                        $error = $e->getMessage();
                    }
                }
                break;
        }
    }

    /* Refresh current user in case they edited themselves */
    $currentUser = getCurrentUser();
}

/* =========================================================================
 * FETCH DATA
 * ========================================================================= */

$db = getDbMysqli();
/* #1698 — the lifecycle state comes from the columns this query already reads
   plus `Status`, which is SELECT-gated: migrations here are web-run from
   /manage/setup-database and three docroots share ONE MySQL, so "it is in
   schema.sql" is not "it exists here", and mysqli under STRICT would THROW on an
   absent column rather than returning false. On an un-migrated install the NULL
   falls back to IsActive inside userStateFromRow() and this page reads exactly
   as it did before. (user_status.php is required at the top of this file.) */
$userStatusCol = userStatusColumnReady($db) ? 'Status' : 'NULL';
require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'account_deletion.php';
$userDeletionCol = accountDeletionColumnsReady($db) ? 'DeletionDueAt' : 'NULL';
$stmt = $db->prepare(
    'SELECT Id AS id, Username AS username, DisplayName AS display_name, Email AS email,
            Role AS role, IsActive AS is_active, ' . $userStatusCol . ' AS status, ' . $userDeletionCol . ' AS deletion_due_at,
            AccessTier AS access_tier, CreatedAt AS created_at
       FROM tblUsers
      ORDER BY CreatedAt ASC'
);
$stmt->execute();
$users = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
$stmt->close();

/* Who has an uploaded photo in place (#2300 W11): drives the "Remove photo" button. One query, no N+1; empty on an
   install that has not run the migration. */
$usersWithPhoto = [];
try {
    if (userAvatarPhotoTableReady($db)) {
        $pr = $db->query('SELECT UserId FROM tblUserAvatars WHERE ImageData IS NOT NULL AND RemovedAt IS NULL');
        while ($pr && ($prow = $pr->fetch_row())) { $usersWithPhoto[(int)$prow[0]] = true; }
        if ($pr) { $pr->close(); }
    }
} catch (\Throwable $e) {
    $usersWithPhoto = [];
}

/* Who has a public profile page (#2300 W12): true = an administrator has hidden it. Drives the Hide / Show buttons.
   One query, no N+1; empty on an install that has not run the migration. */
$usersWithProfile = [];
try {
    if (publicProfileTableReady($db)) {
        $ppq = $db->query('SELECT UserId, HiddenAt FROM tblUserPublicProfiles');
        while ($ppq && ($pprow = $ppq->fetch_row())) { $usersWithProfile[(int)$pprow[0]] = $pprow[1] !== null; }
        if ($ppq) { $ppq->close(); }
    }
} catch (\Throwable $e) {
    $usersWithProfile = [];
}

/* Reports about public pages (#2300 W12 follow-up): read only by people with the edit_users entitlement, the same one
   the hide button needs. Empty on an install that has not run the migration. */
$profileReports = userHasEntitlement('edit_users', $currentUser['role'] ?? null) ? publicProfileReportList($db, 50) : [];
$profileReportsOpen = count(array_filter($profileReports, static fn(array $r): bool => $r['handledAt'] === null));

/* Organisation memberships per user (#636). One round-trip groups
   the rows by UserId so the table renderer below can drop the list
   into a new column without an N+1 query. The table is gated on
   existence — pre-migration installs (or installs that never created
   any org) just see no extra column data. */
$orgsByUserId = [];
try {
    $stmt = $db->prepare(
        'SELECT m.UserId, o.Id AS org_id, o.Name AS org_name, m.Role AS member_role
           FROM tblOrganisationMembers m
           JOIN tblOrganisations o ON o.Id = m.OrgId
          ORDER BY o.Name ASC'
    );
    $stmt->execute();
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $orgsByUserId[(int)$row['UserId']][] = [
            'id'   => (int)$row['org_id'],
            'name' => (string)$row['org_name'],
            'role' => (string)($row['member_role'] ?? ''),
        ];
    }
    $stmt->close();
} catch (\Throwable $_e) {
    /* Org tables missing on a partly-migrated install — hide the
       column rather than breaking the page. */
    $orgsByUserId = [];
}

/* Available access tiers for the Change-tier modal. Falls back to an empty
   list if the table is missing (e.g. pre-migration DB) — in that case the
   Tier button is hidden rather than breaking the page. */
$accessTiers = [];
try {
    $stmt = $db->prepare(
        'SELECT Name, DisplayName, Level FROM tblAccessTiers ORDER BY Level ASC, Name ASC'
    );
    $stmt->execute();
    $accessTiers = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $stmt->close();
} catch (\Throwable $_e) { /* tier table not installed yet — hide control */ }

$canAssignTier = !empty($accessTiers) && userHasEntitlement('assign_user_tier', $currentUser['role'] ?? null);

$csrf = csrfToken();

/* Helper: can the current user manage this target user? */
function canManage(array $target, array $actor): bool {
    if ((int)$target['id'] === (int)$actor['id']) return true; /* can edit self (limited) */
    if ($actor['role'] === 'global_admin') return true;
    return roleLevel($target['role']) < roleLevel($actor['role']);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Users — iHymns Admin</title>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-libs.php'; ?>
    <!-- Shared iHymns palette + admin styles -->
    <link rel="stylesheet" href="/css/app.css?v=<?= filemtime(dirname(__DIR__) . "/css/app.css") ?>">
    <link rel="stylesheet" href="/css/admin.css?v=<?= filemtime(dirname(__DIR__) . "/css/admin.css") ?>">
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'head-favicon.php'; ?>
</head>
<body>
    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-nav.php'; ?>

    <div class="container-admin py-4">

        <h1 class="h4 mb-4"><i aria-hidden="true" class="bi bi-people me-2"></i>User Management</h1>

        <?php if ($success): ?>
            <div class="alert alert-success py-2 alert-dismissible fade show" role="status">
                <i aria-hidden="true" class="bi bi-check-circle me-1"></i><?= htmlspecialchars($success) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>
        <?php if ($error): ?>
            <div class="alert alert-danger py-2 alert-dismissible fade show" role="alert">
                <i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i><?= htmlspecialchars($error) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        <?php endif; ?>

        <?php if ($profileReports !== []): ?>
        <!-- Reports about public pages (#2300 W12 follow-up). Only administrators who can edit users see this. The person reported is never shown any of it. -->
        <div class="card-admin p-3 mb-4" id="profile-reports">
            <h2 class="h6 mb-3">Reports about public pages <span class="badge bg-<?= $profileReportsOpen > 0 ? 'warning text-dark' : 'secondary' ?> ms-1"><?= (int)$profileReportsOpen ?> open</span></h2>
            <div class="table-responsive">
                <table class="table table-sm table-borderless mb-0 admin-table-responsive">
                    <thead><tr>
                        <th scope="col" data-col-priority="primary">Page</th>
                        <th scope="col" data-col-priority="primary">Reason</th>
                        <th scope="col" data-col-priority="secondary">Note</th>
                        <th scope="col" data-col-priority="tertiary">Reply address</th>
                        <th scope="col" data-col-priority="tertiary">Reported by</th>
                        <th scope="col" data-col-priority="secondary">When</th>
                        <th scope="col" data-col-priority="primary">Status</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($profileReports as $pr): ?>
                        <tr>
                            <td data-label="Page"><?php if ($pr['handle'] !== ''): ?><a href="/profile/<?= htmlspecialchars(rawurlencode($pr['handle']), ENT_QUOTES) ?>" target="_blank" rel="noopener noreferrer">@<?= htmlspecialchars($pr['handle'], ENT_QUOTES) ?></a><?php else: ?><?= htmlspecialchars($pr['displayName'], ENT_QUOTES) ?><?php endif; ?></td>
                            <td data-label="Reason"><?= htmlspecialchars($pr['reasonLabel'], ENT_QUOTES) ?></td>
                            <td data-label="Note"><?= $pr['note'] !== '' ? htmlspecialchars($pr['note'], ENT_QUOTES) : '<span class="text-muted">—</span>' ?></td>
                            <td data-label="Reply address"><?= $pr['replyEmail'] !== '' ? htmlspecialchars($pr['replyEmail'], ENT_QUOTES) : '<span class="text-muted">—</span>' ?></td>
                            <td data-label="Reported by"><?= $pr['reporter'] !== '' ? htmlspecialchars($pr['reporter'], ENT_QUOTES) : '<span class="text-muted">Not signed in</span>' ?></td>
                            <td data-label="When"><?= ihymnsTimeHtml($pr['createdAt']) ?></td>
                            <td data-label="Status">
                                <?php if ($pr['handledAt'] === null): ?>
                                <form method="POST" class="d-inline" data-unsaved="off" data-unsaved-reason="One-click button; nothing typed to lose">
                                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                    <input type="hidden" name="action" value="handle_profile_report">
                                    <input type="hidden" name="report_id" value="<?= (int)$pr['id'] ?>">
                                    <button type="submit" class="btn btn-sm btn-outline-success">Mark handled</button>
                                </form>
                                <?php else: ?>
                                <span class="text-muted small">Handled<?= $pr['handledBy'] !== '' ? ' by ' . htmlspecialchars($pr['handledBy'], ENT_QUOTES) : '' ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <p class="small text-muted mt-2 mb-0">Handled reports are deleted <?= (int)PUBLIC_PROFILE_REPORT_KEEP_DAYS ?> days after they were handled. The person a report is about is never told it exists.</p>
        </div>
        <?php endif; ?>

        <!-- Existing users -->
        <div class="card-admin p-3 mb-4">
            <h2 class="h6 mb-3">All Users <span class="badge bg-secondary ms-1"><?= count($users) ?></span></h2>
            <div class="table-responsive">
                <table class="table table-sm table-borderless mb-0 cp-sortable admin-table-responsive">
                    <thead>
                        <tr class="text-muted small">
                            <th scope="col" data-sort-key="username"     data-sort-type="text">Username</th>
                            <th scope="col" data-sort-key="display_name" data-sort-type="text">Display Name</th>
                            <th scope="col" data-sort-key="email"        data-sort-type="text">Email</th>
                            <th scope="col" data-sort-key="role"         data-sort-type="text">Role</th>
                            <th scope="col" data-sort-key="tier"         data-sort-type="text"
                                title="Access tier — controls lyrics / audio / MIDI / PDF / offline access for regular users">Tier</th>
                            <th scope="col" data-sort-key="orgs"         data-sort-type="text"
                                title="Organisations this user is a direct member of (#636) — the user inherits each org's licence-derived tier transitively up the nesting chain">Orgs</th>
                            <th scope="col" data-sort-key="status"       data-sort-type="text">Status</th>
                            <th scope="col" class="text-end">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                        <?php $manageable = canManage($u, $currentUser); $isSelf = ((int)$u['id'] === $currentUser['id']); ?>
                        <tr class="user-row">
                            <td>
                                <code><?= htmlspecialchars($u['username']) ?></code>
                                <?php if ($isSelf): ?><span class="badge bg-info text-dark" style="font-size:0.6rem">You</span><?php endif; ?>
                            </td>
                            <td><?= htmlspecialchars($u['display_name']) ?></td>
                            <td class="text-muted small"><?= htmlspecialchars($u['email'] ?? '') ?></td>
                            <td>
                                <span class="badge <?= match($u['role']) {
                                    'global_admin' => 'bg-danger',
                                    'admin'        => 'bg-warning text-dark',
                                    'editor'       => 'bg-primary',
                                    default        => 'bg-secondary',
                                } ?>" style="font-size: 0.7rem;">
                                    <?= htmlspecialchars(roleLabel($u['role'])) ?>
                                </span>
                            </td>
                            <td>
                                <span class="badge text-bg-secondary border border-secondary" style="font-size: 0.7rem;">
                                    <?= htmlspecialchars((string)($u['access_tier'] ?? 'free')) ?>
                                </span>
                            </td>
                            <td class="small">
                                <?php
                                    $userOrgs = $orgsByUserId[(int)$u['id']] ?? [];
                                    if (empty($userOrgs)):
                                ?>
                                    <span class="text-muted">—</span>
                                <?php else: ?>
                                    <?php foreach ($userOrgs as $i => $org): ?>
                                        <a class="badge bg-info-subtle text-info-emphasis text-decoration-none"
                                           href="/manage/organisations.php?edit=<?= (int)$org['id'] ?>"
                                           title="<?= htmlspecialchars($org['name']) ?><?= $org['role'] !== '' ? ' — ' . htmlspecialchars($org['role']) : '' ?>"><?= htmlspecialchars($org['name']) ?></a><?= $i < count($userOrgs) - 1 ? ' ' : '' ?>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php
                                /* #1698 — THREE states, clearly distinguished. Before this,
                                   "not active" rendered as "Disabled" whether the account had
                                   been switched off (reversible) or erased (a tombstone that
                                   can never come back). An admin looking at the list could not
                                   tell which, which is precisely the distinction the owner asked
                                   for. Derived from the row already fetched — no extra query. */
                                $uState = userStateFromRow(
                                    $u['is_active'] !== null ? (int)$u['is_active'] : null,
                                    $u['status']    !== null ? (string)$u['status'] : null
                                );
                                /* Colour, label and tooltip come from the ONE shared
                                   presentation helper, so the next admin surface that shows
                                   account state cannot invent a fourth vocabulary — and so a
                                   test can CALL the mapping instead of grepping this file. */
                                $uStateMeta = userStateBadge($uState);
                                ?>
                                <span class="<?= $uStateMeta[0] ?> small"
                                      title="<?= htmlspecialchars($uStateMeta[2]) ?>">
                                    <i class="bi bi-circle-fill" style="font-size:0.5rem" aria-hidden="true"></i>
                                    <?= htmlspecialchars($uStateMeta[1]) ?>
                                </span>
                            </td>
                            <td class="text-end user-actions">
                                <?php /* The buttons' values travel in data- attributes, which the browser hands to the
                                   script as plain text, so a name with an apostrophe works. Never put a value
                                   inside an on…= attribute (tests/php/test-inline-handler-values.php). */ ?>
                                <?php if ($manageable): ?>
                                    <!-- Edit Profile -->
                                    <button class="btn btn-outline-info" title="Edit profile"
                                            aria-label="Edit profile for <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-display-name="<?= htmlspecialchars($u['display_name'], ENT_QUOTES) ?>"
                                            data-email="<?= htmlspecialchars($u['email'] ?? '', ENT_QUOTES) ?>"
                                            onclick="openEditModal(+this.dataset.userId, this.dataset.displayName, this.dataset.email)">
                                        <i class="bi bi-pencil" aria-hidden="true"></i>
                                    </button>
                                    <!-- Rename (change username) -->
                                    <button class="btn btn-outline-info" title="Rename user"
                                            aria-label="Rename user <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            onclick="openRenameModal(+this.dataset.userId, this.dataset.username)">
                                        <i class="bi bi-at" aria-hidden="true"></i>
                                    </button>
                                    <!-- Change Role (not for self) -->
                                    <?php if (!$isSelf): ?>
                                    <button class="btn btn-outline-warning" title="Change role"
                                            aria-label="Change role for <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-role="<?= htmlspecialchars((string)$u['role'], ENT_QUOTES) ?>"
                                            onclick="openRoleModal(+this.dataset.userId, this.dataset.username, this.dataset.role)">
                                        <i class="bi bi-shield" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <!-- Change Access Tier -->
                                    <?php if ($canAssignTier): ?>
                                    <button type="button" class="btn btn-outline-info"
                                            title="Change access tier"
                                            aria-label="Change access tier for <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-tier="<?= htmlspecialchars((string)($u['access_tier'] ?? ''), ENT_QUOTES) ?>"
                                            onclick="openTierModal(+this.dataset.userId, this.dataset.username, this.dataset.tier)">
                                        <i class="bi bi-stars" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <!-- Remove photo (#2300 W11): only when the person has one. Needs a written reason. -->
                                    <?php if (isset($usersWithPhoto[(int)$u['id']]) && !$isSelf): ?>
                                    <button class="btn btn-outline-warning" title="Remove photo"
                                            aria-label="Remove the photo of <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            onclick="openAvatarModal(+this.dataset.userId, this.dataset.username)">
                                        <i class="bi bi-person-bounding-box" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <!-- Cancel a waiting 30-day deletion (#2300): only while one is waiting. Needs a written reason. -->
                                    <?php if (!empty($u['deletion_due_at']) && !$isSelf): ?>
                                    <button class="btn btn-outline-warning" title="Cancel the waiting deletion"
                                            aria-label="Cancel the waiting deletion of <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            onclick="openCancelDeletionModal(+this.dataset.userId, this.dataset.username)">
                                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <!-- Hide / show public profile page (#2300 W12): only when the person has one. Hiding needs a written reason. -->
                                    <?php if (isset($usersWithProfile[(int)$u['id']]) && !$isSelf): ?>
                                    <button class="btn btn-outline-warning" title="<?= $usersWithProfile[(int)$u['id']] ? 'Show public page again' : 'Hide public page' ?>"
                                            aria-label="<?= $usersWithProfile[(int)$u['id']] ? 'Show again' : 'Hide' ?> the public page of <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-hidden="<?= $usersWithProfile[(int)$u['id']] ? '1' : '0' ?>"
                                            onclick="openProfileModal(+this.dataset.userId, this.dataset.username, this.dataset.hidden === '1')">
                                        <i class="bi <?= $usersWithProfile[(int)$u['id']] ? 'bi-eye' : 'bi-eye-slash' ?>" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <!-- Help them sign in (#2300 W3): a one-use link, for a person with no email. Not for yourself. -->
                                    <?php if (!$isSelf && $uState !== 'deleted' && empty($u['email']) && userHasEntitlement('edit_users', $currentUser['role'] ?? null)): ?>
                                    <button type="button" class="btn btn-outline-secondary" title="Help them sign in"
                                            data-reset-help-admin="site" data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            aria-label="Help <?= htmlspecialchars($u['username'], ENT_QUOTES) ?> sign in">
                                        <i class="bi bi-life-preserver" aria-hidden="true"></i>
                                    </button>
                                    <?php endif; ?>
                                    <!-- Reset Password -->
                                    <button class="btn btn-outline-secondary" title="Reset password"
                                            aria-label="Reset password for <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            data-user-id="<?= (int)$u['id'] ?>"
                                            data-username="<?= htmlspecialchars($u['username'], ENT_QUOTES) ?>"
                                            onclick="openPasswordModal(+this.dataset.userId, this.dataset.username)">
                                        <i class="bi bi-key" aria-hidden="true"></i>
                                    </button>
                                    <!-- Disable / Enable (not for self).
                                         #1698 — an ERASED account is a tombstone with no identity
                                         left, so setUserActive() refuses to re-enable it. The
                                         button is hidden here to match: offering a control the
                                         server will refuse is the promise-the-server-won't-keep
                                         shape this codebase keeps removing. -->
                                    <?php if (!$isSelf && $uState !== 'deleted'): ?>
                                    <form method="POST" class="d-inline" data-confirm="<?= $u['is_active'] ? 'Disable' : 'Enable' ?> user <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>?<?= $u['is_active'] ? ' They will be signed out everywhere and cannot sign in until re-enabled. Nothing is deleted.' : '' ?>" data-confirm-label="<?= $u['is_active'] ? 'Disable' : 'Enable' ?>">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                        <input type="hidden" name="action" value="toggle_active">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <button class="btn <?= $u['is_active'] ? 'btn-outline-warning' : 'btn-outline-success' ?>"
                                                title="<?= $u['is_active'] ? 'Disable (reversible)' : 'Enable' ?>"
                                                aria-label="<?= $u['is_active'] ? 'Disable' : 'Enable' ?> <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>">
                                            <i class="bi <?= $u['is_active'] ? 'bi-pause-circle' : 'bi-play-circle' ?>" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    <!-- Erase (not for self; not twice).
                                         DELIBERATELY NOT LABELLED "delete": what it does is
                                         anonymise. The confirm names the three consequences the
                                         admin is actually choosing between, and the server ALSO
                                         requires the username typed into the field below (#1218
                                         §2) — a JS confirm() is dismissible and is an affordance,
                                         never the gate. -->
                                    <?php if (!$isSelf && $uState !== 'deleted'): ?>
                                    <form data-unsaved="off" data-unsaved-reason="Typed-confirmation erase: the typed name is a safety check, not work to keep" method="POST" class="d-inline"
                                          data-confirm="Erase account <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>?&#10;&#10;This anonymises the account and deletes its private data (set lists, favourites, tokens, subscriptions). Content it already published stays visible but locked. It CANNOT be undone — to switch the account off reversibly, use Disable instead." data-confirm-label="Erase">
                                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                        <label class="visually-hidden" for="confirm-erase-<?= (int)$u['id'] ?>">Type <?= htmlspecialchars($u['username']) ?> to confirm erasure</label>
                                        <input type="text" class="form-control form-control-sm d-inline-block user-erase-confirm"
                                               id="confirm-erase-<?= (int)$u['id'] ?>" name="confirm_username"
                                               style="width:9rem" autocomplete="off" spellcheck="false"
                                               placeholder="type username">
                                        <button class="btn btn-outline-danger" title="Erase account (irreversible)"
                                                aria-label="Erase account <?= htmlspecialchars($u['username'], ENT_QUOTES) ?>">
                                            <i class="bi bi-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="text-muted small">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Create new user form -->
        <div class="card-admin p-3">
            <h2 class="h6 mb-3"><i aria-hidden="true" class="bi bi-person-plus me-2"></i>Create New User</h2>

            <form data-unsaved method="POST">
                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                <input type="hidden" name="action" value="create">

                <div class="row mb-3">
                    <div class="col-md-6">
                        <label for="username" class="form-label">Username <span class="text-danger">*</span></label>
                        <input type="text" class="form-control" id="username" name="username"
                               value="<?= htmlspecialchars($_POST['action'] ?? '') === 'create' ? htmlspecialchars($_POST['username'] ?? '') : '' ?>" minlength="3" required>
                    </div>
                    <div class="col-md-6">
                        <label for="display_name" class="form-label">Display Name</label>
                        <input type="text" class="form-control" id="display_name" name="display_name"
                               value="<?= htmlspecialchars($_POST['action'] ?? '') === 'create' ? htmlspecialchars($_POST['display_name'] ?? '') : '' ?>" placeholder="Defaults to username">
                    </div>
                </div>

                <div class="row mb-3">
                    <div class="col-md-6">
                        <label for="password" class="form-label">Password <span class="text-danger">*</span></label>
                        <input type="password" class="form-control" id="password" name="password" minlength="8" required>
                    </div>
                    <div class="col-md-6">
                        <label for="password_confirm" class="form-label">Confirm Password <span class="text-danger">*</span></label>
                        <input type="password" class="form-control" id="password_confirm" name="password_confirm" minlength="8" required>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="role" class="form-label">Role</label>
                    <select class="form-select" id="role" name="role">
                        <option value="user">User — can save setlists centrally</option>
                        <option value="editor" selected>Curator / Editor — can edit songs</option>
                        <option value="admin">Admin — full access including user management</option>
                        <?php if ($currentUser['role'] === 'global_admin'): ?>
                        <option value="global_admin">Global Admin — unrestricted access</option>
                        <?php endif; ?>
                    </select>
                </div>

                <button type="submit" class="btn btn-amber">
                    <i aria-hidden="true" class="bi bi-person-plus me-1"></i>Create User
                </button>
            </form>
        </div>
    </div>

    <!-- ================================================================
         MODALS
         ================================================================ -->

    <!-- Edit Profile Modal -->
    <!-- a11y audit G2 follow-up (2026-08-30, M6 pattern): wire the modal-title heading to the dialog. -->
    <div class="modal fade" id="editModal" tabindex="-1" aria-labelledby="editModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="update_profile">
                    <input type="hidden" name="user_id" id="edit-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="editModal-label"><i aria-hidden="true" class="bi bi-pencil me-2"></i>Edit Profile</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="edit-display-name">Display Name</label>
                            <input type="text" class="form-control" name="display_name" id="edit-display-name" required>
                        </div>
                        <div class="mb-3">
                            <label class="form-label" for="edit-email">Email</label>
                            <input type="email" class="form-control" name="email" id="edit-email" placeholder="Optional">
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-amber">Save Changes</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Remove Photo Modal (#2300 W11): the reason is required and is written to the activity log. -->
    <div class="modal fade" id="avatarModal" tabindex="-1" aria-labelledby="avatarModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="A short pop-up reason; nothing worth keeping as a draft" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="remove_avatar">
                    <input type="hidden" name="user_id" id="avatar-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="avatarModal-label"><i aria-hidden="true" class="bi bi-person-bounding-box me-2"></i>Remove photo — <span id="avatar-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="avatar-reason">Why is the photo being removed?</label>
                            <input type="text" class="form-control" name="reason" id="avatar-reason" minlength="3" maxlength="<?= (int)USER_AVATAR_REASON_MAX ?>" required>
                            <div class="form-text">This is written to the activity log. The person will show as their initials and can upload a different picture.</div>
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-warning">Remove photo</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Cancel a waiting deletion (#2300): the reason is required and is written to the activity log. -->
    <div class="modal fade" id="cancelDeletionModal" tabindex="-1" aria-labelledby="cancelDeletionModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="A short pop-up reason; nothing worth keeping as a draft" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="cancel_deletion">
                    <input type="hidden" name="user_id" id="cancel-deletion-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="cancelDeletionModal-label"><i aria-hidden="true" class="bi bi-arrow-counterclockwise me-2"></i>Cancel the deletion — <span id="cancel-deletion-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="cancel-deletion-reason">Why is the deletion being cancelled?</label>
                            <input type="text" class="form-control" name="reason" id="cancel-deletion-reason" minlength="3" maxlength="500" required>
                            <div class="form-text">This is written to the activity log. The person is told by notice and, if they have an email address, by email.</div>
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Keep waiting</button>
                        <button type="submit" class="btn btn-warning">Cancel the deletion</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Hide / show public page modal (#2300 W12): the reason is required when hiding and is written to the activity log. -->
    <div class="modal fade" id="profileModal" tabindex="-1" aria-labelledby="profileModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="A short pop-up reason; nothing worth keeping as a draft" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="set_profile_hidden">
                    <input type="hidden" name="hidden" id="profile-hidden" value="1">
                    <input type="hidden" name="user_id" id="profile-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="profileModal-label"><i aria-hidden="true" class="bi bi-eye-slash me-2"></i><span id="profile-title-word">Hide</span> public page — <span id="profile-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="profile-reason">Why is the page being hidden?</label>
                            <input type="text" class="form-control" name="reason" id="profile-reason" minlength="3" maxlength="<?= (int)PUBLIC_PROFILE_REASON_MAX ?>">
                            <div class="form-text" id="profile-reason-help">This is written to the activity log and shown to the person. The page answers "not found" to everyone else.</div>
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-warning" id="profile-submit">Hide public page</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Change Role Modal -->
    <!-- a11y audit G2 follow-up (2026-08-30) — see the editModal comment above. -->
    <div class="modal fade" id="roleModal" tabindex="-1" aria-labelledby="roleModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="One-click choice in a pop-up that is filled in when it opens: nothing typed to lose" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="change_role">
                    <input type="hidden" name="user_id" id="role-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="roleModal-label"><i aria-hidden="true" class="bi bi-shield me-2"></i>Change Role — <span id="role-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <select class="form-select" name="new_role" id="role-select">
                            <option value="user">User — can save setlists centrally</option>
                            <option value="editor">Curator / Editor — can edit songs</option>
                            <option value="admin">Admin — full access including user management</option>
                            <?php if ($currentUser['role'] === 'global_admin'): ?>
                            <option value="global_admin">Global Admin — unrestricted access</option>
                            <?php endif; ?>
                        </select>
                        <div class="form-text" style="color: var(--ih-text-muted);">
                            You cannot assign a role higher than your own.
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-amber">Update Role</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Rename User Modal -->
    <!-- a11y audit G2 follow-up (2026-08-30) — see the editModal comment above. -->
    <div class="modal fade" id="renameModal" tabindex="-1" aria-labelledby="renameModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="rename_user">
                    <input type="hidden" name="user_id" id="rename-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="renameModal-label"><i aria-hidden="true" class="bi bi-at me-2"></i>Rename — <span id="rename-current-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="rename-new-username">New username</label>
                            <input type="text" class="form-control" name="new_username" id="rename-new-username"
                                   minlength="3" maxlength="100" pattern="[A-Za-z0-9_.\-]+"
                                   autocomplete="off" autocapitalize="none" spellcheck="false" required>
                            <div class="form-text" style="color: var(--ih-text-muted);">
                                Letters (any case), numbers, dots, dashes and underscores. 3–100 characters.
                                Usernames are unique case-insensitively — "Alice" and "alice" cannot coexist.
                            </div>
                        </div>
                        <div class="alert alert-info py-2 small mb-0" role="status">
                            <i aria-hidden="true" class="bi bi-info-circle me-1"></i>
                            Existing tokens, setlists, favourites and revisions stay tied to the
                            user. Old login attempts logged under the previous username remain in
                            the audit history.
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-amber">Rename</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <!-- Change Access Tier Modal -->
    <?php if ($canAssignTier): ?>
    <div class="modal fade" id="tierModal" tabindex="-1" aria-labelledby="tierModalLabel" aria-hidden="true">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="One-click choice in a pop-up that is filled in when it opens: nothing typed to lose" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="change_tier">
                    <input type="hidden" name="user_id" id="tier-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="tierModalLabel"><i class="bi bi-stars me-2" aria-hidden="true"></i>Change Access Tier — <span id="tier-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <label class="form-label small" for="tier-select">Access tier</label>
                        <select class="form-select" name="new_tier" id="tier-select">
                            <?php foreach ($accessTiers as $at): ?>
                                <option value="<?= htmlspecialchars($at['Name']) ?>">
                                    <?= htmlspecialchars($at['DisplayName']) ?>
                                    — <code><?= htmlspecialchars($at['Name']) ?></code>
                                    (level <?= (int)$at['Level'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div class="form-text" style="color: var(--ih-text-muted);">
                            Controls whether the user can view copyrighted lyrics, play audio,
                            download MIDI / sheet music, and save songs offline. Tiers are defined in
                            <a href="/manage/tiers" class="text-info">Access Tiers</a>.
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-amber-solid">Update tier</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    <?php endif; ?>

    <!-- Reset Password Modal -->
    <!-- a11y audit G2 follow-up (2026-08-30) — see the editModal comment above. -->
    <div class="modal fade" id="passwordModal" tabindex="-1" aria-labelledby="passwordModal-label">
        <div class="modal-dialog">
            <div class="modal-content" style="background: var(--ih-surface); color: var(--ih-text); border-color: var(--ih-border);">
                <form data-unsaved="off" data-unsaved-reason="A new password is never kept as a draft or warned about on leaving" method="POST">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf) ?>">
                    <input type="hidden" name="action" value="reset_password">
                    <input type="hidden" name="user_id" id="pw-user-id">
                    <div class="modal-header" style="border-color: var(--ih-border);">
                        <h5 class="modal-title" id="passwordModal-label"><i aria-hidden="true" class="bi bi-key me-2"></i>Reset Password — <span id="pw-username"></span></h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label" for="pw-new-password">New Password</label>
                            <input type="password" class="form-control" name="new_password" id="pw-new-password" minlength="8" required
                                   placeholder="Minimum 8 characters">
                        </div>
                        <div class="alert alert-warning py-2 small mb-0" role="alert">
                            <i aria-hidden="true" class="bi bi-exclamation-triangle me-1"></i>
                            This will invalidate all active sessions and API tokens for this user.
                        </div>
                    </div>
                    <div class="modal-footer" style="border-color: var(--ih-border);">
                        <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-danger">Reset Password</button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        /* Open Edit Profile modal */
        function openEditModal(userId, displayName, email) {
            document.getElementById('edit-user-id').value = userId;
            document.getElementById('edit-display-name').value = displayName;
            document.getElementById('edit-email').value = email;
            /* Filled by script, so take this as the "nothing changed yet" state; closing gives up
               anything typed (#2570, js/modules/unsaved-changes.js). */
            const popUp = document.getElementById('editModal');
            const accept = () => window.iHymnsUnsaved?.rebaseline(popUp.querySelector('form'));
            accept();
            popUp.addEventListener('hidden.bs.modal', accept, { once: true });
            new bootstrap.Modal(popUp).show();
        }

        /* Open Cancel-deletion modal (#2300) */
        function openCancelDeletionModal(userId, username) {
            document.getElementById('cancel-deletion-user-id').value = userId;
            document.getElementById('cancel-deletion-username').textContent = username;
            document.getElementById('cancel-deletion-reason').value = '';
            new bootstrap.Modal(document.getElementById('cancelDeletionModal')).show();
        }

        /* Open Change Role modal */
        function openRoleModal(userId, username, currentRole) {
            document.getElementById('role-user-id').value = userId;
            document.getElementById('role-username').textContent = username;
            document.getElementById('role-select').value = currentRole;
            new bootstrap.Modal(document.getElementById('roleModal')).show();
        }

        /* Open Remove-photo modal (#2300 W11) */
        function openAvatarModal(userId, username) {
            document.getElementById('avatar-user-id').value = userId;
            document.getElementById('avatar-username').textContent = username;
            document.getElementById('avatar-reason').value = '';
            new bootstrap.Modal(document.getElementById('avatarModal')).show();
        }

        /* Open Hide / Show public page modal (#2300 W12) */
        function openProfileModal(userId, username, isHidden) {
            document.getElementById('profile-user-id').value = userId;
            document.getElementById('profile-username').textContent = username;
            document.getElementById('profile-hidden').value = isHidden ? '0' : '1';
            document.getElementById('profile-title-word').textContent = isHidden ? 'Show' : 'Hide';
            document.getElementById('profile-submit').textContent = isHidden ? 'Show public page again' : 'Hide public page';
            var reason = document.getElementById('profile-reason');
            reason.value = '';
            reason.required = !isHidden;
            document.getElementById('profile-reason-help').hidden = isHidden;
            reason.closest('.mb-3').hidden = isHidden;
            new bootstrap.Modal(document.getElementById('profileModal')).show();
        }

        /* Open Reset Password modal */
        function openPasswordModal(userId, username) {
            document.getElementById('pw-user-id').value = userId;
            document.getElementById('pw-username').textContent = username;
            new bootstrap.Modal(document.getElementById('passwordModal')).show();
        }

        /* Open Change-tier modal */
        function openTierModal(userId, username, currentTier) {
            document.getElementById('tier-user-id').value = userId;
            document.getElementById('tier-username').textContent = username;
            const sel = document.getElementById('tier-select');
            if (sel && currentTier) {
                const match = Array.from(sel.options).find(o => o.value === currentTier);
                if (match) sel.value = currentTier;
            }
            new bootstrap.Modal(document.getElementById('tierModal')).show();
        }

        /* Open Rename modal */
        function openRenameModal(userId, currentUsername) {
            document.getElementById('rename-user-id').value = userId;
            document.getElementById('rename-current-username').textContent = currentUsername;
            const input = document.getElementById('rename-new-username');
            input.value = currentUsername;
            /* Filled by script, so take this as the "nothing changed yet" state; closing gives up
               anything typed (#2570, js/modules/unsaved-changes.js). */
            const popUp = document.getElementById('renameModal');
            const accept = () => window.iHymnsUnsaved?.rebaseline(popUp.querySelector('form'));
            accept();
            popUp.addEventListener('hidden.bs.modal', accept, { once: true });
            new bootstrap.Modal(popUp).show();
            setTimeout(() => { input.focus(); input.select(); }, 200);
        }
    </script>
    <!-- Sortable table headers (#644). -->
    <script type="module">
        import { bootSortableTables } from '/js/modules/admin-table-sort.js?v=<?= filemtime(dirname(__DIR__) . '/js/modules/admin-table-sort.js') ?>';
        bootSortableTables();
    </script>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'reset-help-dialog.php'; ?>

    <?php require __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'admin-footer.php'; ?>
</body>
</html>
