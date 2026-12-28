/**
 * tests/test-empty-songbook-js-filters.js — the quick-jump picker and the "Recently viewed songbooks" strip
 * never offer a songbook with no songs (#2410 S-6, S-7).
 *
 * ELI5: an empty book is hidden everywhere else; these two small lists must agree. Reads the source (comments
 * stripped) and checks each list keeps its `songCount > 0` test. Mutation-proven: delete either test -> red.
 */
import { readFileSync } from 'node:fs';
let failures = 0;
const check = (n, c) => { if (!c) { failures++; console.error('FAIL ' + n); } else console.log('ok   ' + n); };
const strip = s => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:'"])\/\/[^\n]*/g, '$1');
const app = strip(readFileSync('appWeb/public_html/js/app.js', 'utf8'));
const router = strip(readFileSync('appWeb/public_html/js/modules/router.js', 'utf8'));
const at = app.indexOf('quickJumpShowPicker(number) {');
check('picker function found', at > 0);
const picker = app.slice(at, at + 600);
check('quick-jump picker filters songCount > 0', /const songbooks = \(this\.config\.songbooks \|\| \[\]\)\.filter\(b => b\.songCount > 0\)/.test(picker));
const rat = router.indexOf('renderRecentSongbooks() {');
check('recent function found', rat > 0);
const rec = router.slice(rat);
check('recently viewed requires songCount > 0', /recent\.filter\(id => songbooks\.some\(b => b\.id === id && b\.songCount > 0\)\)/.test(rec.slice(0, 1500)));
// self-test: detectors can fail
check('selftest: detector rejects unfiltered', !/\.filter\(b => b\.songCount > 0\)/.test('const songbooks = this.config.songbooks || [];'));
process.exit(failures ? 1 : 0);
