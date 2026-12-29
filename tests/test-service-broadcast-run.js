/**
 * iHymns — running a church service from a set list (#2423, item 2)
 *
 * ELI5: drives the real leader's controls against a pretend server and checks what is SENT:
 * the same song twice still advances; a step card (Prayer) before the first song can be sent; a round step
 * keeps the place; a retry carries the newest place; a song found by search that is not in the list leaves the
 * place alone so Next carries on from where the service was.
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };

const timers = [];
globalThis.window = { addEventListener() {}, removeEventListener() {} };
globalThis.document = { createElement() { return { style: {}, options: [], setAttribute() {}, appendChild() {}, addEventListener() {}, classList: { add() {}, toggle() {} } }; } };
globalThis.setTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
globalThis.clearTimeout = (id) => { if (timers[id - 1]) { timers[id - 1].cancelled = true; } };
const { ServiceBroadcaster } = await import(pathToFileURL(path.join(root, 'js', 'modules', 'service-broadcast.js')).href);

const LIST = {
    id: 5, name: 'Sunday',
    songs: [{ id: 'CP-1', title: 'One' }, { id: 'CP-2', title: 'Two' }, { id: 'CP-1', title: 'One' }, { id: 'CP-3', title: 'Three' }],
    plan: null,
};
const CUE_LIST = {
    id: 6, name: 'With prayer',
    songs: [{ id: 'CP-1', title: 'One' }, { id: 'CP-2', title: 'Two' }],
    plan: { slots: [{ type: 'prayer', id: 'p1', label: 'Prayer' }, { type: 'song', songId: 'CP-1' }, { type: 'song', songId: 'CP-2' }] },
};

function make(script) {
    const sent = [];
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null, runEnabled: true,
        apiCall: async (action, opts) => {
            if (action === 'song_detail') {
                const id = decodeURIComponent(String(opts.query).replace('&id=', ''));
                return { song: { id, title: id, components: [{ type: 'verse', number: 1, lines: ['x'] }] } };
            }
            if (action === 'service_broadcast') {
                sent.push(JSON.parse(JSON.stringify(opts.body)));
                const r = script && script.length ? script.shift() : { ok: true };
                if (r === 'throw') { throw new Error('offline'); }
                return r;
            }
            return {};
        },
        onSessionEnded() {},
    });
    b._els = {};
    b.index = [];
    b.setlists = [LIST, CUE_LIST];
    return { b, sent };
}
const last = (h) => h.sent[h.sent.length - 1];

// 1. same song twice in the list: Next from the first copy goes to Two, then the second copy of One IS sent
{
    const h = make();
    h.b.chooseSetList('5');
    await h.b.stepSong('next');            // slot 0: One
    await h.b.stepSong('next');            // slot 1: Two
    await h.b.stepSong('next');            // slot 2: One again
    ok(h.sent.length === 3, 'three sends for three steps');
    ok(last(h).songId === 'CP-1' && last(h).state.run.position === 3, 'the same song a second time is sent, at place 3');
    await h.b.stepSong('next');
    ok(last(h).songId === 'CP-3' && last(h).state.run.position === 4, 'then song 4');
}
// 2. a step card before the first song can be sent (no song id, a run block)
{
    const h = make();
    h.b.chooseSetList('6');
    await h.b.stepSong('next');
    ok(h.sent.length === 1, 'a step card as the very first thing is sent');
    ok(last(h).songId === null && last(h).state.run.current.kind === 'cue' && last(h).state.run.current.label === 'Prayer', 'it carries the step name and no song');
    ok(last(h).state.run.next && last(h).state.run.next.kind === 'song', 'and says a song comes next');
}
// 3. a round step keeps the place (the whole state is replaced on the server, so run must be inside it)
{
    const h = make();
    h.b.chooseSetList('5');
    await h.b.stepSong('next'); await h.b.stepSong('next');
    await h.b.setRound({ step: 2, of: 3 });
    ok(last(h).songId === 'CP-2' && last(h).state.round && last(h).state.run && last(h).state.run.position === 2, 'a round step is sent together with the place');
    await h.b.setRound(null);
    ok(last(h).state.run && !last(h).state.round, 'clearing the round keeps the place');
}
// 4. a retry sends the newest place, not the one it first tried
{
    const h = make(['throw']);
    h.b.chooseSetList('5');
    await h.b.stepSong('next');            // slot 0 fails (offline)
    ok(h.sent.length === 1 && h.sent[0].state.run.position === 1, 'first try is place 1');
    h.b.place = 1;                         // the leader moved on meanwhile (state is read at send time)
    await h.b._flush();
    ok(last(h).state.run.position === 2, 'the retry carries the newest place');
}
// 5. off the list: a song found by search leaves the place; Next carries on from where the service was
{
    const h = make();
    h.b.chooseSetList('5');
    await h.b.stepSong('next'); await h.b.stepSong('next'); await h.b.stepSong('next');   // place 3 (index 2)
    await h.b.selectSong('ZZ-9');
    ok(last(h).songId === 'ZZ-9' && !last(h).state, 'an off-list song is sent with no run block');
    ok(h.b.runLine().startsWith('Not in your set list. Next carries on from song 3'), 'the leader is told, in plain words');
    await h.b.stepSong('next');
    ok(last(h).songId === 'CP-3' && last(h).state.run.position === 4, 'Next carries on from song 3 to song 4');
}
// 6. "Show the order" off is carried
{
    const h = make();
    h.b.chooseSetList('5'); await h.b.stepSong('next');
    await h.b.setShowOrder(false);
    ok(last(h).state.run.showOrder === false, 'the switch is sent');
}
// 7. without the switch the body is byte-for-byte the old one
{
    const sent = [];
    const b = new ServiceBroadcaster({ sessionId: 7, mount: null, apiCall: async (a, o) => { if (a === 'service_broadcast') { sent.push(o.body); } return { ok: true }; }, onSessionEnded() {} });
    b._els = {};
    await b.broadcast('CP-1', 0);
    ok(sent.length === 1 && !('state' in sent[0]), 'run mode off: no state in the body');
    await b.broadcast(null, null);
    ok(sent.length === 1, 'run mode off: nothing is sent with no song');
}
console.log(failed ? failed + ' FAILED' : 'service broadcast run: all passed');
process.exit(failed ? 1 : 0);
