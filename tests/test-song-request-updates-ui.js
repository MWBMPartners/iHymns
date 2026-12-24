/**
 * iHymns - song-request updates, the person's side (#2300, plan phase W13)
 *
 * ELI5: the helper functions that decide "show the Updated dot", "offer Open song" and "may the
 * tick be used" are CALLED here and their answers checked. Nothing reads source for words.
 *
 *   node tests/test-song-request-updates-ui.js
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const ROOT    = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const MODULES = path.join(ROOT, 'appWeb', 'public_html', 'js', 'modules');
const load = (f) => import(pathToFileURL(path.join(MODULES, f)).href);

let failed = 0;
const chk = (label, cond) => { console.log((cond ? '  PASS  ' : '  FAIL  ') + label); if (!cond) failed++; };

const { unseenUpdateIds, shouldOfferOpenSong } = await load('my-song-requests.js');
const { notifyTickAllowed } = await load('request-notify-tick.js');

console.log('the Updated dot');
chk('only requests the server marks updated are listed', JSON.stringify(unseenUpdateIds([{ id: 1, updated: true }, { id: 2, updated: false }, { id: 3 }, { id: 4, updated: true }])) === '[1,4]');
chk('a truthy string is not enough (the server says true or nothing)', unseenUpdateIds([{ id: 1, updated: 'yes' }]).length === 0);
chk('not a list gives nothing', unseenUpdateIds(null).length === 0 && unseenUpdateIds({}).length === 0);

console.log('Open song');
chk('offered when the server allows it and gives the id', shouldOfferOpenSong({ canOpenSong: true, resolvedSongId: 'MP-1' }) === true);
chk('never offered from status alone', shouldOfferOpenSong({ status: 'added', resolvedSongId: 'MP-1' }) === false);
chk('not offered when the server withholds the id', shouldOfferOpenSong({ canOpenSong: true, resolvedSongId: null }) === false && shouldOfferOpenSong({ canOpenSong: true, resolvedSongId: '  ' }) === false);
chk('not offered when the server says no', shouldOfferOpenSong({ canOpenSong: false, resolvedSongId: 'MP-1' }) === false);

console.log('the "Tell me when this changes" tick');
chk('usable with an email', notifyTickAllowed('a@x.org') === true && notifyTickAllowed('  a@x.org ') === true);
chk('not usable without one, or with a malformed one', notifyTickAllowed('') === false && notifyTickAllowed('  ') === false && notifyTickAllowed('nope') === false && notifyTickAllowed(null) === false);

process.exit(failed === 0 ? 0 : 1);
