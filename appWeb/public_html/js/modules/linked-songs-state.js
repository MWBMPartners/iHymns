/**
 * iHymns — the decisions behind the Linked songs page (#2441, plan step 12b)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the server answers with a number (the HTTP status) and a short word (the reason). This
 * file turns those into "what should the screen do now", sorts a comparison into what differs,
 * what has been marked correct and what matches, and writes a stored value out as lines of text.
 *
 * DETAILED: every function is pure — no page, no network — so Node can test it
 * (tests/test-linked-songs-state.js). The screen (linked-songs.js) decides nothing from the
 * server's sentence, only from the status and `reason` (rule #35).
 * Plan: docs/plans/linked-details-screens-2441.md, sections 3 and 9.
 */

/** At most this many copies beside the song itself (the server takes 51 songs in all). */
export const MAX_OTHERS = 50;

/**
 * What the reply to "compare this set" means.
 *
 * @param {number} status HTTP status; 0 when there was no reply at all.
 * @param {?object} data  The reply's JSON, or null when it was not JSON.
 * @returns {{kind:string, members?:string[]}}
 */
export function readState(status, data) {
    if (status === 0) return { kind: 'network' };
    const reason = data && typeof data.reason === 'string' ? data.reason : '';
    if (status === 200) return { kind: data && data.ok === true ? 'ok' : 'server_error' };
    if (status === 401) return { kind: 'signed_out' };
    if (status === 403) return { kind: reason === 'csrf' ? 'csrf' : 'forbidden' };
    if (status === 404) return { kind: 'not_found' };
    if (status === 409 && (reason === 'not_linked' || reason === 'not_ready')) return { kind: reason };
    if (status === 422 && reason === 'too_many') {
        return { kind: 'too_many', members: Array.isArray(data.members) ? data.members.map(String) : [] };
    }
    if (status === 422 && reason === 'bad_request') return { kind: 'bad_request' };
    return { kind: 'server_error' };
}

/**
 * What the reply to saving an answer or a mark means, and whether to load the set again.
 *
 * @returns {{kind:string, reload:boolean}}
 */
export function writeState(status, data) {
    const out = (kind, reload = false) => ({ kind, reload });
    /* No reply, or a "yes" that cannot be read: it may or may not have been saved. */
    if (status === 0 || (status === 200 && !(data && data.ok === true))) return out('unknown', true);
    if (status === 200) return out('saved', true);
    const reason = data && typeof data.reason === 'string' ? data.reason : '';
    if (status === 401) return out('signed_out');
    if (status === 403) return out(reason === 'csrf' ? 'csrf' : 'forbidden');
    if (status === 409 && reason === 'not_ready') return out('not_ready');
    if (status === 404 || status === 409 || status === 422) return out('changed', true);
    return out('failed');
}

/** The copies compared with the copy-from song, in the order the server sent them. */
export function otherSongIds(data) {
    return Object.keys(data.songs || {}).filter((id) => id !== data.sourceId);
}

/** `same`: nothing differs. `all_marked`: every difference is marked correct. `differs`: the rest. */
export function setSummary(data) {
    const any = (map) => Object.values(map || {}).some((keys) => keys.length > 0);
    if (!any(data.differences)) return 'same';
    return any(data.outOfStep) ? 'differs' : 'all_marked';
}

/**
 * Which details of one copy go where.
 *
 * @returns {{open:string[], marked:string[], matching:{key:string,unavailable:boolean}[], nothingToAdd:boolean}}
 *   `nothingToAdd`: it differs, but nothing can be copied onto it from the copy-from song.
 */
export function cardModel(data, songId) {
    const differs = data.differences[songId] || [];
    const open = data.outOfStep[songId] || [];
    const unavailable = (data.songs[songId] && data.songs[songId].unavailable) || {};
    const offerable = data.offerable[songId] || [];
    return {
        open: open.slice(),
        marked: differs.filter((k) => !open.includes(k)),
        matching: (data.fields || []).map((f) => f.key).filter((k) => !differs.includes(k))
            .map((key) => ({ key, unavailable: Object.prototype.hasOwnProperty.call(unavailable, key) })),
        nothingToAdd: open.length > 0 && !open.some((k) => offerable.includes(k)),
    };
}

const ANSWERS = {
    words: [['same', 'Same'], ['altered', 'Slightly altered'], ['different', 'Different'], ['unknown', 'Not sure']],
    music: [['same', 'Same'], ['different', 'Different'], ['unknown', 'Not sure']],
};

/**
 * The buttons for "are the words / is the music the same?". Only a person's own answer is shown
 * as pressed. A recorded translation is not asked about: it wins over any answer.
 */
export function answerButtons(kind, current) {
    if (current.from === 'translation') return [];
    return ANSWERS[kind].map(([value, label]) => ({ value, label, pressed: current.from === 'person' && current.answer === value }));
}

/** The current answer and where it came from, as sentences. */
export function answerSentences(kind, current) {
    const word = { same: 'The same', altered: 'Slightly altered', different: 'Different', unknown: 'Not known', translation: 'A translation' };
    const from = {
        translation: 'One is recorded as a translation of the other.',
        person: 'A person gave this answer.',
        identical: 'The words are identical.',
        tune: kind === 'music' && current.answer === 'same' ? 'Both copies name the same tune record.' : 'The copies name different tune records.',
        none: 'Nobody has answered, and the facts do not settle it.',
    };
    const out = [`${word[current.answer] || 'Not known'}. ${from[current.from] || from.none}`];
    if (current.lapsed) {
        out.push(`${kind === 'words' ? 'The words have' : 'The tune has'} changed since this was answered. Please look again.`);
    }
    return out;
}

/**
 * After a set is loaded again, keep the choices that are still offered and list the others.
 *
 * @param {object} choices [songId][field] => action.
 * @param {object} plan    The preview's plan: [songId][field].offers.
 * @returns {{kept:object, dropped:{songId:string,field:string}[]}}
 */
export function keepChoices(choices, plan) {
    const kept = {};
    const dropped = [];
    for (const [songId, rows] of Object.entries(choices || {})) {
        for (const [field, action] of Object.entries(rows)) {
            const offers = plan && plan[songId] && plan[songId][field] ? plan[songId][field].offers : null;
            if (offers && Object.prototype.hasOwnProperty.call(offers, action)) {
                (kept[songId] = kept[songId] || {})[field] = action;
            } else {
                dropped.push({ songId, field });
            }
        }
    }
    return { kept, dropped };
}

/** The copy-from song named in the address, or '' when it is not one of the set's songs any more. */
export function knownSource(sourceId, members) {
    const wanted = String(sourceId || '').toLowerCase();
    return members.some((id) => id.toLowerCase() === wanted) ? sourceId : '';
}

/** A copy's songbook and number. A song with no number shows the songbook alone, never "0". */
export function songName(song) {
    return Number(song.number) > 0 ? `${song.songbook} ${song.number}` : song.songbook;
}

/** The songs to ask for when a set has too many copies: the song, the copy-from song, then the ticked ones. */
export function chooserIds(songId, sourceId, chosen) {
    const ids = [...new Set([songId, sourceId, ...chosen].filter(Boolean))];
    return ids.slice(0, MAX_OTHERS + 1);
}

/** One stored value as lines of plain text. `song` gives the title beside alternative titles. */
export function valueLines(key, value, song) {
    const blank = ['(blank)'];
    const lines = (list) => (list.length ? list : blank);
    switch (key) {
        case 'tune': {
            const name = String(value.name || '').trim();
            if (!name && !(Number(value.id) > 0)) return blank;
            /* The number tells two records with the same name apart. */
            return [Number(value.id) > 0 ? `${name} (tune record ${Number(value.id)})` : name];
        }
        case 'copyright': {
            const out = [];
            if (value.statement) out.push(value.statement);
            if (value.years) out.push(`Years: ${value.years}`);
            for (const h of value.holders || []) out.push(`${h.name} (${h.role})`);
            return lines(out);
        }
        case 'originCity':
            if (!value.name) return blank;
            return [Number(value.cityId) > 0 ? `${value.name} (matched to place ${Number(value.cityId)})` : value.name];
        case 'themes':
            return lines((value || []).map((t) => t.name));
        case 'altTitles':
            return [`Title: ${(song && song.title) || ''}`,
                ...(value || []).map((t) => (t.language ? `${t.title} (${t.language})` : t.title))];
        default:
            if (Array.isArray(value)) return lines(value.map(String));
            return value === null || value === undefined || String(value) === '' ? blank : [String(value)];
    }
}

/* ------------------------------------------------------------- copying (plan sections 3 to 5) */

/** What each action is called in the "What to do" drop-down. */
export const ACTION_LABELS = { fill: 'Fill in', add: 'Add what is missing', replace: 'Replace' };

/** The planner's rows for the differences still open: the only rows that get a drop-down. */
export function openPlan(data, plan) {
    const out = {};
    for (const [songId, keys] of Object.entries(data.outOfStep || {})) {
        for (const key of keys) {
            const row = plan && plan[songId] && plan[songId][key];
            if (row && Object.keys(row.offers || {}).length > 0) (out[songId] = out[songId] || {})[key] = row;
        }
    }
    return out;
}

/** The action chosen for one detail: the person's own, else the suggested one; '' is leave. */
export function chosenAction(touched, suggested, songId, key) {
    const mine = touched[songId];
    if (mine && Object.prototype.hasOwnProperty.call(mine, key)) return mine[key];
    return (suggested[songId] || {})[key] || '';
}

/** [songId][field] => action, for every drop-down that is not on "Leave as it is". */
export function chosenChoices(open, suggested, touched) {
    const out = {};
    for (const [songId, rows] of Object.entries(open)) {
        for (const key of Object.keys(rows)) {
            const action = chosenAction(touched, suggested, songId, key);
            if (action && Object.prototype.hasOwnProperty.call(rows[key].offers, action)) (out[songId] = out[songId] || {})[key] = action;
        }
    }
    return out;
}

/** Has the person changed anything from how it started? Opening a set and changing nothing is not a change. */
export function choicesDirty(suggested, touched) {
    return Object.entries(touched).some(([songId, rows]) =>
        Object.entries(rows).some(([key, action]) => action !== ((suggested[songId] || {})[key] || '')));
}

/** The person's own choices after a reload: those still possible, and the list of those that are not. */
export function keepTouched(touched, open) {
    const picked = {};
    const left = {};
    for (const [songId, rows] of Object.entries(touched)) {
        for (const [key, action] of Object.entries(rows)) {
            if (action) (picked[songId] = picked[songId] || {})[key] = action;
            else if (open[songId] && open[songId][key]) (left[songId] = left[songId] || {})[key] = '';
        }
    }
    const { kept, dropped } = keepChoices(picked, open);
    for (const [songId, rows] of Object.entries(left)) kept[songId] = { ...rows, ...(kept[songId] || {}) };
    return { touched: kept, dropped };
}

/**
 * "Choose for all copies": the choices that setting one detail to one action makes. An empty
 * `action` means leave it; a null `key` means every detail.
 */
export function chooseForAll(open, key, action) {
    const out = {};
    for (const [songId, rows] of Object.entries(open)) {
        for (const [field, row] of Object.entries(rows)) {
            if (key !== null && field !== key) continue;
            if (action && !Object.prototype.hasOwnProperty.call(row.offers, action)) continue;
            (out[songId] = out[songId] || {})[field] = action;
        }
    }
    return out;
}

const plural = (n, one, many = one + 's') => `${n} ${n === 1 ? one : many}`;
const countDetails = (map) => Object.values(map || {}).reduce((n, rows) => n + (Array.isArray(rows) ? rows.length : Object.keys(rows).length), 0);

/** "6 details to 3 songs". */
export function sizeOf(choices) {
    return `${plural(countDetails(choices), 'detail')} to ${plural(Object.keys(choices || {}).length, 'song')}`;
}

/** The body of the copy request: the preview's own four values, untouched. */
export function applyBody(preview) {
    return { sourceId: preview.sourceId, choices: preview.choices, fingerprints: preview.fingerprints, previewKey: preview.previewKey };
}

/** The server's warnings about copies confirmed as out of copyright (D-194), in its own words. */
export function warningMessages(preview) {
    return ((preview && preview.warnings) || []).map((w) => String(w.message));
}

/** The text of the box that asks before copying. */
export function confirmBody(preview, source = '') {
    return [...warningMessages(preview), `This copies ${sizeOf(preview.choices)}${source ? `, from ${source}` : ''}.`].join(' ');
}

const reasonOf = (data) => (data && typeof data.reason === 'string' ? data.reason : '');
const COMMON = (status, reason) => {
    if (status === 401) return 'signed_out';
    if (status === 403) return reason === 'csrf' ? 'csrf' : 'forbidden';
    if (status === 409 && reason === 'not_ready') return 'not_ready';
    return null;
};

/** What the reply to "Preview" means: `ok`, `nothing`, `reload`, `signed_out`, `csrf`, `forbidden`, `not_ready` or `failed`. */
export function previewState(status, data) {
    if (status === 200 && data && data.ok === true) {
        if ((data.blocked || []).length > 0) return 'reload';
        return data.changes > 0 ? 'ok' : 'nothing';
    }
    const reason = reasonOf(data);
    if (COMMON(status, reason)) return COMMON(status, reason);
    if (status === 404 || (status === 409 && reason === 'not_linked')) return 'reload';
    return 'failed';
}

/**
 * What the reply to "Copy" means. `reload`: load the set (and its history) again. `keepPreview`:
 * the same preview may be sent again, by the person, never by itself. Anything that is not a clear
 * answer is "unknown": the copy may have finished.
 */
export function applyState(status, data) {
    const out = (kind, reload = false, keepPreview = false) => ({ kind, reload, keepPreview });
    if (status === 200) return data && data.ok === true ? out('copied', true) : out('unknown', true);
    const reason = reasonOf(data);
    if (COMMON(status, reason)) return out(COMMON(status, reason), false, COMMON(status, reason) !== 'not_ready');
    if (status === 409 && reason === 'changed_since_preview') return out('changed', true);
    if (status === 409 && reason === 'not_as_previewed') return out('not_as_previewed', true);
    if (status === 409 || status === 404) return out('gone', true);
    if (status === 422 && reason === 'nothing_chosen') return out('nothing');
    if (status === 422 && reason === 'not_offered') return out('not_offered', true);
    if (status === 422 && (reason === 'bad_value' || reason === 'would_not_match')) return out('stopped');
    if (status === 422) return out('refused');
    if (status === 500 && reason === 'server_error') return out('failed', false, true);
    return out('unknown', true);
}

/** What the reply to "Undo" means, and whether to load again. */
export function undoState(status, data) {
    const out = (kind, reload = false) => ({ kind, reload });
    if (status === 200) return data && data.ok === true ? out('done', true) : out('unknown', true);
    const reason = reasonOf(data);
    if (COMMON(status, reason)) return out(COMMON(status, reason));
    if (status === 409 && reason === 'already_undone') return out('already', true);
    if (status === 404) return out('gone', true);
    if (status === 500 && reason === 'server_error') return out('failed');
    return out('unknown', true);
}

/**
 * The message after an undo. Built from `restored` and `left` alone: "undone by" and the batch's
 * status are filled in even when nothing was put back (#2480 item 5).
 *
 * @returns {{text:string, items:string[], again:boolean}} `items`: why each was left.
 */
export function undoMessage(result) {
    const back = countDetails(result.restored);
    const items = (result.left || []).map((l) => String(l.why));
    if (items.length === 0 && back > 0) {
        return { text: back === 1 ? 'Undone. 1 detail is back as it was.' : `Undone. ${back} details are back as they were.`, items, again: false };
    }
    if (back > 0) {
        const first = back === 1 ? '1 detail is back as it was.' : `${back} details are back as they were.`;
        return { text: `${first} ${items.length} ${items.length === 1 ? 'was' : 'were'} left alone:`, items, again: true };
    }
    return { text: items.length ? 'Nothing was put back:' : 'Nothing was put back.', items, again: items.length > 0 };
}

const UNDO_WORDS = {
    restored: 'put back',
    changed: 'left alone, changed since',
    song_removed: 'left alone, the song was removed',
    could_not_restore: 'could not be put back',
    merged: 'came from a song since merged into this one',
};

/** One copy in the history: each song with its details, and whether there is anything left to undo. */
export function batchModel(batch, labelOf) {
    const songs = Object.entries(batch.songs || {}).map(([songId, rows]) => ({
        songId,
        details: Object.entries(rows).map(([key, state]) => (UNDO_WORDS[state] ? `${labelOf(key)} (${UNDO_WORDS[state]})` : labelOf(key))),
    }));
    const anyLeft = Object.values(batch.songs || {}).some((rows) => Object.values(rows).some((s) => s !== 'restored' && s !== 'merged'));
    return { songs, canUndo: batch.status !== 'undone' && anyLeft };
}

/* ------------------------------------------------------------------ the list (plan section 2) */

/** The list so far with one more reply added. `checked` counts sets looked at, not sets listed. */
export function addListPage(list, data) {
    return {
        rows: [...list.rows, ...(data.groups || [])],
        checked: list.checked + (Number(data.checked) || 0),
        next: data.next === null || data.next === undefined ? null : Number(data.next),
    };
}

/**
 * What the list says about how far it looked. It never gives a total it has not worked out.
 *
 * @returns {{text:string, none:boolean}} `none`: there is nothing to put in a table.
 */
export function listSummary(list, all) {
    const none = list.rows.length === 0;
    const more = list.next !== null;
    if (!more && list.checked === 0) return { text: 'No songs are linked yet.', none };
    if (!more && none && !all) return { text: 'All linked songs have matching details, or their differences are marked as correct.', none };
    const differ = list.rows.filter((r) => !r.tooMany && r.differs.length > 0).length;
    const big = list.rows.filter((r) => r.tooMany).length;
    let text = `Checked ${plural(list.checked, 'set')} of linked songs. `
        + (differ === 0 ? 'None are out of step.' : `${differ} ${differ === 1 ? 'is' : 'are'} out of step.`);
    if (big > 0) text += ` ${big} ${big === 1 ? 'has' : 'have'} too many copies to check in one go.`;
    return { text, none };
}

/* ------------------------------------------------------------- joining two sets (plan section 7) */

/**
 * What the reply to a join request means. A preview writes nothing, so a reply that cannot be read
 * is a plain failure; after a real join it is "unknown": it may have happened.
 *
 * @returns {string} `ok`, `joined`, `same_songbook`, `changed`, `not_two_groups`, `not_found`,
 *   `busy`, `signed_out`, `csrf`, `forbidden`, `not_ready`, `failed` or `unknown`.
 */
export function joinState(status, data, preview) {
    const unsure = preview ? 'failed' : 'unknown';
    if (status === 200) return data && data.ok === true && data.preview === preview ? (preview ? 'ok' : 'joined') : unsure;
    const reason = reasonOf(data);
    if (COMMON(status, reason)) return COMMON(status, reason);
    if (status === 422 && reason === 'same_songbook') return 'same_songbook';
    if (status === 409 && reason === 'changed_since_preview') return 'changed';
    if (status === 409 && reason === 'not_two_groups') return 'not_two_groups';
    if (status === 400 || status === 404) return 'not_found';
    if (status === 503 && reason === 'busy') return 'busy';
    if (status === 500 && reason === 'server_error') return 'failed';
    return unsure;
}

/**
 * What the reply to "Link" (one song that is in no set yet) means. A 409 means that song is in a
 * set after all, so the two sets can be joined.
 */
export function linkState(status, data) {
    if (status === 200) return data && data.ok === true ? 'linked' : 'unknown';
    const reason = reasonOf(data);
    if (COMMON(status, reason)) return COMMON(status, reason);
    if (status === 422 && reason === 'same_songbook') return 'same_songbook';
    if (status === 409) return 'other_set';
    if (status === 400 || status === 404) return 'not_found';
    if (status === 503 && reason === 'busy') return 'busy';
    if (status === 500) return 'failed';
    return 'unknown';
}

/** The preview's lists as "this set" (the one holding `sourceId`) and "the other set". */
export function joinSides(preview, sourceId) {
    const wanted = String(sourceId).toLowerCase();
    const out = { here: [], there: [] };
    for (const songs of Object.values(preview.groups || {})) {
        out[songs.some((id) => id.toLowerCase() === wanted) ? 'here' : 'there'].push(...songs);
    }
    return out;
}

/** The text of the box that asks before joining. */
export function joinConfirm(sides) {
    return `This joins ${plural(sides.here.length, 'song')} with ${plural(sides.there.length, 'song')}. `
        + 'It cannot be undone in one step; you can unlink songs one at a time.';
}

/** The request that joins: the same two songs, and the lists the preview showed. */
export function joinBody(songIds, preview) {
    return { song_ids: songIds, preview: false, groups: preview.groups };
}

/* ------------------------------------------------------------------ out of copyright (plan section 6) */

/** One half (words or music) of one copy: `unmarked`, `marked` (not confirmed) or `confirmed`. */
export function pdCell(half) {
    if (!half || !half.flag) return 'unmarked';
    return half.confirmed ? 'confirmed' : 'marked';
}

/**
 * The request to confirm, or take back, one half of some songs. `which`: `lyrics` or `music`.
 * `extra`: `fingerprints` (what was shown) when confirming, `stamps` (what was made) when undoing.
 */
export function pdBody(op, which, songIds, extra = {}) {
    return { op, which, song_ids: songIds.slice(), ...extra };
}

/**
 * What the reply to it means. Only a clear refusal means nothing changed; anything else that is
 * not a readable "yes" is `unknown`, because it may have been saved.
 */
export function pdState(status, data) {
    if (status === 200) return data && data.ok === true ? 'ok' : 'unknown';
    if (status === 401) return 'signed_out';
    if (status === 403) return data && data.reason === 'csrf' ? 'csrf' : 'forbidden';
    if (status === 409) return data && data.reason === 'changed_since_preview' ? 'changed' : 'not_ready';
    if (status === 400 || status === 422 || status === 429) return 'refused';
    return 'unknown';
}
