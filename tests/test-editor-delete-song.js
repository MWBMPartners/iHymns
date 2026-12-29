/**
 * The old editor's delete (editor.js): a delete the server accepts says so.
 *
 * It used to read a variable that did not exist inside deleteSongConfirmed(),
 * so a song that HAD been deleted was reported as "Delete failed … The song was
 * NOT removed". Runs the real function with the server answering yes, and no.
 *
 *     node tests/test-editor-delete-song.js
 */
import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));

const editor = fs.readFileSync(path.join(__dirname, '..', 'appWeb', 'public_html', 'manage', 'editor', 'editor.js'), 'utf8');
const at = editor.indexOf('function deleteSongConfirmed(');
assert.ok(at >= 0, 'deleteSongConfirmed is in editor.js');
const source = editor.slice(at, editor.indexOf('\n}\n', at) + 3);

async function run(answer) {
    const toasts = [];
    const box = {
        toasts,
        songData: { songs: [{ id: 'ZZ-0001', title: 'Invented Title' }, { id: 'ZZ-0002', title: 'Other' }] },
        currentSongId: 'ZZ-0001',
        modifiedSongIds: new Set(),
        document: { getElementById: () => null },
        ed2EnrichApi: () => answer,
        showToast: (text, kind) => toasts.push({ text, kind }),
        rebuildSongIndex() {}, clearEditForm() {}, renderSongList() {}, updateStatusBar() {},
    };
    box.findSongById = (id) => box.songData.songs.find((s) => s.id === id);
    vm.createContext(box);
    vm.runInContext(source + '\ndeleteSongConfirmed("ZZ-0001");', box);
    await new Promise((resolve) => setImmediate(resolve));
    return box;
}

(async () => {
    const ok = await run(Promise.resolve({ ok: true }));
    assert.equal(ok.songData.songs.length, 1);
    assert.equal(ok.toasts.length, 1, JSON.stringify(ok.toasts));
    assert.equal(ok.toasts[0].kind, 'success', ok.toasts[0].text);
    assert.ok(ok.toasts[0].text.includes('"Invented Title"'), ok.toasts[0].text);
    assert.ok(!ok.toasts[0].text.includes('NOT removed'));

    const no = await run(Promise.reject(new Error('refused')));
    assert.equal(no.songData.songs.length, 2, 'nothing removed when the server says no');
    assert.equal(no.toasts[0].kind, 'danger');
    assert.ok(no.toasts[0].text.includes('refused') && no.toasts[0].text.includes('NOT removed'));
    console.log('✓ editor delete: success says success, failure says failure');
})().catch((e) => { console.error(e); process.exit(1); });
