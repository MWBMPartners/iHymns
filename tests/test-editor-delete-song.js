/**
 * The song editor's delete (editor2.php): a delete the server accepts is not
 * reported as failed, and one it refuses keeps the song on screen.
 *
 * Runs the REAL Delete button handler, cut out of the page, with the server
 * answering yes, and no.
 *
 *     node tests/test-editor-delete-song.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const page = fs.readFileSync(path.join(__dirname, '..', 'appWeb', 'public_html', 'manage', 'editor', 'editor2.php'), 'utf8');
const head = "byId('v2-delete-btn').addEventListener('click', async () => {";
const at = page.indexOf(head);
assert.ok(at >= 0, 'the delete handler is in editor2.php');
const source = 'run = async () => {' + page.slice(at + head.length, page.indexOf('\n        });', at)) + '\n};';

async function run(deleteSong) {
    const seen = { toasts: [], removed: [], loaded: [] };
    const box = {
        currentSongId: 'ZZ-0001', currentDraft: null, loadSeq: 0,
        store: { get: () => ({ Title: 'Invented Title' }) },
        confirmDialog: async () => true,
        editorApi: { deleteSong },
        toast: (text, kind) => seen.toasts.push([text, kind]),
        status() {}, dropDraft() {}, teardownTabs() {},
        sidebar: { removeSong: (id) => seen.removed.push(id), getFirstId: () => 'ZZ-0002' },
        loadSong: (id) => seen.loaded.push(id),
        byId: () => null,
    };
    vm.createContext(box);
    vm.runInContext(source, box);
    await box.run();
    return seen;
}

const yes = await run(async () => ({ ok: true }));
assert.deepEqual(yes.toasts, [], 'a delete the server accepted raises no warning');
assert.deepEqual(yes.removed, ['ZZ-0001']);
assert.deepEqual(yes.loaded, ['ZZ-0002']);

const no = await run(async () => { throw new Error('refused'); });
assert.deepEqual(no.toasts, [['Delete failed: refused', 'danger']]);
assert.deepEqual(no.removed, [], 'the song stays in the list');
console.log('✓ delete says what happened');
