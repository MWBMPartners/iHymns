/**
 * A browser can still hold an import job saved by the old editor, whose saved
 * status address no longer answers (#1601). The progress widget must ask the
 * new address instead, and must stop, not retry for ever, when told the thing
 * is not there.
 *
 *     node tests/test-import-old-job.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const ROOT = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
const src = fs.readFileSync(path.join(ROOT, 'js/modules/bulk-import-progress.js'), 'utf8');
const from = src.indexOf('function pollOnce()');
const code = src.slice(from, src.indexOf('\n}\n', from) + 3);

async function poll(job, response) {
    const asked = [];
    const seen = { retries: 0, cleared: 0 };
    const box = {
        activeJob: job, isPollingNow: false, pollTimer: null,
        POLL_BACKOFF_MS: 5000, POLL_INTERVAL_MS: 1500,
        apiFetch: (url) => { asked.push(url); return Promise.resolve(response); },
        setTimeout: () => { seen.retries++; return 1; },
        stopAndRemove() {}, clearActiveJob() { seen.cleared++; }, render() {},
    };
    vm.createContext(box);
    vm.runInContext(code, box);
    box.pollOnce();
    await new Promise((r) => setImmediate(r));
    return { url: asked[0], ...seen };
}

const running = { ok: true, status: 200, json: async () => ({ ok: true, job: { status: 'running' } }) };
const notJson = (status) => ({ ok: false, status, json: async () => { throw new SyntaxError('HTML'); } });
const NEW = '/manage/editor/api2?action=import_zip_status&job_id=7';

const old = await poll({ jobId: 7, pollUrl: '/manage/editor/api?action=bulk_import_status&job_id=7' }, running);
assert.equal(old.url, NEW, 'a job saved by the old editor is asked for at the new address');
assert.equal((await poll({ jobId: 7 }, running)).url, NEW, 'so is a job with no saved address');
assert.equal((await poll({ jobId: 7, pollUrl: 'https://elsewhere.example/x' }, running)).url, NEW);
assert.equal((await poll({ jobId: 7, pollUrl: NEW + '&x=1' }, running)).url, NEW + '&x=1');

for (const status of [404, 410]) {
    const gone = await poll({ jobId: 7 }, notJson(status));
    assert.deepEqual([gone.cleared, gone.retries], [1, 0], `a ${status} answer ends the polling`);
}
const busy = await poll({ jobId: 7 }, notJson(503));
assert.deepEqual([busy.cleared, busy.retries], [0, 1], 'a passing fault is tried again');

assert.ok(!src.includes('loadSongsFromURL'), 'the old editor reload hook is gone');
console.log('✓ an old saved import job is followed, or dropped');
