/**
 * iHymns — the church service screen's own feed (#2423, item 1; review fixes S2, M4)
 *
 * ELI5: runs the real js/modules/service-screen-feed.js against a pretend server and checks the promises:
 * it joins as the screen (role "projector", never as a congregant phone), with a device id of its own ("-screen-…"),
 * unique per screen; it draws its first picture from a poll made AFTER the licence cookie is set (not from the join
 * answer); a blink, 503, 429 or an unreadable answer never ends it; only a service that is over ends it; and an answer
 * that arrives after stop() is ignored (and a pass made for nobody is handed back).
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };
const dom = new JSDOM('<!doctype html><body></body>', { url: 'https://example.test/manage/service-projection' });
globalThis.window = dom.window; globalThis.document = dom.window.document; globalThis.localStorage = dom.window.localStorage; globalThis.location = dom.window.location;
const { createScreenFeed } = await import(pathToFileURL(path.join(root, 'js', 'modules', 'service-screen-feed.js')).href);

const tick = () => new Promise((r) => setImmediate(r));
const flush = async () => { for (let i = 0; i < 6; i++) { await tick(); } };
const resp = (status, body) => ({ status, ok: status >= 200 && status < 300, json: async () => { if (body === undefined) { throw new Error('bad json'); } return body; } });

function rig(script) {
    const calls = []; const updates = []; const timers = []; const events = [];
    const fetchFn = async (url, init) => {
        calls.push({ url, init: init || {} });
        const r = script(url, init || {}, calls);
        if (r === 'throw') { throw new Error('offline'); }
        return r;
    };
    const feed = createScreenFeed({
        getCode: () => 'ABCD23', deviceIdFn: () => 'dev-1', fetchFn,
        setTimer: (fn, ms) => { timers.push({ fn, ms, dead: false }); return timers.length; },
        clearTimer: (h) => { if (timers[h - 1]) { timers[h - 1].dead = true; } },
        onUpdate: (d) => updates.push(d), onToken: (t) => events.push('token:' + t), onEnded: (r) => events.push('ended:' + r), onStatus: (t) => events.push('status:' + t),
    });
    const runNext = async () => { const t = timers.find((x) => !x.dead && !x.ran); if (t) { t.ran = true; t.fn(); await flush(); } return !!t; };
    return { feed, calls, updates, timers, events, runNext };
}
const JOIN_OK = { ok: true, presenceToken: 'TOK', pollIntervalMs: 1500, currentSongId: 'CP-1', componentIndex: 0, revision: 3, songUnavailable: true, state: {} };
const POLL_FIRST = { active: true, changed: true, revision: 3, currentSongId: 'CP-1', componentIndex: 0, state: {} };

// 1. joins as the projector with its own screen id; draws the FIRST picture from a poll with since=0, not from the join answer
{
    const h = rig((url) => url.includes('service_join') ? resp(200, JOIN_OK) : resp(200, POLL_FIRST));
    h.feed.start(); await flush();
    const join = h.calls[0];
    const jb = JSON.parse(join.init.body);
    ok(join.url.includes('service_join') && jb.role === 'projector', 'joins with role projector');
    ok(/^dev-1-screen-[0-9a-f]{8}$/.test(jb.presenceDeviceId), 'the device id ends -screen-<random>');
    ok(h.calls[1] && h.calls[1].url.includes('service_poll') && h.calls[1].url.includes('since=0'), 'the first picture is asked for with since=0 after the pass is held');
    ok(h.updates.length === 1 && h.updates[0].songUnavailable !== true && h.updates[0].revision === 3, 'the first picture comes from the poll, not from the join answer (which said songUnavailable)');
    ok(h.events.indexOf('token:TOK') >= 0, 'the page is told the pass (so it can set the licence cookie) before the first poll');
    ok(h.calls.every((c) => !/service_follow|live_follow/.test(c.url)), 'never uses the congregant endpoints');
    h.feed.stop();
    const h2 = rig((url) => url.includes('service_join') ? resp(200, JOIN_OK) : resp(200, POLL_FIRST));
    h2.feed.start(); await flush();
    const id1 = JSON.parse(h.calls[0].init.body).presenceDeviceId, id2 = JSON.parse(h2.calls[0].init.body).presenceDeviceId;
    ok(id1 !== id2, 'two screens in one browser get different device ids (neither replaces the other)');
    h2.feed.stop();
}
// 1b. nothing broadcast yet (poll says unchanged at since=0): the join answer is the picture
{
    const h = rig((url) => url.includes('service_join') ? resp(200, Object.assign({}, JOIN_OK, { revision: 0, currentSongId: null, songUnavailable: undefined })) : resp(200, { active: true, changed: false, revision: 0 }));
    h.feed.start(); await flush();
    ok(h.updates.length === 1 && h.updates[0].currentSongId === null, 'with nothing broadcast yet, the join answer is drawn');
    h.feed.stop();
}
// 2. a blink, 503, 429 or unreadable answer never ends the feed
for (const [label, bad] of [['network error', 'throw'], ['503', resp(503, {})], ['429', resp(429, {})], ['unreadable', resp(200, undefined)]]) {
    let n = 0;
    const h = rig((url) => { if (url.includes('service_join')) { return resp(200, JOIN_OK); } n++; return n === 1 ? resp(200, POLL_FIRST) : (n === 2 ? bad : resp(200, { active: true, changed: false, revision: 3 })); });
    h.feed.start(); await flush();
    await h.runNext(); await flush();   /* the poll that goes wrong */
    ok(!h.events.some((e) => e.startsWith('ended')), label + ' during a poll does not end the feed');
    ok(h.feed.isRunning(), label + ': still running');
    ok(await h.runNext(), label + ': it tries again');
    h.feed.stop();
}
// 2b. a failed join is retried (with the screen's current code), not ended
{
    let n = 0;
    const h = rig((url) => { if (url.includes('service_join')) { n++; return n === 1 ? resp(404, { ok: false, reason: 'unknown_code' }) : resp(200, JOIN_OK); } return resp(200, POLL_FIRST); });
    h.feed.start(); await flush();
    ok(!h.events.some((e) => e.startsWith('ended')) && h.feed.isRunning(), 'a join that cannot work yet does not end the feed');
    await h.runNext(); await flush();
    ok(h.events.includes('token:TOK'), 'the retried join then works');
    h.feed.stop();
}
// 3. only a service that is over ends it
{
    const h = rig((url) => url.includes('service_join') ? resp(410, { ok: false, reason: 'service_ended' }) : resp(200, POLL_FIRST));
    h.feed.start(); await flush();
    ok(h.events.includes('ended:service_ended') && !h.feed.isRunning(), 'a 410 service_ended on join ends the feed');
    let n = 0;
    const h2 = rig((url) => { if (url.includes('service_join')) { return resp(200, JOIN_OK); } n++; return n === 1 ? resp(200, POLL_FIRST) : resp(200, { active: false, reason: 'service_ended' }); });
    h2.feed.start(); await flush(); await h2.runNext(); await flush();
    ok(h2.events.includes('ended:service_ended') && !h2.feed.isRunning(), 'a poll with active:false ends the feed');
}
// 4. stop(): an answer that arrives later is ignored; a pass made for nobody is handed back; a held pass is handed back
{
    let release;
    const h = rig((url) => url.includes('service_join') ? new Promise((r) => { release = () => r(resp(200, JOIN_OK)); }) : resp(200, POLL_FIRST));
    h.feed.start(); await tick();
    h.feed.stop();
    release(); await flush();
    ok(h.updates.length === 0 && h.events.length === 0, 'a join answer after stop() draws nothing and tells the page nothing');
    ok(h.calls.some((c) => c.url.includes('service_leave') && JSON.parse(c.init.body).presenceToken === 'TOK'), 'a pass made for nobody is handed back');
    ok(!h.calls.some((c) => c.url.includes('service_poll')), 'no poll starts after stop()');

    let releasePoll;
    const h2 = rig((url) => url.includes('service_join') ? resp(200, JOIN_OK) : url.includes('service_leave') ? resp(200, { ok: true }) : (h2calls++ === 0 ? resp(200, POLL_FIRST) : new Promise((r) => { releasePoll = () => r(resp(200, { active: true, changed: true, revision: 9, currentSongId: 'CP-2', state: {} })); })));
    let h2calls = 0;
    h2.feed.start(); await flush(); await h2.runNext(); await tick();
    const seen = h2.updates.length;
    h2.feed.stop(); releasePoll(); await flush();
    ok(h2.updates.length === seen, 'a poll answer that arrives after stop() is ignored');
    ok(h2.calls.some((c) => c.url.includes('service_leave')), 'stop() hands the held pass back');
}
console.log(failed ? failed + ' FAILED' : 'service screen feed: all passed');
process.exit(failed ? 1 : 0);
