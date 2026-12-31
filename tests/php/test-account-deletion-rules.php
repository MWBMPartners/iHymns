<?php

declare(strict_types=1);

/**
 * iHymns - deleting an account after 30 days: the rules (#2300, plan phase W10, D-035, D-049)
 * ============================================================================
 *
 * ELI5
 * ----
 * Checks the rules for the 30-day deletion: who is erased and when, who gets a reminder, who may
 * use "Delete now", and that the code is built so nobody can be erased by mistake.
 *
 * Detailed (rule #34: lists come from the tree; every check was broken once and watched going red)
 *  1. PURE truth tables, one case per condition: accountDeletionMayPurge(), ReminderDue(),
 *     MayDeleteNow(), GapExceeded(), FallbackDue(), and the reading of `when`. The exact 30-day and
 *     3-day edges are tested on both sides.
 *  2. TREE: from the source files, not from a typed list:
 *       - only the deletion core and the eraser write the three deletion columns;
 *       - the eraser clears them and blanks the requester message;
 *       - every date in the core is the database clock;
 *       - the daily run checks everything again under the row lock, including the due date;
 *       - an unknown `when` can never reach the eraser, and a missing `when` means "now";
 *       - the switch is off by default and fails closed.
 *
 *   php tests/php/test-account-deletion-rules.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
require_once $web . '/includes/account_deletion_gate.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}
function stripc(string $src): string
{
    $o = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t)) { $o .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($t[1], "\n")) : $t[1]; } else { $o .= $t; }
    }
    return $o;
}
/** True only when every needle is present and they appear in the given order. */
function inorder(string $s, string ...$needles): bool
{
    $at = -1;
    foreach ($needles as $n) {
        $p = strpos($s, $n, $at + 1);
        if ($p === false) { return false; }
        $at = $p;
    }
    return true;
}
/** The text of one named function, from its signature to the next top-level function (comments stripped). */
function body(string $src, string $fn): string
{
    $a = strpos($src, 'function ' . $fn . '(');
    if ($a === false) { return ''; }
    $b = strpos($src, "\nfunction ", $a + 10);
    return $b === false ? substr($src, $a) : substr($src, $a, $b - $a);
}
function src(string $path): string
{
    return is_file($path) ? stripc((string)file_get_contents($path)) : '';
}

/* ------------------------------------------------------------------ 1. pure rules */
echo "the numbers\n";
chk('30 days to change your mind', ACCOUNT_DELETION_DAYS === 30);
chk('reminder 3 days before', ACCOUNT_DELETION_REMINDER_DAYS === 3);
chk('7 days is the hold and the long-gap limit', ACCOUNT_DELETION_HOLD_DAYS === 7);
chk('about 20 accounts a run', ACCOUNT_DELETION_BATCH === 20);
chk('the fallback waits 26 hours', ACCOUNT_DELETION_FALLBACK_HOURS === 26);

$D = 86400;
$T = 2_000_000_000;
$base = [
    'now' => $T, 'requestedAt' => $T - 31 * $D, 'dueAt' => $T - 1 * $D, 'isActive' => true, 'status' => 'active',
    'hasLiveSignIn' => false, 'lastLoginAt' => $T - 40 * $D, 'isLastGlobalAdmin' => false,
];
$with = static fn(array $c): array => array_merge($base, $c);
echo "accountDeletionMayPurge()\n";
$v = accountDeletionMayPurge($base);
chk('every condition met: erase', $v['ok'] === true && $v['action'] === 'erase');
chk('due exactly now: erase', accountDeletionMayPurge($with(['dueAt' => $T, 'requestedAt' => $T - 30 * $D]))['action'] === 'erase');
chk('due one second from now: not due', accountDeletionMayPurge($with(['dueAt' => $T + 1]))['reason'] === 'not_due');
chk('asked 30 days ago to the second: erase', accountDeletionMayPurge($with(['requestedAt' => $T - 30 * $D]))['action'] === 'erase');
chk('asked one second short of 30 days ago: too soon', accountDeletionMayPurge($with(['requestedAt' => $T - 30 * $D + 1]))['reason'] === 'too_soon');
chk('nothing requested: skip', accountDeletionMayPurge($with(['requestedAt' => null]))['action'] === 'skip');
chk('no due date: skip', accountDeletionMayPurge($with(['dueAt' => null]))['action'] === 'skip');
chk('account switched off: skip, never erased', accountDeletionMayPurge($with(['isActive' => false]))['action'] === 'skip');
chk('status other than active: skip', accountDeletionMayPurge($with(['status' => 'disabled']))['action'] === 'skip');
chk('status already deleted: skip', accountDeletionMayPurge($with(['status' => 'deleted']))['action'] === 'skip');
chk('a live sign-in: cancel instead of erase', accountDeletionMayPurge($with(['hasLiveSignIn' => true]))['action'] === 'cancel');
chk('logged in after asking: cancel instead of erase', accountDeletionMayPurge($with(['lastLoginAt' => $T - 31 * $D + 1]))['action'] === 'cancel');
chk('logged in at the very second of asking: not later, so erase', accountDeletionMayPurge($with(['lastLoginAt' => $T - 31 * $D]))['action'] === 'erase');
chk('never logged in (no time): erase', accountDeletionMayPurge($with(['lastLoginAt' => null]))['action'] === 'erase');
chk('the last global administrator: hold', accountDeletionMayPurge($with(['isLastGlobalAdmin' => true]))['action'] === 'hold');
chk('a live sign-in beats the last-administrator hold (cancel is checked first)', accountDeletionMayPurge($with(['hasLiveSignIn' => true, 'isLastGlobalAdmin' => true]))['action'] === 'cancel');
chk('a missing time: skip', accountDeletionMayPurge(array_diff_key($base, ['now' => 1]))['action'] === 'skip');
chk('a missing "asked at" key: skip', accountDeletionMayPurge(array_diff_key($base, ['requestedAt' => 1]))['action'] === 'skip');
chk('a missing yes/no fact: skip', accountDeletionMayPurge(array_diff_key($base, ['hasLiveSignIn' => 1]))['action'] === 'skip');
chk('a yes/no fact of the wrong kind: skip', accountDeletionMayPurge($with(['hasLiveSignIn' => 'no']))['action'] === 'skip');
chk('only "erase" is ever ok', accountDeletionMayPurge($with(['hasLiveSignIn' => true]))['ok'] === false && accountDeletionMayPurge($with(['isLastGlobalAdmin' => true]))['ok'] === false);

echo "accountDeletionReminderDue()\n";
$rb = ['now' => $T, 'dueAt' => $T + 3 * $D, 'reminderSentAt' => null, 'hasEmail' => true, 'isActive' => true];
chk('exactly 3 days before: due', accountDeletionReminderDue($rb));
chk('3 days and one second before: not yet', !accountDeletionReminderDue(array_merge($rb, ['dueAt' => $T + 3 * $D + 1])));
chk('one second before the date: due', accountDeletionReminderDue(array_merge($rb, ['dueAt' => $T + 1])));
chk('at the date: no reminder any more', !accountDeletionReminderDue(array_merge($rb, ['dueAt' => $T])));
chk('after the date: no reminder', !accountDeletionReminderDue(array_merge($rb, ['dueAt' => $T - 5])));
chk('already sent: once only', !accountDeletionReminderDue(array_merge($rb, ['reminderSentAt' => $T - 10])));
chk('no email: nothing to send', !accountDeletionReminderDue(array_merge($rb, ['hasEmail' => false])));
chk('account off: no reminder', !accountDeletionReminderDue(array_merge($rb, ['isActive' => false])));
chk('unknown time: no reminder', !accountDeletionReminderDue(['hasEmail' => true, 'isActive' => true]));

echo "accountDeletionMayDeleteNow()\n";
chk('not recently helped: allowed', accountDeletionMayDeleteNow(['recentlyHelped' => false])['ok'] === true);
chk('recently helped: refused with the shared reason', accountDeletionMayDeleteNow(['recentlyHelped' => true]) === ['ok' => false, 'reason' => 'recent_account_help']);
chk('nothing known: allowed (an install without the marker table keeps working)', accountDeletionMayDeleteNow([])['ok'] === true);

echo "the long-gap guard and the fallback\n";
chk('a run 7 days ago exactly is fine', accountDeletionGapExceeded($T - 7 * $D, $T) === false);
chk('a run 7 days and one second ago is a gap', accountDeletionGapExceeded($T - 7 * $D - 1, $T) === true);
chk('never having run is a gap', accountDeletionGapExceeded(null, $T) === true);
chk('fallback: 26 hours ago exactly is not due', accountDeletionFallbackDue($T - 26 * 3600, $T) === false);
chk('fallback: 26 hours and one second ago is due', accountDeletionFallbackDue($T - 26 * 3600 - 1, $T) === true);
chk('fallback: never run is due (the caller still refuses to start the clock)', accountDeletionFallbackDue(null, $T) === true);

echo "reading `when`\n";
chk('absent means now (installed Apple apps send nothing)', accountDeletionWhen([]) === 'now');
chk('grace', accountDeletionWhen(['when' => 'grace']) === 'grace');
chk('now', accountDeletionWhen(['when' => 'now']) === 'now');
chk('an unknown word is refused', accountDeletionWhen(['when' => 'later']) === null);
chk('an empty word is refused (not read as "absent")', accountDeletionWhen(['when' => '']) === null);
chk('a null is refused', accountDeletionWhen(['when' => null]) === null);
chk('a number is refused', accountDeletionWhen(['when' => 1]) === null);
chk('an array is refused', accountDeletionWhen(['when' => ['now']]) === null);
chk('a different case is refused', accountDeletionWhen(['when' => 'NOW']) === null);

/* ------------------------------------------------------------------ 2. the source tree */
echo "the source tree\n";
$core  = src($web . '/includes/account_deletion.php');
$life  = src($web . '/includes/account_lifecycle.php');
$gate  = src($web . '/includes/account_deletion_gate.php');
$api   = src($web . '/api.php');

/* Only the core and the eraser may write the three columns. Every PHP file under appWeb is looked at. */
$allowed = ['includes/account_deletion.php', 'includes/account_lifecycle.php'];
$writers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
$scanned = 0;
foreach ($it as $f) {
    if (!$f->isFile() || !str_ends_with($f->getFilename(), '.php')) { continue; }
    $p = str_replace('\\', '/', $f->getPathname());
    if (str_contains($p, '/.sql/') || str_contains($p, '/private_html/lib/')) { continue; }
    $scanned++;
    $s = stripc((string)file_get_contents($p));
    if (preg_match('/\bSET\b[^;]{0,600}?\bDeletion(?:RequestedAt|DueAt|ReminderSentAt)\s*=/is', $s)
        || preg_match('/\bINSERT\b[^;]{0,300}?\bDeletion(?:RequestedAt|DueAt|ReminderSentAt)\b/is', $s)) {
        $rel = substr($p, strpos($p, '/public_html/') + 13);
        if (!in_array($rel, $allowed, true)) { $writers[] = $rel; }
    }
}
chk('files were really scanned (' . $scanned . ')', $scanned > 100);
chk('only the core and the eraser write the three deletion columns', $writers === [], implode(', ', $writers));
chk('the core itself does write them (the scan can see a write)', (bool)preg_match('/\bSET\b[^;]{0,600}?\bDeletionDueAt\s*=/is', $core));
chk('the eraser clears all three on the erased row', str_contains($life, 'DeletionRequestedAt = NULL, DeletionDueAt = NULL, DeletionReminderSentAt = NULL'));
chk('the eraser clears them only when all three columns exist', str_contains($life, "accountEraseColumnsExist(\$db, 'tblUsers', ['DeletionRequestedAt', 'DeletionDueAt', 'DeletionReminderSentAt'])"));
chk('the eraser blanks the requester message and switches the choice off', str_contains($life, 'MessageToRequester = NULL, NotifyRequester = 0'));
chk('...only when both columns exist', str_contains($life, "accountEraseColumnsExist(\$db, 'tblSongRequests', ['MessageToRequester', 'NotifyRequester'])"));

echo "the core\n";
chk('no date in the core comes from the PHP clock or NOW()', !preg_match('/(?<![\w>:])time\(\)|\b(?:gm)?date\(\s*\'[^\']*\'\s*\)|\bNOW\(\)|CURRENT_TIMESTAMP|CURDATE|new \\?DateTime\(\)/', $core));
chk('dates use the database clock', substr_count($core, 'UTC_TIMESTAMP()') >= 8 && str_contains($core, 'UNIX_TIMESTAMP()'));
chk('the three DATETIME columns are turned into seconds without a time zone', str_contains($core, "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', DeletionDueAt)"));
chk('the request only schedules when nothing is waiting', str_contains(body($core, 'accountDeletionRequest'), 'DeletionDueAt IS NULL') && str_contains(body($core, 'accountDeletionRequest'), 'FOR UPDATE'));
chk('the cancel is one conditional statement', str_contains(body($core, 'accountDeletionCancel'), 'WHERE Id = ? AND DeletionDueAt IS NOT NULL'));
chk('the reminder is claimed by an update that needs the date unchanged and no mark yet', str_contains(body($core, 'accountDeletionClaimReminder'), 'DeletionDueAt = ? AND DeletionReminderSentAt IS NULL'));
chk('a failed reminder gives the claim back', str_contains(body($core, 'accountDeletionRunBatch'), 'accountDeletionReleaseReminder('));
$purge = body($core, 'accountDeletionPurgeOne');
chk('the purge locks the row and checks again, with the due date compared to what the run saw',
    inorder($purge, 'begin_transaction()', 'FOR UPDATE', '$expectedDue', 'accountDeletionMayPurge(', 'accountErase(', 'commit()'));
chk('the purge counts any unexpired sign-in', str_contains($purge, 'UNIX_TIMESTAMP(ExpiresAt) > UNIX_TIMESTAMP()'));
chk('the purge compares the last login with the request in seconds', str_contains($purge, 'UNIX_TIMESTAMP(LastLoginAt)'));
chk('the purge takes the shared last-administrator lock', inorder($purge, 'accountDeletionAdminLockAcquire(', 'accountDeletionAdminLockRelease('));
chk('the email address and the Apple token are read before the eraser runs', inorder($purge, '$email = trim(', "FROM tblUserAuthProviders", 'accountErase('));
chk('Apple permission is withdrawn only AFTER the commit', inorder($purge, 'accountErase(', 'commit()', '_accountDeleteRevokeApple('));
chk('one failure rolls back that account only and is counted', str_contains($purge, "return 'failed'") && str_contains(body($core, 'accountDeletionRunBatch'), "case 'failed':"));
$batch = body($core, 'accountDeletionRunBatch');
chk('the run takes a database lock without waiting', str_contains($batch, 'GET_LOCK(?, 0)') && str_contains($batch, '$out[\'busy\'] = true'));
chk('the gap check comes before any reminder or erasure', inorder($batch, 'accountDeletionGapExceeded(', 'accountDeletionPushOverdue(', 'return $out', "'reminder'", 'accountDeletionPurgeOne('));
chk('the run records its time only after the work', strrpos($batch, 'accountDeletionRecordRun($db)') > strpos($batch, 'accountDeletionPurgeOne('));
chk('the run releases its lock even on an error', str_contains($batch, 'finally') && str_contains($batch, 'RELEASE_LOCK'));
chk('the run limit is capped at the batch size', str_contains($batch, 'min(ACCOUNT_DELETION_BATCH, $limit)'));
chk('the candidates need 30 days since the request AND the date passed', str_contains($batch, 'DeletionRequestedAt <= DATE_SUB(UTC_TIMESTAMP(), INTERVAL ? DAY)') && str_contains($batch, 'DeletionDueAt <= UTC_TIMESTAMP()'));
chk('disabled accounts are never candidates', str_contains($batch, 'IsActive = 1'));
$fb = body($core, 'accountDeletionFallbackRun');
chk('the fallback handles at most one account, and only sends reminders', str_contains($fb, 'accountDeletionRunBatch($db, 1, true)'));
chk('the fallback claims the turn with a conditional update and never starts the clock', str_contains($fb, 'SettingValue = ?') && str_contains($fb, 'AND SettingValue = ?') && str_contains($fb, '$last === null'));
chk('the fallback applies the long-gap guard', str_contains($fb, 'accountDeletionGapExceeded($last, $now)'));
chk('the fallback claims its turn under its own settings key', str_contains($fb, 'ACCOUNT_DELETION_FALLBACK_KEY') && ACCOUNT_DELETION_FALLBACK_KEY !== ACCOUNT_DELETION_LAST_RUN_KEY);
chk('the fallback never names the daily run\'s key, never records a run and never moves a date', !str_contains($fb, 'ACCOUNT_DELETION_LAST_RUN_KEY') && !str_contains($fb, 'accountDeletionRecordRun(') && !str_contains($fb, 'accountDeletionPushOverdue('));
chk('the fallback checks its own 26 hours as well as the daily run\'s', substr_count($fb, 'accountDeletionFallbackDue(') >= 2);
chk('the fallback\'s own key is not a secret', !str_contains(src($web . '/includes/secret_crypto.php'), ACCOUNT_DELETION_FALLBACK_KEY));
chk('reactivation moves the date at least 7 days ahead', str_contains(body($core, 'accountDeletionExtendOnReactivate'), 'GREATEST(DeletionDueAt, DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY))'));
chk('the reminder email carries no sign-in link', !preg_match('/link/i', body($core, 'accountDeletionSendMail')));
chk('the log never receives an email address (numeric ids only)', !preg_match('/logActivity\([^;]*(\$email|\$to\b|Email)/', $core));

echo "signing in cancels a waiting deletion\n";
$tok  = src($web . '/includes/api_tokens.php');
$auth = src($web . '/manage/includes/auth.php');
$mint = body($tok, 'apiTokenMint');
chk('the token maker cancels a waiting deletion BEFORE it makes any sign-in', inorder($mint, 'accountDeletionOnSignIn(', 'random_bytes(32)', 'INSERT INTO tblApiTokens'));
chk('...and it is the very first thing the maker does', preg_match('/function apiTokenMint\([^)]*\): string\s*\{\s*require_once[^;]*account_deletion\.php\x27;\s*accountDeletionOnSignIn\(\$db, \$uid\);/s', $tok) === 1);
$onSign = body($core, 'accountDeletionOnSignIn');
chk('the sign-in check cancels with the conditional update on an ACTIVE account', str_contains($onSign, "accountDeletionCancel(\$db, \$userId, 'signed_in', true)"));
chk('an erased or switched-off account throws, so no sign-in is made for it', inorder($onSign, 'SELECT IsActive FROM tblUsers', '(int)$row[0] !== 1', 'throw new'));
chk('it does nothing before the migration', str_contains($onSign, '!accountDeletionColumnsReady($db)'));
$tokInserts = [];
$it2 = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it2 as $f) {
    if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && !str_contains($f->getPathname(), '/private_html/lib/')
        && preg_match('/INSERT\s+INTO\s+tblApiTokens\b/i', stripc((string)file_get_contents($f->getPathname())))) {
        $tokInserts[] = basename($f->getPathname());
    }
}
chk('no route inserts a sign-in outside the one token maker', $tokInserts === ['api_tokens.php'], implode(',', $tokInserts));
$login = body($auth, 'attemptLogin');
chk('the /manage sign-in cancels the deletion itself, before it sets the session', inorder($login, 'password_verify(', "accountDeletionCancel(\$db, (int)\$user['Id'], 'manage_sign_in', true)", "\$_SESSION['user_id']"));
chk('...and refuses the sign-in if the cancel fails', inorder($login, 'accountDeletionCancel(', 'catch (\Throwable $e)', 'return null;'));
chk('an old browser session is ignored while a deletion waits', inorder(body($auth, 'getCurrentUser'), 'accountDeletionColumnsReady($db)', 'DeletionDueAt IS NULL', 'WHERE Id = ? AND IsActive = 1{$notWaiting}'));
chk('switching an account back on moves a waiting date ahead', inorder(body($auth, 'setUserActive'), 'if ($isActive) {', 'accountDeletionExtendOnReactivate('));
$sa = $api;
foreach (['auth_login', 'auth_email_login_verify', 'auth_apple', 'auth_device_code_poll'] as $case) {
    $a = strpos($sa, "case '" . $case . "'");
    $b = $a === false ? false : strpos($sa, "\n        case '", $a + 10);
    $seg = $a === false ? '' : substr($sa, $a, ($b === false ? 20000 : $b - $a));
    chk("the answer of $case says so when a deletion was cancelled", str_contains($seg, 'accountDeletionAnswerFlag('));
}
chk('the flag is added only when a deletion was cancelled by this request', str_contains(body($core, 'accountDeletionAnswerFlag'), 'accountDeletionWasCancelledHere($userId)'));
chk('the cancelled email goes after the response and reads the state again', inorder(body($core, 'accountDeletionSendCancelledNotices'), 'fastcgi_finish_request', 'SELECT IsActive, Email, DisplayName, DeletionDueAt', "DeletionDueAt'] !== null", "accountDeletionSendMail('cancelled'"));
chk('a person with no email is simply not emailed', str_contains(body($core, 'accountDeletionSendCancelledNotices'), "trim((string)\$u['Email']) !== ''"));

echo "the switch\n";
chk('the setting key and default are the agreed ones', ACCOUNT_DELETION_SETTING_KEY === 'account_deletion_channels' && ACCOUNT_DELETION_DEFAULT === 'none');
chk('the switch fails closed (onError is false)', str_contains($gate, 'ACCOUNT_DELETION_DEFAULT, false, $reader, $channel'));
chk('nothing ticked means off', accountDeletionAllows('none', 'production') === false && accountDeletionAllows('', 'beta') === false);
chk('a ticked channel is on for that channel only', accountDeletionAllows('beta', 'beta') && !accountDeletionAllows('beta', 'production'));
chk('an unreadable switch is off', accountDeletionSwitchOnHere(static function (): string { throw new RuntimeException('x'); }, 'production') === false);
chk('the switch is checked before any database question', inorder(body($gate, 'accountDeletionActiveHere'), 'accountDeletionSwitchOnHere()', 'getDbMysqli()'));
chk('"active" also needs the columns, the runner key and one successful run', inorder(body($gate, 'accountDeletionActiveHere'), 'accountDeletionColumnsReady(', ACCOUNT_DELETION_RUNNER_KEY === 'account_deletion_runner_key' ? 'ACCOUNT_DELETION_RUNNER_KEY' : 'x', 'accountDeletionLastRunTs()'));
chk('the runner key is encrypted at rest', str_contains(src($web . '/includes/secret_crypto.php'), "'account_deletion_runner_key'"));
chk('the last-run setting is not a secret', !str_contains(src($web . '/includes/secret_crypto.php'), ACCOUNT_DELETION_LAST_RUN_KEY));

echo "\nThe web address, the owner card, the fallback and the emails (#2300)\n";
$run  = stripc(src($web . '/account-deletion-run.php'));
$htac = src($web . '/.htaccess');
$conf = stripc(src($web . '/manage/configuration.php'));
$api  = stripc(src($web . '/api.php'));
chk('the runner reads the key only from the header, never from the address or the body', str_contains($run, "HTTP_X_ACCOUNT_DELETION_KEY") && !str_contains($run, '$_GET') && !str_contains($run, '$_POST') && !str_contains($run, '$_REQUEST'));
chk('the runner compares in constant time and answers 403 with no body for a wrong key', inorder($run, 'hash_equals(', '_accountDeletionRunNoBody(403)', 'accountDeletionRunBatch('));
chk('the runner answers 503 with no key set, before it looks at the supplied key', inorder($run, "if (\$expected === '')", '_accountDeletionRunNoBody(503)', 'HTTP_X_ACCOUNT_DELETION_KEY'));
chk('the runner accepts POST only', str_contains($run, "!== 'POST'") && str_contains($run, '405'));
chk('the runner answer holds counts only', str_contains($run, "'counts' => \$counts") && !preg_match('/Email|Username|DisplayName/', $run));
chk('the extensionless address is routed', (bool)preg_match('/^RewriteRule \^account-deletion-run\$ account-deletion-run\.php/m', $htac));
chk('no page or script points at the blocked .php address', !preg_match('#account-deletion-run\.php["\'?]#', $conf . $api));
chk('the owner card locks the ticks until a run has worked', substr_count($conf, "\$accountDeletionLastRun === null ? ' disabled'") === 2 && inorder($conf, "\$adOut !== [] && !\$adReady", 'Not saved'));
chk('the owner card shows a key only once and logs key names, not values', inorder($conf, "\$adKey = bin2hex(random_bytes(24))", 'ACCOUNT_DELETION_RUNNER_KEY, $adKey', "'keys' => [ACCOUNT_DELETION_RUNNER_KEY]") && !preg_match('/logActivity\([^;]*\$adKey/', $conf));
chk('the card warns when the last run is over 48 hours old', str_contains($conf, '48 * 3600'));
chk('the card has the move-everything-back button, using the core', str_contains($conf, 'accountDeletionPushBackByHand($db)'));
chk('the fallback runs after the status answer and only when the option is active', inorder($api, 'intappsRefreshIfDue($db', 'accountDeletionActiveHere($db)', 'accountDeletionFallbackRun($db)'));
chk('app_status tells clients whether the 30-day choice is offered', str_contains($api, "'accountDeletion'     =>"));
chk('the unknown-when refusal comes before the grace branch and the immediate path', inorder(body($api, 'handleAction') ?: $api, '$deleteWhen = accountDeletionWhen($body)', "'invalid_when'", "if (\$deleteWhen === 'grace' && !accountDeletionActiveHere"));
chk('"grace" never falls back to "now" when the option is unavailable', inorder($api, "\$deleteWhen === 'grace' && !accountDeletionActiveHere", 'accountDeletionUnavailableBody()', '409'));
foreach (['reminder', 'cancelled', 'done'] as $k) {
    chk("the $k email exists as an HTML and a text template that set a subject", is_file("$web/includes/email-templates/account-deletion-$k.html.php") && is_file("$web/includes/email-templates/account-deletion-$k.txt.php") && str_contains(src("$web/includes/email-templates/account-deletion-$k.txt.php"), '$SUBJECT'));
}
chk('the reminder email has no sign-in link', !preg_match('#https?://|href=#', src("$web/includes/email-templates/account-deletion-reminder.html.php")));

echo "\nThe \"This wasn't me\" notice (#2300)\n";
$sec = stripc(src($web . '/includes/account_security_notice.php'));
chk('the deletion button works until the due date, read from the account', inorder(body($sec, 'accountSecurityMakeToken'), "'deletion_request'", '`DeletionDueAt`', '$expires = (string)$dueRow[0]'));
chk('an already-erased account is refused plainly, before anything is changed', inorder(body($sec, 'accountSecurityReport'), "=== 'deleted'", 'already been deleted', 'apiTokenRevokeAllForUser('));
chk('a deletion soon after an address change also goes to the previous address, with no button', inorder(body($sec, 'accountSecurityNotify'), "\$event === 'deletion_request'", "Event = 'email_change'", "'link' => ''"));

echo "\nAdmin cancel, public page and photo (#2300)\n";
$core2 = stripc(src($web . '/includes/account_deletion.php'));
$usersPg = stripc(src($web . '/manage/users.php'));
chk('the admin cancel needs a reason, tells the person, and writes to the log, all inside the one core function', inorder(body($core2, 'accountDeletionAdminCancel'), 'mb_strlen($reason) < 3', 'accountDeletionCancel($db, $targetId', 'notifyUser(', 'accountDeletionSendMail(', 'logActivity('));
chk('the admin page and the API action both call that one function and neither writes the columns', substr_count($usersPg, 'accountDeletionAdminCancel(') === 1 && substr_count($api, 'accountDeletionAdminCancel(') === 1 && !preg_match('/Deletion(RequestedAt|DueAt|ReminderSentAt)`?\s*=/', $usersPg . $api));
chk('both entry points check the rank rule before calling it', inorder($usersPg, "case 'cancel_deletion'", 'roleLevel($target[', 'accountDeletionAdminCancel(') && inorder(body($api, 'handleAction') ?: $api, "case 'admin_user_deletion_cancel'", 'roleLevel((string)$dcRow', 'accountDeletionAdminCancel('));
chk('the people list shows the waiting date and the cancel button only while one is waiting', str_contains($usersPg, "!empty(\$u['deletion_due_at'])") && str_contains($usersPg, 'openCancelDeletionModal('));
chk('a public page is hidden while a deletion waits', str_contains(src($web . '/includes/public_profile.php'), 'u.DeletionDueAt IS NULL'));
chk('a photo is not served while a deletion waits', str_contains(src($web . '/includes/avatar.php'), 'DeletionDueAt` IS NOT NULL'));

echo "\nThe erase decision is made in order, under the lock (#2300 review)\n";
$purge2 = body($core, 'accountDeletionPurgeOne');
chk('only a verdict of "erase" reaches the eraser: anything else is skipped first', inorder($purge2, "if (\$verdict['action'] !== 'erase') {", "return 'skipped'", 'accountErase('));
chk('a live sign-in is counted from the database and fed to the verdict as it is', str_contains($purge2, '$live = (int)($st->get_result()->fetch_row()[0] ?? 0) > 0;') && str_contains($purge2, "'hasLiveSignIn'     => \$live,") && !preg_match('/\$live\s*=\s*(false|0)\s*;/', $purge2));
chk('a "cancel" verdict cancels, commits and stops before the eraser', inorder($purge2, "\$verdict['action'] === 'cancel'", "accountDeletionCancel(\$db, \$userId, 'signed_in_again')", "return 'cancelled'", 'accountErase('));
chk('a "hold" verdict stops before the eraser', inorder($purge2, "\$verdict['action'] === 'hold'", "return 'held'", 'accountErase('));
chk('a run that cannot get the last-administrator lock holds the account and touches nothing', inorder($purge2, '$lockHeld = accountDeletionAdminLockAcquire(', 'if (!$lockHeld) {', "return 'lock_busy'", 'begin_transaction()'));
$batch2 = body($core, 'accountDeletionRunBatch');
chk('a run that cannot get the run lock stops at once, before it looks at anything', inorder($batch2, 'if (!$got) {', "\$out['busy'] = true", 'return $out', 'accountDeletionLastRunTs()'));
chk('a reminders-only run stops before the erasures and is the only way the fallback calls it', inorder($batch2, 'if ($remindOnly) {', 'return $out', 'accountDeletionPurgeOne(') && str_contains($batch2, 'bool $remindOnly = false'));
$remBlock = substr($batch2, (int)strrpos($batch2, 'if ($remindOnly) {'), 400);
chk('a reminders-only run never writes the daily run\'s time', !str_contains(substr($remBlock, 0, (int)strpos($remBlock, 'return $out')), 'accountDeletionRecordRun('));
$gapBlock = substr($batch2, (int)strpos($batch2, 'accountDeletionGapExceeded('), 600);
chk('in the long-gap branch a reminders-only run returns before moving dates or recording a run', inorder($gapBlock, 'if ($remindOnly) {', 'return $out', 'accountDeletionPushOverdue(', 'accountDeletionRecordRun('));
chk('after the first failed administrator-lock attempt the run stops trying the other accounts', str_contains($purge2, "return 'lock_busy'") && inorder($batch2, "case 'lock_busy':", 'break 2;'));
chk('the date in the "waiting" dialog is the UTC date and says so, as the reminder email does', str_contains(src($web . '/js/modules/account-data.js'), "timeZone: 'UTC'") && str_contains(src($web . '/js/modules/account-data.js'), "' (UTC)'") && str_contains(src($web . '/includes/email-templates/account-deletion-reminder.txt.php'), "' (UTC)'") && str_contains(src($web . '/includes/email-templates/account-deletion-reminder.html.php'), '(UTC)'));
chk('the long-gap move reaches every deletion due within the next 7 days', str_contains(body($core, 'accountDeletionPushOverdue'), 'DeletionDueAt < DATE_ADD(UTC_TIMESTAMP(), INTERVAL ? DAY)'));
chk('an administrator cancel sends the "administrator cancelled" wording', str_contains(body($core, 'accountDeletionAdminCancel'), "accountDeletionSendMail('cancelled'") && str_contains(body($core, 'accountDeletionAdminCancel'), "'admin');") && str_contains(body($core, 'accountDeletionSendMail'), "'via'"));
chk('both cancelled-email templates have the administrator wording', str_contains(src("$web/includes/email-templates/account-deletion-cancelled.html.php"), 'administrator') && str_contains(src("$web/includes/email-templates/account-deletion-cancelled.txt.php"), 'administrator'));

echo "\nThe web request for a deletion, in order (#2300 review)\n";
$ad0 = strpos($api, "case 'account_delete':");
$ad1 = $ad0 === false ? false : strpos($api, "\n        case '", $ad0 + 10);
$adCase = $ad0 === false ? '' : substr($api, $ad0, ($ad1 === false ? 40000 : $ad1 - $ad0));
chk('the 30-day branch schedules, answers and stops before any erasing code', inorder($adCase, "if (\$deleteWhen === 'grace') {", 'accountDeletionGraceFlow(', 'sendJson($grace[\'body\']);', 'break;', 'accountErase('));
chk('"Delete now" is refused during the 7-day hold, with the reason word, before anything is erased', inorder($adCase, "if (!\$mayNow['ok']) {", 'RESET_HELP_RECENT_REASON', '409', 'accountErase('));
chk('the refusal says whether the 30-day choice is offered, and its words name a reset, not a bare change', inorder($adCase, '$graceOffered = accountDeletionActiveHere($db)', "'graceOffered' => \$graceOffered") && str_contains($adCase, 'Your password was reset or your email address was changed recently'));
chk('a marker table that cannot be read answers 503 try_again and erases nothing', inorder($adCase, 'resetHelpRecentlyHelped(', 'catch (\Throwable $e)', "'reason' => 'try_again'", '503', 'accountDeletionMayDeleteNow('));
chk('the deletion-request notice is not held back by the hourly limit, and the hourly count ignores it', str_contains(body($sec, 'accountSecurityNotify'), "\$event !== 'deletion_request' && !accountSecurityNoticeAllowed(") && str_contains(body($sec, 'accountSecurityNoticeAllowed'), "'deletion_request'"));
chk('the deletion email names the date its button works until', inorder(body($sec, 'accountSecurityNotify'), '$tokenExpires', "'expiresOn'") && str_contains(src("$web/includes/email-templates/account-security-notice.html.php"), '$expiresOn'));
chk('the runner key test stays "no key, or wrong key"', str_contains($run, "\$provided === '' || !hash_equals(\$expected, \$provided)"));
chk('the runner loads the activity log', str_contains($run, "'activity_log.php'"));
chk("the \"This wasn't me\" report cancels a waiting deletion and says so", inorder(body($sec, 'accountSecurityReport'), "accountDeletionCancel(\$db, \$userId, 'security_report')", "\$out['deletionCancelled'] = true"));

echo "\nThe pieces the page and a restore depend on (#2300 review)\n";
$indexSrc = src($web . '/index.php');
$indexCfg = (string)preg_replace('/\s+/', ' ', $indexSrc);
chk('the page tells the browser whether the 30-day choice is offered here', str_contains($indexCfg, "'accountDeletion' => accountDeletionActiveHere()") && str_contains($indexSrc, "'account_deletion_gate.php'"));
$restoreSrc = src($repo . '/appWeb/.sql/restore.php');
chk('the app\'s own restore moves every waiting deletion to 30 days from now, after the data step', inorder($restoreSrc, 'SET FOREIGN_KEY_CHECKS = 1', 'accountDeletionPushAllBack(', '$mysql->close()'));
chk('the settings page shows the cancel-by-signing-in wording above the 30-day choice', str_contains(src($web . '/includes/pages/settings.php'), 'signing in again before the date cancels it'));
chk('the owner card no longer says "Delete now" is always offered', !str_contains((string)file_get_contents($web . '/manage/configuration.php'), '&ldquo;Delete now&rdquo; is always available'));

echo "\nThe emails have their own daily allowance, the restore helper names are shared safely (#2300)\n";
$secSrc = src($web . '/includes/account_security_notice.php');
require_once $web . '/includes/account_security_notice.php';
$notify = body($secSrc, 'accountSecurityNotify');
chk('the deletion-request email is checked against its own allowance and only the email is skipped', inorder($notify, "\$event === 'deletion_request' && !accountSecurityDeletionNoticeAllowed(", "return false;", 'accountSecurityMakeToken(') && ACCOUNT_SECURITY_DELETION_MAX_PER_DAY === 3);
chk('the allowance counts deletion_request rows only, in the last 24 hours', str_contains(body($secSrc, 'accountSecurityDeletionNoticeAllowed'), '86400') && str_contains(body($secSrc, 'accountSecurityDeletionNoticeAllowed'), 'AND Event = ?'));
chk('the hourly cap leaves the deletion and cancelled rows out of its count', str_contains(body($secSrc, 'accountSecurityNoticeAllowed'), "'deletion_request', 'deletion_cancelled'"));
$cn = body($core, 'accountDeletionSendCancelledNotices');
chk('the sign-in "cancelled" email is claimed against its allowance before it is sent; the cancellation itself is already done', inorder($cn, 'accountSecurityCancelledNoticeClaim(', 'continue;', "accountDeletionSendMail('cancelled'") && ACCOUNT_SECURITY_CANCELLED_MAX_PER_DAY === 3);
$bk = src($repo . '/appWeb/.sql/backup.php');
$rs = src($repo . '/appWeb/.sql/restore.php');
foreach (['backup' => $bk, 'restore' => $rs] as $nm => $txt) {
    chk("$nm.php declares output() only when it is not already declared", (bool)preg_match("/if \\(!function_exists\\('output'\\)\\) \\{\\s*function output\\(/", $txt) && substr_count($txt, 'function output(') === 1);
}
/* Run both declaration blocks one after the other in one process: the second must not collide. */
$blocks = '';
foreach ([$bk, $rs] as $txt) {
    if (preg_match("/if \\(!function_exists\\('output'\\)\\) \\{.*?\\n\\}\\n/s", $txt, $m)) { $blocks .= $m[0] . "\n"; }
}
$tmp = tempnam(sys_get_temp_dir(), 'outb');
file_put_contents($tmp, "<?php\n" . $blocks . "echo function_exists('output') ? 'ok' : 'missing';\n");
$res = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($tmp) . ' 2>&1');
@unlink($tmp);
chk('both helper blocks load together without a redeclare error', $res === 'ok', $res);
chk('the restore reminds the owner of the move-back button', str_contains($rs, 'Move all waiting deletions back by 30 days'));

echo "\n" . ($fail === 0 ? 'All account-deletion rule checks passed.' : "$fail check(s) FAILED.") . "\n";
exit($fail === 0 ? 0 : 1);
