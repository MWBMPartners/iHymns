/**
 * iHymns — a new song is a DRAFT until its first Save (#2287, #2288, plan step P9)
 *
 * ELI5: "New song", the Guided wizard and the Missing-Numbers link used to make a
 * song in the database the moment they were clicked, so a song you walked away
 * from still existed. Now they open a draft that lives only on screen (and as a
 * private copy in this browser); the first Save makes the song in one go. This
 * test checks the rules that keep it that way.
 *
 * HOW (rule #34 — derived from the tree, then proven able to fail):
 *   1. NO CALLER of the old create-at-once `createSong(` anywhere under
 *      appWeb/public_html (every .js / .php file is found by walking the tree; a
 *      name like `lyricsIngest_createSong(` is a different function and is not
 *      matched, because the match needs a non-name character before `createSong`).
 *   2. api-client.js has no `createSong:` entry and does have `createSongFromDraft`
 *      posting to the `create_song_from_draft` action.
 *   3. editor2.php calls `createSongFromDraft(` in exactly ONE place (saveDraft,
 *      the first Save) and the three entry points (New modal, Guided wizard,
 *      Missing-Numbers prefill) all go through `openDraft(`.
 *   4. The sidebar can draw draft rows and keeps the fixed number column (the same
 *      `songRowLabel()` is used for them — commit df95ec46).
 *   5. draft-song.js behaves: what counts as unsaved work, the request body, and
 *      the plain words for a refused first Save (branches on status + reason).
 *
 * Mutation log (each break was made, seen red, then restored):
 *   a. add `editorApi.createSong(sb, 'x')` to editor2.php        -> check 1 "no caller of createSong(" red
 *   b. put `createSong:` back into api-client.js                  -> check 2 red
 *   c. replace `openDraft({ songbook: sb` in the New modal handler by a direct call to
 *      createSongFromDraft                                         -> check 3 red (two places / entry point)
 *   d. make draftIsDirty() always return false                    -> check 5 "typed lyrics count as unsaved" red
 *   e. make draftSaveProblem() read err.message instead of reason -> check 5 "number_taken" red
 *
 *   node tests/test-editor-draft-new-song.js
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { stripBlockComments } from './lib/strip-source.js';
import {
    makeDraft, normaliseStoredDraft, draftIsDirty, draftToRequest, draftSaveProblem,
    draftRecordKey, isDraftId, draftListTitle,
} from '../appWeb/public_html/manage/editor/v2/draft-song.js';

const here = path.dirname(fileURLToPath(import.meta.url));
const PUB = path.join(here, '..', 'appWeb', 'public_html');
const EDITOR = path.join(PUB, 'manage', 'editor');

let pass = 0, fail = 0;
const check = (label, cond, detail = '') => {
    if (cond) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error('FAIL: ' + label + (detail ? ' — ' + detail : '')); }
};
const code = (file) => stripBlockComments(fs.readFileSync(file, 'utf8')).split('\n').map((l) => l.replace(/(^|\s)\/\/.*$/, '$1')).join('\n');

function walk(dir, out = []) {
    for (const ent of fs.readdirSync(dir, { withFileTypes: true })) {
        const p = path.join(dir, ent.name);
        if (ent.isDirectory()) {
            if (['vendor', 'node_modules', '.git'].includes(ent.name)) { continue; }
            walk(p, out);
        } else if (/\.(js|mjs|php)$/.test(ent.name)) { out.push(p); }
    }
    return out;
}

/* 1. zero callers of createSong( */
const all = walk(PUB);
check('the tree walk found the editor files', all.length > 200 && all.some((f) => f.endsWith('editor2.php')), String(all.length));
const callers = [];
for (const f of all) {
    const src = code(f);
    if (/(^|[^A-Za-z0-9_$])createSong\s*\(/.test(src)) { callers.push(path.relative(PUB, f)); }
}
check('no caller of the old create-at-once createSong( anywhere under public_html', callers.length === 0, callers.join(', '));

/* 2. api-client */
const client = code(path.join(EDITOR, 'v2', 'api-client.js'));
check('api-client.js no longer has a createSong entry', !/(^|[^A-Za-z0-9_$])createSong\s*:/.test(client));
check('api-client.js has createSongFromDraft posting create_song_from_draft', /createSongFromDraft:\s*\(draft\)\s*=>\s*postJson\('create_song_from_draft',\s*draft\)/.test(client));
check('api-client.js carries the machine reason of a refusal (rule #35)', /err\.reason\s*=\s*data\.reason/.test(client));

/* 3. the shell */
const shell = code(path.join(EDITOR, 'editor2.php'));
const fromDraftCalls = shell.match(/editorApi\.createSongFromDraft\(/g) || [];
check('editor2.php calls createSongFromDraft( exactly once', fromDraftCalls.length === 1, String(fromDraftCalls.length));
const saveDraftBody = (shell.match(/async function saveDraft\(\) \{[\s\S]*?\n        \}\n/) || [''])[0];
check('…and that one call is inside saveDraft() (the first Save)', /editorApi\.createSongFromDraft\(draftToRequest\(d\)\)/.test(saveDraftBody));
const newModal = (shell.match(/byId\('v2-new-create'\)\.addEventListener[\s\S]*?\n        \}\);\n/) || [''])[0];
check('the New modal opens a draft', /openDraft\(\{ songbook: sb, title: title \}\)/.test(newModal) && !/createSongFromDraft/.test(newModal));
const prefill = (shell.match(/async function runPrefill[\s\S]*?\n        \}\n/) || [''])[0];
check('the Missing-Numbers prefill opens a draft carrying the number', /openDraft\(\{ songbook: book, number: num, title: '' \}\)/.test(prefill) && !/createSongFromDraft/.test(prefill));
check('the shell hands the wizard openDraft (not a way to create)', /openDraft:\s*\(seed\)\s*=>\s*openDraft\(seed\)/.test(shell));
const wizard = code(path.join(EDITOR, 'v2', 'new-song-wizard.js'));
check('the wizard finishes by calling ctx.openDraft( and writes nothing itself', /ctx\.openDraft\(/.test(wizard) && !/ctx\.api\.(createSong|createSongFromDraft|updateMetadata|addAltTitle|replaceComponents)\(/.test(wizard));
check('a stale tab that still has the Save pressed on a draft goes through the one save chain', /if \(currentDraft\) \{ return saveDraft\(\); \}/.test(shell));
check('auto-save never creates a song (autoSave sends only the song tabs\' content queues)', !/autoSave[\s\S]{0,400}createSongFromDraft/.test(shell.match(/function autoSave\(\) \{[\s\S]*?\n        \}\n/)?.[0] || ''));
check('the sidebar is given draft handlers and the unsaved drafts found in this browser are listed',
    /onSelectDraft:/.test(shell) && /onDeleteDraft:/.test(shell) && /listDrafts\(draftStorage/.test(shell));

/* 4. the sidebar */
const sidebar = code(path.join(EDITOR, 'v2', 'sidebar.js'));
check('the sidebar can draw and highlight draft rows', /function draftRow\(d\)/.test(sidebar) && /setDrafts\(list\)/.test(sidebar) && /setActiveDraft\(id\)/.test(sidebar));
const draftRowFn = (sidebar.match(/function draftRow\(d\) \{[\s\S]*?\n    \}\n/) || [''])[0];
check('draft rows use the same fixed number column as saved songs (songRowLabel)', /songRowLabel\(\{ number: d\.number/.test(draftRowFn));
check('a draft row says "(not saved yet)" and has a delete button with a name', /\(not saved yet\)/.test(draftRowFn) && /aria-label/.test(draftRowFn));

/* 5. the draft rules */
const d0 = makeDraft({ songbook: 'MP', number: 12 });
check('a draft gets a draft: id and a private-copy key', isDraftId(d0.id) && draftRecordKey(d0).startsWith('new:') && !draftRecordKey(d0).includes('draft:'));
check('an opened-but-untouched draft is not unsaved work', draftIsDirty(d0) === false);
check('a placeholder title alone is not unsaved work', draftIsDirty(makeDraft({ songbook: 'MP', title: 'New Song' })) === false);
check('a typed title counts as unsaved work', draftIsDirty(makeDraft({ songbook: 'MP', title: 'Amazing Grace' })) === true);
check('an alternative title counts as unsaved work', draftIsDirty(makeDraft({ songbook: 'MP', altTitles: ['x'] })) === true);
check('typed lyrics count as unsaved work', draftIsDirty(makeDraft({ songbook: 'MP', components: [{ type: 'verse', number: 1, lines: ['Amazing grace'] }] })) === true);
check('blank seeded sections alone are not unsaved work', draftIsDirty(makeDraft({ songbook: 'MP', components: [{ type: 'verse', number: 1, lines: [''] }, { type: 'chorus', number: 0, lines: [''] }] })) === false);
check('a draft with no title lists as "New Song"', draftListTitle(d0) === 'New Song');

const req = draftToRequest(makeDraft({ songbook: 'MP', number: 7, title: '  Hymn  ', altTitles: ['A', ' ', 'B'], components: [{ type: 'verse', number: 1, lines: ['l1', 'l2'] }, { type: 'chorus', number: 0, lines: [''] }] }));
check('the request body carries songbook, trimmed title, number and tidy alternative titles', req.songbook === 'MP' && req.title === 'Hymn' && req.number === 7 && JSON.stringify(req.altTitles) === '["A","B"]');
check('the request body carries sections in order with their lines and no chords', req.snapshot.components.length === 2 && req.snapshot.components[0].sortOrder === 0 && req.snapshot.components[1].sortOrder === 1 && req.snapshot.components[0].lines.join('|') === 'l1|l2' && req.snapshot.components[0].chords === null);
check('the request never carries an id (the server decides it)', !('songId' in req) && !('id' in req));
check('a draft read back from storage is accepted only if it is ours', normaliseStoredDraft(d0) !== null && normaliseStoredDraft({ v: 1, id: 'MP-000001' }) === null && normaliseStoredDraft(null) === null && normaliseStoredDraft({ v: 9, id: d0.id }) === null);

const taken = draftSaveProblem({ status: 409, reason: 'number_taken', message: 'whatever the server says' }, { number: 7, songbook: 'MP' });
check('a taken number is explained in words, names the field, and says the draft is kept', taken.field === 'number' && /Song 7 already exists in MP/.test(taken.text) && /draft is still here/.test(taken.text));
check('the words do not depend on the server sentence (status + reason only)', draftSaveProblem({ status: 409, reason: 'number_taken', message: 'zzz' }, { number: 7, songbook: 'MP' }).text === taken.text);
check('a 409 without that reason is not mistaken for a taken number', draftSaveProblem({ status: 409, reason: 'not_migrated', message: 'x' }, { number: 7, songbook: 'MP' }).field === null);
check('a 403 says permission', /permission/.test(draftSaveProblem({ status: 403, message: 'x' }, { number: null, songbook: 'MP' }).text));
check('any other failure keeps the draft and shows the message', /Could not save the new song: boom/.test(draftSaveProblem({ status: 500, message: 'boom' }, { number: null, songbook: 'MP' }).text));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail > 0 ? 1 : 0);
