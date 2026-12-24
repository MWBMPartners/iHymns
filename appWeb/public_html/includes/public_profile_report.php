<?php

declare(strict_types=1);

/**
 * iHymns — Private reports about a public profile page (#2300, plan phase W12 follow-up)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5
 * ----
 * Anybody looking at /profile/<handle> can press "Report this page", pick a reason, and (if they like)
 * add a short note and an email address for a reply. The report goes into a private list that only
 * administrators who may edit users can open. It never goes to a public place, it automatically names the
 * page it is about, and the person who owns the page is never told it exists.
 *
 * ONE CORE (rule #22)
 * -------------------
 * The API actions `public_profile_report`, `admin_public_profile_reports` and
 * `admin_public_profile_report_handle`, and the "Reports" card on /manage/users, all call the functions
 * here. Nobody else writes `tblPublicProfileReports`.
 *
 * WHAT IS KEPT, AND FOR HOW LONG
 * ------------------------------
 * The reason, the optional note, the optional reply email, the signed-in reporter's account number (if the
 * reporter was signed in), the time, and who handled it and when. A handled report is deleted after
 * PUBLIC_PROFILE_REPORT_KEEP_DAYS days by the nightly tidy-up (appWeb/.sql/cleanup.php, which holds the same
 * number because it cannot load files from the docroot, rule #41). A report nobody has handled is kept
 * until somebody does. The reply email is blanked if the reporter's account is erased (includes/account_lifecycle.php).
 *
 * WHO CAN SEE A REPORT
 * --------------------
 * Only the administrator list below, which asks the SAME entitlement the sibling hide action asks
 * (`edit_users`). The report is NEVER put in the reported person's data download, and the profile page
 * never reveals that a report exists (it renders the same form for every visitor).
 *
 * @see appWeb/public_html/includes/public_profile.php  the profile core (finds a visible page)
 * @see appWeb/.sql/migrate-public-profile-reports.php  the table
 */

require_once __DIR__ . DIRECTORY_SEPARATOR . 'public_profile.php';

/** Longest optional note, in characters. */
const PUBLIC_PROFILE_REPORT_NOTE_MAX = 500;
/** Longest reply email (the column holds 255). */
const PUBLIC_PROFILE_REPORT_EMAIL_MAX = 255;
/** A handled report is deleted this many days after it was handled (appWeb/.sql/cleanup.php holds the same number). */
const PUBLIC_PROFILE_REPORT_KEEP_DAYS = 365;
/** At most this many reports may be sent about ONE page in 24 hours, whoever sends them. */
const PUBLIC_PROFILE_REPORT_PER_PAGE_PER_DAY = 10;
/** At most this many reports from one client address per hour (per-address is right here: nobody is signed in). */
const PUBLIC_PROFILE_REPORT_PER_CLIENT_PER_HOUR = 5;

/**
 * The ONE list of reasons a page can be reported for: key (stored) => the plain words shown to people.
 * A VARCHAR checked here, never an ENUM (rule #20): add a reason by adding a line.
 *
 * @return array<string,string>
 */
function publicProfileReportReasons(): array
{
    return [
        'offensive'     => 'It is offensive or abusive',
        'impersonation' => 'It pretends to be somebody else',
        'personal_info' => 'It shows personal information that should not be public',
        'spam'          => 'It is spam or advertising',
        'other'         => 'Something else (please say in the note)',
    ];
}

/**
 * PURE: check what a visitor sent and return the clean values, or a refusal with a machine `reason` word.
 *
 * @param array<string,mixed> $in raw input: reason, note, replyEmail
 * @return array{ok:true,reason:string,note:?string,replyEmail:?string}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileReportCheck(array $in): array
{
    $reason = is_string($in['reason'] ?? null) ? trim((string)$in['reason']) : '';
    if ($reason === '' || !array_key_exists($reason, publicProfileReportReasons())) {
        return ['ok' => false, 'reason' => 'reason_invalid', 'message' => 'Please choose a reason.', 'status' => 400];
    }

    $note = null;
    if (isset($in['note']) && is_string($in['note'])) {
        $clean = trim((string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]+/u', '', $in['note']));
        if (mb_strlen($clean, 'UTF-8') > PUBLIC_PROFILE_REPORT_NOTE_MAX) {
            return ['ok' => false, 'reason' => 'note_too_long', 'message' => 'The note must be ' . PUBLIC_PROFILE_REPORT_NOTE_MAX . ' characters or fewer.', 'status' => 400];
        }
        $note = $clean === '' ? null : $clean;
    }
    if ($reason === 'other' && $note === null) {
        return ['ok' => false, 'reason' => 'note_required', 'message' => 'Please say in the note what is wrong.', 'status' => 400];
    }

    $email = null;
    if (isset($in['replyEmail']) && is_string($in['replyEmail'])) {
        $candidate = trim($in['replyEmail']);
        if ($candidate !== '') {
            if (strlen($candidate) > PUBLIC_PROFILE_REPORT_EMAIL_MAX || filter_var($candidate, FILTER_VALIDATE_EMAIL) === false) {
                return ['ok' => false, 'reason' => 'email_invalid', 'message' => 'That email address does not look right. You can leave it empty.', 'status' => 400];
            }
            $email = $candidate;
        }
    }

    return ['ok' => true, 'reason' => $reason, 'note' => $note, 'replyEmail' => $email];
}

/** Is `tblPublicProfileReports` present on this install? (The migration may not have run.) */
function publicProfileReportTableReady(\mysqli $db): bool
{
    static $ready = null;
    if ($ready === null) {
        try {
            $r = $db->query("SELECT 1 FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tblPublicProfileReports' LIMIT 1");
            $ready = $r && $r->fetch_row() !== null;
            if ($r) { $r->close(); }
        } catch (\Throwable $e) {
            $ready = false;
        }
    }
    return $ready;
}

/**
 * Record a report about the page at `$handleRaw`. The page is found through the SAME function the public
 * page uses, so an unknown, switched-off or hidden page cannot be told apart (all give 404 `not_found`).
 *
 * @return array{ok:true}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileReportSubmit(\mysqli $db, string $handleRaw, ?int $reporterUserId, array $in): array
{
    $check = publicProfileReportCheck($in);
    if (!$check['ok']) {
        return $check;
    }
    if (!publicProfileReportTableReady($db)) {
        return ['ok' => false, 'reason' => 'not_available', 'message' => 'Reports are not switched on for this site yet.', 'status' => 503];
    }
    $page = publicProfileFindVisible($db, $handleRaw);
    if ($page === null) {
        return ['ok' => false, 'reason' => 'not_found', 'message' => 'Profile not found.', 'status' => 404];
    }
    $profileUserId = (int)$page['UserId'];

    try {
        /* The per-page daily cap, whoever sends the reports. */
        $stmt = $db->prepare('SELECT COUNT(*) FROM tblPublicProfileReports WHERE ProfileUserId = ? AND CreatedAt > DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY)');
        $stmt->bind_param('i', $profileUserId);
        $stmt->execute();
        $recent = (int)($stmt->get_result()->fetch_row()[0] ?? 0);
        $stmt->close();
        if ($recent >= PUBLIC_PROFILE_REPORT_PER_PAGE_PER_DAY) {
            return ['ok' => false, 'reason' => 'too_many_for_page', 'message' => 'This page has been reported several times today already. An administrator will look at it.', 'status' => 429];
        }

        /* Is there already an open report for this page? Decided BEFORE inserting, so the bell rings once, not once per report. */
        $stmt = $db->prepare('SELECT 1 FROM tblPublicProfileReports WHERE ProfileUserId = ? AND HandledAt IS NULL LIMIT 1');
        $stmt->bind_param('i', $profileUserId);
        $stmt->execute();
        $alreadyOpen = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();

        $reason = $check['reason'];
        $note   = $check['note'];
        $email  = $check['replyEmail'];
        $stmt = $db->prepare('INSERT INTO tblPublicProfileReports (ProfileUserId, Reason, Note, ReplyEmail, ReporterUserId, CreatedAt) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP())');
        $stmt->bind_param('isssi', $profileUserId, $reason, $note, $email, $reporterUserId);
        $stmt->execute();
        $stmt->close();
    } catch (\Throwable $e) {
        error_log('[public_profile_report] save failed: ' . $e->getMessage());
        return ['ok' => false, 'reason' => 'save_failed', 'message' => 'Your report could not be sent. Please try again.', 'status' => 500];
    }

    if (!$alreadyOpen) {
        publicProfileReportNotifyAdmins($db, (string)$page['Handle']);
    }
    return ['ok' => true];
}

/**
 * Ring the bell for administrators who may edit users. Best-effort: a failure never fails the report.
 * The message names the page (its public handle) and NEVER the reporter or the note.
 */
function publicProfileReportNotifyAdmins(\mysqli $db, string $handle): void
{
    if (!function_exists('notifyUser') || !function_exists('userHasEntitlement')) {
        return;
    }
    try {
        $res = $db->query("SELECT Id, Role FROM tblUsers WHERE Role IN ('admin', 'global_admin') AND IsActive = 1 LIMIT 50");
        while ($res && ($row = $res->fetch_row())) {
            if (!userHasEntitlement('edit_users', (string)$row[1])) { continue; }
            notifyUser($db, (int)$row[0], 'public_profile_report', 'A public profile page was reported', 'The page at /profile/' . $handle . ' has been reported. Open Users to read the report.', '/manage/users');
        }
        if ($res) { $res->close(); }
    } catch (\Throwable $e) {
        error_log('[public_profile_report] notify failed: ' . $e->getMessage());
    }
}

/**
 * The reports an administrator reads: open ones first (oldest first), then recently handled ones.
 *
 * @return list<array{id:int,profileUserId:int,handle:string,displayName:string,reason:string,reasonLabel:string,note:string,replyEmail:string,reporter:string,createdAt:string,handledAt:?string,handledBy:string}>
 */
function publicProfileReportList(\mysqli $db, int $limit = 50): array
{
    if (!publicProfileReportTableReady($db)) { return []; }
    $limit = max(1, min(200, $limit));
    $labels = publicProfileReportReasons();
    $out = [];
    try {
        $handleSql = publicProfileTableReady($db) ? 'p.Handle' : "''";
        $joinSql   = publicProfileTableReady($db) ? 'LEFT JOIN tblUserPublicProfiles p ON p.UserId = r.ProfileUserId' : '';
        $stmt = $db->prepare(
            "SELECT r.Id, r.ProfileUserId, $handleSql AS Handle, u.DisplayName, r.Reason, r.Note, r.ReplyEmail,
                    rep.Username AS ReporterName, r.CreatedAt, r.HandledAt, hb.Username AS HandledByName
               FROM tblPublicProfileReports r
               JOIN tblUsers u ON u.Id = r.ProfileUserId
               $joinSql
               LEFT JOIN tblUsers rep ON rep.Id = r.ReporterUserId
               LEFT JOIN tblUsers hb ON hb.Id = r.HandledBy
              ORDER BY (r.HandledAt IS NULL) DESC, r.CreatedAt ASC
              LIMIT ?"
        );
        $stmt->bind_param('i', $limit);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();
        foreach ($rows as $r) {
            $out[] = [
                'id'            => (int)$r['Id'],
                'profileUserId' => (int)$r['ProfileUserId'],
                'handle'        => (string)($r['Handle'] ?? ''),
                'displayName'   => (string)$r['DisplayName'],
                'reason'        => (string)$r['Reason'],
                'reasonLabel'   => $labels[(string)$r['Reason']] ?? (string)$r['Reason'],
                'note'          => (string)($r['Note'] ?? ''),
                'replyEmail'    => (string)($r['ReplyEmail'] ?? ''),
                'reporter'      => (string)($r['ReporterName'] ?? ''),
                'createdAt'     => (string)$r['CreatedAt'],
                'handledAt'     => $r['HandledAt'] !== null ? (string)$r['HandledAt'] : null,
                'handledBy'     => (string)($r['HandledByName'] ?? ''),
            ];
        }
    } catch (\Throwable $e) {
        error_log('[public_profile_report] list failed: ' . $e->getMessage());
        return [];
    }
    return $out;
}

/** How many reports are still open? (For the Users page badge.) */
function publicProfileReportOpenCount(\mysqli $db): int
{
    if (!publicProfileReportTableReady($db)) { return 0; }
    try {
        $r = $db->query('SELECT COUNT(*) FROM tblPublicProfileReports WHERE HandledAt IS NULL');
        $n = $r ? (int)($r->fetch_row()[0] ?? 0) : 0;
        if ($r) { $r->close(); }
        return $n;
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * Mark one report handled, and record it in the activity log (the log names the page, never the reporter).
 *
 * @return array{ok:true}|array{ok:false,reason:string,message:string,status:int}
 */
function publicProfileReportMarkHandled(\mysqli $db, int $reportId, int $actingUserId): array
{
    if ($reportId <= 0 || !publicProfileReportTableReady($db)) {
        return ['ok' => false, 'reason' => 'not_available', 'message' => 'Reports are not switched on for this site yet.', 'status' => 503];
    }
    $stmt = $db->prepare('UPDATE tblPublicProfileReports SET HandledAt = UTC_TIMESTAMP(), HandledBy = ? WHERE Id = ? AND HandledAt IS NULL');
    $stmt->bind_param('ii', $actingUserId, $reportId);
    $stmt->execute();
    $changed = $stmt->affected_rows > 0;
    $stmt->close();
    if (!$changed) {
        $stmt = $db->prepare('SELECT 1 FROM tblPublicProfileReports WHERE Id = ?');
        $stmt->bind_param('i', $reportId);
        $stmt->execute();
        $has = $stmt->get_result()->fetch_row() !== null;
        $stmt->close();
        if (!$has) {
            return ['ok' => false, 'reason' => 'not_found', 'message' => 'That report no longer exists.', 'status' => 404];
        }
        return ['ok' => true];   /* already handled: nothing to change */
    }
    logActivity('admin.public_profile.report_handled', 'public_profile_report', (string)$reportId, [], 'success', $actingUserId);
    return ['ok' => true];
}
