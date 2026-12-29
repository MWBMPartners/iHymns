/**
 * test-editor-restore-scope.js — the restore dialog and result for a copy that is not complete (#1601),
 * plus the two small fixes of the same check (the paste box's name; Find missing numbers' songbook).
 */
import assert from 'node:assert';
import { readFileSync } from 'node:fs';
import { restoreScope, restoreSummary } from '../appWeb/public_html/manage/editor/v2/revisions-tab.js';

const rev = { beforeMissing: ['sections', 'credits', 'tags', 'links'], beforeWords: 'the old words' };
const text = restoreScope(rev, 'before');
assert.match(text, /does NOT hold the sections, credits, tags, links/);
assert.doesNotMatch(text, /replaces the current sections/);
assert.ok(text.includes('the old words'), 'the words are shown');
assert.match(restoreScope(rev, 'after'), /replaces the current sections/, 'the other side is a different copy');
assert.match(restoreScope({}, 'before'), /replaces the current sections/);
assert.ok(restoreSummary({ oldWords: 'line two' }).body.includes('line two'), 'the result shows the words too');

const src = (f) => readFileSync(new URL('../appWeb/public_html/manage/editor/v2/' + f, import.meta.url), 'utf8');
assert.ok(/restoreScope\(rev, side\)\s*\n/.test(src('revisions-tab.js').split('async function restore(')[1]), 'the dialog uses it');
assert.ok(/data-reflow="input" aria-label="/.test(src('reflow-modal.js')), 'the paste box has a name');
assert.ok(/\/manage\/missing-numbers' \+ \(abbr \? '\?songbook='/.test(src('sidebar.js')), 'the songbook is passed');

console.log('test-editor-restore-scope: all checks passed');
