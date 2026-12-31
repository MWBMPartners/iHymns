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
 * Used when copying is added (plan step 12c).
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
            return [Number(value.id) > 0 ? `${name} (tune record)` : name];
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
            return [Number(value.cityId) > 0 ? `${value.name} (matched to a place)` : value.name];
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
