/**
 * iHymns — the page asks before keeping songs while a church's room pass opens them (#2613, D-266)
 *
 * ELI5: following a church's live service can let a person see songs they could not otherwise see. Nothing from
 * that may be kept on their device. This checks that the page knows when that is the case, and asks before it
 * saves, downloads or remembers anything.
 *
 * Detail: the REAL modules are imported under jsdom: the shared fetch (which notes the server's
 * `X-iHymns-Keep` header), the rule in room-saving.js, the router's song page steps and the save buttons. The
 * last section reads every message that asks the service worker to save something, from the tree. A real
 * browser: NOT RUN here.
 *
 *   node tests/test-room-saving-page.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { JSDOM } from 'jsdom';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = process.env.PUB_ROOT || path.join(root, 'appWeb/public_html');
let failed = 0;
const ok = (l, c, d = '') => { console.log((c ? '  ✅ ' : '  ❌ ') + l + (!c && d ? ' — ' + d : '')); if (!c) failed++; };
const settle = async () => { for (let i = 0; i < 30; i++) await new Promise((r) => setTimeout(r, 0)); };

const dom = new JSDOM('<!doctype html><html><body><div id="page-content"></div></body></html>', { url: 'https://example.test/' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, localStorage: dom.window.localStorage, sessionStorage: dom.window.sessionStorage, location: dom.window.location, CustomEvent: dom.window.CustomEvent, Event: dom.window.Event, HTMLElement: dom.window.HTMLElement });
dom.window.matchMedia = () => ({ matches: false, addEventListener() {} });
const posted = [];
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, serviceWorker: { addEventListener() {}, removeEventListener() {}, controller: { postMessage: (m) => posted.push(m) }, ready: new Promise(() => {}) } }, configurable: true, writable: true });
let keepHeader = null;
let duringFetch = null;
const requests = [];
globalThis.fetch = async (url, init) => {
    requests.push({ url: String(url), init });
    if (duringFetch) duringFetch();
    if (String(url).includes('bulk_audio')) {
        return new Response(JSON.stringify({ audio: [{ url: '/data/audio/MP-1.mp3' }] }), { status: 200, headers: keepHeader ? { 'X-iHymns-Keep': keepHeader } : {} });
    }
    return new Response('<div class="page-song" data-song-id="MP-1" data-songbook="MP"><h1>One</h1></div>', { status: 200, headers: { 'Content-Type': 'text/html', ...(keepHeader ? { 'X-iHymns-Keep': keepHeader } : {}) } });
};

const mod = (p) => import(path.join(pub, 'js', p));
const { setPresenceCookie, clearPresenceCookie } = await mod('utils/presence-identity.js');
const { apiFetch } = await mod('utils/api-client.js');
const room = await mod('modules/room-saving.js').catch(() => null);
if (!room) { ok('js/modules/room-saving.js exists', false); process.exit(1); }
const { mayKeepSongs, ROOM_SAVING_MESSAGE } = room;

const join = (pass) => setPresenceCookie(pass);
const answer = async (keep) => { keepHeader = keep; await apiFetch('/api?page=song&id=MP-1'); };

console.log('may songs be kept?');
clearPresenceCookie();
ok('no room pass: yes', mayKeepSongs() === true);
join('a');
ok('pass held, no answer yet: no', mayKeepSongs() === false);
await answer('no');
ok('the server said no', mayKeepSongs() === false);
await answer('yes');
ok('the server said yes', mayKeepSongs() === true);
await answer(null);
ok('an answer without the header changes nothing', mayKeepSongs() === true);
join('b');
ok('another pass: its own answer is needed', mayKeepSongs() === false);
duringFetch = () => join('c');
await answer('yes');
duringFetch = null;
ok('an answer to a request made under an earlier pass is ignored', mayKeepSongs() === false);
await answer('yes');
room.noteKeepAnswer('b', new Response('', { headers: { 'X-iHymns-Keep': 'no' } }));
ok('a late answer for an earlier pass does not replace this pass\'s answer', mayKeepSongs() === true);
clearPresenceCookie();
ok('after leaving: yes again', mayKeepSongs() === true);

console.log('the song page remembers nothing when its own answer said no');
{
    const { Router } = await mod('modules/router.js');
    for (const [label, keep, pass, want] of [['"no"', 'no', 'd', false], ['"no", service ended while loading', 'no', 'd!', false], ['"yes"', 'yes', 'e', true], ['no service', null, null, true]]) {
        clearPresenceCookie();
        if (pass) join(pass);
        const calls = [];
        const noop = new Proxy(function () {}, { get: (t, k) => (k === 'then' ? undefined : k === Symbol.toPrimitive ? () => '' : noop), apply: () => noop });
        const app = new Proxy({
            history: { recordView: () => calls.push('recordView') },
            transitions: { startLoading() {}, completeLoading() {}, pageIn() {}, runViewTransition: async (fn) => fn() },
        }, { get: (t, k) => (k in t ? t[k] : noop) });
        const r = Object.assign(Object.create(Router.prototype), {
            app, apiUrl: '/api', abortController: null,
            trackRecentSongbook: () => calls.push('recentBook'), loadTranslations() {}, loadRelatedSongs() {},
        });
        keepHeader = keep;
        posted.length = 0; requests.length = 0;
        await r.loadPage('/api?page=song&id=MP-1');
        if (pass === 'd!') clearPresenceCookie();
        r.afterPageLoad('song', { id: 'MP-1' });
        await settle();
        const kept = [posted.some((m) => m.type === 'CACHE_SONG'), calls.includes('recordView'), calls.includes('recentBook'), requests.some((q) => q.url.includes('song_view'))];
        ok(`${label}: copy, recently viewed, recent songbooks and the view count are ${want ? 'kept' : 'skipped'}`, kept.every((k) => k === want), JSON.stringify(kept));
        posted.length = 0; calls.length = 0;
        r.afterPageLoad('songbook', { id: 'MP' });
        ok(`${label}: the songbook page ${want ? 'is' : 'is not'} remembered`, calls.includes('recentBook') === want);
    }
}

console.log('the save buttons');
{
    const { Settings } = await mod('modules/settings.js');
    const { startDownload, resumeDownload } = await mod('modules/downloads.js');
    const { requestSave } = await mod('modules/service-ready.js');
    const { queueAudioCacheForSongbooks } = await mod('modules/offline-ui.js');
    const toasts = [];
    const s = new Settings({ showToast: (t) => toasts.push(t), analytics: null });
    const btn = () => { const b = document.createElement('button'); b.innerHTML = 'Save'; document.body.appendChild(b); return b; };
    clearPresenceCookie(); join('f');
    await answer('no');
    posted.length = 0; requests.length = 0;
    const one = btn(); await s.saveSongOffline('MP-1', one);
    const book = btn(); await s.downloadSongbook('MP', book);
    await startDownload('MP', 'Mission Praise');
    await resumeDownload('j1');
    requestSave(['MP-1'], { postMessage: (m) => posted.push(m) });
    await queueAudioCacheForSongbooks(['MP']);
    ok('nothing is asked of the service worker or the server', posted.length === 0 && requests.length === 0, JSON.stringify([posted, requests]));
    ok('the buttons are left as they were', [one, book].every((b) => !b.disabled && b.innerHTML === 'Save'));
    ok('the person is told why', toasts.includes(ROOM_SAVING_MESSAGE) && document.getElementById('download-bar')?.textContent.includes(ROOM_SAVING_MESSAGE), JSON.stringify(toasts));
    clearPresenceCookie();
    await startDownload('MP', 'Mission Praise');
    ok('after the service, downloading works again', posted.length === 1);
}

console.log('an audio list that may name room-only songs is not handed to the worker (#2614)');
{
    const { queueAudioCacheForSongbooks } = await mod('modules/offline-ui.js');
    const run = async (label, pass, keep, during, want) => {
        clearPresenceCookie();
        if (pass) join(pass);
        if (pass) await answer('yes');
        keepHeader = keep; duringFetch = during; posted.length = 0;
        await queueAudioCacheForSongbooks(['MP']);
        duringFetch = null;
        ok(label, posted.some((m) => m.type === 'CACHE_AUDIO_URLS') === want, JSON.stringify(posted));
    };
    await run('no service: sent', null, null, null, true);
    await run('joined while the list was loading: not sent', null, 'no', () => join('i'), false);
    await run('the list says "no": not sent', 'j', 'no', null, false);
    await run('the list says "no" and the service ended while it loaded: not sent', 'k', 'no', () => clearPresenceCookie(), false);
    clearPresenceCookie();
}

console.log('joining then leaving empties nothing');
{
    const { observeContentScope } = await mod('modules/content-scope.js');
    const sw = navigator.serviceWorker;
    posted.length = 0;
    /* The server judges app_status without the room pass (tests/php/test-room-keep.php), so the word does not move. */
    observeContentScope('public-domain', localStorage, sw);
    join('g'); observeContentScope('public-domain', localStorage, sw);
    clearPresenceCookie(); observeContentScope('public-domain', localStorage, sw);
    ok('no CLEAR_SONG_CACHES is sent', !posted.some((m) => m.type === 'CLEAR_SONG_CACHES'));
}

console.log('from the tree: every request to save something asks first');
{
    const walk = (d) => fs.readdirSync(d, { withFileTypes: true }).flatMap((e) => (e.isDirectory() ? (e.name === 'sw' || e.name === 'vendor' ? [] : walk(path.join(d, e.name))) : e.name.endsWith('.js') ? [path.join(d, e.name)] : []));
    const asks = /(type:\s*'(CACHE_SONG|CACHE_ALL_SONGS|CACHE_AUDIO_URLS|UPDATE_SONG_CACHE|DOWNLOAD_START|DOWNLOAD_RESUME)'|type:\s*DOWNLOAD_MSG\.(START|RESUME))/g;
    /* A function, method or callback opening: the asking must be between the nearest named one and the message. */
    const opening = /^(?:export\s+)?(?:async\s+)?function\b|^ {4}(?:static\s+)?(?:async\s+)?[A-Za-z_$][\w$]*\s*\([^()]*\)\s*\{|addEventListener\('click'/;
    let found = 0;
    const bare = [];
    for (const file of walk(path.join(pub, 'js'))) {
        const code = fs.readFileSync(file, 'utf8').replace(/\/\*[\s\S]*?\*\//g, (c) => c.replace(/[^\n]/g, ' ')).replace(/(^|[\s;{}(),])\/\/[^\n]*/g, '$1');
        for (const m of code.matchAll(asks)) {
            found++;
            const lines = code.slice(0, m.index).split('\n');
            let from = lines.length - 1;
            while (from > 0 && !(opening.test(lines[from]) && !/^\s*(if|for|while|switch|catch)\b/.test(lines[from]))) from--;
            if (!/mayKeepSongs\(\)|\bkeepThisPage\b/.test(lines.slice(from).join('\n'))) bare.push(`${path.relative(pub, file)}:${lines.length}`);
        }
    }
    ok('there are places to check', found >= 9, String(found));
    ok('each one asks mayKeepSongs() first', bare.length === 0, JSON.stringify(bare));
    const sw = fs.readFileSync(path.join(pub, 'service-worker.js.php'), 'utf8');
    ok('room-saving.js is stored for offline use with the app', sw.includes("'/js/modules/room-saving.js'"));
}

console.log(failed ? `\n${failed} failed` : '\nall passed');
process.exit(failed ? 1 : 0);
