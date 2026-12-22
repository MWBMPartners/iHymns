<?php

declare(strict_types=1);

/**
 * test-time-display-sites.php — admin pages print stored times through the shared helper (#2290, D-026)
 * ====================================================================================================
 * ELI5: every admin page that shows a stored moment in time must go through ihymnsTimeHtml() or
 * ihymnsTimeHtmlEpoch() so the viewer sees it in their own time zone. A raw echo of a timestamp
 * column shows UTC with no zone label and can be misread by a long way.
 *
 * How it works (nothing is typed here by hand except the two rules below):
 *   1. INSTANT NAMES come from appWeb/.sql/schema.sql: every TIMESTAMP / DATETIME column, in its
 *      PascalCase, camelCase and snake_case forms, plus every `... AS alias` a manage page gives one.
 *   2. DATE NAMES come from the same schema: every plain DATE column (a calendar day, never an instant).
 *   3. The scan walks every .php under appWeb/public_html/manage/ and finds each line that reads an
 *      instant name (`['Name']`, `["Name"]`, `->Name`) AND writes output on that line (`<?=`, `echo`,
 *      `print`, `htmlspecialchars(`) or calls date()/gmdate() for display. Such a line must also call
 *      ihymnsTimeHtml / ihymnsTimeHtmlEpoch. `data-sort-value="…"` attributes are sort keys, not
 *      displayed text, and are removed before the test.
 *   4. A line may be exempt only through the ALLOW list below, and each exemption says why.
 *   5. Reverse rule (DATE): a DATE column must never be passed to the time helpers, because
 *      converting a calendar day would shift it by a day.
 *   6. Every manage page that calls a time helper must require includes/time_display.php.
 *
 * LIMIT (stated, not hidden): the scan is line-based. A timestamp copied into a variable on one line
 * and printed on a later line is not followed. Review those by hand; the guard covers the usual shapes.
 *
 * MUTATIONS RUN (each made this file fail, then restored):
 *   M1 deleted-songs.php: put back `htmlspecialchars((string)($row['DeletedAt'] ?? ''))`  -> rule 3 red
 *   M2 webhooks.php: pass the DATE column BirthDate into ihymnsTimeHtml on one line        -> rule 5 red
 *   M3 revisions.php: drop the time_display.php require                                      -> rule 6 red
 *   (see the report for the exact run results)
 *
 * Usage: php tests/php/test-time-display-sites.php
 */

$root    = dirname(__DIR__, 2);
$public  = $root . '/appWeb/public_html';
$manage  = $public . '/manage';
$schema  = $root . '/appWeb/.sql/schema.sql';

$failed = 0;
function ok(string $label, bool $cond, string $detail = ''): void
{
    global $failed;
    echo ($cond ? '  PASS ' : '  FAIL ') . $label . "\n";
    if (!$cond) {
        $failed++;
        if ($detail !== '') {
            echo '       ' . $detail . "\n";
        }
    }
}

/* ---------- 1. Names, derived from the schema ---------- */

$sql = is_file($schema) ? (string)file_get_contents($schema) : '';
ok('schema.sql is readable', $sql !== '', $schema);

/** PascalCase → snake_case (LastLoginAt → last_login_at). */
function snakeName(string $name): string
{
    return strtolower((string)preg_replace('/(?<!^)([A-Z])/', '_$1', $name));
}

$instantCols = [];
$dateCols    = [];
if (preg_match_all('/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+(TIMESTAMP|DATETIME)\b/mi', $sql, $m)) {
    $instantCols = array_values(array_unique($m[1]));
}
if (preg_match_all('/^\s*`?([A-Za-z_][A-Za-z0-9_]*)`?\s+DATE\b/mi', $sql, $m)) {
    $dateCols = array_values(array_unique($m[1]));
}
ok('schema yields instant columns', count($instantCols) >= 40, 'found ' . count($instantCols));
ok('schema yields DATE columns', count($dateCols) >= 3, 'found ' . count($dateCols));

// Every spelling a page might read the column under.
$instantNames = [];
foreach ($instantCols as $c) {
    $instantNames[strtolower($c)] = true;
    $instantNames[strtolower(lcfirst($c))] = true;
    $instantNames[strtolower(snakeName($c))] = true;
}

// Aliases given to an instant column in manage pages (`t.ExpiresAt AS expires_at`).
$manageFiles = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($manage, FilesystemIterator::SKIP_DOTS));
foreach ($it as $fileInfo) {
    if ($fileInfo->isFile() && $fileInfo->getExtension() === 'php') {
        $manageFiles[] = $fileInfo->getPathname();
    }
}
sort($manageFiles);
ok('manage tree has PHP files', count($manageFiles) >= 30, 'found ' . count($manageFiles));

$instantAlt = implode('|', array_map(static fn(string $c): string => preg_quote($c, '/'), $instantCols));
foreach ($manageFiles as $file) {
    $src = (string)file_get_contents($file);
    if (preg_match_all('/\b(' . $instantAlt . ')\s+AS\s+([A-Za-z_][A-Za-z0-9_]*)/i', $src, $am)) {
        foreach ($am[2] as $alias) {
            $instantNames[strtolower($alias)] = true;
        }
    }
}

// Read-access regex: $row['Name'], $row["Name"], ['Name'] inside a longer expression, or ->Name.
$instantRegex = '/(\[\s*[\'"](' . implode('|', array_map(
    static fn(string $n): string => preg_quote($n, '/'),
    array_keys($instantNames)
)) . ')[\'"]\s*\])|(->\s*(' . implode('|', array_map(
    static fn(string $n): string => preg_quote($n, '/'),
    array_keys($instantNames)
)) . ')\b)/i';

$dateAlt = implode('|', array_map(static fn(string $c): string => preg_quote($c, '/'), $dateCols));

/* ---------- 2. Allow list: each exemption names the reason ---------- */

$allow = [
    // Truthiness only: the line prints the words "Confirmed" / "Ticked, not confirmed", never the time.
    ['public-domain-review.php', "PdConfirmedAt'] ?", 'truthiness test; prints a word, not the time'],
    // A type="date" input value: a calendar day for a licence end date, not a moment in time.
    ['organisations.php', "substr((string)(\$l['ExpiresAt'] ?? ''), 0, 10)", 'calendar date in a type="date" input'],
    ['my-organisations.php', "substr((string)(\$l['ExpiresAt'] ?? ''), 0, 10)", 'calendar date in a type="date" input'],
    // Plain-text forensics dump (a download, not HTML). Its UTC stamp is by design (D-026: downloads stay UTC).
    ['setup-database.php', 'generated " . date(', 'plain-text forensics file, not HTML; downloads stay UTC (D-026)'],
];

function allowedLine(string $rel, string $line, array $allow): ?string
{
    foreach ($allow as [$file, $needle, $reason]) {
        if (str_ends_with($rel, $file) && str_contains($line, $needle)) {
            return $reason;
        }
    }
    return null;
}

/* ---------- 3. Scan ---------- */

$outputMarker = '/<\?=|\becho\b|\bprint\b|htmlspecialchars\s*\(/';
$dateFn       = '/\b(date|gmdate|strtotime)\s*\(/';
$helperCall   = '/\bihymnsTime(Html|HtmlEpoch)\s*\(/';

$rawViolations   = [];
$dateViolations  = [];
$missingRequire  = [];
$helperSitesSeen = 0;
$instantLinesSeen = 0;

foreach ($manageFiles as $file) {
    $rel   = substr($file, strlen($public) + 1);
    $lines = file($file, FILE_IGNORE_NEW_LINES) ?: [];
    $usesHelper = false;

    foreach ($lines as $i => $raw) {
        // Sort keys are not displayed text.
        $line = (string)preg_replace('/\sdata-sort-value="[^"]*"/', '', $raw);
        $num  = $i + 1;

        if (preg_match($helperCall, $line) === 1) {
            $usesHelper = true;
            $helperSitesSeen++;
            // Rule 5: a calendar date must never reach the time helpers.
            if ($dateAlt !== '' && preg_match('/ihymnsTime\w*\s*\([^;]*\b(' . $dateAlt . ')\b/', $line) === 1) {
                $dateViolations[] = "$rel:$num";
            }
        }

        // Rule 3: a stored instant printed on this line without the helper.
        $readsInstant = preg_match($instantRegex, $line) === 1;
        $printsDate   = preg_match($dateFn, $line) === 1 && preg_match($outputMarker, $line) === 1;
        if ($readsInstant) {
            $instantLinesSeen++;
        }
        if (($readsInstant && preg_match($outputMarker, $line) === 1) || ($printsDate)) {
            if (preg_match($helperCall, $line) === 1) {
                continue;
            }
            if (allowedLine($rel, $line, $allow) !== null) {
                continue;
            }
            $rawViolations[] = "$rel:$num: " . trim($raw);
        }
    }

    if ($usesHelper && !str_contains((string)file_get_contents($file), 'time_display.php')) {
        $missingRequire[] = $rel;
    }
}

ok('scan saw instant reads on manage pages', $instantLinesSeen > 20, 'saw ' . $instantLinesSeen);
ok('scan saw time-helper call sites', $helperSitesSeen >= 20, 'saw ' . $helperSitesSeen);
ok('rule 3: no stored instant or date() is printed raw on a manage page',
    $rawViolations === [], implode("\n       ", $rawViolations));
ok('rule 5: no DATE column is passed to the time helpers',
    $dateViolations === [], implode("\n       ", $dateViolations));
ok('rule 6: every manage page that calls a time helper requires time_display.php',
    $missingRequire === [], implode("\n       ", $missingRequire));

echo "\n" . ($failed === 0 ? 'TEST RESULT: PASS' : "TEST RESULT: FAIL ($failed)") . "\n";
exit($failed === 0 ? 0 : 1);
