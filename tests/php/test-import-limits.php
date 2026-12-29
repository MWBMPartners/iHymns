<?php

declare(strict_types=1);

/**
 * iHymns — import size limits, memory check and oversized uploads (#1601, D-144, plan section C)
 *
 * ELI5: both editors must refuse a too-big file with a clear message, using one shared
 * list of limits, and must not run out of memory half way through a large file.
 *
 * The list of import handlers is READ FROM THE TREE (every `case 'import_…'` /
 * `case 'bulk_import_…'` block in the two editor APIs that reads $_FILES), so a new
 * import without the check fails here.
 *
 * IHYMNS_TEST_API1 / IHYMNS_TEST_API2 point at broken copies for the mutation proof.
 * Mutations made, seen red, restored: (a) put `> 5 * 1024 * 1024` back in one v1 case;
 * (b) remove the discarded-upload check from api2 import_zip; (c) move importUploadProblem()
 * below the .json sniff in import_file; (d) drop 'rtf' from the extension map.
 *
 *   php tests/php/test-import-limits.php
 */

$repo = dirname(__DIR__, 2);
$web  = $repo . '/appWeb/public_html';
$pass = 0; $fail = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $pass, $fail;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
function code(string $src): string
{
    $out = '';
    foreach (token_get_all($src) as $t) {
        if (is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) { $out .= ' '; continue; }
        $out .= is_array($t) ? $t[1] : $t;
    }
    return $out;
}

$_SERVER['SCRIPT_FILENAME'] = 'test';
require_once $web . '/includes/song_importers.php';
require_once $web . '/includes/propresenter7_zip.php';
$MB = 1024 * 1024;

echo "1. the limits\n";
chk('ProPresenter bundle, playlist and ZIP are 100 MB', importMaxBytes('probundle') === 100 * $MB && importMaxBytes('proplaylist') === 100 * $MB && importMaxBytes('zip') === 100 * $MB);
chk('a bundle limit never exceeds what the bundle reader accepts', importMaxBytes('probundle') <= PP7_ZIP_MAX_INPUT_BYTES);
chk('EasyWorship is 64 MB', importMaxBytes('easyworship') === 64 * $MB);
chk('the iHymns file keeps its measured cap', importMaxBytes('ihymns') === _BULK_IMPORT_IHYMNS_MAX_BYTES);
foreach (['auto', 'videopsalm', 'openlp', 'opensong', 'xmlauto', 'pro6', 'pro7', 'proauto', 'proclaim', 'freeshow', 'chordpro', 'pptx', ''] as $f) {
    chk("'{$f}' is 25 MB", importMaxBytes($f) === 25 * $MB);
}
$p = importUploadProblem('proclaim', 25 * $MB + 1);
chk('one byte over is refused with 413 and says the limit', $p !== null && $p['status'] === 413 && str_contains($p['error'], '25 MB'));
chk('a small file passes', importUploadProblem('proclaim', 1000) === null);

echo "2. PHP's own limits\n";
chk('ini sizes are read', phpIniSizeBytes('128M') === 128 * $MB && phpIniSizeBytes('2G') === 2048 * $MB && phpIniSizeBytes('512K') === 512 * 1024 && phpIniSizeBytes('-1') === 0 && phpIniSizeBytes('') === 0 && phpIniSizeBytes('0') === 0);
$srv = ['REQUEST_METHOD' => 'POST', 'CONTENT_LENGTH' => '999999'];
chk('a POST with a length and nothing in it was thrown away by PHP', phpDiscardedOversizedPost($srv, [], []));
chk('a normal upload is not', !phpDiscardedOversizedPost($srv, ['format' => 'auto'], []) && !phpDiscardedOversizedPost($srv, [], ['file' => []]));
chk('an empty POST is not', !phpDiscardedOversizedPost(['REQUEST_METHOD' => 'POST'], [], []));

/* The real effective limit and a host that will not give more memory need their own ini settings. */
$run = static function (array $ini, string $php) use ($web): string {
    $cmd = escapeshellarg(PHP_BINARY);
    foreach ($ini as $k => $v) { $cmd .= ' -d ' . escapeshellarg("$k=$v"); }
    $boot = "\$_SERVER['SCRIPT_FILENAME']='t'; require " . var_export($web . '/includes/song_importers.php', true) . '; ';
    return trim((string)shell_exec($cmd . ' -r ' . escapeshellarg($boot . $php) . ' 2>&1'));
};
chk('the effective limit is the smaller of ours and PHP\'s',
    $run(['upload_max_filesize' => '8M', 'post_max_size' => '12M'], 'echo importEffectiveMaxBytes("probundle");') === (string)(8 * $MB));
chk('...and ours when PHP allows more',
    $run(['upload_max_filesize' => '500M', 'post_max_size' => '500M'], 'echo importEffectiveMaxBytes("probundle");') === (string)(100 * $MB));
chk('memory is raised for this request when the host allows it',
    $run(['memory_limit' => '64M'], 'echo importUploadProblem("proclaim", 20*1048576) === null && phpMemoryLimitBytes() > 64*1048576 ? "ok" : "no";') === 'ok');
chk('a host that will not give more memory gets a 413 that says so',
    str_contains($run(['memory_limit' => '64M', 'disable_functions' => 'ini_set'], '$p = importUploadProblem("proclaim", 20*1048576); echo $p["status"] . " " . $p["error"];'), '413 This server does not have enough memory'));

echo "3. every import handler in the tree uses them\n";
$apis = [
    'api.php'  => getenv('IHYMNS_TEST_API1') ?: ($web . '/manage/editor/api.php'),
    'api2.php' => getenv('IHYMNS_TEST_API2') ?: ($web . '/manage/editor/api2.php'),
];
$handlers = 0;
foreach ($apis as $name => $path) {
    $src = code((string)file_get_contents($path));
    preg_match_all("/\n    case '([a-z0-9_]+)':/", $src, $m, PREG_OFFSET_CAPTURE);
    $cases = $m[1];
    for ($i = 0; $i < count($cases); $i++) {
        [$action, $at] = $cases[$i];
        if (!preg_match('/^(bulk_)?import_/', $action)) { continue; }
        $body = substr($src, $at, (isset($cases[$i + 1]) ? $cases[$i + 1][1] : strlen($src)) - $at);
        if (!str_contains($body, '$_FILES[')) { continue; }
        $handlers++;
        chk("$name $action checks size and memory through importUploadProblem()", str_contains($body, 'importUploadProblem('));
        chk("$name $action says when PHP threw the upload away", str_contains($body, 'phpDiscardedOversizedPost('));
        chk("$name $action has no size limit of its own", !preg_match('/\*\s*1024\s*\*\s*1024/', $body));
        $check = strpos($body, 'importUploadProblem(');
        $read  = strpos($body, 'file_get_contents(');
        chk("$name $action checks before it reads the file", $read === false || ($check !== false && $check < $read));
    }
}
chk('the scan found the handlers (13 or more)', $handlers >= 13, (string)$handlers);

echo "4. Proclaim .rtf in Song Editor v2\n";
$api2 = code((string)file_get_contents($apis['api2.php']));
chk("auto-detect sends .rtf to the Proclaim reader", (bool)preg_match("/'txt',\s*'rtf'\s*=>\s*'proclaim'/", $api2));
$page = (string)file_get_contents($web . '/manage/editor/import2.php');
chk('the file picker offers .rtf', (bool)preg_match('/accept="[^"]*\.rtf\b/', $page));
chk('the page shows the effective limits', str_contains($page, 'importEffectiveMaxBytes(') && str_contains($page, 'id="imp-limits"'));

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
