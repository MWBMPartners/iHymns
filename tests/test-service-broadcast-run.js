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
// 8. S5, old versus new: with the switch OFF, moving to a section after a round step sends the SAME body the old code did
//    (no state: the round is cleared); with a round set the new code must not carry it into the next section.
{
    const sent = [];
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null,
        apiCall: async (a, o) => {
            if (a === 'song_detail') { return { song: { id: 'CP-1', title: 'One', components: [{ type: 'verse', number: 1, lines: ['a'] }, { type: 'chorus', number: 1, lines: ['b'] }] } }; }
            if (a === 'service_broadcast') { sent.push(JSON.parse(JSON.stringify(o.body))); }
            return { ok: true };
        },
        onSessionEnded() {},
    });
    b._els = {};
    await b.selectSong('CP-1');
    await b.setRound({ id: 1, step: 2, playing: false, startedAt: null, layout: 'split' });
    ok(sent[sent.length - 1].state && sent[sent.length - 1].state.round, 'a round step is sent (as the page does)');
    b.nextSection(); await new Promise((r) => setImmediate(r));
    const g = sent[sent.length - 1];
    ok(g.componentIndex === 1 && !('state' in g), 'old behaviour kept: tapping a section after a round step sends no state, so the round is cleared');
    ok(JSON.stringify(Object.keys(g).sort()) === JSON.stringify(['componentIndex', 'sessionId', 'songId']), 'and the body is exactly the old three fields');
}
// 8b. same with a set list chosen: the section move clears the round but keeps the place
{
    const h = make();
    h.b.chooseSetList('5');
    await h.b.stepSong('next');
    h.b.sections = [{}, {}]; h.b.currentSong = { id: 'CP-1' };
    await h.b.setRound({ step: 1 });
    ok(last(h).state.round, 'round set');
    h.b.nextSection(); await new Promise((r) => setImmediate(r));
    ok(last(h).componentIndex === 1 && last(h).state.run && !last(h).state.round, 'a section move keeps the place and clears the round');
}
// 9. M1: a reload (or a second leader device) takes the place back from the service, by slot number
{
    const resume = (cur) => {
        const sent = [];
        const b = new ServiceBroadcaster({
            sessionId: 7, mount: null, runEnabled: true,
            apiCall: async (a, o) => {
                if (a === 'service_code_current') { return { ok: true, code: 'ABCD23', current: cur }; }
                if (a === 'user_setlists') { return { setlists: [LIST, CUE_LIST] }; }
                if (a === 'song_detail') { const id = decodeURIComponent(String(o.query).replace('&id=', '')); return { song: { id, title: id, components: [{ type: 'verse', number: 1, lines: ['x'] }] } }; }
                if (a === 'service_broadcast') { sent.push(JSON.parse(JSON.stringify(o.body))); }
                return { ok: true };
            },
            onSessionEnded() {},
        });
        b._els = {};
        return { b, sent };
    };
    const r = resume({ songId: 'CP-2', componentIndex: 0, run: { position: 2, total: 4, currentKind: 'song', currentLabel: '' } });
    await r.b.init();
    ok(r.b.currentSong && r.b.currentSong.id === 'CP-2', 'the song the service is on is read back');
    ok(r.sent.length === 0, 'reading the place back sends nothing');
    r.b.chooseSetList('5');
    ok(r.b.place === 1, 'choosing the same list takes the place back (slot 2 of 4)');
    ok(last(r).state.run.position === 2 && last(r).songId === 'CP-2', 'and the next send carries that place');
    await r.b.stepSong('next');
    ok(last(r).songId === 'CP-1' && last(r).state.run.position === 3, 'Next then carries on from there');
    const r2 = resume({ songId: 'CP-3', componentIndex: 0, run: { position: 2, total: 3, currentKind: 'song', currentLabel: '' } });
    await r2.b.init(); r2.b.chooseSetList('5');
    ok(r2.b.place !== 1, 'a list of a different length does not take the place (never guessed)');
    const r3 = resume({ songId: 'CP-3', componentIndex: 0, run: { position: 2, total: 4, currentKind: 'song', currentLabel: '' } });
    await r3.b.init(); r3.b.chooseSetList('5');
    ok(r3.b.place !== 1, 'a different song at that slot does not take the place');
}
// 9b. M1 on a step card (nothing to find the place by except the slot number)
{
    const mk = (cur) => { const b = new ServiceBroadcaster({ sessionId: 7, mount: null, runEnabled: true, apiCall: async (a) => (a === 'service_code_current' ? { ok: true, current: cur } : (a === 'user_setlists' ? { setlists: [LIST, CUE_LIST] } : { ok: true })), onSessionEnded() {} }); b._els = {}; return b; };
    const good = mk({ songId: null, componentIndex: null, run: { position: 1, total: 3, currentKind: 'cue', currentLabel: 'Prayer' } });
    await good.init(); good.chooseSetList('6');
    ok(good.place === 0, 'a step card place is taken back by its slot number when the list fits');
    const badLen = mk({ songId: null, componentIndex: null, run: { position: 1, total: 4, currentKind: 'cue', currentLabel: 'Prayer' } });
    await badLen.init(); badLen.chooseSetList('6');
    ok(badLen.place === -1, 'a list of a different length does not take the place');
    const badLabel = mk({ songId: null, componentIndex: null, run: { position: 1, total: 3, currentKind: 'cue', currentLabel: 'Sermon' } });
    await badLabel.init(); badLabel.chooseSetList('6');
    ok(badLabel.place === -1, 'a different step name at that slot does not take the place');
}
// 10. M2: dropping the set list while on a step card clears it; a queued step-card retry never sends "no song, no state"
{
    const h = make();
    h.b.chooseSetList('6');
    await h.b.stepSong('next');
    ok(last(h).songId === null && last(h).state.run.current.kind === 'cue', 'on the step card');
    h.b.chooseSetList('');
    await new Promise((r) => setImmediate(r));
    ok(last(h).songId === null && !('state' in last(h)) && h.sent.length === 2, 'dropping the list on a step card sends an explicit clear');
    const g = make(['throw']);
    g.b.chooseSetList('6');
    await g.b.stepSong('next');            // the step card fails (offline)
    ok(g.sent.length === 1, 'the step card was tried once');
    g.b.order = []; g.b.place = -1; g.b.runList = null;   // the place has gone (state would now be empty)
    await g.b._flush();
    ok(g.sent.length === 1, 'the queued retry sends nothing (no song and no state would blank the whole service)');
    ok(!g.b._pending, 'and it is dropped, not kept for ever');
}
// 11. M3: a late round step never goes onto a step card
{
    const h = make();
    h.b.chooseSetList('6');
    await h.b.stepSong('next');
    const n = h.sent.length;
    await h.b.setRound({ step: 3 });
    ok(h.sent.length === n && !h.b._round, 'a round step on a step card is ignored');
}
// 12. a late song_detail answer for an earlier pick is ignored; a round is not carried to the next song
{
    const gates = {}; const sent = [];
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null,
        apiCall: (a, o) => {
            if (a === 'song_detail') { const id = decodeURIComponent(String(o.query).replace('&id=', '')); return new Promise((res) => { gates[id] = () => res({ song: { id, title: id, components: [{ type: 'verse', number: 1, lines: ['x'] }] } }); }); }
            if (a === 'service_broadcast') { sent.push(JSON.parse(JSON.stringify(o.body))); }
            return Promise.resolve({ ok: true });
        },
        onSessionEnded() {},
    });
    b._els = {};
    const p1 = b.selectSong('A-1'); const p2 = b.selectSong('B-2');
    gates['B-2'](); await p2;
    gates['A-1'](); await p1;
    ok(sent.length === 1 && sent[0].songId === 'B-2' && b.currentSong.id === 'B-2', 'the slow answer for the earlier pick changes nothing');
    await b.setRound({ step: 1 });
    const p3 = b.selectSong('C-3'); gates['C-3'](); await p3;
    ok(sent[sent.length - 1].songId === 'C-3' && !('state' in sent[sent.length - 1]), 'a round is not carried to the next song');
}
console.log(failed ? failed + ' FAILED' : 'service broadcast run: all passed');
process.exit(failed ? 1 : 0);
