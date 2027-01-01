/**
 * iHymns — admin forms that lose typing (#2579, and fault b of #2377)
 * ====================================================================
 * Runs the REAL page scripts of Print Templates and the songbook Edit box, and
 * the real form-refill.js and unsaved-changes.js, under jsdom.
 *
 * MUTATIONS PROVEN (each made this file fail, then was restored):
 *   1. print-templates renderPreview() not calling syncHidden()  -> "a block click counts as a change" red
 *   2. picker setTag() not writing the codes before its lookups   -> "late filling is not a change" red
 *   3. unsaved-changes 'invalid' handler removed                 -> both browser-refusal checks red
 *   4. form-refill.js not restoring checkboxes                   -> "ticks come back" red
 *
 * Usage: node tests/test-admin-forms-keep-typing.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const ROOT = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const PUB = path.join(ROOT, 'appWeb', 'public_html');
let failed = 0;
const ok = (label, cond, detail = '') => {
    console.log((cond ? '  ✅ ' : '  ❌ ') + label);
    if (!cond) { failed++; if (detail) console.log('       ' + detail); }
};
const wait = (ms) => new Promise((r) => setTimeout(r, ms));

const dom = new JSDOM('<!doctype html><body></body>', { url: 'http://localhost/manage/x', pretendToBeVisual: true });
const { window } = dom;
for (const k of ['window', 'document', 'localStorage', 'Event', 'Element', 'HTMLElement', 'HTMLFormElement', 'FormData', 'File']) {
    Object.defineProperty(globalThis, k, { value: k === 'window' ? window : window[k], configurable: true, writable: true });
}
const doc = window.document;
window.Element.prototype.scrollIntoView = () => {};
window.confirm = () => false;
const U = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'unsaved-changes.js')).href);
const G = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'edit-form-guard.js')).href);
const R = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'form-refill.js')).href);
const page = (name) => fs.readFileSync(path.join(PUB, 'manage', name), 'utf8');
const scripts = (src) => [...src.matchAll(/<script(?:\s[^>]*)?>([\s\S]*?)<\/script>/g)].map((m) => m[1]);
/* Every element the script asks for by id, unless the fixture already has it. */
const ensureIds = (ids) => { for (const id of ids) { if (!doc.getElementById(id)) { const e = doc.createElement('input'); e.id = id; doc.body.appendChild(e); } } };
const noop = () => {};
const leavingWarns = () => { const e = new window.Event('beforeunload', { cancelable: true }); window.dispatchEvent(e); return e.defaultPrevented; };

/* ---- 1. Print Templates: block changes are seen ---- */
{
    const src = page('print-templates.php');
    let body = scripts(src).find((s) => s.includes('function renderPreview'));
    body = body.replace(/<\?=[\s\S]*?\?>/g, '{}').replace(/^\s*import[\s\S]*?from\s*'[^']*';/gm, '');
    doc.body.innerHTML = `<button id="pt-new"></button><div id="pt-editor"><form id="pt-form" method="post" data-unsaved>
        <input type="hidden" name="blocks_json" id="pt-blocks-json"><input type="hidden" name="page_options_json" id="pt-page-options-json">
        <input name="name" id="pt-name"><input type="checkbox" name="is_active" id="pt-active"></form>
        <div id="pt-palette"></div><div id="pt-block-list"></div><div id="pt-page-options"></div><div id="pt-preview"></div></div>`;
    ensureIds([...body.matchAll(/\$\('#([a-z0-9-]+)'\)/g)].map((m) => m[1]));
    U._resetUnsaved();
    window.iHymnsUnsaved = U;
    U.armDocument(doc, window);
    const stubs = {
        PRINT_BLOCK_TYPES: { title: { label: 'Title', options: {} } }, PRINT_PAGE_OPTIONS: {}, PRINT_SHOWIF_CONDITIONS: {},
        PRINT_SAMPLE_SONG: {}, ORG_LOGO_KINDS: {}, renderTemplateBodyHtml: () => '', printCss: () => '',
        applyCustomLayout: () => '', hideBrokenPrintImages: noop, bootSortableTables: noop,
    };
    new Function('window', 'document', ...Object.keys(stubs), body)(window, doc, ...Object.values(stubs));
    doc.getElementById('pt-new').click();
    ok('print templates: a freshly opened editor is not "changed"', !U.anyDirty());
    doc.querySelector('#pt-palette button').click();
    ok('print templates: a block click counts as a change', U.anyDirty() && leavingWarns());
    ok('print templates: the hidden field holds the block', doc.getElementById('pt-blocks-json').value.includes('"title"'));
}

/* ---- 2. The songbook Edit box warns, and late filling is not a change ---- */
{
    const src = page('songbooks.php');
    const body = scripts(src).find((s) => s.includes('function openEditModal'));
    const tag = (src.match(/<form\b[^>]*id="songbook-edit-form"[^>]*>/) || [])[0] || '';
    ok('songbooks: the edit form is armed', /\sdata-unsaved(?=\s)/.test(tag) && !tag.includes('data-unsaved="off"'), tag);
    doc.body.innerHTML = `<div id="editModal"><form id="songbook-edit-form" method="post" data-unsaved>
        <input type="hidden" name="id" id="edit-id"><input name="name" id="edit-name">
        <div id="pick"><input class="ietf-picker-language" id="pl"><input type="hidden" class="ietf-picker-language-code">
        <input class="ietf-picker-script"><input type="hidden" class="ietf-picker-script-code">
        <input class="ietf-picker-region"><input type="hidden" class="ietf-picker-region-code">
        <input type="hidden" class="ietf-tag-output" name="language"></div></form></div>`;
    ensureIds([...body.matchAll(/getElementById\('([a-z0-9-]+)'\)/g)].map((m) => m[1]));
    U._resetUnsaved();
    U.armDocument(doc, window);
    const surface = doc.getElementById('editModal');
    let shown = 0;
    const inst = { show: () => { shown++; surface.dispatchEvent(new window.Event('shown.bs.modal')); }, hide: noop };
    window.bootstrap = { Modal: { getOrCreateInstance: () => inst, getInstance: () => inst } };
    window.iHymnsEditGuard = G;
    /* The real picker; only the server's answers are made up, each after its own delay. */
    const names = { fr: ['French', 80], en: ['English', 10], de: ['German', 60] };
    const answer = async (url) => {
        const code = new URL(String(url), 'http://localhost').searchParams.get('q');
        const [name, ms] = names[code];
        await wait(ms);
        return { ok: true, status: 200, json: async () => ({ suggestions: [{ code, name }] }) };
    };
    window.fetch = answer;
    Object.defineProperty(globalThis, 'fetch', { value: answer, configurable: true, writable: true });
    const P = await import(pathToFileURL(path.join(PUB, 'js', 'modules', 'ietf-language-picker.js')).href);
    window.editIetfPicker = P.bootIetfLanguagePicker(doc.getElementById('pick'));
    const open = new Function('window', 'document', 'bootstrap', 'Event', 'setTimeout', `${body}\nreturn openEditModal;`)(
        window, doc, window.bootstrap, window.Event, setTimeout);
    const lang = () => [doc.getElementById('pl').value, doc.querySelector('.ietf-tag-output').value].join('|');
    const book = (id, language) => ({ id, abbreviation: 'B' + id, name: 'Book ' + id, language, song_count: 0 });

    open(book(1, 'fr'));
    ok('songbooks: the box opens at once', shown === 1);
    ok('songbooks: its language is held before the lookup answers', doc.querySelector('.ietf-tag-output').value === 'fr', lang());
    open(book(2, 'en'));
    await wait(150);
    ok('songbooks: a late answer for the first book is ignored', lang() === 'English|en', lang());
    ok('songbooks: late filling is not a change', !U.anyDirty());

    open(book(3, 'de'));
    const box = doc.getElementById('pl');
    box.value = 'Welsh';
    doc.querySelector('.ietf-picker-language-code').value = '';   /* as the real typeahead does on hand editing */
    box.dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(100);
    ok('songbooks: what was typed meanwhile is not wiped', box.value === 'Welsh', lang());
    ok('songbooks: and it counts as a change', U.anyDirty());

    open(book(4, 'en'));
    await wait(40);
    doc.getElementById('edit-name').value = 'Book, renamed';
    ok('songbooks: typing is a change', U.anyDirty() && leavingWarns());
    const hide = new window.Event('hide.bs.modal', { cancelable: true });
    surface.dispatchEvent(hide);
    ok('songbooks: Cancel, the X and Escape ask first', hide.defaultPrevented);
    await wait(10);
    doc.querySelectorAll('.modal, dialog').forEach((n) => n.remove());
}

/* ---- 3. The browser refuses a save: still warned, and no later jump to the old link ---- */
{
    doc.body.innerHTML = '<form id="f" method="post" data-unsaved><input name="n" required></form>';
    U._resetUnsaved();
    U.armDocument(doc, window);
    const form = doc.getElementById('f');
    form.elements.n.value = 'x'; U.rebaseline(form); form.elements.n.value = '';
    window.sessionStorage.setItem(U.CONTINUE_KEY, JSON.stringify({ to: '/manage/old', at: Date.now() }));
    const src = U.trackForm(form, { id: 'f' });
    form.elements.n.value = 'y'; U.rebaseline(form); form.elements.n.value = '';
    await src.save();
    ok('a save the browser refuses drops the "go to this link" note', window.sessionStorage.getItem(U.CONTINUE_KEY) === null);
    ok('and leaving still warns', leavingWarns());
}

/* ---- 4. A refused save puts the typed values back ---- */
{
    doc.body.innerHTML = `<form method="post" id="other" data-unsaved><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="1"><input name="title" value="one"></form>
        <div class="collapse"><form method="post" id="two" data-unsaved><input type="hidden" name="csrf_token" value="t"><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="2">
        <input name="title" value="stored"><textarea name="description">stored</textarea><select name="kind"><option value="a" selected>a</option><option value="b">b</option></select>
        <input type="checkbox" name="covers[]" value="x" checked><input type="checkbox" name="covers[]" value="y"></form></div>`;
    U._resetUnsaved();
    U.armDocument(doc, window);
    const form = R.refillForm({ error: '<b>Taken</b>', fields: [['action', 'update'], ['id', '2'], ['title', 'typed'],
        ['description', 'typed words'], ['kind', 'b'], ['covers[]', 'y']] }, doc);
    ok('the form with the same hidden fields is chosen', form?.id === 'two' && doc.querySelector('#other [name=title]').value === 'one');
    ok('typed values come back', form.elements.title.value === 'typed' && form.elements.description.value === 'typed words' && form.elements.kind.value === 'b');
    ok('ticks come back', !form.querySelector('[value="x"]').checked && form.querySelector('[value="y"]').checked);
    const note = form.querySelector('[data-refill-note]');
    ok('the message is beside it, as text', note?.textContent === '<b>Taken</b>' && note.children.length === 0);
    ok('its closed section is opened', form.parentElement.classList.contains('show'));
    ok('what was put back counts as unsaved', U.anyDirty());

    doc.body.innerHTML = `<button data-refill-open="update:7" id="b"></button><form method="post" id="lt"><input type="hidden" name="action" id="a" value="create"><input type="hidden" name="id" id="i" value=""><input name="label"></form>`;
    doc.getElementById('b').addEventListener('click', () => { doc.getElementById('a').value = 'update'; doc.getElementById('i').value = '7'; });
    const lt = R.refillForm({ error: 'no', fields: [['action', 'update'], ['id', '7'], ['label', 'typed']] }, doc);
    ok('a form filled by script is opened for its record first', lt?.elements.label.value === 'typed');
    ok('and the Licence Types edit button is marked', page('licence-types.php').includes('data-refill-open="update:'));
}

/* ---- 5. A refused save writes nothing it should not ---- */
{
    const remove = (song) => `<form method="post" id="rm-${song}"><input type="hidden" name="action" value="remove_member">
        <input type="hidden" name="catalogue_id" value="4"><input type="hidden" name="song_id" value="${song}"></form>`;
    doc.body.innerHTML = remove('S1') + remove('S2');
    R.refillForm({ error: 'no', fields: [['action', 'remove_member'], ['catalogue_id', '4'], ['song_id', 'S2']] }, doc);
    ok('a refused Remove leaves the other Remove buttons alone', doc.querySelector('#rm-S1 [name=song_id]').value === 'S1');

    doc.body.innerHTML = '<form method="post"><input type="hidden" name="action" value="x"><input type="hidden" name="extra" value="stored"></form>';
    const none = R.refillForm({ error: 'no', fields: [['action', 'x'], ['extra', 'posted']] }, doc);
    ok('with nothing a person types, nothing is written', none === null && doc.querySelector('[name=extra]').value === 'stored');

    doc.body.innerHTML = `<form method="post"><input type="hidden" name="action" value="update"><input name="name" value="n">
        <details id="adv"><summary>Edit slug (advanced)</summary><input name="slug" value="old"></details>
        <details id="untouched"><input name="note" value="same"></details></form>`;
    R.refillForm({ error: 'That slug is already in use.', fields: [['action', 'update'], ['name', 'n'], ['slug', 'taken'], ['note', 'same']] }, doc);
    ok('a closed section holding a refused field is opened', doc.getElementById('adv').open);
    ok('other closed sections stay closed', !doc.getElementById('untouched').open);
}

/* ---- 6. Licence Types: the refusal message goes when a licence is opened ---- */
{
    const script = scripts(page('licence-types.php')).find((s) => s.includes('function toCreate'));
    doc.body.innerHTML = `<button class="lt-edit" data-lt='{"id":8,"key":"b","label":"B"}'></button>
        <h2 id="lt-form-title"></h2><form id="lt-form"><div data-refill-note>refused</div></form>`;
    ensureIds([...script.matchAll(/getElementById\('([a-z0-9-]+)'\)/g)].map((m) => m[1]).filter((id) => id !== 'lt-form'));
    window.Element.prototype.scrollIntoView = () => {};
    new Function('window', 'document', script)(window, doc);
    doc.dispatchEvent(new window.Event('DOMContentLoaded'));
    doc.querySelector('.lt-edit').click();
    ok('opening a licence clears the refusal message', !doc.querySelector('[data-refill-note]'));
}

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
