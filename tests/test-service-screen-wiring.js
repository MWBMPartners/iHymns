/**
 * iHymns — the church service screen page is wired the safe way (#2423, items 1 and 2)
 *
 * ELI5: reads manage/service-projection.php and manage/service-lead.php and checks, from the text of the real files, the
 * promises no behaviour test can reach: the words and the borrowed licence cookie are stopped when the page tears down or
 * is hidden; the "extras" switch comes from the server and is never typed as true; the set-list controls and the words
 * are only on when that switch is; the church's licence number is not in the page's venue list and is asked for only when
 * the words start; and a failed words fetch distinguishes 404/410 (a "no") from everything else (try again).
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
const page = strip(fs.readFileSync(path.join(root, 'manage', 'service-projection.php'), 'utf8'));
const lead = strip(fs.readFileSync(path.join(root, 'manage', 'service-lead.php'), 'utf8'));

/** The body of `function name(...) { ... }` by brace matching (a name found in the tree, not a typed line number). */
function body(src, name) {
    const i = src.indexOf('function ' + name + '(');
    if (i < 0) { return ''; }
    const open = src.indexOf('{', src.indexOf(')', i));
    let depth = 0;
    for (let j = open; j < src.length; j++) {
        if (src[j] === '{') { depth++; } else if (src[j] === '}') { depth--; if (depth === 0) { return src.slice(open, j + 1); } }
    }
    return '';
}

// 1. the extras switch is the server's answer, never typed
ok(/const EXTRAS = <\?= json_encode\(\$extrasOn\) \?>;/.test(page), 'EXTRAS comes from the server switch');
ok(!/const EXTRAS = (true|1)\b/.test(page), 'EXTRAS is never typed as true');
ok(/\$extrasOn = churchServiceExtrasEnabledHere\(\);/.test(page), '$extrasOn is the per-site switch');
// 2. the set-list controls follow the switch on both pages
ok(/runEnabled: EXTRAS\b/.test(page), 'the screen page turns the set-list controls on only with the switch');
ok(/runEnabled: <\?= json_encode\(churchServiceExtrasEnabledHere\(\)\) \?>/.test(lead), 'the lead page turns them on only with the switch');
ok(!/runEnabled: (true|1)\b/.test(page) && !/runEnabled: (true|1)\b/.test(lead), 'neither page types runEnabled true');
// 3. words and the borrowed cookie are stopped by the page's own teardown and when the page is hidden
const stop = body(page, 'stopWords');
ok(/screenFeed\.stop\(\)/.test(stop) && /restoreCookie\(\)/.test(stop) && /screenWords\.destroy\(\)/.test(stop), 'stopWords stops the feed, gives the cookie back and removes the words');
const tear = body(page, 'teardown');
ok(/\bstopWords\(\)/.test(tear), 'the page teardown calls stopWords()');
ok(/addEventListener\('pagehide'[\s\S]{0,80}stopWords\(\)/.test(page), 'leaving the page calls stopWords()');
ok(/recoverBorrowedPresenceCookie\(\)/.test(page), 'a borrow never given back is undone on load');
ok(/addEventListener\('pageshow'[\s\S]{0,200}startWords\(\)/.test(page), 'returning from the back-forward cache starts the words again');
// 4. the church's licence number: not in the page's venue list, asked for only when the words start
ok(!/CcliNumber/.test(page), 'the page does not carry the church licence number in its venue list');
const start = body(page, 'startWords');
ok(/service_code_current[\s\S]{0,200}licence=1/.test(start), 'the licence number is asked for when the words start');
ok(!/licence=1/.test(page.replace(start, '')), 'and nowhere else');
// 5. a failed words fetch: only 404/410 is a "no"; the rest is tried again
ok(/status === 404 \|\| r\.status === 410\) \{ return null; \}/.test(start), 'a 404/410 is the clear "no"');
ok(/throw new Error/.test(start) && !/\.catch\(function \(\) \{ return null; \}\)/.test(start), 'any other failure is thrown (so the screen retries), not turned into "no"');
// 5b. review round 2: a 200 with an unreadable body or no song is thrown (retry); the licence question never holds up the words
ok(/!r\.parsed \|\| !r\.data \|\| !r\.data\.song\) \{ throw new Error/.test(start) && /r\.json\(\)\.then\(function \(data\) \{ return \{ status: r\.status, data: data, parsed: true/.test(page), 'an unreadable or song-less 200 is thrown so the screen retries');
ok(/feed\.start\(\);\s*askLicence\(false\)/.test(start) && !/\.then\(function \(\) \{ if \(screenFeed === feed\) \{ feed\.start\(\)/.test(start), 'the feed starts at once; the licence is asked in the background');
ok(/setTimeout\(give, 5000\)/.test(start) && /askLicence\(true\)/.test(start), 'the licence ask has a 5 second limit and one later retry');
// 6. the words module is only loaded when the switch is on
ok(/if \(EXTRAS\) \{\s*const mods = await Promise\.all/.test(page), 'the words modules are loaded only with the switch on');
// 7. a lost pass says so and the Words button starts it again
ok(/onEnded: function \(\) \{[\s\S]{0,300}Press Words to start them again/.test(start), 'a feed that ends says so in plain words');
ok(/showMode === 'words' && !screenFeed && session\) \{ startWords\(\)/.test(page), 'the Words button starts it again when nothing is running');
console.log(failed ? failed + ' FAILED' : 'service screen wiring: all passed');
process.exit(failed ? 1 : 0);
