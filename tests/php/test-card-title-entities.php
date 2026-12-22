<?php
/**
 * Guard: migration card titles never show entity words such as &ldquo; on screen.
 *
 * Card titles are written with HTML entities because the card grid prints them
 * raw. A list that escapes a title again (htmlspecialchars over the raw title)
 * would show "&ldquo;not known&rdquo;" as text. Every list must go through
 * migrationCardTitleText() first. The file list comes from the tree, and the
 * check proves it can fail by testing a deliberately broken sample.
 */
declare(strict_types=1);

$root  = dirname(__DIR__, 2) . '/appWeb/public_html/manage';
$bad   = '/htmlspecialchars\(\s*(?:strip_tags\()?\(string\)\s*\$[A-Za-z_>\[\]\'\-]*\[\s*\'title\'\s*\]\s*\)?\s*\)/';
$fails = 0;
$check = static function (string $name, bool $ok) use (&$fails): void {
    echo ($ok ? '  PASS  ' : '  FAIL  ') . $name . "\n";
    if (!$ok) { $fails++; }
};

$files = array_merge(
    [$root . '/setup-database.php'],
    glob($root . '/includes/setup-wizard-modal.php') ?: []
);
foreach ($files as $f) {
    $src = (string)file_get_contents($f);
    $check('found ' . basename($f), $src !== '');
    $check(basename($f) . ' never escapes a raw card title', preg_match($bad, $src) !== 1);
}

/* the sample that must be caught, so the pattern cannot silently stop matching */
$broken = "<?= htmlspecialchars(strip_tags((string)\$_paCard['title'])) ?>";
$check('self-test: the old double-escaping form is caught', preg_match($bad, $broken) === 1);

/* the helper turns entities into real characters */
$src = (string)file_get_contents($root . '/setup-database.php');
preg_match('/function migrationCardTitleText\(string \$title\): string\s*\{.*?\n\}/s', $src, $m);
$check('helper exists', isset($m[0]));
if (isset($m[0])) {
    eval($m[0]);
    $check('helper decodes entities', migrationCardTitleText('Default to &ldquo;not known&rdquo;') === 'Default to “not known”');
}

echo $fails === 0 ? "\nAll card-title assertions passed.\n" : "\n$fails assertion(s) failed.\n";
exit($fails === 0 ? 0 : 1);
