/**
 * iHymns — v2 Song Editor "Same hymn in other languages" panel guard (#1601, D-144)
 *
 * Checks, from the source, that the translation-links panel: is mounted in the Links tab and in the new-song
 * "save first" list; sends nothing until Save (the only api.saveTranslations call sits inside a queued send);
 * sends the list as loaded (`base`) with the wanted list; branches on status + reason, never on the server's
 * sentence (rule #35); never calls raw fetch (rule #31); and that the server side keeps its three promises:
 * the two reads are GET-safe, the save needs edit_songs, and a missing list or base is a 400, never "empty".
 *
 *   node tests/test-v2-translations-ui.js
 *
 * Every check was proven able to fail by breaking a copy (see the task report); the comment stripping is itself
 * checked below (rule #34).
 */
import { readFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..');
const WEB = join(ROOT, 'appWeb', 'public_html');
const read = (...p) => readFileSync(join(WEB, ...p), 'utf8');
/* Overridable so a deliberately broken COPY can be tested without touching the real files. */
const PANEL = process.env.IHYMNS_TEST_PANEL_JS ? readFileSync(process.env.IHYMNS_TEST_PANEL_JS, 'utf8') : read('manage', 'editor', 'v2', 'translations-panel.js');
const API2 = process.env.IHYMNS_TEST_API2 ? readFileSync(process.env.IHYMNS_TEST_API2, 'utf8') : read('manage', 'editor', 'api2.php');
const CLIENT = read('manage', 'editor', 'v2', 'api-client.js');
const SHELL = read('manage', 'editor', 'editor2.php');
const DRAFT = read('manage', 'editor', 'v2', 'draft-song.js');
const CORE = read('includes', 'song_translations_panel.php');

const stripJs = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|[^:\\])\/\/[^\n]*/g, '$1');
const stripPhp = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\n)\s*(\/\/|#)[^\n]*/g, '$1');
let pass = 0, fail = 0;
const check = (label, ok, detail = '') => { if (ok) { pass++; console.log('  PASS  ' + label); } else { fail++; console.log('  FAIL  ' + label + (detail ? ' - ' + detail : '')); } };

const panel = stripJs(PANEL);
const api2 = stripPhp(API2);

check('the comment stripper removes a mention that would otherwise pass', !/fetch\(/.test(stripJs('/* fetch( */ // fetch(\nconst a = 1;')));
check('the panel exports mountTranslationsPanel and returns a teardown', /export function mountTranslationsPanel/.test(panel) && /return function teardown\(\)/.test(panel));
check('the panel never calls raw fetch (rule #31)', !/\bfetch\s*\(/.test(panel));
check('api.saveTranslations is called only inside the queued send (nothing is sent on pick or typing)',
    (panel.match(/api\.saveTranslations\(/g) || []).length === 1
    && /queueWrite\(q, QUEUE_KEY,[^;]*=> send\(\)\)/.test(panel)
    && /async function send\(\)\s*\{[\s\S]*?api\.saveTranslations\(songId, toWire\(wanted\), toWire\(base\)\)/.test(panel));
check('the save sends the list as loaded (base) with the wanted list', /saveTranslations\(songId, toWire\(wanted\), toWire\(base\)\)/.test(panel));
check('a "changed" refusal is told apart by status + reason, never the sentence (rule #35)',
    /e\.status === 409 && e\.reason === 'changed'/.test(panel) && !/e\.message\.(match|includes|indexOf|startsWith)|\/changed\/\.test\(e\.message/.test(panel));
check('a "changed" refusal keeps what the person wanted and reloads the stored list', /listTranslations\(songId\)/.test(panel) && /base = cur\.translations/.test(panel) && !/wanted = base/.test(panel.split("reason === 'changed'")[1].split('return false')[0]));
check('a link whose language is blank or und is refused before anything is held', /toLowerCase\(\) === 'und'/.test(panel) && /Set the language of/.test(panel));
check('a song cannot be linked to itself', /cannot be linked to itself/.test(panel));
check('a link the read-back does not show is not called saved', /missing\.length/.test(panel) && /return false;\s*\}\s*wanted = back/.test(panel));
check('the panel is mounted in the Links tab and listed for a not-yet-saved song',
    /id="v2-translations"/.test(SHELL) && /mountTranslationsPanel\(byId\('v2-translations'\), ctx\)/.test(SHELL) && /'v2-translations':/.test(DRAFT));
check('the api client has the read and the save', /listTranslations:[^\n]*song_translations'/.test(CLIENT) && /saveTranslations:[^\n]*song_translations_save'/.test(CLIENT));

const arr = /const ED2_GET_SAFE_ACTIONS = \[([\s\S]*?)\];/.exec(api2);
check('both reads are on the GET-safe list', !!arr && /'song_translations'/.test(arr[1]) && /'song_search'/.test(arr[1]));
const caseBody = (name) => { const m = new RegExp("case '" + name + "': \\{([\\s\\S]*?)\\n    \\}\\n").exec(api2); return m ? m[1] : ''; };
check('song_translations_save needs edit_songs and hands a MISSING list or base to the server as null (never [])',
    /ed2_requireEntitlement\('edit_songs'\)/.test(caseBody('song_translations_save'))
    && /array_key_exists\('translations', \$body\) \? \$body\['translations'\] : null/.test(caseBody('song_translations_save'))
    && /array_key_exists\('base', \$body\) \? \$body\['base'\] : null/.test(caseBody('song_translations_save')));
check('song_search needs edit_songs', /ed2_requireEntitlement\('edit_songs'\)/.test(caseBody('song_search')));
check('song_translations answers a missing table with tableMissing, not an error', /tableMissing/.test(caseBody('song_translations')));
check('the server compares the stored links with base inside the transaction, with a row lock',
    /songTranslationsPanelList\(\$db, \$songId, true\)/.test(stripPhp(CORE)) && /songTranslationsSameLinks\(\$stored, \$base\)/.test(stripPhp(CORE)) && /FOR UPDATE/.test(stripPhp(CORE)));
check('the server turns a missing list or base into 400, a stale base into 409 changed',
    /'reason' => 'translations_required'/.test(CORE) && /'reason' => 'base_required'/.test(CORE) && /'reason' => 'changed'/.test(CORE));

console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
