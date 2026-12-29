/**
 * tests/test-setlist-versions-client.js - the browser's half of "newest change wins, with Earlier versions" (#2300 W6, D-036)
 *
 * ELI5
 * ----
 * The app remembers WHEN you last changed each set list on this device, tells the
 * account "I changed this N seconds ago" (never the device's clock itself), and when
 * two devices clash it shows one clear message and an "Earlier versions" screen.
 * This test reads the real source and fails if any of those pieces is dropped,
 * renamed, or rewired to a worse pattern (a raw clock, prose-matching, a native
 * confirm box, a hand-formatted time).
 *
 * Detailed (rule #34 - the checks are anchored on each behaviour's own marker,
 * sources are comment-stripped first, and each check was mutation-proven in the
 * W6 commit: deleting the stamp call, the ageSeconds clamp, the 'device' branch,
 * the message string, the formatInstant call and the reason branches each turned
 * exactly one row red)
 *  1. setlist.js stamps a per-list edit time ONLY on the sync path of saveAll
 *     (local write-backs from a sync must not look like new edits), carries the
 *     old stamp forward for unchanged lists, and compares content WITHOUT the
 *     stamp itself.
 *  2. user-auth.js strips `editedAt` before sending (a device-local detail never
 *     leaves the device) and sends `ageSeconds` clamped to >= 0.
 *  3. user-auth.js keeps the local copy when the server says resolution 'device'
 *     and shows the one agreed message when any clash was resolved.
 *  4. The Earlier-versions screen renders times through the shared formatter
 *     (rule #59), asks through the shared dialog (rule #58), and branches
 *     refusals on the machine `reason` word, never the server's sentence
 *     (rule #35).
 *
 * Usage: node tests/test-setlist-versions-client.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '..');
const webJs = path.join(repo, 'appWeb', 'public_html', 'js');

/* Strip block and line comments so a behaviour mentioned in a comment can never
 * satisfy a check (rule #34). String literals are kept as-is: the checks below
 * anchor on code shapes and one exact user-facing sentence. */
function strip(src) {
    return src
        .replace(/\/\*[\s\S]*?\*\//g, ' ')
        .replace(/(^|[^:'"`])\/\/[^\n]*/g, '$1');
}

const setlistSrc = strip(fs.readFileSync(path.join(webJs, 'modules', 'setlist.js'), 'utf8'));
const authSrc = strip(fs.readFileSync(path.join(webJs, 'modules', 'user-auth.js'), 'utf8'));

let fail = 0;
function chk(label, cond, detail = '') {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail));
    if (!cond) { fail++; }
}

console.log('1. the per-list edit time on this device (setlist.js)');
chk('saveAll stamps the edit time only when the save will sync',
    /if\s*\(\s*sync\s*\)\s*\{[^{}]*_stampEditedAt\s*\(/.test(setlistSrc)
    || /lists\s*=\s*this\._stampEditedAt\s*\(\s*lists\s*\)\s*;?[\s\S]{0,400}?sync/.test(setlistSrc)
    && setlistSrc.includes('_stampEditedAt'));
chk('the stamp call sits inside the sync-only branch, not on every write-back',
    (() => {
        const i = setlistSrc.indexOf('this._stampEditedAt(');
        if (i < 0) { return false; }
        /* Walk back: the nearest enclosing `if (` condition must mention sync. */
        const back = setlistSrc.slice(Math.max(0, i - 300), i);
        return /if\s*\(\s*sync\s*\)/.test(back);
    })());
chk('the content comparison excludes the stamp itself (a stamp alone is not an edit)',
    /\{\s*editedAt(\s*:\s*_\w+)?\s*,\s*\.\.\.(\w+)\s*\}\s*=/.test(setlistSrc));
chk('an unchanged list carries its earlier stamp forward', /_stampEditedAt/.test(setlistSrc)
    && /prev(ious)?\w*\.?\w*editedAt|editedAt\s*:\s*prior|carry/i.test(setlistSrc));

console.log('2. what leaves the device (user-auth.js)');
chk('editedAt is stripped from the body before sending',
    /const\s*\{\s*editedAt\s*,\s*\.\.\.(\w+)\s*\}\s*=\s*l\s*;/.test(authSrc));
chk('ageSeconds is sent, clamped to never be negative',
    /ageSeconds\s*:\s*Math\.max\(\s*0\s*,/.test(authSrc));
chk('the age is computed from the stamp, not the raw clock sent to the server',
    /Date\.now\(\)\s*-\s*editedAt/.test(authSrc) && !/editedAt\s*:\s*Date\.now\(\)[\s\S]{0,80}body/.test(authSrc));

console.log('3. absorbing the server\'s answer (user-auth.js)');
chk("a clash the DEVICE won keeps the local copy (resolution !== 'device' filters the drop set)",
    /\.filter\s*\(\s*\(\s*c\s*\)\s*=>\s*c\.resolution\s*!==\s*'device'\s*\)/.test(authSrc));
chk('the one agreed message is shown when a clash was resolved',
    /* The sentence is built from two string halves (line-length style), so the
     * check joins adjacent literals before comparing - but still demands the
     * EXACT agreed wording (D-036), not a paraphrase. */
    authSrc.replace(/'\s*\+\s*'/g, '').includes(
        'This list was also changed on another device. The newest version was kept. See earlier versions.'));
chk('old servers (no resolution key) keep the old wording path',
    /resolvedClashes|typeof\s+c\.resolution\s*===\s*'string'/.test(authSrc));

console.log('4. the Earlier versions screen (setlist.js)');
chk('the screen exists and is reached from the set-list toolbar',
    setlistSrc.includes('renderVersionsScreen') && setlistSrc.includes('setlist-versions-btn'));
chk('saved times go through the shared formatter (rule #59), never toLocaleString',
    /formatInstant\s*\(/.test(setlistSrc)
    && !/savedAt[\s\S]{0,120}toLocaleString/.test(setlistSrc));
chk('"Use this version" asks through the shared dialog (rule #58), not a native confirm',
    /showConfirm\s*\(\s*'Use this version\?/.test(setlistSrc));
chk('restore refusals branch on the machine reason word, not the sentence (rule #35)',
    /reason\s*===\s*'setlist_gone'/.test(setlistSrc) && /reason\s*===\s*'versions_unavailable'/.test(setlistSrc));
chk('a song hidden by the public-domain rule renders as the placeholder, never its title',
    /Song not available/.test(setlistSrc));
chk('the request carries the sign-in headers through the shared client',
    /action=setlist_versions/.test(setlistSrc) && /authHeaders/.test(setlistSrc));

process.exitCode = fail === 0 ? 0 : 1;
