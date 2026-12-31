<?php

declare(strict_types=1);

/**
 * iHymns — one line per request, with the right result (#2497, D-203)
 *
 * Copyright (c) 2026 MWBM Partners Ltd. All rights reserved.
 *
 * ELI5: a copy of the site is served by PHP's own web server. Small pages end
 * in every way a real one can (fine, refused, broken, out of memory, half-way
 * through a database change), and each must leave exactly one line in the
 * activity log saying what happened.
 *
 * Without IHYMNS_TEST_DSN it prints NOT RUN.
 *
 *   IHYMNS_TEST_DSN="host=127.0.0.1;port=3307;user=root;pass=" php tests/php/test-request-log-core.php
 *
 * @see appWeb/public_html/includes/request_log_start.php
 */

$repo = dirname(__DIR__, 2);
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; return; }
    $fail++;
    echo '  FAIL  ' . $label . ($detail === '' ? '' : ' - ' . substr($detail, 0, 400)) . "\n";
}

$dsn = getenv('IHYMNS_TEST_DSN') ?: '';
if ($dsn === '') {
    echo "  SKIP  no database - NOT RUN. Set IHYMNS_TEST_DSN; this is a gap, not a pass.\n";
    exit(0);
}
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$o = ['host' => '127.0.0.1', 'port' => '3306', 'user' => 'root', 'pass' => ''];
foreach (explode(';', $dsn) as $kv) { [$k, $v] = array_pad(explode('=', $kv, 2), 2, ''); $o[$k] = $v; }
$name = 'ihymns_request_log_' . getmypid();

$root = sys_get_temp_dir() . '/ihymns-request-log-' . getmypid();
$site = $root . '/appWeb/public_html';
$copy = static function (string $from, string $to) use (&$copy): void {
    if (is_dir($from)) {
        @mkdir($to, 0700, true);
        foreach (array_diff(scandir($from), ['.', '..', '.auth', 'node_modules', 'vendor']) as $entry) {
            $copy("$from/$entry", "$to/$entry");
        }
        return;
    }
    copy($from, $to);
};
$copy("$repo/appWeb/public_html/includes", "$site/includes");
$copy("$repo/appWeb/public_html/manage", "$site/manage");
/* Real files, to show each leaves its line under its own name. */
foreach (['robots.txt.php', 'service-worker.js.php', 'error.php', 'opcache-bust.php', 'qr.php'] as $file) {
    copy("$repo/appWeb/public_html/$file", "$site/$file");
}
mkdir("$root/appWeb/.auth", 0700);
$php = "<?php\n";
foreach (['DB_HOST' => $o['host'], 'DB_PORT' => (int)$o['port'], 'DB_NAME' => $name, 'DB_USER' => $o['user'], 'DB_PASS' => $o['pass']] as $key => $value) {
    $php .= 'define(' . var_export($key, true) . ', ' . var_export($value, true) . ");\n";
}
file_put_contents("$root/appWeb/.auth/db_credentials.php", $php);

/* probe.php?do=…  — the request recorder first, as every real file starts. */
file_put_contents("$site/probe.php", <<<'PROBE'
<?php
require_once __DIR__ . '/includes/request_log_start.php';
requestLogStart('probe');
requestLogStart('a second call is ignored');
require_once __DIR__ . '/includes/activity_log.php';
if (empty($_GET['bare'])) { installGlobalActivityLogHandlers('probe'); }
switch ($_GET['do'] ?? '') {
    case 'status':   http_response_code((int)$_GET['code']); break;
    case 'redirect': header('Location: /elsewhere'); break;
    case 'later':    register_shutdown_function(static function (): void { http_response_code(503); }); exit;
    case 'throw':    throw new \RuntimeException('boom');
    case 'late':     echo str_repeat('x', 100000); flush(); throw new \RuntimeException('boom after 200');
    case 'memory':   ini_set('memory_limit', '24M'); $a = []; while (true) { $a[] = str_repeat('m', 1 << 20); }
    case 'tx':
        $db = getDbMysqli();
        $db->begin_transaction();
        $db->query("INSERT INTO tblAppSettings (SettingKey, SettingValue) VALUES ('left_open', '1')");
        exit;
    case 'flood':
        for ($i = 0; $i < 230; $i++) { logActivity('probe.flood', 'probe', (string)$i); }
        break;
}
echo 'done';
PROBE);
/* A real admin page that breaks, after the real admin start-up. */
file_put_contents("$site/manage/broken-page.php", "<?php\nrequire_once __DIR__ . '/includes/auth.php';\nthrow new \\RuntimeException('admin boom');\n");

$admin = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
$admin->query("CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$server = null;
register_shutdown_function(static function () use (&$server, $o, $name, $root): void {
    if ($server !== null) { proc_terminate($server); }
    $c = new mysqli($o['host'], $o['user'], $o['pass'], '', (int)$o['port']);
    $c->query("DROP DATABASE IF EXISTS `{$name}`");
    $remove = static function (string $path) use (&$remove): void {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) { $remove("$path/$entry"); }
            rmdir($path);
        } else {
            unlink($path);
        }
    };
    $remove($root);
});
$db = new mysqli($o['host'], $o['user'], $o['pass'], $name, (int)$o['port']);
$db->multi_query((string)file_get_contents($repo . '/appWeb/.sql/schema.sql'));
do { if ($r = $db->store_result()) { $r->free(); } } while ($db->more_results() && $db->next_result());

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr((string)strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open(
    [PHP_BINARY, '-d', 'display_errors=1', '-d', 'output_buffering=0', '-d', 'opcache.enable=0', '-d', "error_log=$root/server.log",
        '-S', '127.0.0.1:' . $port, '-t', $site],
    [1 => ['file', "$root/server.out", 'a'], 2 => ['file', "$root/server.out", 'a']], $pipes);
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port); $i++) { usleep(50000); }

/* The answer is read to the end of the connection, so the line is written by then. */
$get = static function (string $path) use ($port): string {
    $s = fsockopen('127.0.0.1', $port);
    fwrite($s, "GET $path HTTP/1.0\r\nHost: 127.0.0.1:$port\r\n\r\n");
    $answer = (string)stream_get_contents($s);
    fclose($s);
    return $answer;
};
$lines = static function () use ($db): array {
    return $db->query("SELECT Action, EntityType, Result, Details FROM tblActivityLog WHERE Action LIKE 'request.%' ORDER BY Id")->fetch_all(MYSQLI_ASSOC);
};
/** Ask for $path; exactly one request line, with this status and result. */
$case = static function (string $what, string $path, int $status, string $result, string $source = 'probe') use ($db, $get, $lines): string {
    $db->query('DELETE FROM tblActivityLog');
    $answer = $get($path);
    for ($i = 0; $i < 40 && $lines() === []; $i++) { usleep(50000); }
    $rows = $lines();
    chk("$what: one request line", count($rows) === 1, count($rows) . ' lines; ' . $answer);
    if ($rows !== []) {
        $d = json_decode((string)$rows[0]['Details'], true);
        chk("$what: result $result", $rows[0]['Result'] === $result && $rows[0]['Action'] === "request.$result", $rows[0]['Action'] . ' ' . $rows[0]['Result']);
        chk("$what: status $status", (int)($d['status'] ?? 0) === $status, (string)$rows[0]['Details']);
        chk("$what: source", $rows[0]['EntityType'] === $source, $rows[0]['EntityType']);
    }
    return $answer;
};

$case('200', '/probe.php', 200, 'success');
$case('302', '/probe.php?do=redirect', 302, 'success');
$case('a status set by another end-of-request function', '/probe.php?do=later', 503, 'error');
foreach ([401, 403, 404, 429] as $code) {
    $case("$code", "/probe.php?do=status&code=$code", $code, 'failure');
}
foreach ([500, 503] as $code) {
    $case("$code", "/probe.php?do=status&code=$code", $code, 'error');
}
$case('unhandled error', '/probe.php?do=throw', 500, 'error');
/* Without the handlers, and with a server that prints errors, PHP itself keeps the status 200:
   the line still says error. */
$case('unhandled error without the handlers', '/probe.php?do=throw&bare=1', 200, 'error');
$case('unhandled error after the answer started', '/probe.php?do=late', 200, 'error');
$case('unhandled error after the answer started, no handlers', '/probe.php?do=late&bare=1', 200, 'error');
$a = $case('out of memory', '/probe.php?do=memory', 500, 'error');
$case('out of memory without the handlers', '/probe.php?do=memory&bare=1', 200, 'error');
$case('exit inside a transaction', '/probe.php?do=tx', 200, 'success');
chk('exit inside a transaction: the unfinished change was undone',
    (int)$db->query("SELECT COUNT(*) FROM tblAppSettings WHERE SettingKey = 'left_open'")->fetch_row()[0] === 0);
$case('over the 200-line limit', '/probe.php?do=flood', 200, 'success');
chk('the limit still holds for other lines', (int)$db->query("SELECT COUNT(*) FROM tblActivityLog WHERE Action = 'probe.flood'")->fetch_row()[0] === 200);
$answer = $case('an admin page that breaks', '/manage/broken-page.php', 500, 'error', 'manage');
chk('an admin page that breaks: a general message, no detail', str_contains($answer, 'Something went wrong') && !str_contains($answer, 'admin boom'), $answer);
chk('no warning or notice from the recorder in an answer', !preg_match('/Warning:|Notice:|Deprecated:/', $get('/probe.php?do=status&code=200')));

$case('robots.txt', '/robots.txt.php', 200, 'success', 'robots');
$case('the service worker', '/service-worker.js.php', 200, 'success', 'service_worker');
$case('a 410 from the web server', '/error.php?code=410', 410, 'failure', 'web_server');
$case('a forwarding page', '/manage/credit-people.php', 302, 'success', 'manage');
$case('a library asked for directly', '/manage/editor/save_song_core.php', 403, 'failure', 'manage');
$case('opcache-bust with no key set up', '/opcache-bust.php', 503, 'error', 'opcache_bust');
$case('a QR request with nothing to encode', '/qr.php', 400, 'failure', 'qr');

/* With the database gone, the two that promise to always answer still do. */
file_put_contents("$root/appWeb/.auth/db_credentials.php",
    str_replace("define('DB_PORT', " . (int)$o['port'] . ')', "define('DB_PORT', 1)", $php));
$answer = $get('/robots.txt.php');
chk('database away: robots.txt still answers 200 with only its own text', str_contains($answer, ' 200 ') && str_contains($answer, 'User-agent: *')
    && !preg_match('/Warning|Fatal|activity_log/', $answer), $answer);
$answer = $get('/service-worker.js.php');
chk('database away: the service worker is still a script', str_contains($answer, ' 200 ') && !preg_match('/Warning:|Fatal|activity_log/', $answer), substr($answer, 0, 300));

echo "{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
