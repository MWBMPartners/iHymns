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
import { remapRunningOrder, followSections, showServerRunningOrder } from '../appWeb/public_html/manage/editor/v2/running-order.js';

let pass = 0; let fail = 0;
const ok = (label, cond) => { if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label); } };

const v1 = { lines: ['a'] }; const c = { lines: ['b'] }; const v2 = { lines: ['c'] }; const empty = { lines: [] };
ok('a deleted section leaves the order and the rest move up', remapRunningOrder('[0,1,2,1]', [v1, c, v2], [v1, v2]) === '[0,1]');
ok('moved sections are followed', remapRunningOrder('[0,1,2,1]', [v1, c, v2], [v2, v1, c]) === '[1,2,0,2]');
ok('a section with no lines has no number', remapRunningOrder('[1,0]', [empty, v1, c], [empty, c, v1]) === '[0,1]');
ok('nothing left means no running order', remapRunningOrder('[1]', [v1, c], [v1]) === null);
ok('no running order stays none', remapRunningOrder(null, [v1], []) === null);

const store = createStore({ song: { ArrangementJson: '[0,1,2]' } });
followSections(store, [v1, c, v2], [v1, v2]);
ok('the screen is renumbered', store.get('song').ArrangementJson === '[0,1]');
const said = [];
showServerRunningOrder(store, { arrangement: null, runningOrderNote: 'cleared' }, (m) => said.push(m));
ok('the server answer is shown and its warning passed on', store.get('song').ArrangementJson === null && said[0] === 'cleared');
showServerRunningOrder(store, { ok: true }, null);
ok('an answer that says nothing about the order changes nothing', store.get('song').ArrangementJson === null);
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
