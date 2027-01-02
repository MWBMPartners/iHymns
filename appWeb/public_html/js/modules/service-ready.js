/**
 * iHymns — "Ready for Worship" check (#2305, D-037 extras, plan phase W7)
 *
 * ELI5: asks the browser which songs of the running order are already saved on
 * this device, and — when the person taps the button — asks the service worker
 * to save the missing ones, then looks again.
 *
 * Detail: it reads and writes the SAME saved-songs store the Save Offline button
 * uses (the `saved: true` CACHE_SONG message, #1597 RC1), so a song saved here
 * shows as saved there. Nothing here draws anything (service-mode.js does) and
 * nothing is sent to the server by this file: the service worker fetches the
 * songs itself (rule #31 — no `fetch` here). The browser, cache and worker are
 * passed in, so tests run the real code with pretend ones.
 *
 * Guards: tests/test-service-ready.js
 */
import { mayKeepSongs } from './room-saving.js';
import { readySongUrl } from './service-run.js';

/**
 * Which of these songs are saved right now?
 * @param {string[]} ids
 * @param {(url:string)=>Promise<any>} match  caches.match, or a pretend one
 * @returns {Promise<Set<string>>}
 */
export async function findSavedSongs(ids, match) {
    const saved = new Set();
    for (const id of ids) {
        try {
            if (await match(readySongUrl(id))) saved.add(id);
        } catch { /* a cache that cannot be read counts as not saved */ }
    }
    return saved;
}

/**
 * Ask the service worker to save these songs (the deliberate-save bucket).
 * @param {string[]} ids
 * @param {{postMessage:(m:object)=>void}} worker
 */
export function requestSave(ids, worker) {
    if (!mayKeepSongs()) return;   /* #2613 */
    for (const id of ids) worker.postMessage({ type: 'CACHE_SONG', url: readySongUrl(id), saved: true });
}

/**
 * Save the missing songs and look again until they arrive or time runs out.
 * @param {{ids:string[], worker:{postMessage:Function}, match:Function, wait:(ms:number)=>Promise<void>,
 *          alive:()=>boolean, tries?:number, gapMs?:number}} p
 *   `alive` says whether the screen is still open; polling stops when it is not.
 * @returns {Promise<Set<string>>} the ids still not saved
 */
export async function saveMissingSongs(p) {
    requestSave(p.ids, p.worker);
    let left = new Set(p.ids);
    for (let i = 0; i < (p.tries ?? 20) && left.size > 0 && p.alive(); i++) {
        await p.wait(p.gapMs ?? 500);
        const saved = await findSavedSongs([...left], p.match);
        left = new Set([...left].filter((id) => !saved.has(id)));
    }
    return left;
}
