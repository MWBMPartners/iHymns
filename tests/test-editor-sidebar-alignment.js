/**
 * tests/test-editor-sidebar-alignment.js — the v2 Song Editor's song list keeps
 * its numbers in a fixed-width, right-aligned column (#2298, decision D-031).
 *
 * ELI5: every row in the song list down the side shows "#<number> - <title>".
 * Without a fixed width, a 1-digit number and a 4-digit number push the titles
 * to different starting points, so the list looks ragged. This test checks the
 * two places that keep it straight: the row builder in
 * manage/editor/v2/sidebar.js and the CSS rule in css/admin.css. It also checks
 * the number and the title are separate elements, so a screen reader still
 * reads the number and then the title, in that order.
 *
 * HOW: tree-derived. It reads the real files (nothing is typed in from memory)
 * and cuts the songRowLabel() function out of sidebar.js by its own first and
 * last markers. Mutation-proven: removing the class, the width, the right
 * alignment, the tabular figures, or swapping the number and title order turns
 * the matching check red.
 *
 *   node tests/test-editor-sidebar-alignment.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const SIDEBAR = path.join(ROOT, 'appWeb/public_html/manage/editor/v2/sidebar.js');
const CSS = path.join(ROOT, 'appWeb/public_html/css/admin.css');

const sidebarSrc = fs.readFileSync(SIDEBAR, 'utf8');
const cssSrc = fs.readFileSync(CSS, 'utf8');

let failed = 0;
let passed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  ok   ${label}`); }
    else { failed++; console.log(`  FAIL ${label}${detail ? ' — ' + detail : ''}`); }
}

/* Cut songRowLabel() out of the real source (comments may mention it, so cut
   from its declaration to the next function declaration). */
const startIdx = sidebarSrc.indexOf('function songRowLabel(');
const endIdx = sidebarSrc.indexOf('function songRowAbbr(', startIdx);
const fnBody = startIdx >= 0 && endIdx > startIdx ? sidebarSrc.slice(startIdx, endIdx) : '';
check('songRowLabel() can be found in sidebar.js', fnBody.length > 0);

/* 1. The number element uses the shared fixed-width column class. */
const numDecl = fnBody.match(/const\s+num\s*=\s*document\.createElement\('span'\);\s*num\.className\s*=\s*'([^']*)'/);
check('the number element is created and given a className',
    !!numDecl);
check('the number element carries the editor-song-num column class',
    !!numDecl && numDecl[1].split(/\s+/).includes('editor-song-num'),
    numDecl ? `className is "${numDecl[1]}"` : 'no number element found');

/* 2. The CSS rule defines the fixed width, right alignment and tabular figures. */
const ruleMatch = cssSrc.match(/\.editor-song-num\s*\{([^}]*)\}/);
check('admin.css has a .editor-song-num rule', !!ruleMatch);
const rule = ruleMatch ? ruleMatch[1] : '';
check('the column has a fixed width (width: …ch)', /(^|[;\s])width\s*:\s*\d+(\.\d+)?ch\s*;/.test(rule), rule.trim());
check('the column is right-aligned (text-align: right)', /text-align\s*:\s*right\s*;/.test(rule));
check('the column uses tabular figures (font-variant-numeric: tabular-nums)',
    /font-variant-numeric\s*:\s*tabular-nums\s*;/.test(rule));
check('the column does not wrap the number onto two lines', /white-space\s*:\s*nowrap\s*;/.test(rule));

/* 3. Number and title are separate elements, number appended first, so the
      row's accessible name (read from its text, in DOM order) is "number then title". */
const titleDecl = fnBody.match(/const\s+title\s*=\s*document\.createElement\('span'\);/);
check('the title is its own element (separate from the number)', !!titleDecl);
check('the number element gets its text from the number field',
    /num\.textContent\s*=\s*'#'\s*\+\s*s\.number\s*;/.test(fnBody));
check('the title element gets its text from the title field',
    /title\.textContent\s*=\s*s\.title\s*\|\|\s*'\(untitled\)'\s*;/.test(fnBody));
const appendNum = fnBody.search(/label\.append\(\s*num\b/);
const appendTitle = fnBody.search(/label\.appendChild\(\s*title\s*\)/);
check('the number is added to the row before the title (screen readers read number, then title)',
    appendNum >= 0 && appendTitle > appendNum,
    `append(num) at ${appendNum}, appendChild(title) at ${appendTitle}`);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed > 0 ? 1 : 0);
