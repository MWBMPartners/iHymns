/**
 * iHymns — editor chord boxes are RIGHT-trimmed only (#1968 P6)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved. Proprietary.
 *
 * A stored chord cell is positioned text (#1094, `includes/chord_display.php`):
 * its LEADING spaces are the first chord's column. `.trim()` destroyed that
 * column on every keystroke. `manage/editor/v2/structure-tab.js` keeps one
 * input per lyric line (#1263); this runs its REAL transform, lifted from the
 * source, so a change to the deployed code turns it red.
 *
 * Usage: node tests/test-editor-chord-trim.js
 */

import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const __filename = fileURLToPath(import.meta.url);
const __dirname = path.dirname(__filename);
const PROJECT_ROOT = path.resolve(__dirname, '..');

let pass = 0, fail = 0;
function test(name, fn) {
    try { fn(); console.log(`  ✓ ${name}`); pass++; }
    catch (err) { console.error(`  ✗ ${name}\n      ${err && err.message}`); fail++; }
}

/* Extract one COMPLETE STATEMENT starting at `anchor` and running to its own terminating `;` at
   paren-depth 0 (parens/brackets tracked so a `;` inside e.g. a regex or nested call doesn't
   truncate early) — for a brace-less single-expression arrow like
   `const rows = chordsArea.value.split('\n').map((l) => l.replace(/\s+$/, ''));`. */
function extractStatement(source, anchor, label) {
    const anchorIdx = source.indexOf(anchor);
    assert.ok(anchorIdx !== -1, `could not find "${anchor}" (${label})`);
    let depth = 0;
    let endIdx = -1;
    for (let i = anchorIdx; i < source.length; i++) {
        const ch = source[i];
        if (ch === '(' || ch === '[') depth++;
        else if (ch === ')' || ch === ']') depth--;
        else if (ch === ';' && depth === 0) { endIdx = i; break; }
    }
    assert.ok(endIdx !== -1, `could not find a statement-terminating ";" for "${anchor}" (${label})`);
    return source.slice(anchorIdx, endIdx);
}

/* Extract a PAREN-DEPTH-BOUND call expression starting at `anchor` (which must end in an opening
   "(") through to ITS OWN matching close paren — e.g. anchor "l.replace(" -> returns
   "l.replace(/\s+$/, '')" — never grabbing a SUBSEQUENT enclosing call's closing paren the way a
   naive "first )" regex would. */
function extractCallExpression(source, anchor, label) {
    const anchorIdx = source.indexOf(anchor);
    assert.ok(anchorIdx !== -1, `could not find "${anchor}" (${label})`);
    const openIdx = anchorIdx + anchor.length - 1; // the "(" the anchor itself ends with
    assert.equal(source[openIdx], '(', `anchor "${anchor}" (${label}) must end with "("`);
    let depth = 0;
    let endIdx = -1;
    for (let i = openIdx; i < source.length; i++) {
        if (source[i] === '(') depth++;
        else if (source[i] === ')') {
            depth--;
            if (depth === 0) { endIdx = i; break; }
        }
    }
    assert.ok(endIdx !== -1, `could not find the matching ")" for "${anchor}" (${label})`);
    return source.slice(anchorIdx, endIdx + 1);
}

console.log('structure-tab.js:');
{
    const v2Src = fs.readFileSync(
        path.join(PROJECT_ROOT, 'appWeb', 'public_html', 'manage', 'editor', 'v2', 'structure-tab.js'), 'utf8'
    );
    /* #1263 — re-pointed from the retired single-textarea statement
       (`const rows = chordsArea.value.split(...)`) at the per-line handler's
       equivalent: one chord <input> per lyric line, read via
       chordRowInputs.map(...) instead of one shared textarea's newline-split
       value. Same extraction technique (extractStatement, brace/paren-depth
       bound), same anchor SHAPE (`const rows = …`), new source expression. */
    const statement = extractStatement(
        v2Src, 'const rows = chordRowInputs.map', 'v2 chords rows statement'
    );

    test('v2: the chords rows statement does NOT call inp.value.trim() (the #1968 P6 corruption bug)', () => {
        assert.ok(!/\(inp\)\s*=>\s*inp\.value\.trim\(\)/.test(statement),
            'found the pre-fix inp.value.trim() pattern — this destroys a positioned chord cell\'s leading column');
    });
    test('v2: the chords rows statement uses a RIGHT-trim-only regex (\\s+$)', () => {
        assert.match(statement, /\(inp\)\s*=>\s*inp\.value\.replace\(\s*\/\\s\+\$\/\s*,\s*''\s*\)/,
            'expected (inp) => inp.value.replace(/\\s+$/, \'\') — a right-trim-only transform');
    });

    // Extract "inp.value.replace(...)" via paren-depth matching (never a naive "first )" regex,
    // which would stop one paren too early and swallow the ENCLOSING .map()'s own closing paren
    // instead) — then wrap it back into a callable function so this test runs the REAL deployed
    // expression, not a hand-typed stand-in of it. `inp` stands in for one chord <input> element
    // (only its `.value` is read by the real expression), matching what onChordRowInput() actually
    // hands the transform per row — NOT a raw string, unlike v1's `l` above.
    const replaceCall = extractCallExpression(statement, 'inp.value.replace(', 'v2 inp.value.replace(...) call');
    // eslint-disable-next-line no-new-func
    const trimFn = new Function('inp', `return ${replaceCall};`);
    const asInput = (value) => ({ value });

    test('v2: EXECUTING the extracted real transform — preserves LEADING whitespace (a positioned column)', () => {
        assert.equal(trimFn(asInput('            G')), '            G',
            'a chord positioned at column 12 must keep its leading padding');
    });
    test('v2: EXECUTING the extracted real transform — strips TRAILING whitespace (incidental)', () => {
        assert.equal(trimFn(asInput('G        D   ')), 'G        D');
    });
    test('v2: EXECUTING the extracted real transform — preserves INTERIOR whitespace exactly', () => {
        assert.equal(trimFn(asInput('G                   D')), 'G                   D');
    });
    test('v2: EXECUTING the extracted real transform — an all-whitespace line collapses to empty', () => {
        assert.equal(trimFn(asInput('   ')), '');
    });
    test('v2: EXECUTING the extracted real transform — an already-clean line is untouched', () => {
        assert.equal(trimFn(asInput('C G Am')), 'C G Am');
    });
    test('v2: EXECUTING the extracted real transform — an empty line stays empty', () => {
        assert.equal(trimFn(asInput('')), '');
    });
}

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
