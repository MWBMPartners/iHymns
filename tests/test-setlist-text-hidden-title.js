/**
 * iHymns — a set list's text copy, print and one-page sheet never name a hidden or unchecked song (#2280)
 *
 * ELI5: "Copy" and "Export as text" ask the same server check that printing does. A song the check says is not
 * available, or could not check, keeps its place as "Song not available". This runs the REAL setlist.js code
 * with the server stood in for.
 *
 *   node tests/test-setlist-text-hidden-title.js
 *
 * Mutation-proven: text copy without the hidden set; check_failed no longer counted as unnameable; the
 * placeholder line removed. Each went red.
 */
import { register } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const MODULES = join(process.env.JS_ROOT || join(here, '..', 'appWeb', 'public_html', 'js'), 'modules');

const PRINT = ['loadTemplates', 'pickPrintTemplate', 'fetchSongsForPrint', 'exportFetchFailedMessage', 'renderTemplateBodyHtml', 'printCss', 'applyCustomLayout', 'downloadPrintPdf', 'printUsageContextFor', 'promptForCopies', 'pdfFilenameFor', 'hideBrokenPrintImages'];
const stubs = {
    './print.js': PRINT.map((n) => `export const ${n} = (...a) => globalThis.__print.${n}(...a);`).join(' '),
    './export-songs.js': 'export const fetchSongsForExport = (...a) => globalThis.__fetch(...a); export const exportOfflineMessage = () => "";',
    './service-onepage.js': 'export const buildOnePageDoc = (o) => globalThis.__onepage(o);',
};
const hooks = `const stubs = ${JSON.stringify(stubs)};
export async function resolve(s, c, next) {
    if (stubs[s] && c.parentURL && c.parentURL.endsWith('/setlist.js')) { return { url: 'data:text/javascript,' + encodeURIComponent(stubs[s]), shortCircuit: true }; }
    return next(s, c);
}`;
register('data:text/javascript,' + encodeURIComponent(hooks));

const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://x.test/', pretendToBeVisual: true });
for (const k of ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'KeyboardEvent', 'location', 'history']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
}

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

const { SetList } = await import(pathToFileURL(join(MODULES, 'setlist.js')).href);
const { describeLeftOut } = await import(pathToFileURL(join(MODULES, 'export-left-out.js')).href);

const songs = [
    { id: 'CP-1', title: 'open song', songbook: 'CP', number: 1 },
    { id: 'CP-2', title: 'secret hymn', songbook: 'ZZ', number: 77 },
    { id: 'CP-3', title: 'unchecked hymn', songbook: 'YY', number: 88 },
    { id: 'CP-4', unavailable: true },
];
const list = { id: 'l', name: 'Sunday', songs };
const leftOut = { count: 2, songs: [{ id: 'CP-2', reason: 'not_available' }, { id: 'CP-3', reason: 'check_failed' }] };

let toasts = [], clip = null, asked = null;
const ctx = Object.assign(Object.create(SetList.prototype), { app: { showToast: (m) => toasts.push(m) } });
navigator.clipboard = undefined;
Object.defineProperty(dom.window.navigator, 'clipboard', { value: { writeText: async (t) => { clip = t; } }, configurable: true });

globalThis.__fetch = async (ids) => { asked = ids; return { songs: [], leftOut }; };
await ctx.copyToClipboard(list);
check('the placeholder is not asked about', JSON.stringify(asked) === '["CP-1","CP-2","CP-3"]', JSON.stringify(asked));
check('the open song is named with its book', clip.includes('1. Open Song (CP #1)'), clip);
check('hidden and unchecked songs are not named', !/secret|unchecked|ZZ|YY|#77|#88/i.test(clip), clip);
check('each keeps its place', clip.includes('2. Song not available\n3. Song not available\n4. Song not available'), clip);

/* The text file uses the same words. */
let blob = null;
URL.createObjectURL = (b) => { blob = b; return 'blob:x'; };
URL.revokeObjectURL = () => {};
dom.window.HTMLAnchorElement.prototype.click = () => {};
await ctx.exportAsText(list);
const file = blob ? await blob.text() : '';
check('the text file does not name them either', file.includes('2. Song not available') && !/secret|unchecked/i.test(file), file);

/* The check cannot be made. */
globalThis.__print = { exportFetchFailedMessage: () => 'Could not load the songs. Please try again.' };
globalThis.__fetch = async () => { throw new Error('offline'); };
clip = null; toasts = [];
await ctx.copyToClipboard(list);
check('rule never seen: the names are still copied', clip !== null && clip.includes('Open Song'));
localStorage.setItem('ihymns_content_scope', 'public-domain');
clip = null; toasts = [];
await ctx.copyToClipboard(list);
check('public-domain viewer: nothing is copied', clip === null, clip || '');
check('and the person is told', toasts.join(' ').includes('Could not load'), toasts.join(' '));
localStorage.removeItem('ihymns_content_scope');

/* The pop-up that lists what was left out. */
const words = describeLeftOut(leftOut, { total: 4, titles: { 'CP-2': 'Secret Hymn', 'CP-3': 'Unchecked Hymn' } });
check('the left-out pop-up names neither', !/secret hymn|unchecked hymn/i.test(words), words);

/* Print and the one-page sheet. */
let html = '', sheet = null;
window.open = () => ({ document: { write: (h) => { html += h; }, close() {}, images: [], querySelectorAll: () => [] } });
globalThis.__onepage = (o) => { sheet = o; return ''; };
globalThis.__print = {
    loadTemplates: async () => [], pickPrintTemplate: async () => ({ tpl: { pageOptions: {} }, action: 'print' }),
    renderTemplateBodyHtml: (s) => `<h1>${s.title}</h1>`, printCss: () => '', hideBrokenPrintImages: () => {},
};
ctx._songsForExport = async () => ({ byId: {}, leftOut });
await ctx.printSetList(list);
check('print names no unchecked song', html !== '' && !/secret hymn|unchecked hymn/i.test(html), html.slice(0, 200));
await ctx._printWholeService('Sunday', songs.slice(0, 3).map((s) => ({ kind: 'song', id: s.id, title: s.title })));
const titles = (sheet?.order || []).map((s) => s.title).join('|');
check('the one-page sheet names none of them', titles === 'Open Song|Song not available|Song not available', titles);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
