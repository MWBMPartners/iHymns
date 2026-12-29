/**
 * iHymns — the browser's saved state for downloads (#2416 W1)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the download manager (download-core.js) needs somewhere that survives the
 * browser stopping the service worker. This is that place: a small IndexedDB
 * database, `ihymns-downloads`, holding the jobs, which songs are saved at which
 * version, and the "generation number" (a counter meaning "everything before this
 * is void", raised on sign-out or a change of reading rights).
 *
 * It has the same shape as `createMemoryStore()` in download-core.js, which the
 * Node tests use. The real IndexedDB behaviour is NOT RUN in Node (needs a browser).
 *
 * @see https://developer.mozilla.org/en-US/docs/Web/API/IndexedDB_API
 */
/* global self */
(function (root) {
    'use strict';

    var DB_NAME = 'ihymns-downloads';
    var DB_VERSION = 1;

    function open() {
        return new Promise(function (resolve, reject) {
            var req = indexedDB.open(DB_NAME, DB_VERSION);
            req.onupgradeneeded = function () {
                var db = req.result;
                if (!db.objectStoreNames.contains('jobs'))  db.createObjectStore('jobs', { keyPath: 'id' });
                if (!db.objectStoreNames.contains('saved')) db.createObjectStore('saved');   // key "BOOK\u0000ID" -> version
                if (!db.objectStoreNames.contains('meta'))  db.createObjectStore('meta');    // 'generation' -> number
            };
            req.onsuccess = function () { resolve(req.result); };
            req.onerror = function () { reject(req.error); };
        });
    }

    function createIdbStore() {
        var dbPromise = null;
        function db() { if (!dbPromise) dbPromise = open(); return dbPromise; }

        /** Run `fn(stores)` in one transaction; resolves with fn's result when the transaction completes. */
        function tx(names, mode, fn) {
            return db().then(function (d) {
                return new Promise(function (resolve, reject) {
                    var t = d.transaction(names, mode);
                    var out;
                    var stores = {};
                    names.forEach(function (n) { stores[n] = t.objectStore(n); });
                    Promise.resolve(fn(stores, t)).then(function (v) { out = v; }, reject);
                    t.oncomplete = function () { resolve(out); };
                    t.onerror = function () { reject(t.error); };
                    t.onabort = function () { reject(t.error); };
                });
            });
        }
        function wrap(req) {
            return new Promise(function (resolve, reject) { req.onsuccess = function () { resolve(req.result); }; req.onerror = function () { reject(req.error); }; });
        }
        var SEP = '\u0000';

        return {
            getJob: function (id) { return tx(['jobs'], 'readonly', function (s) { return wrap(s.jobs.get(id)); }).then(function (j) { return j || null; }); },
            putJob: function (job) { return tx(['jobs'], 'readwrite', function (s) { return wrap(s.jobs.put(job)); }).then(function () {}); },
            listJobs: function () { return tx(['jobs'], 'readonly', function (s) { return wrap(s.jobs.getAll()); }); },
            deleteJob: function (id) { return tx(['jobs'], 'readwrite', function (s) { return wrap(s.jobs.delete(id)); }).then(function () {}); },
            getSaved: function (book) {
                var range = IDBKeyRange.bound(book + SEP, book + SEP + '\uffff');
                return tx(['saved'], 'readonly', function (s) {
                    return Promise.all([wrap(s.saved.getAllKeys(range)), wrap(s.saved.getAll(range))]);
                }).then(function (kv) {
                    var out = {};
                    kv[0].forEach(function (k, i) { out[String(k).slice(book.length + 1)] = kv[1][i]; });
                    return out;
                });
            },
            putSaved: function (book, map) {
                return tx(['saved'], 'readwrite', function (s) {
                    return Promise.all(Object.keys(map).map(function (id) { return wrap(s.saved.put(map[id], book + SEP + id)); }));
                }).then(function () {});
            },
            deleteSaved: function (book, ids) {
                return tx(['saved'], 'readwrite', function (s) {
                    return Promise.all(ids.map(function (id) { return wrap(s.saved.delete(book + SEP + id)); }));
                }).then(function () {});
            },
            clearSaved: function (book) {
                var range = IDBKeyRange.bound(book + SEP, book + SEP + '\uffff');
                return tx(['saved'], 'readwrite', function (s) { return wrap(s.saved.delete(range)); }).then(function () {});
            },
            clearAll: function () {
                return tx(['jobs', 'saved'], 'readwrite', function (s) { return Promise.all([wrap(s.jobs.clear()), wrap(s.saved.clear())]); }).then(function () {});
            },
            getGeneration: function () { return tx(['meta'], 'readonly', function (s) { return wrap(s.meta.get('generation')); }).then(function (g) { return g || 0; }); },
            /* The person's switches (finish alert, progress card, mobile data). Kept apart from jobs, so a sign-out clear never wipes them. */
            getSetting: function (name) { return tx(['meta'], 'readonly', function (s) { return wrap(s.meta.get('setting:' + name)); }).then(function (v) { return v || null; }); },
            putSetting: function (name, v) { return tx(['meta'], 'readwrite', function (s) { return wrap(s.meta.put(v, 'setting:' + name)); }).then(function () {}); },
            setGeneration: function (n) { return tx(['meta'], 'readwrite', function (s) { return wrap(s.meta.put(n, 'generation')); }).then(function () {}); }
        };
    }

    root.IHYMNS_DOWNLOADS_IDB = { createIdbStore: createIdbStore, DB_NAME: DB_NAME };
})(typeof self !== 'undefined' ? self : this);
