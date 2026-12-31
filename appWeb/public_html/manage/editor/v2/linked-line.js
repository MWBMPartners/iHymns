/**
 * iHymns — the editor's quiet line about linked songs (#2441 step 14)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: after a save, the editor says whether the same hymn in other songbooks now has different
 * details. It never interrupts: if the song is not linked, the question fails, or the person has
 * moved to another song, it says nothing.
 *
 * DETAILED: no page access here, so Node can test it (tests/test-editor-linked-line.js). The
 * editor shell supplies `load` (GET admin_linked_details with this song as the source), `show`
 * and `current`. It only reads. Saves close together make ONE request, sent after the last.
 * Plan: docs/plans/linked-details-screens-2441.md, section 8 (D-158).
 */

/** How long after the last save the question is asked, in milliseconds. */
export const LINKED_LINE_DELAY_MS = 1500;

/** The sentence for a comparison made from `songId`, or null when there is nothing to say. */
export function linkedLine(data, songId) {
    const mine = String(songId).toLowerCase();
    const others = Object.keys((data && data.songs) || {}).filter((id) => id.toLowerCase() !== mine);
    if (others.length === 0) return null;
    const differ = others.filter((id) => ((data.outOfStep || {})[id] || []).length > 0).length;
    const lead = `Also in ${others.length} other ${others.length === 1 ? 'songbook' : 'songbooks'}`;
    if (differ === 0) return `${lead}, with the same details.`;
    if (others.length === 1) return `${lead}. It has different details.`;
    return `${lead}. ${differ} ${differ === 1 ? 'has' : 'have'} different details.`;
}

/**
 * @param {{load:(songId:string)=>Promise<{status:number,data:?object}>, show:(text:?string, songId:?string)=>void,
 *          current:()=>?string, setTimer?:Function, clearTimer?:Function}} host
 * @returns {{saved:(songId:string)=>void, clear:()=>void}}
 */
export function createLinkedLine({ load, show, current, setTimer = setTimeout, clearTimer = clearTimeout }) {
    let timer = null;
    let asked = 0;   // only the newest question's answer is shown

    const stop = () => {
        if (timer !== null) { clearTimer(timer); timer = null; }
        asked++;
    };
    const ask = async (songId) => {
        timer = null;
        const mine = asked;
        let text = null;
        try {
            const reply = await load(songId);
            if (reply.status === 200 && reply.data && reply.data.ok === true) text = linkedLine(reply.data, songId);
        } catch (_e) { /* the line is a help, never a fault to report */ }
        if (mine !== asked || current() !== songId) return;
        show(text, songId);
    };

    return {
        saved(songId) {
            if (!songId) return;
            stop();
            timer = setTimer(() => ask(songId), LINKED_LINE_DELAY_MS);
        },
        clear() {
            stop();
            show(null, null);
        },
    };
}
