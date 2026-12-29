/**
 * iHymns — A phone joining a licensed church's service is not told the song is unavailable (#2435)
 *
 * ELI5: the server can only see a church's licence after the phone has set its pass cookie,
 * and the join answer is worked out before that. So the phone must ask once more, and draw
 * from the second answer. This runs the REAL follower modules against a pretend server
 * that judges each request by the cookie it can see.
 *
 * MUTATION PROOFS are listed in the commit message.
 *
 *   node tests/test-follow-join-licence.js
 */
import { fileURLToPath, pathToFileURL } from 'node:url';
import { dirname, join } from 'node:path';
import { JSDOM } from 'jsdom';

const here = dirname(fileURLToPath(import.meta.url));
const MODULES = join(process.env.JS_ROOT || join(here, '..', 'appWeb', 'public_html', 'js'), 'modules');

const dom = new JSDOM('<!doctype html><body><main class="main-content"></main></body>', { url: 'https://x.test/', pretendToBeVisual: true });
for (const k of ['window', 'document', 'localStorage', 'sessionStorage', 'navigator', 'HTMLElement', 'getComputedStyle', 'Node', 'Element', 'CustomEvent', 'Event', 'KeyboardEvent', 'location', 'history']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k], configurable: true, writable: true });
}
for (const k of ['requestAnimationFrame', 'cancelAnimationFrame']) {
    Object.defineProperty(globalThis, k, { value: dom.window[k].bind(dom.window), configurable: true, writable: true });
}

let passed = 0, failed = 0;
function check(label, cond, detail = '') {
    if (cond) { passed++; console.log(`  PASS  ${label}`); }
    else { failed++; console.log(`  FAIL  ${label}${detail ? ` — ${detail}` : ''}`); }
}

const { ServiceFollow } = await import(pathToFileURL(join(MODULES, 'service-follow.js')).href);
const { LiveFollow } = await import(pathToFileURL(join(MODULES, 'live-follow.js')).href);

const PASS = 'p'.repeat(43);
const licensed = () => document.cookie.includes('ihymns_sf_presence_token=' + PASS);

/* One pretend server. `pollFails` makes the next poll a network error. */
function makePhone(Cls) {
    const log = { toasts: [], went: [], polls: [] };
    const app = {
        showToast: (m) => log.toasts.push(m),
        router: { navigate: (u) => log.went.push(u) },
    };
    const f = new Cls(app);
    const server = { revision: 4, pollFails: 0 };
    const picture = () => ({
        currentSongId: 'MP-1', componentIndex: null, state: null, revision: server.revision,
        ...(licensed() ? {} : { songUnavailable: true }),
    });
    f._api = async (action, opts) => {
        if (action === 'service_join' || action === 'live_follow_join') {
            return { httpOk: true, status: 200, data: { ok: true, presenceToken: PASS, followToken: 't', ...picture() } };
        }
        if (action === 'service_poll' || action === 'live_follow_poll') {
            const since = Number(/since=(-?\d+)/.exec(opts.query)[1]);   /* the server takes -1 */
            log.polls.push(since);
            if (server.pollFails > 0) { server.pollFails--; throw new Error('offline'); }
            if (server.revision <= since) { return { httpOk: true, status: 200, data: { active: true, changed: false, revision: server.revision } }; }
            return { httpOk: true, status: 200, data: { active: true, changed: true, ...picture() } };
        }
        return { httpOk: true, status: 200, data: {} };
    };
    return { f, log, server };
}

const reset = () => { document.cookie = 'ihymns_sf_presence_token=; path=/; Max-Age=0'; sessionStorage.clear(); };
const unavailable = (log) => log.toasts.some((t) => t === 'Song not available here.');

for (const [name, Cls, rev] of [['church service', ServiceFollow, 'rev'], ['Go Live', LiveFollow, 'followRev']]) {
    console.log(`\n${name}`);

    reset();
    let p = makePhone(Cls);
    const r = await p.f._doJoin('ABC234');
    p.f._stopPolling();
    check('the phone joins', r.joined === true);
    check('it asks again with since=-1 once the pass is set', p.log.polls[0] === -1, JSON.stringify(p.log.polls));
    check('it is NOT told the song is unavailable', !unavailable(p.log), JSON.stringify(p.log.toasts));
    check('it goes to the song, once', p.log.went.join() === '/song/MP-1', JSON.stringify(p.log.went));
    check('the revision it holds is the one it drew', p.f[rev] === 4);

    /* The second ask fails: no false verdict, and the next poll judges it again. */
    reset();
    p = makePhone(Cls);
    p.server.pollFails = 1;
    await p.f._doJoin('ABC234');
    p.f._stopPolling();
    check('a failed second ask never shows the unjudged "unavailable"', !unavailable(p.log), JSON.stringify(p.log.toasts));
    check('and leaves the revision at -1 (nothing seen)', p.f[rev] === -1, String(p.f[rev]));
    await p.f._poll();
    check('so the next ordinary poll draws the song', p.log.went.join() === '/song/MP-1', JSON.stringify(p.log.went));

    /* A brand-new session is at revision 0: its first song must still arrive. */
    reset();
    p = makePhone(Cls);
    p.server.revision = 0;
    await p.f._doJoin('ABC234');
    p.f._stopPolling();
    check('revision 0: the first song is drawn', p.log.went.join() === '/song/MP-1', JSON.stringify(p.log.went));
    check('revision 0: no "unavailable" message', !unavailable(p.log), JSON.stringify(p.log.toasts));
    check('revision 0: the revision it holds is 0', p.f[rev] === 0, String(p.f[rev]));

    /* The second ask fails on a brand-new session: the next ordinary poll must still draw it. */
    reset();
    p = makePhone(Cls);
    p.server.revision = 0;
    p.server.pollFails = 1;
    await p.f._doJoin('ABC234');
    p.f._stopPolling();
    await p.f._poll();
    check('revision 0 after a failed ask: the next poll draws the song', p.log.went.join() === '/song/MP-1', JSON.stringify(p.log.went));

    /* A reload resumes following at revision 0: the first poll must still draw. */
    reset();
    p = makePhone(Cls);
    p.server.revision = 0;
    await p.f._doJoin('ABC234');
    p.f._stopPolling();
    const q = makePhone(Cls);
    q.server.revision = 0;
    q.f.init();
    q.f._stopPolling();
    await q.f._poll();
    q.f._stopPolling();
    check('revision 0 after a reload: the song is drawn', q.log.went.join() === '/song/MP-1', JSON.stringify(q.log.went));
}

console.log(`\n${passed} passed, ${failed} failed`);
process.exit(failed ? 1 : 0);
