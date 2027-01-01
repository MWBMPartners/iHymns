/**
 * iHymns — lines per slide: the rules (#2569, D-240)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: "lines per slide" cuts each verse or chorus into slides of at most that
 * many lines; 0 keeps the whole section on one slide. This file says which
 * number is in force, where the cuts go, and keeps your usual number. It draws
 * nothing (js/modules/slide-lines-control.js is what you see).
 *
 * Detail: a classic script, like pp7-looks.js, so the public pages, both
 * editors and Node tests share it. A CHOICE is {mode:'own', lines:N} or
 * {mode:'org', org:ID} (follow that church); null means "not set", which is
 * not the same as 0: not set follows the church.
 */
/* global module */
(function (global) {
    'use strict';

    /* max: the most lines a slide may be asked for; picker: the most offered in the list. */
    var LIMITS = { max: 20, picker: 8 };

    /* A whole number from 0 to 20, or null for anything else. */
    function count(value) {
        var n = typeof value === 'string' && /^\d{1,3}$/.test(value.trim()) ? Number(value) : value;
        return typeof n === 'number' && Number.isInteger(n) && n >= 0 && n <= LIMITS.max ? n : null;
    }

    function normalise(value) {
        if (!value || typeof value !== 'object') return null;
        if (value.mode === 'own') {
            var lines = count(value.lines);
            return lines === null ? null : { mode: 'own', lines: lines };
        }
        if (value.mode === 'org') {
            var org = Number(value.org);
            return Number.isInteger(org) && org > 0 ? { mode: 'org', org: org } : null;
        }
        return null;
    }

    /* The churches (from my_organisations) that set a number. */
    function churchesFrom(organisations) {
        return (Array.isArray(organisations) ? organisations : []).map(function (org) {
            var set = org && org.exportDefaults && org.exportDefaults.linesPerSlide;
            var lines = set ? count(set.lines) : null;
            return lines === null ? null : { id: Number(org.id), name: String(org.name || ''), lines: lines };
        }).filter(Boolean);
    }

    /* Which number is used: just this time, then the person's usual, then the
       church, then the whole section. Churches that disagree are never guessed
       between (`ask`). A followed church that has gone counts as not set. */
    function resolve(input) {
        var given = input || {};
        var once = normalise(given.once);
        var chosen = once || normalise(given.saved);
        var churches = (given.churches || []).filter(function (c) { return count(c.lines) !== null; });
        function fromChurch(c) { return { lines: count(c.lines), from: 'church', church: c, ask: false }; }
        if (chosen && chosen.mode === 'own') {
            return { lines: chosen.lines, from: once ? 'once' : 'usual', church: null, ask: false };
        }
        if (chosen) {
            var followed = churches.filter(function (c) { return Number(c.id) === chosen.org; })[0];
            if (followed) return fromChurch(followed);
        }
        if (churches.length && churches.every(function (c) { return count(c.lines) === count(churches[0].lines); })) {
            return fromChurch(churches[0]);
        }
        return { lines: 0, from: 'none', church: null, ask: churches.length > 1 };
    }

    /* Does this line, chord or note cell hold anything? */
    function holds(cell) {
        if (cell === null || cell === undefined) return false;
        if (typeof cell === 'string') return cell.trim() !== '';
        if (typeof cell === 'object') return Object.keys(cell).length > 0;
        return true;
    }

    /* How one unbroken run of `length` lines is cut when at most `per` fit on
       a slide: the number of lines on each slide. `leftover` is how the lines
       that do not divide evenly are handled (D-241). Only the default,
       'strict' (5 at 2 is 2, 2, 1), is built; any other value means the same. */
    function slideSizes(length, per, leftover) {
        var sizes = [];
        for (var rest = length; rest > 0; rest -= per) sizes.push(Math.min(per, rest));
        return sizes;
    }

    /* Which lines go on which slide: a list of slides, each a list of line
       numbers (from 0). `carried` holds the arrays that run beside the lines
       (chords, notes). When splitting, an empty line ends the slide and is
       dropped, unless a chord or note sits on it. With 0, every line is kept
       on one slide, exactly as it is. */
    function slideRanges(lines, carried, n, leftover) {
        var src = Array.isArray(lines) ? lines : [];
        var per = count(n) || 0;
        if (!per) return [src.map(function (line, i) { return i; })];
        var beside = (carried || []).filter(Array.isArray);
        var out = [];
        var run = [];
        function close() {
            slideSizes(run.length, per, leftover).forEach(function (size) { out.push(run.splice(0, size)); });
        }
        for (var i = 0; i < src.length; i++) {
            var empty = !holds(src[i]) && !beside.some(function (cells) { return holds(cells[i]); });
            if (empty) { close(); } else { run.push(i); }
        }
        close();
        return out.length ? out : [[]];
    }

    /* ---- the person's usual, kept on this device ---------------------- */

    /* The twins of STORAGE_LINES_PER_SLIDE(_UNSENT) in js/constants.js. */
    var KEY = 'ihymns_lines_per_slide';
    var UNSENT_KEY = 'ihymns_lines_per_slide_unsent';
    /* The number the song editor remembered before this setting existed. */
    var OLD_KEY = 'ihymns_export_lines_per_slide';
    var thisPage;   /* for when storage is blocked: the choice lasts this page */
    var listeners = [];

    function store(choice) {
        try {
            if (choice) global.localStorage.setItem(KEY, JSON.stringify(choice));
            else global.localStorage.removeItem(KEY);
            thisPage = undefined;
        } catch (e) { thisPage = choice; }
    }

    /* The saved choice, or null for not set. The older editor number is moved
       over once; its 0 was only the starting value, so it means not set. */
    function readSaved() {
        if (thisPage !== undefined) return thisPage;
        try {
            var saved = global.localStorage.getItem(KEY);
            if (saved !== null) return normalise(JSON.parse(saved));
            var old = global.localStorage.getItem(OLD_KEY);
            if (old === null) return null;
            global.localStorage.removeItem(OLD_KEY);
            var n = count(Math.min(parseInt(old, 10), LIMITS.max));
            if (!n) return null;
            store({ mode: 'own', lines: n });
            return { mode: 'own', lines: n };
        } catch (e) { return null; /* storage blocked or damaged: nothing saved */ }
    }

    /* Keep a choice the person made (null: not set) and tell the account sync.
       The editors have no sync, so they leave a mark for the next page that has. */
    function saveUsual(choice) {
        var next = choice ? normalise(choice) : null;
        if (choice && !next) return null;
        store(next);
        var app = global.iHymnsApp;
        if (app && typeof app.syncStorage === 'function') {
            app.syncStorage(KEY);
        } else {
            try { global.localStorage.setItem(UNSENT_KEY, '1'); } catch (e) { /* nothing to send later */ }
        }
        listeners.slice().forEach(function (fn) {
            if (fn() === false) listeners.splice(listeners.indexOf(fn), 1);
        });
        return next;
    }

    /* A control showing the choice. It returns false once it is gone. */
    function onUsualChange(fn) { listeners.push(fn); }

    var api = { LIMITS: LIMITS, count: count, normalise: normalise, churchesFrom: churchesFrom,
        resolve: resolve, slideRanges: slideRanges, KEY: KEY, UNSENT_KEY: UNSENT_KEY, OLD_KEY: OLD_KEY,
        readSaved: readSaved, saveUsual: saveUsual, onUsualChange: onUsualChange };

    global.iHymnsSlideLines = api;
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
