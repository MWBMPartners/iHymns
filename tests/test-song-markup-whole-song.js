/**
 * tests/test-song-markup-whole-song.js
 *
 * The private notes panel above a song (#2512): every note about the whole song
 * is listed, and a highlight that has lost its line is shown too. Both happen
 * after two copies of a song are merged.
 */
import assert from 'node:assert/strict';
import { JSDOM } from 'jsdom';

const dom = new JSDOM(`<!DOCTYPE html>
<div class="page-song" data-song-id="ZZ-0001">
  <button id="btn-my-markup" class="d-none"></button>
  <div class="song-lyrics"><p class="lyric-line" data-line-id="5">A line</p></div>
</div>`, { url: 'https://example.test/song/ZZ-0001' });
for (const key of ['window', 'document', 'localStorage', 'CustomEvent', 'HTMLElement', 'Node']) {
    globalThis[key] = key === 'window' ? dom.window : dom.window[key];
}
globalThis.requestAnimationFrame = (fn) => setTimeout(fn, 0);
window.iHymnsApp = { userAuth: { getUser: () => ({ id: 1 }) } };
window.iHymnsConfig = { markupColours: ['yellow', 'green'] };

const rows = [
    { id: 1, kind: 'note', startLineId: null, body: 'First note' },
    { id: 2, kind: 'note', startLineId: null, body: 'Second note' },
    { id: 3, kind: 'highlight', startLineId: null, colour: 'green', body: '<b>why</b>' },
];
const posted = [];
globalThis.fetch = window.fetch = async (url, init = {}) => {
    let data = { markup: rows };
    if (init.method === 'POST') {
        const sent = JSON.parse(init.body);
        posted.push([String(url), sent]);
        data = String(url).includes('upsert')
            ? { markup: { ...sent, startLineId: null } }
            : { ok: true };
    }
    return new Response(JSON.stringify(data), { status: 200, headers: { 'Content-Type': 'application/json' } });
};

const { initSongMarkup, teardownSongMarkup } = await import('../appWeb/public_html/js/modules/song-markup.js');

let passed = 0, failed = 0;
async function check(label, fn) {
    try { await fn(); passed++; console.log(`  PASS  ${label}`); }
    catch (e) { failed++; console.log(`  FAIL  ${label}\n        ${e.message}`); }
}
const settle = () => new Promise((r) => setTimeout(r, 20));
const panel = () => document.getElementById('song-markup-note-panel');
const bodies = () => [...panel().querySelectorAll('.song-markup-note-body')].map((n) => n.textContent);

await initSongMarkup();

await check('every note about the whole song is listed', () => {
    assert.deepEqual(bodies().slice(0, 2), ['First note', 'Second note']);
});
await check('a highlight with no line is shown, with its colour and its text as text', () => {
    const lost = panel().querySelector('.song-markup-lost-highlight');
    assert.ok(lost, 'no lost highlight shown');
    assert.ok(lost.querySelector('.markup-hl-green'), 'no colour');
    assert.match(lost.textContent, /green/);
    assert.match(lost.textContent, /<b>why<\/b>/);
    assert.equal(lost.querySelector('b'), null);
});

document.getElementById('btn-my-markup').click();

await check('editing the second note saves that note and keeps the first', async () => {
    const edit = [...panel().querySelectorAll('.song-markup-edit-song-note')];
    assert.equal(edit.length, 2);
    edit[1].click();
    const text = document.getElementById('song-markup-note-text');
    assert.equal(text.value, 'Second note');
    text.value = 'Second, edited';
    document.querySelector('.song-markup-save-note').click();
    await settle();
    assert.equal(posted.at(-1)[1].id, 2);
    assert.deepEqual(bodies().slice(0, 2), ['First note', 'Second, edited']);
});
await check('a highlight with no line can be removed', async () => {
    document.querySelector('.song-markup-popover-close').click();
    const remove = panel().querySelector('.song-markup-remove-lost-highlight');
    assert.ok(remove, 'no remove button');
    remove.click();
    await settle();
    assert.deepEqual(posted.at(-1), ['/api?action=user_markup_delete', { id: 3 }]);
    assert.equal(panel().querySelector('.song-markup-lost-highlight'), null);
});

teardownSongMarkup();
console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
