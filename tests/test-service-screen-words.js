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

/* The shape of a REAL song_detail reply (SongData::_fetchSongRow / getSongById): lyricsPublicDomain and musicPublicDomain are
   the public-domain fields; `isPublicDomain` is a SONGBOOK field and is never on a song. Section 0b below checks these names
   against the PHP source so this fixture cannot drift into an invented shape. */
const song = (over) => Object.assign({
    id: 'CP-1', lyricsPublicDomain: false, musicPublicDomain: false, writers: ['A. Writer'], composers: ['B. Composer'], copyrightHolder: 'Some Publisher', copyrightYears: '1999',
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

// 0b. the fields the screen reads are the fields song_detail really has (found in the PHP source, not typed here)
{
    const src = fs.readFileSync(path.join(root, 'includes', 'SongData.php'), 'utf8');
    for (const f of ['lyricsPublicDomain', 'musicPublicDomain', 'copyrightHolder', 'copyrightYears', 'writers', 'composers', 'arrangement']) {
        ok(src.includes("'" + f + "'") || src.includes('AS ' + f), 'song_detail really has the field ' + f);
    }
    const wsrc = fs.readFileSync(path.join(root, 'js', 'modules', 'service-screen-words.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
    ok(!/\.isPublicDomain\b/.test(wsrc), 'the screen never reads the songbook field isPublicDomain');
    ok(/\.lyricsPublicDomain\b/.test(wsrc), 'the screen reads the real lyricsPublicDomain field');
}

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
    const w2 = W.createScreenWords({ mount: mount(), fetchSong: async () => song({ lyricsPublicDomain: true }), getLicence: () => '12345', measure });
    w2.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    ok(w2.element.querySelector('.svc-words-credit').hidden && w2.element.querySelector('.svc-words-credit').textContent === '', 'no copyright line and no licence claim for a public-domain song');
    w2.destroy();
    ok(W.copyrightLine(song({ lyricsPublicDomain: true }), '12345') === null, 'copyrightLine is null for public-domain words, licence or not');
    ok(W.copyrightLine(song(), '12345').includes('CCLI Copyright Licence #12345'), 'the licence wording is added when the church has a licence');
    ok(!W.copyrightLine(song(), '').includes('Licence'), 'a blank licence number prints no licence line');
    ok(!W.copyrightLine(song(), '   ').includes('Licence'), 'a spaces-only licence number prints no licence line');
    ok(W.copyrightLine(song({ writers: [], composers: [], copyrightHolder: '', copyrightYears: '' }), '') === null, 'nothing to say and a blank licence: no line at all');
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
// 8b. the borrowed cookie is put back only if it is still the screen's own, and a borrow that was never given back is undone on the next load
{
    globalThis.sessionStorage = dom.window.sessionStorage;
    P.setPresenceCookie('earlier-token');
    const restore = P.swapPresenceCookie('screen-token');
    P.setPresenceCookie('someone-elses-newer-token');   /* another tab / a fresh pass took over meanwhile */
    restore();
    ok(P.readPresenceCookie() === 'someone-elses-newer-token', 'a newer pass set by someone else is left alone when the screen restores');
    /* a crash: the borrow was never restored */
    P.setPresenceCookie('earlier-token');
    P.swapPresenceCookie('screen-token');
    ok(P.readPresenceCookie() === 'screen-token', 'borrowed');
    P.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'earlier-token', 'after a crash the next load gives the earlier pass back');
    P.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'earlier-token', 'recovering twice does nothing more');
    /* recovery must not touch a cookie that has moved on */
    P.swapPresenceCookie('screen-token'); P.setPresenceCookie('fresh'); P.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'fresh', 'recovery leaves a cookie that has moved on alone');
    P.clearPresenceCookie();
}
// 8c. two Words tabs in one browser (review round 2): the person's ORIGINAL value comes back only when the LAST tab ends
{
    globalThis.sessionStorage = dom.window.sessionStorage;
    const P2 = await import(pathToFileURL(path.join(root, 'js/utils/presence-identity.js')).href + '?tab=2');   /* a second page load = its own tab id */
    P.clearPresenceCookie(); dom.window.localStorage.clear();
    P.setPresenceCookie('original');
    const endA = P.swapPresenceCookie('tok-A');
    const endB = P2.swapPresenceCookie('tok-B');
    ok(P.readPresenceCookie() === 'tok-B', 'the second tab borrows too');
    endA();
    ok(P.readPresenceCookie() === 'tok-B', 'A closing first leaves B working (not A\'s old token, not the original yet)');
    endB();
    ok(P.readPresenceCookie() === 'original', 'B closing last puts the ORIGINAL value back, never A\'s token');
    /* the other order, and a person who had no cookie at all */
    P.clearPresenceCookie();
    const a2 = P.swapPresenceCookie('tok-A'); const b2 = P2.swapPresenceCookie('tok-B');
    b2(); ok(P.readPresenceCookie() === 'tok-A', 'B closing first leaves A working');
    a2(); ok(P.readPresenceCookie() === null, 'the last one out clears it when there was no earlier cookie');
    ok(dom.window.localStorage.getItem('ihymns_sf_borrow_ledger') === null, 'the shared record is gone at the end');
    /* recovery on load must not take a pass from a still-live duplicated tab */
    P.setPresenceCookie('original');
    const live = P2.swapPresenceCookie('tok-live');
    const rec = dom.window.sessionStorage.getItem('ihymns_sf_borrowed');       /* what a duplicated tab would inherit */
    dom.window.sessionStorage.clear();
    dom.window.sessionStorage.setItem('ihymns_sf_borrowed', rec);
    P.recoverBorrowedPresenceCookie();                                           /* the "duplicate" loads */
    ok(P.readPresenceCookie() === 'tok-live', 'a duplicated tab does not take the pass from a tab that is still alive');
    live();
    ok(P.readPresenceCookie() === 'original', 'and the live tab can still give it back');
    P.clearPresenceCookie(); dom.window.localStorage.clear(); dom.window.sessionStorage.clear();
}
// 8d. review round 3: a crash then a reload within 30 seconds, a full/cleared shared record, a dead tab's pass, a clock set back
{
    globalThis.sessionStorage = dom.window.sessionStorage;
    const realPerf = Object.getOwnPropertyDescriptor(globalThis, 'performance');
    const navType = (t) => Object.defineProperty(globalThis, 'performance', { value: { getEntriesByType: () => [{ type: t }] }, configurable: true, writable: true });
    const fresh = async (n) => import(pathToFileURL(path.join(root, 'js/utils/presence-identity.js')).href + '?r3=' + n);
    const reset = () => { P.clearPresenceCookie(); dom.window.localStorage.clear(); dom.window.sessionStorage.clear(); };
    // (i) crash, then a RELOAD at once (heartbeat still fresh): the pass IS given back; a duplicated tab (same record, type navigate) is not
    reset(); P.setPresenceCookie('original');
    const T1 = await fresh(1);
    T1.swapPresenceCookie('tok-1');                          /* the page "crashes": never restored, heartbeat still fresh */
    const T2 = await fresh(2);                               /* the reloaded page = a new page id, same sessionStorage */
    navType('reload'); T2.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'original', 'a reload within 30 s still gives the earlier pass back');
    reset(); P.setPresenceCookie('original');
    const T3 = await fresh(3); T3.swapPresenceCookie('tok-3');
    const T4 = await fresh(4);
    navType('navigate'); T4.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'tok-3', 'a duplicated tab (not a reload) leaves a live tab\'s pass alone');
    ok(dom.window.sessionStorage.getItem('ihymns_sf_borrowed') === null, 'and forgets the copy it inherited, so a later reload of the duplicate cannot take it');
    // a dead tab's pass is never put back while another tab is working
    reset(); P.setPresenceCookie('original');
    const A = await fresh(5); const B = await fresh(6);
    A.swapPresenceCookie('tok-A');
    const recA = dom.window.sessionStorage.getItem('ihymns_sf_borrowed');
    B.swapPresenceCookie('tok-B');
    dom.window.localStorage.removeItem('ihymns_sf_hb_' + JSON.parse(recA).id);         /* A crashed */
    P.setPresenceCookie('tok-A');                                                      /* the cookie is still A's */
    dom.window.sessionStorage.setItem('ihymns_sf_borrowed', recA);
    navType('reload'); P.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'tok-B', "recovering a crashed tab hands the cookie to the tab still working, never back to the dead tab's pass");
    // (ii) the shared record is cleared while Words is on: the earlier value still comes back, from the tab itself
    reset(); P.setPresenceCookie('original');
    const C = await fresh(7);
    const endC = C.swapPresenceCookie('tok-C');
    dom.window.localStorage.clear();
    endC();
    ok(P.readPresenceCookie() === 'original', 'with the shared record cleared, closing still gives the earlier pass back');
    reset(); P.setPresenceCookie('original');
    const D = await fresh(8); D.swapPresenceCookie('tok-D'); dom.window.localStorage.clear();
    const E = await fresh(9); navType('reload'); E.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'original', 'a crash plus a cleared shared record: the next load still gives the earlier pass back');
    reset(); P.clearPresenceCookie();
    const F = await fresh(10); const endF = F.swapPresenceCookie('tok-F'); dom.window.localStorage.clear(); endF();
    ok(P.readPresenceCookie() === null, 'no earlier cookie and no shared record: cleared again');
    // a fresh sign-in cookie set while others borrow becomes the value that goes back
    reset(); P.setPresenceCookie('original');
    const G = await fresh(11); const H = await fresh(12);
    const endG = G.swapPresenceCookie('tok-G');
    P.setPresenceCookie('fresh-signin');
    const endH = H.swapPresenceCookie('tok-H');
    endG(); endH();
    ok(P.readPresenceCookie() === 'fresh-signin', 'a cookie that was not a borrowed token becomes the one put back');
    // a heartbeat dated in the future is treated as dead, and stale heartbeat keys are swept
    reset(); P.setPresenceCookie('original');
    const J = await fresh(13); J.swapPresenceCookie('tok-J');
    const recJ = JSON.parse(dom.window.sessionStorage.getItem('ihymns_sf_borrowed'));
    dom.window.localStorage.setItem('ihymns_sf_hb_' + recJ.id, String(Date.now() + 3600000));
    dom.window.localStorage.setItem('ihymns_sf_hb_oldtab', String(Date.now() - 3600000));
    const K = await fresh(14); navType('navigate'); K.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'original', 'a heartbeat from the future counts as a dead tab');
    const L = await fresh(15); L.swapPresenceCookie('tok-L');
    ok(dom.window.localStorage.getItem('ihymns_sf_hb_oldtab') === null, 'stale heartbeat keys are swept');
    // a NEW tab (no record of its own) after every borrowing tab crashed: the original comes back
    reset(); P.setPresenceCookie('original');
    const Q1 = await fresh(20); Q1.swapPresenceCookie('tok-Q1');
    const qRec = JSON.parse(dom.window.sessionStorage.getItem('ihymns_sf_borrowed'));
    dom.window.localStorage.setItem('ihymns_sf_hb_' + qRec.id, String(Date.now() - 3600000));   /* its heartbeat is long stale */
    dom.window.sessionStorage.clear();                                                           /* a new tab has no record of its own */
    const Q2 = await fresh(21); navType('navigate'); Q2.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'original', 'a new tab after every borrower crashed gives the original pass back');
    ok(dom.window.localStorage.getItem('ihymns_sf_borrow_ledger') === null, 'and clears the shared record');
    // ... but not while a borrower is still alive, and not over a cookie someone else has set
    reset(); P.setPresenceCookie('original');
    const Q3 = await fresh(22); Q3.swapPresenceCookie('tok-Q3'); dom.window.sessionStorage.clear();
    const Q4 = await fresh(23); navType('navigate'); Q4.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'tok-Q3', 'a new tab leaves the pass alone while a borrower is still alive');
    reset(); P.setPresenceCookie('original');
    const Q5 = await fresh(24); Q5.swapPresenceCookie('tok-Q5');
    const q5 = JSON.parse(dom.window.sessionStorage.getItem('ihymns_sf_borrowed'));
    dom.window.localStorage.setItem('ihymns_sf_hb_' + q5.id, String(Date.now() - 3600000)); dom.window.sessionStorage.clear();
    P.setPresenceCookie('fresh-signin');
    const Q6 = await fresh(25); navType('navigate'); Q6.recoverBorrowedPresenceCookie();
    ok(P.readPresenceCookie() === 'fresh-signin', 'a cookie someone else set meanwhile is left alone');
    if (realPerf) { Object.defineProperty(globalThis, 'performance', realPerf); } else { delete globalThis.performance; }
    reset();
}
// 9. a blink while loading the words is NOT "can't be shown": it says it is loading and tries again; only a clear "no" is final
{
    const timers = [];
    let calls = 0;
    const fetchSong = () => { calls++; return calls < 3 ? Promise.reject(new Error('offline')) : Promise.resolve(song()); };
    const w = W.createScreenWords({ mount: mount(), fetchSong, measure, setTimer: (fn, ms) => { timers.push({ fn, ms }); return timers.length; }, clearTimer: (h) => { if (timers[h - 1]) { timers[h - 1].dead = true; } } });
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick(); await tick();
    ok(text(w) === W.MSG_RETRYING, 'a failed load says it is loading, never "can\'t be shown"');
    ok(timers.length === 1 && timers[0].ms >= 1000, 'a retry is scheduled with a pause');
    timers[0].fn(); await tick(); await tick();
    ok(text(w) === W.MSG_RETRYING && timers.length === 2 && timers[1].ms > timers[0].ms, 'the second failure waits longer');
    timers[1].fn(); await tick(); await tick();
    ok(text(w).includes('chorus one'), 'when the connection is back the words appear');
    w.destroy();
    /* a retry that is overtaken by a newer song never lands */
    const t2 = []; let n = 0;
    const w2 = W.createScreenWords({ mount: mount(), fetchSong: (id) => { n++; return id === 'A-1' ? Promise.reject(new Error('x')) : Promise.resolve(song({ components: [{ type: 'verse', number: 1, lines: ['words of B'] }], arrangement: [] })); }, measure, setTimer: (fn) => { t2.push(fn); return t2.length; }, clearTimer: () => {} });
    w2.update({ currentSongId: 'A-1', componentIndex: 0, state: {} }); await tick(); await tick();
    w2.update({ currentSongId: 'B-2', componentIndex: 0, state: {} }); await tick();
    const before = n; t2.forEach((f) => f()); await tick();
    ok(n === before && text(w2).includes('words of B'), 'an old retry does nothing once a newer song has arrived');
    w2.destroy();
    /* a clear "no" (null) is final and never retried */
    const t3 = [];
    const w3 = W.createScreenWords({ mount: mount(), fetchSong: async () => null, measure, setTimer: (fn) => { t3.push(fn); return 1; }, clearTimer: () => {} });
    w3.update({ currentSongId: 'X-1', componentIndex: 0, state: {} }); await tick();
    ok(text(w3) === W.MSG_UNAVAILABLE && t3.length === 0, 'a clear "no" shows the message and is not retried');
    w3.destroy();
}
// 10. the first-section line, the cue label and every lyric line are text, never markup; clearing removes the column marker
{
    const w = W.createScreenWords({ mount: mount(), fetchSong: async () => song({ writers: ['<img src=x onerror=1>'], copyrightHolder: '<b>Pub</b>' }), getLicence: () => '<i>9</i>', measure });
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    const cr = w.element.querySelector('.svc-words-credit');
    ok(cr.querySelector('img, b, i') === null && cr.textContent.includes('<img src=x onerror=1>'), 'the credit line is written as text');
    w.update({ currentSongId: null, state: { run: { current: { kind: 'cue', label: '<u>Prayer</u>' } } } });
    ok(w.element.querySelector('u') === null && text(w).includes('<u>Prayer</u>'), 'the step label is written as text');
    ok(!w.element.querySelector('.svc-words-body').hasAttribute('data-columns'), 'clearing removes the old column marker');
    w.destroy();
}
// 11. the two-column fit is measured in its final layout (the marker is already set when the size is tried)
{
    const seen = [];
    const w = W.createScreenWords({ mount: mount(), fetchSong: async () => song(), measure: undefined, getLicence: () => null });
    const body = () => w.element.querySelector('.svc-words-body');
    Object.defineProperty(dom.window.HTMLElement.prototype, 'scrollHeight', { configurable: true, get() { seen.push(this.getAttribute('data-columns')); return 0; } });
    w.update({ currentSongId: 'CP-1', componentIndex: 0, state: {} }); await tick();
    delete dom.window.HTMLElement.prototype.scrollHeight;
    ok(seen.length > 0 && seen.every((v) => v === '1' || v === '2'), 'every fit measurement happens with data-columns already set');
    w.destroy();
}
console.log(failed ? failed + ' FAILED' : 'service screen words: all passed');
process.exit(failed ? 1 : 0);
