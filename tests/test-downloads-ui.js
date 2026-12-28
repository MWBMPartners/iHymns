/**
 * #2416 W3 — what the download bar says and when the mobile-data setting applies (js/modules/downloads.js),
 * plus the rule-#32 wiring: the bar removes itself first and the router redraws it on every navigation.
 * Real browser drawing, screen readers and a phone on mobile data: NOT RUN here.
 */
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const pub = path.join(root, 'appWeb/public_html');
const M = await import(path.join(pub, 'js/modules/downloads.js'));
let failed = 0;
const ok = (l, c) => { console.log((c ? '  ✅ ' : '  ❌ ') + l); if (!c) failed++; };
const job = (o) => ({ id: 'j1', songbook: 'MP', name: 'Mission Praise', state: 'downloading', total: 1355, done: 412, failed: 0, problem: null, ...o });

console.log('what the bar says');
ok('downloading: name, count, Pause and Cancel Download', (() => { const d = M.describeJob(job({})); return d.text === 'Saving Mission Praise · 412 of 1,355' && d.canPause && d.canCancel && !d.canResume && d.showBar; })());
ok('paused: Resume is offered', M.describeJob(job({ state: 'paused' })).canResume);
ok('cancelled keeps songs and offers Remove ("412 songs kept")', (() => { const d = M.describeJob(job({ state: 'cancelled' })); return d.text === '412 songs kept' && d.canRemove && !d.showBar; })());
ok('cancelled with nothing saved offers no Remove', !M.describeJob(job({ state: 'cancelled', done: 0 })).canRemove);
ok('finished with problems says how many could not be downloaded and offers Try Again', (() => { const d = M.describeJob(job({ state: 'finished-problems', done: 1352, failed: 3 })); return d.text.includes('1,352 saved, 3 could not be downloaded') && d.canRetry; })());
ok('waiting for space explains and offers Resume', (() => { const d = M.describeJob(job({ state: 'waiting-space' })); return /space/.test(d.text) && d.canResume; })());
ok('stopped by a change of reading rights says so', /what you may read changed/.test(M.describeJob(job({ state: 'cancelled', problem: 'reading-rights-changed' })).text));
ok('colour is never the only sign (every state has words)', ['downloading', 'paused', 'finished', 'finished-problems', 'cancelled', 'waiting-space', 'waiting-connection'].every((s) => M.describeJob(job({ state: s })).text.length > 8));

console.log('screen reader messages');
ok('announced at the start and on a change of state', M.shouldAnnounce(null, job({})) && M.shouldAnnounce(job({}), job({ state: 'paused' })));
ok('announced at each quarter, not for every song', !M.shouldAnnounce(job({ done: 412 }), job({ done: 413 })) && M.shouldAnnounce(job({ done: 330 }), job({ done: 340 })));

console.log('mobile data (D-128 answer 1)');
const cell = { type: 'cellular' };
ok('default: words on any connection', M.downloadAllowedOnConnection('words', M.MOBILE_DATA_DEFAULT, cell).allowed);
ok('default: audio and sheet music wait for Wi-Fi on mobile data', !M.downloadAllowedOnConnection('media', 'words-any', cell).allowed);
ok('"everything" allows media on mobile data', M.downloadAllowedOnConnection('media', 'all', cell).allowed);
ok('"Wi-Fi only" stops even words on mobile data', !M.downloadAllowedOnConnection('words', 'wifi-only', cell).allowed);
ok('Wi-Fi: everything is allowed', M.downloadAllowedOnConnection('media', 'wifi-only', { type: 'wifi' }).allowed);
ok('a browser with no connection information cannot be held to the setting', M.downloadAllowedOnConnection('media', 'wifi-only', undefined).allowed);
ok('Data Saver counts as limited', !M.downloadAllowedOnConnection('media', 'words-any', { type: 'wifi', saveData: true }).allowed);
const store = (v) => ({ getItem: () => v });
ok('an unknown stored value is the safe default', M.readMobileDataSetting(store('banana')) === 'words-any' && M.readMobileDataSetting(store(null)) === 'words-any' && M.readMobileDataSetting(store('all')) === 'all');

console.log('wiring (rule #32)');
const strip = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/^\s*\/\/.*$/gm, '');
const src = strip(fs.readFileSync(path.join(pub, 'js/modules/downloads.js'), 'utf8'));
const fn = /export function renderDownloadBar\(\)\s*\{([\s\S]*?)\n\}/.exec(src);
const lines = fn ? fn[1].split('\n').map((l) => l.trim()).filter(Boolean) : [];
ok('renderDownloadBar() removes the existing bar as its first real statement (after the browser check)', lines[1] === "document.getElementById('download-bar')?.remove();");
const router = strip(fs.readFileSync(path.join(pub, 'js/modules/router.js'), 'utf8'));
ok('the router redraws the bar on every navigation', /import\('\.\/downloads\.js'\)[\s\S]{0,120}renderDownloadBar\(\)/.test(router));
const settingsPhp = fs.readFileSync(path.join(pub, 'includes/pages/settings.php'), 'utf8');
ok('Settings has the mobile-data choice with the three values and a note about Safari and Firefox',
    ['words-any', 'all', 'wifi-only'].every((v) => settingsPhp.includes(`value="${v}"`)) && /Safari and Firefox/.test(settingsPhp));
ok('the three choices match the module', JSON.stringify(M.MOBILE_DATA_CHOICES) === JSON.stringify(['words-any', 'all', 'wifi-only']));
console.log(failed === 0 ? '\nAll downloads UI assertions passed.' : '\n' + failed + ' FAILED');
process.exit(failed === 0 ? 0 : 1);
