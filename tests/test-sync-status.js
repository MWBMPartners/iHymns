/**
 * tests/test-sync-status.js - the sync status line and the "saving is paused" banner (#2300, plan phase W5, decision D-036)
 *
 * ELI5
 * ----
 * A signed-in person sees one short line: "Synced 2 min ago", "3 changes waiting", "Offline", or "Couldn't sync" with a Retry
 * button. If saving is paused on the site a banner says so. This test checks the words for every state, that the number of
 * waiting changes is counted by the SAME function sign-out uses, that a pause nobody has read never shows a banner, that a
 * screen reader hears only a change of state, and that each place that must report a sync result really does.
 *
 * Detailed (rules #31, #34, #35)
 *  1. THE STATE TABLE: deriveSyncState() for every state and the order between them, formatAgo(), writesPausedFromStatus().
 *  2. ANNOUNCEMENTS: only a change of state is said; never the first draw, never the passing minutes.
 *  3. THE CONTROLLER (injected clock, counter, announcer): a day in the life; an unread accountWrites (missing key, failed
 *     request, null) means NO banner; a refused write shows it at once; saving switched back on takes it down; Retry.
 *  4. EVERY STORE COUNTED AT SIGN-OUT IS COUNTED HERE: the keys of countUnsentChanges()'s own `parts` are read from the real
 *     function; each one that can be seeded through the app is seeded and the line's number must equal the sign-out number;
 *     the rest are covered because sync-status.js calls countUnsentChanges() itself and owns no counting of its own.
 *  5. REPORTING: the three sync functions in user-auth.js (real UserAuth, a pretend server) tell the status object ok, failed
 *     (500, a bad answer, a dead network), refused (a read-only answer) and say nothing for a 409 (the API client reports
 *     that one); the profile sync reports too. Function bodies are found from the source, so a new sync function is not skipped.
 *  6. THE PAGE: the banner is in the page flow (never fixed) with role="status"; the line is in the account menu and in
 *     Settings; the Retry target is 44 px; no raw alert/confirm; neutral wording; the event name has a dispatcher and a listener;
 *     app_status carries accountWrites and api-docs.yaml documents it.
 *  7. MUTATION PROOFS (recorded in the commit): see the end of this file's header in the commit message; each was run and went red.
 *
 * Usage: node tests/test-sync-status.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { JSDOM } from 'jsdom';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const PUB = path.join(__dirname, '..', 'appWeb', 'public_html');
const JS = path.join(PUB, 'js');
const MODULES = path.join(JS, 'modules');
const url = (p) => pathToFileURL(p).href;
const read = (p) => fs.readFileSync(p, 'utf8');
let failures = 0;
const check = (label, cond, detail = '') => {
    console.log((cond ? '  PASS  ' : '  FAIL  ') + label + (cond || !detail ? '' : ' - ' + String(detail).slice(0, 300)));
    if (!cond) failures++;
};
/* The offline queue warns that IndexedDB is missing in jsdom; that is expected here. */
const realWarn = console.warn;
console.warn = (...a) => { if (!String(a[0]).startsWith('[offlineQueue]')) realWarn(...a); };
const wait = (ms = 20) => new Promise((r) => setTimeout(r, ms));
/** Comments out of JS/PHP text, so a word in a comment never satisfies or breaks a check (rule #34). */
const stripJs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:\\'"`])\/\/[^\n]*/g, '$1');

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/' });
Object.assign(globalThis, { window: dom.window, document: dom.window.document, localStorage: dom.window.localStorage, CustomEvent: dom.window.CustomEvent, Event: dom.window.Event, requestAnimationFrame: (f) => setTimeout(f, 0) });
Object.defineProperty(globalThis, 'navigator', { value: { onLine: true }, configurable: true, writable: true });

const C = await import(url(path.join(JS, 'constants.js')));
const S = await import(url(path.join(MODULES, 'sync-status.js')));
const guard = await import(url(path.join(MODULES, 'sign-out-guard.js')));
const { SYNC_STATE: ST, deriveSyncState: derive } = S;
const SRC = read(path.join(MODULES, 'sync-status.js'));
const CODE = stripJs(SRC);

/* ================= 1. the state table ================= */
console.log('\n1 - the state table\n');
{
    const T0 = 1_000_000_000_000;
    const rows = [
        ['signed out: nothing shown, no banner even if paused', { signedIn: false, writesPaused: true, waiting: 4, online: false }, { state: ST.HIDDEN, text: '', retry: false, banner: false }],
        ['signedIn must be exactly true (a string is not enough)', { signedIn: 'yes', waiting: 1 }, { state: ST.HIDDEN, text: '', retry: false, banner: false }],
        ['offline: "Offline"', { signedIn: true, online: false, waiting: 0, lastSuccessAt: T0, now: T0 }, { state: ST.OFFLINE, text: 'Offline', retry: false, banner: false }],
        ['offline beats an error and a waiting count', { signedIn: true, online: false, waiting: 3, lastError: { kind: 'x' } }, { state: ST.OFFLINE, text: 'Offline', retry: false, banner: false }],
        ['error while online: "Couldn\'t sync" with Retry', { signedIn: true, online: true, lastError: { kind: 'http_500' }, waiting: 2 }, { state: ST.ERROR, text: "Couldn't sync", retry: true, banner: false }],
        ['error beats waiting', { signedIn: true, lastError: { kind: 'network' }, waiting: 5 }, { state: ST.ERROR, text: "Couldn't sync", retry: true, banner: false }],
        ['one change waiting (singular)', { signedIn: true, waiting: 1 }, { state: ST.WAITING, text: '1 change waiting', retry: false, banner: false }],
        ['three changes waiting', { signedIn: true, waiting: 3 }, { state: ST.WAITING, text: '3 changes waiting', retry: false, banner: false }],
        ['waiting beats synced', { signedIn: true, waiting: 2, lastSuccessAt: T0, now: T0 }, { state: ST.WAITING, text: '2 changes waiting', retry: false, banner: false }],
        ['synced a moment ago', { signedIn: true, waiting: 0, lastSuccessAt: T0, now: T0 + 20000 }, { state: ST.SYNCED, text: 'Synced just now', retry: false, banner: false }],
        ['synced 2 min ago', { signedIn: true, waiting: 0, lastSuccessAt: T0, now: T0 + 2 * 60000 + 5000 }, { state: ST.SYNCED, text: 'Synced 2 min ago', retry: false, banner: false }],
        ['never synced in this browser: "Not synced yet"', { signedIn: true, waiting: 0 }, { state: ST.IDLE, text: 'Not synced yet', retry: false, banner: false }],
        ['paused + nothing waiting: the line is unchanged, the banner is on', { signedIn: true, writesPaused: true, waiting: 0, lastSuccessAt: T0, now: T0 + 60000 }, { state: ST.SYNCED, text: 'Synced 1 min ago', retry: false, banner: true }],
        ['paused + waiting: the line counts, the banner is on', { signedIn: true, writesPaused: true, waiting: 3 }, { state: ST.WAITING, text: '3 changes waiting', retry: false, banner: true }],
        ['paused + offline: both show', { signedIn: true, writesPaused: true, online: false }, { state: ST.OFFLINE, text: 'Offline', retry: false, banner: true }],
        ['writesPaused undefined: NO banner', { signedIn: true, writesPaused: undefined, waiting: 0 }, { state: ST.IDLE, text: 'Not synced yet', retry: false, banner: false }],
        ['writesPaused null: NO banner', { signedIn: true, writesPaused: null }, { state: ST.IDLE, text: 'Not synced yet', retry: false, banner: false }],
        ['writesPaused "true" (a string): NO banner (only a real true counts)', { signedIn: true, writesPaused: 'true' }, { state: ST.IDLE, text: 'Not synced yet', retry: false, banner: false }],
    ];
    for (const [label, input, want] of rows) {
        const got = derive(input);
        check(label, got.state === want.state && got.text === want.text && got.showRetry === want.retry && got.banner === want.banner, JSON.stringify(got));
    }
    check('the banner sentence is the fixed D-036 wording', derive({ signedIn: true, writesPaused: true }).bannerText === 'Saving is paused. Your changes are kept on this device.' && S.PAUSED_BANNER_TEXT === 'Saving is paused. Your changes are kept on this device.');
    check('no banner means no banner text', derive({ signedIn: true }).bannerText === '');
    check('the four D-036 wordings and the Retry state all exist and differ',
        new Set([derive({ signedIn: true, lastSuccessAt: 1, now: 1 }).text, derive({ signedIn: true, waiting: 3 }).text, derive({ signedIn: true, online: false }).text, derive({ signedIn: true, lastError: 1 }).text]).size === 4);

    const ago = (m) => S.formatAgo(m * 60000);
    check('formatAgo: just now / 1 min / 59 min / 1 hour / 5 hours / 1 day / 3 days',
        S.formatAgo(0) === 'just now' && S.formatAgo(59999) === 'just now' && ago(1) === '1 min ago' && ago(59) === '59 min ago' && ago(60) === '1 hour ago' && ago(300) === '5 hours ago' && ago(1440) === '1 day ago' && ago(4320) === '3 days ago',
        [S.formatAgo(0), ago(1), ago(60), ago(1440)].join('|'));
    check('formatAgo: a negative, missing or non-number reads as "just now"', S.formatAgo(-5000) === 'just now' && S.formatAgo(undefined) === 'just now' && S.formatAgo('x') === 'just now' && S.formatAgo(NaN) === 'just now');

    check('writesPausedFromStatus: only an explicit false counts',
        S.writesPausedFromStatus({ accountWrites: false }) === true
        && S.writesPausedFromStatus({ accountWrites: true }) === false
        && S.writesPausedFromStatus({}) === false
        && S.writesPausedFromStatus(null) === false
        && S.writesPausedFromStatus(undefined) === false
        && S.writesPausedFromStatus('false') === false
        && S.writesPausedFromStatus({ accountWrites: 0 }) === false
        && S.writesPausedFromStatus({ accountWrites: null }) === false);
}

/* ================= 2. announcements ================= */
console.log('\n2 - announcements\n');
{
    const d = (o) => derive({ signedIn: true, ...o });
    check('nothing is said the first time something is drawn', S.announcementFor(null, d({ waiting: 2 })) === '');
    check('a change of state is said', S.announcementFor(d({ waiting: 0, lastSuccessAt: 1, now: 1 }), d({ waiting: 3 })) === '3 changes waiting');
    check('going offline is said', S.announcementFor(d({}), d({ online: false })) === 'Offline');
    check('an error is said', S.announcementFor(d({ waiting: 1 }), d({ lastError: 1 })) === "Couldn't sync");
    check('back to synced is said', S.announcementFor(d({ waiting: 2 }), d({ lastSuccessAt: 5, now: 5 })) === 'Synced just now');
    check('the passing minutes are never said (same state, new words)', S.announcementFor(d({ lastSuccessAt: 0, now: 60000 }), d({ lastSuccessAt: 0, now: 120000 })) === '');
    check('a different waiting number in the same state is not said', S.announcementFor(d({ waiting: 2 }), d({ waiting: 3 })) === '');
    check('signing out says nothing', S.announcementFor(d({ waiting: 2 }), derive({ signedIn: false })) === '');
}

/* ================= 3. the controller ================= */
console.log('\n3 - the controller\n');
{
    const mk = (over = {}) => {
        const log = { said: [], drawn: [], counted: 0 };
        const clock = { t: 5_000_000 };
        const st = { total: 0, online: true, loggedIn: true };
        const app = { userAuth: { isLoggedIn: () => st.loggedIn, retried: 0, async retrySync() { this.retried++; } } };
        const ctl = new S.SyncStatus(app, {
            now: () => clock.t, online: () => st.online,
            count: async () => { log.counted++; return { total: st.total, parts: {} }; },
            say: (s) => log.said.push(s),
            dispatch: (d) => { log.drawn.push(d); if (over.bridge) window.dispatchEvent(new window.CustomEvent(C.EVT_SYNC_STATUS_CHANGED, { detail: d })); }, flush: async () => { log.flushed = (log.flushed || 0) + 1; },
            fetchStatus: over.fetchStatus || (async () => ({ accountWrites: true })),
        });
        return { ctl, log, clock, st, app };
    };
    {
        const { ctl, log, clock, st } = mk();
        await ctl.refresh();
        check('first draw (signed in, never synced): "Not synced yet", nothing said', log.drawn.at(-1).text === 'Not synced yet' && log.said.length === 0);
        await ctl.noteSuccess();
        check('a success: "Synced just now", and it is said', log.drawn.at(-1).text === 'Synced just now' && log.said.at(-1) === 'Synced just now');
        const before = log.drawn.length;
        await ctl.refresh(); await ctl.refresh();
        check('refreshing again with nothing new draws and says nothing', log.drawn.length === before && log.said.length === 1);
        clock.t += 3 * 60000;
        await ctl.refresh();
        check('three minutes later the words change ("3 min ago") but nothing new is said', log.drawn.at(-1).text === 'Synced 3 min ago' && log.said.length === 1, log.drawn.at(-1).text);
        st.total = 3;
        await ctl.refresh();
        check('three changes made: "3 changes waiting" is drawn and said', log.drawn.at(-1).text === '3 changes waiting' && log.said.at(-1) === '3 changes waiting');
        st.total = 4;
        await ctl.refresh();
        check('a fourth change: the number is redrawn, not said again', log.drawn.at(-1).text === '4 changes waiting' && log.said.length === 2);
        await ctl.noteFailure('http_500');
        check('a failed sync: "Couldn\'t sync" with Retry, said', log.drawn.at(-1).text === "Couldn't sync" && log.drawn.at(-1).showRetry === true && log.said.at(-1) === "Couldn't sync");
        st.online = false;
        await ctl.refresh();
        check('then the network goes: "Offline"', log.drawn.at(-1).text === 'Offline' && log.said.at(-1) === 'Offline');
        st.online = true; st.total = 0;
        await ctl.noteSuccess();
        check('back online and a sync works: synced again, the error is gone', log.drawn.at(-1).state === ST.SYNCED && ctl.lastError === null);
        st.loggedIn = false;
        await ctl.refresh();
        check('signed out: the line is hidden', log.drawn.at(-1).state === ST.HIDDEN);
    }
    {
        /* an unread accountWrites never shows a banner */
        const { ctl, log } = mk({ fetchStatus: async () => { throw new Error('offline'); } });
        await ctl.pollStatus();
        check('app_status could not be read: NO banner', !ctl.getDerived().banner);
        await ctl.noteStatus({});
        check('app_status without the accountWrites key (an older server): NO banner', !ctl.getDerived().banner);
        await ctl.noteStatus(null);
        check('app_status null: NO banner', !ctl.getDerived().banner);
        await ctl.noteStatus({ accountWrites: false });
        check('app_status says accountWrites false: the banner shows, with its sentence', ctl.getDerived().banner === true && log.drawn.at(-1).bannerText === 'Saving is paused. Your changes are kept on this device.');
        await ctl.noteStatus({ somethingElse: 1 });
        check('a later answer that does not mention accountWrites does not clear it (an unknown is not an all-clear)', ctl.getDerived().banner === true);
        await ctl.noteStatus({ accountWrites: true });
        check('accountWrites true again: the banner goes by itself', ctl.getDerived().banner === false && log.drawn.at(-1).banner === false);
    }
    {
        /* a refused write shows the banner at once */
        const { ctl, log } = mk();
        await ctl.noteStatus({ accountWrites: true });
        await ctl.noteRefused();
        check('a refused write (409) shows the banner at once, before the next app_status', log.drawn.at(-1).banner === true);
        await ctl.noteSuccess();
        check('a later write the account took clears the refusal', log.drawn.at(-1).banner === false);
        await ctl.noteRefused();
        await ctl.noteStatus({ accountWrites: true });
        check('app_status saying saving is on again clears a refusal too', log.drawn.at(-1).banner === false);
        const seq = ctl._refusalSeq;
        await ctl.noteRefused();
        await ctl.noteStatus({ accountWrites: true }, seq);
        check('an app_status asked BEFORE a refusal cannot undo it (it may be older)', log.drawn.at(-1).banner === true);
    }
    {
        /* the real window events */
        const { ctl, log, app } = mk({ bridge: true });
        ctl.start(document);
        window.dispatchEvent(new window.CustomEvent(C.EVT_ACCOUNT_WRITES_OFF));
        await wait();
        check('the API client\'s "saving is paused" event shows the banner', log.drawn.at(-1)?.banner === true);
        document.body.innerHTML = '<div data-sync-status class="d-none"><span data-sync-status-text></span><button data-sync-retry class="d-none">Retry</button></div>';
        await ctl.noteFailure('network');
        await wait();
        const root = document.querySelector('[data-sync-status]');
        check('the line is drawn into the page (words, state, Retry shown)', root.querySelector('[data-sync-status-text]').textContent === "Couldn't sync" && !root.classList.contains('d-none') && !root.querySelector('[data-sync-retry]').classList.contains('d-none') && root.getAttribute('data-sync-state') === ST.ERROR);
        document.querySelector('[data-sync-retry]').click();
        await wait(40);
        check('the Retry button flushes what is waiting, asks the account again and clears the old error', log.flushed === 1 && app.userAuth.retried === 1 && ctl.lastError === null, JSON.stringify({ f: log.flushed, r: app.userAuth.retried }));
        clearInterval(ctl._timer);
    }
}

/* ================= 4. every store counted at sign-out is counted here ================= */
console.log('\n4 - the same count as sign-out\n');
{
    check('sync-status.js imports countUnsentChanges from sign-out-guard.js and calls it', /import\s*\{[^}]*\bcountUnsentChanges\b[^}]*\}\s*from\s*'\.\/sign-out-guard\.js'/.test(CODE) && /countUnsentChanges\(/.test(CODE.replace(/import[^;]*;/g, '')));
    const own = ['getPendingAdds', 'getPendingDeletes', 'getUnsentStamp', 'getTagsUnsentStamp', 'pendingCount', 'hasUnsentChanges', 'offlineQueue', 'stashHoldsUnsent', 'STORAGE_', 'localStorage'];
    check('sync-status.js owns no counting of its own (a second list would drift)', !own.some((w) => CODE.includes(w)), own.filter((w) => CODE.includes(w)).join());

    const realParts = Object.keys((await guard.countUnsentChanges({}, { queueCount: async () => 0, storage: new Map() })).parts);
    check('the sign-out count has parts to cover (read from the real function)', realParts.length >= 6, realParts.join());
    const seeds = {
        profile: (a) => { a.profileSync = { isActive: () => true, pendingCount: () => 2 }; return 2; },
        favourites: (a) => { a.favorites = { getPendingAdds: () => ['MP-1'], getPendingDeletes: () => ['MP-2'] }; return 2; },
        setlistDeletes: (a) => { a.setList = { getPendingDeletes: () => ['sl-1'] }; return 1; },
        settings: (a) => { a.settings = { hasUnsentChanges: () => true }; return 1; },
        edits: (a) => { a.setList = { getPendingDeletes: () => [], getUnsentStamp: () => 'stamp' }; return 1; },
        historyOps: (a) => { a.history = { pendingCount: () => 1 }; return 1; },   /* #2300 W14: a clear or remove made offline */
    };
    const byIdentity = ['queued', 'setAside', 'undoWaiting'];   /* undoWaiting is the Undo module's own count (tests/test-undo-delete.js drives it); need IndexedDB or a set-aside copy; covered because the line calls the sign-out function itself */
    for (const key of realParts) {
        if (byIdentity.includes(key)) { check(`"${key}": counted here because the line calls the sign-out function itself (source check above)`, true); continue; }
        if (!seeds[key]) { check(`"${key}" is a new part of the sign-out count: add a seed to this test`, false); continue; }
        const app = { userAuth: { isLoggedIn: () => true } };
        const want = seeds[key](app);
        const signOut = (await guard.countUnsentChanges(app, { queueCount: async () => 0 })).total;
        const ctl = new S.SyncStatus(app, { dispatch() {}, say() {}, now: () => 1, online: () => true });
        const here = await ctl.refresh();
        check(`"${key}": sign-out counts ${signOut}, the status line shows ${here.waiting}`, signOut === want && here.waiting === signOut && here.state === ST.WAITING, JSON.stringify({ want, signOut, here: here.waiting }));
    }
}

/* ================= 5. the sync functions report ================= */
console.log('\n5 - the sync functions report what happened\n');
{
    const UA = read(path.join(MODULES, 'user-auth.js'));
    /* Find each sync function's body from the source (rule #34): a new one with the same shape is not skipped. */
    const names = [...UA.matchAll(/^\s{4}async (sync\w+)\(/gm)].map((m) => m[1]);
    const wanted = ['syncSetlists', 'syncFavorites', 'syncCustomTagsDetailed'];
    check('the three account sync functions exist (found from the source)', wanted.every((n) => names.includes(n)), names.join());
    const bodyOf = (name) => {
        const start = UA.indexOf('    async ' + name + '(');
        const next = UA.indexOf('\n    /**', start + 10);
        return UA.slice(start, next < 0 ? undefined : next);
    };
    for (const n of wanted) {
        const b = stripJs(bodyOf(n));
        check(`${n}: reports a good answer (ok / refused)`, /_reportSync\(\s*data\.readOnly === true \? 'refused' : 'ok'\s*\)|_reportSync\(\s*readOnly \? 'refused' : 'ok'\s*\)/.test(b));
        check(`${n}: reports a refusal by the server that is not a 409`, /status !== 409\)\s*this\._reportSync\('failed'/.test(b));
        check(`${n}: reports a bad answer`, /_reportSync\('failed', 'bad_answer'\)/.test(b));
        check(`${n}: reports a dead network or other error`, /_reportSync\('failed', err instanceof TypeError \? 'network' : 'error'\)/.test(b));
    }
    const PS = stripJs(read(path.join(MODULES, 'profile-sync.js')));
    check('the profile sync reports a dead network, a refusal and a good answer', /_reportSync\(false, 'network'\)/.test(PS) && /_reportSync\(false, 'http_' \+ res\.status\)/.test(PS) && /_reportSync\(true\)/.test(PS));

    /* the real UserAuth against a pretend server */
    const { UserAuth } = await import(url(path.join(MODULES, 'user-auth.js')) + '?w5=' + Math.random());
    const calls = [];
    const spy = { noteSuccess: () => calls.push('ok'), noteRefused: () => calls.push('refused'), noteFailure: (k) => calls.push('failed:' + k) };
    let reply;
    globalThis.fetch = async () => { if (typeof reply === 'function') return reply(); return reply; };
    const resp = (status, body) => ({ ok: status >= 200 && status < 300, status, headers: { get: () => 'application/json' }, json: async () => body, clone() { return resp(status, body); }, text: async () => JSON.stringify(body) });
    const mkAuth = () => {
        localStorage.clear();
        const app = { config: { apiUrl: '/api' }, syncStatus: spy, showToast() {}, setList: { getAll: () => [], getPendingDeletes: () => [], getUnsentStamp: () => null }, favorites: { getPendingAdds: () => [], getPendingDeletes: () => [], getUnsentStamp: () => null, getTagsUnsentStamp: () => null } };
        const ua = new UserAuth(app);
        ua.isLoggedIn = () => true; ua.getUser = () => ({ id: 1 }); ua.authHeaders = () => ({}); ua.clearCredentials = () => {};
        return ua;
    };
    const cases = [
        ['a good answer', () => resp(200, { setlists: [], favorites: [], tags: [] }), 'ok'],
        ['a read-only (paused site) answer', () => resp(200, { setlists: [], favorites: [], tags: [], readOnly: true }), 'refused'],
        ['a server error', () => resp(500, {}), 'failed:http_500'],
        ['an answer in the wrong shape', () => resp(200, { nothing: true }), 'failed:bad_answer'],
        ['a dead network', () => { throw new TypeError('Failed to fetch'); }, 'failed:network'],
    ];
    const funcs = [['syncSetlists', (ua) => ua.syncSetlists([], 'replace')], ['syncFavorites', (ua) => ua.syncFavorites([], 'replace')], ['syncCustomTagsDetailed', (ua) => ua.syncCustomTagsDetailed([], 'merge')]];
    for (const [fname, run] of funcs) {
        for (const [label, make, want] of cases) {
            calls.length = 0; reply = make;
            const ua = mkAuth();
            await run(ua);
            check(`${fname}: ${label} is reported as ${want}`, calls.length === 1 && calls[0] === want, calls.join());
        }
        calls.length = 0; reply = () => resp(409, { reason: 'account_writes_off_here' });
        await run(mkAuth());
        check(`${fname}: a 409 "paused" is NOT reported as a failure (the API client reports it)`, calls.length === 0, calls.join());
    }
    calls.length = 0; reply = () => resp(200, { setlists: [] });
    const quiet = new UserAuth({ config: { apiUrl: '/api' }, showToast() {}, setList: { getAll: () => [], getPendingDeletes: () => [], getUnsentStamp: () => null } });
    quiet.isLoggedIn = () => true; quiet.getUser = () => ({ id: 1 }); quiet.authHeaders = () => ({});
    check('an app with no status object syncs as before (nothing breaks)', (await quiet.syncSetlists([], 'replace')) !== undefined);
}

/* ================= 6. the page ================= */
console.log('\n6 - the page\n');
{
    const INDEX = read(path.join(PUB, 'index.php'));
    const banner = INDEX.match(/<div[^>]*data-sync-paused-banner[^>]*>/);
    check('index.php has the banner box', !!banner);
    check('the banner is role="status" and hidden until needed', !!banner && /role="status"/.test(banner[0]) && /\bd-none\b/.test(banner[0]));
    const mainAt = INDEX.indexOf('<main id="main-content"');
    const endMain = INDEX.indexOf('</main>', mainAt);
    check('the banner sits inside <main>, in the page flow (above the page content)', !!banner && INDEX.indexOf(banner[0]) > mainAt && INDEX.indexOf(banner[0]) < endMain && INDEX.indexOf(banner[0]) < INDEX.indexOf('id="page-content"'));
    const CSS = read(path.join(PUB, 'css', 'app.css'));
    const rule = (sel) => { const i = CSS.indexOf(sel + ' {'); return i < 0 ? '' : CSS.slice(i, CSS.indexOf('}', i)); };
    check('the banner is NOT position: fixed or sticky (so rule #32 has nothing to say)', rule('.sync-paused-banner') !== '' && !/position:\s*(fixed|sticky)/.test(rule('.sync-paused-banner')));
    check('the Retry button target is at least 44 px', /min-height:\s*44px/.test(rule('.sync-status-retry')) && /min-width:\s*44px/.test(rule('.sync-status-retry')));
    check('the account menu has the line, with a Retry button', /<li[^>]*data-sync-status[^>]*>[\s\S]*?data-sync-status-text[\s\S]*?data-sync-retry/.test(INDEX));
    const SET = read(path.join(PUB, 'includes', 'pages', 'settings.php'));
    check('Settings has the line, with a Retry button and no personal words in the shared HTML', /data-sync-status[\s\S]*?data-sync-status-text[\s\S]*?data-sync-retry/.test(SET) && !/<script/i.test(SET.slice(SET.indexOf('data-sync-status') - 200, SET.indexOf('data-sync-retry') + 200)));
    check('the Retry buttons are real <button type="button"> elements', [...(INDEX + SET).matchAll(/<button[^>]*data-sync-retry[^>]*>/g)].every((m) => /type="button"/.test(m[0])) && (INDEX + SET).includes('data-sync-retry'));

    check('sync-status.js uses no raw alert(), confirm() or prompt()', !/\b(alert|confirm|prompt)\s*\(/.test(CODE));
    check('sync-status.js reads no stored timestamp column and calls toLocaleString nowhere (rule #59: it draws a relative phrase only)', !/toLocale(Date|Time)?String|toISOString|Intl\./.test(CODE));
    const words = [derive({ signedIn: true, writesPaused: true, waiting: 1 }).bannerText, ...['Offline', "Couldn't sync", 'Synced just now', 'Not synced yet'], S.PAUSED_BANNER_TEXT].join(' ');
    check('the wording is neutral (no security or fault words anywhere in what is shown)', !/(hack|breach|vulnerab|insecure|exploit|attack|compromis|stolen|leak)/i.test(words + ' ' + CODE.match(/'[^']*'/g).join(' ')));

    const consts = read(path.join(JS, 'constants.js'));
    check('the event name is declared once in constants.js (rule: no raw event strings)', /export const EVT_SYNC_STATUS_CHANGED\s*=\s*'ihymns:sync-status-changed'/.test(consts) && !/'ihymns:sync-status-changed'/.test(CODE));
    check('the event has a dispatcher and a listener in sync-status.js', /dispatchEvent\(new CustomEvent\(EVT_SYNC_STATUS_CHANGED/.test(CODE) && /addEventListener\(EVT_SYNC_STATUS_CHANGED/.test(CODE));
    const APP = stripJs(read(path.join(JS, 'app.js')));
    check('app.js creates the status object after the profile sync and starts it', /new SyncStatus\(this\)/.test(APP) && /this\.syncStatus\.start\(\)/.test(APP) && APP.indexOf('new ProfileSync(this)') < APP.indexOf('new SyncStatus(this)'));

    const API = read(path.join(PUB, 'api.php'));
    const at = API.indexOf("case 'app_status':");
    const block = API.slice(at, API.indexOf("case 'catalogue_language_subtags':", at));
    check("app_status answers accountWrites from the existing switch (accountWritesAllowedHere())", /'accountWrites'\s*=>\s*accountWritesAllowedHere\(\)/.test(stripJs(block)));
    const YAML = read(path.join(PUB, 'api-docs.yaml'));
    const y = YAML.indexOf('/api.php?action=app_status:');
    const yBlock = YAML.slice(y, YAML.indexOf('\n  /api.php?action=', y + 20));
    check('api-docs.yaml documents accountWrites under app_status', /\n\s+accountWrites:\s*\n\s+type: boolean/.test(yBlock));
}

console.log(failures === 0 ? '\nAll sync-status checks passed.' : `\n${failures} sync-status check(s) FAILED.`);
process.exit(failures === 0 ? 0 : 1);
