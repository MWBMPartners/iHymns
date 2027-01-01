<?php

declare(strict_types=1);

/**
 * tests/php/test-inline-handler-values.php — values reach buttons and scripts safely
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: a name with an apostrophe (O'Brien) must not break a button. So a
 * server value is never written into the code of an on…= attribute. It goes in
 * a data- attribute (or is JSON-encoded) and the code reads it from there.
 *
 * Detail: the browser decodes HTML entities in an attribute BEFORE it reads the
 * attribute as JavaScript, so htmlspecialchars() inside a quoted string there
 * is not enough. Every file under appWeb/public_html is read from the tree:
 *   1. a PHP value inside an on…= attribute must be JSON, a number or a fixed word;
 *   2. a PHP string that opens an on…= attribute and then joins a value is refused;
 *   3. the same for handlers built as strings in JavaScript;
 *   4. a PHP value inside a <script> must be JSON, a number, a fixed word or one
 *      of the server's own settings (version stamps, asset paths, the nonce);
 *   5. each users.php button finds every data- value its handler reads;
 *   6. on…= names are matched in any letter case, and with no quotes round them;
 *   7. a javascript: link is never built with a value in it.
 *
 * It cannot see: a handler or javascript: link assembled from pieces that do
 * not contain those words, markup printed by a helper in another file, or an
 * address taken from a record and used in href (a javascript: address stored in
 * the database). tests/test-safe-html-building.js covers HTML built in scripts.
 * https://developer.mozilla.org/docs/Learn_web_development/Howto/Solve_HTML_problems/Use_data_attributes
 *
 * USAGE: php tests/php/test-inline-handler-values.php
 */

$ROOT    = dirname(__DIR__, 2);
$DOCROOT = $ROOT . '/appWeb/public_html';

$passed = 0; $failed = 0;
function ok(string $label, bool $cond): void
{
    global $passed, $failed;
    if ($cond) { $passed++; echo "  \xE2\x9C\x85 {$label}\n"; }
    else { $failed++; echo "  \xE2\x9D\x8C {$label}\n"; }
}

/** The page's HTML with each PHP block swapped for a marker, plus the blocks. */
function ihvSplit(string $src): array
{
    $html = ''; $blocks = []; $current = null;
    foreach (token_get_all($src) as $tok) {
        $id   = is_array($tok) ? $tok[0] : null;
        $text = is_array($tok) ? $tok[1] : $tok;
        if ($id === T_INLINE_HTML) { $html .= $text; continue; }
        if ($id === T_OPEN_TAG || $id === T_OPEN_TAG_WITH_ECHO) { $current = $text; continue; }
        $current .= $text;
        if ($id === T_CLOSE_TAG) {
            $html .= "\x01" . count($blocks) . "\x01";
            $blocks[] = $current;
            $current = null;
        }
    }
    if ($current !== null) { $html .= "\x01" . count($blocks) . "\x01"; $blocks[] = $current; }
    return [$html, $blocks];
}

/** The expression a short echo prints, or null for a block that is not one. */
function ihvEcho(string $block): ?string
{
    if (!preg_match('/^<\?(?:=|php\s+echo\b)\s*(.*?)\s*;?\s*(?:\?>\s*)?$/s', $block, $m)) { return null; }
    return $m[1];
}

/** True for a value that cannot end a piece of JavaScript early. */
function ihvFixedValue(string $expr): bool
{
    return (bool)preg_match('/^\(int\)\s*\$?[\w\[\]\'>\-]+(?:\[[^\]]*\])*$/', $expr)
        || (bool)preg_match('/^[^?]+\?\s*("[^"]*"|\'[^\']*\')\s*:\s*("[^"]*"|\'[^\']*\')$/s', $expr);
}

/** May $expr sit inside an on…= attribute? $before is the attribute text ahead of it. */
function ihvSafeInHandler(string $expr, string $before, string $quote, string $src): bool
{
    if (ihvFixedValue($expr)) { return true; }
    if (preg_match('/[\'"`]$/', $before)) { return false; }      /* JSON brings its own quotes */
    $hex = str_contains($expr, 'JSON_HEX_APOS') && str_contains($expr, 'JSON_HEX_QUOT')
        && str_contains($expr, 'JSON_HEX_TAG') && str_contains($expr, 'JSON_HEX_AMP');
    if (str_starts_with($expr, 'json_encode(')) { return $hex; }
    if (preg_match('/^htmlspecialchars\(\s*\(string\)\s*(\$\w*Json)\b/', $expr, $m)) {
        return (bool)preg_match('/' . preg_quote($m[1], '/') . '\s*=\s*json_encode\(/', $src);
    }
    return false;
}

/** May $expr sit inside a <script>? */
function ihvSafeInScript(string $expr, string $src): bool
{
    if (preg_match('/^(\$\w*Json)$/', $expr, $m)) {
        return (bool)preg_match('/' . preg_quote($m[1], '/') . '\s*=\s*json_encode\(/', $src);
    }
    return ihvFixedValue($expr)
        || str_starts_with($expr, 'filemtime(')                 /* a file's time stamp: a number */
        || str_starts_with($expr, 'json_encode(')
        || (bool)preg_match('/^(?:htmlspecialchars\(\s*)?\$(?:\w*(?:Ver|Version)\b|libs\[|swagger\[|cspNonce\b)/', $expr)
        || (bool)preg_match('/^[A-Z][A-Z0-9_]*$/', $expr);
}

/** Problems in one PHP file, as short descriptions. */
function ihvCheckPhp(string $src): array
{
    $bad = [];
    [$html, $blocks] = ihvSplit($src);
    preg_match_all('/(?<![\w.$\-])on[a-z]+\s*=\s*(["\'])((?:(?!\1).)*)\1/si', $html, $attrs, PREG_SET_ORDER);
    /* No quotes: the value ends at the first space, so nothing printed there is safe but a number. */
    $markup = (string)preg_replace('/(<script\b[^>]*>).*?(<\/script>)/si', '$1$2', $html);
    preg_match_all('/<[a-z][^<>]*?\son[a-z]+\s*=(?!\s*["\'])\s*([^\s>]*)/si', $markup, $bare);
    foreach ($bare[1] as $value) {
        preg_match_all('/\x01(\d+)\x01/', $value, $marks);
        foreach ($marks[1] as $n) {
            $block = $blocks[(int)$n];
            $expr  = ihvEcho($block);
            if ($expr === null && !preg_match('/\b(echo|print)\b/', $block)) { continue; }
            if ($expr === null || !str_starts_with($expr, '(int)')) { $bad[] = 'value in an unquoted handler: ' . ($expr ?? trim($block)); }
        }
    }
    preg_match_all('/\shref\s*=\s*(["\'])\s*javascript:(?:(?!\1)[^\x01])*\x01(\d+)\x01/i', $markup, $links);
    foreach ($links[2] as $n) { $bad[] = 'value inside a javascript: link: ' . trim($blocks[(int)$n]); }
    foreach ($attrs as [$whole, $quote, $value]) {
        preg_match_all('/\x01(\d+)\x01/', $value, $marks, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        foreach ($marks as $mark) {
            $block = $blocks[(int)$mark[1][0]];
            $expr  = ihvEcho($block);
            if ($expr === null) {
                if (preg_match('/\b(echo|print)\b/', $block)) { $bad[] = 'unchecked output in a handler: ' . trim($block); }
                continue;
            }
            if (!ihvSafeInHandler($expr, substr($value, 0, $mark[0][1]), $quote, $src)) {
                $bad[] = 'value inside a handler: ' . $expr;
            }
        }
    }
    preg_match_all('/<script\b[^>]*>(.*?)<\/script>/s', $html, $scripts);
    foreach ($scripts[1] as $body) {
        preg_match_all('/\x01(\d+)\x01/', $body, $marks);
        foreach ($marks[1] as $n) {
            $expr = ihvEcho($blocks[(int)$n]);
            if ($expr !== null && !ihvSafeInScript($expr, $src)) { $bad[] = 'value inside a script: ' . $expr; }
        }
        $bad = array_merge($bad, ihvCheckJs($body));
    }
    /* A PHP string that opens a handler and leaves it open is about to join a value on. */
    $tokens = array_values(array_filter(token_get_all($src),
        static fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $tok) {
        if (!is_array($tok) || ($tok[0] !== T_CONSTANT_ENCAPSED_STRING && $tok[0] !== T_ENCAPSED_AND_WHITESPACE)) { continue; }
        $text = $tok[0] === T_CONSTANT_ENCAPSED_STRING ? substr($tok[1], 1, -1) : $tok[1];
        $text = str_replace(['\\"', "\\'"], ['"', "'"], $text);
        if (preg_match('/[\s<]on[a-z]+=(?:"[^"]*|\'[^\']*)$/i', $text)) {
            $bad[] = 'a PHP string joins a value into a handler: ' . trim($text);
        }
        /* "javascript:…" then a joined or interpolated value. */
        $next = $tokens[$i + 1] ?? null;
        $joined = $tok[0] === T_CONSTANT_ENCAPSED_STRING
            ? $next === '.'
            : is_array($next) && in_array($next[0], [T_VARIABLE, T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true);
        if ($joined && preg_match('/^\s*(?:[^"\']*href\s*=\s*["\'])?javascript:/i', $text)) {
            $bad[] = 'a javascript: link built from a value: ' . trim($text);
        }
    }
    return $bad;
}

/** Problems in JavaScript that builds handlers as strings. */
function ihvCheckJs(string $src): array
{
    $bad = [];
    preg_match_all('/[\s<\'"`]on[a-z]+=\\\\?(["\'])([^\n]*)/i', $src, $found, PREG_SET_ORDER);
    foreach ($found as [$whole, $quote, $rest]) {
        /* The attribute ends at the first matching quote that is not escaped. */
        $value = preg_split('/(?<!\\\\)' . $quote . '/', $rest)[0];
        if (str_contains($value, '${') || preg_match('/\\\\?[\'"]\s*\+/', $value)) {
            $bad[] = 'a handler built from a value: ' . trim($whole);
        }
    }
    /* Unquoted, in a string that builds markup: <a onclick=f(' + x + ')>. */
    if (preg_match('/<[a-z][^<>\n]*\son[a-z]+=(?:\$\{|[^"\'\s>\\\\]*[\'"`]\s*\+)/i', $src)) { $bad[] = 'an unquoted handler built from a value'; }
    if (preg_match('/[\'"`]\s*javascript:(?:[^\'"`\n]*\$\{|[^\'"`\n]*[\'"`]\s*\+)/i', $src)) { $bad[] = 'a javascript: link built from a value'; }
    if (preg_match('/setAttribute\(\s*[\'"]on[a-z]+/i', $src)) { $bad[] = 'setAttribute() of a handler'; }
    return $bad;
}

echo "\n(1) the check can fail:\n";
ok('a quoted value in a handler is found',
    ihvCheckPhp('<button onclick="f(\'<?= htmlspecialchars($name, ENT_QUOTES) ?>\')">') !== []);
ok('a quoted value in a single-quoted handler is found',
    ihvCheckPhp('<button onclick=\'f("<?= htmlspecialchars($name) ?>")\'>') !== []);
ok('a value added by a PHP string is found',
    ihvCheckPhp('<?php $h = \'<a onclick="f(\\\'\' . $name . \'\\\')">\';') !== []);
ok('a value in a script is found', ihvCheckPhp('<script>var n = \'<?= htmlspecialchars($name) ?>\';</script>') !== []);
ok('a handler built in a template is found', ihvCheckJs('el.innerHTML = `<a onclick="f(\'${name}\')">`;') !== []);
ok('a handler built by joining is found', ihvCheckJs("h = '<a onclick=\"f(\\'' + name + '\\')\">';") !== []);
ok('a handler in capital letters is found',
    ihvCheckPhp('<button onClick="f(\'<?= htmlspecialchars($name) ?>\')">') !== []
    && ihvCheckPhp('<button ONCLICK=\'f("<?= $name ?>")\'>') !== []);
ok('an unquoted handler value is found', ihvCheckPhp('<button onclick=f(<?= htmlspecialchars($name) ?>)>') !== []);
ok('an unquoted number is accepted', ihvCheckPhp('<button onclick=f(<?= (int)$id ?>)>') === []);
ok('an unquoted handler built in a script is found',
    ihvCheckJs("h = '<a onclick=f(' + name + ')>';") !== [] && ihvCheckJs('h = `<a onclick=${name}>`;') !== []);
ok('a handler in capitals built in a script is found', ihvCheckJs('h = `<a onClick="f(\'${name}\')">`;') !== []);
ok('a javascript: link with a printed value is found', ihvCheckPhp('<a href="javascript:f(<?= (int)$id ?>)">') !== []);
ok('a javascript: link with a quoted printed value is found',
    ihvCheckPhp('<a href="javascript:f(\'<?= htmlspecialchars($name) ?>\')">') !== []);
ok('a javascript: link joined in PHP is found',
    ihvCheckPhp('<?php $u = \'javascript:f(\' . $name . \')\';') !== []
    && ihvCheckPhp('<?php $u = "javascript:f($name)";') !== []);
ok('a javascript: link joined in a script is found',
    ihvCheckJs("a.href = 'javascript:f(' + name + ')';") !== [] && ihvCheckJs('a.href = `javascript:f(${name})`;') !== []);
ok('naming the scheme in order to refuse it is accepted',
    ihvCheckPhp('<?php $no = [\'javascript:\', \'data:\'];') === [] && ihvCheckJs("if (u.startsWith('javascript:')) { return; }") === []);
ok('data- values are accepted',
    ihvCheckPhp('<button data-n="<?= htmlspecialchars($name) ?>" onclick="f(this.dataset.n)">') === []);

echo "\n(2) every page and script:\n";
$files = 0; $problems = [];
$walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($DOCROOT, FilesystemIterator::SKIP_DOTS));
foreach ($walk as $file) {
    $path = $file->getPathname();
    $ext  = $file->getExtension();
    if (($ext !== 'php' && $ext !== 'js') || str_contains($path, '/vendor/') || str_ends_with($path, '.min.js')) { continue; }
    $files++;
    $src = (string)file_get_contents($path);
    foreach ($ext === 'php' ? ihvCheckPhp($src) : ihvCheckJs($src) as $why) {
        $problems[] = substr($path, strlen($ROOT) + 1) . ': ' . $why;
    }
}
/* The old song editor (removed on newer branches) names this fixed, server-built tag inside a script comment. */
$problems = array_values(array_diff($problems, ['appWeb/public_html/manage/editor/index.php: value inside a script: ihymns_bootstrap_js_script()']));
foreach ($problems as $p) { echo "     {$p}\n"; }
ok("no server value inside a handler or script ({$files} files)", $files > 300 && $problems === []);

echo "\n(3) the buttons on the Users page:\n";
$users = (string)file_get_contents($DOCROOT . '/manage/users.php');
[$html, $blocks] = ihvSplit($users);
preg_match_all('/<button\b[^>]*>/s', $html, $buttons);
$handled = 0; $missing = [];
foreach ($buttons[0] as $button) {
    if (!preg_match('/\sonclick="(open\w+Modal)\(([^"]*)\)"/', $button, $m)) { continue; }
    $handled++;
    preg_match_all('/this\.dataset\.(\w+)/', $m[2], $keys);
    foreach ($keys[1] as $key) {
        $attr = 'data-' . strtolower((string)preg_replace('/[A-Z]/', '-$0', $key));
        if (!preg_match('/\s' . $attr . '="/', $button)) { $missing[] = "{$m[1]} reads {$attr}"; }
    }
}
foreach ($missing as $why) { echo "     {$why}\n"; }
ok("each of the {$handled} buttons carries every value it reads", $handled >= 5 && $missing === []);

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);
