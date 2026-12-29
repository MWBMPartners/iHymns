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
import { createPretendService } from './lib/pretend-service.js';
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

function make(script, srv) {
    const sent = [];
    srv = srv || createPretendService();
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null, runEnabled: true,
        apiCall: async (action, opts) => {
            if (action === 'song_detail') {
                const id = decodeURIComponent(String(opts.query).replace('&id=', ''));
                return { song: { id, title: id, components: [{ type: 'verse', number: 1, lines: ['x'] }] } };
            }
            if (action === 'service_code_current') { return srv.read(); }
            if (action === 'service_broadcast') {
                sent.push(JSON.parse(JSON.stringify(opts.body)));
                const r = script && script.length ? script.shift() : { ok: true };
                if (r === 'throw') { throw new Error('offline'); }
                if (r && r.ok) { srv.apply(opts.body); }
                return r;
            }
            return {};
        },
        onSessionEnded() {},
    });
    b._els = {};
    b.index = [];
    b.setlists = [LIST, CUE_LIST];
    return { b, sent, srv };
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
// 9. M1 (round 2): a reload or a second leader device only SHOWS where the service is; it never takes the place or sends
const mkResume = (cur, slow) => {
    const sent = [];
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null, runEnabled: true,
        apiCall: async (a, o) => {
            if (a === 'service_code_current') { if (slow) { await slow; } return { ok: true, code: 'ABCD23', current: cur }; }
            if (a === 'user_setlists') { return { setlists: [LIST, CUE_LIST] }; }
            if (a === 'song_detail') { const id = decodeURIComponent(String(o.query).replace('&id=', '')); return { song: { id, title: id, components: [{ type: 'verse', number: 1, lines: ['x'] }] } }; }
            if (a === 'service_broadcast') { sent.push(JSON.parse(JSON.stringify(o.body))); }
            return { ok: true };
        },
        onSessionEnded() {},
    });
    b._els = { serviceNow: { textContent: '', hidden: true } };
    return { b, sent };
};
{
    const cur = { songId: 'CP-2', componentIndex: 1, run: { position: 2, total: 4, currentKind: 'song', currentLabel: '' } };
    const r = mkResume(cur);
    await r.b.init();
    ok(r.b._serviceNow === 'CP-2' && /Now on the service: CP-2/.test(r.b._els.serviceNow.textContent), 'the service place is shown as text');
    ok(r.b.currentSong === null && r.b.place === -1 && r.b._lastKey === '' && r.b._selTok === 0 && r.b._lastSongId === null, 'reading never sets the song, place, key or pick counter');
    ok(r.sent.length === 0, 'reading sends nothing');
    // reload, then choose the list: nothing is sent, and the place is not guessed
    r.b.chooseSetList('5');
    ok(r.sent.length === 0 && r.b.place === -1, 'reload then choose a list sends nothing and takes no place');
    r.b.setShowOrder(false); await new Promise((x) => setImmediate(x));
    ok(r.sent.length === 0, 'toggling Show the order on a fresh device sends nothing');
    await r.b.stepSong('next');
    ok(r.sent.length === 1 && r.sent[0].state.run.position === 1, 'the leader pressing Next then starts from the top');
    ok(r.b._els.serviceNow.hidden === true, 'the read-only line goes away once this device has sent');
}
// 9a. second device: choosing a list never resends an old song
{
    const r = mkResume({ songId: 'CP-2', componentIndex: 0, run: { position: 2, total: 4, currentKind: 'song', currentLabel: '' } });
    await r.b.init(); r.b.chooseSetList('5'); r.b.chooseSetList('6'); r.b.chooseSetList('');
    await new Promise((x) => setImmediate(x));
    ok(r.sent.length === 0, 'a second device choosing, switching and dropping lists sends nothing');
}
// 9b. a real pick made while the (slow) read is still in flight is never dropped, and is not skipped as unchanged
{
    let release; const gate = new Promise((x) => { release = x; });
    const r = mkResume({ songId: 'CP-1', componentIndex: 0, run: null }, gate);
    const initP = r.b.init();
    await new Promise((x) => setImmediate(x));
    await r.b.selectSong('CP-1');
    ok(r.sent.length === 1 && r.sent[0].songId === 'CP-1', 'a pick during a slow read is sent');
    release(); await initP;
    ok(r.b.currentSong && r.b.currentSong.id === 'CP-1' && r.sent.length === 1, 'the late read changes nothing');
    ok(r.b._els.serviceNow.hidden === true, 'and the line stays hidden');
    // another leader moved the service to CP-2 meanwhile; this device then really picks CP-1 again: it IS sent
    await r.b.selectSong('CP-3'); await r.b.selectSong('CP-1');
    ok(r.sent.length === 3 && r.sent[2].songId === 'CP-1', 'a real pick after another leader move is sent, not skipped as unchanged');
}
// 9c. a stored step card is shown by its label only
{
    const r = mkResume({ songId: null, componentIndex: null, run: { position: 1, total: 3, currentKind: 'cue', currentLabel: 'Prayer' } });
    await r.b.init(); r.b.chooseSetList('6');
    ok(r.b._els.serviceNow.textContent === 'Now on the service: Prayer' && r.b.place === -1 && r.sent.length === 0, 'a step card is shown as text and never taken as the place');
}
// 9d. M2 variant: on a step card, switching directly to a different list clears the screens
{
    const h = make();
    h.b.chooseSetList('6');
    await h.b.stepSong('next');
    ok(last(h).state.run.current.kind === 'cue', 'on the step card');
    const n = h.sent.length;
    h.b.chooseSetList('5');
    await new Promise((x) => setImmediate(x));
    ok(h.sent.length === n + 1 && last(h).songId === null && !last(h).state, 'switching list from a step card sends a clear, so the screens drop the step');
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
// 14. review round 3 (S3): two leader devices on ONE pretend service. A state-only change on a device the service has moved
//     away from sends NOTHING, and the other device's place stays.
{
    const srv = createPretendService();
    const A = make(null, srv); const B = make(null, srv);
    // A sends Prayer; B then moves to song 4 (from its own list); A picks a list => nothing sent, B's song stays
    A.b.chooseSetList('6'); await A.b.stepSong('next');
    ok(srv.current.run && srv.current.run.currentKind === 'cue', 'A: the service is on Prayer');
    B.b.chooseSetList('5');
    await B.b.goToSlot(3);
    ok(srv.current.songId === 'CP-3' && srv.current.run.position === 4, 'B: the service moved to song 4');
    const aSent = A.sent.length; const bSent = B.sent.length;
    await A.b.chooseSetList('5');
    ok(A.sent.length === aSent && B.sent.length === bSent, 'A picking a list sends nothing');
    ok(srv.current.songId === 'CP-3' && srv.current.run.position === 4, "and B's song stays on the service");
    // A sent song 1, B moved to song 3, A toggles the order / chooses a list => nothing sent
    const srv2 = createPretendService();
    const A2 = make(null, srv2); const B2 = make(null, srv2);
    A2.b.chooseSetList('5'); await A2.b.stepSong('next');                     // A: song 1
    B2.b.chooseSetList('5'); await B2.b.goToSlot(2);                           // B: slot 3 (song One again)
    const a2 = A2.sent.length;
    await A2.b.setShowOrder(false);
    ok(A2.sent.length === a2, 'A toggling "Show the order" sends nothing once B has moved the service');
    ok(A2.b.showOrder === true, "and A's switch goes back to where it was (what was sent has not changed)");
    await A2.b.setRound({ step: 1 });
    ok(A2.sent.length === a2 && A2.b._round === null, 'a round step from the moved-away device is not sent either');
    await A2.b.chooseSetList('6');
    ok(A2.sent.length === a2, 'A choosing another list sends nothing');
    ok(srv2.current.run.position === 3, "B's place is untouched");
    // while the service is still on what A sent, the same changes DO go out
    const srv3 = createPretendService(); const A3 = make(null, srv3);
    A3.b.chooseSetList('5'); await A3.b.stepSong('next');
    const a3 = A3.sent.length;
    await A3.b.setShowOrder(false);
    ok(A3.sent.length === a3 + 1 && A3.sent[a3].state.run.showOrder === false, 'when the service is still on A\'s song, the toggle is sent');
    // a read that fails sends nothing and says so
    const srv4 = createPretendService(); const A4 = make(null, srv4);
    A4.b.chooseSetList('5'); await A4.b.stepSong('next');
    const a4 = A4.sent.length;
    const a4Sends = [];   // the stub RECORDS every send, so "nothing is sent" can really fail (review fix 7)
    A4.b.apiCall = async (a, o) => { if (a === 'service_code_current') { throw new Error('offline'); } if (a === 'service_broadcast') { a4Sends.push(o.body); } return { ok: true }; };
    await A4.b.setShowOrder(false);
    ok(A4.sent.length === a4 && a4Sends.length === 0, 'if the service cannot be read, nothing is sent');
    // the read-only line follows the service
    const srv5 = createPretendService(); const A5 = make(null, srv5);
    A5.b._els = { serviceNow: { textContent: '', hidden: true } };
    A5.b.index = [{ id: 'CP-3', title: 'Three' }];
    srv5.current = { songId: 'CP-3', componentIndex: 0, run: { position: 4, total: 4, currentKind: 'song', currentLabel: '' } };
    await A5.b._readResume();
    ok(A5.b._els.serviceNow.hidden === false && /Now on the service: Three/.test(A5.b._els.serviceNow.textContent), 'the line shows where the service is, refreshed on a read');
    srv5.current = { songId: null, componentIndex: null, run: null };
    await A5.b._readResume();
    ok(A5.b._els.serviceNow.hidden === true, 'and goes away when the service is empty');
    // choosing a list drops any slow answer for an earlier pick
    const t0 = A5.b._selTok; A5.b.chooseSetList('5'); ok(A5.b._selTok === t0 + 1, 'choosing a list ignores a song answer still loading');
    // a clear is guarded too
    const srv6 = createPretendService(); const A6 = make(null, srv6); const B6 = make(null, srv6);
    A6.b.chooseSetList('6'); await A6.b.stepSong('next');
    B6.b.chooseSetList('5'); await B6.b.goToSlot(1);
    const a6 = A6.sent.length;
    await A6.b.chooseSetList('');
    ok(A6.sent.length === a6 && srv6.current.songId === 'CP-2', 'dropping the list on a moved-away device does not clear the service');
}
// 15. review S1: a state-only change whose send FAILED must not be sent later if the service has moved on meanwhile
{
    // A on song 1, "Show the order" fails to send, B moves to song 4, A's retry must NOT send
    const srv = createPretendService();
    const A = make([{ ok: true }, 'throw'], srv); const B = make(null, srv);
    A.b._els = { runShowOrder: { checked: false } };
    A.b.chooseSetList('5'); await A.b.stepSong('next');
    await A.b.setShowOrder(false);                     // POST throws: queued for a retry
    ok(A.b._pending && A.b._pending.stateOnly === true, 'the failed state-only change is marked state-only');
    B.b.chooseSetList('5'); await B.b.goToSlot(3);
    const before = JSON.stringify(srv.current); const aSent = A.sent.length;
    await A.b._flush();
    ok(A.sent.length === aSent && JSON.stringify(srv.current) === before, "A's late retry sends nothing once B has moved the service");
    ok(A.b._pending === null, 'and the dropped change is not kept');
    ok(A.b.showOrder === true && A.b._els.runShowOrder.checked === true, 'and the switch goes back to what is really on the service');
    // positive control: nobody moved, so the retry DOES go out
    const srvP = createPretendService();
    const P = make([{ ok: true }, 'throw'], srvP);
    P.b.chooseSetList('5'); await P.b.stepSong('next');
    await P.b.setShowOrder(false);
    const pSent = P.sent.length;
    await P.b._flush();
    ok(P.sent.length === pSent + 1 && last(P).state.run.showOrder === false, 'with the service still on A, the retry is sent');
    // the service cannot be read at retry time: nothing is sent, the change waits for another try
    const srvU = createPretendService();
    const U = make([{ ok: true }, 'throw'], srvU);
    U.b.chooseSetList('5'); await U.b.stepSong('next');
    await U.b.setShowOrder(false);
    const uSent = U.sent.length;
    const realCall = U.b.apiCall;
    U.b.apiCall = async (a, o) => { if (a === 'service_code_current') { throw new Error('offline'); } return realCall(a, o); };
    await U.b._flush();
    ok(U.sent.length === uSent && U.b._pending, 'an unreadable service at retry time sends nothing and keeps the change waiting');
}
{
    // A on Prayer drops the list (a clear is queued), the POST fails, B moves, the retry must NOT blank the service
    const srv = createPretendService();
    const A = make([{ ok: true }, 'throw'], srv); const B = make(null, srv);
    A.b.chooseSetList('6'); await A.b.stepSong('next');
    await A.b.chooseSetList('');
    ok(A.b._pending && A.b._pending.clear === true && A.b._pending.stateOnly === true, 'the failed clear is queued and marked state-only');
    B.b.chooseSetList('5'); await B.b.goToSlot(3);
    const aSent = A.sent.length;
    await A.b._flush();
    ok(A.sent.length === aSent && srv.current.songId === 'CP-3', "A's late clear does not blank the service B moved");
}
// 16. review (3): a service that has ended closes the console, it does not say "Could not check"
{
    const srv = createPretendService();
    const A = make(null, srv);
    A.b.chooseSetList('5'); await A.b.stepSong('next');
    let ended = 0; const statuses = [];
    A.b.onSessionEnded = () => { ended++; };
    A.b._setStatus = (t) => { statuses.push(t); };
    const realCall = A.b.apiCall;
    A.b.apiCall = async (a, o) => { if (a === 'service_code_current') { return { ok: false, reason: 'session_ended' }; } return realCall(a, o); };
    const n = A.sent.length;
    await A.b.setShowOrder(false);
    ok(ended === 1, 'an ended service closes the console');
    ok(!statuses.some((t) => /Could not check/.test(t)), 'and does not say it could not check where the service is');
    ok(A.sent.length === n, 'and sends nothing');
}
// 17. review (4): a slow read must not put an old round back or show a false "moved on" note after a newer song pick
{
    const srv = createPretendService();
    const A = make(null, srv);
    const notes = []; A.b._setRunNote = (t) => { if (t) { notes.push(t); } };
    A.b.chooseSetList('5'); await A.b.stepSong('next');
    const realCall = A.b.apiCall;
    let release; const gate = new Promise((r) => { release = r; });
    A.b.apiCall = async (a, o) => {
        if (a === 'service_code_current' && !A.b._gateOff) { const snap = srv.read(); A.b._gateOff = true; await gate; return snap; }
        return realCall(a, o);
    };
    A.b._round = { step: 0, of: 2 };                    // an earlier round, so a wrong roll-back would be visible
    const slow = A.b.setRound({ step: 1, of: 2 });     // waits on the slow read
    await A.b.selectSong('CP-2');                       // a newer pick goes out meanwhile
    release(); await slow;
    ok(notes.length === 0, 'no false "moved on" note after a newer pick');
    ok(A.b._round === null, "the newer song's (empty) round is not overwritten by the old one");
    ok(last(A).songId === 'CP-2' && !(last(A).state && last(A).state.round), 'the old round step is not sent after the new song');
}
{
    // the same for "Show the order": a newer pick during the slow read keeps the switch where the leader put it
    const srv = createPretendService();
    const A = make(null, srv);
    A.b._els = { runShowOrder: { checked: false } };
    A.b.chooseSetList('5'); await A.b.stepSong('next');
    const realCall = A.b.apiCall;
    let release; const gate = new Promise((r) => { release = r; });
    A.b.apiCall = async (a, o) => {
        if (a === 'service_code_current' && !A.b._gateOff) { const snap = srv.read(); A.b._gateOff = true; await gate; return snap; }
        return realCall(a, o);
    };
    const slow = A.b.setShowOrder(false);
    await A.b.selectSong('CP-2');
    release(); await slow;
    ok(A.b.showOrder === false && A.b._els.runShowOrder.checked === false, 'a newer pick keeps the leader\'s switch choice (no roll-back to an old value)');
}
{ const h = make(); h.b.chooseSetList('5'); ok(/Tap the song you are on/.test(h.b.runLine()), 'with no place yet the leader is told to tap the song they are on'); }
console.log(failed ? failed + ' FAILED' : 'service broadcast run: all passed');
process.exit(failed ? 1 : 0);
