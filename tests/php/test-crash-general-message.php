<?php

declare(strict_types=1);

/**
 * After a crash the visitor gets a general message and a reference; the detail
 * goes to the server log.
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * Runs PHP's built-in web server, with PHP told to print errors (the worst
 * server setting), and crashes a small page once per entry point and per kind of
 * crash. The list of entry points is read from the code. The handlers api.php
 * and index.php install for themselves are cut out of those files and run as they
 * are. No database is needed.
 */

require_once __DIR__ . '/lib/test_server.php';

$root = dirname(__DIR__, 2);
$web  = $root . '/appWeb/public_html';

$pass = 0;
$fail = 0;
function ok(string $name, bool $cond): void
{
    global $pass, $fail;
    if ($cond) { $pass++; return; }
    $fail++;
    echo "FAIL: {$name}\n";
}

/* Every source the code installs. */
$sources = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    if ($f->getExtension() !== 'php' || str_contains($f->getPathname(), '/vendor/')) { continue; }
    if (preg_match_all('/^\s*installGlobalActivityLogHandlers\(\'([a-z_0-9]+)\'\)/m', (string)file_get_contents($f->getPathname()), $m)) {
        $sources = array_merge($sources, $m[1]);
    }
}
$sources = array_values(array_unique($sources));
sort($sources);
ok('the entry points were found', in_array('api', $sources, true) && in_array('index', $sources, true) && in_array('manage', $sources, true));

/* The entry points' own handlers, as written. */
function cut(string $file, string $from, string $to): string
{
    $src = (string)file_get_contents($file);
    $a = strpos($src, $from);
    $b = $a === false ? false : strpos($src, $to, $a);
    return $a === false || $b === false ? '' : substr($src, $a, $b - $a + strlen($to));
}
$apiHandler   = cut($web . '/api.php', "\n(function () {", "\n})();");
$indexHandler = cut($web . '/index.php', "\nset_exception_handler(function (\\Throwable \$e): void {", "\n});");
ok('api.php handler found', $apiHandler !== '');
ok('index.php handler found', $indexHandler !== '');

$dir = sys_get_temp_dir() . '/ihymns-crash-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
$log = $dir . '/server.log';

$router = "<?php\n"
    . "\$source = \$_GET['source'];\n"
    . "if (\$source === 'api') {{$apiHandler}\n}\n"
    . "if (\$source === 'index') {{$indexHandler}\n}\n"
    . 'require ' . var_export($web . '/includes/activity_log.php', true) . ";\n"
    . "installGlobalActivityLogHandlers(\$source);\n"
    . "if (isset(\$_GET['type'])) header('Content-Type: ' . \$_GET['type']);\n"
    . "if (isset(\$_GET['partial'])) { ob_start(); echo '{\"half\":'; }\n"
    . "if (\$_GET['kind'] === 'throw') throw new \\RuntimeException('SECRETDETAIL');\n"
    . "eval('function SECRETDETAIL() {} function SECRETDETAIL() {}');\n";
file_put_contents($dir . '/router.php', $router);

$probe = stream_socket_server('tcp://127.0.0.1:0');
$port  = (int)substr((string)strrchr((string)stream_socket_get_name($probe, false), ':'), 1);
fclose($probe);
$server = testServerStart(
    [PHP_BINARY, '-d', 'display_errors=1', '-d', 'output_buffering=0', '-d', 'log_errors=1', '-d', 'error_log=' . $log,
     '-S', '127.0.0.1:' . $port, $dir . '/router.php'],
    [1 => ['file', $dir . '/out', 'w'], 2 => ['file', $dir . '/err', 'w']]
);
for ($i = 0; $i < 100; $i++) {
    $c = @fsockopen('127.0.0.1', $port);
    if ($c !== false) { fclose($c); break; }
    usleep(50000);
}

function fetch(int $port, array $query): array
{
    $ctx  = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
    $body = (string)@file_get_contents("http://127.0.0.1:{$port}/?" . http_build_query($query), false, $ctx);
    $head = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : ($http_response_header ?? []);
    preg_match('/ (\d{3})/', (string)($head[0] ?? ''), $m);
    $type = '';
    foreach ($head as $h) {
        if (stripos($h, 'content-type:') === 0) { $type = strtolower(trim(substr($h, 13))); }
    }
    return [(int)($m[1] ?? 0), $type, $body];
}

$jsonSources = ['api', 'editor_api', 'song_media', 'og_image', 'sitemap'];
$requests = [];
foreach ($sources as $source) {
    foreach (['throw', 'fatal'] as $kind) {
        $requests["{$source} {$kind}"] = [['source' => $source, 'kind' => $kind], in_array($source, $jsonSources, true)];
        if ($source === 'api') {
            $requests["api action {$kind}"] = [['source' => 'api', 'kind' => $kind, 'action' => 'x'], true];
            /* A page request to api.php gets HTML from api.php's own handler. */
            $requests["{$source} {$kind}"][1] = false;
        }
    }
}
$requests['manage JSON endpoint, fatal'] = [['source' => 'manage', 'kind' => 'fatal', 'type' => 'application/json'], true];
$requests['manage JSON endpoint, half written'] = [['source' => 'manage', 'kind' => 'fatal', 'type' => 'application/json', 'partial' => 1], true];

foreach ($requests as $name => [$query, $wantJson]) {
    file_put_contents($log, '');
    [$status, $type, $body] = fetch($port, $query);
    ok("{$name}: error status", $status === 500 || ($query['source'] === 'index' && $status === 503));
    ok("{$name}: no detail in the response", !str_contains($body, 'SECRETDETAIL')
        && !str_contains($body, 'router.php') && !str_contains($body, 'redeclare'));
    ok("{$name}: detail is in the log", str_contains((string)file_get_contents($log), 'SECRETDETAIL'));
    if ($query['kind'] === 'fatal') {
        ok("{$name}: the activity log handler recorded it",
            preg_match('/\\[activity_log rid=[0-9a-f]+\\] fatal in ' . $query['source'] . ':/', (string)file_get_contents($log)) === 1);
    }
    if ($wantJson) {
        $data = json_decode($body, true);
        ok("{$name}: one valid JSON document", is_array($data) && str_contains($type, 'json'));
        $rid = (string)($data['request_id'] ?? '');
    } else {
        ok("{$name}: HTML", str_contains($type, 'text/html'));
        ok("{$name}: answered once", substr_count($body, 'Reference:') === 1);
        $rid = preg_match('/Reference: (?:<code>)?([0-9a-f]{8,})/', $body, $m) === 1 ? $m[1] : '';
    }
    ok("{$name}: has the request id, and the log has it too", $rid !== '' && str_contains((string)file_get_contents($log), $rid));
}

testServerStop($server);
foreach ((array)glob($dir . '/*') as $f) { unlink((string)$f); }
rmdir($dir);

require $web . '/includes/activity_log.php';
ok('a partly sent file gets nothing added', activityLogCrashReply('audio/mpeg', ['audio_media'], true) === null);
ok('a partly sent feed gets nothing added', activityLogCrashReply('application/xml', ['sitemap'], true) === null);

echo "{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
