<?php

declare(strict_types=1);

/**
 * iHymns — Find Duplicates grouping without chains (#2441 step 3)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: made-up pairs go in; we check which songs end up in one block, which
 * only share a card, and that the order of the pairs changes nothing.
 *
 * DETAILED: pure, no database. duplicateSongGroups() in
 * includes/duplicate_song_groups.php.
 */

$_SERVER['SCRIPT_FILENAME'] = 'test';
require dirname(__DIR__, 2) . '/appWeb/public_html/includes/duplicate_song_groups.php';

$fail = 0; $pass = 0;
function chk(string $label, bool $cond, string $detail = ''): void
{
    global $fail, $pass;
    if ($cond) { $pass++; } else { $fail++; }
    echo ($cond ? '  PASS  ' : '  FAIL  ') . $label . ($cond || $detail === '' ? '' : " - $detail") . "\n";
}
function p(string $a, string $b, ?string $kind, float $score = 0.9, string $title = ''): array
{
    return ['a' => $a, 'b' => $b, 'kind' => $kind, 'score' => $score, 'title' => $title];
}
/** Each card as "A+B / C"; lists as "card, card". */
function show(array $cards): string
{
    return implode(', ', array_map(static fn(array $card): string =>
        implode(' / ', array_map(static fn(array $block): string => implode('+', $block), $card)), $cards));
}
function all(array $g): string
{
    return 'agree[' . show($g['agree']) . '] check[' . show($g['check']) . '] differ[' . show($g['differ']) . ']';
}
function expect(string $label, array $pairs, array $linked, array $dismissed, string $want): void
{
    $got = all(duplicateSongGroups($pairs, $linked, $dismissed));
    chk($label, $got === $want, $got);
    mt_srand(2441);
    $same = true;
    for ($i = 0; $i < 50; $i++) {
        shuffle($pairs);
        $same = $same && all(duplicateSongGroups($pairs, $linked, $dismissed)) === $got;
    }
    chk("{$label}: 50 shuffles give one result", $same);
}

/* "Morning Light" in five books: three share words, one has other words, one has none. */
$t = 'morning light';
$morning = [
    p('A', 'B', 'agree', 0.95, $t), p('A', 'C', 'agree', 0.95, $t), p('B', 'C', 'agree', 0.95, $t),
    p('A', 'D', 'differ', 0.6, $t), p('B', 'D', 'differ', 0.6, $t), p('C', 'D', 'differ', 0.6, $t),
];
$none = [p('A', 'E', 'check', 0.6, $t), p('B', 'E', 'check', 0.6, $t), p('C', 'E', 'check', 0.6, $t), p('D', 'E', 'check', 0.6, $t)];
expect('Morning Light: the three, then one card with all three lists of words', array_merge($morning, $none), [], [],
    'agree[A+B+C] check[A+B+C / D / E] differ[]');
expect('without the copy with no words, the title is listed as different words', $morning, [], [],
    'agree[A+B+C] check[] differ[A+B+C / D]');

expect('A agrees with B and C, B differs from C: B and C never share a block',
    [p('A', 'B', 'agree', 0.95), p('A', 'C', 'agree', 0.90), p('B', 'C', 'differ', 0.6)], [], [],
    'agree[A+B] check[A+B / C] differ[]');
expect('and when A-C is the stronger pair it is the one joined',
    [p('A', 'B', 'agree', 0.90), p('A', 'C', 'agree', 0.95), p('B', 'C', 'differ', 0.6)], [], [],
    'agree[A+C] check[A+C / B] differ[]');
expect('a dismissed pair is not rejoined through a third song',
    [p('A', 'B', 'agree', 0.95), p('B', 'C', 'agree', 0.90)], [], ['A|C' => true],
    'agree[A+B] check[A+B / C] differ[]');
expect('a dismissed pair is no link at all', [p('A', 'B', 'agree'), p('C', 'D', 'check')], [], ['A|B' => true, 'C|D' => true],
    'agree[] check[] differ[]');
expect('two hymns with one title, each in two books: two blocks', [
    p('A', 'B', 'agree', 0.95, $t), p('C', 'D', 'agree', 0.95, $t),
    p('A', 'C', 'differ', 0.6, $t), p('A', 'D', 'differ', 0.6, $t), p('B', 'C', 'differ', 0.6, $t), p('B', 'D', 'differ', 0.6, $t),
], [], [], 'agree[A+B, C+D] check[] differ[A+B / C+D]');
expect('different words and different titles are not listed', [p('A', 'B', 'differ', 0.6, '')], [], [], 'agree[] check[] differ[]');
expect('a pair with no stored answer is check, never agree', [p('A', 'B', null)], [], [], 'agree[] check[A / B] differ[]');
expect('a pair answered none is not shown', [p('A', 'B', 'none')], [], [], 'agree[] check[] differ[]');
expect('songs already linked are not shown again', [p('A', 'B', 'agree')], [['A', 'B']], [], 'agree[] check[] differ[]');
expect('a linked pair and a third copy that agrees with both are shown as one', [p('B', 'C', 'agree'), p('A', 'C', 'agree')], [['A', 'B']], [],
    'agree[A+B+C] check[] differ[]');
expect('with no answer against one of the linked pair, it is not proven: side by side', [p('B', 'C', 'agree')], [['A', 'B']], [],
    'agree[] check[A+B / C] differ[]');

/* X holds two languages: it agrees with A and with B, which have different words. A shared code (check) or no
   stored answer between A and B must keep them apart all the same. */
$bridge = [p('A', 'X', 'agree', 0.95), p('B', 'X', 'agree', 0.9)];
expect('a bilingual copy does not bridge two texts that share a code', array_merge($bridge, [p('A', 'B', 'check', 1.0)]), [], [],
    'agree[A+X] check[A+X / B] differ[]');
expect('nor two texts with no stored answer', $bridge, [], [], 'agree[A+X] check[A+X / B] differ[]');
expect('two languages and a copy with no words sharing one code: nothing is joined',
    [p('A', 'B', 'check', 1.0), p('A', 'W', 'check', 1.0), p('B', 'W', 'check', 1.0)], [], [], 'agree[] check[A / B / W] differ[]');
expect('even if the copy with no words is said to agree with both', [p('A', 'B', 'check', 1.0), p('A', 'W', 'agree', 0.95), p('B', 'W', 'agree', 0.9)], [], [],
    'agree[A+W] check[A+W / B] differ[]');
expect('a third song that differs from one of a linked pair is kept out', [p('B', 'C', 'agree'), p('A', 'C', 'differ')], [['A', 'B']], [],
    'agree[] check[A+B / C] differ[]');
expect('cards come best first', [p('A', 'B', 'agree', 0.81), p('C', 'D', 'agree', 0.99)], [], [], 'agree[C+D, A+B] check[] differ[]');

echo "\n{$pass} passed, {$fail} failed\n";
exit($fail ? 1 : 0);
