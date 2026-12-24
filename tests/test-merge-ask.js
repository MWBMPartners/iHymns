/**
 * tests/test-merge-ask.js - ask before adding this device's items to an account (#2300, plan phase W8)
 *
 * ELI5
 * ----
 * A visitor saves favourites and set lists without signing in, then signs in. Before those are copied into the account the
 * app must ask "Add them?" and must send NOTHING until the person answers. "Keep only on this device" puts them aside (and they
 * come back at sign-out); closing the box also adds nothing; a quiet start-up with a stored sign-in never asks.
 *
 * What it checks
 * --------------
 *  1. The storage core with a plain fake Storage: counting, the "ask" answer changes nothing, set aside / put back, sign-out
 *     puts set-aside items back (rule #54), the unanswered-question mark is settled safely at start-up.
 *  2. Every registry entry marked `claim` is covered (derived from the REAL `php tools/dump-profile-schema.php`, rule #35):
 *     each `content` one is in ASK_COVERS with the same web key; any other claim entry is a plain display setting.
 *  3. The wording (pure).
 *  4. The REAL UserAuth, Favorites and SetList in jsdom, with the REAL shared dialog (confirm-dialog.js) over a fake Bootstrap
 *     modal: nothing is sent before the answer (even a direct sync call), "Add" sends, "Keep" and closing do not, a stored
 *     sign-in at start-up never asks, a second sign-in never asks, no items means no question, and no dialog available means
 *     the safe answer, never a native confirm().
 *  5. MUTATION PROOF (rule #34): two throwaway siblings of user-auth.js (question switched off; low-level sync guard removed)
 *     each make a check above fail.
 *
 * Usage: node tests/test-merge-ask.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { execFileSync } from 'node:child_process';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const REPO = path.join(__dirname, '..');
const JS = path.join(REPO, 'appWeb', 'public_html', 'js');
const MODULES = path.join(JS, 'modules');
const USER_AUTH = path.join(MODULES, 'user-auth.js');
const url = (p) => pathToFileURL(p).href;
const flush = (ms = 20) => new Promise((r) => setTimeout(r, ms));

let failures = 0;
const check = (label, cond, detail = '') => {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + detail));
    if (!cond) failures++;
};

class FakeStorage {
    constructor() { this.m = new Map(); }
    get length() { return this.m.size; }
    key(i) { return [...this.m.keys()][i] ?? null; }
    getItem(k) { return this.m.has(k) ? this.m.get(k) : null; }
    setItem(k, v) { this.m.set(k, String(v)); }
    removeItem(k) { this.m.delete(k); }
}
const C = await import(url(path.join(JS, 'constants.js')));
const core = await import(url(path.join(MODULES, 'account-data-owner.js')));
const ask = await import(url(path.join(MODULES, 'merge-ask.js')));
const schema = JSON.parse(execFileSync('php', [path.join(REPO, 'tools', 'dump-profile-schema.php')], { encoding: 'utf8' }));

console.log('\n1 - the storage core\n');
{
    const st = new FakeStorage();
    st.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'A' }, { id: 'B' }]));
    st.setItem(C.STORAGE_SETLISTS, JSON.stringify([{ id: 'sl1' }]));
    st.setItem(C.STORAGE_CUSTOM_TAGS, JSON.stringify(['joy']));
    st.setItem(C.STORAGE_HISTORY, JSON.stringify(['MP-1', 'MP-2', 'MP-3']));
    const n = core.countLocalItems(st);
    check('counts favourites, set lists, custom tags and history', n.favorites === 2 && n.setlists === 1 && n.customTags === 1 && n.history === 3 && n.total === 7, JSON.stringify(n));
    check('an unreadable value counts as nothing', core.countLocalItems((() => { const s = new FakeStorage(); s.setItem(C.STORAGE_FAVORITES, '{{'); return s; })()).total === 0);

    const before = JSON.stringify([...st.m.entries()].sort());
    const r = core.reconcileDataOwner(st, 7, { askBeforeClaim: true });
    const after = JSON.stringify([...st.m.entries()].filter(([k]) => k !== C.STORAGE_MERGE_ASK_PENDING).sort());
    check('unclaimed items + a sign-in = "ask"', r.action === 'ask' && r.counts.total === 7);
    check('"ask" changes nothing (no owner recorded, nothing moved or cleared)', after === before && core.readDataOwner(st) === null);
    check('...and notes that the question is open', core.readAskPending(st) === '7');

    /* no items: no question, claim as before */
    const empty = new FakeStorage();
    check('no items on the device: no question, the normal claim', core.reconcileDataOwner(empty, 7, { askBeforeClaim: true }).action === 'claim' && core.readAskPending(empty) === null);
    /* already this person's: no question */
    const mine = new FakeStorage();
    mine.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'A' }]));
    core.recordDataOwner(mine, 7);
    check('data already recorded as this person\'s: no question', core.reconcileDataOwner(mine, 7, { askBeforeClaim: true }).action === 'same');
    /* somebody else's data: the existing set-aside-and-clear, never a question about it */
    const other = new FakeStorage();
    other.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'A' }]));
    core.recordDataOwner(other, 3);
    check('another person\'s data is still set aside (not offered to this person)', core.reconcileDataOwner(other, 7, { askBeforeClaim: true }).action === 'switched');

    /* keep only on this device */
    check('setAsideLocalData puts the items aside and clears them from view', core.setAsideLocalData(st) === true && st.getItem(C.STORAGE_FAVORITES) === null && st.getItem(C.STORAGE_SETLISTS) === null && st.getItem(C.STORAGE_CUSTOM_TAGS) === null && st.getItem(C.STORAGE_HISTORY) === null && core.hasSetAside(st));
    core.clearAskPending(st);
    check('after the answer the normal claim finds nothing to claim', core.reconcileDataOwner(st, 7).action === 'claim' && core.readDataOwner(st) === '7');
    /* a switch to somebody else does not delete the set-aside items (they are the device's, not a person's) */
    st.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'Z' }]));
    core.reconcileDataOwner(st, 9);
    check('another person signing in does not delete what was set aside', core.hasSetAside(st));
    st.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'Z' }]));
    core.clearPersonalDataAtSignOut(st);
    check('sign-out puts the set-aside items back where they were (rule #54)', !core.hasSetAside(st) && JSON.parse(st.getItem(C.STORAGE_FAVORITES)).map((x) => x.id).sort().join() === 'A,B' && st.getItem(C.STORAGE_HISTORY) === JSON.stringify(['MP-1', 'MP-2', 'MP-3']) && st.getItem(C.STORAGE_CUSTOM_TAGS) === JSON.stringify(['joy']));
    check('...the owner record and the mark are gone', core.readDataOwner(st) === null && core.readAskPending(st) === null);
    /* (Clearing is idempotent when nothing is set aside; the sign-out test covers that. With items put back it is NOT a no-op, by
       design: a second clearing would clear what the first put back, and only one clearing happens per sign-out.) */
    const blocked = { getItem() { throw new Error('b'); }, setItem() { throw new Error('b'); }, removeItem() { throw new Error('b'); }, key() { return null; }, length: 0 };
    check('blocked storage never throws out of any of it', (() => { try { core.countLocalItems(blocked); core.setAsideLocalData(blocked); core.restoreSetAside(blocked); core.reconcileDataOwner(blocked, 1, { askBeforeClaim: true }); return true; } catch (_e) { return false; } })());

    /* an open question left by a closed page: settled safely, never silently added */
    const left = new FakeStorage();
    left.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'A' }]));
    core.reconcileDataOwner(left, 7, { askBeforeClaim: true });
    const quiet = core.reconcileDataOwner(left, 7);   /* a silent start-up: no option */
    check('a silent start-up after an unanswered question takes the safe answer (set aside, never added)', quiet.action === 'claim' && left.getItem(C.STORAGE_FAVORITES) === null && core.hasSetAside(left) && core.readAskPending(left) === null);
    /* the mark of ANOTHER account is not this person's answer */
    const wrong = new FakeStorage();
    wrong.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'A' }]));
    core.reconcileDataOwner(wrong, 7, { askBeforeClaim: true });
    check('a mark left for another account does not set this person\'s items aside', (() => { core.reconcileDataOwner(wrong, 8); return wrong.getItem(C.STORAGE_FAVORITES) !== null; })());
}

console.log('\n2 - every registry entry marked "claim" is covered (derived, rule #35)\n');
{
    const claims = schema.entries.filter((e) => e.claim === true);
    const content = claims.filter((e) => e.section === 'content');
    check('the registry has claim entries, and content ones among them (' + content.map((e) => e.id).join(', ') + ')', claims.length > 0 && content.length >= 4);
    for (const e of content) {
        const covered = core.ASK_COVERS[e.key];
        check(`${e.id} is counted by the question, under the same web key`, typeof covered === 'string' && covered === e.legacyWebKey, `${covered} vs ${e.legacyWebKey}`);
        check(`${e.id}'s key is personal data that sign-out clears (PERSONAL_DATA_KEYS)`, core.PERSONAL_DATA_KEYS.includes(covered) && e.clearAtSignOut === true);
    }
    const others = claims.filter((e) => e.section !== 'content');
    check('every other claim entry is a display setting kept as a profile item, not one of the content tables (' + others.length + ')', others.every((e) => e.sync === 'profile_sync' && !String(e.storage || '').startsWith('table:')), others.filter((e) => e.sync !== 'profile_sync' || String(e.storage || '').startsWith('table:')).map((e) => e.id).join());
    check('ASK_COVERS lists nothing the registry does not claim', Object.keys(core.ASK_COVERS).every((k) => content.some((e) => e.key === k)));
    const src = fs.readFileSync(path.join(MODULES, 'account-data-owner.js'), 'utf8');
    check('the set-aside key is named in clearPersonalDataAtSignOut\'s path (restoreSetAside + the mark removed)', /export function clearPersonalDataAtSignOut[\s\S]*?restoreSetAside\(storage\)[\s\S]*?\n}/.test(src) && /export function clearPersonalDataAtSignOut[\s\S]*?STORAGE_MERGE_ASK_PENDING/.test(src));
}

console.log('\n3 - the wording\n');
{
    check('the sentence from the plan', ask.mergeAskMessage({ favorites: 12, setlists: 2 }) === "This device has 12 favourites and 2 set lists that aren't in your account. Add them?", ask.mergeAskMessage({ favorites: 12, setlists: 2 }));
    check('one item: singular', ask.mergeAskMessage({ favorites: 1 }) === "This device has 1 favourite that isn't in your account. Add it?");
    check('three kinds are listed with commas and "and"', ask.mergeAskMessage({ favorites: 2, setlists: 1, history: 5 }) === "This device has 2 favourites, 1 set list and 5 songs in your history that aren't in your account. Add them?");
    check('nothing: no sentence', ask.mergeAskMessage({}) === '');
    check('the buttons are the two named in the plan (Add first, safe choice last)', await (async () => {
        let seen = null;
        const a = await ask.askMergeChoice({ favorites: 1 }, { canAsk: true, doc: new JSDOM('<body></body>').window.document, choose: async (o) => { seen = o; return null; } });
        return a === 'keep' && seen.choices.map((c) => c.label).join('|') === 'Add to my account|Keep only on this device' && seen.choices[seen.choices.length - 1].id === 'keep';
    })());
    check('closing the box (a null answer) is "keep", never "add"', await ask.askMergeChoice({ favorites: 1 }, { canAsk: true, doc: new JSDOM('<body></body>').window.document, choose: async () => null }) === 'keep');
    check('no dialog available: the safe answer without asking', await ask.askMergeChoice({ favorites: 1 }, { canAsk: false, doc: {}, choose: async () => { throw new Error('asked'); } }) === 'keep');
    const msrc = fs.readFileSync(path.join(MODULES, 'merge-ask.js'), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/.*$/gm, '');
    check('no native alert/confirm/prompt in the asker', !/\b(?:window\.)?(?:alert|confirm|prompt)\s*\(/.test(msrc));
}

/* ---------- 4. the real classes, with the real shared dialog over a fake Bootstrap modal ---------- */
async function story(userAuthPath, { dialog = 'add' } = {}) {
    const dom = new JSDOM('<!doctype html><html><body></body></html>', { runScripts: 'dangerously', url: 'https://example.test/' });
    const { window } = dom;
    Object.assign(globalThis, {
        window, document: window.document, localStorage: window.localStorage, Element: window.Element,
        CustomEvent: window.CustomEvent, Event: window.Event,
        requestAnimationFrame: (fn) => setTimeout(fn, 0),
    });
    Object.defineProperty(globalThis, 'navigator', { value: { onLine: true, serviceWorker: undefined }, configurable: true, writable: true });
    const shown = { count: 0, release: null, boxes: [] };
    let nativeAsked = 0;
    window.confirm = () => { nativeAsked++; return true; };
    if (dialog !== 'none') {
        /* A fake Bootstrap modal that holds the box open until the test answers: dialog 'add' / 'keep' / 'close' say how. */
        window.bootstrap = {
            Modal: class {
                constructor(root) { this.root = root; }
                show() {
                    shown.count++;
                    shown.boxes.push(this.root);
                    this.root.classList.add('show');
                    this.root.dispatchEvent(new window.Event('shown.bs.modal'));
                    shown.release = () => {
                        if (dialog === 'add') this.root.querySelector('[data-choice="add"]').click();
                        else if (dialog === 'keep') this.root.querySelector('[data-choice="keep"]').click();
                        else this.hide();
                    };
                }
                hide() { this.root.classList.remove('show'); this.root.dispatchEvent(new window.Event('hidden.bs.modal')); }
                dispose() {}
            },
        };
    }
    const requests = [];
    globalThis.fetch = async (input, init = {}) => {
        const u = new URL(String(input), 'https://example.test/');
        const action = u.searchParams.get('action');
        const body = init.body ? JSON.parse(init.body) : null;
        requests.push({ action, body });
        const ok = (obj) => ({ ok: true, status: 200, headers: { get: () => null }, json: async () => obj });
        if (action === 'favorites_sync') return ok({ favorites: (body.favorites || []).map((f) => ({ id: f.id, tags: f.tags || [] })), syncedAt: '2026-02-02 00:00:00' });
        if (action === 'user_setlists_sync') return ok({ setlists: body.setlists || [], tombstones: [], syncedAt: '2026-02-02 00:00:00' });
        if (action === 'custom_tags_sync' || action === 'custom_tags') return ok({ tags: [] });
        return ok({});
    };
    const { UserAuth } = await import(url(userAuthPath) + '?t=' + Date.now() + Math.random());
    const { Favorites } = await import(url(path.join(MODULES, 'favorites.js')) + '?t=' + Date.now() + Math.random());
    const { SetList } = await import(url(path.join(MODULES, 'setlist.js')) + '?t=' + Date.now() + Math.random());
    const app = { config: { apiUrl: '/api' }, syncStorage() {}, showToast() {}, showConfirm: async () => true };
    app.userAuth = new UserAuth(app);
    app.favorites = new Favorites(app);
    app.setList = new SetList(app);
    const sent = () => JSON.stringify(requests.map((r) => r.body));
    return { app, requests, sent, shown, nativeAsked: () => nativeAsked, window };
}
const seed = () => {
    localStorage.setItem(C.STORAGE_FAVORITES, JSON.stringify([{ id: 'MP-VISITOR-1', tags: [] }]));
    localStorage.setItem(C.STORAGE_SETLISTS, JSON.stringify([{ id: 'sl-visitor', name: 'Visitor list', songs: [] }]));
};
const signIn = (env, uid = 2) => env.app.userAuth.saveCredentials('tok-' + uid, { id: uid, username: 'u' + uid });

console.log('\n4 - the real UserAuth, Favorites and SetList\n');
async function playAnswer(userAuthPath, dialog) {
    const env = await story(userAuthPath, { dialog });
    seed();
    signIn(env);
    const sync = env.app.userAuth.triggerUserDataSync();
    await flush(120);
    const waitingOpen = env.app.userAuth.mergeAskOpen();
    const beforeAnswer = env.sent();
    const asked = env.shown.count;
    /* a direct low-level sync while the question is open must also send nothing */
    await env.app.userAuth.syncFavorites([{ id: 'MP-VISITOR-1', tags: [] }], 'merge');
    await env.app.userAuth.syncSetlists([{ id: 'sl-visitor', name: 'Visitor list', songs: [] }], 'merge');
    const direct = env.sent();
    if (env.shown.release) env.shown.release();
    await sync; await flush(60);
    return { env, waitingOpen, beforeAnswer, direct, asked, after: env.sent() };
}
{
    const a = await playAnswer(USER_AUTH, 'add');
    check('signing in with unclaimed items asks, once, with the shared dialog', a.asked === 1 && a.waitingOpen === true);
    check('the box is the shared accessible one (role alertdialog, labelled)', a.env.shown.boxes[0].getAttribute('role') === 'alertdialog' && !!a.env.shown.boxes[0].getAttribute('aria-labelledby'));
    check('the question carries the counts and the two buttons', /1 favourite and 1 set list that aren't in your account/.test(a.env.shown.boxes[0].textContent) && /Add to my account/.test(a.env.shown.boxes[0].textContent) && /Keep only on this device/.test(a.env.shown.boxes[0].textContent));
    check('NOTHING is sent before an answer (including a direct sync call)', !/MP-VISITOR-1|sl-visitor/.test(a.beforeAnswer) && !/MP-VISITOR-1|sl-visitor/.test(a.direct), a.direct.slice(0, 120));
    check('"Add to my account" sends the items', /MP-VISITOR-1/.test(a.after) && /sl-visitor/.test(a.after));
    check('...and records the account as their owner', core.readDataOwner(localStorage) === '2' && core.readAskPending(localStorage) === null && !core.hasSetAside(localStorage));
    check('no native confirm() was used', a.env.nativeAsked() === 0);
    /* the same person signs in again later: never asked a second time */
    const env = a.env;
    await env.app.userAuth.logout().catch(() => {});
    const shownBefore = env.shown.count;
    signIn(env);
    await env.app.userAuth.triggerUserDataSync();
    check('a second sign-in by the same person does not ask again', env.shown.count === shownBefore);
}
for (const how of ['keep', 'close']) {
    const a = await playAnswer(USER_AUTH, how);
    const label = how === 'keep' ? '"Keep only on this device"' : 'closing the box';
    check(`${label}: nothing is ever sent`, !/MP-VISITOR-1|sl-visitor/.test(a.after), a.after.slice(0, 120));
    check(`${label}: the items are set aside, not destroyed, and gone from view`, core.hasSetAside(localStorage) && core.countLocalItems(localStorage).total === 0);
    check(`${label}: they come back after sign-out`, (() => { core.clearPersonalDataAtSignOut(localStorage); return (localStorage.getItem(C.STORAGE_FAVORITES) || '').includes('MP-VISITOR-1') && (localStorage.getItem(C.STORAGE_SETLISTS) || '').includes('sl-visitor'); })());
}
{
    /* custom tags and history follow the same answer */
    const env = await story(USER_AUTH, { dialog: 'keep' });
    localStorage.setItem(C.STORAGE_CUSTOM_TAGS, JSON.stringify(['TAG-V']));
    localStorage.setItem(C.STORAGE_HISTORY, JSON.stringify(['MP-HIST-V']));
    signIn(env);
    const p = env.app.userAuth.triggerUserDataSync();
    await flush(120);
    env.shown.release(); await p; await flush(60);
    check('custom tags and history follow the answer (set aside, not sent)', !/TAG-V|MP-HIST-V/.test(env.sent()) && core.hasSetAside(localStorage) && /TAG-V/.test(localStorage.getItem(C.STORAGE_SET_ASIDE_LOCAL)) && /MP-HIST-V/.test(localStorage.getItem(C.STORAGE_SET_ASIDE_LOCAL)));
}
{
    /* a silent start-up with a stored sign-in: never asks; an unanswered question is settled safely */
    const env = await story(USER_AUTH, { dialog: 'add' });
    seed();
    localStorage.setItem(C.STORAGE_AUTH_TOKEN, 'tok-2');
    localStorage.setItem(C.STORAGE_AUTH_USER, JSON.stringify({ id: 2, username: 'u2' }));
    await env.app.userAuth.triggerUserDataSync();
    await flush(40);
    check('a stored sign-in at start-up never shows the question', env.shown.count === 0);
    /* the page was closed with the question open */
    const env2 = await story(USER_AUTH, { dialog: 'add' });
    seed();
    localStorage.setItem(C.STORAGE_MERGE_ASK_PENDING, '2');
    localStorage.setItem(C.STORAGE_AUTH_TOKEN, 'tok-2');
    localStorage.setItem(C.STORAGE_AUTH_USER, JSON.stringify({ id: 2, username: 'u2' }));
    await env2.app.userAuth.triggerUserDataSync();
    await flush(40);
    check('a question left open by a closed page is not asked again and nothing is sent', env2.shown.count === 0 && !/MP-VISITOR-1|sl-visitor/.test(env2.sent()) && core.hasSetAside(localStorage));
}
{
    const env = await story(USER_AUTH, { dialog: 'add' });
    signIn(env);
    await env.app.userAuth.triggerUserDataSync(); await flush(40);
    check('no items on the device: no question', env.shown.count === 0);
}
{
    const env = await story(USER_AUTH, { dialog: 'none' });
    seed();
    signIn(env);
    await env.app.userAuth.triggerUserDataSync(); await flush(60);
    check('no shared dialog available: the safe answer, nothing sent, no native confirm()', env.nativeAsked() === 0 && !/MP-VISITOR-1|sl-visitor/.test(env.sent()) && core.hasSetAside(localStorage));
}
{
    /* signing out while the question is open */
    const env = await story(USER_AUTH, { dialog: 'add' });
    seed();
    signIn(env);
    const p = env.app.userAuth.triggerUserDataSync();
    await flush(100);
    env.app.userAuth.clearCredentials({ planned: true });
    check('ending the sign-in drops the open question', env.app.userAuth.mergeAskOpen() === false);
    env.shown.release(); await p; await flush(40);
    check('a late answer after sign-out sends nothing', !/MP-VISITOR-1|sl-visitor/.test(env.sent()));
}

console.log('\n5 - mutation proof (rule #34)\n');
async function withMutant(from, to, fn) {
    const src = fs.readFileSync(USER_AUTH, 'utf8');
    if (!src.includes(from)) throw new Error('mutation setup: text not found; update this test: ' + from.slice(0, 60));
    const f = path.join(MODULES, `zz_ihymns_test_userauth_mutant_${Date.now()}_${Math.random().toString(16).slice(2)}.js`);
    fs.writeFileSync(f, src.split(from).join(to));
    try { return await fn(f); } finally { fs.rmSync(f, { force: true }); }
}
await withMutant('askBeforeClaim: ask', 'askBeforeClaim: false /* MUTATED: never ask */', async (f) => {
    const a = await playAnswer(f, 'keep');
    check('with the question switched off, the visitor\'s items DO reach the account (the test can fail)', /MP-VISITOR-1/.test(a.after) && a.asked === 0);
});
await withMutant('if (this.mergeAskOpen()) return null;', '/* MUTATED: no hold */', async (f) => {
    const a = await playAnswer(f, 'keep');
    check('with the hold on the low-level syncs removed, a direct sync sends items before the answer (the test can fail)', /MP-VISITOR-1|sl-visitor/.test(a.direct));
});
await withMutant("setAsideLocalData(localStorage);\n                clearAskPending(localStorage);", "clearAskPending(localStorage); /* MUTATED: keep does not set aside */", async (f) => {
    const a = await playAnswer(f, 'keep');
    check('with "keep" not setting items aside, they are sent after all (the test can fail)', /MP-VISITOR-1/.test(a.after));
});

console.log(failures === 0 ? '\nAll merge-ask checks pass.' : `\n${failures} check(s) failed.`);
process.exit(failures === 0 ? 0 : 1);
