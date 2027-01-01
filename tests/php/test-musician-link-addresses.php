<?php

declare(strict_types=1);

/**
 * tests/php/test-musician-link-addresses.php — musician links are web addresses
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a musician's link must start with http:// or https://. One that does
 * not is never quietly thrown away: the whole save is refused and the person
 * is told which address to correct.
 *
 * USAGE: php tests/php/test-musician-link-addresses.php
 */

$ROOT = dirname(__DIR__, 2) . '/appWeb/public_html';
require_once $ROOT . '/includes/musician_helpers.php';

$passed = 0; $failed = 0;
function ok(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  \xE2\x9C\x85 {$label}\n"; }
    else { $failed++; echo "  \xE2\x9D\x8C {$label}\n"; }
}

/** A stand-in database holding one link type: Id 7, slug "other". */
$db = new class () extends mysqli {
    public function __construct() {}
    #[\ReturnTypeWillChange]
    public function query(string $query, int $result_mode = MYSQLI_STORE_RESULT): mixed
    {
        return new class () {
            private array $rows = [['Id' => 7, 'Slug' => 'other']];
            public function fetch_assoc(): ?array { return array_shift($this->rows); }
            public function close(): void {}
        };
    }
};

/** The refusal message, or '' when the rows were accepted. */
function refusal(mysqli $db, array $urls): string
{
    try {
        normaliseMusicianLinks($db, array_map(static fn($u) => ['type_id' => 7, 'url' => $u], $urls));
        return '';
    } catch (MusicianLinkAddressException $e) {
        return $e->getMessage();
    }
}

$kept = normaliseMusicianLinks($db, [
    ['type_id' => 7, 'url' => ' https://example.org/a '],
    ['type_id' => 7, 'url' => 'HTTP://example.org/b'],
    ['type_id' => 7, 'url' => ''],
]);
ok('http and https addresses are kept, empty rows are left out',
    array_column($kept, 'url') === ['https://example.org/a', 'HTTP://example.org/b']);

foreach (['www.example.org', 'example.org/x', 'ftp://example.org', 'mailto:a@example.org', 'javascript:void(0)', '//example.org', 'https:/example.org'] as $bad) {
    $why = refusal($db, ['https://example.org/ok', $bad]);
    ok("refused and named: {$bad}", str_contains($why, $bad) && str_contains($why, 'Nothing was saved'));
}
ok('an address too long to store is refused', refusal($db, ['https://example.org/' . str_repeat('a', 2048)]) !== '');
$both = refusal($db, ['one.example', 'two.example']);
ok('every refused address is named at once', str_contains($both, 'one.example') && str_contains($both, 'two.example'));

/* The admin page shows that message as it is, and has not written anything yet. */
$page = (string)file_get_contents($ROOT . '/manage/musicians.php');
ok('the admin page shows the refusal message',
    (bool)preg_match('/catch \(MusicianLinkAddressException \$e\)\s*\{[^}]*\$error = \$e->getMessage\(\);/', $page));
ok('the page updates through the shared core', str_contains($page, 'musicianUpdateFromInput($db, $id, $_POST)'));
$core = (string)file_get_contents($ROOT . '/includes/musician_update.php');
$fn = (int)strpos($core, 'function musicianUpdateFromInput(');
$plan = strpos($core, 'musicianPlanLinks($db,', $fn);
$firstWrite = strpos($core, 'musicianWriteColumns($db,', $fn);
ok('the update checks the addresses before its first write',
    $plan !== false && $firstWrite !== false && $plan < $firstWrite
    && str_contains($core, 'normaliseMusicianLinks($db, $posted, $allow)'));

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
