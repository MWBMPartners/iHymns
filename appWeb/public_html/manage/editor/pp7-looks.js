/**
 * iHymns — the choices a ProPresenter export remembers (#2296 steps 7 and 8)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: the list of built-in slide looks, and the two things you choose once
 * and iHymns remembers on this device: what comes before the words (nothing,
 * a title slide, or a title slide then an empty one), which look to use, and
 * what the Album box says (blank unless switched on).
 *
 * Detail: one classic script, so it works on the public pages (imported by
 * js/modules/pp7-options.js), in both editors, and in Node tests. This is the
 * ONLY list of looks; the exporter and every screen read it from here.
 *
 * The Album choice (#2486) is kept under its own key, ALBUM_KEY (the twin of
 * STORAGE_PP7_ALBUM in js/constants.js), and checked by pp7-album-text.js,
 * which every screen loads before this file.
 *
 * "plain" changes nothing: the file is the same as before looks existed.
 * Bold, outline, shadow and section colours are written the way the real
 * ProPresenter files in tests/fixtures/propresenter/ write them. Lower third,
 * left alignment and a slide background colour have not been tried in
 * ProPresenter itself yet.
 */
/* global module, require */
(function (global) {
    'use strict';

    var STORAGE_KEY = 'ihymns_pp7_options';
    var ALBUM_KEY = 'ihymns_pp7_album';
    var ALBUM_UNSENT_KEY = 'ihymns_pp7_album_unsent';   /* STORAGE_PP7_ALBUM_UNSENT */
    var albumThisPage;   /* for when storage is blocked: the choice lasts this page */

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

    function albumText() {
        if (global.iHymnsPP7Album) return global.iHymnsPP7Album;
        if (typeof require === 'function') require('./pp7-album-text.js');
        return global.iHymnsPP7Album || null;
    }

    /* The Album choice this device saved, or null for none (the box is blank).
       The older tick ("put songbook and number in Album") is read once as
       "on, standard style" and written under the new key. */
    function readAlbum() {
        var album = albumText();
        if (!album) return null;
        if (albumThisPage !== undefined) return albumThisPage;
        try {
            var saved = global.localStorage.getItem(ALBUM_KEY);
            if (saved !== null) return album.normalise(JSON.parse(saved));
            var old = JSON.parse(global.localStorage.getItem(STORAGE_KEY) || '{}') || {};
            if (old.albumSongbook === true) {
                /* Carried over once and the old tick taken away, so it cannot come
                   back for the next person on a shared computer. Not a change the
                   person made, so it is not sent over their account's own choice. */
                var carried = storeAlbum(album.normalise({ mode: 'own', parts: album.STYLES[0].parts }));
                delete old.albumSongbook;
                global.localStorage.setItem(STORAGE_KEY, JSON.stringify(old));
                return carried;
            }
        } catch (e) { /* storage blocked or damaged: nothing saved */ }
        return null;
    }

    function storeAlbum(next) {
        try {
            global.localStorage.setItem(ALBUM_KEY, JSON.stringify(next));
            albumThisPage = undefined;
        } catch (e) { albumThisPage = next; }
        return next;
    }

    /* Keep a choice the person made, and tell the account sync. */
    function saveAlbum(choice) {
        var album = albumText();
        var next = album ? album.normalise(choice) : null;
        if (!next) return null;
        storeAlbum(next);
        var app = global.iHymnsApp;
        if (app && typeof app.syncStorage === 'function') {
            app.syncStorage(ALBUM_KEY);
        } else {
            try { global.localStorage.setItem(ALBUM_UNSENT_KEY, '1'); } catch (e) { /* nothing to send later */ }
        }
        albumOnce = null;   /* the newer choice wins */
        tellAlbum();
        return next;
    }

    /* "Use just this time": held in memory only, for the next ProPresenter
       download. It is forgotten once a file has been made, and kept when the
       download fails, so it can be tried again. */
    var albumOnce = null;
    var albumListeners = [];

    function tellAlbum() {
        albumListeners.slice().forEach(function (fn) {
            if (fn() === false) albumListeners.splice(albumListeners.indexOf(fn), 1);
        });
    }

    function setAlbumOnce(choice) {
        var album = albumText();
        albumOnce = album ? album.normalise(choice) : null;
        tellAlbum();
        return albumOnce;
    }

    function peekAlbumOnce() { return albumOnce; }

    /* With `used`, only that choice is forgotten: one made while the file was
       being built is for the next download. */
    function clearAlbumOnce(used) {
        if (!albumOnce || (used !== undefined && used !== albumOnce)) return;
        albumOnce = null;
        tellAlbum();
    }

    /* A panel that shows the choice. It returns false once it is gone. */
    function onAlbumChange(fn) { albumListeners.push(fn); }

    /* The churches' Album defaults (#2486). The screen says how to fetch them
       (setChurchLoader, set by js/modules/pp7-options.js); this waits a few
       seconds at most, so a download is never stuck. */
    var CHURCH_WAIT_MS = 3000;
    var churchLoader = null;
    var churches = [];
    var churchFailed = false;
    var churchPending = null;

    function setChurchLoader(fn) { churchLoader = fn; }
    function albumChurches() { return churches; }
    function churchUnread() { return churchFailed; }

    function loadChurches(waitMs) {
        if (!churchLoader) return Promise.resolve(churches);
        if (churchPending) return churchPending;
        var timer;
        var late = new Promise(function (resolve, reject) { timer = setTimeout(reject, waitMs || CHURCH_WAIT_MS); });
        churchPending = Promise.race([Promise.resolve().then(churchLoader), late]).then(function (list) {
            churches = Array.isArray(list) ? list : [];
            churchFailed = false;
        }, function () {
            churches = [];
            churchFailed = true;
        }).then(function () {
            clearTimeout(timer);
            churchPending = null;
            return churches;
        });
        return churchPending;
    }

    /* Does the answer depend on a church? Not when the person chose for themselves. */
    function needsChurch() {
        var album = albumText();
        if (!album) return false;
        var chosen = album.normalise(albumOnce) || album.normalise(readAlbum());
        return !chosen || chosen.mode === 'org';
    }

    /* What this device chose last time. Anything unreadable or unknown gives
       the safe default: words only, plain. */
    function read() {
        var out = { preSlideOrder: 'lyrics', look: 'plain' };
        try {
            var saved = JSON.parse(global.localStorage.getItem(STORAGE_KEY) || '{}') || {};
            if (PRE_SLIDES.some(function (p) { return p.key === saved.preSlideOrder; })) {
                out.preSlideOrder = saved.preSlideOrder;
            }
            out.look = findLook(saved.look).key;
        } catch (e) { /* storage blocked or damaged: keep the default */ }
        return out;
    }

    function save(changes) {
        readAlbum();   /* carry an older Album tick over before it is written away */
        var next = Object.assign(read(), changes);
        try {
            global.localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
        } catch (e) { /* private browsing: the choice lasts for this page only */ }
        return next;
    }

    var api = {
        STORAGE_KEY: STORAGE_KEY, LOOKS: LOOKS, PRE_SLIDES: PRE_SLIDES,
        SECTION_COLOURS: SECTION_COLOURS, findLook: findLook, read: read, save: save,
        ALBUM_KEY: ALBUM_KEY, ALBUM_UNSENT_KEY: ALBUM_UNSENT_KEY, readAlbum: readAlbum, saveAlbum: saveAlbum,
        setAlbumOnce: setAlbumOnce, peekAlbumOnce: peekAlbumOnce, clearAlbumOnce: clearAlbumOnce,
        onAlbumChange: onAlbumChange, setChurchLoader: setChurchLoader, loadChurches: loadChurches,
        albumChurches: albumChurches, churchUnread: churchUnread, needsChurch: needsChurch
    };

    global.iHymnsPP7Looks = api;
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
