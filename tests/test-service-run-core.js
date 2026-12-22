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
const { buildRunningOrder, findPlace, describePlace, stepPlace, reconcilePlace, describeOrderChange, msUntilLocalMidnight } = await import(pathToFileURL(MOD).href);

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

console.log('\n5 — the order changed while someone is on a song (W1b, D-038 Q1)');
const T = { A: 'Alpha', B: 'Bravo', C: 'Charlie', D: 'Delta', X: 'Xray' };
const o = (ids) => buildRunningOrder(ids, T);
{
    const old = o(['A', 'B', 'C']);
    check('nothing changed: same slot', reconcilePlace(old, 1, o(['A', 'B', 'C'])).status === 'same');
    const removed = reconcilePlace(old, 1, o(['A', 'C']));
    check('the song on screen was removed: no slot is guessed', removed.status === 'removed' && removed.index === -1);
    check('...and the person is told it was taken out', describeOrderChange(old, 1, o(['A', 'C']), -1).kind === 'removed');
    const moved = reconcilePlace(old, 1, o(['B', 'A', 'C']));
    check('the song moved: the person follows it', moved.status === 'moved' && moved.index === 0);
    check('a song added before theirs shifts their slot', reconcilePlace(old, 1, o(['X', 'A', 'B', 'C'])).index === 2);
    check('the song after theirs changed: told "Next is now Charlie"',
        (() => { const c = describeOrderChange(old, 0, o(['A', 'C', 'B']), 0); return c.kind === 'next' && c.title === 'Charlie'; })());
    check('nothing after theirs changed: no toast', describeOrderChange(old, 0, o(['A', 'B', 'X']), 0) === null);
    check('they became the last song: told so', describeOrderChange(old, 1, o(['A', 'B']), 1).kind === 'last');
    check('the id is used when a title is unknown', describeOrderChange(o(['A', 'B']), 0, buildRunningOrder(['A', 'Q-9']), 0).title === 'Q-9');
    check('a bad place is "unknown"', reconcilePlace(old, 9, o(['A'])).status === 'unknown' && reconcilePlace(null, 0, []).status === 'unknown');
}
console.log('\n6 — duplicated songs keep their COPY through a change (rule #51)');
{
    const old = o(['A', 'B', 'A', 'C']);              /* on the SECOND A (slot 2) */
    const ins = reconcilePlace(old, 2, o(['X', 'A', 'B', 'A', 'C']));
    check('a song added in front: still the second copy (slot 3), not the first', ins.index === 3);
    const swap = reconcilePlace(old, 2, o(['A', 'A', 'B', 'C']));
    check('copies re-ordered: second copy follows (slot 1)', swap.index === 1);
    const lostFirst = reconcilePlace(old, 2, o(['B', 'A', 'C']));
    check('the FIRST copy was deleted: the remaining A is theirs (slot 1)', lostFirst.index === 1 && lostFirst.status === 'moved');
    const lostSecond = reconcilePlace(old, 2, o(['A', 'B', 'C']));
    check('their copy was deleted (one A left): the nearest A, never silently a neighbour', lostSecond.index === 0);
    const wasFirst = reconcilePlace(old, 0, o(['B', 'A', 'C', 'A']));
    check('the first copy moved later: it is still the first copy (slot 1)', wasFirst.index === 1);
}
console.log('\n7 — the end of the local day');
{
    const ms = msUntilLocalMidnight(new Date(2026, 11, 22, 23, 0, 0));
    check('23:00 is an hour from midnight', ms === 3600000);
    check('never zero or negative', msUntilLocalMidnight(new Date(2026, 11, 22, 23, 59, 59, 999)) >= 1000);
}

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) { for (const f of failures) console.error(`  - ${f}`); process.exit(1); }
console.log('\nAll service run core assertions passed.');
