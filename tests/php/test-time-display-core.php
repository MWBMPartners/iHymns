<?php

declare(strict_types=1);

/**
 * test-time-display-core.php — the PHP time helper (#2290, D-026)
 * ===============================================================
 * Calls the real functions in includes/time_display.php and checks the cases
 * D-026 depends on: UTC conversion table, escaping, and that the visible text
 * ALWAYS carries "UTC" (never a time without a zone).
 *
 * MUTATIONS PROVEN (each made this fail, then was restored):
 *   1. ihymnsTimeIsoUtc no longer appending "Z"        -> ISO table red
 *   2. dropping " UTC" from the visible text            -> label check red
 *   3. removing htmlspecialchars on the raw fallback    -> escaping red
 *   4. activity-log.php re-adding a raw gmdate() cell   -> adopter scan red
 */
$root = dirname(__DIR__, 2);
require_once $root . '/appWeb/public_html/includes/time_display.php';

$failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $failed;
    echo ($cond ? '  PASS ' : '  FAIL ') . $label . "\n";
    if (!$cond) { $failed++; if ($detail !== '') { echo '       ' . $detail . "\n"; } }
}

$table = [
    ['2026-12-22 09:00:00',          '2026-12-22T09:00:00Z'],
    ['2026-12-22T09:00:00Z',         '2026-12-22T09:00:00Z'],
    ['2026-12-22 09:00:00.123456',   '2026-12-22T09:00:00.123456Z'],
    ['2026-12-22T09:00:00+02:00',    '2026-12-22T09:00:00+02:00'],
    ['2026-12-22T09:00:00+0200',     '2026-12-22T09:00:00+0200'],
    ['2026-12-22 09:00',             '2026-12-22T09:00Z'],
];
foreach ($table as [$in, $want]) {
    $got = ihymnsTimeIsoUtc($in);
    ok("iso: $in", $got === $want, var_export($got, true));
}
foreach ([null, '', '   ', '0000-00-00 00:00:00', 'yesterday', '2026-13-99 99:99:99x'] as $bad) {
    ok('iso rejects ' . var_export($bad, true), ihymnsTimeIsoUtc($bad) === null);
}

$h = ihymnsTimeHtml('2026-12-22 09:00:00');
ok('html is a <time> with datetime + data-ihymns-time', str_starts_with($h, '<time datetime="2026-12-22T09:00:00Z" data-ihymns-time="readable"'), $h);
ok('visible text carries the UTC label', str_contains($h, '>2026-12-22 09:00 UTC</time>'), $h);
ok('title has full seconds and UTC', str_contains($h, 'title="2026-12-22 09:00:00 UTC"'), $h);
ok('seconds style', str_contains(ihymnsTimeHtml('2026-12-22 09:00:05', 'seconds'), '>2026-12-22 09:00:05 UTC</time>'));
ok('unknown style falls back to readable', str_contains(ihymnsTimeHtml('2026-12-22 09:00:05', 'bogus'), 'data-ihymns-time="readable"'));
foreach (IHYMNS_TIME_STYLES as $style) {
    $out = ihymnsTimeHtml('2026-12-22 09:00:05', $style);
    if ($style !== 'date') {
        ok("style $style always shows a zone label", str_contains($out, ' UTC</time>'), $out);
    }
}
ok('invalid value is escaped, not trusted', ihymnsTimeHtml('<b>x</b>') === '&lt;b&gt;x&lt;/b&gt;');
ok('empty value is an em dash', ihymnsTimeHtml(null) === '&mdash;' && ihymnsTimeHtml('') === '&mdash;');
ok('epoch helper matches', ihymnsTimeHtmlEpoch(1766394000, 'seconds') === ihymnsTimeHtml(gmdate('Y-m-d H:i:s', 1766394000), 'seconds'));
ok('epoch 0 is an em dash', ihymnsTimeHtmlEpoch(0) === '&mdash;');

/* PHP and JS must list the same styles (rule #35). */
$js = (string)file_get_contents($root . '/appWeb/public_html/js/utils/datetime.js');
preg_match("/TIME_STYLES = \[([^\]]*)\]/", $js, $m);
$jsStyles = array_map(static fn ($s) => trim($s, " '"), explode(',', $m[1] ?? ''));
ok('PHP and JS style lists agree', $jsStyles === IHYMNS_TIME_STYLES, json_encode($jsStyles));

/* Adopter: activity log must not render a raw CreatedAt cell any more. */
$log = (string)file_get_contents($root . '/appWeb/public_html/manage/activity-log.php');
ok('activity-log uses the shared helper', str_contains($log, 'ihymnsTimeHtmlEpoch('));
ok('activity-log has no leftover per-page converter', !str_contains($log, 'NS.localiseTimes') && !str_contains($log, 'visitorTz'));

echo $failed === 0 ? "\nAll time-display assertions passed.\n" : "\n$failed assertion(s) failed.\n";
exit($failed === 0 ? 0 : 1);
