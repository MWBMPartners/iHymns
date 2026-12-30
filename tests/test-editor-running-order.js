#!/usr/bin/env node
/**
 * iHymns — the running order on screen follows its sections (#2489)
 *
 * ELI5: delete or move a section and the numbers on screen move with it, the same
 * way the server moves the stored ones.
 *
 *   node tests/test-editor-running-order.js
 */
import { createStore } from '../appWeb/public_html/manage/editor/v2/store.js';
import { remapRunningOrder, followSections, showServerRunningOrder, dropWaitingRunningOrder, sendWaitingSections } from '../appWeb/public_html/manage/editor/v2/running-order.js';
import { readFileSync } from 'node:fs';
import { createPendingWrites } from '../appWeb/public_html/manage/editor/v2/pending-writes.js';
import { getPendingQueue, queueWrite, setPendingHost } from '../appWeb/public_html/manage/editor/v2/pending-host.js';

let pass = 0; let fail = 0;
const ok = (label, cond) => { if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label); } };

const v1 = { lines: ['a'] }; const c = { lines: ['b'] }; const v2 = { lines: ['c'] }; const empty = { lines: [] };
ok('a deleted section leaves the order and the rest move up', remapRunningOrder('[0,1,2,1]', [v1, c, v2], [v1, v2]) === '[0,1]');
ok('moved sections are followed', remapRunningOrder('[0,1,2,1]', [v1, c, v2], [v2, v1, c]) === '[1,2,0,2]');
ok('a section with no lines has no number', remapRunningOrder('[1,0]', [empty, v1, c], [empty, c, v1]) === '[0,1]');
ok('nothing left means no running order', remapRunningOrder('[1]', [v1, c], [v1]) === null);
ok('no running order stays none', remapRunningOrder(null, [v1], []) === null);

/* A page with a waiting list, so queued changes stay queued. */
setPendingHost({ registerPending: () => {} });
const store = createStore({ song: { ArrangementJson: '[0,1,2]' } });
followSections(store, [v1, c, v2], [v1, v2]);
ok('the screen is renumbered', store.get('song').ArrangementJson === '[0,1]');
const said = [];
showServerRunningOrder(store, 'S-1', { arrangement: null, runningOrderNote: 'cleared' }, (m) => said.push(m));
ok('the server answer is shown and its warning passed on', store.get('song').ArrangementJson === null && said[0] === 'cleared');
showServerRunningOrder(store, 'S-1', { ok: true }, null);
ok('an answer that says nothing about the order changes nothing', store.get('song').ArrangementJson === null);
const q = getPendingQueue('arrangement', 'S-1');
queueWrite(q, 'arrangement', { arrangement: [1] }, async () => true);
store.set('song', { ArrangementJson: '[1]' });
showServerRunningOrder(store, 'S-1', { arrangement: [0, 1] }, null);
ok('an unsaved running order is not written over', store.get('song').ArrangementJson === '[1]');
dropWaitingRunningOrder('S-1', (m) => said.push(m));
ok('Paste & Reflow drops an unsaved order for the old sections, and says so', !q.pw.has('arrangement') && said.length === 2);

/* Paste & Reflow: section changes still waiting for Save are sent first, never left to overwrite the pasted words. */
const sent = [];
const lists = [createPendingWrites({ tab: 'a' }), createPendingWrites({ tab: 'b' }), createPendingWrites({ tab: 'c' })];
lists[0].queue('typed', 1, async () => { sent.push('typed'); return true; });
lists[1].queue('delete', 1, async () => { sent.push('delete'); return true; });
lists[2].queue('voice', 1, async () => { sent.push('voice'); return true; });
const told = [];
ok('waiting section changes are sent, in order', await sendWaitingSections(lists, (m) => told.push(m)) === true && sent.join() === 'typed,delete,voice');
ok('and the person is told', told.length === 1);
ok('with nothing waiting nothing is said', await sendWaitingSections(lists, (m) => told.push(m)) === true && told.length === 1);
lists[0].queue('typed', 2, async () => false);
lists[1].queue('delete', 2, async () => { sent.push('late delete'); return true; });
ok('a failed send stops the paste and keeps the rest', await sendWaitingSections(lists, (m, t) => told.push(t)) === false
    && !sent.includes('late delete') && lists[0].size() === 1 && lists[1].size() === 1 && told.at(-1) === 'danger');

const src = (f) => readFileSync(new URL('../appWeb/public_html/manage/editor/v2/' + f, import.meta.url), 'utf8');
ok('Structure hands its three lists over', /opts\.sectionLists = \[pw, pwOps, pwVoices\]/.test(src('structure-tab.js')));
const reflow = src('reflow-modal.js');
ok('Paste & Reflow sends them before it replaces', reflow.indexOf('sendWaitingSections(opts.sectionLists') > 0
    && reflow.indexOf('sendWaitingSections(opts.sectionLists') < reflow.indexOf('api.replaceComponents('));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
