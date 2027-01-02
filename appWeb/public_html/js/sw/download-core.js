/**
 * iHymns — the download manager's rules (#2416, steps W1 and W2)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: this file decides HOW a songbook gets saved for offline use: which songs
 * are still needed, how many to ask for at once, what to do when a try fails, and
 * when a late answer must be thrown away. It does not touch the network, the
 * browser's stores or the screen — the service worker hands those in. That is what
 * lets it be tested in plain Node, and why no page owns a download.
 *
 * Detail: a CLASSIC script (no import/export) because a service worker pulls it in
 * with importScripts(); it also exposes itself to Node tests through module.exports.
 * Rules it enforces (plan docs/plans/offline-background-download-2416.md §5, D-128):
 *   - only songs not yet saved at the current version are fetched;
 *   - one batch of at most 50, saved and counted in one step (a crash never loses count);
 *   - at most 4 tries per batch, waits growing each time, `Retry-After` always honoured;
 *   - jobs resume by themselves, a job the person paused stays paused;
 *   - one extra pass at most for songs that changed while downloading;
 *   - a saved copy is removed only when the server names the song gone/unavailable
 *     for the SAME reading scope — never on an error, an empty list or no connection;
 *   - sign-out / change of reading rights: stop, raise the generation number, THEN clear.
 *     A reply that arrives after the generation moved, or under another scope, is dropped;
 *   - cancel keeps the songs already saved (D-128 answer 2);
 *   - W4: a "finished" alert is built here as a plain description and only shown when the person
 *     switched it on (off by default), the browser has granted permission, and no page of ours
 *     is on screen. Nothing is ever sent to our server.
 *
 * @see docs/decisions/128-offline-download-answers-mobile-data-cancel-live-card-push-alert.md
 */
/* global module, self */
(function (root) {
    'use strict';

    /** Message names shared with the pages (js/constants.js repeats them; a test keeps both in step, rule #35). */
    var MSG = Object.freeze({
        START:  'DOWNLOAD_START',
        PAUSE:  'DOWNLOAD_PAUSE',
        RESUME: 'DOWNLOAD_RESUME',
        CANCEL: 'DOWNLOAD_CANCEL',
        STATUS: 'DOWNLOAD_STATUS',
        STATE:  'DOWNLOAD_STATE',
        SETTINGS: 'DOWNLOAD_SETTINGS'
    });

    var BATCH_SIZE = 50;
    var MAX_ATTEMPTS = 4;
    var BASE_WAIT_MS = 2000;
    var MAX_WAIT_MS = 60000;
    var MAX_RETRY_AFTER_MS = 120000;
    /** Free space below which a download waits instead of starting or carrying on (plan §6). */
    var MIN_FREE_BYTES = 20 * 1024 * 1024;

    var STATE = Object.freeze({
        WAITING: 'waiting',
        DOWNLOADING: 'downloading',
        PAUSED: 'paused',
        WAITING_CONNECTION: 'waiting-connection',
        WAITING_SPACE: 'waiting-space',
        FINISHED: 'finished',
        FINISHED_PROBLEMS: 'finished-problems',
        CANCELLED: 'cancelled'
    });

    /** States that mean "still has work to do and nobody told it to stop". */
    function isRunnable(state) {
        return state === STATE.WAITING || state === STATE.DOWNLOADING
            || state === STATE.WAITING_CONNECTION || state === STATE.WAITING_SPACE;
    }
    function isFinal(state) {
        return state === STATE.FINISHED || state === STATE.FINISHED_PROBLEMS || state === STATE.CANCELLED;
    }

    /**
     * Which songs still need fetching: in the manifest but not saved at that version.
     * @param {{id:string,version:number}[]} manifestSongs
     * @param {Object<string,number>} savedVersions id -> version saved
     * @returns {string[]} ids in reading order
     */
    function planNeeded(manifestSongs, savedVersions) {
        var out = [];
        for (var i = 0; i < manifestSongs.length; i++) {
            var s = manifestSongs[i];
            if (savedVersions[s.id] !== s.version) out.push(s.id);
        }
        return out;
    }

    /** Next batch: the first BATCH_SIZE ids of the queue. */
    function nextBatch(queue) { return queue.slice(0, BATCH_SIZE); }

    /**
     * What to do after a failed try.
     * @param {number} attemptsSoFar tries already made (before this failure)
     * @param {?number} retryAfterSeconds the server's `Retry-After`, if any
     * @returns {{giveUp:boolean, waitMs:number, attempts:number}}
     */
    function retryPlan(attemptsSoFar, retryAfterSeconds) {
        var attempts = attemptsSoFar + 1;
        var waitMs = Math.min(MAX_WAIT_MS, BASE_WAIT_MS * Math.pow(2, attempts - 1));
        if (typeof retryAfterSeconds === 'number' && retryAfterSeconds > 0) {
            waitMs = Math.max(waitMs, Math.min(MAX_RETRY_AFTER_MS, retryAfterSeconds * 1000));
        }
        return { giveUp: attempts >= MAX_ATTEMPTS, waitMs: waitMs, attempts: attempts };
    }

    /**
     * Is a reply still welcome? A reply is thrown away if everything before the
     * current generation was voided (sign-out, change of reading rights) or if it
     * was made for a different kind of reader than the job started with.
     */
    function acceptReply(job, currentGeneration, replyScope) {
        if (!job) return false;
        if (job.generation !== currentGeneration) return false;
        return (replyScope || null) === (job.scope || null);
    }

    /** May a saved copy be removed? Only when named gone/unavailable under the same scope. */
    function mayRemoveSaved(status, jobScope, replyScope) {
        return (status === 'gone' || status === 'unavailable') && (jobScope || null) === (replyScope || null);
    }

    /** Enough room to carry on? `free` null means "unknown": carry on, never block on a guess. */
    function enoughSpace(free) { return free === null || free === undefined || free >= MIN_FREE_BYTES; }


    /* ------------------------------------------------------------------
     * W4: the person's two download switches, the finish alert and the mobile-data choice
     * ------------------------------------------------------------------ */

    var MOBILE_DATA = ['words-any', 'all', 'wifi-only'];
    /**
     * Clean the settings a page sends. Anything unexpected becomes the safe default (both switches OFF).
     * @returns {{finishAlert:boolean, progressPush:boolean, mobileData:string}}
     */
    function normaliseSettings(raw) {
        var r = raw && typeof raw === 'object' ? raw : {};
        return {
            finishAlert: r.finishAlert === true,
            progressPush: r.progressPush === true,
            mobileData: MOBILE_DATA.indexOf(r.mobileData) !== -1 ? r.mobileData : 'words-any'
        };
    }

    /**
     * Should a "finished" alert be shown, and what does it say? Pure.
     * Shown only when: the person switched it on, the browser has granted permission, no page of ours is
     * on screen, and the job really ended (finished, or finished with problems) - never for a cancel.
     * The words name the songbook and never a song title.
     * @param {object} job
     * @param {object} settings  as returned by normaliseSettings
     * @param {{permission:string, pageVisible:boolean}} ctx
     * @returns {?{title:string, body:string, tag:string, url:string}}
     */
    function finishAlertPlan(job, settings, ctx) {
        if (!job || !settings || settings.finishAlert !== true) return null;
        if (!ctx || ctx.permission !== 'granted' || ctx.pageVisible) return null;
        if (job.state !== STATE.FINISHED && job.state !== STATE.FINISHED_PROBLEMS) return null;
        var name = String(job.name || job.songbook || 'Your songbook');
        var ok = job.state === STATE.FINISHED;
        return {
            title: ok ? name + ' is saved' : name + ' is saved, with problems',
            body: ok ? 'It is ready to use offline.' : (job.saved || 0) + ' saved; ' + (job.failed || 0) + ' could not be downloaded. Open iHymns to try again.',
            tag: 'ihymns-download-' + job.id,
            url: '/settings#settings-offline'
        };
    }

    /**
     * May a download use this connection? Only the "Wi-Fi only" choice ever says no, and only when the browser says the
     * connection is a mobile one (or the person's data saver is on). A browser that does not say (Safari, Firefox) cannot be held to it.
     * @param {{mobileData?:string}} settings as returned by normaliseSettings
     * @param {?{type?:string, saveData?:boolean}} connection navigator.connection, or null
     */
    function connectionAllows(settings, connection) {
        if (!settings || settings.mobileData !== 'wifi-only') return true;
        var metered = !!connection && (connection.type === 'cellular' || connection.saveData === true);
        return !metered;
    }

    /**
     * The older progress message (CACHE_ALL_SONGS_PROGRESS) that settings.js still listens for. Sent ONLY while a job is
     * running (never for an empty list, a status question, a cancel, a pause or a clear); the one "done" message comes from
     * legacyDoneMessage() when a job this worker ran ends.
     * @returns {?object}
     */
    function legacyProgressMessage(jobs) {
        jobs = jobs || [];
        var active = null, since = Infinity;
        for (var i = 0; i < jobs.length; i++) {
            if (isRunnable(jobs[i].state)) {
                if (!active) active = jobs[i];
                if ((jobs[i].createdAt || 0) < since) since = jobs[i].createdAt || 0;
            }
        }
        if (!active) return null;
        var msg = {
            type: 'CACHE_ALL_SONGS_PROGRESS', songbook: active.songbook, songbookName: active.name,
            status: 'Downloading ' + active.name + '...', done: false
        };
        return addTotals(msg, currentJobs(jobs, since));
    }
    /** One job per songbook, the newest: an earlier job for the same book is old news and must not be counted again (#2433). */
    function latestPerBook(jobs) {
        var by = {};
        (jobs || []).forEach(function (j) {
            var key = String(j.songbook).toUpperCase();
            if (!by[key] || (j.createdAt || 0) >= (by[key].createdAt || 0)) by[key] = j;
        });
        return (jobs || []).filter(function (j) { return by[String(j.songbook).toUpperCase()] === j; });
    }
    /** Only this round's jobs count: every job still running, plus finished/stopped ones touched since the round began. */
    function currentJobs(jobs, since) {
        return latestPerBook(jobs).filter(function (j) { return isRunnable(j.state) || (j.updatedAt || 0) >= since; });
    }
    /** Will this book's remaining songs not be fetched: cancelled, or its song list could not be read. */
    function givenUp(j) { return j.state === STATE.CANCELLED || j.problem === 'manifest'; }
    /**
     * Add the round's counts to a message. A given-up book counts only what it saved, so the bar can still reach the end.
     * `books` and `cancelled` let the page tell that a lower total is real and not a late-arriving one (#2433).
     */
    function addTotals(msg, cur) {
        msg.completed = 0; msg.failed = 0; msg.total = 0; msg.books = []; msg.cancelled = [];
        cur.forEach(function (j) {
            var saved = (j.saved !== undefined ? j.saved : j.done) || 0;
            msg.completed += saved; msg.failed += j.failed || 0; msg.total += givenUp(j) ? saved : (j.total || 0);
            msg.books.push(j.songbook);
            if (givenUp(j)) msg.cancelled.push(j.songbook);
        });
        return msg;
    }
    /** Books of this round that are NOT saved in full: paused (from any time), cancelled, or their list failed. */
    function unfinishedCount(jobs, cur) {
        return latestPerBook(jobs).filter(function (j) {
            return j.state === STATE.PAUSED || (givenUp(j) && cur.indexOf(j) !== -1);
        }).length;
    }
    /**
     * The "finished" message for a job that just ended (finished, or finished with problems). When the caller passes the
     * list of jobs, `last` says whether it was the final one of this round (no other job is still running), and the
     * counts add up this round's jobs only, so the page shows ONE end (one toast) however many books were started.
     */
    function legacyDoneMessage(job, jobs) {
        var msg = {
            type: 'CACHE_ALL_SONGS_PROGRESS', songbook: job.songbook, songbookName: job.name,
            completed: job.saved || 0, failed: job.failed || 0, total: job.total || 0, done: true
        };
        if (jobs) {
            var last = !jobs.some(function (j) { return isRunnable(j.state); });
            var cur = currentJobs(jobs, job.createdAt || 0);
            msg.last = last;
            addTotals(msg, cur);
            msg.unfinished = unfinishedCount(jobs, cur);
        }
        return msg;
    }
    /**
     * A quiet "it stopped" message (no toast) for every way a round ends WITHOUT a finished message: Cancel, Pause, Remove,
     * Clear cache, an empty book, a song list that could not be fetched, a change of reading rights. The page uses it to put
     * its button, status line and bar back. Null when the newest job really finished (its finished message follows).
     */
    function legacyStoppedMessage(jobs) {
        jobs = jobs || [];
        var latest = null;
        for (var i = 0; i < jobs.length; i++) { if (!latest || (jobs[i].updatedAt || 0) >= (latest.updatedAt || 0)) latest = jobs[i]; }
        if (latest && (latest.state === 'finished' || latest.state === 'finished-problems') && !latest.problem) return null;
        /* The LAST book of a round was empty but earlier books of the round saved songs: end the round with the one final
           message (and toast) carrying the totals, instead of a quiet stop. */
        if (latest && latest.problem === 'empty' && !jobs.some(function (j) { return isRunnable(j.state); })) {
            var cur = currentJobs(jobs, latest.createdAt || 0).filter(function (j) { return j !== latest; });
            var end = addTotals({ type: 'CACHE_ALL_SONGS_PROGRESS', songbook: latest.songbook, songbookName: latest.name, done: true, last: true }, cur);
            end.unfinished = unfinishedCount(jobs, cur);
            if (end.completed > 0) return end;
        }
        var status = '';
        if (latest) {
            if (latest.problem === 'empty') status = 'Nothing to save yet.';
            else if (latest.problem === 'manifest') status = 'The song list could not be fetched. Try again later.';
            else if (latest.problem === 'reading-rights-changed') status = 'Download stopped because what you may read changed.';
            else if (latest.state === 'paused') status = 'Download paused.';
            else if (latest.state === 'cancelled') status = 'Download cancelled.';
        }
        return { type: 'CACHE_ALL_SONGS_PROGRESS', songbook: latest ? latest.songbook : '', stopped: true, quiet: true, done: true, completed: 0, failed: 0, total: 0, status: status };
    }
    /** What the older page listeners should hear for one STATE message: progress while a job runs, otherwise the quiet stop. */
    function legacyStateMessage(jobs) { return legacyProgressMessage(jobs) || legacyStoppedMessage(jobs); }

    /** The small, safe description of a job a page may show (no queue, no internals). */
    function publicJob(job) {
        var done = job.saved || 0;
        return {
            id: job.id, songbook: job.songbook, name: job.name, state: job.state, createdAt: job.createdAt || 0, updatedAt: job.updatedAt || 0,
            total: job.total || 0, done: done, failed: job.failed || 0,
            unavailable: job.unavailable || 0, updateAvailable: job.updateAvailable || 0,
            problem: job.problem || null, includeFiles: !!job.includeFiles
        };
    }

    /** A promise-chain mutex: same shape as navigator.locks.request, for browsers/tests without it. */
    function createMutex() {
        var tail = Promise.resolve();
        return function (fn) {
            var run = tail.then(fn, fn);
            tail = run.then(function () {}, function () {});
            return run;
        };
    }

    /**
     * The manager. Everything outside the rules comes in through `deps`:
     *   store    getJob/putJob/listJobs/deleteJob, getSaved(songbook)->{id:version}, putSaved(songbook, {id:version}),
     *            deleteSaved(songbook, ids), clearAll(), getGeneration(), setGeneration(n)
     *   fetchManifest(songbook, signal) -> {status, scope, body}
     *   fetchBatch(songbook, ids, signal) -> {status, scope, retryAfter, body}   (body.results as the server's)
     *   saveSong(id, html) / removeSong(id)
     *   notify(msg), now(), sleep(ms, signal), lock(fn), freeSpace() -> bytes|null
     *   (optional) store.getSetting(name)/putSetting(name, value)   the person's switches
         *   (optional) alertContext() -> {permission, pageVisible};  showAlert(plan)
     */
    function createDownloadManager(deps) {
        var lock = deps.lock || createMutex();
        var aborters = {};          // jobId -> AbortController
        var draining = false;
        var seq = 0;

        function newId() { seq++; return 'j' + deps.now() + '-' + seq; }

        async function publish() {
            var jobs = await deps.store.listJobs();
            deps.notify({ type: MSG.STATE, jobs: jobs.map(publicJob) });
        }
        async function save(job) {
            job.updatedAt = deps.now();
            await deps.store.putJob(job);
            await publish();
        }
        function abort(id) {
            var c = aborters[id];
            if (c) { try { c.abort(); } catch (e) { /* already done */ } }
        }

        /** Start (or find) the job for one songbook. A running or paused one is returned, never duplicated. */
        async function start(opts) {
            /* Read under the lock: a Pause just before this has already asked for the lock, so its "paused" is seen (#2433). */
            var jobs = await lock(function () { return deps.store.listJobs(); });
            for (var i = 0; i < jobs.length; i++) {
                if (jobs[i].songbook === opts.songbook && !isFinal(jobs[i].state)) {
                    /* Pressing Download on a paused book is a request to carry on: resume it (under the lock), never leave it idle. */
                    if (jobs[i].state === STATE.PAUSED) { await resume(jobs[i].id); return (await deps.store.getJob(jobs[i].id)) || jobs[i]; }
                    drain();
                    return jobs[i];
                }
            }
            var job = {
                id: newId(), songbook: opts.songbook, name: opts.name || opts.songbook,
                state: STATE.WAITING, generation: await deps.store.getGeneration(),
                scope: undefined, queue: null, attempts: 0, pass: 0,
                /* The page's own count, until the song list arrives: without it a tab watching "Download All" saw the total
                   grow book by book and its bar go backwards (#2433). */
                total: opts.total > 0 ? opts.total : 0, saved: 0, failed: 0, unavailable: 0, updateAvailable: 0,
                includeFiles: !!opts.includeFiles, problem: null, createdAt: deps.now()
            };
            await save(job);
            drain();
            return job;
        }

        async function setState(id, state, problem) {
            var job = await deps.store.getJob(id);
            if (!job || isFinal(job.state)) return job;
            job.state = state;
            job.problem = problem || null;
            await save(job);
            return job;
        }
        /* abort first (stops the request now), then read + write under the lock, so a batch being saved cannot write an older copy over this. */
        async function pause(id) { abort(id); return lock(function () { return setState(id, STATE.PAUSED, null); }); }
        async function resume(id) {
            var go = await lock(async function () {
                var job = await deps.store.getJob(id);
                if (job && job.state === STATE.PAUSED) { await setState(id, STATE.WAITING, null); return true; }
                return false;
            });
            if (go) drain();
        }
        /** Cancel keeps every song already saved (D-128 answer 2). */
        async function cancel(id) {
            abort(id);
            return lock(async function () {
                var job = await deps.store.getJob(id);
                if (!job || isFinal(job.state)) return job;
                job.state = STATE.CANCELLED;
                job.queue = [];
                await save(job);
                return job;
            });
        }

        /** Pick up unfinished work (page load, worker start). Paused jobs stay paused. */
        async function resumeAll() {
            await drain();
        }

        /* ---------------- W4: the person's switches ---------------- */
        async function setSettings(raw) {
            var clean = normaliseSettings(raw);
            if (deps.store.putSetting) await deps.store.putSetting('switches', clean);
            return clean;
        }
        async function getSettings() {
            var raw = deps.store.getSetting ? await deps.store.getSetting('switches') : null;
            return normaliseSettings(raw);
        }

        /**
         * Remove one songbook from this device: stop its downloads, forget which of its songs were saved, and empty the stored
         * songs, all in ONE step under the lock, so the "saved" list can never say a song is there when it is not.
         * @param {string} songbook
         * @param {?function} clearContent  removes that book's stored songs (called under the lock)
         */
        async function evictSongbook(songbook, clearContent) {
            var want = String(songbook || '').toUpperCase();
            var spellings = {};
            spellings[songbook] = true; spellings[want] = true;
            /* The saved-state database may fail; the stored songs must still be emptied, so each step stands alone. */
            var jobs = [];
            try { jobs = await deps.store.listJobs(); } catch (e) { jobs = []; }
            for (var i = 0; i < jobs.length; i++) {
                if (String(jobs[i].songbook).toUpperCase() !== want) continue;
                spellings[jobs[i].songbook] = true;
                abort(jobs[i].id);
            }
            await lock(async function () {
                try {
                    var now = await deps.store.listJobs();
                    for (var k = 0; k < now.length; k++) {
                        if (String(now[k].songbook).toUpperCase() === want) await deps.store.deleteJob(now[k].id);
                    }
                } catch (e) { /* carry on: the songs are emptied below */ }
                var names = Object.keys(spellings);
                for (var n = 0; n < names.length; n++) { try { await deps.store.clearSaved(names[n]); } catch (e) { /* same */ } }
                if (clearContent) await clearContent();
            });
            try { await publish(); } catch (e) { /* the page asks again next time */ }
        }

        /**
         * The saved list is only a note. Check it against the stored songs (when the worker can list them) and forget every note
         * that no longer has a song behind it, so those songs are fetched again. Never throws; when unsure, trust the note.
         */
        async function reconcileSaved(songbook, saved) {
            if (!deps.listSavedIds) return saved;
            var present = null;
            try { present = await deps.listSavedIds(); } catch (e) { present = null; }
            if (!present) return saved;
            var stale = Object.keys(saved).filter(function (id) { return !present.has(id); });
            if (!stale.length) return saved;
            await deps.store.deleteSaved(songbook, stale);
            var kept = {};
            Object.keys(saved).forEach(function (id) { if (present.has(id)) kept[id] = saved[id]; });
            return kept;
        }

        /** Does the person's "Wi-Fi only" choice stop a download right now? */
        async function connectionBlocks() {
            if (!deps.connection) return false;
            var conn = null;
            try { conn = deps.connection(); } catch (e) { conn = null; }
            return !connectionAllows(await getSettings(), conn);
        }

        async function alertFinished(job) {
            if (!deps.showAlert || !deps.alertContext) return;
            var plan = finishAlertPlan(job, await getSettings(), await deps.alertContext());
            if (plan) await deps.showAlert(plan);
        }

        /**
         * Sign-out / change of reading rights. Order matters (plan §5):
         *   1. stop every running job and cancel its requests;
         *   2. raise the generation number, so any reply still on its way is void;
         *   3. only then clear (the caller clears the stored songs through `clearContent`).
         */
        async function clearAll(reason, clearContent) {
            var jobs = await deps.store.listJobs();
            for (var i = 0; i < jobs.length; i++) { abort(jobs[i].id); }
            await lock(async function () {
                var g = await deps.store.getGeneration();
                await deps.store.setGeneration(g + 1);
                await deps.store.clearAll();
                if (clearContent) await clearContent();
            });
            deps.notify({ type: MSG.STATE, jobs: [], stopped: reason || 'cleared' });
        }

        var drainPromise = Promise.resolve();
        /** Runs unfinished jobs one after another. Returns the running pass (or the one already running). */
        function drain() {
            if (draining) return drainPromise;
            draining = true;
            drainPromise = (async function () {
                var skip = {};   // jobs that ended this pass waiting for space: leave them for the next resume
                try {
                    for (;;) {
                        var jobs = await deps.store.listJobs();
                        jobs.sort(function (a, b) { return a.createdAt - b.createdAt; });
                        var next = null;
                        for (var i = 0; i < jobs.length; i++) { if (isRunnable(jobs[i].state) && !skip[jobs[i].id]) { next = jobs[i]; break; } }
                        if (!next) return;
                        await runJob(next.id);
                        var after = await deps.store.getJob(next.id);
                        /* "waiting" here means it was resumed while the stopped run was still unwinding: run it again (#2433). */
                        if (after && isRunnable(after.state) && after.state !== STATE.WAITING) skip[after.id] = true;
                    }
                } finally { draining = false; }
            })();
            return drainPromise;
        }
        /** Resolves when the current pass is over (the service worker keeps itself alive on this). */
        function whenIdle() { return drainPromise; }

        async function runJob(id) {
            var ctl = (typeof AbortController !== 'undefined') ? new AbortController() : { signal: undefined, abort: function () {} };
            aborters[id] = ctl;
            try {
                var job = await deps.store.getJob(id);
                if (!job || !isRunnable(job.state)) return;
                if ((await deps.store.getGeneration()) !== job.generation) { await deps.store.deleteJob(id); await publish(); return; }
                if (!enoughSpace(await deps.freeSpace())) { await setState(id, STATE.WAITING_SPACE, 'space'); return; }
                if (await connectionBlocks()) { await setState(id, STATE.WAITING_CONNECTION, 'wifi-only'); return; }
                /* Write "downloading" under the lock after re-reading the job, so a Cancel, Pause or Remove that arrived in the
                   first moments is kept, not undone by this copy. */
                var started = await lock(async function () {
                    var cur = await deps.store.getJob(id);
                    if (!cur || !isRunnable(cur.state)) return null;
                    if (cur.generation !== (await deps.store.getGeneration())) return null;
                    cur.state = STATE.DOWNLOADING; cur.problem = null;
                    await save(cur);
                    return cur;
                });
                if (!started) return;
                job = started;

                /* 1. The list of what this reader may save, minus what is already saved at that version. */
                if (job.queue === null) {
                    var m = await tryRequest(job, ctl, function () { return deps.fetchManifest(job.songbook, ctl.signal); });
                    if (m.stop) return;
                    if (m.res.status === 404) { job.queue = []; job.total = 0; job.state = STATE.FINISHED; job.problem = 'empty'; await save(job); return; }
                    if (m.res.status !== 200) { await failJob(job, 'manifest'); return; }
                    var songs = (m.res.body && m.res.body.songs) || [];
                    var saved = await reconcileSaved(job.songbook, await deps.store.getSaved(job.songbook));
                    /* Listing the saved songs takes time: a Cancel, Pause, Remove or Clear cache may have arrived meanwhile.
                       Re-read the job and the generation under the lock and write only into that fresh copy, so a stop is never undone. */
                    var scope = m.res.scope || null;
                    var fresh = await lock(async function () {
                        var cur = await deps.store.getJob(id);
                        if (!cur || cur.state !== STATE.DOWNLOADING) return null;
                        if (cur.generation !== (await deps.store.getGeneration())) return null;
                        cur.scope = scope;
                        cur.manifest = songs;
                        cur.total = songs.length;
                        cur.queue = planNeeded(songs, saved);
                        cur.saved = songs.length - cur.queue.length;
                        await save(cur);
                        return cur;
                    });
                    if (!fresh) return;
                    job = fresh;
                }

                /* 2. Batches, one at a time. */
                for (;;) {
                    job = await deps.store.getJob(id);
                    if (!job || job.state !== STATE.DOWNLOADING) return;
                    if ((await deps.store.getGeneration()) !== job.generation) { await deps.store.deleteJob(id); await publish(); return; }
                    if (job.queue.length === 0) {
                        if (await finishOrRecheck(job, ctl)) return;
                        continue;
                    }
                    if (!enoughSpace(await deps.freeSpace())) { await setState(id, STATE.WAITING_SPACE, 'space'); return; }
                    if (await connectionBlocks()) { await setState(id, STATE.WAITING_CONNECTION, 'wifi-only'); return; }
                    var ids = nextBatch(job.queue);
                    var r = await tryRequest(job, ctl, function () { return deps.fetchBatch(job.songbook, ids, ctl.signal); }, ids);
                    if (r.stop) return;
                    if (r.handled) continue;                       /* gave up after the last try: already counted as failed */
                    if (r.res.status !== 200) { await dropIds(id, ids, 'failed'); continue; }   /* the server refused this batch outright (400) */
                    await applyBatch(id, ids, r.res);
                }
            } finally { delete aborters[id]; }
        }

        /** One request with the retry rules. Returns {stop:true} when the job should stop running now. */
        async function tryRequest(job, ctl, doIt, ids) {
            for (;;) {
                var res = null, err = null;
                try { res = await doIt(); } catch (e) { err = e; }
                if (ctl.signal && ctl.signal.aborted) return { stop: true };
                var fresh = await deps.store.getJob(job.id);
                if (!fresh || fresh.state !== STATE.DOWNLOADING) return { stop: true };
                /* #2613: this answer came while a church's service is what opens songs, so nothing from it may be kept.
                   Checked BEFORE the status and reading-rights checks, which would otherwise cancel the job for joining
                   a service. Pause: saved songs stay, and the person resumes afterwards. */
                if (res && res.keep === false) {
                    await lock(function () { return setState(job.id, STATE.PAUSED, 'following-service'); });
                    return { stop: true };
                }
                if (res && res.status === 200) return { res: res };
                if (res && (res.status === 404 || res.status === 400)) return { res: res };
                /* Anything else (network error, 429, 5xx, 401/403): wait and retry, at most MAX_ATTEMPTS. */
                var plan = retryPlan(fresh.attempts || 0, res && res.retryAfter);
                if (res && res.status === 429) plan.giveUp = false;   /* the server asked us to slow down, not that it failed */
                if (plan.giveUp) {
                    fresh.attempts = 0;
                    await save(fresh);
                    if (ids) { await dropIds(job.id, ids, 'failed'); return { handled: true }; }
                    await failJob(fresh, 'manifest');
                    return { stop: true };
                }
                fresh.attempts = res && res.status === 429 ? (fresh.attempts || 0) : plan.attempts;
                fresh.state = (err || !res) ? STATE.WAITING_CONNECTION : STATE.DOWNLOADING;
                await save(fresh);
                await deps.sleep(plan.waitMs, ctl.signal);
                if (ctl.signal && ctl.signal.aborted) return { stop: true };
                var again = await deps.store.getJob(job.id);
                if (!again || isFinal(again.state) || again.state === STATE.PAUSED) return { stop: true };
                again.state = STATE.DOWNLOADING;
                await save(again);
            }
        }

        async function failJob(job, why) {
            job.state = STATE.FINISHED_PROBLEMS; job.problem = why;
            await save(job);
        }

        /** Mark these ids as failed (they are taken off the queue so the job can finish). */
        async function dropIds(id, ids, kind) {
            await lock(async function () {
                var job = await deps.store.getJob(id);
                if (!job) return;
                job.queue = job.queue.filter(function (x) { return ids.indexOf(x) === -1; });
                job.failed = (job.failed || 0) + ids.length;
                job.failedIds = (job.failedIds || []).concat(ids);
                job.attempts = 0;
                await save(job);
            });
        }

        /** Save a batch's songs and count them in ONE step; a reply from an old generation or other scope is thrown away. */
        async function applyBatch(id, ids, res) {
            await lock(async function () {
                var job = await deps.store.getJob(id);
                if (!job) return;
                var gen = await deps.store.getGeneration();
                if (!acceptReply(job, gen, res.scope)) {
                    /* Late or foreign reply: nothing is written. A scope change ends the job; a generation change removes it. */
                    if (job.generation !== gen) { await deps.store.deleteJob(id); await publish(); return; }
                    job.state = STATE.CANCELLED; job.problem = 'reading-rights-changed'; job.queue = [];
                    await save(job);
                    return;
                }
                var results = (res.body && res.body.results) || [];
                var byId = {};
                results.forEach(function (r) { byId[String(r.id).toUpperCase()] = r; });
                var versions = {};
                var removeIds = [];
                var savedNow = 0, unavailableNow = 0, failedNow = 0, failedList = [];
                for (var i = 0; i < ids.length; i++) {
                    var r = byId[ids[i]];
                    if (r && r.status === 'ok' && typeof r.html === 'string') {
                        try { await deps.saveSong(ids[i], r.html); versions[ids[i]] = r.version; savedNow++; }
                        catch (e) { failedNow++; failedList.push(ids[i]); }
                    } else if (r && (r.status === 'gone' || r.status === 'unavailable' || r.status === 'moved')) {
                        unavailableNow++;
                        if (mayRemoveSaved(r.status, job.scope, res.scope)) removeIds.push(ids[i]);
                    } else { failedNow++; failedList.push(ids[i]); }
                }
                if (Object.keys(versions).length) await deps.store.putSaved(job.songbook, versions);
                if (removeIds.length) {
                    for (var k = 0; k < removeIds.length; k++) { try { await deps.removeSong(removeIds[k]); } catch (e) { /* best effort */ } }
                    await deps.store.deleteSaved(job.songbook, removeIds);
                }
                job.queue = job.queue.filter(function (x) { return ids.indexOf(x) === -1; });
                job.saved = (job.saved || 0) + savedNow;
                job.unavailable = (job.unavailable || 0) + unavailableNow;
                job.failed = (job.failed || 0) + failedNow;
                job.failedIds = (job.failedIds || []).concat(failedList);
                job.attempts = 0;
                await save(job);
            });
        }

        /**
         * The queue is empty. Ask once more what the book holds now: songs that changed while we
         * downloaded are fetched in ONE extra pass at most; anything still changing shows as
         * "update available". Returns true when the job is finished.
         */
        async function finishOrRecheck(job, ctl) {
            var m;
            try { m = await deps.fetchManifest(job.songbook, ctl.signal); } catch (e) { m = null; }
            if (m && m.keep === false) m = null;   /* #2613: answered while following a service, so no answer */
            var saved = await reconcileSaved(job.songbook, await deps.store.getSaved(job.songbook));
            var songs = (m && m.status === 200 && m.body && m.body.songs) || null;
            var finished = null;
            /* The check took time: the person may have cancelled, paused or signed out meanwhile. Re-read the job and the
               generation under the lock before writing anything, so a stop is never turned into "finished" (and no alert). */
            var carryOn = await lock(async function () {
                var fresh = await deps.store.getJob(job.id);
                if (!fresh || fresh.state !== STATE.DOWNLOADING) return 'stop';
                if (fresh.generation !== (await deps.store.getGeneration())) return 'stop';
                if (songs && acceptReply(fresh, await deps.store.getGeneration(), m.scope)) {
                    var again = planNeeded(songs, saved).filter(function (x) { return !(fresh.failedIds && fresh.failedIds.indexOf(x) !== -1); });
                    if (again.length && fresh.pass < 1) {
                        fresh.pass = 1; fresh.queue = again; fresh.total = songs.length;
                        /* The extra pass re-fetches these songs and counts them again: take them off the count first. */
                        fresh.saved = Math.min(fresh.saved || 0, Math.max(0, songs.length - again.length));
                        await save(fresh);
                        return 'again';
                    }
                    fresh.updateAvailable = again.length;
                }
                if (fresh.total > 0 && (fresh.saved || 0) > fresh.total) fresh.saved = fresh.total;
                fresh.state = (fresh.failed > 0) ? STATE.FINISHED_PROBLEMS : STATE.FINISHED;
                fresh.problem = null;
                await save(fresh);
                finished = fresh;
                return 'done';
            });
            if (carryOn === 'again') return false;
            if (carryOn === 'stop' || !finished) return true;
            if (deps.onJobDone) { try { await deps.onJobDone(finished); } catch (e) { /* extras never fail a finished download */ } }
            try { await alertFinished(finished); } catch (e) { /* an alert is a courtesy; it never fails a finished download */ }
            return true;
        }

        return {
            start: start, pause: pause, resume: resume, cancel: cancel,
            resumeAll: resumeAll, clearAll: clearAll, publish: publish, whenIdle: whenIdle,
            evictSongbook: evictSongbook, setSettings: setSettings, getSettings: getSettings,
            list: async function () { return (await deps.store.listJobs()).map(publicJob); }
        };
    }

    /** An in-memory store with the same shape the browser one has (for tests and as a reference). */
    function createMemoryStore() {
        var jobs = {}, saved = {}, generation = 0, settings = {};
        function clone(x) { return x === undefined ? x : JSON.parse(JSON.stringify(x)); }
        return {
            getJob: async function (id) { return clone(jobs[id]) || null; },
            putJob: async function (j) { jobs[j.id] = clone(j); },
            listJobs: async function () { return Object.keys(jobs).map(function (k) { return clone(jobs[k]); }); },
            deleteJob: async function (id) { delete jobs[id]; },
            getSaved: async function (book) { return clone(saved[book]) || {}; },
            putSaved: async function (book, map) { saved[book] = Object.assign(saved[book] || {}, map); },
            deleteSaved: async function (book, ids) { ids.forEach(function (i) { if (saved[book]) delete saved[book][i]; }); },
            clearSaved: async function (book) { delete saved[book]; },
            clearAll: async function () { jobs = {}; saved = {}; },
            getGeneration: async function () { return generation; },
            setGeneration: async function (n) { generation = n; },
            getSetting: async function (name) { return clone(settings[name]) || null; },
            putSetting: async function (name, v) { settings[name] = clone(v); }
        };
    }

    var api = {
        MSG: MSG, STATE: STATE, BATCH_SIZE: BATCH_SIZE, MAX_ATTEMPTS: MAX_ATTEMPTS, MIN_FREE_BYTES: MIN_FREE_BYTES,
        isRunnable: isRunnable, isFinal: isFinal, planNeeded: planNeeded, nextBatch: nextBatch,
        retryPlan: retryPlan, acceptReply: acceptReply, mayRemoveSaved: mayRemoveSaved, enoughSpace: enoughSpace,
        normaliseSettings: normaliseSettings, connectionAllows: connectionAllows, finishAlertPlan: finishAlertPlan,
        legacyProgressMessage: legacyProgressMessage, legacyDoneMessage: legacyDoneMessage,
        legacyStoppedMessage: legacyStoppedMessage, legacyStateMessage: legacyStateMessage,
        publicJob: publicJob, createMutex: createMutex, createDownloadManager: createDownloadManager,
        createMemoryStore: createMemoryStore
    };
    root.IHYMNS_DOWNLOADS = api;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof self !== 'undefined' ? self : (typeof globalThis !== 'undefined' ? globalThis : this));
