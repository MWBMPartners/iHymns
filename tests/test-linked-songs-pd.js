/**
 * tests/test-linked-songs-pd.js — confirming linked songs as out of copyright, in a pretend browser
 * (#2441 step 14, plan section 6)
 *
 * ELI5: the real screen is run in a pretend browser with a pretend server. Only a song already
 * marked as out of copyright can be ticked, nothing starts ticked, words and music are confirmed
 * separately, and Undo takes back only what that press changed.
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
    pdState(403, { reason: 'csrf' }), pdState(409, {}), pdState(500, {})],
    ['ok', 'unknown', 'unknown', 'signed_out', 'forbidden', 'csrf', 'not_ready', 'failed']);
eq('the request', pdBody('confirm', 'lyrics', ['A']), { op: 'confirm', which: 'lyrics', song_ids: ['A'] });

/* ---- the pretend server ---- */
const half = (flag, confirmed = false) => ({ flag, confirmed });
const song = (id, songbook, words, music) => ({
    songId: id, songbook, number: 1, title: 'A hymn', note: null, fingerprint: 'fp-' + id, unavailable: {},
    values: { tune: { name: '', id: 0 } }, answers: { words: { answer: 'same', from: 'identical' }, music: { answer: 'same', from: 'identical' } },
    publicDomain: { words, music },
});
const view = () => ({
    ok: true, sourceId: 'AA-1', suggestedSourceId: 'AA-1',
    songs: {
        'AA-1': song('AA-1', 'AA', half(true), half(false)),
        'BB-1': song('BB-1', 'BB', half(true), half(true)),
        'CC-1': song('CC-1', 'CC', half(true, true), half(false)),
    },
    fields: [], differences: {}, offerable: {}, accepted: {}, outOfStep: {}, batches: [],
});
let answer = null, sent = [];
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const action = new URL(String(input), 'http://site.test').searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    sent.push({ action, body });
    if (action === 'admin_linked_details') return reply(200, view());
    if (action === 'admin_pd_confirm') {
        if (answer === 'lost') throw new TypeError('network');
        /* One of the ticked songs was confirmed by somebody else meanwhile. */
        return reply(...(answer || [200, { ok: true, changed: body.op === 'confirm' ? ['BB-1'] : body.song_ids }]));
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
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'sessionStorage', 'MutationObserver', 'CustomEvent', 'location', 'FormData']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setTimeout(f, 0);
    w.fetch = globalThis.fetch = fakeFetch;
    sent = []; answer = null;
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
eq('words are sent on their own', calls(), [{ op: 'confirm', which: 'lyrics', song_ids: ['AA-1', 'BB-1'] }]);
eq('it says what changed, and the set is read again', [status(doc).startsWith('Confirmed the words of 1 song.'), sent.filter((c) => c.action === 'admin_linked_details').length], [true, 2]);
await press($(doc, '#ls-undo-pd'));
eq('undo sends only the songs changed', calls().at(-1), { op: 'unconfirm', which: 'lyrics', song_ids: ['BB-1'] });
eq('and says so', status(doc).startsWith('Undone. The words of 1 song are no longer confirmed.'), true);

doc = await open();
for (const b of boxes(doc)) b.checked = true;
await press($(doc, '#ls-pd-music'));
eq('music is sent on its own', calls(), [{ op: 'confirm', which: 'music', song_ids: ['BB-1'] }]);

for (const [reply_, want] of [[[403, {}], 'You do not have permission to do this.'], [[401, { reason: 'signed_out' }], 'You have been signed out. Nothing was changed.'],
    [[500, {}], 'Nothing was changed. Please try again.'], ['lost', 'We could not tell whether it was saved. Here is how it is now.']]) {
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

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
