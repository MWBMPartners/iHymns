/**
 * tests/test-slide-lines-levels.js — what the server stores for a church is
 * what the browser follows (#2569)
 *
 * ELI5: the church saves "2 lines, leftover on the last slide"; a member who
 * has chosen nothing gets exactly that, their own choice beats it, and "just
 * this time" beats both.
 *
 * The real server check (PHP) feeds the real browser rules, in the shape
 * my_organisations sends.
 *
 * Usage: node tests/test-slide-lines-levels.js
 */
import assert from 'node:assert/strict';
import path from 'node:path';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const PUB = path.join(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb', 'public_html');
await import('../appWeb/public_html/manage/editor/slide-lines.js');
const rules = globalThis.iHymnsSlideLines;

const stored = (sent) => JSON.parse(execFileSync('php', ['-r',
    'require $argv[1]; echo json_encode(orgExportDefaultsCheckLinesPerSlide(json_decode($argv[2], true)));',
    path.join(PUB, 'includes', 'org_export_defaults.php'), JSON.stringify(sent)], { encoding: 'utf8' }));
const church = (id, sent) => ({ id, name: 'Church ' + id, exportDefaults: { pp7Album: null, linesPerSlide: stored(sent) } });
const got = (input) => { const a = rules.resolve(input); return [a.lines, a.leftover, a.from]; };

let passed = 0;
const test = (name, fn) => { fn(); passed++; console.log('  PASS  ' + name); };

test('a church with a number and a leftover is followed', () => {
    const churches = rules.churchesFrom([church(1, { lines: 2, leftover: 'join' })]);
    assert.deepEqual(got({ churches }), [2, 'join', 'church']);
    assert.deepEqual(got({ saved: { mode: 'own', lines: 4 }, churches }), [4, 'strict', 'usual']);
    assert.deepEqual(got({ once: { mode: 'own', lines: 3, leftover: 'even' }, saved: { mode: 'own', lines: 4 }, churches }),
        [3, 'even', 'once']);
});

test('a church that chose the whole section is followed; one with nothing stored is not there', () => {
    assert.deepEqual(got({ churches: rules.churchesFrom([church(1, { lines: 0 })]) }), [0, 'strict', 'church']);
    assert.deepEqual(rules.churchesFrom([church(1, { lines: 99 }), { id: 2, name: 'x', exportDefaults: {} }]), []);
});

console.log('\n' + passed + ' checks passed.');
