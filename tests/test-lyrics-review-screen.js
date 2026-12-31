/**
 * tests/test-lyrics-review-screen.js — answering a proposed correction, in a pretend browser
 * (#1766 step 5b)
 *
 * ELI5: the real script against the real page's markup with a pretend server. Nothing is
 * answered until a button is pressed, and details are only given up after a yes to the list of
 * exactly what would be lost.
 *
 * Mutation-proven: send confirmDrop on the first press; send it without asking.
 *
 *   node tests/test-lyrics-review-screen.js
 */
import { JSDOM } from 'jsdom';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const WEB = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

const page = fs.readFileSync(path.join(WEB, 'manage', 'lyrics-review.php'), 'utf8');
const container = page.slice(page.indexOf('<div class="container-admin py-4" id="lyrics-review"'), page.indexOf('<script type="module"'))
    .replace(/<\?(php|=)[\s\S]*?\?>/g, '');

const EVIL = '<img src=x onerror=alert(1)>';
let sent = [];
let answers = [];
const entry = () => ({
    queueId: 3, songId: 'INV-0012', songTitle: EVIL, decision: null, note: null, sentBy: { id: 4, name: 'Curator' },
    sentAt: '2026-12-31 10:00:00', mayApprove: true, reason: null, otherApprovers: null, proposalSha: 'abc',
    current: [{ id: 1, type: 'verse', number: 1, lines: ['old words'] }], proposed: [{ id: 1, type: 'verse', number: 1, lines: [EVIL] }],
    songChanged: false, sourceClosed: null, pdConfirmed: false,
});
const reply = (status, data) => ({ status, ok: status < 400, json: async () => data, headers: { get: () => null } });
const fakeFetch = async (input, init = {}) => {
    const url = new URL(String(input), 'http://site.test');
    const action = url.searchParams.get('action');
    sent.push({ action, body: init.body ? JSON.parse(init.body) : null, headers: new Headers(init.headers || {}) });
    if (action === 'admin_lyrics_queue') return reply(200, { entries: [{ ...entry(), mayApprove: false, reason: 'own_correction', otherApprovers: 2 }] });
    if (action === 'admin_lyrics_queue_entry') return reply(200, entry());
    return answers.shift() || reply(200, { decision: 'approved', newSectionsNotInRunningOrder: 1, pdConfirmed: true });
};

let run = 0;
let asked = [];
let answerYes = true;
const settle = async () => { for (let i = 0; i < 60; i++) await new Promise((r) => setImmediate(r)); };
async function open(id) {
    const dom = new JSDOM('<!DOCTYPE html><body>' + container.replace('data-entry=""', `data-entry="${id}"`) + '</body>',
        { url: 'http://site.test/manage/lyrics-review' });
    const w = dom.window;
    for (const name of ['window', 'document', 'Node', 'Element', 'HTMLElement', 'Event', 'localStorage', 'MutationObserver', 'CustomEvent']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? w : w[name], configurable: true, writable: true });
    }
    globalThis.requestAnimationFrame = (f) => setImmediate(f);
    w.fetch = globalThis.fetch = fakeFetch;
    /* The shared dialog asks through this when Bootstrap is not there. */
    w.confirm = (text) => { asked.push(text); return answerYes; };
    sent = []; asked = [];
    await import('../appWeb/public_html/js/modules/lyrics-review.js?run=' + (++run));
    await settle();
    return w.document;
}
const button = (doc, label) => [...doc.querySelectorAll('button')].find((b) => b.textContent === label);
const press = async (node) => { node.click(); await settle(); };
const writes = () => sent.filter((c) => c.body).map((c) => c.body);

let doc = await open(0);
eq('the list says whether I may approve', /another administrator must approve it. 2 other administrators can/.test(doc.querySelector('#lr-body').textContent), true);
eq('the entry is linked', doc.querySelector('#lr-body a').getAttribute('href'), '/manage/lyrics-review?entry=3');

doc = await open(3);
eq('nothing is answered by opening', writes(), []);
eq('the words are shown as text, with a word marking the change',
    [doc.querySelectorAll('img').length, [...doc.querySelectorAll('tbody td')].map((c) => c.textContent)], [0, ['old words', EVIL, 'Changed']]);
await press(button(doc, 'Turn down'));
eq('turning down needs a note', writes(), []);

const drop = () => reply(409, { reason: 'would_drop_details', wouldDrop: { chords: 2 } });
answers = [drop()];
answerYes = false;
await press(button(doc, 'Approve'));
eq('the list of what would go is asked about', [asked.length, /Chords: 2/.test(asked[0])], [1, true]);
eq('a no sends nothing more, and the first press never claims a yes', writes().map((b) => 'confirmDrop' in b), [false]);
answers = [drop()];
answerYes = true;
sent = [];
await press(button(doc, 'Approve'));
eq('a yes sends it again with the yes', writes().map((b) => [b.decision, b.confirmDrop, b.proposalSha, b.queueId]),
    [['approved', undefined, 'abc', 3], ['approved', true, 'abc', 3]]);
eq('what to check afterwards is said', [...doc.querySelectorAll('#lr-body a')].map((a) => a.getAttribute('href')),
    ['/manage/editor/?song=INV-0012', '/manage/editor/?song=INV-0012', '/manage/lyrics-review']);

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
