#!/usr/bin/env node
/**
 * iHymns — the small things the old song editor did that the new one now does too (#1601, D-173)
 *
 * ELI5: a reminder after saving (no sections; official book with no number), a link to the
 * missing-numbers page, a helpful answer for an old `.ppt` file, and no talk of the old editor.
 *
 *   node tests/test-editor-small-gaps.js
 */
import { readFileSync } from 'node:fs';
import { saveNotes } from '../appWeb/public_html/manage/editor/v2/ui-helpers.js';

let pass = 0; let fail = 0;
const ok = (label, cond) => { if (cond) { pass++; console.log('PASS: ' + label); } else { fail++; console.error('FAIL: ' + label); } };
const read = (p) => readFileSync(new URL('../appWeb/public_html/manage/editor/' + p, import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');

ok('no sections is mentioned', saveNotes({ Number: 1 }, [], false).length === 1);
ok('an official book with no number is mentioned', saveNotes({ Number: null }, [{}], true).length === 1 && saveNotes({ Number: '' }, [{}], true).length === 1);
ok('an unofficial book with no number is not', saveNotes({ Number: null }, [{}], false).length === 0);
ok('a complete song says nothing', saveNotes({ Number: 5 }, [{}], true).length === 0);
const shell = read('editor2.php');
ok('the shell shows the reminders after a Save that worked', /'All changes saved\.', 'success'\);\s*for \(const note of saveNotes\(store\.get\('song'\), store\.get\('components'\), store\.get\('songbookIsOfficial'\)\)\)/.test(shell));
ok('loading a song says whether its book is official', /store\.set\('songbookIsOfficial', !!data\.songbookIsOfficial\)/.test(shell) && /'songbookIsOfficial' => \$songbookIsOfficial/.test(read('api2.php')));
ok('the song list links to the missing-numbers page', read('v2/sidebar.js').includes("missing.href = '/manage/missing-numbers'"));
ok('an old .ppt can be picked and is answered with what to do', /accept="[^"]*\.ppt,/.test(read('import2.php')) && /\$ext === 'ppt'[\s\S]{0,400}Re-save the deck as \.pptx/.test(read('api2.php')));
ok('History no longer talks about the old editor', !/legacy editor|old editor, you/i.test(read('v2/revisions-tab.js')));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
