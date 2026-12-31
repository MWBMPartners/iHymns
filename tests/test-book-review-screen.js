/**
 * tests/test-book-review-screen.js — reviewing a song read from a book, in a pretend browser
 * (#1766 step 5a)
 *
 * ELI5: the real script is run against the real page's markup with a pretend server, and pressed
 * like a person would. Nothing is saved or accepted until a button is pressed, edits are saved
 * before an accept, a second different hymn with the same title is asked about, and nothing read
 * from the book is put on the page as markup.
 *
 * Mutation-proven: accept without saving the edits; send confirmDifferent on the first press;
 * put a title on the page with innerHTML.
 *
 *   node tests/test-book-review-screen.js
 */
import { JSDOM } from 'jsdom';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const WEB = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

/* The page's own markup, with the PHP taken out, so the ids cannot drift from the script's. */
const noPhp = (s) => s.replace(/<\?(php|=)[\s\S]*?\?>/g, '');
const page = fs.readFileSync(path.join(WEB, 'manage', 'book-import.php'), 'utf8');
const picker = noPhp(fs.readFileSync(path.join(WEB, 'manage', 'includes', 'partials', 'ietf-language-picker.php'), 'utf8'));
const container = noPhp(page.slice(page.indexOf('<div class="container-admin py-4" id="book-import"'), page.indexOf('<!-- The shared search box'))
    .replace(/<\?php\s+\$idPrefix = 'breview';[\s\S]*?\?>/, '@@PICKER@@')).replace('@@PICKER@@', picker);

/* ------------------------------------------------------------------ the pretend server */
const EVIL = '<img src=x onerror=alert(1)>';
let sent = [];
let answers = {};
let itemView;
const freshItem = () => ({
    item: {
        itemId: 5, version: 2, state: 'waiting', printedNumber: '12', pageStart: 41, pageEnd: 42, machineTitle: 'An lnvented Hymn',
        draft: { title: EVIL, number: 12, language: 'und', components: [{ id: 'a', type: 'verse', number: 1, lines: ['first line', 'second lirie'] }] },
        hints: { writers: ['A Writer'], tunes: [] }, flags: ['verse_gap'], leftOut: ['Copyright line'], doubtful: ['lirie'],
        note: null, decidedBy: null, decidedAt: null, songId: null,
    },
    source: { sourceId: 7, title: 'Invented Hymns', open: true },
    songbook: { id: 2, abbr: 'INV', name: 'Invented', hidden: true }, switchedOnEarly: false, match: null,
    pages: [{ page: 41, fileId: 3, canFetch: true, boxes: [{ word: 'lirie', left: 100, top: 200, width: 300, height: 50 }] }, { page: 42, fileId: null, canFetch: true, boxes: [] }],
    previous: null, next: 6, nextWaiting: 6,
});
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const url = new URL(String(input), 'http://site.test');
    const action = url.searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    sent.push({ action, body, query: Object.fromEntries(url.searchParams), headers: new Headers(init.headers || {}) });
    if (answers[action]?.length) return answers[action].shift();
    switch (action) {
        case 'admin_import_item': return reply(200, structuredClone(itemView));
        case 'admin_import_item_edit': return reply(200, { version: body.version + 1 });
        case 'admin_import_item_accept': return reply(200, { songId: 'INV-0012' });
        case 'admin_import_page_picture': return reply(200, { fileId: 8 });
        case 'admin_import_items': return reply(200, {
            items: [{ itemId: 5, number: 12, printedNumber: '12', title: EVIL, firstLine: 'first line', pageStart: 41, state: 'waiting', flags: ['verse_gap'] }],
            next: url.searchParams.get('after') === '0' ? 5 : null, show: 'waiting', source: { sourceId: 7, title: 'Invented Hymns' },
            songbook: null, switchedOnEarly: true, counts: { waiting: 1 },
        });
        default: return reply(200, { suggestions: [] });
    }
};

/* ------------------------------------------------------------------ the pretend browser */
let run = 0;
let went = [];
let sources = [];
const dirty = () => sources.filter((src) => src.isDirty()).map((src) => src.id);
const settle = async () => { for (let i = 0; i < 60; i++) await new Promise((r) => setImmediate(r)); };
async function open(attributes) {
    let html = container.replace(/data-source=""/, 'data-source="7"');
    html = html.replace(/data-item=""/, `data-item="${attributes.item || 0}"`).replace(/data-show="[^"]*"/, `data-show="${attributes.show || ''}"`);
    const dom = new JSDOM('<!DOCTYPE html><body><script type="application/json" id="ihymns-save-policy">{"userId":4}</script>' + html + '</body>',
        { url: 'http://site.test/manage/book-import' });
    const w = dom.window;
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'sessionStorage', 'MutationObserver', 'CustomEvent', 'FormData']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setImmediate(f);
    w.setTimeout = (f) => { setImmediate(f); return 0; };
    w.fetch = globalThis.fetch = fakeFetch;
    went = [];
    /* The shared "unsaved changes" warning: keep what the screen tells it. */
    sources = [];
    w.iHymnsUnsaved = { registerSource: (src) => sources.push(src) };
    /* jsdom cannot navigate: stand in for the one call the script makes. */
    const win = new Proxy(w, { get: (t, k) => (k === 'location' ? { assign: (u) => went.push(u) } : (typeof t[k] === 'function' ? t[k].bind(t) : t[k])) });
    Object.defineProperty(globalThis, 'window', { value: win, configurable: true, writable: true });
    sent = [];
    await import('../appWeb/public_html/js/modules/book-review.js?run=' + (++run));
    await settle();
    return w.document;
}
const $ = (doc, sel) => doc.querySelector(sel);
const press = async (node) => { node.click(); await settle(); };
const button = (doc, label) => [...doc.querySelectorAll('button')].find((b) => b.textContent === label);
const writes = () => sent.filter((c) => c.body);
const status = (doc) => $(doc, '#bi-status').textContent;
const type = (doc, sel, value) => { const n = $(doc, sel); n.value = value; n.dispatchEvent(new doc.defaultView.Event('input', { bubbles: true })); };

itemView = freshItem();
let doc = await open({ item: 5 });
eq('nothing is written by opening a song', writes().filter((c) => c.action !== 'admin_import_page_picture'), []);
eq('the title is put in the box as text', [$(doc, '#br-title').value, doc.querySelectorAll('img[src="x"]').length], [EVIL, 0]);
eq('what was first read is shown', $(doc, '#br-as-read').textContent, 'As read: An lnvented Hymn');
eq('the reason to look is a sentence', /verse number is missing/.test($(doc, '#br-head').textContent), true);
eq('the picture comes from the staff file address', $(doc, '#br-pages img').getAttribute('src'), '/manage/import-file?id=3');
eq('the picture has words for a screen reader', $(doc, '#br-pages img').alt, 'Page 41 of the book');
eq('a doubtful word is boxed, in hundredths of the picture', [$(doc, '.br-box').style.left, $(doc, '.br-box').style.width], ['1%', '3%']);
await press($(doc, '.br-doubt'));
const words = $(doc, '#br-words-1');
eq('pressing a doubtful word selects it in the words', words.value.slice(words.selectionStart, words.selectionEnd), 'lirie');
eq('a name read from the page is not ticked', $(doc, '#br-writer-1-ok').checked, false);
eq('there is no accept-all button', [...doc.querySelectorAll('button')].filter((b) => /all/i.test(b.textContent)).length, 0);

await press(button(doc, 'Next page'));
eq('a page with no saved picture is fetched only when shown', sent.filter((c) => c.action === 'admin_import_page_picture').map((c) => c.body), [{ sourceId: 7, page: 42 }]);

type(doc, '#br-words-1', 'first line\nsecond line');
eq('the button says it will save first', $(doc, '#br-accept').textContent, 'Save and accept');
sent = [];
answers.admin_import_item_accept = [reply(409, { reason: 'same_title', existingSongId: 'INV-0001', error: 'x' })];
await press($(doc, '#br-accept'));
eq('accept saves the edits first', writes().map((c) => c.action), ['admin_import_item_edit', 'admin_import_item_accept']);
eq('the saved words are the typed ones; the unticked name is left out',
    [writes()[0].body.draft.components[0].lines, writes()[0].body.draft.credits, writes()[0].body.version], [['first line', 'second line'], undefined, 2]);
eq('writes carry the header the server asks for', writes()[0].headers.get('X-Requested-With'), 'XMLHttpRequest');
eq('the first accept does not claim the hymn is different', [writes()[1].body.confirmDifferent, writes()[1].body.version], [false, 3]);
eq('the song with the same title is linked', $(doc, '#br-refusal a').getAttribute('href'), '/manage/editor/?song=INV-0001');
eq('nothing has moved on', went, []);
sent = [];
await press(button(doc, 'Yes, it is a different hymn: accept it'));
eq('the person can say it is different', writes().map((c) => [c.action, c.body.confirmDifferent]), [['admin_import_item_accept', true]]);
eq('then the next waiting song opens', went, ['/manage/book-import?source=7&item=6']);

itemView = freshItem();
doc = await open({ item: 5 });
sent = [];
await press(button(doc, 'Turn this song down'));
eq('turning down needs a reason', writes().filter((c) => c.action === 'admin_import_item_reject'), []);
type(doc, '#br-note', 'Not a hymn');
await press(button(doc, 'Turn this song down'));
eq('turned down with the reason', writes().filter((c) => c.action === 'admin_import_item_reject').map((c) => c.body), [{ itemId: 5, version: 2, note: 'Not a hymn' }]);

doc = await open({ item: 5 });
type(doc, '#br-title', 'A title typed here');
answers.admin_import_item_edit = [reply(409, { reason: 'changed_elsewhere', error: 'x' })];
await press($(doc, '#br-save'));
eq('a newer version is reported and the typing kept', [/Someone else changed/.test(status(doc)), $(doc, '#br-title').value,
    [...Array(doc.defaultView.localStorage.length)].map((_, i) => doc.defaultView.localStorage.key(i)).some((k) => doc.defaultView.localStorage.getItem(k).includes('A title typed here'))],
    [true, 'A title typed here', true]);

itemView = freshItem();
itemView.item.state = 'accepted';
itemView.item.songId = 'INV-0012';
itemView.switchedOnEarly = true;
doc = await open({ item: 5 });
eq('an accepted song cannot be edited or decided', [$(doc, '#br-title').disabled, $(doc, '#br-words-1').readOnly, $(doc, '#br-save'), $(doc, '#br-accept'), $(doc, '#br-add-section').hidden],
    [true, true, null, null, true]);
eq('a book switched on early is warned about', /switched on before the import was finished/.test($(doc, '#br-head').textContent), true);

/* ------------------------------------------------------------------ joining, splitting, correcting */
itemView = freshItem();
itemView.item.draft.title = 'Plain';
itemView.item.draft.components = [{ type: 'verse', number: 1, lines: ['one', 'two'] }, { type: 'chorus', number: 0, lines: ['three'] }];
itemView.after = { itemId: 6, version: 4, title: 'Next one' };
itemView.match = { songId: 'INV-0001', title: 'Old', number: 1, sections: [{ id: 31, type: 'chorus', number: 0, lines: ['x'] }, { id: 30, type: 'verse', number: 1, lines: ['y'] }] };
doc = await open({ item: 5 });
window.confirm = () => true;
sent = [];
answers.admin_import_item_split = [reply(200, { newItemIds: [8, 9] })];
type(doc, '#br-title', 'Changed');
await press(doc.querySelector('.br-split'));
eq('splitting waits for the save', [writes().length, status(doc)], [0, 'Save your changes first.']);
type(doc, '#br-title', 'Plain');
await press(doc.querySelectorAll('.br-split')[1]);
eq('a split names the section and line', writes().map((c) => [c.action, c.body.section, c.body.line]), [['admin_import_item_split', 1, 0]]);
eq('and opens the first half', went, ['/manage/book-import?source=7&item=8']);

doc = await open({ item: 5 });
window.confirm = () => true;
sent = [];
answers.admin_import_item_join = [reply(200, { itemId: 12 })];
await press([...doc.querySelectorAll('button')].find((b) => b.textContent.startsWith('Join with the one after')));
eq('joining names both songs and their versions', writes().map((c) => c.body), [{ itemId: 5, version: 2, otherId: 6, otherVersion: 4 }]);

doc = await open({ item: 5 });
sent = [];
eq('sections are suggested by kind and number', [...doc.querySelectorAll('.br-pair')].map((n) => n.value), ['30', '31']);
$(doc, '#br-pair-2').value = '';
answers.admin_import_item_correct = [reply(422, { reason: 'repeated_section', section: 1 })];
await press(button(doc, 'Send the correction'));
eq('the pairs are saved before sending', writes().map((c) => c.action), ['admin_import_item_edit', 'admin_import_item_correct']);
eq('each section carries the one it replaces, or says it is new', writes()[0].body.draft.components.map((c) => c.id), [30, null]);
eq('it goes against the matching song', writes()[1].body.songId, 'INV-0001');
eq('a refusal points at its section', doc.querySelectorAll('.br-section')[1].classList.contains('br-refused'), true);

doc = await open({ show: 'waiting' });
eq('the list shows the titles as text', [$(doc, '#br-items a').textContent, doc.querySelectorAll('img').length], ['12. ' + EVIL, 0]);
eq('each song links to itself', $(doc, '#br-items a').getAttribute('href'), '/manage/book-import?source=7&item=5');
eq('the list warns about an early switch-on', /switched on before/.test($(doc, '#br-list').textContent), true);
sent = [];
await press(button(doc, 'More songs'));
eq('more songs are asked for after the last one', sent.map((c) => c.query.after), ['5']);
eq('and added to the list', doc.querySelectorAll('#br-items li').length, 2);

/* ------------------------------------------------------------------ choices made earlier are shown again (#2561) */
const choose = (doc, sel, value) => { const n = $(doc, sel); n.value = value; n.dispatchEvent(new doc.defaultView.Event('change', { bubbles: true })); };
const twoSections = (first, second) => {
    const view = freshItem();
    view.item.draft.title = 'Plain';
    view.item.draft.components = [{ type: 'verse', number: 1, lines: ['one'], ...first }, { type: 'chorus', number: 0, lines: ['two'], ...second }];
    view.match = { songId: 'INV-0001', title: 'Old', number: 1, sections: [{ id: 31, type: 'chorus', number: 0, lines: ['x'] }, { id: 30, type: 'verse', number: 1, lines: ['y'] }] };
    return view;
};
itemView = twoSections({ id: 31 }, { id: null });
doc = await open({ item: 5 });
eq('the sections chosen before are chosen again, and "new" stays new', [...doc.querySelectorAll('.br-pair')].map((n) => n.value), ['31', '']);
itemView = twoSections({ id: null }, { id: 30 });
doc = await open({ item: 5 });
eq('a section already chosen is not suggested a second time', [...doc.querySelectorAll('.br-pair')].map((n) => n.value), ['', '30']);
itemView = twoSections({ id: 999 }, {});
doc = await open({ item: 5 });
eq('a choice the song no longer has falls back to the suggestion', [...doc.querySelectorAll('.br-pair')].map((n) => n.value), ['30', '31']);

/* ------------------------------------------------------------------ the unsaved warning covers the note and the choices (#2561) */
itemView = twoSections({}, {});
doc = await open({ item: 5 });
eq('nothing is unsaved on opening', dirty(), []);
type(doc, '#br-note', 'Not a hymn');
eq('a typed note is unsaved', dirty(), ['br-extras']);
type(doc, '#br-note', '');
eq('an emptied note is not', dirty(), []);
choose(doc, '#br-pair-2', '');
eq('a changed section choice is unsaved', dirty(), ['br-extras']);
sent = [];
const extras = sources.find((src) => src.id === 'br-extras');
eq('Save cannot keep it, and says so', [await extras.save(), writes().length, /Send the correction/.test(status(doc))], [false, 0, true]);
extras.discard();
eq('throwing it away puts the choice back', [$(doc, '#br-pair-2').value, dirty()], ['31', []]);
type(doc, '#br-title', 'Changed');
eq('the song is what Ctrl+S saves when the note is unsaved too', [sources.find((src) => src.id === 'br-item').kind], ['editor']);
type(doc, '#br-title', 'Plain');
type(doc, '#br-note', 'Not a hymn');
await press(button(doc, 'Turn this song down'));
eq('once answered there is nothing left to warn about', [dirty(), went.length], [[], 1]);

/* ------------------------------------------------------------------ a stored picture that has gone missing (#2561) */
itemView = freshItem();
doc = await open({ item: 5 });
sent = [];
$(doc, '#br-pages img').dispatchEvent(new doc.defaultView.Event('error'));
await settle();
eq('a picture that will not load is fetched again', sent.filter((c) => c.action === 'admin_import_page_picture').map((c) => c.body), [{ sourceId: 7, page: 41 }]);
eq('and shown afresh, not from the browser\'s memory', $(doc, '#br-pages img').getAttribute('src'), '/manage/import-file?id=8&again=1');
sent = [];
$(doc, '#br-pages img').dispatchEvent(new doc.defaultView.Event('error'));
await settle();
eq('only once, then it says so', [sent.length, $(doc, '#br-pages img'), /could not be shown/.test($(doc, '#br-pages').textContent)], [0, null, true]);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
