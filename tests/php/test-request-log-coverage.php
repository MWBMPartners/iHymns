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

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
