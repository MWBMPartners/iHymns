/**
 * iHymns — the leader's controls draw names as TEXT, never as markup (#2423, rule #32 neighbourhood)
 *
 * ELI5: a set list's song titles, step names and set-list names are typed by people. This draws the REAL leader controls in
 * a pretend browser with hostile names (an <img onerror> tag, a <b> tag) and checks that no element is ever created from
 * them: the order list, the set-list drop-down, the "Next:" line and the step card all use textContent.
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };
const dom = new JSDOM('<!doctype html><body><div id="m"></div></body>', { url: 'https://example.test/manage/service-lead' });
globalThis.window = dom.window; globalThis.document = dom.window.document; globalThis.localStorage = dom.window.localStorage; globalThis.location = dom.window.location;
const { ServiceBroadcaster } = await import(pathToFileURL(path.join(root, 'js', 'modules', 'service-broadcast.js')).href);

const EVIL = '<img src=x onerror=alert(1)>';
const LIST = { id: 9, name: 'List ' + EVIL, songs: [{ id: 'CP-1', title: 'One ' + EVIL }, { id: 'CP-2', title: '<b>Two</b>' }], plan: { slots: [{ type: 'prayer', id: 'p1', label: 'Prayer ' + EVIL }, { type: 'song', songId: 'CP-1' }, { type: 'song', songId: 'CP-2' }] } };
const b = new ServiceBroadcaster({
    sessionId: 7, runEnabled: true, mount: document.getElementById('m'), onSessionEnded() {},
    apiCall: async (a, o) => {
        if (a === 'user_setlists') { return { setlists: [LIST] }; }
        if (a === 'songs_index') { return { songs: [{ id: 'CP-1', title: 'One ' + EVIL, number: 1, songbook: 'CP' }] }; }
        if (a === 'song_detail') { return { song: { id: 'CP-1', title: 'One ' + EVIL, components: [{ type: 'verse', number: 1, lines: ['x'], label: EVIL }] } }; }
        return { ok: true };
    },
});
await b.init();
b.chooseSetList('9');
await b.stepSong('next');                 // the step card (Prayer)
const m = document.getElementById('m');
ok(m.querySelector('img') === null && m.querySelector('b') === null, 'no element made from a name (step card, order list, drop-down, line)');
ok(m.textContent.includes(EVIL) && m.textContent.includes('<b>Two</b>'), 'the names are shown, as text');
await b.stepSong('next');                 // a song
ok(m.querySelector('img') === null && m.querySelector('b') === null, 'still none after moving to a song (chips, now-playing, order list)');
b._els.search.value = 'One'; b._renderResults('One');
ok(m.querySelector('img') === null, 'the song picker results are text too');
console.log(failed ? failed + ' FAILED' : 'service broadcast dom: all passed');
process.exit(failed ? 1 : 0);
