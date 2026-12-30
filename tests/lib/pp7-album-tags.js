/**
 * Which ProPresenter Album tags come out empty on each export route (#2486).
 * Run by tests/php/test-pp7-credit-fields.php with what the server really sent:
 *   node tests/lib/pp7-album-tags.js <file.json>
 * The file holds { routes: {name: song}, load: <editor load_song answer> }.
 * The editor's song is built by the editor's own buildExportSong().
 * Prints { route: [missing tag keys] }.
 */
import fs from 'node:fs';
import vm from 'node:vm';
import '../../appWeb/public_html/manage/editor/pp7-album-text.js';

const EDITOR = new URL('../../appWeb/public_html/manage/editor/', import.meta.url);
const read = (f) => fs.readFileSync(new URL(f, EDITOR), 'utf8');
const { TAGS, render } = globalThis.iHymnsPP7Album;
const { routes, load } = JSON.parse(fs.readFileSync(process.argv[2], 'utf8'));

const source = read('v2/export.js');
const lift = (name) => {
    const at = source.indexOf('function ' + name + '(');
    return source.slice(at, source.indexOf('\n}', at) + 2) + '\n';
};
const sandbox = {};
vm.createContext(sandbox);
vm.runInContext(lift('runningOrder') + lift('buildExportSong'), sandbox);

/* The store slices the editor shell fills from load_song; editor2.php must set these keys. */
const details = ['songbookName', 'songbookDisplayAbbr', 'songbookPublisher', 'songbookYear'];
const shell = read('editor2.php');
for (const key of details) {
    if (!shell.includes(`${key}: data.${key} || ''`)) { throw new Error('editor2.php does not keep ' + key); }
}
const slices = {
    song: load.song, components: load.components, credits: load.credits, copyrightHolders: load.copyrightHolders,
    songbookMaxNumber: load.songbookMaxNumber, musicDetails: load.musicDetails,
    songbookDetails: Object.assign({ abbr: load.song.SongbookAbbr }, ...details.map((k) => ({ [k]: load[k] || '' }))),
};
const editor = sandbox.buildExportSong({ get: (k) => slices[k] });

const missing = {};
for (const [name, song] of Object.entries(Object.assign({ editor }, routes))) {
    missing[name] = TAGS.filter((t) => render([{ k: t.key }], song) === '').map((t) => t.key);
}
console.log(JSON.stringify(missing));
