/**
 * iHymns — tests for tests/lib/strip-source.js (the shared "remove comments"
 * helpers that many guard tests rely on).
 *
 * Plain English: these helpers decide what a guard test is allowed to "see".
 * If one of them let a comment through, a guard could pass because of a
 * sentence in a comment instead of real code. The cases below are the tricky
 * ones: a comment opener that only appears AFTER an inner comment is removed
 * (the thing GitHub's code scanner warns about), and the line-keeping mode
 * that guards use to report correct line numbers.
 */
import { stripHtmlComments, stripBlockComments, stripScriptBlocks, blankKeepingNewlines }
    from './lib/strip-source.js';

let failed = 0;
const check = (label, ok) => {
    if (ok) console.log(`  ✓ ${label}`);
    else { failed++; console.log(`  ✗ ${label}`); }
};

check('removes a plain HTML comment', stripHtmlComments('a<!-- x -->b') === 'ab');
check('a re-formed opener is removed too ("<!<!---->--")',
    !stripHtmlComments('<!<!---->-- hidden -->after').includes('<!--'));
check('an unclosed opener is left alone', stripHtmlComments('a<!-- b') === 'a<!-- b');
check('removes a block comment', stripBlockComments('a/* x */b') === 'ab');
check('a re-formed block opener is removed ("/*/**/*")',
    !stripBlockComments('/*/**/* x */ y').includes('/*'));
check('script close tag with spaces/attributes is accepted',
    stripScriptBlocks('a<script>x</script >b<SCRIPT>y</script foo>c', '') === 'abc');

const withNewlines = 'a<!--\nline2\nline3-->b';
const kept = stripHtmlComments(withNewlines, blankKeepingNewlines);
check('line-keeping mode keeps the same number of lines',
    kept.split('\n').length === withNewlines.split('\n').length);
check('line-keeping mode keeps the same length (offsets stay valid)',
    kept.length === withNewlines.length);
check('line-keeping mode leaves no comment text behind', !/line2|line3|<!--/.test(kept));

if (failed) { console.log(`\n${failed} check(s) failed`); process.exit(1); }
console.log('\nAll strip-source assertions passed.');
