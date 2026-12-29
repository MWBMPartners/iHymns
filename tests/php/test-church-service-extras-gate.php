<?php

declare(strict_types=1);

/**
 * tests/php/test-church-service-extras-gate.php - the per-site switch for the church service extras (#2423, D-135)
 *
 * ELI5: the words-on-the-big-screen and run-from-a-set-list extras must be OFF until an admin ticks a site,
 * must read their answer from ONE place, and the big screen must say it shows the code only (step 0).
 */

$web  = dirname(__DIR__, 2) . '/appWeb/public_html';
$repo = dirname(__DIR__, 2);
$fail = 0;
function chk(string $m, bool $c): void { global $fail; echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fail++; } }

require_once $web . '/includes/church_service_extras_gate.php';
$ok   = static fn(string $csv) => static fn($k, $d) => $csv;
$boom = static function ($k, $d) { throw new RuntimeException('db down'); };

echo "church service extras switch\n";
chk('the key and default are the agreed ones: OFF unless an admin ticks a site',
    CHURCH_SERVICE_EXTRAS_SETTING_KEY === 'church_service_extras_channels' && CHURCH_SERVICE_EXTRAS_DEFAULT === 'none');
chk('no row at all is OFF everywhere',
    churchServiceExtrasEnabledHere(static fn($k, $d) => $d, 'production') === false
    && churchServiceExtrasEnabledHere(static fn($k, $d) => $d, 'alpha') === false);
chk('ticking alpha turns it on for alpha only',
    churchServiceExtrasEnabledHere($ok('alpha'), 'alpha') && !churchServiceExtrasEnabledHere($ok('alpha'), 'beta') && !churchServiceExtrasEnabledHere($ok('alpha'), 'production'));
chk('"none" is off everywhere', !churchServiceExtrasEnabledHere($ok('none'), 'alpha'));
chk('an unreadable switch is OFF, even on production (fails closed)', churchServiceExtrasEnabledHere($boom, 'production') === false);

$holders = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($repo . '/appWeb', FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $rel = substr($f->getPathname(), strlen($repo) + 1);
    if (!$f->isFile() || !preg_match('/\.(php|js|html)$/', $rel) || str_contains($rel, 'private_html/lib/')) { continue; }
    if (preg_match('/[\'"]church_service_extras_channels[\'"]/', (string)@file_get_contents($f->getPathname()))) { $holders[] = $rel; }
}
chk('the quoted key appears in exactly one file under appWeb/ (' . implode(', ', $holders) . ')', $holders === ['appWeb/public_html/includes/church_service_extras_gate.php']);
$gate = (string)file_get_contents($web . '/includes/church_service_extras_gate.php');
chk('it reads through the shared switch with onError=false, never a copy of the channel parse',
    (bool)preg_match('/channelSwitchEnabledHere\(\s*CHURCH_SERVICE_EXTRAS_SETTING_KEY\s*,\s*CHURCH_SERVICE_EXTRAS_DEFAULT\s*,\s*false\s*,/', $gate)
    && !str_contains($gate, 'ihymns_parse_channels_csv('));
$conf = (string)file_get_contents($web . '/manage/configuration.php');
$at = strpos($conf, "\$action === 'save_church_service_extras'");
chk('configuration.php has a save_church_service_extras handler that saves through the constant', $at !== false && str_contains(substr($conf, (int)$at, 3500), 'CHURCH_SERVICE_EXTRAS_SETTING_KEY'));
chk('the handler stores "none" for nothing ticked and only accepts the three real sites',
    (bool)preg_match('/\$csChansOut\s*===\s*\[\]\s*\?\s*[\'"]none[\'"]/', substr($conf, (int)$at, 3500)) && str_contains(substr($conf, (int)$at, 3500), 'in_array($c, $validCsChans, true)'));
chk('the card posts to the same action', str_contains($conf, 'value="save_church_service_extras"'));
chk('the API-coverage guard lists it as web-only', (bool)preg_match('/[\'"]save_church_service_extras[\'"]\s*=>\s*[\'"]web_only:/', (string)file_get_contents($repo . '/tests/php/test-manage-action-api-coverage.php')));

echo "step 0: the big screen says what it shows\n";
$proj = (string)file_get_contents($web . '/manage/service-projection.php');
chk('the set-up card says the screen shows the joining code only and not the words',
    str_contains($proj, 'This screen shows the joining code only. It does not show the words of the songs.'));

echo "review round 2: the licence flag accepts only the exact string 1\n";
$apiSrc = (string)file_get_contents($web . '/api.php');
chk('service_code_current reads &licence= as the exact string 1 (an array like licence[]=1 never reaches a string cast)',
    str_contains($apiSrc, "(\$_GET['licence'] ?? null) === '1'") && !str_contains($apiSrc, "(string)(\$_GET['licence']"));

exit($fail === 0 ? 0 : 1);
