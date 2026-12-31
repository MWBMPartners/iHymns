/**
 * tests/test-linked-songs-pd.js — confirming linked songs as out of copyright, in a pretend browser
 * (#2441 step 14, plan section 6)
 *
 * ELI5: the real screen is run in a pretend browser with a pretend server. Only a song already
 * marked as out of copyright can be ticked, nothing starts ticked, words and music are confirmed
 * separately, and Undo takes back only what that press changed. A confirmed song can also be taken
 * back later, Undo stays on screen when it fails, and ticks for the other half are kept.
 *
 * Mutation-proven: start the boxes ticked; let an unmarked song be ticked; send words and music
 * together; undo every ticked song instead of the songs changed.
 *
 *   node tests/test-linked-songs-pd.js
 */
import { JSDOM } from 'jsdom';
import { pdCell, pdState, pdBody } from '../appWeb/public_html/js/modules/linked-songs-state.js';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

/* ---- the decisions ---- */
eq('the three states', [pdCell({ flag: false, confirmed: false }), pdCell({ flag: true, confirmed: false }), pdCell({ flag: true, confirmed: true }), pdCell(undefined)],
    ['unmarked', 'marked', 'confirmed', 'unmarked']);
eq('replies', [pdState(200, { ok: true }), pdState(0, null), pdState(200, null), pdState(401, { reason: 'signed_out' }), pdState(403, {}),
    pdState(403, { reason: 'csrf' }), pdState(409, {})],
    ['ok', 'unknown', 'unknown', 'signed_out', 'forbidden', 'csrf', 'not_ready']);
eq('the request', pdBody('confirm', 'lyrics', ['A']), { op: 'confirm', which: 'lyrics', song_ids: ['A'] });
eq('a failure is not a refusal: the outcome is not known', [500, 502, 503, 504, 404].map((s) => pdState(s, null)), Array(5).fill('unknown'));
eq('a refusal', [pdState(400, {}), pdState(422, {}), pdState(429, {}), pdState(409, { reason: 'changed_since_preview' })], ['refused', 'refused', 'refused', 'changed']);

/* ---- the pretend server ---- */
const AT = '2026-12-31 10:00:00';
const half = (flag, confirmed = false) => ({ flag, confirmed });
const song = (id, songbook, words, music) => ({
    songId: id, songbook, number: 1, title: 'A hymn', note: null, fingerprint: 'fp-' + id, unavailable: {},
    values: { tune: { name: '', id: 0 }, copyright: { statement: '© ' + id, years: '', holders: [] } }, answers: { words: { answer: 'same', from: 'identical' }, music: { answer: 'same', from: 'identical' } },
    publicDomain: { words, music },
});
const view = () => ({
    ok: true, sourceId: 'AA-1', suggestedSourceId: 'AA-1',
    songs: changedPrint ? { ...songs(), 'BB-1': { ...songs()['BB-1'], fingerprint: 'fp-new' } } : songs(),
    fields: [], differences: {}, offerable: {}, accepted: {}, outOfStep: {}, batches: [],
});
const songs = () => ({
        'AA-1': song('AA-1', 'AA', half(true), half(false)),
        'BB-1': song('BB-1', 'BB', half(true), half(true)),
        'CC-1': song('CC-1', 'CC', half(true, true), half(false)),
});
let answer = null, sent = [], changedPrint = false, asked = [], agree = true;
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const action = new URL(String(input), 'http://site.test').searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    sent.push({ action, body });
    if (action === 'admin_linked_details') return reply(200, view());
    if (action === 'admin_pd_confirm') {
        if (answer === 'lost') throw new TypeError('network');
        /* One of the ticked songs was confirmed by somebody else meanwhile. */
        return reply(...(answer || [200, { ok: true, changed: body.op === 'confirm' ? ['BB-1'] : body.song_ids,
            stamps: body.op === 'confirm' ? { 'BB-1': { [body.which]: AT } } : {} }]));
    }
    return reply(404, {});
};

/* ---- the pretend browser ---- */
let run = 0;
const settle = async () => { for (let i = 0; i < 25; i++) await new Promise((r) => setTimeout(r, 0)); };
async function open(canConfirm = '1') {
    const dom = new JSDOM(`<!DOCTYPE html><div id="linked-songs" data-song="AA-1" data-source="" data-can-copy="0" data-can-setup="0" data-can-confirm="${canConfirm}">
        <div id="ls-status" tabindex="-1" hidden></div><div id="ls-body"></div></div>`, { url: 'http://site.test/manage/linked-songs?song=AA-1' });
    const w = dom.window;
    w.confirm = (text) => { asked.push(text); return agree; };
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'sessionStorage', 'MutationObserver', 'CustomEvent', 'location', 'FormData']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setTimeout(f, 0);
    w.fetch = globalThis.fetch = fakeFetch;
    sent = []; answer = null; changedPrint = false; asked = []; agree = true;
    await import('../appWeb/public_html/js/modules/linked-songs.js?pd=' + (++run));
    await settle();
    return w.document;
}
const $ = (doc, sel) => doc.querySelector(sel);
const press = async (node) => { node.click(); await settle(); };
const calls = () => sent.filter((c) => c.action === 'admin_pd_confirm').map((c) => c.body);
const status = (doc) => $(doc, '#ls-status').textContent;
const boxes = (doc) => [...doc.querySelectorAll('#ls-pd input[type="checkbox"]')];

let doc = await open('0');
eq('without the permission the part is not there', [$(doc, '#ls-pd'), doc.body.textContent.includes('Out of copyright')], [null, false]);

doc = await open();
eq('only a song marked and not confirmed can be ticked', boxes(doc).map((b) => b.id), ['ls-pd-words-AA-1', 'ls-pd-words-BB-1', 'ls-pd-music-BB-1']);
eq('nothing starts ticked', boxes(doc).map((b) => b.checked), [false, false, false]);
const text = $(doc, '#ls-pd').textContent;
eq('each state is named', ['Marked, not confirmed', 'Confirmed', 'Not marked', 'Mark this in the editor first'].map((t) => text.includes(t)), [true, true, true, true]);
eq('each box says which song and which half', $(doc, 'label[for="ls-pd-music-BB-1"]').textContent.includes('Confirm music: BB 1'), true);

await press($(doc, '#ls-pd-words'));
eq('nothing ticked sends nothing', [calls(), status(doc)], [[], 'Tick at least one song whose words you want to confirm.']);

for (const b of boxes(doc)) b.checked = true;
await press($(doc, '#ls-pd-words'));
eq('words are sent on their own, with what was shown', calls(), [{ op: 'confirm', which: 'lyrics', song_ids: ['AA-1', 'BB-1'], fingerprints: { 'AA-1': 'fp-AA-1', 'BB-1': 'fp-BB-1' } }]);
eq('ticks for the music are kept', $(doc, '#ls-pd-music-BB-1').checked, true);
eq('and a tick whose song was confirmed is dropped', $(doc, '#ls-pd-words-BB-1').checked, false);
eq('it says what changed, and the set is read again', [status(doc).startsWith('Confirmed the words of 1 song.'), sent.filter((c) => c.action === 'admin_linked_details').length], [true, 2]);
await press($(doc, '#ls-undo-pd'));
eq('undo sends only the songs changed, and when they were stamped', calls().at(-1), { op: 'unconfirm', which: 'lyrics', song_ids: ['BB-1'], stamps: { 'BB-1': { lyrics: AT } } });
eq('and says so', status(doc).startsWith('Undone. The words of 1 song are no longer confirmed.'), true);

doc = await open();
for (const b of boxes(doc)) b.checked = true;
await press($(doc, '#ls-pd-music'));
eq('music is sent on its own', calls(), [{ op: 'confirm', which: 'music', song_ids: ['BB-1'], fingerprints: { 'BB-1': 'fp-BB-1' } }]);
eq('ticks for the words are kept', $(doc, '#ls-pd-words-BB-1').checked, true);

for (const [reply_, want] of [[[403, {}], 'You do not have permission to do this.'], [[401, { reason: 'signed_out' }], 'You have been signed out. Nothing was changed.'],
    [[500, {}], 'We could not tell whether it was saved. Here is how it is now.'], [[502, null], 'We could not tell whether it was saved.'],
    [[422, {}], 'Nothing was changed.'], ['lost', 'We could not tell whether it was saved. Here is how it is now.']]) {
    doc = await open();
    answer = reply_;
    boxes(doc)[0].checked = true;
    await press($(doc, '#ls-pd-words'));
    eq(`reply ${JSON.stringify(reply_)}`, status(doc).startsWith(want), true);
}

doc = await open();
answer = [200, { ok: true, changed: [] }];
boxes(doc)[0].checked = true;
await press($(doc, '#ls-pd-words'));
eq('nothing changed: no Undo', [status(doc).startsWith('Nothing needed confirming.'), $(doc, '#ls-undo-pd')], [true, null]);

/* ---- the song changed since it was shown ---- */
doc = await open();
boxes(doc)[1].checked = true;
boxes(doc)[1].dispatchEvent(new doc.defaultView.Event('change'));
answer = [409, { ok: false, reason: 'changed_since_preview', songs: ['BB-1'] }];
changedPrint = true;
await press($(doc, '#ls-pd-words'));
eq('a changed song is refused, named, read again and unticked',
    [status(doc).startsWith('Nothing was confirmed. These changed since they were shown: BB 1.'), $(doc, '#ls-pd-words-BB-1').checked], [true, false]);

/* ---- copyright ---- */
eq('the copyright text is in the table', ['© AA-1', '© BB-1'].map((t) => $(doc, '#ls-pd').textContent.includes(t)), [true, true]);

/* ---- Undo that fails stays on offer ---- */
for (const [reply_, want] of [[[500, {}], 'We could not tell'], [[401, { reason: 'signed_out' }], 'You have been signed out.'], ['lost', 'We could not tell'], [[403, { reason: 'csrf' }], 'The page has expired.']]) {
    doc = await open();
    boxes(doc)[1].checked = true;
    await press($(doc, '#ls-pd-words'));
    answer = reply_;
    await press($(doc, '#ls-undo-pd'));
    eq(`undo ${JSON.stringify(reply_)} keeps the Undo button`, [status(doc).startsWith(want), !!$(doc, '#ls-undo-pd'), $(doc, '#ls-undo-pd')?.disabled], [true, true, false]);
    answer = null;
    await press($(doc, '#ls-undo-pd'));
    eq('and it can be pressed again', calls().at(-1).stamps, { 'BB-1': { lyrics: AT } });
}
doc = await open();
boxes(doc)[1].checked = true;
await press($(doc, '#ls-pd-words'));
answer = [200, { ok: true, changed: [] }];
await press($(doc, '#ls-undo-pd'));
eq('a later confirmation is left, and said so', status(doc).startsWith('Nothing was undone. It has changed since you confirmed it.'), true);

/* ---- take back ---- */
doc = await open();
const back = $(doc, '#ls-pd-back-words-CC-1');
eq('a confirmed cell has Take back', [back && back.textContent, back && back.getAttribute('aria-label')], ['Take back', 'Take back words confirmation: CC 1']);
agree = false;
await press(back);
eq('it asks first, and no sends nothing', [asked.length, calls().length], [1, 0]);
agree = true;
await press($(doc, '#ls-pd-back-words-CC-1'));
eq('yes takes back that one', [calls(), status(doc).startsWith('Taken back. The words of 1 song are no longer confirmed.')],
    [[{ op: 'unconfirm', which: 'lyrics', song_ids: ['CC-1'] }], true]);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
