/**
 * iHymns — a failed change must not close the leader's controls (#2423, R5/R6/R7)
 *
 * ELI5: plays the leader's "change song" against a pretend server that says 403, 429, 503, goes offline,
 * or says the service has ended. Only the last one may close the controls. The others keep them open, say
 * so, and (when it can help) send the newest change again.
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createPretendService } from './lib/pretend-service.js';
const root = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let failed = 0;
const ok = (c, m) => { if (!c) { failed++; console.log('FAIL: ' + m); } };

// Minimal browser stand-ins; the module only touches window for the "online" hook and document when rendering.
const timers = [];
globalThis.window = { addEventListener() {}, removeEventListener() {} };
globalThis.document = { createElement() { return { style: {}, setAttribute() {}, appendChild() {}, addEventListener() {}, classList: { add() {}, toggle() {} } }; } };
const realSetTimeout = globalThis.setTimeout;
globalThis.setTimeout = (fn, ms) => { timers.push({ fn, ms }); return timers.length; };
globalThis.clearTimeout = (id) => { if (timers[id - 1]) { timers[id - 1].cancelled = true; } };

const { ServiceBroadcaster } = await import(pathToFileURL(path.join(root, 'js', 'modules', 'service-broadcast.js')).href);

function make(script) {
    const sent = []; let ended = 0; const statuses = [];
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null,
        apiCall: async (action, opts) => { sent.push(opts.body.songId + '|' + opts.body.componentIndex); const r = script.shift(); if (r === 'throw') { throw new Error('offline'); } return r; },
        onSessionEnded: () => { ended++; },
    });
    b._els = { status: { set textContent(v) { statuses.push(v); }, get textContent() { return ''; }, hidden: true } };
    return { b, sent, get ended() { return ended; }, statuses };
}
const pending = () => timers.filter((t) => !t.cancelled && !t.ran);
async function runTimers() { for (const t of pending()) { t.ran = true; await t.fn(); } }

// 1. ended: only the reason word closes the controls
{ const h = make([{ ok: false, reason: 'session_ended', error: 'x' }]); await h.b.broadcast('CP-1', 0); ok(h.ended === 1, 'session_ended closes the controls'); }
// 2. a plain error sentence with no reason word must NOT close them (this was the old behaviour)
{ const h = make([{ error: 'Something went wrong' }]); await h.b.broadcast('CP-1', 0); ok(h.ended === 0, 'an error sentence alone does not close the controls'); ok(pending().length >= 1, 'it plans a retry'); }
// 3. 403 not_authorised: stays open, says so, no retry
{ timers.length = 0; const h = make([{ ok: false, reason: 'not_authorised', error: 'x' }]); await h.b.broadcast('CP-1', 0);
  ok(h.ended === 0 && pending().length === 0 && h.statuses.some((s) => /cannot control/.test(s)), '403 keeps controls, explains, no retry'); }
// 4. offline then back: retries and succeeds, status clears
{ timers.length = 0; const h = make(['throw', { ok: true }]); await h.b.broadcast('CP-1', 0);
  ok(h.ended === 0 && pending().length === 1 && h.statuses.some((s) => /Trying again/.test(s)), 'offline: stays open and plans a retry');
  await runTimers(); ok(h.sent.length === 2 && h.b._pending === null && h.statuses[h.statuses.length - 1] === '', 'retry succeeds and clears the message'); }
// 5. newest change only: A fails, B arrives, the retry sends B (not A then B)
{ timers.length = 0; const h = make([{ ok: false, reason: 'rate_limited' }, { ok: true }]); await h.b.broadcast('CP-1', 0); await h.b.broadcast('CP-2', 0);
  ok(h.sent.join(',') === 'CP-1|0,CP-2|0' && h.b._pending === null, 'a newer change replaces the waiting one'); }
// 6. a retry that finds the service ended closes the controls once
{ timers.length = 0; const h = make([{ ok: false, reason: 'rate_limited' }, { ok: false, reason: 'session_ended' }]); await h.b.broadcast('CP-1', 0); await runTimers();
  ok(h.ended === 1, 'a retry that learns the service ended closes the controls'); }
// 7. 429 / 503 with an empty body retry
{ timers.length = 0; const h = make([{}]); await h.b.broadcast('CP-1', 0); ok(h.ended === 0 && pending().length === 1, 'an empty answer (busy server) retries'); }

// 8. two leaders (#2436): the server refuses a state-only change based on an out-of-date state number
const SET = { id: '5', name: 'S', songs: [{ id: 'CP-1', title: 'One' }, { id: 'CP-2', title: 'Two' }] };
function leader(srv, opts) {
    opts = opts || {};
    const sent = []; const notes = []; const statuses = [];
    const h = { sent, notes, statuses, before: null, lose: false };
    const b = new ServiceBroadcaster({
        sessionId: 7, mount: null, runEnabled: opts.runEnabled !== false,
        apiCall: async (action, o) => {
            if (action === 'song_detail') { const id = decodeURIComponent(String(o.query).replace('&id=', '')); return { song: { id, title: id, components: [{ type: 'verse', number: 1, lines: ['x'] }, { type: 'verse', number: 2, lines: ['y'] }] } }; }
            if (action === 'service_code_current') { return srv.read(); }
            if (action === 'service_broadcast') {
                if (h.before) { const f = h.before; h.before = null; await f(); }
                sent.push(JSON.parse(JSON.stringify(o.body)));
                const r = srv.broadcast(o.body);
                if (h.lose) { h.lose = false; throw new Error('answer lost'); }
                return r;
            }
            return {};
        },
        onSessionEnded() {},
    });
    b._els = { status: { set textContent(v) { statuses.push(v); }, get textContent() { return ''; }, hidden: true },
        runNote: { set textContent(v) { notes.push(v); }, get textContent() { return notes[notes.length - 1] || ''; }, hidden: true } };
    b.index = []; b.setlists = [SET];
    h.b = b;
    return h;
}
const movedNote = (h) => h.notes.some((n) => /moved on/.test(n));
// 8a. another leader moves between this device's read and its send: dropped, explained, undone, not retried
{
    timers.length = 0;
    const srv = createPretendService(); const A = leader(srv); const B = leader(srv);
    await A.b.chooseSetList('5');
    await A.b.selectSong('CP-1');
    ok(!('expectedRevision' in A.sent[0]), 'a new song never sends the number');
    A.before = () => B.b.selectSong('CP-2');
    await A.b.setShowOrder(false);
    ok(A.sent.length === 2 && A.sent[1].expectedRevision === 1, 'a state-only change sends the number from the last read');
    ok(srv.current.songId === 'CP-2', 'the other leader\'s song stays on the screens');
    ok(pending().length === 0 && A.b._pending === null, 'state_moved is dropped, never retried');
    ok(movedNote(A), 'and the leader is told the service moved');
    ok(A.b.showOrder === true, 'and the switch is put back');
    await A.b._readResume();   // the 15-second look at the service shows the other leader's picture
    ok(A.b._revision === 1, "another leader's picture does not move this device's number on");
    // 8b. after that, choosing the SAME song again is sent (it is a deliberate pick) and wins, with no number
    await A.b.selectSong('CP-1');
    ok(A.sent.length === 3 && !('expectedRevision' in A.sent[2]) && srv.current.songId === 'CP-1', 'the same song picked again is sent and wins');
    await A.b.setRound({ step: 1, of: 2 });
    ok(A.sent[3].expectedRevision === srv.current.revision - 1 && srv.current.songId === 'CP-1', 'the number from a successful send is kept');
    A.b.nextSection(); await new Promise((r) => realSetTimeout(r, 5));
    ok(!('expectedRevision' in A.sent[4]), 'a new section never sends the number');
}
// 8c. the answer is lost (the server did apply it): the retry reads again and sends the fresh number
{
    timers.length = 0;
    const srv = createPretendService(); const A = leader(srv);
    await A.b.selectSong('CP-1');
    A.lose = true;
    await A.b.setRound({ step: 1, of: 2 });
    ok(pending().length === 1 && srv.current.revision === 2, 'answer lost: a retry is planned');
    await runTimers();
    ok(A.sent.length === 3 && A.sent[2].expectedRevision === 2 && A.b._pending === null && !movedNote(A), 'the retry uses the number from its fresh read and succeeds');
}
// 8c2. a state change queued behind this device's own send goes out with the number that send came back with
{
    timers.length = 0;
    const srv = createPretendService(); const A = leader(srv);
    await A.b.selectSong('CP-1');
    A.before = () => A.b.setRound({ step: 1, of: 2 });   // pressed while the next song is still on its way
    await A.b.selectSong('CP-2');
    ok(A.sent.length === 3 && A.sent[2].expectedRevision === 2 && srv.current.revision === 3 && !movedNote(A), 'this device never refuses itself');
}
// 8d. without the set-list extras nothing can be read back, so no number is sent (as before)
{
    timers.length = 0;
    const srv = createPretendService(); const A = leader(srv, { runEnabled: false });
    await A.b.selectSong('CP-1');
    await A.b.setRound({ step: 1, of: 2 });
    ok(A.sent.length === 2 && !('expectedRevision' in A.sent[1]), 'extras off: a round step carries no number');
}

globalThis.setTimeout = realSetTimeout;
// The end-time line the leader sees (pure function): plain words, warns in the last five minutes, says when over.
{
    const { endLine } = await import(pathToFileURL(path.join(root, 'js', 'modules', 'service-end-bar.js')).href);
    const now = Date.now();
    const far = endLine(new Date(now + 3600e3).toISOString(), now);
    ok(/^Planned to end at \d{4}-\d{2}-\d{2} \d{2}:\d{2} /.test(far.text) && far.warn === false, 'end line far from the end: plain, no warning');
    const soon = endLine(new Date(now + 120e3).toISOString(), now);
    ok(/Ending in about 2 minutes/.test(soon.text) && soon.warn === true, 'end line in the last five minutes warns');
    ok(endLine(new Date(now - 1000).toISOString(), now).text === 'This service has ended.', 'end line after the end says ended');
    ok(endLine('', now).text === '', 'no end known shows nothing');
}
console.log(failed === 0 ? 'service broadcast failures: all passed' : `service broadcast failures: ${failed} failed`);
process.exit(failed === 0 ? 0 : 1);
