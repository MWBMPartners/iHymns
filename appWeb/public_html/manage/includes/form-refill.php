<?php

declare(strict_types=1);

/**
 * iHymns — put what was typed back after the server refuses a save (#2579)
 *
 * Copyright (c) 2027 MWBM Partners Ltd.
 *
 * ELI5: if a save is refused ("that web address is taken"), the page used to
 * come back without what you had typed. This sends the typed values back so
 * js/modules/form-refill.js can put them into the form, with the message beside
 * it.
 *
 * DETAILED: one data block per page, only on a refused POST. Passwords, keys,
 * tokens and the CSRF token are never sent back (files cannot be: the browser
 * will not refill a file box). The JSON is HEX-escaped, so nothing typed can
 * end the <script> element. Forms are matched on their hidden fields, so no
 * page needs its own refill code.
 */

/** Field names that are never echoed back into a page. */
const ADMIN_FORM_REFILL_SECRET = '/csrf|passw|passphrase|secret|token|api_?key|private_?key/i';

/**
 * Flatten $_POST to the [name, value] pairs a browser would send.
 *
 * @return array<int,array{0:string,1:string}>
 */
function adminFormRefillPairs(array $post, string $prefix = ''): array
{
    $out = [];
    $list = $prefix !== '' && array_is_list($post);
    foreach ($post as $key => $value) {
        $name = $prefix === '' ? (string)$key : $prefix . '[' . ($list && !is_array($value) ? '' : $key) . ']';
        if (preg_match(ADMIN_FORM_REFILL_SECRET, $name)) { continue; }
        if (is_array($value)) {
            array_push($out, ...adminFormRefillPairs($value, $name));
        } else {
            $out[] = [$name, (string)$value];
        }
    }
    return $out;
}

/** The markup to print near the end of the page; '' when there is nothing to put back. */
function adminFormRefill(string $error, array $post): string
{
    if ($error === '' || !isset($post['action'])) { return ''; }
    $json = json_encode(
        ['error' => $error, 'fields' => adminFormRefillPairs($post)],
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE
    );
    $module = dirname(__DIR__, 2) . '/js/modules/form-refill.js';
    return '<script type="application/json" id="ihymns-form-refill">' . $json . '</script>' . "\n"
         . '<script type="module" src="/js/modules/form-refill.js?v=' . (int)@filemtime($module) . '"></script>' . "\n";
}
