<?php

declare(strict_types=1);

/**
 * iHymns — start a `php -S` test server that cannot be left running (#2568)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the test does not start the web server itself. It starts a tiny minder
 * (this same file), which starts the server and holds one end of a pipe to the
 * test. When the test ends in ANY way (finished, crashed, Ctrl-C, killed by a
 * time limit) the pipe closes, and the minder stops the server and its workers.
 *
 * Detail: a shutdown function does not run when a signal ends PHP, and stopping
 * the server alone leaves the PHP_CLI_SERVER_WORKERS copies behind.
 * @link https://www.php.net/manual/en/features.commandline.webserver.php
 * Checked by tests/php/test-php-test-servers.php.
 */

/**
 * Start a server. Arguments as proc_open(): the command, descriptors for 1 and 2
 * (inherited when left out), folder and environment. Returns the minder's
 * process handle (it ends when the server ends), or false.
 */
function testServerStart(array $command, array $descriptors = [], ?string $cwd = null, ?array $env = null, ?array &$pipes = null): mixed
{
    unset($descriptors[0]);
    $pipes = [];
    $minder = proc_open([PHP_BINARY, __FILE__, '--', ...$command], [0 => ['pipe', 'r']] + $descriptors, $pipes, $cwd, $env);
    if (is_resource($minder)) {
        $GLOBALS['_testServerPipes'][get_resource_id($minder)] = $pipes[0];
    }
    return $minder;
}

/** Stop a server started by testServerStart() and wait until it has gone. */
function testServerStop(mixed $minder): void
{
    if (!is_resource($minder)) { return; }
    $pipe = $GLOBALS['_testServerPipes'][get_resource_id($minder)] ?? null;
    if (is_resource($pipe)) {
        /* A word, not just a close: a later server's minder holds a copy of this pipe. */
        @fwrite($pipe, "stop\n");
        fclose($pipe);
    }
    proc_close($minder);
}

/* ---- the minder ---------------------------------------------------------- */
if (PHP_SAPI === 'cli' && realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    $stop = false;
    if (function_exists('pcntl_signal')) {
        /* Ctrl-C reaches the whole group: stay alive long enough to clean up. */
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM, SIGHUP] as $signal) {
            pcntl_signal($signal, static function () use (&$stop): void { $stop = true; });
        }
    }
    $server = proc_open(array_slice($argv, 2), [0 => ['file', '/dev/null', 'r']], $unused);
    if (!is_resource($server)) { exit(1); }
    $pid = proc_get_status($server)['pid'];

    /** The server's workers (and theirs). */
    $descendants = static function () use ($pid): array {
        $children = [];
        foreach (explode("\n", (string)shell_exec('ps -A -o pid=,ppid=')) as $line) {
            if (preg_match('/^\s*(\d+)\s+(\d+)/', $line, $m)) { $children[(int)$m[2]][] = (int)$m[1]; }
        }
        $found = []; $queue = [$pid];
        while ($queue !== []) {
            foreach ($children[array_shift($queue)] ?? [] as $child) { $found[] = $child; $queue[] = $child; }
        }
        return $found;
    };

    stream_set_blocking(STDIN, false);
    $workers = []; $code = 0; $tick = 0;
    while (!$stop) {
        $status = proc_get_status($server);
        if (!$status['running']) { $code = max(0, $status['exitcode']); break; }
        /* Remember the workers while they can still be traced to the server. */
        if ($tick++ % 20 === 2) { $workers = $descendants(); }
        $read = [STDIN]; $write = null; $except = null;
        if (@stream_select($read, $write, $except, 0, 100000) > 0) { break; }   /* "stop", or the test has gone */
    }
    $workers = array_unique(array_merge($workers, $descendants()));
    proc_terminate($server);
    if ($workers !== []) { exec('kill ' . implode(' ', array_map('intval', $workers)) . ' 2>/dev/null'); }
    for ($i = 0; $i < 40 && proc_get_status($server)['running']; $i++) { usleep(50000); }
    if (proc_get_status($server)['running']) { proc_terminate($server, 9); }
    exit($code);
}
