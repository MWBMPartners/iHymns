/**
 * iHymns — a failed change must not close the leader's controls (#2423, R5/R6/R7)
 *
 * ELI5: plays the leader's "change song" against a pretend server that says 403, 429, 503, goes offline,
 * or says the service has ended. Only the last one may close the controls. The others keep them open, say
 * so, and (when it can help) send the newest change again.
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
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
