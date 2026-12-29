/**
 * iHymns — the choices a ProPresenter export remembers (#2296 steps 7 and 8)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: the list of built-in slide looks, and the two things you choose once
 * and iHymns remembers on this device: what comes before the words (nothing,
 * a title slide, or a title slide then an empty one), which look to use, and
 * whether the songbook and number go in the Album box (off unless ticked).
 *
 * Detail: one classic script, so it works on the public pages (imported by
 * js/modules/pp7-options.js), in both editors, and in Node tests. This is the
 * ONLY list of looks; the exporter and every screen read it from here.
 *
 * "plain" changes nothing: the file is the same as before looks existed.
 * Bold, outline, shadow and section colours are written the way the real
 * ProPresenter files in tests/fixtures/propresenter/ write them. Lower third,
 * left alignment and a slide background colour have not been tried in
 * ProPresenter itself yet.
 */
/* global module */
(function (global) {
    'use strict';

    var STORAGE_KEY = 'ihymns_pp7_options';

    var PRE_SLIDES = [
        { key: 'lyrics', name: 'Words only' },
        { key: 'title', name: 'Title slide first' },
        { key: 'title-blank', name: 'Title slide, then empty slide' }
    ];

    function rgb(r, g, b) { return { red: r / 255, green: g / 255, blue: b / 255, alpha: 1 }; }

    var WHITE = rgb(255, 255, 255);

    /* Section colours as the real files use them: blue verses, red chorus,
       purple bridge, green interlude, grey for anything else. */
    var SECTION_COLOURS = {
        'verse': rgb(0, 119, 204),
        'chorus': rgb(178, 34, 34),
        'refrain': rgb(178, 34, 34),
        'bridge': rgb(118, 0, 204),
        'tag': rgb(204, 41, 41),
        'interlude': rgb(36, 179, 76),
        'intro': rgb(36, 179, 76),
        'other': rgb(105, 105, 105)
    };

    /* size is in points; align 'c' or 'l'; box 'full' or 'lower' (lower third). */
    var BASE = {
        size: 80, bold: false, chorusBold: false, chorusItalic: false,
        colour: WHITE, chorusColour: null, align: 'c', box: 'full',
        shadow: false, outline: false, sectionColours: false, background: null
    };

    function look(key, name, changes) {
        return Object.assign({ key: key, name: name }, BASE, changes);
    }

    var LOOKS = [
        look('plain', 'Plain (white, centred)', {}),
        look('bold', 'Large bold, outlined', {
            size: 110, bold: true, chorusBold: true, chorusItalic: true,
            shadow: true, outline: true, sectionColours: true
        }),
        look('colour', 'Coloured sections, yellow chorus', {
            chorusColour: rgb(255, 230, 120), chorusItalic: true,
            shadow: true, sectionColours: true
        }),
        look('lower-third', 'Lower third (words at the bottom)', {
            size: 60, bold: true, chorusBold: true, box: 'lower', shadow: true, outline: true
        }),
        look('left', 'Left aligned', { align: 'l', shadow: true }),
        look('ihymns', 'Match iHymns (indigo background)', {
            chorusItalic: true, chorusColour: rgb(199, 210, 254),
            sectionColours: true, background: rgb(30, 27, 75)
        })
    ];

    function findLook(key) {
        for (var i = 0; i < LOOKS.length; i++) {
            if (LOOKS[i].key === key) return LOOKS[i];
        }
        return LOOKS[0];
    }

    /* What this device chose last time. Anything unreadable or unknown gives
       the safe default: words only, plain. */
    function read() {
        var out = { preSlideOrder: 'lyrics', look: 'plain', albumSongbook: false };
        try {
            var saved = JSON.parse(global.localStorage.getItem(STORAGE_KEY) || '{}') || {};
            if (PRE_SLIDES.some(function (p) { return p.key === saved.preSlideOrder; })) {
                out.preSlideOrder = saved.preSlideOrder;
            }
            out.look = findLook(saved.look).key;
            out.albumSongbook = saved.albumSongbook === true;
        } catch (e) { /* storage blocked or damaged: keep the default */ }
        return out;
    }

    function save(changes) {
        var next = Object.assign(read(), changes);
        try {
            global.localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
        } catch (e) { /* private browsing: the choice lasts for this page only */ }
        return next;
    }

    var api = {
        STORAGE_KEY: STORAGE_KEY, LOOKS: LOOKS, PRE_SLIDES: PRE_SLIDES,
        SECTION_COLOURS: SECTION_COLOURS, findLook: findLook, read: read, save: save
    };

    global.iHymnsPP7Looks = api;
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
