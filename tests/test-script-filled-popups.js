/**
 * iHymns — an Edit pop-up filled by script starts with "nothing changed" (#2570)
 * =============================================================================
 * Some admin Edit pop-ups hold one form that the page's own script fills in when
 * it opens. Unless that script re-takes the starting state, closing the pop-up
 * untouched still counts as unsaved work, and the next link click asks about it.
 *
 * The pop-ups and the functions that open them are found from the tree
 * (manage/*.php), and each REAL function is run under jsdom against the REAL
 * js/modules/unsaved-changes.js. A new opener with no entry in OPENERS fails.
 * Pages using edit-form-guard.js are covered by test-unsaved-guard-coverage.js.
 *
 * MUTATION PROVEN: run before openEditCap(), openEditModal() (users.php) and
 * openRenameModal() re-took the starting state, each failed "clean after opening".
 *
 * Usage: node tests/test-script-filled-popups.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUBLIC = path.join(ROOT, 'appWeb', 'public_html');
const MANAGE = path.join(PUBLIC, 'manage');
let failed = 0;
const ok = (label, cond, detail = '') => {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
};

/** Arguments to open each pop-up with. */
const OPENERS = {
    'feature-gating.php:openEditCap': [{ Id: 3, CapKey: 'CanX', Label: 'X', SortOrder: 10, Description: 'd', DefaultValue: 1, EmitInApi: 0, Enabled: 1 }],
    'songbook-series.php:openSeriesEditModal': [{ id: 3, name: 'S', slug: 's', description: '', members: [] }],
    'tiers.php:openEditTier': [{ Id: 3, Name: 'free', DisplayName: 'Free', Level: 1, Description: 'd', _caps: {} }],
    'users.php:openEditModal': [7, 'A Person', 'a@example.org'],
    'users.php:openRenameModal': [7, 'aperson'],
};
/** Fields a PHP helper draws, which stripping the PHP takes away. */
const EXTRA = {
    'songbook-series.php:openSeriesEditModal': '<input name="slug" id="edit-slug">',
};

/** The element that starts at `from`, up to its matching </div>. */
function divAt(src, from) {
    let depth = 0;
    const re = /<div\b|<\/div>/g;
    re.lastIndex = from;
    for (let m; (m = re.exec(src));) {
        depth += m[0] === '</div>' ? -1 : 1;
        if (depth === 0) return src.slice(from, re.lastIndex);
    }
    return src.slice(from);
}

/** Every top-level-style `function name(...) {...}` in the source. */
function functions(src) {
    const out = [];
    const re = /^([ \t]*)function\s+(\w+)\s*\([^)]*\)\s*\{[\s\S]*?^\1\}/gm;
    for (let m; (m = re.exec(src));) out.push({ name: m[2], code: m[0] });
    return out;
}

const stripPhp = (s) => s.replace(/<\?[\s\S]*?\?>/g, '');

const dom = new JSDOM('<!doctype html><body></body>', { url: 'http://localhost/manage/x' });
const { window } = dom;
for (const k of ['window', 'document', 'Event', 'Element', 'HTMLElement', 'HTMLFormElement', 'FormData', 'File']) {
    Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
}
const bootstrap = { Modal: function () { this.show = () => {}; this.hide = () => {}; } };
const U = await import(pathToFileURL(path.join(PUBLIC, 'js', 'modules', 'unsaved-changes.js')).href);
window.iHymnsUnsaved = U;
const doc = window.document;

const found = new Set();
for (const file of fs.readdirSync(MANAGE).filter((f) => f.endsWith('.php')).sort()) {
    const src = fs.readFileSync(path.join(MANAGE, file), 'utf8');
    if (/attachEditGuard\s*\(/.test(src)) continue;
    const fns = functions(src);
    for (const m of src.matchAll(/<div\b[^>]*class="modal[ "][^>]*?\sid="([\w-]+)"/g)) {
        const id = m[1];
        const html = stripPhp(divAt(src, m.index));
        if (!/<form\b[^>]*\sdata-unsaved(?!="off")[\s>=]/.test(html)) continue;
        for (const fn of fns) {
            if (!fn.code.includes(`'${id}'`) || !/\.show\(\)/.test(fn.code) || !/\.(value|checked)\s*=/.test(fn.code)) continue;
            const key = `${file}:${fn.name}`;
            found.add(key);
            if (!OPENERS[key]) { ok(`${key} has an entry in OPENERS`, false, 'add the arguments to open it with'); continue; }
            U._resetUnsaved();
            doc.body.innerHTML = html;
            doc.querySelector('form').insertAdjacentHTML('beforeend', EXTRA[key] || '');
            U.armDocument(doc, window, { storage: null });
            try {
                const open = new Function('document', 'window', 'bootstrap', 'setTimeout', stripPhp(fn.code) + `\nreturn ${fn.name};`)(doc, window, bootstrap, () => {});
                open(...OPENERS[key]);
            } catch (e) { ok(`${key} runs`, false, e.message); continue; }
            ok(`${key}: clean after opening`, U.anyDirty() === false);
            const box = doc.querySelector('form input:not([type=hidden]):not([type=checkbox]):not([type=radio])');
            box.value = box.type === 'number' ? '999' : box.value + 'z';
            ok(`${key}: typing is then noticed`, U.anyDirty() === true);
        }
    }
}
for (const key of Object.keys(OPENERS)) ok(`${key} was found in the tree`, found.has(key));

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
