<?php

declare(strict_types=1);

/**
 * test-pp7-album-validate.php — the server's check of a church's Album default (#2486)
 *
 * ELI5: the server refuses a church default with an unknown part or anything
 * too long, and agrees with the browser about what is allowed.
 */

$repo = dirname(__DIR__, 2);
require_once $repo . '/appWeb/public_html/includes/org_export_defaults.php';

$fail = 0;
function t(string $name, bool $ok): void { global $fail; echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n"; if (!$ok) { $fail++; } }
$ok = static fn(array $parts): bool => orgExportDefaultsCheckPp7Album(['on' => true, 'parts' => $parts]) !== null;

echo "1. limits and refusals\n";
t('a good row is kept as sent', orgExportDefaultsCheckPp7Album(['on' => true, 'parts' => [['k' => 'song.number', 'before' => '#']]])
    === ['on' => true, 'parts' => [['k' => 'song.number', 'before' => '#']]]);
t('off is allowed', orgExportDefaultsCheckPp7Album(['on' => false]) === ['on' => false]);
t('12 parts yes, 13 no', $ok(array_fill(0, 12, ['k' => 'song.id'])) && !$ok(array_fill(0, 13, ['k' => 'song.id'])));
t('no parts is refused', !$ok([]));
t('punctuation of 12 characters yes, 13 no', $ok([['k' => 'song.id', 'join' => str_repeat('é', 12)]]) && !$ok([['k' => 'song.id', 'join' => str_repeat('é', 13)]]));
t('fixed text of 60 yes, 61 no', $ok([['k' => 'text', 'v' => str_repeat('a', 60)]]) && !$ok([['k' => 'text', 'v' => str_repeat('a', 61)]]));
t('a text part needs words', !$ok([['k' => 'text']]) && !$ok([['k' => 'text', 'v' => '']]));
t('only a text part may carry words', !$ok([['k' => 'song.id', 'v' => 'x']]));
t('an unknown tag is refused', !$ok([['k' => 'song.password']]));
t('an unknown key is refused', !$ok([['k' => 'song.id', 'html' => 'x']]));
foreach (["a\nb", "a\tb", "a\0b", "a\u{85}b", "a\u{2028}b", "\xff"] as $i => $bad) {
    t('control characters and bad text refused #' . $i, !$ok([['k' => 'text', 'v' => $bad]]) && !$ok([['k' => 'song.id', 'after' => $bad]]));
}
t('wrong types are refused', !$ok(['song.id']) && !$ok([['k' => 1]]) && !$ok([['k' => 'song.id', 'join' => 3]])
    && orgExportDefaultsCheckPp7Album('x') === null && orgExportDefaultsCheckPp7Album(['on' => 1]) === null);
t('over 4096 bytes is refused', !$ok(array_fill(0, 12, ['k' => 'text', 'v' => str_repeat('€', 60), 'join' => str_repeat('€', 12),
    'before' => str_repeat('€', 12), 'after' => str_repeat('€', 12)])));

echo "2. the browser agrees\n";
$js = (string)file_get_contents($repo . '/appWeb/public_html/manage/editor/pp7-album-text.js');
preg_match_all("/\\btag\\('([a-z]+\\.[A-Za-z]+)'/", $js, $m);
t('the same tags, in the same order', $m[1] === ORG_EXPORT_PP7_TAGS);
foreach (ORG_EXPORT_PP7_LIMITS as $name => $value) {
    t("the same '{$name}' limit", (bool)preg_match('/\b' . $name . ':\s*' . $value . '\b/', $js));
}
$node = 'require(process.argv[1]); process.stdout.write(JSON.stringify(globalThis.iHymnsPP7Album.STYLES))';
$styles = json_decode((string)shell_exec('node -e ' . escapeshellarg($node) . ' '
    . escapeshellarg($repo . '/appWeb/public_html/manage/editor/pp7-album-text.js')), true);
t('the browser styles were read (needs node)', is_array($styles) && count($styles) > 0);
foreach ((array)$styles as $style) {
    t('the server accepts the style ' . $style['key'], $ok($style['parts']));
}

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
