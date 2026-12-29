/**
 * iHymns - "Whole service on one page" (#2305, D-037 extras, plan phase W9)
 *
 * ELI5: the leader can print the whole service as one flowing page: every song
 * with its words and a heading for each step that is not a song. This runs the
 * REAL page builder with the REAL print renderer, the real List sheet in a
 * pretend browser, and reads the real source to prove: the words come from the
 * one print renderer (rule #39), nothing is sent to the server by the new file
 * (rule #31), no script is put in the page (rule #30), text from the set list
 * is escaped, and the button is reachable from the List sheet and is 44px.
 * Each source rule is then run on deliberately broken source and must go red.
 *
 *   node tests/test-service-onepage.js
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const PUB = join(here, '..', 'appWeb', 'public_html');
const MODULES = join(PUB, 'js', 'modules');
const read = (p) => readFileSync(p, 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` - ${detail}` : ''}`); }
}

const run = await import(pathToFileURL(join(MODULES, 'service-run.js')).href);
const print = await import(pathToFileURL(join(MODULES, 'print.js')).href);
const page = await import(pathToFileURL(join(MODULES, 'service-onepage.js')).href);
const pageSrc = read(join(MODULES, 'service-onepage.js'));
const modSrc = read(join(MODULES, 'service-mode.js'));
const setlistSrc = read(join(MODULES, 'setlist.js'));

console.log('1 - the page (real builder, real print renderer)');
const tpl = print.PRINT_BUILTIN_TEMPLATES[0];
const song = { ...print.PRINT_SAMPLE_SONG, title: 'Amazing Grace' };
const order = run.buildRunningOrder(['A-1', 'cue:prayer', 'B-2', 'A-1'], { 'A-1': 'Amazing Grace', 'cue:prayer': 'Prayer <b>', 'B-2': 'Lost <i>One</i>' })
    .map((s) => ({ ...s }));
const doc = page.buildOnePageDoc({ name: 'Sunday <Morning>', dateText: 'Sunday 1 January', order, songs: { 'A-1': song, 'B-2': null }, template: tpl });
const dom = new JSDOM(doc);
const d = dom.window.document;
check('a complete standalone document', /^<!DOCTYPE html>/.test(doc) && !!d.querySelector('head style') && !!d.querySelector('title'));
check('one item per step, in order (a repeated song appears twice)', [...d.querySelectorAll('[data-onepage-song],[data-onepage-cue]')].map((e) => e.hasAttribute('data-onepage-cue') ? 'cue' : 'song').join() === 'song,cue,song,song');
check('the song words come from the print renderer', d.querySelector('[data-onepage-song]').innerHTML.includes(print.renderTemplateBodyHtml(song, tpl)));
check('the cue heading is shown', d.querySelector('[data-onepage-cue] h2').textContent === 'Prayer <b>');
check('a song that could not be fetched is named, not dropped', /Lost <i>One<\/i> \(not available to print\)/.test(d.querySelectorAll('[data-onepage-song]')[1].textContent));
check('text from the set list is escaped (no markup injected)', !d.querySelector('[data-onepage-cue] b') && !d.querySelector('h1 + b') && d.querySelector('h1').textContent === 'Sunday <Morning>' && !d.querySelector('.onepage-missing i'));
check('the items are numbered by their place in the service', [...d.querySelectorAll('.onepage-song-num')].map((e) => e.textContent).join() === '1,3,4');
check('the page has no script in it', d.querySelectorAll('script').length === 0 && !/\son[a-z]+=/i.test(doc.replace(print.renderTemplateBodyHtml(song, tpl), '')));
check('the page does not force a page break between songs', !/break-before:\s*page|page-break-before/.test(page.ONEPAGE_CSS));
check('the count says item or items', /4 items/.test(d.querySelector('.onepage-head p').textContent)
    && /1 item\b/.test(new JSDOM(page.buildOnePageDoc({ name: 'x', order: [order[1]], songs: {}, template: tpl })).window.document.querySelector('.onepage-head p').textContent));
check('an empty order still builds a page', /<body>/.test(page.buildOnePageDoc({ name: 'x', order: null, songs: null, template: null })));

console.log('\n2 - the List sheet button (real service-mode.js, pretend browser)');
const dom2 = new JSDOM('<!doctype html><body><button id="opener">x</button></body>');
globalThis.window = dom2.window; globalThis.document = dom2.window.document;
const ui = await import(pathToFileURL(join(MODULES, 'service-mode.js')).href);
let hits = 0;
const rows = order.map((s) => ({ ...s }));
ui.openListSheet({ order: rows, place: 0, name: 'Sunday', onPick() {}, onOnePage: () => { hits++; } });
const sheet = document.getElementById('service-list-sheet');
const btn = sheet.querySelector('[data-service-onepage]');
check('the sheet offers "Whole service on one page"', !!btn && /Whole service on one page/.test(btn.textContent));
btn.click();
check('tapping it closes the sheet and asks for the page once', hits === 1 && !document.getElementById('service-list-sheet'));
ui.openListSheet({ order: rows, place: 0, name: 'Sunday', onPick() {} });
check('without the option there is no button', !document.querySelector('[data-service-onepage]'));
ui.teardownServiceUi();

console.log('\n3 - source rules');
const css = strip(read(join(PUB, 'css', 'app.css')));
const method = (() => { const i = setlistSrc.indexOf('async _printWholeService('); return strip(setlistSrc.slice(i, setlistSrc.indexOf('/** The dialog\'s current answer', i))); })();
const rules = {
    oneRenderer: (s) => /renderTemplateBodyHtml\(song, tpl\)/.test(strip(s)) && !/function\s+renderBlock|renderBlock\(/.test(strip(s)),
    noFetch: (s) => !/\bfetch\s*\(|apiFetch|XMLHttpRequest|sendBeacon/.test(strip(s)),
    noScript: (s) => !/<script/i.test(strip(s)),
    escaped: (s) => /escapeHtml\(slot\.title \|\| 'Step'\)/.test(strip(s)) && /escapeHtml\(p\.name/.test(strip(s)),
    sharedFetch: (m) => /this\._songsForExport\(titled, 'print'\)/.test(m) && !/\bfetch\s*\(|apiFetch|fetchSong\(/.test(m),
    sheetWired: (s) => /onOnePage:\s*\(\)\s*=>\s*this\._printWholeService/.test(strip(s)),
    btnClass: (m) => /class="btn btn-outline-primary setlist-end-btn" data-service-onepage/.test(m),
    sharedPicker: (m) => /pickPrintTemplate\(this\.app,/.test(m) && /hideBrokenPrintImages\(/.test(m),
};
check('the page draws songs only through renderTemplateBodyHtml (rule #39)', rules.oneRenderer(pageSrc));
check('service-onepage.js makes no network request (rule #31)', rules.noFetch(pageSrc));
check('no script in the new code (rule #30)', rules.noScript(pageSrc) && rules.noScript(modSrc));
check('set list text is escaped', rules.escaped(pageSrc));
check('setlist.js gets the songs only through the export check (#2439)', method.length > 200 && rules.sharedFetch(method));
check('the List sheet is wired to it', rules.sheetWired(setlistSrc));
check('the button reuses the 44px end-screen class', rules.btnClass(modSrc) && /\.setlist-end-btn \{[^}]*min-height: 44px/.test(css));
check('it uses the shared template picker and the broken-image guard', rules.sharedPicker(method));
check('no second print module defines a renderer (tree-derived: every module file)', (await import('node:fs')).readdirSync(MODULES).filter((f) => f.endsWith('.js') && f !== 'print.js')
    .every((f) => !/function\s+renderBlock\s*\(/.test(strip(read(join(MODULES, f))))));

console.log('\n4 - mutation proofs (each rule must go red on broken source)');
const mut = (label, rule, src, from, to) => {
    const broken = src.replace(from, to);
    check(`${label}: source really changed`, broken !== src);
    check(`${label}: rule goes red`, rule(broken) === false);
};
mut('a hand-made song body replaces the renderer', rules.oneRenderer, pageSrc, 'renderTemplateBodyHtml(song, tpl)', '`<pre>${song.title}</pre>`');
mut('a second renderBlock appears', rules.oneRenderer, pageSrc, 'export const ONEPAGE_CSS', 'function renderBlock(b) { return ""; }\nexport const ONEPAGE_CSS');
mut('a fetch sneaks into the page module', rules.noFetch, pageSrc, 'const order = Array.isArray', 'fetch("/x"); const order = Array.isArray');
mut('a script is added', rules.noScript, pageSrc, '</header>', '</header>\n<script>1</script>');
mut('a cue title is left unescaped', rules.escaped, pageSrc, 'escapeHtml(slot.title || \'Step\')', '(slot.title || \'Step\')');
mut('setlist.js fetches songs itself', rules.sharedFetch, method, "this._songsForExport(titled, 'print')", 'fetch("/api?id=" + titled)');
mut('the List sheet loses the entrance', rules.sheetWired, setlistSrc, 'onOnePage: () => this._printWholeService', 'onOnePageX: () => this._printWholeService');
mut('the button loses its 44px class', rules.btnClass, modSrc, 'btn btn-outline-primary setlist-end-btn" data-service-onepage', 'btn btn-outline-primary" data-service-onepage');
mut('the picker is dropped', rules.sharedPicker, method, 'pickPrintTemplate(this.app,', 'pickX(this.app,');

console.log(`\n${passed} passed, ${failed} failed`);
if (failed) process.exit(1);
console.log('\nAll whole-service-on-one-page assertions passed.');
