/**
 * tests/test-book-import-screen.js — the "Import a book" page in a pretend browser (#1766 step 4)
 *
 * ELI5: the real script is run against the real page's markup with a pretend server, and
 * pressed like a person would. The tick must be given before a check is recorded; reading asks
 * again until it is done, waits when told to, and gives up after failures; and nothing from the
 * Archive is put on the page as markup.
 *
 * Mutation-proven: record the check without the tick; drop the wait after `busy`; keep asking
 * after `borrow_only`.
 *
 *   node tests/test-book-import-screen.js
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
    .replace(/<\?php\s+\$idPrefix = 'bimport';[\s\S]*?\?>/, '@@PICKER@@')).replace('@@PICKER@@', picker);

/* ------------------------------------------------------------------ the pretend server */
let sent = [];
let view;
let steps = [];
let lookReply;
let clearPreview;
let bookReply = { status: 200, data: {} };
let offline = [];   /* actions that get no answer at all */
const freshView = () => ({
    source: { sourceId: 7, kind: 'ia', item: 'mybook', title: '<img src=x onerror=alert(1)>', partLabel: '', creator: 'A', publisher: null,
        published: '1890', url: 'https://archive.org/details/mybook', pages: 3, language: null },
    songbook: null, songbooks: [{ id: 2, abbr: 'INV', name: 'Invented', hidden: true }],
    check: null, runs: [], counts: {}, toCheck: 0, version: 4, wordsVisibleToEveryone: true,
});
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const url = new URL(String(input), 'http://site.test');
    const action = url.searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    sent.push({ action, body, headers: new Headers(init.headers || {}) });
    if (offline.includes(action)) throw new TypeError('network');
    switch (action) {
        case 'admin_import_source': return reply(200, structuredClone(view));
        case 'admin_import_sources': return reply(200, { sources: [{ sourceId: 7, title: 'Invented Hymns', partLabel: 'Vol. 1', songbook: null, counts: { waiting: 3 }, reading: false, checked: true }] });
        case 'admin_import_look': return lookReply;
        case 'admin_import_clear_preview': return reply(clearPreview.status, clearPreview.data);
        case 'admin_import_clear': return reply(200, { songsKept: ['INV-0001'], filesNotRemoved: 0 });
        case 'admin_import_search': return reply(200, { total: 1, page: 1, books: [{ item: 'lent', title: 'Lent Hymns', lendingOnly: true, sourceId: null }] });
        case 'admin_import_check':
            view.check = { kind: body.kind, madeBy: 'Curator', madeAt: '2026-12-31 10:00:00', evidenceText: '', reason: body.reason };
            return reply(200, { checkId: 1 });
        case 'admin_import_read_start':
            view.runs = [{ runId: 11, status: 'running', pagesDone: 0, errorText: null, dropped: null }];
            return reply(200, { runId: 11, created: true });
        case 'admin_import_source_book':
            if (bookReply.status === 200) view.songbook = view.songbooks.find((b) => b.id === body.songbookId);
            return reply(bookReply.status, bookReply.data);
        case 'admin_songbook_create':
            view.songbooks.push({ id: 9, abbr: body.abbreviation, name: body.name, hidden: true });
            return reply(200, { id: 9 });
        case 'admin_import_read_next': {
            const next = steps.shift();
            if (next.gate) await next.gate;
            if (next.data.stage === 'done') {
                view.runs = [{ runId: 11, status: 'finished', pagesDone: 0, errorText: null, dropped: { short: 2, long: 0, overLimit: 0, pages: [97] } }];
                view.counts = { waiting: 3 };
            }
            return reply(next.status, next.data);
        }
        case 'admin_import_read_stop': view.runs[0].status = 'cancelled'; return reply(200, {});
        default: return reply(404, {});
    }
};

/* ------------------------------------------------------------------ the pretend browser */
let waits = [];
let run = 0;
const settle = async () => { for (let i = 0; i < 40; i++) await new Promise((r) => setImmediate(r)); };
async function open(source) {
    const dom = new JSDOM('<!DOCTYPE html><body>' + container.replace(/data-source=""/, `data-source="${source}"`) + '</body>',
        { url: 'http://site.test/manage/book-import' });
    const w = dom.window;
    w.confirm = () => true;
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'sessionStorage', 'MutationObserver', 'CustomEvent', 'location', 'FormData']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setImmediate(f);
    w.setTimeout = (f, ms) => { waits.push(ms); setImmediate(f); return 0; };
    Object.defineProperty(w, 'crypto', { value: { randomUUID: () => '11111111-0000-0000-0000-000000000009' }, configurable: true });
    w.fetch = globalThis.fetch = fakeFetch;
    sent = []; waits = [];
    await import('../appWeb/public_html/js/modules/book-import.js?run=' + (++run));
    await settle();
    return w.document;
}
const $ = (doc, sel) => doc.querySelector(sel);
const press = async (node) => { node.click(); await settle(); };
const button = (doc, label) => [...doc.querySelectorAll('button')].find((b) => b.textContent === label);
const calls = (action) => sent.filter((c) => c.action === action);
const status = (doc) => $(doc, '#bi-status').textContent;

/* ------------------------------------------------------------------ finding */
let doc = await open('0');
eq('the books in the inbox are listed', [...doc.querySelectorAll('#bi-inbox tbody td')].map((c) => c.textContent),
    ['Invented Hymns, Vol. 1', 'Not chosen', '3 waiting', 'Checked']);
const find = async (words) => {
    $(doc, '#bi-words').value = words;
    $(doc, '#bi-search').dispatchEvent(new doc.defaultView.Event('submit', { cancelable: true }));
    await settle();
};
lookReply = reply(502, { reason: 'archive_unreachable' });
await find('mybook');
eq('one word that cannot be looked up is searched for', [calls('admin_import_look').length, calls('admin_import_search').length], [1, 1]);
eq('a lending-only book has its sentence and no button',
    [$(doc, '#bi-results').textContent.includes('only lends this book'), !!button(doc, 'Add to the inbox')], [true, false]);
lookReply = reply(422, { reason: 'borrow_only', error: 'Lent only.' });
await find('https://archive.org/details/lent');
eq('a refused link is not searched for', [calls('admin_import_search').length, status(doc)], [1, 'Lent only.']);

/* ------------------------------------------------------------------ one book */
view = freshView();
doc = await open('7');
eq('the Archive\'s title is text, never markup', [$(doc, '#bi-about-facts img'), $(doc, '#bi-about-facts').textContent.includes('<img')], [null, true]);
eq('reading waits for the check', [$(doc, '#bi-read').hidden, $(doc, '#bi-read-wait').textContent], [true, 'This waits for the check in part 3.']);
eq('everyone-can-read warning shown', $(doc, '#bi-check').textContent.includes('Everyone who visits the website'), true);
const record = button(doc, 'Record this check');
eq('no check without the tick', record.disabled, true);
await press(record);
eq('and nothing is sent', calls('admin_import_check').length, 0);
$(doc, '#bi-tick').checked = true;
$(doc, '#bi-tick').dispatchEvent(new doc.defaultView.Event('change'));
await press(record);
eq('the check is sent with the tick', calls('admin_import_check')[0].body, { sourceId: 7, kind: 'checked', ticked: true, reason: '' });
eq('who checked is shown', $(doc, '#bi-check').textContent.includes('Checked by Curator'), true);
eq('now it can be read', $(doc, '#bi-read').hidden, false);
eq('writes say they are same-origin', calls('admin_import_check')[0].headers.get('X-Requested-With'), 'XMLHttpRequest');

steps = [
    { status: 200, data: { stage: 'download', done: 1, total: 2 } },
    { status: 409, data: { reason: 'busy' } },
    { status: 502, data: { reason: 'archive_unreachable' } },
    { status: 200, data: { stage: 'done', done: 3, total: 3 } },
];
await press($(doc, '#bi-read'));
eq('it asks until done', calls('admin_import_read_next').length, 4);
eq('it waited as told', waits, [3000, 5000]);
eq('it says so at the end', status(doc), 'The book has been read.');
eq('the bar is full', $(doc, '#bi-progress').getAttribute('aria-valuenow'), '100');
eq('dropped pieces and no page positions are said', [
    $(doc, '#bi-read-result').textContent.includes('2 pieces on 1 page (97) were not turned into songs.'),
    $(doc, '#bi-read-result').textContent.includes('pictures cannot be shown'),
], [true, true]);

view = freshView();
view.check = { kind: 'checked', madeBy: 'Curator', madeAt: '2026-12-31 10:00:00', evidenceText: '' };
doc = await open('7');
steps = [{ status: 422, data: { reason: 'borrow_only', error: 'Now lent only.' } }];
await press($(doc, '#bi-read'));
eq('a book now lent stops at once', [calls('admin_import_read_next').length, status(doc)], [1, 'Now lent only.']);
eq('an open reading offers Carry on and Stop', [$(doc, '#bi-carry-on').hidden, $(doc, '#bi-stop').hidden, $(doc, '#bi-read').hidden], [false, false, true]);
await press($(doc, '#bi-stop'));
eq('Stop ends it on the server', calls('admin_import_read_stop')[0].body, { runId: 11 });

view = freshView();
view.check = { kind: 'checked', madeBy: 'Curator', madeAt: '2026-12-31 10:00:00', evidenceText: '' };
view.counts = { accepted: 2 };
doc = await open('7');
await press(button(doc, 'Take back this check'));
eq('taking back needs a reason', calls('admin_import_check').length, 0);
$(doc, '#bi-withdraw-reason').value = 'Wrong edition';
await press(button(doc, 'Take back this check'));
eq('it is sent with the reason', calls('admin_import_check')[0].body, { sourceId: 7, kind: 'withdrawn', ticked: false, reason: 'Wrong edition' });
eq('and says how many were already accepted', status(doc).includes('2 songs from this book had already been accepted'), true);

/* ------------------------------------------------------------------ while a book is being read */
const gated = (status, data) => {
    let open_;
    const gate = new Promise((r) => { open_ = r; });
    return { status, data, gate, answer: async () => { open_(); await settle(); } };
};
const checkedView = () => Object.assign(freshView(), {
    check: { kind: 'checked', madeBy: 'Curator', madeAt: '2026-12-31 10:00:00', evidenceText: '' },
    songbooks: [{ id: 2, abbr: 'INV', name: 'Invented', hidden: true }, { id: 3, abbr: 'OTH', name: 'Other', hidden: false }],
});
const doneStep = { stage: 'done', done: 3, total: 3 };

view = checkedView();
doc = await open('7');
let slow = gated(200, { stage: 'download', done: 1, total: 2 });
const rest = gated(200, doneStep);
steps = [slow, rest];
await press($(doc, '#bi-read'));
$(doc, '#bi-songbook').value = '2';
await press($(doc, '#bi-songbook-use'));
eq('a songbook can be chosen during a reading', calls('admin_import_source_book').map((c) => c.body.songbookId), [2]);
await slow.answer();
eq('and the reading does not wipe what was said', status(doc), 'Songbook chosen.');
$(doc, '#bi-songbook').value = '3';   /* picked, not yet used */
await rest.answer();
eq('the end of the reading keeps the songbook picked', $(doc, '#bi-songbook').value, '3');

view = checkedView();
doc = await open('7');
slow = gated(200, { stage: 'download', done: 1, total: 2 });
steps = [slow];
await press($(doc, '#bi-read'));
$(doc, '#bi-withdraw-reason').value = 'Wrong edition';
await press(button(doc, 'Take back this check'));
eq('a check can be taken back during a reading', calls('admin_import_check').map((c) => c.body.kind), ['withdrawn']);
const said = status(doc);
await slow.answer();
eq('which ends the asking and keeps what was said', [calls('admin_import_read_next').length, status(doc)], [1, said]);

/* ------------------------------------------------------------------ Stop, then Read, before the old request returns */
view = checkedView();
doc = await open('7');
slow = gated(409, { reason: 'run_closed', error: 'That reading has already ended.' });
const fresh = gated(200, { stage: 'download', done: 1, total: 2 });
steps = [slow, fresh, { status: 200, data: doneStep }];
await press($(doc, '#bi-read'));
await press($(doc, '#bi-stop'));
await press($(doc, '#bi-read'));
await slow.answer();
await fresh.answer();
eq('the old asking does not end the new reading', [calls('admin_import_read_next').length, status(doc)], [3, 'The book has been read.']);

/* ------------------------------------------------------------------ recovering from trouble (#2551) */
view = checkedView();
doc = await open('7');
let back = gated(200, { stage: 'download', done: 1, total: 2 });
let last = gated(200, doneStep);
steps = [{ status: 502, data: { reason: 'archive_unreachable', error: 'No answer.' } }, back, last];
await press($(doc, '#bi-read'));
$(doc, '#bi-songbook').value = '2';
await press($(doc, '#bi-songbook-use'));
await back.answer();
eq('recovering keeps what another button said', status(doc), 'Songbook chosen.');
await last.answer();

view = checkedView();
doc = await open('7');
back = gated(200, { stage: 'download', done: 1, total: 2 });
last = gated(200, doneStep);
steps = [{ status: 502, data: { reason: 'archive_unreachable', error: 'No answer.' } }, back, last];
await press($(doc, '#bi-read'));
const troubled = status(doc);
await back.answer();
eq('recovering clears its own trouble message', [troubled !== '', status(doc)], [true, '']);
$(doc, '#bi-withdraw-reason').value = 'Wrong ed';
$(doc, '#bi-withdraw-reason').focus();
$(doc, '#bi-withdraw-reason').setSelectionRange(3, 3);
await last.answer();
eq('the end of a reading leaves the cursor in the reason box',
    [doc.activeElement?.id, $(doc, '#bi-withdraw-reason').value, $(doc, '#bi-withdraw-reason').selectionStart], ['bi-withdraw-reason', 'Wrong ed', 3]);

view = checkedView();
doc = await open('7');
offline = ['admin_import_source_book', 'admin_import_source'];
$(doc, '#bi-new-name').value = 'Fresh Songs';
$(doc, '#bi-new-abbr').value = 'FS';
await press($(doc, '#bi-new-make'));
eq('a songbook made as the connection dropped is still listed and picked',
    [$(doc, '#bi-songbook').value, $(doc, '#bi-songbook').selectedOptions[0]?.textContent], ['9', 'Fresh Songs (FS), hidden']);
offline = [];

/* ------------------------------------------------------------------ made, but not chosen */
view = checkedView();
doc = await open('7');
bookReply = { status: 409, data: { reason: 'changed_elsewhere', error: 'Someone else changed this book.' } };
$(doc, '#bi-new-name').value = 'Fresh Songs';
$(doc, '#bi-new-abbr').value = 'FS';
await press($(doc, '#bi-new-make'));
eq('a songbook that was made but not chosen is in the list and picked',
    [$(doc, '#bi-songbook').value, status(doc)], ['9', 'The songbook was made but not chosen. Someone else changed this book.']);
bookReply = { status: 200, data: {} };

/* ------------------------------------------------------------------ removing a withdrawn book's words */
view = Object.assign(freshView(), { check: { kind: 'withdrawn', madeBy: 'Curator', madeAt: '2026-12-31 10:00:00', evidenceText: '', reason: 'wrong' } });
clearPreview = { status: 200, data: { fingerprint: 'f'.repeat(64), songsKept: ['INV-0001'], pictures: 2, pictureBytes: 2097152, pagesOfWords: 3, undecidedSongs: 4, decidedSongs: 1, corrections: 2, filesLeftOver: 0 } };
doc = await open('7');
let asked = '';
doc.defaultView.confirm = (text) => { asked = text; return false; };
await press(button(doc, 'Remove its words and pictures'));
eq('the counts are shown before anything is removed', [asked.includes('2 page pictures (2.0 MB)'), asked.includes('4 songs nobody has decided on (including any set aside, with the edits saved on them)'),
    asked.includes('1 song already accepted stays in its songbook and is not changed.'), calls('admin_import_clear').length], [true, true, true, 0]);
eq('and the corrections whose proposed words go', asked.includes('the proposed words of 2 corrections'), true);
doc.defaultView.confirm = () => true;
await press(button(doc, 'Remove its words and pictures'));
eq('saying yes removes what was shown', calls('admin_import_clear')[0]?.body, { sourceId: 7, fingerprint: 'f'.repeat(64) });
eq('and says the accepted song stays', status(doc), 'Removed. 1 song already accepted stays in its songbook and is not changed.');

clearPreview = { status: 409, data: { reason: 'reading', error: 'The book is still being read. Press Stop first.' } };
await press(button(doc, 'Remove its words and pictures'));
eq('a refusal is said and nothing is sent', [status(doc), calls('admin_import_clear').length], ['The book is still being read. Press Stop first.', 1]);

clearPreview = { status: 200, data: { fingerprint: 'e'.repeat(64), songsKept: [], pictures: 0, pictureBytes: 0, pagesOfWords: 0, undecidedSongs: 0, decidedSongs: 0, filesLeftOver: 0 } };
await press(button(doc, 'Remove its words and pictures'));
eq('with nothing left it says so', [status(doc), calls('admin_import_clear').length], ['There is nothing left to remove. No songs from this book are in a songbook.', 1]);

view = checkedView();
doc = await open('7');
eq('there is no such button while the book is checked', button(doc, 'Remove its words and pictures') === undefined || button(doc, 'Remove its words and pictures') === null, true);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
