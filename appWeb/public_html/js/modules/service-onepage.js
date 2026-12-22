/**
 * iHymns — "Whole service on one page" (#2305, D-037 extras, plan phase W9)
 *
 * ELI5: gathers the whole service — every song with its words, and a heading
 * for each step that is not a song (Prayer, Sermon…) — into ONE printable page
 * that flows on from one item to the next, instead of one song per sheet. The
 * leader can print it or save it as a PDF from the browser's print window.
 *
 * Detail: every song's words are drawn by the ONE print renderer
 * (`renderTemplateBodyHtml()` in print.js, rule #39), in the template the
 * person picked — this file never draws a lyric, a chord or a copyright line of
 * its own, and never reads a song from the server (setlist.js fetches them with
 * the shared `fetchSong()`, which is already tier- and public-domain-checked).
 * A song that could not be fetched is listed as "Not available" in its place,
 * so the page never silently drops a step. Text from the set list (names,
 * titles, cue labels) is escaped; the song bodies are the renderer's own output.
 * The page contains no script (rule #30).
 *
 * Guards: tests/test-service-onepage.js
 */
import { escapeHtml } from '../utils/html.js';
import { renderTemplateBodyHtml, printCss, applyCustomLayout } from './print.js';

/**
 * The CSS that makes the page flow: no forced page break between items, a
 * cue heading never left alone at the foot of a page.
 */
export const ONEPAGE_CSS = `
@page { margin: 1.5cm; }
.onepage-head { margin-bottom: 1.2em; border-bottom: 2px solid #000; padding-bottom: .4em; }
.onepage-head h1 { font-size: 20pt; margin: 0; }
.onepage-head p { margin: .2em 0 0; color: #555; font-size: 11pt; }
.onepage-item { margin: 0 0 1.6em; }
.onepage-song-num { display: inline-block; min-width: 1.6em; padding: 0 .35em; text-align: center; background: #333; color: #fff; border-radius: 1em; font-weight: bold; font-size: 10pt; margin-bottom: .3em; }
.onepage-cue { break-inside: avoid; break-after: avoid; border: 1.5px solid #333; border-radius: 6px; padding: .5em .8em; margin: 0 0 1.6em; }
.onepage-cue h2 { font-size: 14pt; margin: 0; }
.onepage-missing { font-style: italic; color: #555; }
@media print { body { -webkit-print-color-adjust: exact; print-color-adjust: exact; } }
`;

/**
 * Build the whole page.
 *
 * @param {{name:string, dateText:string,
 *          order:Array<{id:string, kind?:string, title:?string}>,
 *          songs:Object<string,?object>, template:object}} p
 *   `order` is the running order (buildRunningOrder()); `songs` maps a song id
 *   to the structured song from fetchSong(), or null/absent when it could not
 *   be fetched; `template` is the print template the person picked.
 * @returns {string} A complete standalone HTML document
 */
export function buildOnePageDoc(p) {
    const order = Array.isArray(p.order) ? p.order : [];
    const songs = p.songs || {};
    const tpl = p.template || { blocks: [], pageOptions: {} };
    const items = order.map((slot, i) => {
        if (slot.kind === 'cue') {
            return `<section class="onepage-cue" data-onepage-cue><h2>${escapeHtml(slot.title || 'Step')}</h2></section>`;
        }
        const song = songs[slot.id];
        const num = `<div class="onepage-song-num">${i + 1}</div>`;
        if (!song) {
            return `<section class="onepage-item" data-onepage-song>${num}<p class="onepage-missing">${escapeHtml(slot.title || slot.id)} (not available to print)</p></section>`;
        }
        const body = renderTemplateBodyHtml(song, tpl);
        const html = tpl.layoutHtml ? applyCustomLayout(tpl.layoutHtml, song, body) : body;
        return `<section class="onepage-item" data-onepage-song>${num}${html}</section>`;
    }).join('\n');
    const count = order.length;
    return `<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<title>${escapeHtml(p.name || 'Service')} — whole service</title>
<style>${printCss(tpl.pageOptions)}${ONEPAGE_CSS}</style>
</head>
<body>
<header class="onepage-head">
<h1>${escapeHtml(p.name || 'Service')}</h1>
<p>${escapeHtml(p.dateText || '')}${p.dateText ? ' · ' : ''}${count} ${count === 1 ? 'item' : 'items'}</p>
</header>
${items}
</body>
</html>`;
}
