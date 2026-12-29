/**
 * iHymns — a printed set list never names a hidden song (#2280, #2439)
 *
 * ELI5: the export check says some songs are not available to this person. The paper must not
 * give away their title, book or number. This runs the REAL printSetList() with the template
 * picker and the server stood in for, and reads the page it writes.
 *
 *   node tests/test-setlist-print-hidden-title.js
 */
import { register } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const MODULES = join(process.env.JS_ROOT || join(here, '..', 'appWeb', 'public_html', 'js'), 'modules');

/* Stand in for print.js (the template picker and renderer need a whole page and a server). */
const NAMES = ['loadTemplates', 'pickPrintTemplate', 'fetchSongsForPrint', 'exportFetchFailedMessage', 'renderTemplateBodyHtml', 'printCss', 'applyCustomLayout', 'downloadPrintPdf', 'printUsageContextFor', 'promptForCopies', 'pdfFilenameFor', 'hideBrokenPrintImages'];
const stub = `const g = () => globalThis.__print; ` + NAMES.map((n) => `export const ${n} = (...a) => g().${n}(...a);`).join(' ');
const hooks = `export async function resolve(s, c, next) {
    if (s === './print.js' && c.parentURL && c.parentURL.endsWith('/setlist.js')) { return { url: ${JSON.stringify('data:text/javascript,' + encodeURIComponent(stub))}, shortCircuit: true }; }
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

let html = '';
window.open = () => ({ document: { write: (h) => { html += h; }, close() {}, images: [], querySelectorAll: () => [] } });
globalThis.__print = {
    loadTemplates: async () => [], pickPrintTemplate: async () => ({ tpl: { pageOptions: {} }, action: 'print' }),
    renderTemplateBodyHtml: (s) => `<h1>${s.title}</h1>`, printCss: () => '', hideBrokenPrintImages: () => {},
};
const songs = [
    { id: 'CP-1', title: 'open song', songbook: 'CP', number: 1 },
    { id: 'CP-2', title: 'secret hymn', songbook: 'ZZ', number: 77 },
    { id: 'CP-3', unavailable: true },   /* a shared list's placeholder: no title at all */
];
const ctx = {
    app: { showToast() {} },
    _songsForExport: async () => ({
        byId: { 'CP-1': { id: 'CP-1', title: 'Open Song' } },
        leftOut: { count: 2, songs: [{ id: 'CP-2', reason: 'not_available' }, { id: 'CP-3', reason: 'not_available' }] },
    }),
};
let threw = '';
try { await SetList.prototype.printSetList.call(ctx, { id: 'l', name: 'Sunday', songs }); } catch (e) { threw = String(e); }
check('it prints', threw === '' && html !== '', threw);
check('the open song is named', html.includes('Open Song'));
check('the hidden song\'s title is not on the paper', !/secret hymn/i.test(html));
check('nor its book or number', !html.includes('ZZ') && !html.includes('#77'));
check('it says a song is not available, in its place', (html.match(/Song not available/g) || []).length === 2);
check('nothing prints as "undefined"', !html.includes('undefined'));

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
