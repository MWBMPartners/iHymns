/**
 * iHymns — the signed-in person's churches, for export settings (#2486, #2569)
 *
 * Copyright © 2026 MWBM Partners Ltd. All rights reserved.
 * This software is proprietary.
 *
 * ELI5: a church can set what goes in ProPresenter's Album box and how many
 * lines go on a slide. Both need the person's churches, so they are fetched
 * once and shared, and a slow or failed answer never holds up a download.
 *
 * Detail: the screen says how to fetch them (setLoader, set by
 * js/modules/export-churches.js). load() waits a few seconds at most; each
 * setting picks its own part out of list().
 */
/* global module */
(function (global) {
    'use strict';

    var WAIT_MS = 3000;
    var loader = null;
    var churches = [];
    var failed = false;
    var pending = null;

    function load(waitMs) {
        if (!loader) return Promise.resolve(churches);
        if (pending) return pending;
        var timer;
        var late = new Promise(function (resolve, reject) { timer = setTimeout(reject, waitMs || WAIT_MS); });
        pending = Promise.race([Promise.resolve().then(loader), late]).then(function (list) {
            churches = Array.isArray(list) ? list : [];
            failed = false;
        }, function () {
            churches = [];
            failed = true;
        }).then(function () {
            clearTimeout(timer);
            pending = null;
            return churches;
        });
        return pending;
    }

    var api = {
        WAIT_MS: WAIT_MS,
        setLoader: function (fn) { loader = fn; },
        load: load,
        list: function () { return churches; },
        unread: function () { return failed; }
    };

    global.iHymnsExportChurches = api;
    if (typeof module !== 'undefined' && module.exports) { module.exports = api; }
})(typeof window !== 'undefined' ? window : (typeof globalThis !== 'undefined' ? globalThis : this));
