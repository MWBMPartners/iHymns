<?php

declare(strict_types=1);

/**
 * tests/php/test-easyworship-export.php — EasyWorship cuts slides as every
 * other export does (#2569, D-240, D-241)
 *
 * ELI5: PHP builds the EasyWorship file and JavaScript builds the others. Both
 * read the same list of examples, so they cannot drift apart.
 *
 * Usage: php tests/php/test-easyworship-export.php
 */

$repo = dirname(__DIR__, 2);
require $repo . '/appWeb/public_html/includes/easyworship_export.php';

$pass = 0;
$fail = 0;
function ok(bool $cond, string $name): void
{
    global $pass, $fail;
    if ($cond) { $pass++; echo "  PASS  $name\n"; } else { $fail++; echo "  FAIL  $name\n"; }
}

$cases = json_decode((string)file_get_contents($repo . '/tests/fixtures/slide-lines-cases.json'), true, 16, JSON_THROW_ON_ERROR);
ok(count($cases) > 10, 'the shared examples are read');
foreach ($cases as $c) {
    $got = _ewExport_slideRanges($c['lines'], [$c['chords'] ?? null, $c['notes'] ?? null], $c['n'], $c['leftover']);
    ok($got === $c['slides'], $c['name'] . ': ' . json_encode($got));
}

$verse = [['lines' => ['l1', 'l2', 'l3', 'l4', 'l5']]];
$slides = static function (array $components, int $n, string $leftover = 'strict'): array {
    $rtf = _ewExport_buildRtf($components, $n, $leftover);
    preg_match('/\\\\fs40 (.*)\}$/s', $rtf, $m);
    return array_map(static fn(string $s): string => str_replace('\\par ', ' ', $s), explode('\\par\\par ', $m[1]));
};
ok($slides($verse, 4) === ['l1 l2 l3 l4', 'l5'], 'the file: strict');
ok($slides($verse, 4, 'even') === ['l1 l2 l3', 'l4 l5'], 'the file: even');
ok($slides($verse, 4, 'join') === ['l1 l2 l3 l4 l5'], 'the file: join');
ok($slides([['lines' => ['a', '', 'b']]], 0) === ['a  b'], 'whole section keeps the empty line');
ok($slides([['lines' => ['a', '', 'b']]], 4) === ['a', 'b'], 'splitting cuts at it');
ok($slides([['lines' => ['a', '', 'b'], 'notes' => [null, 'n', null]]], 4) === ['a  b'], 'a note keeps it');
ok($slides([['lines' => []], ['lines' => ['a']]], 2) === ['a'], 'a section with no words adds no slide when splitting');

echo "EasyWorship export: $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
