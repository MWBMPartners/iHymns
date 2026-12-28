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
 *   - cancel keeps the songs already saved (D-128 answer 2).
 *
 * @see docs/decisions/128-offline-download-answers-mobile-data-cancel-live-card-push-alert.md
 */
(function (root) {
    'use strict';

    /** Message names shared with the pages (js/constants.js repeats them; a test keeps both in step, rule #35). */
    var MSG = Object.freeze({
        START:  'DOWNLOAD_START',
        PAUSE:  'DOWNLOAD_PAUSE',
        RESUME: 'DOWNLOAD_RESUME',
        CANCEL: 'DOWNLOAD_CANCEL',
        STATUS: 'DOWNLOAD_STATUS',
        STATE:  'DOWNLOAD_STATE'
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

    /** The small, safe description of a job a page may show (no queue, no internals). */
    function publicJob(job) {
        var done = job.saved || 0;
        return {
            id: job.id, songbook: job.songbook, name: job.name, state: job.state,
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
            var jobs = await deps.store.listJobs();
            for (var i = 0; i < jobs.length; i++) {
                if (jobs[i].songbook === opts.songbook && !isFinal(jobs[i].state)) {
                    if (jobs[i].state !== STATE.PAUSED) drain();
                    return jobs[i];
                }
            }
            var job = {
                id: newId(), songbook: opts.songbook, name: opts.name || opts.songbook,
                state: STATE.WAITING, generation: await deps.store.getGeneration(),
                scope: undefined, queue: null, attempts: 0, pass: 0,
                total: 0, saved: 0, failed: 0, unavailable: 0, updateAvailable: 0,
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
        async function pause(id) { abort(id); return setState(id, STATE.PAUSED, null); }
        async function resume(id) {
            var job = await deps.store.getJob(id);
            if (job && job.state === STATE.PAUSED) {
                await setState(id, STATE.WAITING, null);
                drain();
            }
        }
        /** Cancel keeps every song already saved (D-128 answer 2). */
        async function cancel(id) {
            abort(id);
            var job = await deps.store.getJob(id);
            if (!job || isFinal(job.state)) return job;
            job.state = STATE.CANCELLED;
            job.queue = [];
            await save(job);
            return job;
        }

        /** Pick up unfinished work (page load, worker start). Paused jobs stay paused. */
        async function resumeAll() { await drain(); }

        /**
         * Sign-out / change of reading rights. Order matters (plan §5):
         *   1. stop every running job and cancel its requests;
         *   2. raise the generation number, so any reply still on its way is void;
         *   3. only then clear (the caller clears the stored songs through `clearContent`).
         */
        async function clearAll(reason, clearContent) {
            var jobs = await deps.store.listJobs();
            for (var i = 0; i < jobs.length; i++) abort(jobs[i].id);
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
                        if (after && isRunnable(after.state)) skip[after.id] = true;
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
                job.state = STATE.DOWNLOADING; job.problem = null;
                await save(job);

                /* 1. The list of what this reader may save, minus what is already saved at that version. */
                if (job.queue === null) {
                    var m = await tryRequest(job, ctl, function () { return deps.fetchManifest(job.songbook, ctl.signal); });
                    if (m.stop) return;
                    if (m.res.status === 404) { job.queue = []; job.total = 0; job.state = STATE.FINISHED; job.problem = 'empty'; await save(job); return; }
                    if (m.res.status !== 200) { await failJob(job, 'manifest'); return; }
                    job.scope = m.res.scope || null;
                    var saved = await deps.store.getSaved(job.songbook);
                    var songs = (m.res.body && m.res.body.songs) || [];
                    job.manifest = songs;
                    job.total = songs.length;
                    job.queue = planNeeded(songs, saved);
                    job.saved = songs.length - job.queue.length;
                    await save(job);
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
            var saved = await deps.store.getSaved(job.songbook);
            var songs = (m && m.status === 200 && m.body && m.body.songs) || null;
            if (songs && acceptReply(job, await deps.store.getGeneration(), m.scope)) {
                var again = planNeeded(songs, saved).filter(function (x) { return !(job.failedIds && job.failedIds.indexOf(x) !== -1); });
                if (again.length && job.pass < 1) {
                    job.pass = 1; job.queue = again; job.total = songs.length;
                    await save(job);
                    return false;
                }
                job.updateAvailable = again.length;
            }
            job.state = (job.failed > 0) ? STATE.FINISHED_PROBLEMS : STATE.FINISHED;
            job.problem = null;
            await save(job);
            if (deps.onJobDone) { try { await deps.onJobDone(job); } catch (e) { /* extras never fail a finished download */ } }
            return true;
        }

        return {
            start: start, pause: pause, resume: resume, cancel: cancel,
            resumeAll: resumeAll, clearAll: clearAll, publish: publish, whenIdle: whenIdle,
            list: async function () { return (await deps.store.listJobs()).map(publicJob); }
        };
    }

    /** An in-memory store with the same shape the browser one has (for tests and as a reference). */
    function createMemoryStore() {
        var jobs = {}, saved = {}, generation = 0;
        function clone(x) { return x === undefined ? x : JSON.parse(JSON.stringify(x)); }
        return {
            getJob: async function (id) { return clone(jobs[id]) || null; },
            putJob: async function (j) { jobs[j.id] = clone(j); },
            listJobs: async function () { return Object.keys(jobs).map(function (k) { return clone(jobs[k]); }); },
            deleteJob: async function (id) { delete jobs[id]; },
            getSaved: async function (book) { return clone(saved[book]) || {}; },
            putSaved: async function (book, map) { saved[book] = Object.assign(saved[book] || {}, map); },
            deleteSaved: async function (book, ids) { ids.forEach(function (i) { if (saved[book]) delete saved[book][i]; }); },
            clearAll: async function () { jobs = {}; saved = {}; },
            getGeneration: async function () { return generation; },
            setGeneration: async function (n) { generation = n; }
        };
    }

    var api = {
        MSG: MSG, STATE: STATE, BATCH_SIZE: BATCH_SIZE, MAX_ATTEMPTS: MAX_ATTEMPTS, MIN_FREE_BYTES: MIN_FREE_BYTES,
        isRunnable: isRunnable, isFinal: isFinal, planNeeded: planNeeded, nextBatch: nextBatch,
        retryPlan: retryPlan, acceptReply: acceptReply, mayRemoveSaved: mayRemoveSaved, enoughSpace: enoughSpace,
        publicJob: publicJob, createMutex: createMutex, createDownloadManager: createDownloadManager,
        createMemoryStore: createMemoryStore
    };
    root.IHYMNS_DOWNLOADS = api;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof self !== 'undefined' ? self : (typeof globalThis !== 'undefined' ? globalThis : this));
