<?php

declare(strict_types=1);

/**
 * iHymns — every file a browser can reach records its request (#2497, D-203)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a new page that forgets to switch the request recorder on would leave
 * no line in the activity log. This looks at every such file in the code and
 * fails if one does not switch it on first.
 *
 * The list of files comes from the folder tree. `includes/` and
 * `manage/includes/` are left out: the web server refuses them.
 *
 *   php tests/php/test-request-log-coverage.php
 *
 * @see appWeb/public_html/includes/request_log_start.php
 */

$web  = dirname(__DIR__, 2) . '/appWeb/public_html';
$pass = 0; $fail = 0;
function chk(string $label, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; return; }
    $fail++;
    echo '  FAIL  ' . $label . "\n";
}

/** The code without comments, so words in a comment count for nothing. */
function rlcCode(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (!is_array($t)) { $out .= $t; continue; }
        $out .= ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) ? ' ' : $t[1];
    }
    return $out;
}

/** The one `if` a start may sit inside: a library refusing a browser that asks for it. */
const RLC_DIRECT = "if (basename(\$_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {";

/**
 * NULL when the file starts the recorder first, else what is wrong.
 *
 * @param bool $adminPage  may start through manage/includes/auth.php instead
 */
function rlcProblem(string $src, bool $adminPage): ?string
{
    $code = rlcCode($src);
    if (!preg_match('/\b(require|require_once|include|include_once)\b[^;]*;/', $code, $m, PREG_OFFSET_CAPTURE)) {
        return 'it loads nothing, so no recorder';
    }
    [$first, $at] = $m[0];
    $before = substr($code, 0, $at);
    if (!str_starts_with(ltrim($before), '<?php')) {
        return 'something is printed before the recorder';
    }
    if (preg_match('/\b(exit|die|echo|print|header|http_response_code|register_shutdown_function|set_error_handler|set_exception_handler|function|class)\b/', $before)) {
        return 'code runs before the recorder';
    }
    $depth = substr_count($before, '{') - substr_count($before, '}');
    if ($depth !== 0 && !($depth === 1 && str_contains($before, RLC_DIRECT))) {
        return 'the recorder is started only sometimes';
    }
    if ($adminPage && preg_match("/'includes'\s*\.\s*DIRECTORY_SEPARATOR\s*\.\s*'auth\.php'/", $first)) {
        return null;
    }
    if (!str_contains($first, "'request_log_start.php'")) {
        return 'the first thing loaded is not request_log_start.php' . ($adminPage ? ' or auth.php' : '');
    }
    if (!preg_match("/\G\s*requestLogStart\('[a-z_]+'\);/", $code, $x, 0, $at + strlen($first))) {
        return 'requestLogStart() does not follow straight after';
    }
    return null;
}

$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($web) + 1);
    if ($f->getExtension() !== 'php' || preg_match('#^(includes|manage/includes|vendor)/#', $rel)) { continue; }
    $files[$rel] = (string)file_get_contents($f->getPathname());
}
ksort($files);
chk('the files were found', count($files) > 80 && isset($files['api.php'], $files['manage/login.php'], $files['.well-known/apple-app-site-association.php']));
foreach ($files as $rel => $src) {
    $why = rlcProblem($src, str_starts_with($rel, 'manage/'));
    chk($rel . ($why === null ? '' : ': ' . $why), $why === null);
}
/* The admin pages rely on auth.php, so auth.php itself must start it first. It refuses a direct request. */
$auth = (string)preg_replace('/if \(basename\(.*?\n\}\n/s', '', (string)file_get_contents($web . '/manage/includes/auth.php'), 1);
chk('manage/includes/auth.php starts the recorder first', rlcProblem($auth, false) === null);
foreach (['includes', 'manage/includes'] as $folder) {
    chk("$folder is still left out for a reason: the web server refuses it",
        (bool)preg_match('/Require all denied|\^\(?.*includes/', (string)file_get_contents($web . '/.htaccess') . (string)file_get_contents($web . '/manage/.htaccess')));
}
chk('the removed-editor 410 goes through error.php', str_contains((string)file_get_contents($web . '/.htaccess'), "\nErrorDocument 410 /error.php\n"));

/* ---- A failure shown on a 200 page or in a 200 answer must be noticed (#2497 step 3). ---- */
require_once $web . '/includes/request_log_start.php';

/** Names of top-level variables an admin page assigns that look like error messages. */
function rlcErrorVariables(string $src): array
{
    $t = array_values(array_filter(token_get_all($src), static fn($x) => !is_array($x) || !in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    $braces = []; $isFn = false; $found = [];
    foreach ($t as $i => $tok) {
        $text = is_array($tok) ? $tok[1] : $tok;
        if (is_array($tok) && $tok[0] === T_FUNCTION) { $isFn = true; }
        if ($text === '{' || (is_array($tok) && in_array($tok[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
            $braces[] = $isFn; $isFn = false;
        } elseif ($text === '}') {
            array_pop($braces);
        } elseif (is_array($tok) && $tok[0] === T_VARIABLE && !in_array(true, $braces, true) && preg_match('/^\$err|Err|[Ee]rror|[Ff]ail|[Ff]lash/', $text)) {
            $next = $t[$i + 1] ?? '';
            $next = is_array($next) ? $next[1] : $next;
            if (in_array($next, ['=', '.=', '['], true)) { $found[substr($text, 1)] = true; }
        }
    }
    return array_keys($found);
}
/* Names that look like errors and are not this request's error message. */
$notErrors = [
    'migErrFile' => 'covered by migErr', 'migErrLine' => 'covered by migErr',
    'errorStatus' => 'the status a JSON answer would use; set before anything goes wrong',
    'errEntityType' => 'a filter value', '_wizDbErrorTail' => 'the end of an older log, for display',
    'reauthFailures' => 'how many recent sign-in checks failed, not this one', 'failures' => 'delivery counts shown on the page',
    'failStmt' => 'a database statement', 'fileErr' => 'an upload code; the page sets $error when it matters',
    'firstFailStep' => 'covered by totalFailed', 'firstFailMessage' => 'covered by totalFailed',
    'firstFailFile' => 'covered by totalFailed', 'firstFailLine' => 'covered by totalFailed',
    'bulkFirstFailStep' => 'covered by bulkTotalFailed', 'bulkFirstFailMessage' => 'covered by bulkTotalFailed',
    'bulkFirstFailFile' => 'covered by bulkTotalFailed', 'bulkFirstFailLine' => 'covered by bulkTotalFailed',
    'flashSuccess' => 'a success message', 'overrides' => 'settings, not errors',
];
$known = array_merge(IHYMNS_PAGE_ERROR_VARIABLES, IHYMNS_PAGE_FLASH_VARIABLES);
$seen = [];
foreach ($files as $rel => $src) {
    if (!str_starts_with($rel, 'manage/')) { continue; }
    foreach (rlcErrorVariables($src) as $name) {
        $seen[$name] = true;
        chk("$rel: \$$name is in the recorder's list of page errors (or named here as not one)", in_array($name, $known, true) || isset($notErrors[$name]));
    }
}
chk('the error variables were found', isset($seen['error'], $seen['saveError'], $seen['flash']) && count($seen) > 25);
chk('proof: a new top-level name is found', rlcErrorVariables("<?php\n\$brandNewError = 'x';\nfunction f() { \$innerError = 1; }\n") === ['brandNewError']);

/**
 * echo json_encode() of anything that may say ok/success false (a variable, or a
 * literal whose ok/success is not the word true) must go through the helper.
 */
const RLC_BARE_JSON = '/\b(?:echo|print)\s+json_encode\s*\((?=\s*\$|[^;]*?[\'"](?:ok|success)[\'"]\s*=>(?!\s*true\b))/';
foreach ($files + [] as $rel => $src) {
    chk("$rel: no answer that may be a refusal skips activityLogJsonEncode()", preg_match(RLC_BARE_JSON, rlcCode($src)) !== 1);
}
foreach (glob($web . '/{includes,manage/includes}/*.php', GLOB_BRACE) as $f) {
    chk(basename($f) . ': no answer that may be a refusal skips activityLogJsonEncode()', preg_match(RLC_BARE_JSON, rlcCode((string)file_get_contents($f))) !== 1);
}
chk('proof: a bare variable answer is caught', preg_match(RLC_BARE_JSON, '<?php echo json_encode($result);') === 1);
chk('proof: a bare ok:false is caught', preg_match(RLC_BARE_JSON, "<?php echo json_encode(['ok' => false]);") === 1);
chk('proof: a plain success is not', preg_match(RLC_BARE_JSON, "<?php echo json_encode(['ok' => true]);") !== 1);
/* The shared answer helpers report a refusal themselves. */
foreach (['api.php' => 'function sendJson(', 'manage/editor/api2.php' => 'function ed2_respond(', 'manage/includes/admin-json-action.php' => 'function adminActionRespondJson(', 'manage/includes/admin-error.php' => 'function adminDeny('] as $rel => $head) {
    $src = rlcCode($files[$rel] ?? (string)file_get_contents("$web/$rel"));
    $body = substr($src, (int)strpos($src, $head));
    $body = substr($body, 0, (int)strpos($body, "\n}\n"));
    chk("$rel: $head reports refusals", str_contains($body, 'activityLogNoteJson(') || str_contains($body, 'activityLogJsonEncode(') || str_contains($body, 'activityLogOutcome('));
}

/* The check can fail: each of these must be refused. */
$start = "require_once __DIR__ . '/includes/' . 'request_log_start.php';\nrequestLogStart('x');\n";
chk('proof: a good file passes', rlcProblem("<?php\n" . $start, false) === null);
foreach ([
    'no recorder'              => "<?php\nrequire_once 'config.php';\n",
    'recorder loaded second'   => "<?php\nrequire_once 'config.php';\n" . $start,
    'loaded but never started' => "<?php\nrequire_once __DIR__ . '/' . 'request_log_start.php';\nrequire 'x.php';\n",
    'exit before it'           => "<?php\nif (empty(\$_GET['a'])) { exit; }\n" . $start,
    'output before it'         => "<p>hi</p>\n<?php\n" . $start,
    'only sometimes'           => "<?php\nif (\$_GET) {\n" . $start . "}\n",
    'only in a comment'        => "<?php\n/* " . $start . " */\nrequire 'x.php';\n",
    'auth.php on a public file' => "<?php\nrequire_once __DIR__ . DIRECTORY_SEPARATOR . 'includes' . DIRECTORY_SEPARATOR . 'auth.php';\n",
] as $what => $src) {
    chk("proof: refused — $what", rlcProblem($src, false) !== null);
}

/* ---- Calls to other services each leave a line ---------------------------------- */

/**
 * NULL when the file records every outside call it makes. Finds curl, raw
 * sockets and web reads with a stream context; a bare file_get_contents() of a
 * web address is not seen, so give such a read a context.
 */
function rlcOutboundProblem(string $src): ?string
{
    $code = rlcCode($src);
    $calls = preg_match_all('/(?<!function )\b(curl_exec|curl_multi_exec|stream_socket_client|fsockopen)\s*\(/', preg_replace("/function_exists\('[a-z_]+'\)/", '', $code));
    if (str_contains($code, 'stream_context_create(') && preg_match("/'http'\s*=>/", $code)) {
        $calls += preg_match_all('/\bfile_get_contents\s*\(\s*\$(url|lookupUrl)\b/', $code);
    }
    $recorded = preg_match_all('/(?<!function )\bactivityLogOutbound\(/', $code);
    return $calls > $recorded ? "{$calls} outside calls, {$recorded} recorded" : null;
}

$callers = 0;
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS)) as $file) {
    $rel = substr($file->getPathname(), strlen($web) + 1);
    if ($file->getExtension() !== 'php' || preg_match('#(^|/)(vendor|lib)/#', $rel)) { continue; }
    $src = (string)file_get_contents($file->getPathname());
    if (str_contains(rlcCode($src), 'curl_exec') || str_contains(rlcCode($src), 'stream_context_create(')) { $callers++; }
    $problem = rlcOutboundProblem($src);
    chk("{$rel}: every outside call is recorded" . ($problem === null ? '' : " — {$problem}"), $problem === null);
}
chk('the files that call other services were found', $callers >= 10);
chk('proof: refused — a call nothing records', rlcOutboundProblem("<?php\ncurl_exec(\$ch);\n") !== null);
chk('proof: refused — two calls, one recorded', rlcOutboundProblem("<?php\ncurl_exec(\$a); activityLogOutbound('x', 1, 0.0); curl_exec(\$b);\n") !== null);
chk('proof: refused — a web read nothing records', rlcOutboundProblem("<?php\n\$c = stream_context_create(['http' => []]); file_get_contents(\$url, false, \$c);\n") !== null);

/* ---- Each command-line script records its run ----------------------------------- */

/** NULL when the script starts the run log straight after its declare() line. */
function rlcScriptProblem(string $src): ?string
{
    $code = rlcCode($src);
    $line = "/declare\(strict_types=1\);\s*if \(PHP_SAPI === 'cli' && is_file\(\\\$cliRunLog = __DIR__ \. '\/cli-run-log\.php'\)\) \{ require_once \\\$cliRunLog; \}/";
    return preg_match($line, $code) === 1 ? null : 'no run log after declare()';
}

$scripts = array_filter(glob(dirname($web) . '/.sql/*.php') ?: [], static fn(string $f): bool => basename($f) !== 'cli-run-log.php');
chk('the scripts were found', count($scripts) > 150);
foreach ($scripts as $script) {
    chk('.sql/' . basename($script) . ': records a command-line run', rlcScriptProblem((string)file_get_contents($script)) === null);
}
chk('proof: refused — a script without the run log', rlcScriptProblem("<?php\ndeclare(strict_types=1);\necho 1;\n") !== null);
chk('proof: refused — the run log only in a comment', rlcScriptProblem("<?php\ndeclare(strict_types=1);\n/* if (PHP_SAPI === 'cli' && is_file(\$cliRunLog = __DIR__ . '/cli-run-log.php')) { require_once \$cliRunLog; } */\n") !== null);

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
