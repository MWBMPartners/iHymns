/**
 * tests/test-linked-songs-state.js — the pure decisions of the Linked songs page (#2441 step 12b)
 *
 * ELI5: the page asks the server questions and gets back a number (the HTTP status) and a short
 * word (the reason). This checks each pair leads to the right thing on screen, that a set is
 * summed up correctly (same / all marked / differs), which details go where on a copy's card,
 * and which choices survive a reload.
 *
 * Mutation-proven: swap two reasons in readState(); treat every 409 as "changed"; count marked
 * differences as open (each makes a case below fail).
 *
 *   node tests/test-linked-songs-state.js
 */
import { readFileSync } from 'node:fs';
import {
    joinState, linkState, joinSides, joinConfirm, joinBody,
    MAX_OTHERS, readState, writeState, setSummary, cardModel, answerButtons, answerSentences,
    keepChoices, chooserIds, valueLines, knownSource, songName,
    openPlan, chosenAction, chosenChoices, choicesDirty, keepTouched, chooseForAll, sizeOf, applyBody,
    addListPage, listSummary, confirmBody, warningMessages, previewState, applyState, undoState, undoMessage, batchModel,
} from '../appWeb/public_html/js/modules/linked-songs-state.js';

let pass = 0, fail = 0;
const eq = (label, got, want) => {
    const ok = JSON.stringify(got) === JSON.stringify(want);
    if (ok) { pass++; console.log('PASS: ' + label); }
    else { fail++; console.error(`FAIL: ${label}\n  got  ${JSON.stringify(got)}\n  want ${JSON.stringify(want)}`); }
};

/* ---- reading a set ---- */
const kind = (status, reason, extra = {}) => readState(status, status === 200 ? { ok: true } : { ok: false, reason, ...extra }).kind;
eq('200 is ok', kind(200), 'ok');
eq('401 is signed out', kind(401, 'signed_out'), 'signed_out');
eq('403 forbidden', kind(403, 'forbidden'), 'forbidden');
eq('403 csrf', kind(403, 'csrf'), 'csrf');
eq('404 not found', kind(404, 'not_found'), 'not_found');
eq('409 not linked', kind(409, 'not_linked'), 'not_linked');
eq('409 database not ready', kind(409, 'not_ready'), 'not_ready');
eq('422 too many copies', kind(422, 'too_many', { members: ['A', 'B'] }), 'too_many');
eq('422 too many keeps the members', readState(422, { ok: false, reason: 'too_many', members: ['A', 'B'] }).members, ['A', 'B']);
eq('422 bad request (copy-from song not in the set)', kind(422, 'bad_request'), 'bad_request');
eq('500 server error', kind(500, 'server_error'), 'server_error');
eq('no connection', readState(0, null).kind, 'network');
eq('200 that is not JSON', readState(200, null).kind, 'server_error');
eq('the server sentence is never read', readState(409, { reason: 'not_ready', error: 'This song is not linked to any other.' }).kind, 'not_ready');

/* ---- writing an answer or a mark ---- */
const w = (status, reason) => writeState(status, status === 200 ? { ok: true } : { ok: false, reason });
eq('saved, and loads again', w(200), { kind: 'saved', reload: true });
eq('409 changed since you looked', w(409, 'changed_since_preview'), { kind: 'changed', reload: true });
eq('409 unlinked meanwhile', w(409, 'not_linked'), { kind: 'changed', reload: true });
eq('404 removed meanwhile', w(404, 'not_found'), { kind: 'changed', reload: true });
eq('422 refused', w(422, 'no_difference'), { kind: 'changed', reload: true });
eq('409 database not ready', w(409, 'not_ready'), { kind: 'not_ready', reload: false });
eq('401 stays on the page', w(401, 'signed_out'), { kind: 'signed_out', reload: false });
eq('403 forbidden', w(403, 'forbidden'), { kind: 'forbidden', reload: false });
eq('403 csrf', w(403, 'csrf'), { kind: 'csrf', reload: false });
eq('500 nothing saved', w(500, 'server_error'), { kind: 'failed', reload: false });
eq('connection lost: outcome unknown, so load and look', writeState(0, null), { kind: 'unknown', reload: true });
eq('200 that is not JSON: outcome unknown', writeState(200, null), { kind: 'unknown', reload: true });

/* ---- a set ---- */
const data = {
    sourceId: 'AA-1',
    songs: { 'AA-1': {}, 'BB-1': { unavailable: {} }, 'CC-1': { unavailable: { ccli: 'x' } } },
    fields: [{ key: 'writers', label: 'Writers' }, { key: 'tune', label: 'Tune' }, { key: 'ccli', label: 'CCLI number' }],
    differences: { 'BB-1': ['writers', 'tune'], 'CC-1': ['tune'] },
    offerable: { 'BB-1': ['writers'], 'CC-1': [] },
    accepted: { 'BB-1': {}, 'CC-1': {} },
    outOfStep: { 'BB-1': ['writers', 'tune'], 'CC-1': ['tune'] },
};
eq('a set that differs', setSummary(data), 'differs');
eq('nothing differs', setSummary({ ...data, differences: { 'BB-1': [], 'CC-1': [] }, outOfStep: { 'BB-1': [], 'CC-1': [] } }), 'same');
eq('every difference marked correct', setSummary({ ...data, outOfStep: { 'BB-1': [], 'CC-1': [] } }), 'all_marked');

const bb = cardModel({ ...data, accepted: { 'BB-1': { tune: { by: 'Jo', at: '2026-12-31 10:00:00' } }, 'CC-1': {} }, outOfStep: { 'BB-1': ['writers'], 'CC-1': ['tune'] } }, 'BB-1');
eq('open differences leave out marked ones', bb.open, ['writers']);
eq('marked differences are listed apart', bb.marked, ['tune']);
eq('matching details are the rest', bb.matching, [{ key: 'ccli', unavailable: false }]);
eq('something can be copied', bb.nothingToAdd, false);
const cc = cardModel(data, 'CC-1');
eq('differs but nothing can be copied this way', cc.nothingToAdd, true);
eq('a detail this site cannot read is flagged', cc.matching, [{ key: 'writers', unavailable: false }, { key: 'ccli', unavailable: true }]);
eq('nothing to add is not said when nothing differs', cardModel({ ...data, differences: { 'CC-1': [] }, outOfStep: { 'CC-1': [] } }, 'CC-1').nothingToAdd, false);

/* ---- answers ---- */
const pressed = (list) => list.filter((b) => b.pressed).map((b) => b.value);
eq('words: four answers', answerButtons('words', { answer: 'unknown', from: 'none' }).map((b) => b.value), ['same', 'altered', 'different', 'unknown']);
eq('music: three answers', answerButtons('music', { answer: 'same', from: 'tune' }).map((b) => b.value), ['same', 'different', 'unknown']);
eq('a person\'s answer is shown pressed', pressed(answerButtons('words', { answer: 'altered', from: 'person' })), ['altered']);
eq('a fact is not a person\'s answer, so nothing is pressed', pressed(answerButtons('words', { answer: 'same', from: 'identical' })), []);
eq('a translation is not asked about', answerButtons('words', { answer: 'translation', from: 'translation' }), []);
eq('a lapsed answer says so', answerSentences('words', { answer: 'unknown', from: 'none', lapsed: true })[1], 'The words have changed since this was answered. Please look again.');
eq('a lapsed tune answer speaks of the tune', answerSentences('music', { answer: 'unknown', from: 'none', lapsed: true })[1], 'The tune has changed since this was answered. Please look again.');

/* ---- choices kept across a reload ---- */
const plan = { 'BB-1': { writers: { offers: { add: [], replace: [] } }, tune: { offers: {} } } };
eq('choices still offered are kept and the rest listed',
    keepChoices({ 'BB-1': { writers: 'add', tune: 'replace' }, 'CC-1': { writers: 'fill' } }, plan),
    { kept: { 'BB-1': { writers: 'add' } }, dropped: [{ songId: 'BB-1', field: 'tune' }, { songId: 'CC-1', field: 'writers' }] });
eq('a choice whose action is gone is dropped', keepChoices({ 'BB-1': { writers: 'fill' } }, plan).dropped, [{ songId: 'BB-1', field: 'writers' }]);

/* ---- over 51 copies ---- */
eq('50 others at most', MAX_OTHERS, 50);
const many = Array.from({ length: 60 }, (_, i) => 'S-' + i);
eq('the song itself is always asked for, once', chooserIds('S-0', null, ['S-1', 'S-0', 'S-1']), ['S-0', 'S-1']);
eq('the copy-from song is included', chooserIds('S-0', 'S-9', ['S-1']), ['S-0', 'S-9', 'S-1']);
eq('never more than 51 songs', chooserIds('S-0', 'S-59', many).length, 51);

/* A copy-from song left in the address that is no longer in the set is not asked for. */
eq('a source in the set is kept', knownSource('s-9', ['S-0', 'S-9']), 's-9');
eq('a stale source is left out', knownSource('S-gone', ['S-0', 'S-9']), '');
eq('no source stays none', knownSource('', ['S-0']), '');
const page = readFileSync(new URL('../appWeb/public_html/js/modules/linked-songs.js', import.meta.url), 'utf8');
eq('the chooser drops a stale source before using it', /function renderChooser\(members\) \{[\s\S]{0,400}?knownSource\(state\.source, members\)/.test(page), true);

/* ---- a song with no number ---- */
eq('a numbered song', songName({ songbook: 'CC', number: 12 }), 'CC 12');
eq('no number, no zero', songName({ songbook: 'CC', number: 0 }), 'CC');
eq('null number', songName({ songbook: 'CC', number: null }), 'CC');
eq('the page uses the one name', /const songName\b/.test(page), false);
const server = readFileSync(new URL('../appWeb/public_html/includes/linked_details.php', import.meta.url), 'utf8');
eq('the server sends no number as null', /'number' => \(int\)\$[\w'\[\]]+, 'title'/.test(server), false);

/* ---- what a value looks like ---- */
eq('blank list', valueLines('writers', [], {}), ['(blank)']);
eq('people', valueLines('composers', ['A', 'B'], {}), ['A', 'B']);
eq('tune with a record', valueLines('tune', { name: 'AMAZING', id: 4 }, {}), ['AMAZING (tune record 4)']);
eq('tune typed only', valueLines('tune', { name: 'AMAZING', id: 0 }, {}), ['AMAZING']);
eq('copyright parts', valueLines('copyright', { statement: 'S', years: '1999', holders: [{ name: 'N', role: 'holder' }] }, {}), ['S', 'Years: 1999', 'N (holder)']);
eq('themes by name', valueLines('themes', [{ id: 1, name: 'Praise' }], {}), ['Praise']);
eq('alternative titles come with the copy\'s own title',
    valueLines('altTitles', [{ title: 'Other', language: 'fr' }], { title: 'Main' }), ['Title: Main', 'Other (fr)']);
eq('two tune records with one name are told apart',
    valueLines('tune', { name: 'AMAZING', id: 4 }, {})[0] !== valueLines('tune', { name: 'AMAZING', id: 5 }, {})[0], true);
eq('two places with one name are told apart',
    valueLines('originCity', { name: 'Leeds', cityId: 3 }, {})[0] !== valueLines('originCity', { name: 'Leeds', cityId: 8 }, {})[0], true);
eq('origin city', valueLines('originCity', { name: 'Leeds', cityId: 3 }, {}), ['Leeds (matched to place 3)']);
eq('year and number', [valueLines('firstPublishedYear', 1779, {}), valueLines('ccli', '', {})], [['1779'], ['(blank)']]);

/* ---- choosing what to copy (step 12c) ---- */
const offers = (o) => ({ offers: o });
const fullPlan = {
    'BB-1': { writers: offers({ add: 1, replace: 2 }), tune: offers({ fill: 3 }), ccli: offers({}) },
    'CC-1': { writers: offers({ fill: 4 }), tune: offers({ fill: 5 }) },
};
const open = openPlan({ outOfStep: { 'BB-1': ['writers', 'tune', 'ccli'], 'CC-1': ['writers'] } }, fullPlan);
eq('only open differences with something to offer get a drop-down',
    Object.fromEntries(Object.entries(open).map(([s, r]) => [s, Object.keys(r)])), { 'BB-1': ['writers', 'tune'], 'CC-1': ['writers'] });
const suggested = { 'BB-1': { tune: 'fill' }, 'CC-1': { writers: 'fill' } };
eq('a drop-down starts on the suggestion', chosenAction({}, suggested, 'BB-1', 'tune'), 'fill');
eq('or on "leave it" when there is none', chosenAction({}, suggested, 'BB-1', 'writers'), '');
eq('the person\'s "leave it" beats the suggestion', chosenAction({ 'BB-1': { tune: '' } }, suggested, 'BB-1', 'tune'), '');
eq('the choices to send', chosenChoices(open, suggested, { 'BB-1': { writers: 'add' }, 'CC-1': { writers: '' } }),
    { 'BB-1': { writers: 'add', tune: 'fill' } });
eq('changing nothing is not a change', choicesDirty(suggested, {}), false);
eq('nor is choosing what was suggested', choicesDirty(suggested, { 'BB-1': { tune: 'fill', writers: '' } }), false);
eq('choosing something else is', choicesDirty(suggested, { 'BB-1': { writers: 'add' } }), true);
eq('leaving what was suggested is', choicesDirty(suggested, { 'CC-1': { writers: '' } }), true);
eq('after a reload: kept where possible, the rest listed',
    keepTouched({ 'BB-1': { writers: 'add', tune: 'replace', ccli: '' }, 'CC-1': { writers: '' } }, open),
    { touched: { 'BB-1': { writers: 'add' }, 'CC-1': { writers: '' } }, dropped: [{ songId: 'BB-1', field: 'tune' }] });
eq('set on every copy that offers it', chooseForAll(open, 'writers', 'fill'), { 'CC-1': { writers: 'fill' } });
eq('leave one detail everywhere', chooseForAll(open, 'writers', ''), { 'BB-1': { writers: '' }, 'CC-1': { writers: '' } });
eq('leave everything', chooseForAll(open, null, ''), { 'BB-1': { writers: '', tune: '' }, 'CC-1': { writers: '' } });
eq('the size of a copy', [sizeOf({ a: { x: 'add', y: 'fill' }, b: { x: 'add' } }), sizeOf({ a: { x: 'add' } })],
    ['3 details to 2 songs', '1 detail to 1 song']);

/* ---- the preview and the copy ---- */
const preview = { ok: true, sourceId: 'AA-1', choices: { 'BB-1': { tune: 'fill' } }, fingerprints: { 'AA-1': 'a', 'BB-1': 'b' }, previewKey: 'k', plan: {}, changes: 1, warnings: [{ message: 'BB-1 is confirmed.' }] };
eq('the copy sends the preview\'s four values and nothing else', applyBody(preview),
    { sourceId: 'AA-1', choices: preview.choices, fingerprints: preview.fingerprints, previewKey: 'k' });
eq('the warning is the server\'s own', warningMessages(preview), ['BB-1 is confirmed.']);
eq('and is repeated in the box that asks', confirmBody(preview), 'BB-1 is confirmed. This copies 1 detail to 1 song.');
eq('preview replies', [previewState(200, preview), previewState(200, { ...preview, changes: 0 }), previewState(200, { ...preview, blocked: [{}] }),
    previewState(409, { reason: 'not_linked' }), previewState(404, {}), previewState(401, {}), previewState(403, { reason: 'csrf' }), previewState(500, {}), previewState(0, null)],
    ['ok', 'nothing', 'reload', 'reload', 'reload', 'signed_out', 'csrf', 'failed', 'failed']);
const a = (status, reason) => applyState(status, status === 200 ? { ok: true } : { ok: false, reason });
eq('copied', a(200).kind, 'copied');
eq('changed since the preview: load again', a(409, 'changed_since_preview'), { kind: 'changed', reload: true, keepPreview: false });
eq('not as previewed', a(409, 'not_as_previewed').kind, 'not_as_previewed');
eq('unlinked meanwhile', [a(409, 'not_linked').kind, a(404, 'not_found').kind], ['gone', 'gone']);
eq('422s', [a(422, 'nothing_chosen').kind, a(422, 'not_offered').kind, a(422, 'bad_value').kind, a(422, 'would_not_match').kind, a(422, 'too_many').kind],
    ['nothing', 'not_offered', 'stopped', 'stopped', 'refused']);
eq('the server says it failed: nothing was written, try again', a(500, 'server_error'), { kind: 'failed', reload: false, keepPreview: true });
eq('no connection: outcome unknown, look first, never send that preview again', applyState(0, null), { kind: 'unknown', reload: true, keepPreview: false });
eq('a gateway error is unknown too', [applyState(504, null).kind, applyState(200, null).kind, applyState(500, null).kind], ['unknown', 'unknown', 'unknown']);
eq('signed out keeps the preview', a(401, 'signed_out'), { kind: 'signed_out', reload: false, keepPreview: true });

/* ---- undo ---- */
eq('undo replies', [undoState(200, { ok: true }).kind, undoState(409, { reason: 'already_undone' }).kind, undoState(404, {}).kind,
    undoState(0, null).kind, undoState(500, { reason: 'server_error' }).kind, undoState(401, {}).kind],
    ['done', 'already', 'gone', 'unknown', 'failed', 'signed_out']);
eq('all put back', undoMessage({ batchStatus: 'applied', restored: { a: ['x', 'y'], b: ['x'] }, left: [] }),
    { text: 'Undone. 3 details are back as they were.', items: [], again: false });
eq('some put back, whatever the batch status says', undoMessage({ batchStatus: 'undone', undoneBy: 3, restored: { a: ['x'] }, left: [{ why: 'W1' }, { why: 'W2' }] }),
    { text: '1 detail is back as it was. 2 were left alone:', items: ['W1', 'W2'], again: true });
eq('nothing put back, whatever the batch status says', undoMessage({ batchStatus: 'undone', undoneBy: 3, restored: {}, left: [{ why: 'W' }] }),
    { text: 'Nothing was put back:', items: ['W'], again: true });
const labels = (k) => ({ tune: 'Tune', writers: 'Writers' }[k]);
eq('history: what changed, and what an undo left', batchModel({ status: 'partly_undone', songs: { 'BB-1': { tune: 'restored', writers: 'changed' } } }, labels),
    { songs: [{ songId: 'BB-1', details: ['Tune (put back)', 'Writers (left alone, changed since)'] }], canUndo: true });
eq('nothing left to undo', [batchModel({ status: 'undone', songs: { b: { tune: 'restored' } } }, labels).canUndo,
    batchModel({ status: 'partly_undone', songs: { b: { tune: 'restored', writers: 'merged' } } }, labels).canUndo,
    batchModel({ status: 'applied', songs: { b: { tune: '' } } }, labels).canUndo], [false, false, true]);

/* ---- the list (step 12d) ---- */
const rowOf = (differs, tooMany = false) => ({ differs, tooMany });
const first = addListPage({ rows: [], checked: 0, next: null }, { groups: [rowOf(['tune'])], checked: 140, next: 12 });
eq('one part of the list', [first.rows.length, first.checked, first.next], [1, 140, 12]);
const second = addListPage(first, { groups: [rowOf([], true)], checked: 10, next: null });
eq('the next part adds to it', [second.rows.length, second.checked, second.next], [2, 150, null]);
eq('it says what was checked', listSummary(first, false).text, 'Checked 140 sets of linked songs. 1 is out of step.');
eq('a set too big to check is not called out of step', listSummary(second, false).text,
    'Checked 150 sets of linked songs. 1 is out of step. 1 has too many copies to check in one go.');
eq('nothing found yet, more to check: not said to be all matching', listSummary({ rows: [], checked: 500, next: 9 }, false).text,
    'Checked 500 sets of linked songs. None are out of step.');
eq('all checked and nothing out of step', listSummary({ rows: [], checked: 3, next: null }, false),
    { text: 'All linked songs have matching details, or their differences are marked as correct.', none: true });
eq('no links at all', listSummary({ rows: [], checked: 0, next: null }, false).text, 'No songs are linked yet.');
eq('matching sets are not counted as out of step', listSummary({ rows: [rowOf([]), rowOf(['tune']), rowOf(['ccli'])], checked: 3, next: null }, true).text,
    'Checked 3 sets of linked songs. 2 are out of step.');

/* ---- joining with another set (step 13) ---- */
const reason = (r) => ({ ok: false, reason: r });
const pv = (status, data) => joinState(status, data, true);
const jn = (status, data) => joinState(status, data, false);
eq('a preview', pv(200, { ok: true, preview: true }), 'ok');
eq('a join', jn(200, { ok: true, preview: false }), 'joined');
eq('a reply that is not what was asked for is not a join', [jn(200, { ok: true, preview: true }), jn(200, null), jn(0, null)], ['unknown', 'unknown', 'unknown']);
eq('a preview that fails wrote nothing', [pv(0, null), pv(200, null)], ['failed', 'failed']);
eq('each refusal', [pv(422, reason('same_songbook')), jn(409, reason('changed_since_preview')), pv(409, reason('not_two_groups')),
    pv(400, reason('bad_request')), pv(404, reason('not_found')), jn(503, reason('busy')), jn(500, reason('server_error'))],
    ['same_songbook', 'changed', 'not_two_groups', 'not_found', 'not_found', 'busy', 'failed']);
eq('signed out, refused, expired page', [pv(401, reason('signed_out')), jn(403, reason('forbidden')), jn(403, reason('csrf'))], ['signed_out', 'forbidden', 'csrf']);
eq('linking one song', [linkState(200, { ok: true }), linkState(422, reason('same_songbook')), linkState(409, {}), linkState(404, {}), linkState(403, {}), linkState(500, {}), linkState(0, null)],
    ['linked', 'same_songbook', 'other_set', 'not_found', 'forbidden', 'failed', 'unknown']);
eq('which set is this one, whatever the case of the id', joinSides({ groups: { 1: ['CC-1'], 4: ['aa-1', 'BB-1'] } }, 'AA-1'),
    { here: ['aa-1', 'BB-1'], there: ['CC-1'] });
eq('the question says how many, and that there is no one-step undo', joinConfirm({ here: ['a', 'b', 'c'], there: ['d', 'e'] }),
    'This joins 3 songs with 2 songs. It cannot be undone in one step; you can unlink songs one at a time.');
eq('one song', joinConfirm({ here: ['a'], there: ['d', 'e'] }).startsWith('This joins 1 song with 2 songs.'), true);
eq('the request that joins sends back the lists the preview gave', joinBody(['AA-1', 'CC-1'], { groups: { 1: ['AA-1'], 2: ['CC-1'] } }),
    { song_ids: ['AA-1', 'CC-1'], preview: false, groups: { 1: ['AA-1'], 2: ['CC-1'] } });

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail === 0 ? 0 : 1);
