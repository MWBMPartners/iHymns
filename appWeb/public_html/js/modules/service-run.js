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

/** A cue card's id starts with this; a song id never does (a song id is `<letters>-<digits>`). */
export const CUE_PREFIX = 'cue:';

/** Is this running-order id a cue card (a non-song step) and not a song? */
export function isCueId(id) {
    return typeof id === 'string' && id.startsWith(CUE_PREFIX);
}

/**
 * Build the running order from a list of song ids (and cue card ids).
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
            kind: isCueId(id) ? 'cue' : 'song',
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

/* =========================================================================
 * Service mode state (#2305, D-037, plan phase W2a)
 *
 * ELI5: "are we in a service right now, which set list is it, where are we,
 * and may the person pick it up again after leaving?" — kept as one small
 * record the screen can save and read back.
 *
 * Detail: pure functions only (a record in, a record out). The record holds
 * NO song titles or ids of the order — only the set list's id, its name and
 * the slot number — because the order is always re-read from the stored set
 * list (live edits, D-038 Q1). The place is a slot NUMBER (rule #51).
 * ========================================================================= */

/**
 * Start a service.
 * @param {string} listId  Own set list id
 * @param {string} name    Set list name
 * @param {number} place   Slot to start at
 * @param {Date} [now]
 * @returns {{v:1, listId:string, name:string, place:number, active:true, startedAt:number, expiresAt:number}}
 */
export function serviceStart(listId, name, place, now) {
    const t = now instanceof Date ? now : new Date();
    return {
        v: 1,
        listId: String(listId),
        name: String(name || ''),
        place: Number.isInteger(place) && place >= 0 ? place : 0,
        active: true,
        startedAt: t.getTime(),
        /* "Show the order" (#2305 W6): may followers open the order sheet? On by default. */
        showOrder: true,
        /* A service is over at the end of the local day. */
        expiresAt: t.getTime() + msUntilLocalMidnight(t),
    };
}

/** Read a stored record back; anything that is not a valid record is null. */
export function serviceParse(raw) {
    try {
        const s = typeof raw === 'string' ? JSON.parse(raw) : raw;
        if (!s || s.v !== 1 || typeof s.listId !== 'string' || s.listId === ''
            || !Number.isInteger(s.place) || s.place < 0
            || typeof s.expiresAt !== 'number' || typeof s.active !== 'boolean') return null;
        return {
            v: 1, listId: s.listId, name: typeof s.name === 'string' ? s.name : '',
            place: s.place, active: s.active,
            startedAt: typeof s.startedAt === 'number' ? s.startedAt : 0,
            showOrder: s.showOrder !== false,
            expiresAt: s.expiresAt,
        };
    } catch (_e) { return null; }
}

/** The same record at a new slot (the original is not changed). */
export function serviceAtPlace(state, place) {
    if (!state || !Number.isInteger(place) || place < 0) return state;
    return { ...state, place };
}

/** The same record with the "Show the order" switch set (the original is not changed). */
export function serviceSetShowOrder(state, on) {
    return state ? { ...state, showOrder: on !== false } : state;
}

/** End the service: kept (so it can be resumed) but no longer running. */
export function serviceEnd(state) {
    return state ? { ...state, active: false } : state;
}

/**
 * Is the service running right now? Needs the record, to not be past the end
 * of the day, and the set to still be armed in this tab.
 */
export function serviceIsRunning(state, setIsArmed, now) {
    const t = (now instanceof Date ? now : new Date()).getTime();
    return !!(state && state.active && setIsArmed && t < state.expiresAt);
}

/**
 * Can the person pick the service up again? True until the end of the local
 * day, whenever it is not running (ended on purpose, or the tab was closed).
 */
export function serviceCanResume(state, setIsArmed, now) {
    const t = (now instanceof Date ? now : new Date()).getTime();
    return !!(state && t < state.expiresAt && !serviceIsRunning(state, setIsArmed, now));
}

/**
 * The words on the top strip: "Sunday · Song 3 of 7 · Next: Amazing Grace".
 * @param {{name:string, position:number, total:number, nextTitle:?string}} p
 */
export function serviceStripText(p) {
    const bits = [];
    const noun = p.noun === 'Step' ? 'Step' : 'Song';
    if (p.name) bits.push(p.name);
    bits.push(`${noun} ${p.position} of ${p.total}`);
    bits.push(p.position >= p.total ? `Last ${noun.toLowerCase()}` : (p.nextTitle ? `Next: ${p.nextTitle}` : `Next ${noun.toLowerCase()}`));
    return bits.join(' \u00b7 ');
}

/* =========================================================================
 * Two-level controls (#2305, D-037, D-038 item 4, plan phase W2b)
 *
 * ELI5: in a service the pedal, a clicker, Page Down, Space and the arrow
 * keys do two jobs. Press once and the song scrolls a screenful. When there
 * is no more to scroll, the first press only says "End of song. Next: …
 * press again", and the SECOND press moves on. That way a stray press at the
 * bottom of a song can never lose the lyrics. The on-screen Next/Previous
 * buttons and a swipe change song straight away (the "first level").
 *
 * Detail: pure functions only — numbers and a small "armed" record in and
 * out; the page code measures the screen and does the scrolling.
 * ========================================================================= */

/** How long a "press again" question stays open, in milliseconds. */
export const TURN_WINDOW_MS = 8000;

/** The overlap kept between two screenfuls, in pixels (about two lines of lyrics). */
export const SCREENFUL_OVERLAP_PX = 48;

/**
 * Which way does a key press turn the service? Null when the key is not one
 * of the pedal / clicker keys, or a modifier makes it someone else's shortcut.
 *
 * @param {{key:string, shiftKey?:boolean, altKey?:boolean, ctrlKey?:boolean, metaKey?:boolean}} e
 * @returns {'next'|'prev'|null}
 */
export function serviceKeyDirection(e) {
    if (!e || e.altKey || e.ctrlKey || e.metaKey) return null;
    switch (e.key) {
        case 'PageDown':
        case 'ArrowRight':
            return e.shiftKey ? null : 'next';
        case 'PageUp':
        case 'ArrowLeft':
            return e.shiftKey ? null : 'prev';
        case ' ':
            return e.shiftKey ? 'prev' : 'next';
        default:
            return null;
    }
}

/**
 * One screenful from where the page is now.
 *
 * @param {{scrollTop:number, viewport:number, scrollHeight:number, covered?:number, overlap?:number}} m
 *   `covered` = pixels hidden under fixed bars (header, strip, bottom bar).
 * @param {'next'|'prev'} dir
 * @returns {{top:number, atEdge:boolean}}
 *   `atEdge` = there is nothing further to scroll that way (so the press is
 *   the "end of song" question, not a scroll).
 */
export function screenfulTarget(m, dir) {
    const viewport = Math.max(0, Number(m.viewport) || 0);
    const maxTop = Math.max(0, (Number(m.scrollHeight) || 0) - viewport);
    const here = Math.min(Math.max(0, Number(m.scrollTop) || 0), maxTop);
    const visible = Math.max(0, viewport - Math.max(0, Number(m.covered) || 0));
    const overlap = Number.isFinite(m.overlap) ? m.overlap : SCREENFUL_OVERLAP_PX;
    const step = Math.max(40, visible - overlap);
    const EDGE = 2; /* sub-pixel scroll positions on high-density screens */
    if (dir === 'prev') {
        return { top: Math.max(0, here - step), atEdge: here <= EDGE };
    }
    return { top: Math.min(maxTop, here + step), atEdge: here >= maxTop - EDGE };
}

/**
 * Decide what a press does.
 *
 * @param {{dir:'next'|'prev', atEdge:boolean, hasTarget:boolean,
 *          armed:?{dir:string, at:number}, now:number, windowMs?:number}} p
 *   `hasTarget` = there is a song to go to that way (always true for 'next':
 *   the last song's second press shows the end of the list).
 * @returns {{action:'scroll'|'prompt'|'step'|'none', armed:?{dir:string, at:number}}}
 */
export function turnDecide(p) {
    if (p.dir !== 'next' && p.dir !== 'prev') return { action: 'none', armed: null };
    if (!p.atEdge) return { action: 'scroll', armed: null };
    if (p.dir === 'prev' && !p.hasTarget) return { action: 'none', armed: null };
    const windowMs = Number.isFinite(p.windowMs) ? p.windowMs : TURN_WINDOW_MS;
    const a = p.armed;
    if (a && a.dir === p.dir && p.now - a.at >= 0 && p.now - a.at <= windowMs) {
        return { action: 'step', armed: null };
    }
    return { action: 'prompt', armed: { dir: p.dir, at: p.now } };
}

/**
 * The words of the "press again" question.
 * @param {{dir:'next'|'prev', title:?string, isLast:boolean}} p
 *   `title` = the song that press would go to (null at the last song).
 */
export function edgePromptText(p) {
    if (p.dir === 'prev') {
        return `Start of song. Previous: ${p.title || 'previous song'} \u2014 press again.`;
    }
    if (p.isLast) return 'End of song. Last song \u2014 press again to finish.';
    return `End of song. Next: ${p.title || 'next song'} \u2014 press again.`;
}

/* =========================================================================
 * Present carries on through the service (#2305, D-037, plan phase W3)
 *
 * ELI5: on the projector, when the last verse of a song is done and the
 * leader presses Next, the screen first shows a short title slide ("Next:
 * Amazing Grace"). Press Next once more and Present moves on to that song and
 * opens itself again there, so the projector never has to be set up again.
 * The last song has no title slide: the service is over after it.
 *
 * Detail: pure functions only. The slide is found from the slot NUMBER (rule
 * #51), so a song that appears twice is followed by whatever really comes
 * next in the order, not by the neighbour of its first copy. The "open Present
 * again" request is a time stamp, and it only counts for a short time, so an
 * old request can never open a projector by surprise later.
 * ========================================================================= */

/** How long a "re-open Present on the next song" request stays valid, in milliseconds. */
export const CARRY_ON_WINDOW_MS = 20000;

/**
 * The title slide shown after a song's last slide.
 *
 * @param {Array} order   From buildRunningOrder()
 * @param {number} index  The slot the person is on
 * @returns {{label:string, text:string, songId:string, index:number}|null}
 *   null at the last slot, or when the place is not usable.
 */
export function carryOnSlide(order, index) {
    const here = describePlace(order, index);
    if (!here || !here.next) return null;
    return {
        label: 'Next song',
        text: here.next.title || here.next.id,
        songId: here.next.id,
        index: here.next.index,
    };
}

/**
 * Is a stored "re-open Present" request still good?
 *
 * @param {?number} stamp   When the request was made (ms), or null
 * @param {number} now      The time now (ms)
 * @param {number} [windowMs]
 */
export function carryOnPending(stamp, now, windowMs) {
    if (!Number.isFinite(stamp) || !Number.isFinite(now)) return false;
    const limit = Number.isFinite(windowMs) ? windowMs : CARRY_ON_WINDOW_MS;
    const age = now - stamp;
    return age >= 0 && age <= limit;
}

/** What a screen reader hears when the title slide appears. */
export function carryOnAnnounceText(slide) {
    return `Next song: ${slide && slide.text ? slide.text : 'next song'}. Press Next to carry on.`;
}

/* =========================================================================
 * Cue cards (#2305, D-037, D-038 items 3 and 5, plan phase W4)
 *
 * ELI5: a service plan has steps that are not songs (Prayer, Sermon,
 * Offering…). In a running service each of those becomes a "cue card": a
 * screen of its own with the step's name in large letters, counted in "3 of 9"
 * like a song. Songs sit in the order the plan puts them. A song that is in
 * the set list but in no plan step is not lost: it runs after the last step,
 * and Start service warns about it first.
 *
 * Detail: pure functions only. A cue card's id is "cue:" + the plan slot's own
 * id, so two cue cards never share an id and the place stays a slot NUMBER
 * (rule #51). The plan is used ONLY when it holds at least one non-song step;
 * a plan that is all songs (or no plan) leaves the set list's own order alone,
 * so nothing changes for anyone who does not use cue cards.
 * ========================================================================= */

/**
 * The order a service runs in.
 *
 * @param {Array<{id?:string, title?:string}>} songs  The set list's songs, in its own order
 * @param {?{slots?:Array<{id?:string, type?:string, label?:string, songId?:string}>}} plan
 * @returns {{ids:string[], titles:Object<string,string>, hasCues:boolean,
 *            unplaced:Array<{id:string, title:string}>}}
 *   `ids` mixes song ids and cue ids; `titles` names both; `unplaced` lists
 *   the songs that no plan step holds (empty when the plan is not used).
 */
export function buildServiceSequence(songs, plan) {
    const list = Array.isArray(songs) ? songs.filter((s) => s && typeof s.id === 'string' && s.id !== '') : [];
    const titles = {};
    for (const s of list) titles[s.id] = typeof s.title === 'string' ? s.title : '';
    const plain = { ids: list.map((s) => s.id), titles, hasCues: false, unplaced: [] };
    const slots = plan && Array.isArray(plan.slots) ? plan.slots : [];
    const isSong = (slot) => (slot && slot.type !== undefined && slot.type !== null ? slot.type : 'song') === 'song';
    if (!slots.some((slot) => slot && !isSong(slot))) return plain;

    /* Each copy of a song in the set list can be placed once. */
    const left = new Map();
    for (const s of list) left.set(s.id, (left.get(s.id) || 0) + 1);
    const ids = [];
    slots.forEach((slot, i) => {
        if (!slot || typeof slot !== 'object') return;
        if (isSong(slot)) {
            const sid = typeof slot.songId === 'string' ? slot.songId : '';
            if (sid && (left.get(sid) || 0) > 0) { left.set(sid, left.get(sid) - 1); ids.push(sid); }
            return; /* an empty song space has nothing to sing */
        }
        const raw = typeof slot.id === 'string' && slot.id !== '' ? slot.id : `#${i}`;
        const cueId = CUE_PREFIX + raw;
        if (ids.includes(cueId)) return; /* never two cards with one id */
        ids.push(cueId);
        const label = typeof slot.label === 'string' && slot.label.trim() !== '' ? slot.label.trim() : String(slot.type);
        titles[cueId] = label;
    });
    const unplaced = [];
    for (const s of list) {
        if ((left.get(s.id) || 0) > 0) {
            left.set(s.id, left.get(s.id) - 1);
            ids.push(s.id);
            unplaced.push({ id: s.id, title: titles[s.id] || s.id });
        }
    }
    return { ids, titles, hasCues: true, unplaced };
}

/** "3 of 9" counts every slot; the word before it is "Step" when a cue card is in the order, else "Song". */
export function serviceCountNoun(order) {
    return Array.isArray(order) && order.some((slot) => slot && slot.kind === 'cue') ? 'Step' : 'Song';
}

/** The warning Start service shows about songs no plan step holds; null when there are none. */
export function unplacedWarning(unplaced) {
    if (!Array.isArray(unplaced) || unplaced.length === 0) return null;
    const names = unplaced.map((u) => u.title || u.id);
    const shown = names.slice(0, 3).join(', ') + (names.length > 3 ? ` and ${names.length - 3} more` : '');
    return `${names.length === 1 ? '1 song is' : `${names.length} songs are`} not in any step of the plan and will run after the last step: ${shown}.`;
}

/**
 * The text the projector shows for a cue card (D-038 item 5): the step name,
 * large. Nothing else — no song words, no number.
 * @param {{kind?:string, title?:?string, id?:string}} slot
 */
export function cueProjectorText(slot) {
    return slot && slot.kind === 'cue' ? (slot.title || 'Next step') : '';
}

/* =========================================================================
 * Followers (#2305, D-037, D-038, plan phase W6)
 *
 * ELI5: a person following a service sees "Song 3 of 7 · Next: Amazing Grace",
 * or "Next: song 4 of 7" when their app may not show the next title. A step
 * that is not a song (Prayer) is a big card with "Step 4 of 7". The leader's
 * "Show the order" switch decides whether the follower gets an Order button.
 *
 * Detail: pure functions only. The leader side builds the `run` block (the
 * server cleans it, includes/service_mode.php serviceMode_cleanRun); the
 * follower side turns the server's follower shape into the words to draw.
 * A follower is NEVER given the next song's id (D-038), so nothing here
 * looks for one.
 * ========================================================================= */

/**
 * The leader's `run` block for the slot they are on.
 * @param {Array} order From buildRunningOrder()
 * @param {number} index
 * @param {boolean} [showOrder=true]
 * @returns {object|null} null when the place is not in the order
 */
export function buildRunBlock(order, index, showOrder) {
    const here = describePlace(order, index);
    if (!here) return null;
    const item = (slot) => (slot.kind === 'cue'
        ? { kind: 'cue', label: String(slot.title || '').slice(0, 60) }
        : { kind: 'song', songId: slot.id });
    const run = {
        position: here.position,
        total: here.total,
        showOrder: showOrder !== false,
        current: here.song.kind === 'cue' ? { kind: 'cue', label: String(here.song.title || '').slice(0, 60) } : { kind: 'song' },
    };
    if (here.next) run.next = item(here.next);
    return run;
}

/**
 * What a follower draws for a `run` block, or null when the block is unusable.
 * @param {object} run  The server's follower shape
 * @param {boolean} [sawCue=false]  A step that is not a song has been seen in this service
 * @returns {{noun:string, position:number, total:number, isCue:boolean, title:string,
 *            countText:string, nextText:string, showOrder:boolean, last:boolean}|null}
 */
export function followerRunView(run, sawCue) {
    if (!run || typeof run !== 'object') return null;
    const position = Number.isInteger(run.position) ? run.position : 0;
    const total = Number.isInteger(run.total) ? run.total : 0;
    if (position < 1 || total < position) return null;
    const isCue = !!(run.current && run.current.kind === 'cue');
    const nextIsCue = !!(run.next && run.next.kind === 'cue');
    const noun = (isCue || nextIsCue || sawCue) ? 'Step' : 'Song';
    const last = position >= total;
    let nextText;
    if (last) nextText = `Last ${noun.toLowerCase()}`;
    else if (nextIsCue) nextText = `Next: ${String(run.next.label || '').trim() || 'next step'}`;
    else if (run.next && run.next.kind === 'song' && run.next.available === true && typeof run.next.title === 'string' && run.next.title !== '') nextText = `Next: ${run.next.title}`;
    else nextText = `Next: ${noun.toLowerCase()} ${position + 1} of ${total}`;
    return {
        noun, position, total, isCue,
        title: isCue ? String((run.current && run.current.label) || '').trim() || 'Next step' : '',
        countText: `${noun} ${position} of ${total}`,
        nextText,
        showOrder: run.showOrder !== false,
        last,
    };
}

/**
 * The follower's order sheet: one row per step, "done / now / next / later".
 * The server tells a follower only the place and what is next, so only those
 * rows carry a name; the others are numbered. Capped at 200 rows.
 * @param {ReturnType<typeof followerRunView>} view
 * @returns {Array<{n:number, state:'done'|'now'|'next'|'later', text:string}>}
 */
export function followerOrderRows(view) {
    if (!view) return [];
    const rows = [];
    const count = Math.min(view.total, 200);
    for (let n = 1; n <= count; n++) {
        const state = n < view.position ? 'done' : n === view.position ? 'now' : n === view.position + 1 ? 'next' : 'later';
        let text = `${view.noun} ${n}`;
        if (state === 'now' && view.isCue) text = view.title;
        if (state === 'next') text = view.nextText.replace(/^Next: /, '');
        rows.push({ n, state, text });
    }
    return rows;
}

/* ---------------------------------------------------------------------------
 * "Ready for Worship" (#2305, D-037 extras, plan phase W7)
 *
 * ELI5: before the service starts, the leader taps "Ready for Worship" to see
 * whether every song in the running order is saved on this device, so the
 * service still works with no signal. These are the pure parts: which songs to
 * check, what the answer says in words, and the address a song is saved under.
 * Looking in the cache and asking for songs to be saved is in service-ready.js.
 * ------------------------------------------------------------------------- */

/** The address a song's page data is saved under (the same one the Save Offline button uses). */
export function readySongUrl(songId) {
    return `/api?page=song&id=${encodeURIComponent(songId)}`;
}

/**
 * The songs to check: every song once, in running order. Cue cards have nothing
 * to save, and a song used twice only needs saving once.
 * @param {Array<{id:string, kind?:string, title:?string}>} order From buildRunningOrder()
 * @returns {Array<{id:string, title:?string}>}
 */
export function readySongs(order) {
    const seen = new Set();
    const out = [];
    for (const slot of Array.isArray(order) ? order : []) {
        if (!slot || typeof slot.id !== 'string' || isCueId(slot.id) || seen.has(slot.id)) continue;
        seen.add(slot.id);
        out.push({ id: slot.id, title: slot.title || null });
    }
    return out;
}

/**
 * Sort the songs into saved and missing.
 * @param {Array<{id:string, title:?string}>} songs From readySongs()
 * @param {Set<string>} savedIds Ids found saved on this device
 * @returns {{total:number, saved:number, missing:Array<{id:string,title:?string}>, rows:Array<{id:string,title:?string,saved:boolean}>, ready:boolean}}
 */
export function readySummary(songs, savedIds) {
    const rows = songs.map((s) => ({ id: s.id, title: s.title, saved: savedIds.has(s.id) }));
    const missing = rows.filter((r) => !r.saved).map((r) => ({ id: r.id, title: r.title }));
    return { total: rows.length, saved: rows.length - missing.length, missing, rows, ready: rows.length > 0 && missing.length === 0 };
}

/** The one-sentence answer, in plain words. */
export function readyHeadline(sum) {
    if (sum.total === 0) return 'There are no songs in this set list to save.';
    if (sum.ready) return sum.total === 1 ? 'Ready. The song is saved on this device.' : `Ready. All ${sum.total} songs are saved on this device.`;
    const n = sum.missing.length;
    return `${sum.saved} of ${sum.total} songs are saved on this device. ${n} ${n === 1 ? 'is' : 'are'} not saved yet.`;
}
