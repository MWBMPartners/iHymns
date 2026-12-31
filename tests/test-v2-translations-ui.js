/**
 * iHymns — v2 Song Editor "Same hymn in other languages" panel guard (#1601, D-144)
 *
 * Checks, from the source, that the translation-links panel: is mounted in the Links tab and in the new-song
 * "save first" list; sends nothing until Save (the only api.saveTranslations call sits inside a queued send);
 * sends the list as loaded (`base`) with the wanted list; branches on status + reason, never on the server's
 * sentence (rule #35); never calls raw fetch (rule #31); and that the server side keeps its three promises:
 * the two reads are GET-safe, the save needs edit_songs, and a missing list or base is a 400, never "empty".
 *
 *   node tests/test-v2-translations-ui.js
 *
 * The merge after a "changed" refusal and changes made while a Save is in flight are BEHAVIOUR tests: the real
 * panel and the real pending queue run in jsdom against a fake server.
 *
 * Every check was proven able to fail by breaking a copy (see the task report); the comment stripping is itself
 * checked below (rule #34).
 */
import { readFileSync, writeFileSync, mkdtempSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { JSDOM } from 'jsdom';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const WEB = join(ROOT, 'appWeb', 'public_html');
const read = (...p) => readFileSync(join(WEB, ...p), 'utf8');
/* Overridable so a deliberately broken COPY can be tested without touching the real files. */
const PANEL = process.env.IHYMNS_TEST_PANEL_JS ? readFileSync(process.env.IHYMNS_TEST_PANEL_JS, 'utf8') : read('manage', 'editor', 'v2', 'translations-panel.js');
const API2 = process.env.IHYMNS_TEST_API2 ? readFileSync(process.env.IHYMNS_TEST_API2, 'utf8') : read('manage', 'editor', 'api2.php');
const CLIENT = read('manage', 'editor', 'v2', 'api-client.js');
const SHELL = read('manage', 'editor', 'editor2.php');
const DRAFT = read('manage', 'editor', 'v2', 'draft-song.js');
const CORE = read('includes', 'song_translations_panel.php');

const stripJs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:\\])\/\/[^\n]*/g, '$1');
const stripPhp = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\n)\s*(\/\/|#)[^\n]*/g, '$1');
let pass = 0, fail = 0;
const check = (label, ok, detail = '') => { if (ok) { pass++; console.log('  PASS  ' + label); } else { fail++; console.log('  FAIL  ' + label + (detail ? ' - ' + detail : '')); } };

const panel = stripJs(PANEL);
const api2 = stripPhp(API2);

check('the comment stripper removes a mention that would otherwise pass', !/fetch\(/.test(stripJs('/* fetch( */ // fetch(\nconst a = 1;')));
check('the panel exports mountTranslationsPanel and returns a teardown', /export function mountTranslationsPanel/.test(panel) && /return function teardown\(\)/.test(panel));
check('the panel never calls raw fetch (rule #31)', !/\bfetch\s*\(/.test(panel));
check('api.saveTranslations is called only inside the queued send (nothing is sent on pick or typing)',
    (panel.match(/api\.saveTranslations\(/g) || []).length === 1
    && /queueWrite\(q, QUEUE_KEY,[^;]*=> send\(\)/.test(panel)
    && /async function send\(\)\s*\{[\s\S]*?api\.saveTranslations\(/.test(panel));
check('a "changed" refusal is told apart by status + reason, never the sentence (rule #35)',
    /e\.status === 409 && e\.reason === 'changed'/.test(panel) && !/e\.message\.(match|includes|indexOf|startsWith)|\/changed\/\.test\(e\.message/.test(panel));
check('a link whose language is blank or und is refused before anything is held', /toLowerCase\(\) === 'und'/.test(panel) && /Set the language of/.test(panel));
check('a song cannot be linked to itself', /cannot be linked to itself/.test(panel));
check('the panel is mounted in the Links tab and listed for a not-yet-saved song',
    /id="v2-translations"/.test(SHELL) && /mountTranslationsPanel\(byId\('v2-translations'\), ctx\)/.test(SHELL) && /'v2-translations':/.test(DRAFT));
check('the shell\'s auto-save asks each list to leave held changes waiting', /function autoSave\(\)[\s\S]{0,400}pw\.flush\(\{ auto: true \}\)/.test(stripJs(SHELL)));
check('the api client has the read and the save', /listTranslations:[^\n]*song_translations'/.test(CLIENT) && /saveTranslations:[^\n]*song_translations_save'/.test(CLIENT));

const arr = /const ED2_GET_SAFE_ACTIONS = \[([\s\S]*?)\];/.exec(api2);
check('both reads are on the GET-safe list', !!arr && /'song_translations'/.test(arr[1]) && /'song_search'/.test(arr[1]));
check('the save is NOT on the GET-safe list (a write must never be reachable by a link)', !!arr && !/'song_translations_save'/.test(arr[1]));
const caseBody = (name) => { const m = new RegExp("case '" + name + "': \\{([\\s\\S]*?)\\n    \\}\\n").exec(api2); return m ? m[1] : ''; };
check('song_translations_save needs edit_songs and hands a MISSING list or base to the server as null (never [])',
    /ed2_requireEntitlement\('edit_songs'\)/.test(caseBody('song_translations_save'))
    && /array_key_exists\('translations', \$body\) \? \$body\['translations'\] : null/.test(caseBody('song_translations_save'))
    && /array_key_exists\('base', \$body\) \? \$body\['base'\] : null/.test(caseBody('song_translations_save')));
check('song_search needs edit_songs', /ed2_requireEntitlement\('edit_songs'\)/.test(caseBody('song_search')));
check('song_translations answers a missing table with tableMissing, not an error', /tableMissing/.test(caseBody('song_translations')));
check('the server compares the stored links with base inside the transaction, with a row lock',
    /songTranslationsPanelList\(\$db, \$songId, true\)/.test(stripPhp(CORE)) && /songTranslationsSameLinks\(\$stored, \$base\)/.test(stripPhp(CORE)) && /FOR UPDATE/.test(stripPhp(CORE)));
check('the server turns a missing list or base into 400, a stale base into 409 changed',
    /'reason' => 'translations_required'/.test(CORE) && /'reason' => 'base_required'/.test(CORE) && /'reason' => 'changed'/.test(CORE));

/* ---- behaviour: the real panel + the real pending queue in jsdom, against a fake server ---- */
const dom = new JSDOM('<!doctype html><html><body></body></html>');
globalThis.window = dom.window;
globalThis.document = dom.window.document;
const dir = mkdtempSync(join(tmpdir(), 'ih-trans-'));
writeFileSync(join(dir, 'package.json'), '{"type":"module"}');
writeFileSync(join(dir, 'translations-panel.js'), PANEL);
for (const f of ['pending-host.js', 'pending-writes.js']) { writeFileSync(join(dir, f), read('manage', 'editor', 'v2', f)); }
writeFileSync(join(dir, 'enrichment-panel.js'), "export function buildIetfPicker(tag) { let v = tag; if (tag) { globalThis.__tag = tag; } return { el: document.createElement('div'), ready: Promise.resolve(), getTag: () => v || globalThis.__tag || '' }; }");
const { mountTranslationsPanel } = await import(pathToFileURL(join(dir, 'translations-panel.js')).href);
const { setPendingHost } = await import(pathToFileURL(join(dir, 'pending-host.js')).href);

const L = (songId, language) => ({ songId, language, title: 'T-' + songId, songbook: '', number: null });
const show = (list) => list.map((x) => x.songId + ':' + x.language).sort().join(' ');
const tick = () => new Promise((r) => setTimeout(r, 5));
let songSeq = 0;

async function rig(initial, autoSave = false) {
    const srv = { stored: initial.slice(), sends: [], hold: null };
    const api = {
        listTranslations: async () => ({ translations: srv.stored.map((x) => ({ ...x })) }),
        saveTranslations: async (_id, wanted, base) => {
            srv.sends.push(show(wanted));
            if (srv.hold) { await srv.hold; }
            if (show(base) !== show(srv.stored)) { const e = new Error('x'); e.status = 409; e.reason = 'changed'; throw e; }
            srv.stored = wanted.map((w) => L(w.songId, w.language));
            return { translations: srv.stored.map((x) => ({ ...x })), warnings: [] };
        },
    };
    let pw = null;
    /* With auto-save on, do what the editor shell's autoSave() does when a tab's timer fires. */
    const shell = autoSave ? { policy: { autoSave: true, delayMs: 1 }, onAutoSave: () => { pw.flush({ auto: true }); } } : {};
    const flushers = [];
    setPendingHost({ registerPending: (q) => { pw = q; }, registerFlush: (fn) => flushers.push(fn), pendingOptions: shell });
    let onSelect = null;
    window.iHymnsPlaceSearch = { attach: (_input, o) => { onSelect = o.onSelect; return () => {}; } };
    const host = document.createElement('div');
    document.body.appendChild(host);
    mountTranslationsPanel(host, { api, songId: 'SELF-' + (++songSeq) });
    await tick();
    const button = (label) => [...host.querySelectorAll('button')].find((b) => (b.getAttribute('aria-label') || b.textContent) === label);
    return {
        srv, host, pw, flushers,
        add(id, language) {
            onSelect({ id, display_name: id, _song: { id, title: 'T-' + id, songbook: '', number: null, language } });
            button('Add link').click();
        },
        remove(id, language) { button('Remove the ' + language + ' link to T-' + id).click(); },
        useTheirs(language) { button('Use their ' + language + ' link instead of yours')?.click(); },
        notice: () => host.querySelector('[role="alert"]').textContent,
        rows: () => [...host.querySelectorAll('li')].map((li) => li.textContent).join(' | '),
        save: async () => { await pw.flush(); await tick(); },
    };
}

{   // somebody else added a link while this one was open
    const r = await rig([L('A', 'es')]);
    r.add('MINE', 'fr');
    r.srv.stored.push(L('THEIRS', 'de'));
    await r.save();
    check('409 changed: nothing is stored, and the other person\'s link is shown and named', show(r.srv.stored) === 'A:es THEIRS:de' && /T-THEIRS/.test(r.rows()) && /They added a de link to T-THEIRS/.test(r.notice()), r.notice());
    check('409 changed: my change is still waiting', r.pw.size() === 1 && /T-MINE/.test(r.rows()));
    await r.save();
    check('the next Save keeps the other person\'s new link and adds mine', show(r.srv.stored) === 'A:es MINE:fr THEIRS:de', show(r.srv.stored));
}
{   // my removal is applied onto the new list; their removal stays removed
    const r = await rig([L('A', 'es'), L('B', 'it')]);
    r.remove('A', 'es');
    r.srv.stored = [L('A', 'es'), L('THEIRS', 'de')];
    await r.save();
    await r.save();
    check('merge: my removal and their removal both hold, their addition is kept', show(r.srv.stored) === 'THEIRS:de', show(r.srv.stored));
}
{   // both changed the same language
    const r = await rig([L('A', 'es')]);
    r.add('MINE', 'es');
    r.srv.stored = [L('THEIRS', 'es')];
    await r.save();
    check('a language both changed is shown as a conflict with both choices', /You both changed the es link\. Yours: T-MINE\. Theirs: T-THEIRS\./.test(r.notice()), r.notice());
    r.useTheirs('es');
    check('"Use theirs" leaves nothing waiting', r.pw.size() === 0 && /T-THEIRS/.test(r.rows()) && !/T-MINE/.test(r.rows()), r.rows());
}
{   // changes made while a Save is on its way
    const r = await rig([L('A', 'es')]);
    r.add('ONE', 'fr');
    let release; r.srv.hold = new Promise((res) => { release = res; });
    const saving = r.pw.flush();
    await tick();
    r.add('TWO', 'de');
    r.remove('A', 'es');
    release(); await saving; r.srv.hold = null; await tick();
    check('changes made during a Save are still shown and still waiting', /T-TWO/.test(r.rows()) && !/T-A /.test(r.rows()) && r.pw.size() === 1, r.rows());
    await r.save();
    check('...and the next Save stores them', show(r.srv.stored) === 'ONE:fr TWO:de' && r.pw.size() === 0, show(r.srv.stored));
}
{   // undoing, during a Save, the very change being saved
    const r = await rig([L('A', 'es')]);
    r.add('ONE', 'fr');
    let release; r.srv.hold = new Promise((res) => { release = res; });
    const saving = r.pw.flush();
    await tick();
    r.remove('ONE', 'fr');
    release(); await saving; r.srv.hold = null; await tick();
    check('removing during a Save the link being saved is still waiting afterwards', r.pw.size() === 1);
    await r.save();
    check('...and is then removed', show(r.srv.stored) === 'A:es', show(r.srv.stored));
}
const wait = () => new Promise((r) => setTimeout(r, 40));
{   // auto-save on: a language both changed must not be overwritten by the timer
    const r = await rig([L('A', 'es')], true);
    r.srv.stored = [L('THEIRS', 'es')];
    r.add('MINE', 'es');
    await wait();
    const sends = r.srv.sends.length;
    check('auto-save: the conflict is found', sends === 1 && /You both changed the es link/.test(r.notice()), r.notice());
    await wait();
    await r.pw.flush({ auto: true });   // another tab's auto-save timer flushes every list
    await wait();
    check('auto-save: nothing more is sent while the conflict waits for the person', r.srv.sends.length === sends && show(r.srv.stored) === 'THEIRS:es', show(r.srv.stored));
    check('auto-save: the warning is still on screen and the change still waits', /You both changed the es link/.test(r.notice()) && r.pw.size() === 1, r.notice());
    r.add('OTHER', 'fr');               // an unrelated edit does not settle the conflict
    await wait();
    check('auto-save: an unrelated edit does not release the held change', r.srv.sends.length === sends, show(r.srv.stored));
    await r.save();
    check('pressing Save sends the person\'s own choice', show(r.srv.stored) === 'MINE:es OTHER:fr', show(r.srv.stored));
}
{   // auto-save on: choosing "Use theirs" releases the rest
    const r = await rig([L('A', 'es')], true);
    r.srv.stored = [L('THEIRS', 'es')];
    r.add('MINE', 'es');
    r.add('OTHER', 'fr');
    await wait();
    check('auto-save: conflict plus another change of mine: held', show(r.srv.stored) === 'THEIRS:es', show(r.srv.stored));
    r.useTheirs('es');
    await wait();
    check('auto-save: after "Use theirs" the rest goes by itself', show(r.srv.stored) === 'OTHER:fr THEIRS:es' && r.pw.size() === 0, show(r.srv.stored));
}
{   // both made the very same change
    const r = await rig([L('A', 'es')]);
    r.add('SAME', 'fr');
    r.srv.stored.push(L('SAME', 'fr'));
    const failures = await r.pw.flush();
    await tick();
    check('the same change by both is not a failure and says nothing was lost', failures === 0 && r.pw.size() === 0 && !/nothing was saved/.test(r.notice()) && r.notice() === '', failures + ' ' + r.notice());
}
/* Two Saves through the editor shell's REAL saveNow() (cut out of editor2.php), the real panel and the real
   queue: a Save queued behind a running one must not send a list that was only held after it was pressed. */
const { pressMark } = await import(pathToFileURL(join(dir, 'pending-writes.js')).href);
const cut = (from, to) => { const a = SHELL.indexOf(from), b = SHELL.indexOf(to, a); if (a < 0 || b < 0) { throw new Error('cannot find ' + from); } return SHELL.slice(a, b); };
const SAVE_SRC = cut('function saveNow()', '/** Auto-save (only when') + cut('function autoSave()', '/** The first Save of a new song');
function shellFor(r) {
    const env = { statuses: [], flushers: r.flushers, pendings: [r.pw], status: (t) => env.statuses.push(t) };
    const make = new Function('env', 'pressMark', `
        const { flushers, pendings, status } = env;
        let saveChain = Promise.resolve(), lastFailed = 0, lastSavedAt = null;
        const currentDraft = null, currentSongId = 'SELF';
        const byId = () => null, showSaveState = () => {}, refreshSaveState = () => {}, dropDraft = () => {}, saveDraft = () => true;
        const saveNotes = () => [], store = { get: () => null }, toast = () => {}, linkedSongs = { saved: () => {} };
        ${SAVE_SRC}
        return { saveNow, autoSave };`);
    return Object.assign(env, make(env, pressMark));
}
async function inFlight(r, start) {
    let release; r.srv.hold = new Promise((res) => { release = res; });
    const first = start(); await tick();
    return async (second) => { release(); r.srv.hold = null; const out = [await first, await second]; await tick(); return out; };
}
for (const firstKind of ['saveNow', 'autoSave']) {
    const r = await rig([L('A', 'es')]);
    const sh = shellFor(r);
    r.add('MINE', 'es');
    r.srv.stored = [L('THEIRS', 'es')];
    const finish = await inFlight(r, () => sh[firstKind]());
    const second = sh.saveNow();   // pressed while the first is still on its way
    const [, ok] = await finish(second);
    check(firstKind + ' then Save: the second Save does not send the newly held list over the other link', r.srv.sends.length === 1 && show(r.srv.stored) === 'THEIRS:es', r.srv.sends.length + ' ' + show(r.srv.stored));
    check(firstKind + ' then Save: the warning stays, the change waits, and Save does not claim success', /You both changed the es link/.test(r.notice()) && r.pw.size() === 1 && ok === false && !sh.statuses.includes('All changes saved.'), ok + ' ' + r.notice());
    await sh.saveNow(); await tick();   // pressed after seeing the warning
    check(firstKind + ' then Save: a Save pressed after the warning sends it', show(r.srv.stored) === 'MINE:es' && r.pw.size() === 0, show(r.srv.stored));
}
{   // already held at the press: a Save queued behind another still sends it
    const r = await rig([L('A', 'es')]);
    const sh = shellFor(r);
    r.add('MINE', 'es');
    r.srv.stored = [L('THEIRS', 'es')];
    await sh.saveNow(); await tick();
    let release; const gate = new Promise((res) => { release = res; });
    r.flushers.unshift(() => gate.then(() => 0));
    const first = sh.saveNow(), second = sh.saveNow();
    release(); await first; await second; await tick();
    check('a Save queued behind another sends a list that was already held when it was pressed', show(r.srv.stored) === 'MINE:es' && r.pw.size() === 0, show(r.srv.stored));
}
rmSync(dir, { recursive: true, force: true });

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
