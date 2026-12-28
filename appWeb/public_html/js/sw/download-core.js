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
 *   - W4: when the person leaves the page and the browser has Background Fetch, the remaining
 *     batches are handed to the browser as ONE named fetch (never blocking: if it cannot start,
 *     or ends early, the worker's own path carries on); what arrived is saved through the same
 *     generation-and-scope checks as any other reply;
 *   - W4: a "finished" alert is built here as a plain description and only shown when the person
 *     switched it on (off by default), the browser has granted permission, and no page of ours
 *     is on screen. Nothing is ever sent to our server.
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
        STATE:  'DOWNLOAD_STATE',
        SETTINGS: 'DOWNLOAD_SETTINGS',
        LEAVING:  'DOWNLOAD_LEAVING'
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
     * W4: the person's two download switches, the finish alert and Background Fetch
     * ------------------------------------------------------------------ */

    var MOBILE_DATA = ['words-any', 'all', 'wifi-only'];
    /** One song batch is about this big at most; Background Fetch wants an upper estimate, and a generous one is harmless. */
    var BG_BYTES_PER_SONG = 200 * 1024;
    /** A Background Fetch is only worth starting for more than this many songs still to come. */
    var BG_MIN_SONGS = 1;
    var BG_PREFIX = 'ihymns-dl-';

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

    /** The name a Background Fetch is registered under. It carries the job and the generation, so a late result can be told apart. */
    function backgroundId(jobId, generation) { return BG_PREFIX + jobId + '-g' + generation; }
    /** Read a name made by backgroundId; null when it is not one of ours. */
    function parseBackgroundId(id) {
        var m = /^ihymns-dl-(.+)-g(\d+)$/.exec(String(id || ''));
        return m ? { jobId: m[1], generation: parseInt(m[2], 10) } : null;
    }

    /** The song ids a batch request asked for, read back from its address (so results need no separate list). */
    function idsFromBatchUrl(url) {
        try {
            var u = new URL(url, 'https://x.invalid');
            var raw = u.searchParams.get('ids') || '';
            return raw.split(',').map(function (x) { return x.trim().toUpperCase(); }).filter(Boolean);
        } catch (e) { return []; }
    }

    /**
     * What to hand to the browser's Background Fetch. Pure.
     * Words only (audio and sheet music keep to the worker's own path), the songs still needed, in batches of
     * BATCH_SIZE, one GET each. Nothing is planned when it is not worth it.
     * @returns {?{id:string, urls:string[], total:number, count:number}}
     */
    function backgroundFetchPlan(job, generation) {
        if (!job || !Array.isArray(job.queue) || job.queue.length < BG_MIN_SONGS) return null;
        if (!isRunnable(job.state)) return null;
        var urls = [];
        for (var i = 0; i < job.queue.length; i += BATCH_SIZE) {
            var ids = job.queue.slice(i, i + BATCH_SIZE);
            urls.push('/api?action=offline_songs&songbook=' + encodeURIComponent(job.songbook)
                + '&ids=' + encodeURIComponent(ids.join(',')) + '&as=html');
        }
        return { id: backgroundId(job.id, generation), urls: urls, total: job.queue.length * BG_BYTES_PER_SONG, count: job.queue.length };
    }

    /** The small, safe description of a job a page may show (no queue, no internals). */
    function publicJob(job) {
        var done = job.saved || 0;
        return {
            id: job.id, songbook: job.songbook, name: job.name, state: job.state,
            total: job.total || 0, done: done, failed: job.failed || 0,
            unavailable: job.unavailable || 0, updateAvailable: job.updateAvailable || 0,
            problem: job.problem || null, includeFiles: !!job.includeFiles,
            background: !!job.bgFetchId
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
     *   (optional) backgroundFetch {supported(), start(id, urls, total, title)->bool, exists(id)->bool, abort(id)}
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
        /** Stop the browser's own background fetch for a job, if there is one. Never throws. */
        async function abortBackground(job) {
            if (job && job.bgFetchId && deps.backgroundFetch) {
                try { await deps.backgroundFetch.abort(job.bgFetchId); } catch (e) { /* already over */ }
            }
        }
        async function pause(id) { abort(id); await abortBackground(await deps.store.getJob(id)); return setState(id, STATE.PAUSED, null); }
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
            await abortBackground(job);
            if (!job || isFinal(job.state)) return job;
            job.state = STATE.CANCELLED;
            job.queue = [];
            await save(job);
            return job;
        }

        /** Pick up unfinished work (page load, worker start). Paused jobs stay paused. */
        async function resumeAll() {
            /* A job marked "handed to the browser" whose fetch no longer exists (the browser dropped it) must not wait for ever. */
            var jobs = await deps.store.listJobs();
            for (var i = 0; i < jobs.length; i++) {
                if (!jobs[i].bgFetchId) continue;
                var alive = false;
                try { alive = !!(deps.backgroundFetch && await deps.backgroundFetch.exists(jobs[i].bgFetchId)); } catch (e) { alive = false; }
                if (!alive) { jobs[i].bgFetchId = null; await save(jobs[i]); }
            }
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

        /* ---------------- W4: Background Fetch ---------------- */
        /**
         * The person has left the page. Hand every running job's remaining batches to the browser as one named fetch,
         * where the browser has Background Fetch. Never blocks and never fails the job: if it cannot start, nothing changes.
         * @returns {Promise<string[]>} the ids of the jobs handed over
         */
        async function handOffAll() {
            var bf = deps.backgroundFetch;
            if (!bf || !bf.supported()) return [];
            var done = [];
            var jobs = await deps.store.listJobs();
            for (var i = 0; i < jobs.length; i++) {
                var j = jobs[i];
                if (j.bgFetchId || j.state !== STATE.DOWNLOADING) continue;
                var plan = backgroundFetchPlan(j, await deps.store.getGeneration());
                if (!plan || j.generation !== (await deps.store.getGeneration())) continue;
                var started = false;
                try { started = !!(await bf.start(plan.id, plan.urls, plan.total, j.name)); } catch (e) { started = false; }
                if (!started) continue;
                await lock(async function () {
                    var fresh = await deps.store.getJob(j.id);
                    if (fresh && !isFinal(fresh.state)) { fresh.bgFetchId = plan.id; await save(fresh); done.push(j.id); }
                });
                if (done.indexOf(j.id) === -1) { try { await bf.abort(plan.id); } catch (e) { /* nothing to undo */ } }
                else abort(j.id);       /* the worker's own request stops; the browser carries on */
            }
            return done;
        }

        /**
         * A Background Fetch ended. Save whatever arrived (through the SAME generation and scope checks as any reply),
         * then either carry on (worker path) or, if the person stopped it in the browser's own notice, pause the job.
         * @param {string} fetchId  the name made by backgroundId
         * @param {'success'|'fail'|'abort'} outcome
         * @param {{ids:string[], res:{status:number, scope:?string, body:object}}[]} batches  the replies that arrived
         */
        async function finishBackground(fetchId, outcome, batches) {
            var parsed = parseBackgroundId(fetchId);
            if (!parsed) return;
            var job = await deps.store.getJob(parsed.jobId);
            if (!job) return;                                             /* cleared meanwhile: nothing to save */
            if (parsed.generation !== (await deps.store.getGeneration())) return;   /* a late result from before a clear */
            for (var i = 0; i < (batches || []).length; i++) {
                var b = batches[i];
                if (b && b.res && b.res.status === 200 && Array.isArray(b.ids) && b.ids.length) await applyBatch(job.id, b.ids, b.res);
            }
            var after = await deps.store.getJob(job.id);
            if (!after) return;
            after.bgFetchId = null;
            await save(after);
            if (outcome === 'abort' && isRunnable(after.state)) { await setState(after.id, STATE.PAUSED, null); return; }
            if (isRunnable(after.state)) drain();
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
            var jobs = await deps.store.listJobs();
            for (var i = 0; i < jobs.length; i++) {
                if (String(jobs[i].songbook).toUpperCase() !== want) continue;
                spellings[jobs[i].songbook] = true;
                abort(jobs[i].id);
                await abortBackground(jobs[i]);
            }
            await lock(async function () {
                var now = await deps.store.listJobs();
                for (var k = 0; k < now.length; k++) {
                    if (String(now[k].songbook).toUpperCase() === want) await deps.store.deleteJob(now[k].id);
                }
                var names = Object.keys(spellings);
                for (var n = 0; n < names.length; n++) await deps.store.clearSaved(names[n]);
                if (clearContent) await clearContent();
            });
            await publish();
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
            for (var i = 0; i < jobs.length; i++) { abort(jobs[i].id); await abortBackground(jobs[i]); }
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
                if (job.bgFetchId) return;                 /* the browser is fetching it: nothing for the worker to do */
                if ((await deps.store.getGeneration()) !== job.generation) { await deps.store.deleteJob(id); await publish(); return; }
                if (!enoughSpace(await deps.freeSpace())) { await setState(id, STATE.WAITING_SPACE, 'space'); return; }
                if (await connectionBlocks()) { await setState(id, STATE.WAITING_CONNECTION, 'wifi-only'); return; }
                job.state = STATE.DOWNLOADING; job.problem = null;
                await save(job);

                /* 1. The list of what this reader may save, minus what is already saved at that version. */
                if (job.queue === null) {
                    var m = await tryRequest(job, ctl, function () { return deps.fetchManifest(job.songbook, ctl.signal); });
                    if (m.stop) return;
                    if (m.res.status === 404) { job.queue = []; job.total = 0; job.state = STATE.FINISHED; job.problem = 'empty'; await save(job); return; }
                    if (m.res.status !== 200) { await failJob(job, 'manifest'); return; }
                    job.scope = m.res.scope || null;
                    var saved = await reconcileSaved(job.songbook, await deps.store.getSaved(job.songbook));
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
                    if (job.bgFetchId) return;             /* handed to the browser while this batch was in flight */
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
                        await save(fresh);
                        return 'again';
                    }
                    fresh.updateAvailable = again.length;
                }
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
            evictSongbook: evictSongbook, setSettings: setSettings, getSettings: getSettings, handOffAll: handOffAll, finishBackground: finishBackground,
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
        normaliseSettings: normaliseSettings, connectionAllows: connectionAllows, finishAlertPlan: finishAlertPlan, backgroundFetchPlan: backgroundFetchPlan,
        backgroundId: backgroundId, parseBackgroundId: parseBackgroundId, idsFromBatchUrl: idsFromBatchUrl,
        publicJob: publicJob, createMutex: createMutex, createDownloadManager: createDownloadManager,
        createMemoryStore: createMemoryStore
    };
    root.IHYMNS_DOWNLOADS = api;
    if (typeof module !== 'undefined' && module.exports) module.exports = api;
})(typeof self !== 'undefined' ? self : (typeof globalThis !== 'undefined' ? globalThis : this));
