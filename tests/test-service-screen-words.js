/**
 * iHymns — the church service big screen can show the words (#2423, item 1)
 *
 * ELI5: runs the real "words on the screen" code in a pretend browser and checks the promises:
 * sections come in the song's arrangement order; a song that can't be shown clears the old words; a slow
 * answer for an earlier song never lands; the copyright line is on the first section only (and never for a
 * public-domain song); the joining code stays visible in both modes; and the borrowed licence cookie is given back.
 */
import path from 'node:path';
import fs from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
const here = path.dirname(fileURLToPath(import.meta.url));
const root = path.join(here, '..', 'appWeb', 'public_html');
const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };

const dom = new JSDOM('<!doctype html><body><div id="overlay"><div id="mount"></div></div></body>', { url: 'https://example.test/manage/service-projection' });
globalThis.location = dom.window.location; globalThis.window = dom.window; globalThis.document = dom.window.document; globalThis.localStorage = dom.window.localStorage;
const imp = (f) => import(pathToFileURL(path.join(root, f)).href);
const W = await imp('js/modules/service-screen-words.js');
const P = await imp('js/utils/presence-identity.js');

const song = (over) => Object.assign({
    id: 'CP-1', isPublicDomain: false, writers: ['A. Writer'], composers: ['B. Composer'], copyrightHolder: 'Some Publisher', copyrightYears: '1999',
    arrangement: [1, 0],
    components: [
        { type: 'verse', number: 1, lines: ['verse one'] },
        { type: 'chorus', number: 1, lines: ['chorus one'] },
    ],
}, over || {});
const mount = () => { const m = document.getElementById('mount'); m.innerHTML = ''; return m; };
const text = (w) => w.element.querySelector('.svc-words-body').textContent;
const tick = () => new Promise((r) => setImmediate(r));
const measure = () => true;

// 1. arrangement order: the first shown section is the arrangement's first (Chorus), not the stored first (Verse)
{
    const w = W.createScreenWords({ mount: mount(), fetchSong: async () => song(), getLicence: () => null, measure });
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    ok(text(w).includes('chorus one'), 'section 0 follows the arrangement order');
    w.update({ currentSongId: 'CP-1', componentIndex: 1, state: {} }); await tick();
    ok(text(w).includes('verse one'), 'section 1 follows the arrangement order');
    w.destroy();
}
// 2. an unavailable song clears the old words and never names the song
{
    const songs = { 'CP-1': song(), 'CP-2': null };
    const w = W.createScreenWords({ mount: mount(), fetchSong: async (id) => songs[id], measure });
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    ok(text(w).includes('chorus one'), 'first song drawn');
    w.update({ currentSongId: 'CP-2', componentIndex: 0, state: {} });
    ok(!text(w).includes('chorus one'), 'old words go at once when the song changes');
    await tick();
    ok(text(w) === W.MSG_UNAVAILABLE, 'an unavailable song shows the plain message');
    ok(!text(w).includes('CP-2'), 'the message never names the song');
    w.update({ currentSongId: 'CP-3', componentIndex: 0, songUnavailable: true, state: {} });
    ok(text(w) === W.MSG_UNAVAILABLE, 'a server "unavailable" flag shows the same message');
    w.update({ currentSongId: null, state: {} });
    ok(text(w) === W.MSG_WAITING, 'no song yet shows the waiting message');
    w.destroy();
}
// 3. a late answer for an earlier song is ignored
{
    const gates = {};
    const fetchSong = (id) => new Promise((res) => { gates[id] = () => res(song({ components: [{ type: 'verse', number: 1, lines: ['words of ' + id] }], arrangement: [] })); });
    const w = W.createScreenWords({ mount: mount(), fetchSong, measure });
    w.update({ currentSongId: 'A-1', componentIndex: 0, state: {} });
    w.update({ currentSongId: 'B-2', componentIndex: 0, state: {} });
    gates['B-2'](); await tick();
    gates['A-1'](); await tick();
    ok(text(w).includes('words of B-2') && !text(w).includes('words of A-1'), 'the slow answer for the earlier song is ignored');
    w.destroy();
}
// 4. copyright line: first section only, none for public domain
{
    const w = W.createScreenWords({ mount: mount(), fetchSong: async () => song(), getLicence: () => null, measure });
    const credit = () => w.element.querySelector('.svc-words-credit');
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    ok(!credit().hidden && credit().textContent.includes('A. Writer') && credit().textContent.includes('Some Publisher'), 'first section carries writers and owner');
    w.update({ currentSongId: 'CP-1', componentIndex: 1, state: {} }); await tick();
    ok(credit().hidden && credit().textContent === '', 'the second section has no copyright line');
    w.destroy();
    const w2 = W.createScreenWords({ mount: mount(), fetchSong: async () => song({ isPublicDomain: true }), measure });
    w2.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    ok(w2.element.querySelector('.svc-words-credit').hidden, 'no copyright line for a public-domain song');
    w2.destroy();
    ok(W.copyrightLine(song(), '12345').includes('CCLI Copyright Licence #12345'), 'the licence wording is added when the church has a licence');
}
// 5. blackout and logo show no words; words write with textContent only
{
    const states = [];
    const w = W.createScreenWords({ mount: mount(), fetchSong: async () => song({ components: [{ type: 'verse', number: 1, lines: ['<b>x</b>'] }], arrangement: [] }), onDisplayState: (s) => states.push(s), measure });
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    ok(w.element.querySelector('b') === null && text(w).includes('<b>x</b>'), 'lyrics are written as text, never as markup');
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: { displayState: 'blackout' } });
    ok(text(w) === '' && states.includes('blackout'), 'blackout clears the words');
    w.destroy();
}
// 6. only one instance survives (rule #32)
{
    const m = mount();
    W.createScreenWords({ mount: m, fetchSong: async () => null, measure });
    W.createScreenWords({ mount: m, fetchSong: async () => null, measure });
    ok(m.querySelectorAll('.svc-words').length === 1, 'starting again leaves one words element');
}
// 7. the joining code is visible in both modes
{
    const ov = document.getElementById('overlay');
    W.applyShowMode(ov, W.SHOW_WORDS); ok(ov.classList.contains('svc-words-mode'), 'words mode sets its class');
    W.applyShowMode(ov, W.SHOW_CODE); ok(!ov.classList.contains('svc-words-mode'), 'code mode clears it');
    const page = fs.readFileSync(path.join(root, 'manage', 'service-projection.php'), 'utf8');
    ok(!/svc-words-mode[^{]*#svc-proj-code[^{]*\{[^}]*display\s*:\s*none/.test(page) && !/#svc-proj-code[^{]*\{[^}]*display\s*:\s*none/.test(page), 'the page CSS never hides the joining code');
    ok(W.showPrefGet({ getItem: () => 'bogus' }) === W.SHOW_CODE, 'an unknown remembered choice means code only');
}
// 8. the borrowed cookie is put back
{
    P.setPresenceCookie('earlier-token');
    const restore = P.swapPresenceCookie('screen-token');
    ok(P.readPresenceCookie() === 'screen-token', 'the screen token is set while words are on');
    restore(); restore();
    ok(P.readPresenceCookie() === 'earlier-token', 'the earlier cookie comes back (and a second restore does nothing)');
    P.clearPresenceCookie();
    const r2 = P.swapPresenceCookie('screen-token'); r2();
    ok(P.readPresenceCookie() === null, 'no earlier cookie means it is cleared again');
}
console.log(failed ? failed + ' FAILED' : 'service screen words: all passed');
process.exit(failed ? 1 : 0);
