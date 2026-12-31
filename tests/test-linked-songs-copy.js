/**
 * tests/test-linked-songs-copy.js — the Linked songs screen in a pretend browser: choosing,
 * previewing, copying, undoing and the list (#2441 steps 12c and 12d)
 *
 * ELI5: the real screen is run in a pretend browser with a pretend server, and pressed like a
 * person would. Nothing may be copied without a preview; a changed choice throws the preview
 * away; the copy sends exactly what the preview gave; the warning about a song confirmed as out
 * of copyright is shown twice; an undo says what was really put back; and when the connection is
 * lost, the copy is never sent again by itself.
 *
 * DETAILED: js/modules/linked-songs.js runs in jsdom with `fetch` replaced. There is no
 * Bootstrap, so the shared confirm box falls back to window.confirm, which records its words.
 *
 * Mutation-proven: keep the preview after a change; build the undo message from batchStatus;
 * send the copy again after a lost connection; ask before the undo straight after copying; ask for
 * the list from the start on "Check more".
 *
 *   node tests/test-linked-songs-copy.js
 */
import { JSDOM } from 'jsdom';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

/* ------------------------------------------------------------------ the pretend server */
const WARNING = 'BB-1 is confirmed out of copyright (words). It stays confirmed: check that this is still true with these details copied.';
const song = (id, songbook, values) => ({
    songId: id, songbook, number: 1, title: 'A hymn', note: null, fingerprint: 'fp-' + id, unavailable: {},
    values: { writers: [], composers: [], tune: { name: '', id: 0 }, ...values },
    answers: { words: { answer: 'same', from: 'identical' }, music: { answer: 'same', from: 'identical' } },
});
/* The server's suggestion can differ on a later call: it is used only when no source is named. */
let suggest = 'AA-1';
let goneSource = '';     // a source the server no longer accepts
let planWarning = null;  // the planner's "Check:" text on the writers row
const view = (source = suggest) => ({
    ok: true, sourceId: source, suggestedSourceId: suggest,
    songs: { 'AA-1': song('AA-1', 'AA', { writers: ['W'], composers: ['C'] }), 'BB-1': song('BB-1', 'BB', {}) },
    fields: [{ key: 'writers', label: 'Writers' }, { key: 'composers', label: 'Composers' }],
    differences: { 'BB-1': ['writers', 'composers'] }, offerable: { 'BB-1': ['writers', 'composers'] },
    accepted: { 'BB-1': {} }, outOfStep: { 'BB-1': ['writers', 'composers'] },
    batches: [{ id: 4, sourceSongId: 'AA-1', status: 'applied', createdByName: 'Jo', createdAt: '2026-12-31 10:00:00', songs: { 'BB-1': { writers: '' } } }],
});
/* Writers starts ticked; composers does not. */
const previewReply = (body) => {
    const choices = body.choices || { 'BB-1': { writers: 'fill' } };
    const row = (after, warning = null) => ({ before: [], after, offers: { fill: after }, warning, note: null });
    return {
        ok: true, sourceId: body.sourceId, fingerprints: { 'AA-1': 'fp-AA-1', 'BB-1': 'fp-BB-1' },
        previewKey: 'key:' + JSON.stringify(choices), choices, blocked: [], changes: Object.keys(choices['BB-1'] || {}).length,
        plan: {
            'AA-1': { writers: row(['W']), composers: row(['C']) },
            'BB-1': { writers: row(['W'], planWarning), composers: row(['C']) },
        },
        warnings: body.choices ? [{ songId: 'BB-1', message: WARNING }] : [],
    };
};

let sent = [];
let applyMode = 'ok';
let undoReply = null;
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const url = new URL(String(input), 'http://site.test');
    const action = url.searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    sent.push({ action, body, query: url.search });
    if (action === 'admin_linked_details_groups') return listReply(url.searchParams);
    if (action === 'admin_linked_details') {
        const asked = url.searchParams.get('source');
        if (asked && asked === goneSource) return reply(422, { ok: false, reason: 'bad_request' });
        const data = view(asked || suggest);
        if (data.sourceId === 'BB-1') {
            for (const key of ['differences', 'offerable', 'outOfStep']) data[key] = { 'AA-1': ['writers', 'composers'] };
            data.accepted = { 'AA-1': {} };
        }
        return reply(200, data);
    }
    if (action === 'admin_linked_details_preview') return reply(200, previewReply(body));
    if (action === 'admin_linked_details_apply') {
        if (applyMode === 'lost') throw new TypeError('network');
        return reply(200, { ok: true, batchId: 9, changed: body.choices });
    }
    if (action === 'admin_linked_details_undo') return reply(200, undoReply);
    return reply(404, {});
};

const group = (id, title, differs, extra = {}) => ({
    groupId: 1, songId: id, title, differs, tooMany: false,
    songs: [{ songId: id, songbook: 'AA', number: 1, title }, { songId: 'BB-1', songbook: 'BB', number: null, title }], ...extra,
});
let listFails = false;
const listReply = (q) => {
    if (listFails) return reply(500, { ok: false, reason: 'server_error' });
    const fields = [{ key: 'writers', label: 'Writers' }, { key: 'tune', label: 'Tune' }];
    if (!q.get('after')) return reply(200, { ok: true, fields, checked: 140, next: 57, groups: [group('AA-1', 'First', ['writers', 'tune'])] });
    return reply(200, { ok: true, fields, checked: 2, next: null, groups: [group('AA-9', 'Second', [], { tooMany: true })] });
};

/* ------------------------------------------------------------------ the pretend browser */
let asked = [];
let answer = true;
let run = 0;
const settle = async () => { for (let i = 0; i < 25; i++) await new Promise((r) => setTimeout(r, 0)); };

async function open(canCopy = true, song = 'AA-1') {
    const dom = new JSDOM(`<!DOCTYPE html><div id="linked-songs" data-song="${song}" data-source="" data-can-copy="${canCopy ? 1 : 0}" data-can-setup="0">
        <div id="ls-status" tabindex="-1" hidden></div><div id="ls-body"></div></div>`, { url: 'http://site.test/manage/linked-songs?song=AA-1' });
    const w = dom.window;
    w.confirm = (text) => { asked.push(text); return answer; };
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'sessionStorage', 'MutationObserver', 'CustomEvent', 'location', 'FormData']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setTimeout(f, 0);
    w.fetch = globalThis.fetch = fakeFetch;
    sent = []; asked = []; answer = true; applyMode = 'ok'; undoReply = null;
    await import('../appWeb/public_html/js/modules/linked-songs.js?run=' + (++run));
    await settle();
    return w.document;
}
const $ = (doc, sel) => doc.querySelector(sel);
const press = async (node) => { node.click(); await settle(); };
const choose = async (doc, node, value) => { node.value = value; node.dispatchEvent(new doc.defaultView.Event('change')); await settle(); };
const calls = (action) => sent.filter((c) => c.action === action);
const status = (doc) => $(doc, '#ls-status').textContent;
const selects = (doc) => [...doc.querySelectorAll('select[id^="ls-do-"]')];

/* ------------------------------------------------------------------ choosing and copying */
let doc = await open();
eq('the starting choices are asked for with none said', calls('admin_linked_details_preview').map((c) => c.body),
    [{ sourceId: 'AA-1', songIds: ['AA-1', 'BB-1'] }]);
eq('each drop-down starts on the suggestion', selects(doc).map((s) => s.value), ['fill', '']);
eq('each drop-down is named for its detail and song', selects(doc).map((s) => $(doc, `label[for="${s.id}"]`).textContent),
    ['What to do: Writers, BB 1', 'What to do: Composers, BB 1']);
eq('copy is off before a preview', $(doc, '#ls-copy').disabled, true);

await choose(doc, selects(doc)[1], 'fill');
await press($(doc, '#ls-preview'));
eq('the preview sends the choices', calls('admin_linked_details_preview').at(-1).body.choices, { 'BB-1': { writers: 'fill', composers: 'fill' } });
eq('the warning is above the tables', $(doc, '#ls-warnings').textContent, WARNING);
eq('and comes before the first table', !!($(doc, '#ls-warnings').compareDocumentPosition($(doc, '#ls-preview-box table')) & 4), true);
eq('before and after are shown', [...doc.querySelectorAll('#ls-preview-box tbody tr')].map((tr) => [...tr.children].map((c) => c.textContent)),
    [['Writers', '(blank)', 'W'], ['Composers', '(blank)', 'C']]);
eq('the button names the size', [$(doc, '#ls-copy').textContent, $(doc, '#ls-copy').disabled], ['Copy 2 details to 1 song', false]);

await choose(doc, selects(doc)[1], '');
eq('a changed choice throws the preview away', [$(doc, '#ls-copy').disabled, $(doc, '#ls-preview-box table'), $(doc, '#ls-warnings')], [true, null, null]);
await press($(doc, '#ls-copy'));
eq('and nothing can be copied', calls('admin_linked_details_apply').length, 0);

await press($(doc, '#ls-all-none'));
await press($(doc, '#ls-preview'));
eq('nothing chosen is stopped before sending', [status(doc), calls('admin_linked_details_preview').length], ['Choose at least one detail to copy.', 2]);
await choose(doc, $(doc, '#ls-all-detail'), 'composers');
await press($(doc, '#ls-all-set'));
eq('choose for all sets the drop-downs', selects(doc).map((s) => s.value), ['', 'fill']);
await press($(doc, '#ls-preview'));

answer = false;
await press($(doc, '#ls-copy'));
eq('saying no copies nothing', calls('admin_linked_details_apply').length, 0);
answer = true; asked = [];
const given = previewReply({ sourceId: 'AA-1', choices: { 'BB-1': { composers: 'fill' } } });
$(doc, '#ls-copy').click();
$(doc, '#ls-copy').click();
await settle();
eq('the box that asks repeats the warning', asked.length === 1 && asked[0].includes(WARNING), true);
eq('one request, however often it is pressed', calls('admin_linked_details_apply').length, 1);
eq('it sends the preview\'s four values untouched', calls('admin_linked_details_apply')[0].body,
    { sourceId: given.sourceId, choices: given.choices, fingerprints: given.fingerprints, previewKey: given.previewKey });
eq('it says what was done', status(doc).startsWith('Copied 1 detail to 1 song.'), true);
eq('and moves to the message', doc.activeElement.id, 'ls-status');

/* ---- the undo straight after ---- */
asked = [];
undoReply = { ok: true, batchStatus: 'undone', restored: {}, left: [{ songId: 'BB-1', field: 'composers', why: 'Composers on BB-1 was changed since, so it was left alone.' }], notes: [] };
await press($(doc, '#ls-undo-now'));
eq('it does not ask', asked, []);
eq('it sends the new copy\'s number', calls('admin_linked_details_undo').map((c) => c.body), [{ batchId: 9 }]);
eq('the message comes from what was put back, not the status',
    [status(doc).startsWith('Nothing was put back:'), status(doc).includes('was changed since'), status(doc).includes('Undone')], [true, true, false]);
eq('Undo stays for another try', !!$(doc, '#ls-status #ls-undo-now'), true);

/* ---- undo from the history ---- */
doc = await open();
answer = false;
await press($(doc, '[data-undo="4"]'));
eq('from the history it asks first', [asked.length, calls('admin_linked_details_undo').length], [1, 0]);
answer = true;
undoReply = { ok: true, batchStatus: 'applied', restored: { 'BB-1': ['writers'] }, left: [], notes: ['A note.'] };
await press($(doc, '[data-undo="4"]'));
eq('all put back, with any notes', [status(doc).startsWith('Undone. 1 detail is back as it was.'), status(doc).includes('A note.')], [true, true]);

/* ---- a lost connection ---- */
doc = await open();
await press($(doc, '#ls-preview'));
applyMode = 'lost';
sent = [];
await press($(doc, '#ls-copy'));
eq('the copy is sent once', calls('admin_linked_details_apply').length, 1);
eq('the set and its history are loaded again', [calls('admin_linked_details').length, !!$(doc, '#ls-history-title')], [1, true]);
eq('it says the outcome is not known', status(doc).startsWith('We could not tell whether the copy finished.'), true);
eq('a new preview is needed before trying again', $(doc, '#ls-copy').disabled, true);

/* ---- compare only ---- */
doc = await open(false);
eq('without the bulk edit permission nothing is asked for or offered',
    [calls('admin_linked_details_preview').length, selects(doc).length, !!$(doc, '#ls-preview-box'), !!$(doc, '[data-undo]'), !!$(doc, '#ls-history-title')],
    [0, 0, false, false, true]);

/* ---- the song copied from stays the same when the set is read again ---- */
doc = await open();
suggest = 'BB-1';
await choose(doc, selects(doc)[1], 'fill');
planWarning = 'The spelling differs.';
sent = [];
await press($(doc, '[id^="ls-mark-"]'));
eq('a reload asks for the same source, whatever is now suggested',
    [new URLSearchParams(calls('admin_linked_details')[0].query).get('source'), $(doc, '#ls-source').value], ['AA-1', 'AA-1']);
eq('and the choices are still there', selects(doc).map((s) => s.value), ['fill', 'fill']);
await press($(doc, '#ls-preview'));
eq('the preview names the song copied from', $(doc, '#ls-preview-box p').textContent.includes('copying from A hymn — AA 1'), true);
eq('the planner\'s warning is beside the preview', $(doc, '#ls-preview-box tbody th').textContent.includes('Check: The spelling differs.'), true);
asked = []; answer = false;
await press($(doc, '#ls-copy'));
eq('the box that asks names it too', asked[0].includes('from A hymn — AA 1'), true);
planWarning = null; suggest = 'AA-1';

/* ---- the source is no longer one of the set: the choices are not carried to another ---- */
doc = await open();
await choose(doc, selects(doc)[1], 'fill');
suggest = 'BB-1'; goneSource = 'AA-1';
await press($(doc, '[id^="ls-mark-"]'));
eq('choices made for a source that has gone are cleared, and it says so',
    [$(doc, '#ls-source').value, selects(doc).map((s) => s.value), status(doc).includes('Your choices were cleared')], ['BB-1', ['', ''], true]);
suggest = 'AA-1'; goneSource = '';

/* ------------------------------------------------------------------ the list */
listFails = false;
doc = await open(true, '');
const rows = () => [...doc.querySelectorAll('#ls-body tbody tr')].map((tr) => [...tr.children].slice(0, 3).map((c) => c.textContent));
const summaryText = () => $(doc, '#ls-list-summary').textContent;
eq('the list is asked for from the start', calls('admin_linked_details_groups').map((c) => c.query), ['?action=admin_linked_details_groups']);
eq('a row names the copies and what differs', rows(), [['First', 'AA 1, BB', 'Writers, Tune']]);
eq('it says how far it looked', summaryText(), 'Checked 140 sets of linked songs. 1 is out of step.');
eq('Compare opens the set', $(doc, '#ls-body tbody a').getAttribute('href'), '/manage/linked-songs?song=AA-1');
await press($(doc, '#ls-more'));
eq('Check more carries on from where it stopped', calls('admin_linked_details_groups').at(-1).query, '?action=admin_linked_details_groups&after=57');
eq('the parts are added together', [rows().length, rows()[1][2], summaryText()],
    [2, 'Too many copies to check in one go', 'Checked 142 sets of linked songs. 1 is out of step. 1 has too many copies to check in one go.']);
eq('nothing left to check, so no button', $(doc, '#ls-more'), null);
$(doc, '#ls-show-all').click();
await settle();
eq('the switch asks for all of them, from the start', [calls('admin_linked_details_groups').at(-1).query, rows().length],
    ['?action=admin_linked_details_groups&all=1', 1]);
listFails = true;
await press($(doc, '#ls-more'));
eq('a part that fails keeps what was listed and offers the same part again', [rows().length, status(doc).startsWith('The list could not be loaded.')], [1, true]);
listFails = false;
sent = [];
await press($(doc, '#ls-status #ls-more'));
eq('trying again asks for that part', calls('admin_linked_details_groups').map((c) => c.query), ['?action=admin_linked_details_groups&after=57&all=1']);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
