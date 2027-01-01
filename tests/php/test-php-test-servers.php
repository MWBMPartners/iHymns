<?php

declare(strict_types=1);

/**
 * iHymns — no test leaves a `php -S` server running (#2568)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: tests start little web servers. They stopped them only when the test
 * reached its own clean-up, so a test that was interrupted or timed out left the
 * server (and its worker copies) running, and they piled up. Every server now
 * starts through tests/php/lib/test_server.php, which stops it however the test
 * ends. This (a) ends a throw-away test in each way and checks nothing is left,
 * and (b) reads every test file and refuses a server started any other way.
 *
 *   php tests/php/test-php-test-servers.php
 */

$repo = dirname(__DIR__, 2);
$lib  = __DIR__ . '/lib/test_server.php';
$pass = 0; $fail = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  {$label}\n"; } else { $fail++; echo "  FAIL  {$label}" . ($detail === '' ? '' : " - {$detail}") . "\n"; }
}

/* ---- (a) however the test ends ------------------------------------------ */
$dir = sys_get_temp_dir() . '/ihymns-test-servers-' . getmypid();
@mkdir($dir, 0700);
file_put_contents("{$dir}/router.php", "<?php echo 'up';\n");
file_put_contents("{$dir}/child.php", '<?php
require ' . var_export($lib, true) . ';
[, $port, $how, $dir] = $argv;
$null = [1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]];
$server = testServerStart([PHP_BINARY, "-S", "127.0.0.1:" . $port, "$dir/router.php"], $null, null,
    array_merge(getenv(), ["PHP_CLI_SERVER_WORKERS" => "3"]));
/* A second server, so the first cannot depend on being the only one. */
$other = testServerStart([PHP_BINARY, "-S", "127.0.0.1:0", "$dir/router.php"], $null);
for ($i = 0; $i < 100; $i++) { if ($c = @fsockopen("127.0.0.1", (int)$port)) { fclose($c); break; } usleep(50000); }
file_put_contents("$dir/ready", "1");
if ($how === "stop") { testServerStop($server); testServerStop($other); file_put_contents("$dir/stopped", "1"); sleep(30); }
if ($how === "fatal") { not_a_function(); }
if ($how === "end") { exit(0); }
sleep(30);
');

/** Process ids of anything serving this port. */
$serving = static function (int $port) use ($dir): array {
    $out = [];
    foreach (explode("\n", (string)shell_exec('ps -A -o pid=,command=')) as $line) {
        if (str_contains($line, "-S 127.0.0.1:{$port} {$dir}/router.php")) { $out[] = (int)$line; }
    }
    return $out;
};
$waitFor = static function (callable $done): bool {
    for ($i = 0; $i < 100; $i++) { if ($done()) { return true; } usleep(100000); }
    return false;
};

foreach (['end' => null, 'fatal' => null, 'stop' => null, 'interrupted (SIGINT)' => 2, 'terminated (SIGTERM)' => 15, 'killed (SIGKILL)' => 9] as $how => $signal) {
    @unlink("{$dir}/ready"); @unlink("{$dir}/stopped");
    $sock = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)explode(':', (string)stream_socket_get_name($sock, false))[1];
    fclose($sock);
    $child = proc_open([PHP_BINARY, "{$dir}/child.php", (string)$port, $signal === null ? $how : 'wait', $dir],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
    ok("{$how}: the server came up", $waitFor(static fn(): bool => is_file("{$dir}/ready")));
    if ($signal !== null) { proc_terminate($child, $signal); }
    if ($how === 'stop') { ok('stop: testServerStop returns while the test carries on', $waitFor(static fn(): bool => is_file("{$dir}/stopped"))); }
    $gone = $waitFor(static fn(): bool => $serving($port) === []);
    ok("{$how}: no server or worker is left", $gone, implode(' ', $serving($port)));
    foreach ($serving($port) as $pid) { exec('kill ' . (int)$pid . ' 2>/dev/null'); }   /* ours only: this port and this folder */
    proc_terminate($child, 9);
    proc_close($child);
}
foreach (glob("{$dir}/*") ?: [] as $f) { @unlink($f); }
@rmdir($dir);

/* ---- (b) every test starts its servers that way -------------------------- */

/** The '-S' / "php -S" strings in PHP source that are not inside a testServerStart(...) call. */
function strayServers(string $src): array
{
    $stray = []; $open = []; $previous = '';
    foreach (PhpToken::tokenize($src) as $t) {
        if ($t->is([T_COMMENT, T_DOC_COMMENT, T_WHITESPACE])) { continue; }
        if ($t->text === '(' || $t->text === '[' || $t->text === '{') { $open[] = $t->text === '(' ? $previous : ''; }
        elseif ($t->text === ')' || $t->text === ']' || $t->text === '}') { array_pop($open); }
        elseif ($t->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) {
            $s = trim($t->text, "'\"");
            $starts = $s === '-S' || (bool)preg_match('/php\S* (-d \S+ )*-S /', $s);
            if ($starts && !in_array('testServerStart', $open, true)) { $stray[] = $t->line; }
        }
        if ($t->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) { $open[] = ''; }
        $previous = $t->text;
    }
    return $stray;
}
ok('the reader catches a server started with proc_open', strayServers("<?php proc_open([PHP_BINARY, '-S', \$a], [], \$p);") !== []);
ok('the reader catches a server started from a command line', strayServers("<?php exec('php -S 127.0.0.1:1 &');") !== []);
ok('the reader allows the shared starter', strayServers("<?php testServerStart([PHP_BINARY, '-S', \"{\$a}\"], []);") === []);
ok('the reader ignores comments', strayServers("<?php /* php -S x '-S' */") === []);

$found = 0; $bad = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/tests', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    $path = $file->getPathname();
    $rel  = substr($path, strlen($repo) + 1);
    if ($path === __FILE__ || $path === $lib) { continue; }
    if ($file->getExtension() === 'php') {
        $src = (string)file_get_contents($path);
        $found += (int)str_contains($src, 'testServerStart(');
        foreach (strayServers($src) as $line) { $bad[] = "{$rel}:{$line}"; }
    } elseif (in_array($file->getExtension(), ['js', 'cjs', 'mjs'], true)) {
        /* Node tests have no such server today; one would need its own clean-up first. */
        if (preg_match('/(spawn|exec|fork)\w*\([^;]*[\'"` ]-S[\'"` ]/', (string)file_get_contents($path))) { $bad[] = $rel; }
    }
}
ok('the tests that start servers were found', $found >= 10, "found {$found}");
ok('no test starts a server any other way', $bad === [], implode(', ', $bad));

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
