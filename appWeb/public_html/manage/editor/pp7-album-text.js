/**
 * iHymns — the words in ProPresenter's Album box, made from tags (#2486, D-197)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: a "choice" is a row of parts, such as songbook name, abbreviation and
 * song number, each with its own punctuation. This file turns a choice and a
 * song into the text. A part with nothing to say disappears, punctuation and
 * all, so there are no stray brackets or "#".
 *
 * Detail: one classic script with no page and no storage, so it works on the
 * public pages, in the editors and in Node tests (the stored choice is read in
 * pp7-looks.js). The tag list is fixed: nothing a person types is run or used
 * as a name to look anything up. A part is
 * { k: tag or 'text', join?, before?, after?, v? (text only) }.
 * Plan: docs/plans/propresenter-album-text-2296.md sections 3 to 5.
 */
/* global module */
(function (global) {
    'use strict';

    var LIMITS = {
        parts: 12,       /* parts in one choice */
        affix: 12,       /* join, before and after, each */
        text: 60,        /* fixed text */
        bytes: 4096,     /* the whole choice, as stored for one person */
        output: 255      /* the Album text; ProPresenter's own limit is not known */
    };

    function clean(value) {
        return String(value == null ? '' : value).replace(/[\r\n\t\u2028\u2029]+/g, ' ').trim();
    }

    /* A number of 0, or none, is nothing to write. */
    function number(value) {
        var text = clean(value);
        return /^-?0*$/.test(text) ? '' : text;
    }

    function tag(key, name, group, value) {
        return { key: key, name: name, group: group, value: value };
    }

    /* Release album and its year are not here: we hold no album titles (#2487). */
    var TAGS = [
        tag('songbook.name', 'Songbook name', 'Songbook', function (s) { return clean(s.songbookName); }),
        tag('songbook.abbr', 'Songbook abbreviation', 'Songbook', function (s, showsName) {
            var abbr = clean(s.songbookDisplayAbbr) || clean(s.songbook);
            /* The same as the book's name, in a style that shows the name too:
               saying it twice helps nobody (as ihymns_songbook_show_abbr()
               does on the site). */
            return showsName && abbr.toLowerCase() === clean(s.songbookName).toLowerCase() ? '' : abbr;
        }),
        tag('song.number', 'Song number', 'Songbook', function (s) { return number(s.number); }),
        tag('songbook.publisher', 'Songbook publisher', 'Songbook', function (s) { return clean(s.songbookPublisher); }),
        tag('songbook.year', 'Songbook year or edition', 'Songbook', function (s) { return clean(s.songbookYear); }),
        tag('song.title', 'Song title', 'Song', function (s) { return clean(s.title); }),
        tag('song.subtitle', 'Subtitle', 'Song', function (s) { return clean(s.subtitle); }),
        tag('song.tune', 'Tune', 'Song', function (s) { return clean(s.tuneName); }),
        tag('song.metre', 'Metre', 'Song', function (s) { return clean(s.tuneMeter); }),
        tag('song.key', 'Key', 'Song', function (s) { return clean(s.songKey); }),
        tag('song.firstPublished', 'First published', 'Song', function (s) { return number(s.firstPublishedYear); }),
        tag('song.copyrightYears', 'Copyright year(s)', 'Song', function (s) { return clean(s.copyrightYears); }),
        tag('song.copyrightHolder', 'Copyright holder', 'Song', function (s) { return clean(s.copyrightHolder); }),
        tag('song.ccli', 'CCLI song number', 'Song', function (s) { return number(s.ccli); }),
        tag('song.id', 'iHymns reference', 'Song', function (s) { return clean(s.id); })
    ];

    function findTag(key) {
        for (var i = 0; i < TAGS.length; i++) {
            if (TAGS[i].key === key) return TAGS[i];
        }
        return null;
    }

    var NAME = { k: 'songbook.name' };
    function num(join, before) {
        var part = { k: 'song.number', before: before };
        if (join) part.join = join;
        return part;
    }
    var ABBR_IN_BRACKETS = { k: 'songbook.abbr', join: ' ', before: '(', after: ')' };

    /* The ready-made styles; the first is the standard one. `name` is the
       style shown with an example songbook. */
    var STYLES = [
        { key: 'standard', name: 'Mission Praise (MP) #1008', parts: [NAME, ABBR_IN_BRACKETS, num(' ', '#')] },
        { key: 'brackets-no', name: 'Mission Praise (MP) No. 1008', parts: [NAME, ABBR_IN_BRACKETS, num(' ', 'No. ')] },
        { key: 'comma-no', name: 'Mission Praise, no. 1008', parts: [NAME, num(', ', 'no. ')] },
        { key: 'name-hash', name: 'Mission Praise #1008', parts: [NAME, num(' ', '#')] },
        { key: 'abbr-hash', name: 'MP #1008', parts: [{ k: 'songbook.abbr' }, num(' ', '#')] },
        { key: 'number-first', name: '#1008 Mission Praise', parts: [num('', '#'), { k: 'songbook.name', join: ' ' }] },
        { key: 'name', name: 'Mission Praise', parts: [NAME] }
    ];

    var CONTROL = /[\u0000-\u001F\u007F-\u009F\u2028\u2029]/;
    /* A tag name is checked by shape, not against TAGS, so an older page keeps
       a choice holding a newer tag (which writes nothing there). */
    var TAG_KEY = /^[A-Za-z][A-Za-z0-9]{0,30}(\.[A-Za-z][A-Za-z0-9]{0,30}){0,2}$/;

    function isObject(value) {
        return value !== null && typeof value === 'object' && !Array.isArray(value);
    }

    function shortText(value, max) {
        return typeof value === 'string' && !CONTROL.test(value) && Array.from(value).length <= max;
    }

    function bytes(text) {
        return encodeURIComponent(text).replace(/%[0-9A-F]{2}/g, 'x').length;
    }

    function normaliseParts(parts) {
        if (!Array.isArray(parts) || parts.length < 1 || parts.length > LIMITS.parts) return null;
        var out = [];
        for (var i = 0; i < parts.length; i++) {
            var part = parts[i];
            if (!isObject(part) || typeof part.k !== 'string' || !TAG_KEY.test(part.k)) return null;
            var copy = { k: part.k };
            var affixes = ['join', 'before', 'after'];
            for (var a = 0; a < affixes.length; a++) {
                var text = part[affixes[a]];
                if (text === undefined || text === '') continue;
                if (!shortText(text, LIMITS.affix)) return null;
                copy[affixes[a]] = text;
            }
            if (part.k === 'text') {
                /* Words are what a text part is for, so one without any is damaged. */
                if (!part.v || !shortText(part.v, LIMITS.text)) return null;
                copy.v = part.v;
            }
            out.push(copy);
        }
        return out;
    }

    /**
     * A saved choice made safe, or null when it is damaged or over a limit
     * (which then counts as nothing saved).
     * { mode: 'off' } | { mode: 'own', parts } | { mode: 'org', org: number }
     */
    function normalise(value) {
        if (!isObject(value)) return null;
        if (value.mode === 'off') return { mode: 'off' };
        if (value.mode === 'org') {
            return Number.isInteger(value.org) && value.org > 0 ? { mode: 'org', org: value.org } : null;
        }
        if (value.mode !== 'own') return null;
        var parts = normaliseParts(value.parts);
        if (!parts) return null;
        var out = { mode: 'own', parts: parts };
        return bytes(JSON.stringify(out)) <= LIMITS.bytes ? out : null;
    }

    /* Whole characters only: never between the halves of an emoji, or a letter
       and its accent. */
    function characters(text) {
        if (typeof Intl !== 'undefined' && Intl.Segmenter) {
            return Array.from(new Intl.Segmenter().segment(text), function (s) { return s.segment; });
        }
        return text.match(/\P{M}\p{M}*(?:\u200D\P{M}\p{M}*)*|\p{M}+/gu) || [];
    }

    function cut(text) {
        if (Array.from(text).length <= LIMITS.output) return text;
        var out = '';
        var length = 0;
        var all = characters(text);
        for (var i = 0; i < all.length; i++) {
            length += Array.from(all[i]).length;
            if (length > LIMITS.output) break;
            out += all[i];
        }
        return out;
    }

    /** The text for one song. '' means: leave the Album box blank. */
    function render(parts, song) {
        if (!Array.isArray(parts)) return '';
        song = song || {};
        var out = '';
        var tags = 0;
        var filled = 0;
        var showsName = parts.some(function (part) { return part.k === 'songbook.name'; });
        parts.forEach(function (part) {
            var value = '';
            if (part.k === 'text') {
                value = clean(part.v);
            } else {
                tags++;
                var known = findTag(part.k);
                value = known ? known.value(song, showsName) : '';
                if (value) filled++;
            }
            if (!value) return;   /* its punctuation goes with it */
            out += (out ? part.join || '' : '') + (part.before || '') + value + (part.after || '');
        });
        return tags && !filled ? '' : cut(out);
    }

    /* A church's default: { id, name, on, parts }. Anything damaged is no default. */
    function churchDefault(church) {
        if (!isObject(church)) return null;
        var chosen = church.on === false ? { mode: 'off' }
            : church.on === true ? normalise({ mode: 'own', parts: church.parts }) : null;
        return chosen ? { id: church.id, name: church.name, parts: chosen.parts || null } : null;
    }

    /**
     * Which choice is in force: just this time, then the person's usual one,
     * then their church's default, then blank.
     * @returns {{parts: Array|null, from: string, church: Object|null, ask: boolean}}
     *   parts null = blank; ask = churches differ, so the person must pick one.
     */
    function resolve(input) {
        input = input || {};
        var churches = (input.churches || []).map(churchDefault).filter(Boolean);

        function answer(parts, from, church, ask) {
            return { parts: parts, from: from,
                church: church ? { id: church.id, name: church.name } : null, ask: ask === true };
        }

        var levels = [['once', input.once], ['usual', input.saved]];
        for (var i = 0; i < levels.length; i++) {
            var chosen = normalise(levels[i][1]);
            if (!chosen) continue;
            if (chosen.mode !== 'org') return answer(chosen.parts || null, levels[i][0]);
            var followed = churches.filter(function (c) { return c.id === chosen.org; })[0];
            /* Left that church, or it cleared its default: as if nothing were saved. */
            if (followed) return answer(followed.parts, 'church', followed);
        }

        if (!churches.length) return answer(null, 'none');
        var first = JSON.stringify(churches[0].parts);
        var same = churches.every(function (c) { return JSON.stringify(c.parts) === first; });
        return same ? answer(churches[0].parts, 'church', churches[0]) : answer(null, 'none', null, true);
    }

    var api = {
        TAGS: TAGS, STYLES: STYLES, LIMITS: LIMITS,
        normalise: normalise, render: render, resolve: resolve
    };

    global.iHymnsPP7Album = api;
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
