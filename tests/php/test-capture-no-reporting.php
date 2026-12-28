<?php

declare(strict_types=1);

/**
 * iHymns - nothing about screenshots is ever reported to the server (#2418, plan sections 8 and 9)
 * ============================================================================
 *
 * ELI5: the plan promises that the apps notice a screenshot or a recording ON THE DEVICE, show a message, and forget
 * it: "We are not told, and we keep no record of it." This check reads the source tree and fails if any code could
 * break that promise: an API action about screenshots or recordings, or any web, Apple or Android file that both
 * notices a capture and talks to the network.
 *
 * Everything is DERIVED from the tree (rule #34). The self-tests at the end run each check against a deliberately
 * broken copy to prove it can fail. Pure source reading.
 */

$repo = dirname(__DIR__, 2);
$fail = 0;
function ck(string $label, bool $cond, string $detail = ''): void
{
    global $fail;
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
    if (!$cond) { $fail++; }
}

/** Source files under the given roots with the given extensions: relative path => source with comments dropped. */
function sources(string $repo, array $roots, array $exts): array
{
    $out = [];
    foreach ($roots as $root) {
        if (is_file($repo . '/' . $root)) {
            /* a single named file (the real service worker is a .js.php file, not a folder) */
            $src = (string)file_get_contents($repo . '/' . $root);
            $src = preg_replace('~/\*.*?\*/~s', '', $src);
            $out[$root] = (string)preg_replace('~(?<![:\'"])//[^\n]*~', '', (string)$src);
            continue;
        }
        if (!is_dir($repo . '/' . $root)) { continue; }
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/' . $root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            $p = $f->getPathname();
            if (!$f->isFile() || !in_array(strtolower(pathinfo($p, PATHINFO_EXTENSION)), $exts, true)) { continue; }
            if (preg_match('~/(vendor|lib|node_modules|\.build|build|DerivedData|private_html|dev-docs)/~', $p) === 1) { continue; }
            $src = (string)file_get_contents($p);
            $src = preg_replace('~/\*.*?\*/~s', '', $src);
            $src = preg_replace('~(?<![:\'"])//[^\n]*~', '', (string)$src);
            $out[substr($p, strlen($repo) + 1)] = (string)$src;
        }
    }
    return $out;
}

/** Words that mean "the device noticed a capture". */
const NOTICES = '/userDidTakeScreenshot|sceneCaptureState|isCaptured|UIScreen\.capturedDidChange|screenCapture|FLAG_SECURE|ScreenCaptureCallback|registerScreenCaptureCallback|preventsCapture|contentCaptureProtected|isSceneCaptured|screenshot[_ ]?(taken|detected)|didTakeScreenshot/i';
/** Words that mean "this file talks to the network or to analytics". */
/** A name (an API action, a log name) that is about reporting a capture. Wide on purpose: in either word order, any of the capture words. */
const CAPTURE_NAME = '/(screen_?shot|screen_?capture|screen_?record|capture(?:d)?_?(?:taken|event|report|log|detected|started|stopped|notice)|(?:report|log|track|notify|send)_?(?:screen_?shot|screen_?capture|capture|recording)|recording_?(?:started|stopped|event|report|log|detected|taken)|(?:screen_?shot|capture|recording)_?(?:report|log|event|taken|detected|started|stopped))/i';
const TALKS = '/\bfetch\s*\(|apiFetch|sendBeacon|XMLHttpRequest|URLSession|\bEndpoint\b|APIClient|\banalytics\b|Analytics\.|OkHttp|Retrofit|HttpURLConnection|\.track\(|logEvent\(/';

$web = sources($repo, ['appWeb/public_html/js', 'appWeb/public_html/service-worker.js.php'], ['js', 'mjs']);
$app = sources($repo, ['appApple', 'appAndroid'], ['swift', 'kt', 'java']);

echo "1. no API action is about reporting a capture\n";
$api = (string)file_get_contents($repo . '/appWeb/public_html/api.php');
preg_match_all('/^        case \'([a-z_0-9]+)\':/m', $api, $m);
$bad = array_values(array_filter($m[1], static fn($n) => preg_match(CAPTURE_NAME, $n) === 1));
ck('api.php has no action whose name is about a screenshot or recording being taken', count($m[1]) > 200 && $bad === [], implode(', ', $bad));
$yaml = (string)file_get_contents($repo . '/appWeb/public_html/api-docs.yaml');
preg_match_all('/^  \/api\.php\?action=([a-z_0-9]+):/m', $yaml, $ym);
$yamlBad = array_values(array_filter($ym[1], static fn($n) => preg_match(CAPTURE_NAME, $n) === 1));
ck('the API description has none either', count($ym[1]) > 100 && $yamlBad === [], implode(', ', $yamlBad));

echo "1b. the scan really looks at the code (a floor, so an empty scan cannot pass)\n";
ck('the web scan found the real service worker and plenty of modules', isset($web['appWeb/public_html/service-worker.js.php']) && count($web) >= 40, (string)count($web) . ' web files');
ck('the Apple and Android scan found the app sources', count($app) >= 500, (string)count($app) . ' app files');

echo "2. no file both notices a capture and talks to the network\n";
$offenders = [];
foreach (array_merge($web, $app) as $path => $src) {
    if (preg_match(NOTICES, $src) === 1 && preg_match(TALKS, $src) === 1) { $offenders[] = $path; }
}
sort($offenders);
ck('no web, Apple or Android file combines "a capture was noticed" with a network or analytics call', $offenders === [], implode(', ', $offenders));
$seen = array_keys(array_filter(array_merge($web, $app), static fn($s) => preg_match(NOTICES, $s) === 1));
ck('(info) files that notice a capture today: ' . (count($seen) === 0 ? 'none yet (the apps are built later)' : implode(', ', $seen)), true);

echo "3. no capture notice is written to the activity log or the database\n";
$php = sources($repo, ['appWeb/public_html'], ['php']);
$logging = [];
foreach ($php as $path => $src) {
    if (preg_match_all('/logActivity(?:Error)?\(\s*[\'"]([^\'"]*)[\'"]/i', $src, $lm) > 0) {
        foreach ($lm[1] as $logName) { if (preg_match(CAPTURE_NAME, $logName) === 1) { $logging[] = $path . ' (' . $logName . ')'; } }
    }
}
ck('no PHP file logs an activity named for a screenshot or recording being taken', $logging === [], implode(', ', $logging));

echo "4. self-tests (each check fails on a broken copy)\n";
$fake = 'class X { func f() { NotificationCenter.default.addObserver(forName: UIApplication.userDidTakeScreenshotNotification) { _ in URLSession.shared.data(from: u) } } }';
ck('self-test: a Swift file that notices a screenshot AND uses URLSession is caught', preg_match(NOTICES, $fake) === 1 && preg_match(TALKS, $fake) === 1);
ck('self-test: a web file with sceneCaptureState and fetch( is caught', preg_match(NOTICES, 'if (sceneCaptureState) fetch("/x")') === 1 && preg_match(TALKS, 'if (sceneCaptureState) fetch("/x")') === 1);
foreach (['screenshot_taken', 'report_capture', 'capture_report', 'report_screenshot', 'log_screen_capture', 'recording_started', 'screen_recording_event', 'capture_detected', 'notify_capture'] as $badName) {
    ck("self-test: an action named $badName is caught", preg_match(CAPTURE_NAME, $badName) === 1);
}
foreach (['song_detail', 'app_status', 'admin_capture_exception_set', 'admin_capture_exceptions', 'offline_songs', 'service_session_start'] as $goodName) {
    ck("self-test: the real action $goodName is NOT caught", preg_match(CAPTURE_NAME, $goodName) !== 1);
}
$swFake = ['appWeb/public_html/service-worker.js.php' => 'self.addEventListener("x", () => { if (sceneCaptureState) fetch("/y"); });'];
$swOff = array_keys(array_filter($swFake, static fn($s) => preg_match(NOTICES, $s) === 1 && preg_match(TALKS, $s) === 1));
ck('self-test: a service worker that notices a capture and fetches is caught', $swOff === ['appWeb/public_html/service-worker.js.php']);
ck('self-test: a clean file is not caught', preg_match(NOTICES, 'function render() { return 1; }') !== 1);

echo ($fail === 0 ? "\nPASS: capture no-reporting guard\n" : "\nFAIL: {$fail} check(s) failed\n");
exit($fail === 0 ? 0 : 1);
