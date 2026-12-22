/**
 * iHymns — service run core test (#2305, D-037, plan phase W1a)
 *
 * Runs the REAL module `js/modules/service-run.js` (it has no page in it, so
 * Node can import it directly — no copy of its functions lives here).
 *
 *   node tests/test-service-run-core.js
 */
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';

const here = dirname(fileURLToPath(import.meta.url));
const MOD = join(here, '..', 'appWeb', 'public_html', 'js', 'modules', 'service-run.js');
const { buildRunningOrder, findPlace, describePlace, stepPlace } = await import(pathToFileURL(MOD).href);

let passed = 0, failed = 0;
const failures = [];
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; failures.push(`${label}${detail ? ` — ${detail}` : ''}`); console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

console.log('1 — the running order');
const titles = { 'CP-1': 'Amazing Grace', 'CP-2': 'How Great Thou Art', 'MP-9': 'In Christ Alone' };
const order = buildRunningOrder(['CP-1', 'CP-2', 'MP-9'], titles);
check('one slot per song, in order', order.map(s => s.id).join() === 'CP-1,CP-2,MP-9');
check('titles carried', order[1].title === 'How Great Thou Art');
check('a missing title is null, never "undefined"', buildRunningOrder(['A-1'], {})[0].title === null);
check('bad ids are dropped', buildRunningOrder(['A-1', '', null, 7, 'A-2']).length === 2);
check('not-an-array gives an empty order', buildRunningOrder(null).length === 0);

console.log('\n2 — duplicates: the place is a slot, not a song id');
const dup = buildRunningOrder(['A-1', 'B-2', 'A-1', 'C-3']);
check('copies are numbered', dup[0].copy === 0 && dup[2].copy === 1 && dup[0].copies === 2 && dup[1].copies === 1);
check('with no remembered slot the first copy is found', findPlace(dup, 'A-1') === 0);
check('the remembered second copy is kept', findPlace(dup, 'A-1', 2) === 2);
check('stepping from the second copy goes to the slot after it (C-3), not after the first',
    stepPlace(dup, findPlace(dup, 'A-1', 2), 'next').song.id === 'C-3');
check('stepping back from the second copy goes to B-2',
    stepPlace(dup, 2, 'prev').song.id === 'B-2');
check('position counts slots (3 of 4)', describePlace(dup, 2).position === 3 && describePlace(dup, 2).total === 4);

console.log('\n3 — a remembered slot that no longer fits');
check('slot holds a different song (old song id): first copy of the song on screen',
    findPlace(dup, 'A-1', 1) === 0);
check('slot out of range: first copy', findPlace(dup, 'B-2', 99) === 1);
check('slot not an integer: first copy', findPlace(dup, 'B-2', '1') === 1 && findPlace(dup, 'B-2', 1.5) === 1);
check('a song not in the set is -1', findPlace(dup, 'ZZ-99', 0) === -1);
check('empty order is -1', findPlace([], 'A-1') === -1);
check('bad song id is -1', findPlace(dup, '', 0) === -1 && findPlace(dup, null, 0) === -1);

console.log('\n4 — the ends');
check('first slot has no previous', describePlace(order, 0).prev === null);
check('last slot has no next', describePlace(order, 2).next === null);
check('previous at the start says "start" and moves nothing', stepPlace(order, 0, 'prev').status === 'start');
check('next at the end says "end" and moves nothing', stepPlace(order, 2, 'next').status === 'end');
check('a normal step is "moved" with the slot number', (() => { const r = stepPlace(order, 0, 'next'); return r.status === 'moved' && r.index === 1; })());
check('a bad direction is "none"', stepPlace(order, 0, 'sideways').status === 'none');
check('a bad slot is "none"', stepPlace(order, 7, 'next').status === 'none' && stepPlace([], 0, 'next').status === 'none');
check('one-song set: both ends at once',
    stepPlace(buildRunningOrder(['A-1']), 0, 'next').status === 'end'
    && stepPlace(buildRunningOrder(['A-1']), 0, 'prev').status === 'start');
check('describePlace refuses a bad slot', describePlace(order, -1) === null && describePlace(order, 3) === null);

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) { for (const f of failures) console.error(`  - ${f}`); process.exit(1); }
console.log('\nAll service run core assertions passed.');
