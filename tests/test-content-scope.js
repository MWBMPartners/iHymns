/**
 * test-content-scope.js — the PWA empties its song caches when the kind of viewer changes (#2280)
 *
 * ELI5: proves the decision (change => clear, same or rule-off => leave alone), that sign-out of
 * a licensed viewer clears, that the service worker really has a handler that deletes the song
 * caches (and NOT the app shell), and that app_status / auth_me / sign-out are wired to it.
 *
 * MUTATIONS RUN (each fails this test, then restored):
 *   M1 content-scope.js: decideScopeChange returns 'none' when previous !== next  -> section 1 fails
 *   M2 service-worker.js.php: drop SAVED_CACHE from the CLEAR_SONG_CACHES list     -> section 3 fails
 *   M3 user-auth.js: remove the observeContentScope( call after auth_me           -> section 4 fails
 */
import { readFileSync } from 'node:fs';
import { decideScopeChange, observeContentScope, onSignOutContentScope } from '../appWeb/public_html/js/modules/content-scope.js';

const root = new URL('../appWeb/public_html/', import.meta.url);
const read = (p) => readFileSync(new URL(p, root), 'utf8');
let failed = 0;
const t = (name, ok) => { console.log((ok ? '  PASS  ' : '  FAIL  ') + name); if (!ok) failed++; };

console.log('1. the decision');
t('same scope => none',                         decideScopeChange('licensed', 'licensed') === 'none');
t('licensed -> public-domain => clear',         decideScopeChange('licensed', 'public-domain') === 'clear');
t('public-domain -> licensed => clear',         decideScopeChange('public-domain', 'licensed') === 'clear');
t('first sighting => remember, not clear',      decideScopeChange(null, 'public-domain') === 'remember');
t('rule off (field absent) => none',            decideScopeChange('licensed', undefined) === 'none');
t('an unknown word is ignored',                 decideScopeChange('licensed', 'everything') === 'none');

console.log('2. observing and signing out');
const mem = () => { const m = new Map(); return { getItem: (k) => (m.has(k) ? m.get(k) : null), setItem: (k, v) => m.set(k, v), removeItem: (k) => m.delete(k) }; };
const swSpy = () => { const sent = []; return { sent, controller: { postMessage: (x) => sent.push(x) } }; };
{
    const st = mem(), sw = swSpy();
    observeContentScope('licensed', st, sw);
    t('first sighting sends nothing', sw.sent.length === 0);
    observeContentScope('public-domain', st, sw);
    t('a change sends CLEAR_SONG_CACHES once', sw.sent.length === 1 && sw.sent[0].type === 'CLEAR_SONG_CACHES');
    observeContentScope('public-domain', st, sw);
    t('no further change sends nothing more', sw.sent.length === 1);
}
{
    const st = mem(), sw = swSpy();
    observeContentScope('licensed', st, sw);
    onSignOutContentScope(st, sw);
    t('signing out a licensed viewer clears', sw.sent.length === 1);
    const sw2 = swSpy(); const st2 = mem();
    observeContentScope('public-domain', st2, sw2);
    onSignOutContentScope(st2, sw2);
    t('signing out an unlicensed viewer clears nothing', sw2.sent.length === 0);
}

console.log('3. the service worker deletes the song caches, not the app shell');
const sw = read('service-worker.js.php');
const at = sw.indexOf("event.data.type === 'CLEAR_SONG_CACHES'");
const win = at >= 0 ? sw.slice(at, at + 700) : '';
t('a CLEAR_SONG_CACHES handler exists', at >= 0);
for (const c of ['INDEX_CACHE', 'PAGES_CACHE', 'RECENT_CACHE', 'SAVED_CACHE', 'MEDIA_CACHE']) t('it clears ' + c, win.includes(c));
t('it does NOT clear the app shell (CACHE_VERSION)', !win.includes('CACHE_VERSION'));

console.log('4. wiring');
const ua = read('js/modules/user-auth.js');
t('app_status answer is observed', /_appStatus\s*=\s*await r\.json\(\);[\s\S]{0,300}observeContentScope\(/.test(ua));
t('auth_me answer is observed',    /const data = await res\.json\(\);[\s\S]{0,300}observeContentScope\(/.test(ua));
t('sign-out calls onSignOutContentScope (twice: sign-out and account deletion)', (ua.match(/onSignOutContentScope\(\)/g) || []).length === 2);
t('server sends the field only through the one helper, in app_status and auth_me', (read('api.php').match(/\.\.\.pdScopeContentScopeField\(\)/g) || []).length === 2);
t('the helper leaves it out when the rule is off or a read failed', /if \(!pdScopeRuleOn\(\)\) \{ return \[\]; \}[\s\S]{0,200}accessCheckFailed\(\) \? \[\]/.test(read('includes/pd_scope.php')));

console.log(failed === 0 ? '\nAll content-scope assertions passed.' : `\n${failed} FAILED`);
process.exit(failed === 0 ? 0 : 1);
