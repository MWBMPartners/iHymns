/**
 * tests/test-lyrics-review-state.js — the Proposed corrections page's decisions (#1766 step 5b)
 *
 * Mutation-proven: pair sections by place instead of id; leave out removed sections.
 *
 *   node tests/test-lyrics-review-state.js
 */
import { lineRows, sectionRows, dropLines, whyNot, queueMessage } from '../appWeb/public_html/js/modules/lyrics-review-state.js';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};
const marks = (rows) => rows.map((r) => [r.left, r.right, r.mark]);

eq('one new line does not mark every line after it', marks(lineRows(['a', 'b', 'c'], ['a', 'new', 'b', 'c'])),
    [['a', 'a', ''], [null, 'new', 'Added'], ['b', 'b', ''], ['c', 'c', '']]);
eq('a changed and a removed line', marks(lineRows(['a', 'b', 'c'], ['A'])), [['a', 'A', 'Changed'], ['b', null, 'Removed'], ['c', null, 'Removed']]);

const current = [{ id: 1, type: 'verse', number: 1, lines: ['one'] }, { id: 2, type: 'chorus', number: 0, lines: ['two'] }];
const rows = sectionRows(current, [{ id: 2, type: 'refrain', number: 0, lines: ['two'] }, { type: 'verse', number: 1, lines: ['fresh'] }]);
eq('sections are paired by the section they replace, not by place', rows.map((r) => r.title),
    ['refrain (was chorus)', 'verse 1 (new section)', 'verse 1 (would be removed)']);
eq('a removed section lists what goes', marks(rows[2].lines), [['one', null, 'Removed']]);

eq('what would be lost, in words', dropLines({ chords: 2, namedRunningOrders: 1, odd: 3 }), ['Chords: 2', 'Named running orders: 1', 'odd: 3']);
eq('why I may not approve', [
    whyNot({ mayApprove: true }),
    whyNot({ mayApprove: false, reason: 'own_correction', otherApprovers: 1 }),
    whyNot({ mayApprove: false, reason: 'own_correction', otherApprovers: 0 }),
    whyNot({ mayApprove: false, reason: 'sender_unknown', otherApprovers: 2 }),
], [
    'You may approve it.',
    'You sent this, so another administrator must approve it. 1 other administrator can.',
    'You sent this, so another administrator must approve it. There is no other active administrator at present.',
    'It is not known who sent this, so it cannot be approved. Turn it down and send it again.',
]);
eq('a refusal is chosen by its reason', /sending again/.test(queueMessage({ status: 409, data: { reason: 'song_changed' } })), true);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
