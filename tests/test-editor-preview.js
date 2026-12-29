#!/usr/bin/env node
/**
 * iHymns — the new editor's Preview shows the song as it is sung (#1601, D-173)
 *
 * ELI5: it must follow the running order (repeats included), set choruses in, and show the
 * writers and copyright, as the old editor did. Runs the real preview-tab.js on a tiny pretend
 * page. Lyrics are put in as text, never as HTML.
 *
 *   node tests/test-editor-preview.js
 */
import { previewSections, mountPreviewTab } from '../appWeb/public_html/manage/editor/v2/preview-tab.js';

let pass = 0; let fail = 0;
const ok = (label, cond) => { if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label); } };

function el() {
    const e = { className: '', textContent: '', style: {}, children: [], appendChild(c) { this.children.push(c); return c; } };
    Object.defineProperty(e, 'innerHTML', { set(v) { if (v !== '') throw new Error('innerHTML written'); this.children = []; }, get() { return ''; } });
    return e;
}
global.document = { createElement: el };
const walk = (e) => [e, ...e.children.flatMap(walk)];

{
    const comps = [
        { type: 'refrain', number: 0, sortOrder: 1, lines: ['chorus words'] },
        { type: 'verse', number: 1, sortOrder: 0, lines: ['verse <b>one</b>'] },
    ];
    const words = (list) => list.map((c) => c.lines[0].split(' ')[0]).join(',');
    ok('no running order: stored order', words(previewSections(comps, null)) === 'verse,chorus');
    ok('the running order is followed, repeats and all', words(previewSections(comps, '[1,0,1]')) === 'chorus,verse,chorus');
    ok('positions that point nowhere are skipped', words(previewSections(comps, '[1,9,-1,"0",0]')) === 'chorus,verse');
    ok('a running order with nothing usable, or unreadable, falls back to stored order', words(previewSections(comps, '[7]')) === 'verse,chorus' && words(previewSections(comps, 'nonsense')) === 'verse,chorus');

    const data = {
        song: { Title: 'T', ArrangementJson: '[0,1,1]', CopyrightYears: '1900', CopyrightHolder: 'A Press' },
        components: comps, credits: { writers: [{ name: 'A Writer' }, { name: 'B Writer' }] }, copyrightHolders: [],
    };
    const subs = [];
    const box = el();
    mountPreviewTab(box, { store: { get: (k) => data[k], subscribe: (k) => { subs.push(k); return () => {}; } } });
    const texts = () => walk(box).map((e) => e.textContent).filter(Boolean);
    ok('the sections are drawn in sung order', texts().filter((t) => /words|<b>/.test(t)).join('|') === 'verse <b>one</b>|chorus words|chorus words');
    const blocks = box.children.filter((b) => b.children.some((c) => c.className === 'preview-lines'));
    ok('choruses are set in and verses are not', blocks.length === 3 && !/ps-4/.test(blocks[0].className) && /ps-4/.test(blocks[1].className));
    ok('a refrain is headed Chorus', texts().includes('Chorus') && !texts().includes('Refrain'));
    ok('writers and copyright are shown', texts().includes('Writers: A Writer; B Writer') && texts().includes('1900 A Press'));
    ok('it redraws when credits or holders change', subs.includes('credits') && subs.includes('copyrightHolders'));
    console.log(`\n${pass} passed, ${fail} failed`);
    process.exit(fail ? 1 : 0);
}
