/**
 * iHymns - the leader's private notes on set list songs (#2305, D-037, plan phase W8)
 *
 * ELI5
 * ----
 * A leader can write a note against a song in their own set list. This runs the
 * REAL code: the cleaning rules, the real set list class (a note is saved on the
 * right song, not the wrong one), the real note box in a pretend browser, and the
 * real sign-out clearing. It then reads the real source to prove the note is
 * never handed to people following along, the projector or share links, that the
 * buttons are 44px, and that the cleaning matches the server's (rule #35).
 *
 * Each source rule is also run on a deliberately broken copy and must go red.
 *
 *   node tests/test-leader-notes.js
 */
import { readFileSync, readdirSync } from 'node:fs';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const PUB = join(here, '..', 'appWeb', 'public_html');
const MODULES = join(PUB, 'js', 'modules');
const read = (p) => readFileSync(p, 'utf8');
const strip = (s) => s.replace(/\/\*[\s\S]*?\*\//g, (m) => m.replace(/[^\n]/g, ' ')).replace(/(^|[^:'"`\\])\/\/[^\n]*/g, '$1');
const url = (p) => pathToFileURL(p).href;

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` - ${detail}` : ''}`); }
}

const dom = new JSDOM('<!doctype html><body><button id="opener">x</button></body>', { url: 'https://example.test/' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, localStorage: dom.window.localStorage, CustomEvent: dom.window.CustomEvent, Event: dom.window.Event });
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

const notes = await import(url(join(MODULES, 'leader-notes.js')));

console.log('1 - cleaning and changing an entry (real leader-notes.js)');
check('line breaks normalised, control characters removed, trimmed', notes.cleanLeaderNote('  a\r\nb\u0001c\r ') === 'a\nbc');
check('cut at the limit by whole characters', Array.from(notes.cleanLeaderNote('\u{1F3B5}'.repeat(2500))).length === notes.LEADER_NOTE_MAX);
check('not text means no note', notes.cleanLeaderNote(null) === '' && notes.cleanLeaderNote(5) === '');
const entry = { id: 'A-1', title: 'T', songbook: 'A', number: 1, arrangement: [0, 1], futureKey: { x: 1 } };
const noted = notes.withNote(entry, '  Key of G ');
check('a note is added and every other key (known or unknown) is kept', noted.notes === 'Key of G' && noted.futureKey.x === 1 && noted.arrangement.length === 2 && !('notes' in entry));
check('clearing a note that exists stores an empty string (so the next sync clears it on the server)', notes.withNote(noted, '   ').notes === '');
check('clearing a note that never existed adds no key', !('notes' in notes.withNote(entry, '')));
check('entryNote reads text only', notes.entryNote(noted) === 'Key of G' && notes.entryNote({ notes: 5 }) === '' && notes.entryNote(null) === '');
check('hasAnyNote', notes.hasAnyNote([entry, noted]) && !notes.hasAnyNote([entry]) && !notes.hasAnyNote(null));

console.log('\n2 - the cleaning and the limit agree with the server (rule #35)');
const phpSrc = read(join(PUB, 'includes', 'setlist_collab.php'));
const phpMax = Number(/function setlistLeaderNoteMax\(\): int\s*\{\s*return (\d+);/.exec(phpSrc)?.[1]);
check('the limit is the same number in PHP and JavaScript', phpMax === notes.LEADER_NOTE_MAX, `php ${phpMax}`);
const phpClean = /function setlistLeaderNoteClean[\s\S]*?\n\}/.exec(phpSrc)?.[0] || '';
check('the PHP cleaner removes the same control range, normalises line breaks and trims',
    phpClean.includes('\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F') && phpClean.includes('"\\r\\n"') && /trim\(/.test(phpClean));
const jsSrc = strip(read(join(MODULES, 'leader-notes.js')));
check('the JavaScript cleaner removes the same control range', jsSrc.includes('\\u0000-\\u0008\\u000B\\u000C\\u000E-\\u001F\\u007F'));

console.log('\n3 - the real set list class');
const { SetList } = await import(url(join(MODULES, 'setlist.js')) + '?n=' + Math.random());
const C = await import(url(join(PUB, 'js', 'constants.js')));
const app = { config: { apiUrl: '/api' }, syncStorage() {}, showToast() {}, userAuth: { isLoggedIn: () => false, getUser: () => null, authHeaders: () => ({}) } };
const sl = new SetList(app);
localStorage.setItem(C.STORAGE_SETLISTS, JSON.stringify([{ id: 'L1', name: 'Sunday', songs: [
    { id: 'A-1', title: 'One', songbook: 'A', number: 1, futureKey: 'keep' }, { id: 'B-2', title: 'Two', songbook: 'B', number: 2 }] }]));
check('a note is saved on the song at that place', sl.setSongNote('L1', 1, 'B-2', 'Slow start') === true && sl.getSongNote('L1', 'B-2') === 'Slow start');
check('the other song and every unknown key are untouched', sl.getSongNote('L1', 'A-1') === '' && sl.getAll()[0].songs[0].futureKey === 'keep');
check('a note is refused when the place now holds a different song (never the wrong words, rule #51)',
    sl.setSongNote('L1', 0, 'B-2', 'wrong') === false && sl.getSongNote('L1', 'A-1') === '' && sl.getSongNote('L1', 'B-2') === 'Slow start');
check('a place that does not exist is refused', sl.setSongNote('L1', 9, 'B-2', 'x') === false && sl.setSongNote('nope', 0, 'A-1', 'x') === false);
sl.setSongNote('L1', 1, 'B-2', '');
check('clearing leaves an empty string (the clear marker)', sl.getAll()[0].songs[1].notes === '' && sl.getSongNote('L1', 'B-2') === '');
check('a song moved to another place keeps its note on the song', (() => {
    sl.setSongNote('L1', 0, 'A-1', 'On A');
    sl.moveSong('L1', 0, 1);
    return sl.getAll()[0].songs[1].id === 'A-1' && sl.getSongNote('L1', 'A-1') === 'On A';
})());
check('a note on a list that is not the person\'s own is never read (no such list)', sl.getSongNote('shared-xyz', 'A-1') === '');

console.log('\n4 - the note box (real service-mode.js, pretend browser)');
const ui = await import(url(join(MODULES, 'service-mode.js')));
let saved = null;
const el = ui.openNotesDialog({ title: 'Amazing Grace', text: 'Existing', onSave: (t) => { saved = t; } });
const box = el.querySelector('textarea');
check('a labelled modal dialog with a labelled text box', el.getAttribute('role') === 'dialog' && el.getAttribute('aria-modal') === 'true'
    && !!document.getElementById(el.getAttribute('aria-labelledby')) && !!el.querySelector(`label[for="${box.id}"]`));
check('it starts with the saved note, has a limit and a live count', box.value === 'Existing' && box.maxLength === 2000 && /8 of 2000/.test(el.querySelector('[data-notes-count]').textContent));
check('it tells the person who can NOT see the note', /Only you can see this/.test(el.textContent) && /following along/.test(el.textContent));
box.value = '  Key of G\r\n'; box.dispatchEvent(new dom.window.Event('input'));
el.querySelector('[data-notes-save]').click();
check('Save passes the cleaned text and closes', saved === 'Key of G' && !document.getElementById('service-notes-dialog'));
saved = null;
const el2 = ui.openNotesDialog({ title: 'X', text: '', onSave: (t) => { saved = t; } });
el2.querySelector('textarea').value = 'typed';
el2.querySelector('[data-notes-cancel]').click();
check('Cancel saves nothing', saved === null && !document.getElementById('service-notes-dialog'));
const el3 = ui.openNotesDialog({ title: 'X', text: '', onSave: (t) => { saved = t; } });
el3.dispatchEvent(new dom.window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
check('Escape saves nothing', saved === null && !document.getElementById('service-notes-dialog'));
const el4 = ui.openNotesDialog({ title: '<img src=x onerror=1>', text: '<script>1</script>', onSave() {} });
check('markup in the title or the note is only ever text', !el4.querySelector('img') && !el4.querySelector('script') && el4.querySelector('textarea').value === '<script>1</script>');
ui.teardownServiceUi();
check('the shared teardown removes it (rule #32)', !document.getElementById('service-notes-dialog'));

console.log('\n5 - sign-out clears the notes (real account-data-owner.js, rule #54)');
const owner = await import(url(join(MODULES, 'account-data-owner.js')));
localStorage.setItem(C.STORAGE_SETLISTS, JSON.stringify([{ id: 'L1', name: 'S', songs: [{ id: 'A-1', notes: 'private' }] }]));
check('the set list store (where notes live) is on the personal list', owner.PERSONAL_DATA_KEYS.includes(C.STORAGE_SETLISTS));
owner.clearPersonalDataAtSignOut(localStorage);
check('after sign-out the note is nowhere in the browser store', localStorage.getItem(C.STORAGE_SETLISTS) === null
    && !Object.keys(localStorage).some((k) => (localStorage.getItem(k) || '').includes('private')));
const constSrc = strip(read(join(PUB, 'js', 'constants.js')));
check('notes have no storage key of their own (they ride the set list, so there is nothing to forget to clear)', !/STORAGE_[A-Z_]*NOTE/.test(constSrc));

console.log('\n6 - source rules');
const setlistSrc = strip(read(join(MODULES, 'setlist.js')));
const modSrc = strip(read(join(MODULES, 'service-mode.js')));
const css = read(join(PUB, 'css', 'app.css'));
const never = (srcs) => srcs.filter(([, s]) => /\bentryNote\b|\.notes\b|['"`]notes['"`]|leader-notes/.test(s)).map(([n]) => n);
const neverFiles = readdirSync(MODULES).filter((f) => /^(service-broadcast|service-follow.*|present-mode|print|share.*|setlist-share.*)\.js$/.test(f));
check('the never-notes file list found real files', neverFiles.length >= 4, neverFiles.join());
check('no follower, projector, print or share code reads a note: ' + never(neverFiles.map((f) => [f, strip(read(join(MODULES, f)))])).join() || 'none',
    never(neverFiles.map((f) => [f, strip(read(join(MODULES, f)))])).length === 0);
const sharePayloads = [...setlistSrc.matchAll(/songs:\s*list\.songs\.map\(s => s\.id\)/g)].length;
check('both share payloads send song ids only', sharePayloads === 2, `found ${sharePayloads}`);
const judgeWiring = (sl2, mod, c) => {
    const p = [];
    if (!/btn-song-notes/.test(sl2)) p.push('no per-song notes button');
    if (!/_serviceLeaderNote\(songId\)/.test(sl2) || !/data-service-notes/.test(sl2)) p.push('the service bar has no Notes button');
    if (!/ctx\.source !== 'own'/.test(sl2)) p.push('notes are not limited to the own list');
    if (!/hits\.length !== 1/.test(sl2)) p.push('a repeated song is not skipped');
    if (!/entry\.id !== songId/.test(sl2)) p.push('the place and the song are not checked together');
    if (!/'service-notes-dialog'\]/.test((/SERVICE_OVERLAY_IDS\s*=\s*\[([^\]]*)\]/.exec(mod) || [])[0] + "'")) p.push('the notes box is not in the teardown list');
    if (!/\.setlist-note-btn\s*\{[^}]*min-width:\s*44px[^}]*min-height:\s*44px/.test(c)) p.push('the notes button is under 44px');
    if (/innerHTML[^;]*(box|notes)\.value|\.value\s*=\s*[^;]*escapeHtml/.test(mod)) p.push('the note is drawn as markup');
    return p;
};
check('the screens are wired the way the rules need', judgeWiring(setlistSrc, modSrc, css).length === 0, judgeWiring(setlistSrc, modSrc, css).join('; '));

console.log('\n7 - mutation proofs (break, see red)');
const mutate = (label, fn) => {
    const [a, b, c] = fn(setlistSrc, modSrc, css);
    check(`mutation caught: ${label}`, judgeWiring(a, b, c).length > 0);
};
mutate('own-list limit removed', (a, b, c) => [a.replaceAll("ctx.source !== 'own'", 'false'), b, c]);
mutate('repeated-song skip removed', (a, b, c) => [a.replace('hits.length !== 1', 'false'), b, c]);
mutate('place-and-song check removed', (a, b, c) => [a.replace('entry.id !== songId', 'false'), b, c]);
mutate('notes box left out of teardown', (a, b, c) => [a, b.replace(", 'service-notes-dialog'", ''), c]);
mutate('button shrunk', (a, b, c) => [a, b, c.replace(/(\.setlist-note-btn\s*\{[^}]*)min-height:\s*44px/, '$1min-height: 30px')]);
mutate('Notes button removed from the bar', (a, b, c) => [a.replaceAll('data-service-notes', 'data-x'), b, c]);
check('mutation caught: a share file that reads a note', never([['x.js', strip("const n = entry.notes;")]]).length === 1);

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
