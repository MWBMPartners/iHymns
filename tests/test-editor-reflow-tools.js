#!/usr/bin/env node
/**
 * iHymns — Paste & Reflow can merge and split sections, and names its boxes (#1601, D-173)
 *
 * ELI5: the old editor let you join a section onto the one above, or cut one in two at the
 * cursor. Runs the real reflow.js; the buttons and box names are read from reflow-modal.js.
 *
 *   node tests/test-editor-reflow-tools.js
 */
import { readFileSync } from 'node:fs';
import { reflowParseText, reflowMergeUp, reflowSplit } from '../appWeb/public_html/manage/editor/v2/reflow.js';

let pass = 0; let fail = 0;
const ok = (label, cond) => { if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label); } };
const shape = (b) => b.map((x) => `${x.type}/${x.number ?? ''}:${x.lines.join('|')}`).join(' ');

let b = reflowParseText('a\nb\n\nc\nd');
ok('merge puts a blank line between the two', reflowMergeUp(b, 1) && b.length === 1 && b[0].lines.join('|') === 'a|b||c|d');
ok('the first section has nothing above it', reflowMergeUp(b, 0) === false && b.length === 1);
ok('split with no cursor cuts at the blank line', reflowSplit(b, 0, null) && b.map((x) => x.lines.join('|')).join(' ') === 'a|b c|d');

b = [{ type: 'chorus', number: null, lines: ['one', 'two'] }];
ok('split at the cursor: both halves keep the type and get numbers', reflowSplit(b, 0, 4) && shape(b) === 'chorus/1:one chorus/2:two');
b = [{ type: 'verse', number: 3, lines: ['one', 'two'] }];
ok('a number typed by hand is kept', reflowSplit(b, 0, 4) && b[0].number === 3);
b = [{ type: 'verse', number: null, lines: ['one', 'two'] }];
ok('a cursor at the very start or end, with no blank line, changes nothing', reflowSplit(b, 0, 0) === false && reflowSplit(b, 0, 7) === false && b.length === 1);
ok('never makes an empty section', reflowSplit([{ type: 'verse', number: null, lines: ['', 'x'] }], 0, 1) === false);

const modal = readFileSync(new URL('../appWeb/public_html/manage/editor/v2/reflow-modal.js', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
ok('the modal offers merge and split', /reflowMergeUp\(blocks, index\)/.test(modal) && /reflowSplit\(blocks, index, ta\.selectionStart\)/.test(modal) && /header\.append\([^)]*merge, split/.test(modal));
ok('type, number and lyrics boxes each have a name', ["typeSel.setAttribute('aria-label'", "numInput.setAttribute('aria-label'", "ta.setAttribute('aria-label'"].every((n) => modal.includes(n)));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
