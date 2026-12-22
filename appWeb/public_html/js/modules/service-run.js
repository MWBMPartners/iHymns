/**
 * iHymns — Service run core (#2305, decisions D-037 and D-038)
 *
 * ELI5: this is the one place that knows "in which order do we sing the
 * songs of this set list, and where are we in that order right now?".
 * It has no page in it at all, so a plain Node test can run the real code.
 *
 * Detail: a set list may hold the SAME song twice (a chorus repeated at the
 * end of the service). The place in the list is therefore a POSITION — the
 * number of the slot — and the song id only says which song sits in it.
 * Finding the place from the song id alone would always land on the first
 * copy, so someone on the second copy would be sent back to the start
 * (rule #51: never guess by identity what only the position can say).
 * `findPlace()` takes the position the person was last known to be at, and
 * trusts it only when that slot still holds the song on screen.
 *
 * Later phases (cue cards, live re-reading of the order) extend this same
 * module; nothing here may touch the DOM, storage or the network.
 *
 * Guards: tests/test-service-run-core.js (the real module),
 *         tests/test-song-direction-funnel.js (who may use it).
 */

/**
 * Build the running order from a list of song ids.
 *
 * @param {string[]} songIds  Song ids in order (repeats allowed)
 * @param {Object<string,string>} [titles] id → title map (optional)
 * @returns {Array<{id: string, title: string|null, index: number, copy: number, copies: number}>}
 *   `copy` says which copy of that song this slot is (0 = first);
 *   `copies` how many copies of it the order holds.
 */
export function buildRunningOrder(songIds, titles) {
    const ids = Array.isArray(songIds)
        ? songIds.filter((id) => typeof id === 'string' && id !== '')
        : [];
    const totals = new Map();
    for (const id of ids) totals.set(id, (totals.get(id) || 0) + 1);
    const seen = new Map();
    return ids.map((id, index) => {
        const copy = seen.get(id) || 0;
        seen.set(id, copy + 1);
        return {
            id,
            title: (titles && typeof titles[id] === 'string' && titles[id]) ? titles[id] : null,
            index,
            copy,
            copies: totals.get(id),
        };
    });
}

/**
 * Find the slot the person is on.
 *
 * @param {Array} order        From buildRunningOrder()
 * @param {string} songId      The song on screen
 * @param {number} [lastPlace] The slot they were last known to be at
 * @returns {number} Slot number, or -1 when the song is not in the order
 */
export function findPlace(order, songId, lastPlace) {
    if (!Array.isArray(order) || typeof songId !== 'string' || songId === '') return -1;
    if (Number.isInteger(lastPlace) && lastPlace >= 0 && order[lastPlace] && order[lastPlace].id === songId) {
        return lastPlace;
    }
    /* The remembered slot is missing, or holds a different song (an old
       song id, a list that changed, a song reached by a search): the first
       copy is the only honest answer left. */
    const hit = order.findIndex((slot) => slot.id === songId);
    return hit;
}

/**
 * Describe a slot: its neighbours and "N of M".
 *
 * @param {Array} order
 * @param {number} index
 * @returns {{index:number, position:number, total:number, song:object,
 *            prev:object|null, next:object|null}|null}
 */
export function describePlace(order, index) {
    if (!Array.isArray(order) || !Number.isInteger(index) || index < 0 || index >= order.length) return null;
    return {
        index,
        position: index + 1,
        total: order.length,
        song: order[index],
        prev: index > 0 ? order[index - 1] : null,
        next: index < order.length - 1 ? order[index + 1] : null,
    };
}

/**
 * Take one step.
 *
 * @param {Array} order
 * @param {number} index      The slot we are on
 * @param {'prev'|'next'} direction
 * @returns {{status:'moved', index:number, song:object}
 *          |{status:'start'}|{status:'end'}|{status:'none'}}
 *   'start' / 'end' = already at the first / last slot (nothing moves);
 *   'none' = the place or direction is not usable.
 */
export function stepPlace(order, index, direction) {
    if (direction !== 'prev' && direction !== 'next') return { status: 'none' };
    const here = describePlace(order, index);
    if (!here) return { status: 'none' };
    const target = direction === 'prev' ? here.prev : here.next;
    if (!target) return { status: direction === 'prev' ? 'start' : 'end' };
    return { status: 'moved', index: target.index, song: target };
}

/**
 * Work out where the person is after the running order changed (#2305, D-038 Q1).
 *
 * ELI5: someone re-ordered the set list while you are on a song. This says
 * which slot of the NEW order is "your" song, so you stay on it.
 *
 * Detail: the answer is by POSITION plus WHICH COPY of the song it is, never
 * the song id alone (rule #51).
 *   1. If the song appears the same number of times as before, your copy keeps
 *      its copy number (second copy stays the second copy, wherever it moved).
 *   2. If the number of copies changed, a copy number no longer means the same
 *      thing, so the copy NEAREST your old slot is used (ties go to the earlier
 *      one). Never the first copy by default.
 *   3. If the song is no longer in the order at all it is "removed": index -1,
 *      and nothing is guessed (a neighbour is NOT silently chosen).
 *
 * @param {Array} oldOrder  Order you were following
 * @param {number} oldIndex Your slot in it
 * @param {Array} newOrder  The order as it is now
 * @returns {{status:'same'|'moved'|'removed'|'unknown', index:number}}
 */
export function reconcilePlace(oldOrder, oldIndex, newOrder) {
    if (!Array.isArray(oldOrder) || !Array.isArray(newOrder)
        || !Number.isInteger(oldIndex) || !oldOrder[oldIndex]) {
        return { status: 'unknown', index: -1 };
    }
    const cur = oldOrder[oldIndex];
    const candidates = newOrder.filter((slot) => slot.id === cur.id);
    if (candidates.length === 0) return { status: 'removed', index: -1 };
    let pick;
    if (candidates.length === cur.copies) {
        pick = candidates.find((slot) => slot.copy === cur.copy);
    }
    if (!pick) {
        pick = candidates.reduce((best, slot) => (
            Math.abs(slot.index - oldIndex) < Math.abs(best.index - oldIndex) ? slot : best
        ), candidates[0]);
    }
    return { status: pick.index === oldIndex ? 'same' : 'moved', index: pick.index };
}

/**
 * Say what the person should be told about a changed order.
 *
 * @returns {{kind:'removed'}|{kind:'last'}|{kind:'next', title:string}|null}
 *   null = nothing they would notice (the song after theirs is unchanged).
 */
export function describeOrderChange(oldOrder, oldIndex, newOrder, newIndex) {
    if (newIndex < 0) {
        return Array.isArray(oldOrder) && oldOrder[oldIndex] ? { kind: 'removed' } : null;
    }
    const before = oldOrder && oldOrder[oldIndex + 1] ? oldOrder[oldIndex + 1] : null;
    const after = newOrder && newOrder[newIndex + 1] ? newOrder[newIndex + 1] : null;
    if (!before && !after) return null;
    if (before && after && before.id === after.id) return null;
    if (!after) return { kind: 'last' };
    return { kind: 'next', title: after.title || after.id };
}

/**
 * Milliseconds from `now` to the next local midnight (the end of the local
 * day, when a service is over and the screen may sleep again).
 * @param {Date} [now]
 * @returns {number}
 */
export function msUntilLocalMidnight(now) {
    const t = now instanceof Date ? now : new Date();
    const next = new Date(t.getFullYear(), t.getMonth(), t.getDate() + 1, 0, 0, 0, 0);
    return Math.max(1000, next.getTime() - t.getTime());
}
