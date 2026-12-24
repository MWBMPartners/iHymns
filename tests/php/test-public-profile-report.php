<?php

declare(strict_types=1);

/**
 * iHymns - private reports about a public profile page (#2300, plan phase W12 follow-up)
 *
 * ELI5
 * ----
 * "Report this page" must go to a PRIVATE list only administrators can read, must name the page by itself,
 * must never reveal to the page's owner that a report exists, must never put the reporter into anyone's data
 * download, and must no longer send people to the public GitHub issues page. This guard checks those by calling
 * the real pure functions and by reading the real files.
 *
 * Detailed (rules #34, #35): nothing is a typed list of files. `wiringProblems()` is a pure function over the
 * sources, so the mutation proofs at the bottom feed it damaged copies and require it to go red (break, see red,
 * restore).
 *
 *  1. The input rules (pure): one reason list, note length, optional email, "other" needs a note, control characters.
 *  2. The table: the migration's CREATE TABLE equals schema.sql, the registry probe names it, the VARCHAR
 *     vocabularies fit their columns, the reasons fit Reason VARCHAR(30).
 *  3. The wiring: the page links no public issue tracker and carries no script, the three API actions have their
 *     gates, only the core writes the table, the export leaves it out with a reason, erasure blanks the reply email.
 *
 *   php tests/php/test-public-profile-report.php
 *
 * NOT RUN here (no MySQL): a real report written and read back, the per-page daily cap, the bell, and a real erasure.
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/public_profile_report.php';
require_once $web . '/includes/account_export.php';

$fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

echo "1. the input rules\n";
$reasons = publicProfileReportReasons();
chk('there are reasons, each with plain words', count($reasons) >= 4 && !in_array('', $reasons, true));
foreach (array_keys($reasons) as $k) {
    chk("reason \"$k\" fits the Reason VARCHAR(30) column and is a plain lower-case word", strlen($k) <= 30 && preg_match('/^[a-z_]+$/', $k) === 1);
}
chk('a valid report with only a reason is accepted, with no note and no email', publicProfileReportCheck(['reason' => 'spam']) === ['ok' => true, 'reason' => 'spam', 'note' => null, 'replyEmail' => null]);
chk('a missing reason is refused', (publicProfileReportCheck([])['reason'] ?? '') === 'reason_invalid');
chk('an unknown reason is refused', (publicProfileReportCheck(['reason' => 'because'])['reason'] ?? '') === 'reason_invalid');
chk('a reason that is not a string is refused', (publicProfileReportCheck(['reason' => ['spam']])['reason'] ?? '') === 'reason_invalid');
chk('"other" with no note is refused', (publicProfileReportCheck(['reason' => 'other'])['reason'] ?? '') === 'note_required');
chk('"other" with a note is accepted', publicProfileReportCheck(['reason' => 'other', 'note' => 'It says something untrue'])['ok'] === true);
chk('a note of exactly ' . PUBLIC_PROFILE_REPORT_NOTE_MAX . ' characters is accepted', publicProfileReportCheck(['reason' => 'spam', 'note' => str_repeat("\u{e9}", PUBLIC_PROFILE_REPORT_NOTE_MAX)])['ok'] === true);
chk('a note one character longer is refused', (publicProfileReportCheck(['reason' => 'spam', 'note' => str_repeat('a', PUBLIC_PROFILE_REPORT_NOTE_MAX + 1)])['reason'] ?? '') === 'note_too_long');
chk('the note limit is 500', PUBLIC_PROFILE_REPORT_NOTE_MAX === 500);
chk('control characters are removed from a note and a blank note becomes none', publicProfileReportCheck(['reason' => 'spam', 'note' => "  hi\x00\x07 there  "])['note'] === 'hi there' && publicProfileReportCheck(['reason' => 'spam', 'note' => " \x00 "])['note'] === null);
chk('a good reply email is kept', publicProfileReportCheck(['reason' => 'spam', 'replyEmail' => ' ruth@example.org '])['replyEmail'] === 'ruth@example.org');
chk('an empty reply email is fine (never required)', publicProfileReportCheck(['reason' => 'spam', 'replyEmail' => ''])['replyEmail'] === null);
foreach (['not an email', 'a@b', '<script>@x.org', str_repeat('a', 250) . '@example.org'] as $bad) {
    chk('"' . substr($bad, 0, 30) . '" is refused as a reply email', (publicProfileReportCheck(['reason' => 'spam', 'replyEmail' => $bad])['reason'] ?? '') === 'email_invalid');
}
chk('a refusal always carries a status, a reason word and a message', (function () {
    $r = publicProfileReportCheck(['reason' => 'x']);
    return $r['ok'] === false && $r['status'] === 400 && $r['reason'] !== '' && $r['message'] !== '';
})());

echo "2. the table, byte for byte\n";
function norm(string $s): string { return trim((string)preg_replace('/\s+/', ' ', $s)); }
$mig = (string)file_get_contents($repo . '/appWeb/.sql/migrate-public-profile-reports.php');
$schema = (string)file_get_contents($repo . '/appWeb/.sql/schema.sql');
$registry = (string)file_get_contents($web . '/manage/includes/migration-registry.php');
preg_match("/<<<'SQL'\\n(CREATE TABLE tblPublicProfileReports.*?)\\nSQL/s", $mig, $mm);
$migDdl = norm($mm[1] ?? '');
preg_match('/CREATE TABLE IF NOT EXISTS tblPublicProfileReports \((.*?)\n\) ENGINE[^;]*;/s', $schema, $sm);
$schemaDdl = norm(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TABLE', $sm[0] ?? ''));
chk('the migration holds a CREATE TABLE for the reports table', $migDdl !== '');
chk('schema.sql holds the same table', $schemaDdl !== '');
chk('the migration DDL equals the schema.sql block (comments included), once the IF NOT EXISTS and the closing semicolon are set aside', $migDdl !== '' && rtrim($schemaDdl, ';') === $migDdl);
chk('the migration says what it adds (so the schema-coverage scan sees it)', str_contains($mig, '@migration-adds tblPublicProfileReports.Id'));
chk('the three links to people are CASCADE (reported person), SET NULL (reporter) and SET NULL (handler)',
    preg_match('/fk_ProfileReports_Profile\s+FOREIGN KEY \(ProfileUserId\) REFERENCES tblUsers\(Id\) ON DELETE CASCADE/', $migDdl) === 1
    && preg_match('/fk_ProfileReports_Reporter FOREIGN KEY \(ReporterUserId\) REFERENCES tblUsers\(Id\) ON DELETE SET NULL/', $migDdl) === 1
    && preg_match('/fk_ProfileReports_HandledBy FOREIGN KEY \(HandledBy\) REFERENCES tblUsers\(Id\) ON DELETE SET NULL/', $migDdl) === 1);
chk('the reason is a VARCHAR, never an ENUM (rule #20)', preg_match('/Reason VARCHAR\(30\)/', $migDdl) === 1 && !preg_match('/\bENUM\s*\(/i', (string)preg_replace("/COMMENT '[^']*'/", '', $migDdl)));
chk('the note and reply-email columns fit the constants', str_contains($migDdl, 'Note VARCHAR(' . PUBLIC_PROFILE_REPORT_NOTE_MAX . ')') && str_contains($migDdl, 'ReplyEmail VARCHAR(' . PUBLIC_PROFILE_REPORT_EMAIL_MAX . ')'));
chk('times are UTC DATETIME, not TIMESTAMP', preg_match('/CreatedAt\s+DATETIME\s+NOT NULL/', $migDdl) === 1 && preg_match('/HandledAt\s+DATETIME\s+NULL/', $migDdl) === 1 && !str_contains($migDdl, 'TIMESTAMP'));
$entry = (string)(preg_match("/'public-profile-reports' => \[(.*?)\n    \],/s", $registry, $rm) ? $rm[1] : '');
chk('the registry has ONE entry for the script', $entry !== '' && str_contains($entry, "'script' => 'migrate-public-profile-reports.php'"));
chk('the registry probe reads the live schema for the table (never `=> true`)', preg_match("/_migProbe_tableExists\\(\\\$db, 'tblPublicProfileReports'\\)/", $entry) === 1 && !preg_match('/=>\s*true\s*,/', (string)substr($entry, (int)strpos($entry, "'probe'"))));
chk('the migration has no include of a docroot path (rule #41)', !preg_match('/^\s*(require|include)(_once)?\b.*public_html/m', $mig));

echo "3. the wiring, read from the tree\n";
/**
 * @param array<string,string> $src the sources by short name
 * @return list<string>
 */
function wiringProblems(array $src): array
{
    $p = [];
    $core = (string)preg_replace('#/\*.*?\*/#s', '', $src['core']);
    $api = $src['api'];
    $page = $src['page'];

    /* The public page: no public issue tracker, no script, one private form, the same for every visitor. */
    if (preg_match('/\[\'Repo\'\]|Repo\'\]\[\'Issues|reportUrl|github\.com/i', (string)preg_replace('#/\*.*?\*/#s', '', $page))) { $p[] = 'the profile page still links to a public issue tracker'; }
    if (!str_contains($page, 'data-profile-report-form') || !str_contains($page, 'publicProfileReportReasons()')) { $p[] = 'the profile page has no report form built from the one reason list'; }
    if (preg_match('/<script/i', (string)preg_replace('#<\?php.*?\?>#s', '', $page))) { $p[] = 'the page fragment carries a script'; }
    if (str_contains($page, 'tblPublicProfileReports') || str_contains($page, 'publicProfileReportList(') || str_contains($page, 'publicProfileReportOpenCount(')) { $p[] = 'the public page reads the reports (it would reveal that one exists)'; }
    if (!preg_match("/fetch|apiFetch/", $src['js']) || !str_contains($src['js'], "/api?action=public_profile_report")) { $p[] = 'the module does not send the report to public_profile_report'; }
    if (preg_match('/<script/i', $src['js']) && false) { $p[] = ''; }

    /* The three API actions. */
    foreach (['public_profile_report', 'admin_public_profile_reports', 'admin_public_profile_report_handle'] as $act) {
        if (!str_contains($api, "case '$act':")) { $p[] = "api.php lacks case $act"; }
    }
    $rep = substr($api, (int)strpos($api, "case 'public_profile_report':"), 2400);
    foreach (['validateCsrfRequest(null)', "checkRateLimit('public_profile_report'", 'publicProfileReportSubmit(', "recordRateLimitHit('public_profile_report'"] as $need) {
        if (!str_contains($rep, $need)) { $p[] = "public_profile_report lacks $need"; }
    }
    $list = substr($api, (int)strpos($api, "case 'admin_public_profile_reports':"), 1500);
    foreach (["userHasEntitlement('edit_users'", 'publicProfileReportList('] as $need) {
        if (!str_contains($list, $need)) { $p[] = "admin_public_profile_reports lacks $need"; }
    }
    $hand = substr($api, (int)strpos($api, "case 'admin_public_profile_report_handle':"), 2000);
    foreach (["userHasEntitlement('edit_users'", 'validateCsrfRequest(null)', 'publicProfileReportMarkHandled('] as $need) {
        if (!str_contains($hand, $need)) { $p[] = "admin_public_profile_report_handle lacks $need"; }
    }
    /* The page. */
    if (!preg_match("/'handle_profile_report'\s*=>\s*'edit_users'/", $src['users'])) { $p[] = '/manage/users does not gate handle_profile_report on edit_users'; }
    if (!str_contains($src['users'], 'publicProfileReportMarkHandled(') || !str_contains($src['users'], "userHasEntitlement('edit_users'")) { $p[] = '/manage/users does not use the one core, or does not check edit_users before listing'; }

    /* The core. */
    if (!str_contains($core, 'publicProfileFindVisible(')) { $p[] = 'the core does not find the page through the one visibility function'; }
    if (!str_contains($core, "'not_found'") || !str_contains($core, 'PUBLIC_PROFILE_REPORT_PER_PAGE_PER_DAY')) { $p[] = 'the core lacks the not_found answer or the per-page cap'; }
    $notify = substr($core, (int)strpos($core, 'function publicProfileReportNotifyAdmins'), 1100);
    if (preg_match('/\$note|ReplyEmail|replyEmail|Reporter|\$reporter/', $notify)) { $p[] = 'the bell text can carry the note or the reporter'; }
    if (!str_contains($notify, "userHasEntitlement('edit_users'")) { $p[] = 'the bell is not limited to people with edit_users'; }

    /* Left out of the download, blanked on erasure, tidied by the clean-up. */
    if (!str_contains($src['export'], "'tblpublicprofilereports'")) { $p[] = 'the data download does not list the reports table as excluded (with a reason)'; }
    if (!str_contains($src['life'], 'UPDATE tblPublicProfileReports SET ReplyEmail = NULL WHERE ReporterUserId = ?')) { $p[] = 'erasure does not blank the reply email of a reporter'; }
    if (!str_contains($src['cleanup'], 'DELETE FROM tblPublicProfileReports WHERE HandledAt IS NOT NULL')) { $p[] = 'the nightly clean-up does not delete handled reports'; }
    if (!preg_match('/\$reportKeepDays\s*=\s*' . PUBLIC_PROFILE_REPORT_KEEP_DAYS . '\s*;/', $src['cleanup'])) { $p[] = 'the clean-up number differs from PUBLIC_PROFILE_REPORT_KEEP_DAYS'; }
    return $p;
}
$srcs = [
    'core'    => (string)file_get_contents($web . '/includes/public_profile_report.php'),
    'api'     => (string)file_get_contents($web . '/api.php'),
    'page'    => (string)file_get_contents($web . '/includes/pages/profile.php'),
    'js'      => (string)file_get_contents($web . '/js/modules/public-profile.js'),
    'users'   => (string)file_get_contents($web . '/manage/users.php'),
    'export'  => (string)file_get_contents($web . '/includes/account_export.php'),
    'life'    => (string)file_get_contents($web . '/includes/account_lifecycle.php'),
    'cleanup' => (string)file_get_contents($repo . '/appWeb/.sql/cleanup.php'),
];
$problems = wiringProblems($srcs);
chk('no wiring problem in the real tree' . ($problems ? ': ' . implode('; ', $problems) : ''), $problems === []);

echo "4. one writer, and what the download and the erasure do\n";
$writers = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if (!str_ends_with($rel, '.php') || str_contains($rel, 'vendor/') || str_starts_with($rel, 'lib/')) { continue; }
    $code = (string)preg_replace('#/\*.*?\*/#s', '', (string)file_get_contents($f->getPathname()));
    if (preg_match('/(INSERT\s+INTO|UPDATE|DELETE\s+FROM|REPLACE\s+INTO)\s+tblPublicProfileReports\b/i', $code)) { $writers[] = $rel; }
}
sort($writers);
chk('only the report core and the erasure scrub write the table (' . implode(', ', $writers) . ')', $writers === ['includes/account_lifecycle.php', 'includes/public_profile_report.php']);
$plan = accountExportPlan([
    ['table' => 'tblPublicProfileReports', 'column' => 'ProfileUserId'],
    ['table' => 'tblPublicProfileReports', 'column' => 'ReporterUserId'],
    ['table' => 'tblPublicProfileReports', 'column' => 'HandledBy'],
]);
chk('none of the three person columns of the reports table is exported (the reporter is never in the reported person\'s download)', array_filter($plan['export'], fn($e) => $e['table'] === 'tblPublicProfileReports') === [] && count(array_filter($plan['excluded'], fn($e) => $e['table'] === 'tblPublicProfileReports')) === 3);
chk('...and every exclusion carries a written reason', count(array_filter($plan['excluded'], fn($e) => $e['table'] === 'tblPublicProfileReports' && strlen($e['reason']) > 20)) === 3);
chk('the reported person\'s link is CASCADE, so the reports about them go with their account', accountEraseActionFor('tblPublicProfileReports', 'ProfileUserId', 'CASCADE') === 'delete');
chk('a reporter\'s link is SET NULL and kept (the row is about somebody else), the reply email being blanked separately', accountEraseActionFor('tblPublicProfileReports', 'ReporterUserId', 'SET NULL') === 'keep');
chk('the number of days is 365', PUBLIC_PROFILE_REPORT_KEEP_DAYS === 365);

echo "5. mutation proofs (each damage must turn the wiring check red)\n";
$mut = static function (string $label, string $key, string $from, string $to) use ($srcs): void {
    if (!str_contains($srcs[$key], $from)) { chk("mutation \"$label\" can be applied", false, 'the text to damage was not found'); return; }
    $copy = $srcs;
    $copy[$key] = str_replace($from, $to, $srcs[$key]);
    chk("mutation \"$label\" goes red", wiringProblems($copy) !== []);
};
$mut('the page links the public issue tracker again', 'page', '<details class="mt-4 small" data-profile-report>', '<?php $reportUrl = $app[\'Application\'][\'Repo\'][\'Issues\'][\'URL\']; ?><details class="mt-4 small" data-profile-report>');
$mut('a script in the page fragment', 'page', '<details class="mt-4 small" data-profile-report>', '<script>1</script><details class="mt-4 small" data-profile-report>');
$mut('the page reads the reports', 'page', '<details class="mt-4 small" data-profile-report>', '<?php $n = publicProfileReportOpenCount($db); ?><details class="mt-4 small" data-profile-report>');
$mut('the report action loses its same-origin check', 'api', "header('Cache-Control: private, no-store');\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile_report.php';\n            if (!validateCsrfRequest(null))", "header('Cache-Control: private, no-store');\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'manage' . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile_report.php';\n            if (false)");
$mut('the report action loses its rate limit', 'api', "checkRateLimit('public_profile_report'", "checkRateLimitX('public_profile_report'");
$mut('the admin list loses its entitlement check', 'api', "userHasEntitlement('edit_users', \$authUser['Role'] ?? null)) {\n                sendJson(['error' => 'The edit_users entitlement is required.'], 403);\n                break;\n            }\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile_report.php';\n            sendJson(['reports'", "true) {\n            }\n            require_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'public_profile_report.php';\n            sendJson(['reports'");
$mut('the handle action loses its same-origin check', 'api', "if (!validateCsrfRequest(null)) {\n                sendJson(['error' => 'Cross-origin request rejected.'], 403);\n                break;\n            }\n            \$hBody", "if (false) {\n                sendJson(['error' => 'Cross-origin request rejected.'], 403);\n                break;\n            }\n            \$hBody");
$mut('the handle action stops using the one core', 'api', '$hRes  = publicProfileReportMarkHandled(', '$hRes  = markHandledByHand(');
$mut('the Users page stops gating the handle action', 'users', "'handle_profile_report' => 'edit_users',", "'handle_profile_report' => null,");
$mut('the page is found without the visibility function', 'core', 'publicProfileFindVisible($db, $handleRaw)', 'null');
$mut('the bell names the reporter', 'core', "'The page at /profile/' . \$handle . ' has been reported. Open Users to read the report.'", "'The page at /profile/' . \$handle . ' was reported by ' . \$reporter");
$mut('the data download stops excluding the table', 'export', "'tblpublicprofilereports'", "'tblpublicprofilereportsX'");
$mut('erasure stops blanking the reporter\'s email', 'life', 'UPDATE tblPublicProfileReports SET ReplyEmail = NULL WHERE ReporterUserId = ?', 'SELECT 1');
$mut('the clean-up stops deleting handled reports', 'cleanup', 'DELETE FROM tblPublicProfileReports WHERE HandledAt IS NOT NULL', 'SELECT 1 FROM tblPublicProfileReports WHERE HandledAt IS NOT NULL');
$mut('the clean-up number drifts', 'cleanup', '$reportKeepDays = 365;', '$reportKeepDays = 30;');
$mut('the module stops sending reports', 'js', "'/api?action=public_profile_report'", "'/api?action=nothing'");

echo "\n  NOT RUN  a real report written and read back, the per-page daily cap, the bell and a real erasure (no MySQL here); the rules above ARE run.\n";
exit($fail === 0 ? 0 : 1);
