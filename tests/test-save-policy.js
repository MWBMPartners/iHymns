/**
 * tests/test-save-policy.js — the browser reader for the editor save policy (#2287)
 *
 * ELI5: the admin footer leaves a small JSON note saying whether auto-save is on.
 * This checks the reader gives the SAFE answer (off, 15 s) for a missing, empty,
 * broken or silly note, and clamps the wait to 10..120 seconds.
 *
 * Mutation-proven: make the fallback autoSave true; remove the clamp; read
 * `data.autoSave` truthily instead of `=== true` (each makes a case below fail).
 *
 *   node tests/test-save-policy.js
 */
import { readSavePolicy } from '../appWeb/public_html/js/modules/save-policy.js';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};
const docWith = (text) => ({ getElementById: (id) => (id === 'ihymns-save-policy' && text !== null ? { textContent: text } : null) });
const SAFE = { autoSave: false, delayMs: 15000, userId: 0 };

eq('missing element -> safe default', readSavePolicy(docWith(null)), SAFE);
eq('empty text -> safe default', readSavePolicy(docWith('')), SAFE);
eq('garbage text -> safe default', readSavePolicy(docWith('{nope')), SAFE);
eq('JSON null -> safe default', readSavePolicy(docWith('null')), SAFE);
eq('JSON array is not a policy -> off', readSavePolicy(docWith('[]')).autoSave, false);
eq('on, 30 s, user 7', readSavePolicy(docWith('{"autoSave":true,"delaySeconds":30,"userId":7}')), { autoSave: true, delayMs: 30000, userId: 7 });
eq('"true" as a string is not on', readSavePolicy(docWith('{"autoSave":"true","delaySeconds":30}')).autoSave, false);
eq('1 is not on', readSavePolicy(docWith('{"autoSave":1}')).autoSave, false);
eq('wait below 10 clamps to 10 s', readSavePolicy(docWith('{"autoSave":true,"delaySeconds":0}')).delayMs, 10000);
eq('wait above 120 clamps to 120 s', readSavePolicy(docWith('{"autoSave":true,"delaySeconds":9999}')).delayMs, 120000);
eq('non-numeric wait -> 15 s', readSavePolicy(docWith('{"autoSave":true,"delaySeconds":"x"}')).delayMs, 15000);
eq('missing wait -> 15 s', readSavePolicy(docWith('{"autoSave":true}')).delayMs, 15000);
eq('bad userId -> 0', readSavePolicy(docWith('{"userId":-3}')).userId, 0);
eq('a getElementById that throws -> safe default', readSavePolicy({ getElementById() { throw new Error('x'); } }), SAFE);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
