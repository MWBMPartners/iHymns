/**
 * tests/test-display-locked-song.js — a locked song gets no display toolbar
 *
 * ELI5: the display module adds its own Present and auto-scroll buttons above the words. A locked song has no
 * words on the page, so it must add nothing. Runs the real initSongPage() against a pretend page.
 *
 * https://developer.mozilla.org/en-US/docs/Web/API/Element/querySelector
 */
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const file = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..', 'appWeb/public_html/js/modules/display.js');
const mod = await import(pathToFileURL(file));
const Display = Object.values(mod).find((v) => typeof v === 'function' && v.prototype?.initSongPage);

let failures = 0;
const check = (label, ok) => { console.log(`  ${ok ? '✔' : '❌'} ${label}`); if (!ok) failures++; };

for (const [label, section, expected] of [['a locked song (no sections)', null, 0], ['a readable song', {}, 1]]) {
    let added = 0;
    const lyrics = { querySelector: (s) => (s === '.lyric-component' ? section : null) };
    globalThis.document = { querySelector: () => lyrics };
    const me = new Proxy({ renderToolbar: () => { added++; } }, { get: (t, k) => t[k] ?? (() => {}) });
    Display.prototype.initSongPage.call(me);
    check(`${label}: toolbar added ${expected} time(s)`, added === expected);
}
process.exit(failures ? 1 : 0);
