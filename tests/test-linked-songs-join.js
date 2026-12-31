/**
 * tests/test-linked-songs-join.js — joining two sets of linked songs, in a pretend browser
 * (#2441 step 13), and the link from Find Duplicates
 *
 * ELI5: the real screen is run in a pretend browser with a pretend server. A person picks a song
 * from the other set. Both sets are shown first; nothing is joined until the question is answered
 * yes; the request names one song from each set and sends back the lists that were shown. Every
 * refusal from the server has its own message.
 *
 * DETAILED: js/modules/linked-songs.js runs in jsdom with `fetch` and the shared song search
 * (window.iHymnsPlaceSearch) replaced. There is no Bootstrap, so the confirm box falls back to
 * window.confirm. The Find Duplicates link is checked in that page's own script, read from the file.
 *
 * Mutation-proven: join without `groups`; join without asking; send the whole of a set instead of
 * one song; say "already linked" for a song outside the set.
 *
 *   node tests/test-linked-songs-join.js
 */
import { readFileSync } from 'node:fs';
import { JSDOM } from 'jsdom';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

/* ------------------------------------------------------------------ the pretend server */
const song = (id, songbook) => ({
    songId: id, songbook, number: 1, title: 'A hymn', note: null, fingerprint: 'fp-' + id, unavailable: {},
    values: { tune: { name: '', id: 0 } }, answers: { words: { answer: 'same', from: 'identical' }, music: { answer: 'same', from: 'identical' } },
});
let tooMany = false;
let suggested = 'AA-1';
let members = ['AA-1', 'BB-1', 'EE-1'];   // the set of more than 51
let gone = [];          // songs that are no longer linked to any other
let setOf = {};         // songId => the ids its set holds, when not the usual two
const view = () => ({
    ok: true, sourceId: suggested, suggestedSourceId: suggested, songs: { 'AA-1': song('AA-1', 'AA'), 'BB-1': song('BB-1', 'BB') },
    fields: [], differences: {}, offerable: {}, accepted: {}, outOfStep: {}, batches: [],
});
const names = {
    'AA-1': { title: 'A hymn', songbook: 'AA', number: 1 }, 'BB-1': { title: 'A hymn', songbook: 'BB', number: 1 },
    'CC-1': { title: '<b>Other</b>', songbook: 'CC', number: 3 }, 'DD-1': { title: 'Gone', songbook: 'DD', number: null },
};
const preview = () => ({ ok: true, preview: true, groupId: 1, groups: { 1: ['AA-1', 'BB-1'], 2: ['CC-1', 'DD-1'] }, added: [], removed: ['DD-1'], songs: names });
let previewAnswer = null;   // [status, data] instead of the lists
let joinAnswer = null;
let linkAnswer = null;
let sent = [];
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const url = new URL(String(input), 'http://site.test');
    const action = url.searchParams.get('action');
    const body = init.body ? JSON.parse(init.body) : null;
    sent.push({ action, body, query: url.search });
    if (action === 'admin_linked_details') {
        if (tooMany && !url.searchParams.get('song_ids')) return reply(422, { ok: false, reason: 'too_many', members });
        const asked_ = url.searchParams.get('song');
        if (gone.includes(asked_)) return reply(409, { ok: false, reason: 'not_linked' });
        if (setOf[asked_]) return reply(200, { ...view(), songs: Object.fromEntries(setOf[asked_].map((id) => [id, song(id, id.slice(0, 2))])) });
        return reply(200, view());
    }
    if (action === 'admin_song_link_join') {
        if (body.preview === false) {
            if (joinAnswer === 'lost') throw new TypeError('network');
            return reply(...(joinAnswer || [200, { ok: true, preview: false, groupId: 1, groups: preview().groups, added: [], removed: [] }]));
        }
        return reply(...(previewAnswer || [200, preview()]));
    }
    if (action === 'admin_song_link') return reply(...(linkAnswer || [200, { ok: true }]));
    return reply(404, {});
};

/* ------------------------------------------------------------------ the pretend browser */
let asked = [];
let answer = true;
let run = 0;
let search = null;   // what the shared song search was given
const settle = async () => { for (let i = 0; i < 25; i++) await new Promise((r) => setTimeout(r, 0)); };
async function open() {
    const dom = new JSDOM(`<!DOCTYPE html><div id="linked-songs" data-song="AA-1" data-source="" data-can-copy="0" data-can-setup="0">
        <div id="ls-status" tabindex="-1" hidden></div><div id="ls-body"></div></div>`, { url: 'http://site.test/manage/linked-songs?song=AA-1' });
    const w = dom.window;
    w.confirm = (text) => { asked.push(text); return answer; };
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'sessionStorage', 'MutationObserver', 'CustomEvent', 'location', 'FormData']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setTimeout(f, 0);
    w.fetch = globalThis.fetch = fakeFetch;
    w.iHymnsPlaceSearch = { attach: (input, options) => { search = { input, options }; return () => {}; } };
    sent = []; asked = []; answer = true; previewAnswer = null; joinAnswer = null; linkAnswer = null;
    await import('../appWeb/public_html/js/modules/linked-songs.js?join=' + (++run));
    await settle();
    return w.document;
}
const $ = (doc, sel) => doc.querySelector(sel);
const press = async (node) => { node.click(); await settle(); };
const pick = async (id) => { search.options.onSelect({ id, display_name: 'Picked ' + id }); await settle(); };
const calls = (action) => sent.filter((c) => c.action === action);
const result = (doc) => $(doc, '#ls-join-result').textContent;
const status = (doc) => $(doc, '#ls-status').textContent;

let doc = await open();
eq('the shared song search is used, for picking only', [search.input.id, search.options.pickMode, search.options.noun.singular], ['ls-join-search', 'value', 'song']);
eq('it asks the editor\'s song search and leaves this song out', search.options.searchUrl('amazing & grace'),
    '/manage/editor/api2?action=song_search&q=amazing%20%26%20grace&limit=20&exclude=AA-1');
eq('the box is labelled', $(doc, 'label[for="ls-join-search"]').textContent, 'Find a song in the other set');
eq('nothing to join before a song is picked', [calls('admin_song_link_join').length, $(doc, '#ls-join-go')], [0, null]);

await pick('CC-1');
eq('picking previews, sending one song from each set', calls('admin_song_link_join').map((c) => c.body), [{ song_ids: ['AA-1', 'CC-1'] }]);
eq('both sets are shown in full', [...doc.querySelectorAll('#ls-join-result ul')].map((u) => [...u.children].map((li) => li.textContent)),
    [['A hymn — AA 1', 'A hymn — BB 1'], ['<b>Other</b> — CC 3', 'Gone — DD (removed)']]);
eq('a title is shown as text, never as markup', $(doc, '#ls-join-result b'), null);

answer = false;
await press($(doc, '#ls-join-go'));
eq('saying no joins nothing', [asked.length, calls('admin_song_link_join').length], [1, 1]);
eq('the question names the sizes', asked[0].includes('This joins 2 songs with 2 songs. It cannot be undone in one step; you can unlink songs one at a time.'), true);
answer = true;
$(doc, '#ls-join-go').click();
$(doc, '#ls-join-go').click();
await settle();
eq('one request, with the lists that were shown', calls('admin_song_link_join').slice(1).map((c) => c.body),
    [{ song_ids: ['AA-1', 'CC-1'], preview: false, groups: preview().groups }]);
eq('it says so, and the set is read again', [status(doc).startsWith('Joined. 4 songs are now linked.'), calls('admin_linked_details').length], [true, 2]);
eq('the result of the old preview is gone', result(doc), '');

/* ---- typing again after a pick ---- */
doc = await open();
await pick('CC-1');
search.input.value = 'x';
search.input.dispatchEvent(new doc.defaultView.Event('input'));
eq('typing again throws the preview away', [result(doc), $(doc, '#ls-join-go')], ['', null]);

/* ---- each reply ---- */
const refusal = async (status_, reason, extra = {}, id = 'CC-1') => {
    doc = await open();
    previewAnswer = [status_, { ok: false, reason, ...extra }];
    await pick(id);
    return result(doc);
};
eq('same songbook names the book', await refusal(422, 'same_songbook', { songbook: 'MP', error: 'ignore me' }),
    'Both sets have a song from MP. Two songs in one songbook cannot be linked.');
eq('not found', await refusal(404, 'not_found'), 'That song could not be found. Choose another.');
eq('a bad request', await refusal(400, 'bad_request'), 'That song could not be found. Choose another.');
eq('already linked, when the song is on screen', await refusal(409, 'not_two_groups', {}, 'bb-1'), 'These songs are already linked.');
eq('not linked to anything, with a button', [(await refusal(409, 'not_two_groups')).startsWith('That song is not linked to anything yet.'), !!$(doc, '#ls-join-link')], [true, true]);
await press($(doc, '#ls-join-link'));
eq('the button links the two', calls('admin_song_link').map((c) => c.body), [{ song_ids: ['AA-1', 'CC-1'] }]);
eq('and says so', status(doc).startsWith('Linked.'), true);
await refusal(409, 'not_two_groups');
linkAnswer = [422, { reason: 'same_songbook', songbook: 'CC' }];
await press($(doc, '#ls-join-link'));
eq('a refused link says why', result(doc), 'This set already has a song from CC. Two songs in one songbook cannot be linked.');
eq('signed out', (await refusal(401, 'signed_out')).startsWith('You have been signed out.'), true);
eq('not allowed', await refusal(403, 'forbidden'), 'You do not have permission to do this.');

/* ---- the links changed ---- */
doc = await open();
await pick('CC-1');
joinAnswer = [409, { ok: false, reason: 'changed_since_preview' }];
sent = [];
await press($(doc, '#ls-join-go'));
eq('it says the links changed and shows them as they are now, without joining again',
    [status(doc).startsWith('These links changed while you were looking. Here they are now.'),
        calls('admin_song_link_join').map((c) => c.body.preview === false), !!$(doc, '#ls-join-go')], [true, [true, false], true]);

/* ---- a lost connection while joining ---- */
doc = await open();
await pick('CC-1');
joinAnswer = 'lost';
sent = [];
await press($(doc, '#ls-join-go'));
eq('the join is sent once and the set is read again', [calls('admin_song_link_join').length, calls('admin_linked_details').length], [1, 1]);
eq('it says the outcome is not known', status(doc).startsWith('We could not tell whether they were joined.'), true);

/* ---- a set chosen from more than 51 copies: a member not shown is still a member ---- */
tooMany = true;
doc = await open();
const boxes = [...doc.querySelectorAll('#ls-body input[type="checkbox"]')];
boxes[0].click();
await press([...doc.querySelectorAll('#ls-body button')].find((b) => b.textContent === 'Compare these copies'));
previewAnswer = [409, { ok: false, reason: 'not_two_groups' }];
await pick('EE-1');
eq('a copy not on screen still counts as in the set', result(doc), 'These songs are already linked.');
tooMany = false;

/* ---- more than 51 copies: the set on screen has changed, so its own list is not the one shown ---- */
tooMany = true;
doc = await open();
[...doc.querySelectorAll('#ls-body input[type="checkbox"]')][0].click();
await press([...doc.querySelectorAll('#ls-body button')].find((b) => b.textContent === 'Compare these copies'));
members = ['AA-1', 'FF-1', 'GG-1'];
previewAnswer = [409, { ok: false, reason: 'not_two_groups' }];
sent = [];
await pick('CC-1');
eq('another set of more than 51 is not treated as this one: no Link, and the links are read again',
    [status(doc).startsWith('These links changed while you were looking.'), !!$(doc, '#ls-join-link'), calls('admin_song_link').length], [true, false, 0]);
members = ['AA-1', 'BB-1', 'EE-1'];
tooMany = false;

/* ---- someone unlinked the song on screen after it was read ---- */
doc = await open();
gone = ['AA-1']; setOf = { 'CC-1': ['CC-1', 'DD-1'] };
previewAnswer = [409, { ok: false, reason: 'not_two_groups' }];
await pick('CC-1');
eq('it does not say the picked song is linked to nothing; it shows that song\'s set',
    [result(doc).startsWith('The song you were looking at is no longer linked to any other.'),
        [...doc.querySelectorAll('#ls-join-result li')].length], [true, 2]);
answer = false;
await press($(doc, '#ls-join-link'));
eq('saying no links nothing', [asked.length, calls('admin_song_link').length], [1, 0]);
answer = true;
await press($(doc, '#ls-join-link'));
eq('saying yes links the two', calls('admin_song_link').map((c) => c.body), [{ song_ids: ['AA-1', 'CC-1'] }]);
gone = []; setOf = {};
doc = await open();
gone = ['AA-1', 'CC-1'];
previewAnswer = [409, { ok: false, reason: 'not_two_groups' }];
await pick('CC-1');
eq('when neither is linked it says so', result(doc).includes('The song you picked is not linked either.'), true);
gone = []; setOf = {};

/* ---- the suggested source is not locked in the list of copies; a chosen one is ---- */
const chooser = async (choose) => {
    suggested = choose ? 'AA-1' : 'BB-1';
    tooMany = false;
    doc = await open();
    if (choose) {
        suggested = 'BB-1';   // what the server answers once the person asks for it
        const select = $(doc, '#ls-source');
        select.append(Object.assign(doc.createElement('option'), { value: 'BB-1' }));
        select.value = 'BB-1';
        select.dispatchEvent(new doc.defaultView.Event('change'));
        await settle();
    }
    tooMany = true;
};
for (const [what, choose, locked] of [['only suggested', false, false], ['chosen by the person', true, true]]) {
    await chooser(choose);
    /* The set has grown past 51 since it was read: the next read offers the list of copies. */
    search.options.onSelect({ id: 'CC-1', display_name: 'Picked' });
    joinAnswer = [409, { ok: false, reason: 'changed_since_preview' }];
    await settle();
    await press($(doc, '#ls-join-go'));
    const box = [...doc.querySelectorAll('#ls-body input[type="checkbox"]')].find((b) => b.value === 'BB-1');
    eq(`a source ${what}: locked ${locked}`, [!!box, box && box.checked, box && box.disabled], [true, locked, locked]);
}
suggested = 'AA-1'; tooMany = false;

/* ------------------------------------------------------------------ Find Duplicates */
const php = readFileSync(new URL('../appWeb/public_html/manage/duplicate-songs.php', import.meta.url), 'utf8');
eq('the page has a link to Linked songs', /<a [^>]*href="\/manage\/linked-songs"/.test(php), true);
const script = /<script>\n\(function \(\) \{[\s\S]*?<\/script>/.exec(php)[0].replace(/^<script>\n|<\/script>$/g, '').replace(/<\?=[\s\S]*?\?>/g, '""');
const dom = new JSDOM(`<div class="dup-cluster"><form class="dup-form">
    <input type="checkbox" class="dup-pick" value="AA-1" data-book="AA" checked><input type="checkbox" class="dup-pick" value="BB & 1" data-book="BB" checked>
    <button type="button" class="dup-link-btn">Link</button></form></div>`, { runScripts: 'outside-only', url: 'http://site.test/manage/duplicate-songs' });
const toasts = [];
dom.window.iHymnsToast = { show: (m) => toasts.push(m) };
dom.window.fetch = async () => reply(200, { success: true });
dom.window.eval(script);
dom.window.document.querySelector('.dup-link-btn').click();
await settle();
const compare = dom.window.document.querySelector('a');
eq('after Link, "Compare details" opens the set', [compare && compare.textContent, compare && compare.getAttribute('href')],
    ['Compare details', '/manage/linked-songs?song=AA-1']);
eq('the message is read out and has the focus', [!!dom.window.document.querySelector('[role="status"]'), dom.window.document.activeElement.getAttribute('role'),
    dom.window.document.querySelector('.dup-form')], [true, 'status', null]);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
