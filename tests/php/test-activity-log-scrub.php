<?php

/**
 * iHymns — Activity Log query-string secret redaction guard (#1492)
 *
 * Exercises includes/activity_log.php::activityLogScrubQuery() — the pure
 * function that blanks credential-bearing query parameters before the raw
 * request query string is written to tblActivityLog.Details.query by
 * installRequestActivityLogger(). Without it, GET endpoints that carry a
 * secret in the query (live_follow_poll/join → code + token; service_poll →
 * presenceToken) persist that secret into the Activity Log on every request
 * (CWE-532). Asserts the load-bearing properties so a regression re-opens the
 * leak at CI time:
 *
 *   - credential-like params (token/code/presenceToken/state/secret/password/
 *     key/auth/signature/otp/nonce) have their VALUE replaced with [redacted]
 *   - the parameter NAME is preserved (the row stays forensically useful)
 *   - benign params (action/since/id/page/q) pass through UNCHANGED
 *   - matching is case-insensitive
 *   - a value containing '=' (base64 padding) is fully redacted
 *   - a bare flag (no '=') and an empty value are left as-is (nothing to leak)
 *   - duplicate params are each handled
 *   - the two real-world poll query strings redact correctly
 *
 *   php tests/php/test-activity-log-scrub.php
 *
 * Exit status 0 = clean, 1 = at least one failure.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/appWeb/public_html/includes/activity_log.php';

$failures = 0;
$passed = 0;

function _alsAssert(bool $cond, string $label): void
{
    global $failures, $passed;
    if ($cond) {
        $passed++;
        echo "PASS: $label\n";
    } else {
        $failures++;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

function _alsEq(string $got, string $want, string $label): void
{
    _alsAssert($got === $want, $label . ($got === $want ? '' : "\n      got:  {$got}\n      want: {$want}"));
}

/* ---- 1. The two real-world leak vectors -------------------------------- */
_alsEq(
    activityLogScrubQuery('action=service_poll&presenceToken=Zx9K7realTOKENvalue43chars0000000000000000&since=41'),
    'action=service_poll&presenceToken=[redacted]&since=41',
    'service_poll: presenceToken redacted, action+since preserved'
);
_alsEq(
    activityLogScrubQuery('action=live_follow_poll&code=ABC123&token=deadbeefcafe&since=5'),
    'action=live_follow_poll&code=[redacted]&token=[redacted]&since=5',
    'live_follow_poll: BOTH code and token redacted, action+since preserved'
);
_alsEq(
    activityLogScrubQuery('action=live_follow_join&code=WXYZ99'),
    'action=live_follow_join&code=[redacted]',
    'live_follow_join: session code redacted'
);

/* ---- 2. Credential vocabulary (name-based) ----------------------------- */
foreach (['token', 'code', 'presenceToken', 'state', 'secret', 'password', 'passwd',
          'apiKey', 'api_key', 'csrf_token', 'signature', 'otp', 'nonce', 'authToken'] as $k) {
    _alsEq(
        activityLogScrubQuery("page=1&{$k}=SECRETVALUE&limit=2"),
        "page=1&{$k}=[redacted]&limit=2",
        "redacts credential param '{$k}'"
    );
}

/* ---- 3. Case-insensitive --------------------------------------------- */
_alsEq(activityLogScrubQuery('Token=X'),        'Token=[redacted]',        'case-insensitive: Token');
_alsEq(activityLogScrubQuery('CODE=X'),         'CODE=[redacted]',         'case-insensitive: CODE');
_alsEq(activityLogScrubQuery('PresenceToken=X'), 'PresenceToken=[redacted]', 'case-insensitive: PresenceToken');

/* ---- 4. Only an allow-list of harmless parameters is kept (#2401) ------ */
_alsEq(
    activityLogScrubQuery('action=songs_index&since=41&id=1008&page=2'),
    'action=songs_index&since=41&id=1008&page=2',
    'harmless parameters (action/since/id/page) pass through unchanged'
);
/* The real search request the site makes (api.php case 'search'): the typed words must go,
   the rest of the line stays useful for fault-finding. */
_alsEq(
    activityLogScrubQuery('page=search&q=amazing%20grace&songbook=MP&limit=50&offset=0'),
    'page=search&q=[removed]&songbook=MP&limit=50&offset=0',
    'typed search words (q) are removed, songbook/limit/offset kept'
);
_alsEq(activityLogScrubQuery('q=Amazing+Grace'), 'q=[removed]', 'a plain typed search is removed');
_alsEq(activityLogScrubQuery('query=how+great+thou+art&term=x&search=y&text=z&name=Pat'),
    'query=[removed]&term=[removed]&search=[removed]&text=[removed]&name=[removed]',
    'every other free-text parameter name is removed, not just q');
_alsEq(activityLogScrubQuery('id=pat@example.org'), 'id=[removed]', 'an email-like value is removed even under an allowed name');
_alsEq(activityLogScrubQuery('id=01632960123'), 'id=[removed]', 'a long number (phone-like) is removed even under an allowed name');
_alsEq(activityLogScrubQuery('id=has%20space'), 'id=[removed]', 'a value with spaces or encoded characters is removed under an allowed name');
_alsEq(activityLogScrubQuery('id=' . str_repeat('a', 80)), 'id=[removed]', 'an over-long value is removed under an allowed name');
_alsEq(activityLogScrubQuery('amazing'), '[removed]', 'a bare word (could be a typed search) is removed');
_alsEq(activityLogScrubQuery('q='), 'q=', 'an empty value holds nothing, left as is');
$noWords = activityLogScrubQuery('page=search&q=secret+hymn+words&name=Pat+Smith&id=a@b.co');
_alsAssert(!preg_match('/secret|hymn|words|Smith|a@b/i', $noWords), 'none of the typed words survive anywhere in the output');

/* ---- 5. Structural edge cases ---------------------------------------- */
_alsEq(activityLogScrubQuery(''), '', 'empty query -> empty');
_alsEq(activityLogScrubQuery('token='), 'token=', 'empty value not rewritten to [redacted] (nothing to leak)');
_alsEq(
    activityLogScrubQuery('state=eyJhbGciOiJ9.payload=='),
    'state=[redacted]',
    'value containing "=" (base64 padding) fully redacted'
);
_alsEq(
    activityLogScrubQuery('token=aaa&page=1&token=bbb'),
    'token=[redacted]&page=1&token=[redacted]',
    'duplicate credential params each redacted'
);
_alsEq(
    activityLogScrubQuery('&&token=x&&'),
    '&&token=[redacted]&&',
    'empty segments preserved, credential still redacted'
);

/* ---- 5b. Referrer: no query, fragment or login details ---------------- */
_alsEq(activityLogScrubReferrer('https://example.org/search?q=amazing+grace#top'), 'https://example.org/search', 'referrer query and fragment dropped');
_alsEq(activityLogScrubReferrer('https://user:pw@example.org/a/b?x=1'), 'https://example.org/a/b', 'referrer login details dropped');
_alsEq(activityLogScrubReferrer('https://ihymns.app/'), 'https://ihymns.app/', 'a plain referrer is unchanged');
_alsEq(activityLogScrubReferrer(''), '', 'empty referrer stays empty');
_alsEq(activityLogScrubReferrer('not a url ?q=hello'), '', 'a referrer that is not a web address is dropped');

/* ---- 6. The secret VALUE never survives anywhere in the output -------- */
$leaky = 'presenceToken=SUPERSECRET_DO_NOT_LEAK_0123456789&code=SESSIONCODE99';
$scrubbed = activityLogScrubQuery($leaky);
_alsAssert(strpos($scrubbed, 'SUPERSECRET_DO_NOT_LEAK') === false, 'the raw presence token does not appear in output');
_alsAssert(strpos($scrubbed, 'SESSIONCODE99') === false, 'the raw session code does not appear in output');

/* ----------------------------------------------------------------------- */
echo "\n";
/* #2497 — the shared set-list page carries the edit link's secret as id=, and action/page/number values that are
   not the right shape are not kept. */
_alsEq(activityLogScrubQuery('page=setlist-shared&id=shortsecret'), 'page=setlist-shared&id=[removed]', 'page=setlist-shared: the id is removed');
_alsEq(activityLogScrubQuery('id=abc123&page=setlist%2Dshared'), 'id=[removed]&page=[removed]', 'an encoded page name still marks a set-list call');
_alsEq(activityLogScrubQuery('page=song&id=CP-0001'), 'page=song&id=CP-0001', 'an ordinary page keeps its id');
_alsEq(activityLogScrubQuery('action=Hello&page=Pat.Smith'), 'action=[removed]&page=[removed]', 'action/page must be a plain lower-case word');
_alsEq(activityLogScrubQuery('limit=50&offset=0&number=12'), 'limit=50&offset=0&number=12', 'digits are kept');
_alsEq(activityLogScrubQuery('limit=abc&offset=-1&number=twelve'), 'limit=[removed]&offset=[removed]&number=[removed]', 'anything but digits is removed');
_alsEq(activityLogScrubQuery('since=41&x=1'), 'since=41&x=[removed]', 'since: a number');
_alsEq(activityLogScrubQuery('since=2026-12-31T10:00:00Z'), 'since=2026-12-31T10:00:00Z', 'since: a date');
_alsEq(activityLogScrubQuery('since=yesterday'), 'since=[removed]', 'since: a word is removed');

/* #2497 — the action kept in EntityId is only ever a short plain word. */
$_SERVER['SCRIPT_FILENAME'] = '/x/songbooks.php';
foreach ([[['action' => 'create'], [], 'manage', 'songbooks:create'], [[], ['action' => 'save'], 'api', 'save'],
          [['page' => 'home'], [], 'api', 'page:home'], [['action' => 'Secret Words'], [], 'api', 'other'],
          [['action' => "x\n"], [], 'api', 'other'], [[], [], 'api', '']] as [$get, $post, $source, $want]) {
    $_GET = $get; $_POST = $post;
    _alsEq(activityLogRequestAction($source), $want, "action of " . json_encode([$get, $post]) . " for $source");
}
$_GET = $_POST = [];

echo "activity-log-scrub: {$passed} passed, {$failures} failed\n";
exit($failures > 0 ? 1 : 0);
