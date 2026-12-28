/**
 * iHymns — downloads: what the page shows and says about saving songbooks (#2416 W3)
 *
 * Copyright (c) 2026 iHymns. All rights reserved.
 *
 * ELI5: the service worker's download manager does the saving. This file only
 * (1) sends it commands (start, pause, resume, cancel), (2) remembers the
 * progress it reports, and (3) draws ONE slim bar at the bottom of every page, so
 * a download can be seen and controlled from anywhere, not only from Settings.
 * No page owns a download: leaving a page never stops one.
 *
 * Detail: the bar is `position: fixed` on <body>, so it survives the SPA's page
 * swap on its own. Per rule #32, `renderDownloadBar()` removes any existing bar as
 * its very first statement, and the router calls it on EVERY navigation.
 * Cancel keeps the songs already saved (D-128 answer 2) and says how many.
 * The mobile-data setting (D-128 answer 1) is read here; browsers that cannot
 * tell which connection is in use cannot enforce it, and the setting says so.
 *
 * @see docs/plans/offline-background-download-2416.md  sections 5, 6
 * @see docs/decisions/128-offline-download-answers-mobile-data-cancel-live-card-push-alert.md
 */

import { DOWNLOAD_MSG, STORAGE_OFFLINE_MOBILE_DATA, EVT_PROFILE_APPLIED } from '../constants.js';
import { readOfflineSwitches } from './offline-alerts.js';

/** The three choices for the mobile-data setting, and the safe default. */
export const MOBILE_DATA_CHOICES = Object.freeze(['words-any', 'all', 'wifi-only']);
export const MOBILE_DATA_DEFAULT = 'words-any';

/** Read the setting; anything unknown is the safe default. */
export function readMobileDataSetting(storage = (typeof localStorage !== 'undefined' ? localStorage : null)) {
    let v = null;
    try { v = storage ? storage.getItem(STORAGE_OFFLINE_MOBILE_DATA) : null; } catch { /* blocked storage */ }
    return MOBILE_DATA_CHOICES.includes(v) ? v : MOBILE_DATA_DEFAULT;
}

/**
 * May this kind of download use the current connection?
 * @param {'words'|'media'} kind  words = song text; media = audio and sheet music
 * @param {string} setting        one of MOBILE_DATA_CHOICES
 * @param {?object} connection    navigator.connection, or null/undefined when the browser has none
 * @returns {{allowed:boolean, reason:?string}} reason is a plain word, never a sentence
 */
export function downloadAllowedOnConnection(kind, setting, connection) {
    /* A browser that does not say which connection is in use (Safari, Firefox) cannot be held to the setting. */
    const metered = connection && (connection.type === 'cellular' || connection.saveData === true);
    if (!metered) return { allowed: true, reason: null };
    if (setting === 'all') return { allowed: true, reason: null };
    if (setting === 'wifi-only') return { allowed: false, reason: 'wifi-only' };
    return kind === 'media' ? { allowed: false, reason: 'media-needs-wifi' } : { allowed: true, reason: null };
}

/**
 * What the bar says about one job. Pure, so it can be tested.
 * @param {object} job  a job as the manager reports it (id, songbook, name, state, total, done, failed, problem)
 * @param {{backgroundFetch?:boolean}} [opts]  whether this browser can carry on after the page closes (W4)
 * @returns {{text:string, hint:?string, value:number, max:number, showBar:boolean, canPause:boolean, canResume:boolean,
 *            canCancel:boolean, canRemove:boolean, canRetry:boolean, tone:'info'|'warn'|'done'}}
 */
export function describeJob(job, opts = {}) {
    const n = (x) => Number(x || 0).toLocaleString('en');
    /* One honest line about what happens if the person leaves (plan section 3): never more than the browser can do. */
    const running = job.state === 'waiting' || job.state === 'downloading' || job.state === 'waiting-connection';
    let hint = null;
    if (running && job.background) hint = 'Carrying on in the background. Your browser shows its own progress.';
    else if (running && opts.backgroundFetch === false) hint = 'Keep iHymns open to finish. If you close it, the download carries on next time.';
    const base = { hint, value: job.done || 0, max: Math.max(job.total || 0, 1), showBar: true, canPause: false, canResume: false,
        canCancel: false, canRemove: false, canRetry: false, tone: 'info' };
    switch (job.state) {
        case 'paused':
            return { ...base, text: `${job.name} paused · ${n(job.done)} of ${n(job.total)}`, canResume: true, canCancel: true };
        case 'waiting-space':
            return { ...base, text: `${job.name} is waiting for space on this device. Free some space, then tap Resume.`, canResume: true, canCancel: true, tone: 'warn' };
        case 'waiting-connection':
            if (job.problem === 'wifi-only') {
                return { ...base, text: `${job.name} is waiting for Wi-Fi (your "Wi-Fi only" choice) · ${n(job.done)} of ${n(job.total)}`, canCancel: true, tone: 'warn' };
            }
            return { ...base, text: `${job.name} is waiting for a connection · ${n(job.done)} of ${n(job.total)}`, canPause: true, canCancel: true, tone: 'warn' };
        case 'finished':
            return { ...base, text: `${job.name} saved for offline use · ${n(job.total)} songs`, showBar: false, tone: 'done' };
        case 'finished-problems': {
            const bad = job.failed || 0;
            return { ...base, text: `${job.name}: ${n(job.done)} saved, ${n(bad)} could not be downloaded`, showBar: false, canRetry: true, tone: 'warn' };
        }
        case 'cancelled':
            return job.problem === 'reading-rights-changed'
                ? { ...base, text: `${job.name} download stopped because what you may read changed.`, showBar: false, tone: 'warn' }
                : { ...base, text: `${n(job.done)} songs kept`, showBar: false, canRemove: (job.done || 0) > 0 };
        default:
            return { ...base, text: `Saving ${job.name} · ${n(job.done)} of ${n(job.total)}`, canPause: true, canCancel: true };
    }
}

/**
 * Should a screen reader be told about this change? Only at the start, each quarter, the end and problems,
 * never for every song.
 */
export function shouldAnnounce(prev, next) {
    if (!next) return false;
    if (!prev || prev.state !== next.state) return true;
    if (!next.total) return false;
    return Math.floor((next.done * 4) / next.total) > Math.floor(((prev.done || 0) * 4) / next.total);
}

/* ---------------------------------------------------------------------------
 * Browser side: state, commands, the bar
 * ------------------------------------------------------------------------- */

const state = { jobs: new Map(), shown: new Map(), notice: null, announcer: null };
const RUNNABLE = new Set(['waiting', 'downloading', 'waiting-connection', 'waiting-space']);
const FINAL = new Set(['finished', 'finished-problems', 'cancelled']);
const OTHER_BOTTOM_BARS = ['live-host-bar', 'setlist-song-nav'];

async function worker() {
    if (typeof navigator === 'undefined' || !navigator.serviceWorker) throw new Error('No service worker');
    if (navigator.serviceWorker.controller) return navigator.serviceWorker.controller;
    const reg = await navigator.serviceWorker.ready;
    if (!reg.active) throw new Error('Service worker not active');
    return reg.active;
}
async function send(msg) { try { (await worker()).postMessage(msg); } catch { /* no worker: nothing to command */ } }

export const startDownload  = (songbook, name, includeFiles = false) => send({ type: DOWNLOAD_MSG.START, songbook, name, includeFiles });
export const pauseDownload  = (jobId) => send({ type: DOWNLOAD_MSG.PAUSE, jobId });
export const resumeDownload = (jobId) => send({ type: DOWNLOAD_MSG.RESUME, jobId });
export const cancelDownload = (jobId) => send({ type: DOWNLOAD_MSG.CANCEL, jobId });
export const removeSavedSongbook = (songbook) => send({ type: 'EVICT_SONGBOOK', songbook });

/** Does this browser have Background Fetch (the Chrome family)? Safari and Firefox do not. */
export function backgroundFetchSupported() {
    return typeof window !== 'undefined' && 'BackgroundFetchManager' in window;
}

/**
 * Tell the worker the person's download switches. It cannot read this page's storage, so they are passed over:
 * the finish alert, the progress card, and the mobile-data choice. Called at start-up, whenever a switch changes
 * and whenever the account hands this device a changed setting.
 */
export function sendDownloadSettings(storage = (typeof localStorage !== 'undefined' ? localStorage : null)) {
    return send({ type: DOWNLOAD_MSG.SETTINGS, settings: { ...readOfflineSwitches(storage), mobileData: readMobileDataSetting(storage) } });
}

/** True when any download is still running (so leaving the page matters). */
export function hasRunningDownload() {
    for (const job of state.jobs.values()) if (RUNNABLE.has(job.state)) return true;
    return false;
}

function announceText(text) {
    if (!text || typeof document === 'undefined') return;
    if (!state.announcer || !state.announcer.isConnected) {
        const el = document.createElement('div');
        el.className = 'visually-hidden';
        el.setAttribute('role', 'status');
        el.setAttribute('aria-live', 'polite');
        document.body.appendChild(el);
        state.announcer = el;
    }
    state.announcer.textContent = '';
    setTimeout(() => { if (state.announcer) state.announcer.textContent = text; }, 50);
}

/** Take one STATE message from the worker. */
export function applyStateMessage(msg) {
    if (!msg || !Array.isArray(msg.jobs)) return;
    const next = new Map();
    for (const job of msg.jobs) {
        const prev = state.jobs.get(job.id);
        next.set(job.id, job);
        if (shouldAnnounce(prev, job)) announceText(describeJob(job).text);
        /* A job that just reached its end during this visit stays on the bar until it is dismissed
           (cancelled / problems) or for a few seconds (finished). A job found already finished at page load is not shown. */
        if (prev && !FINAL.has(prev.state) && FINAL.has(job.state)) {
            state.shown.set(job.id, job);
            if (job.state === 'finished') setTimeout(() => { state.shown.delete(job.id); renderDownloadBar(); }, 6000);
        }
    }
    if (msg.stopped) {
        for (const j of state.jobs.values()) state.shown.delete(j.id);
    }
    state.jobs = next;
    for (const id of [...state.shown.keys()]) {
        const live = next.get(id);
        if (live) state.shown.set(id, live); else state.shown.delete(id);
    }
    renderDownloadBar();
}

/** A short notice with an optional action (for example "Audio waits for Wi-Fi", with Download Anyway). */
export function setDownloadNotice(notice) { state.notice = notice || null; renderDownloadBar(); }

function button(label, onClick, cls = 'btn-outline-secondary') {
    const b = document.createElement('button');
    b.type = 'button';
    b.className = `btn btn-sm ${cls}`;
    b.style.minHeight = '44px';
    b.style.minWidth = '44px';
    b.textContent = label;
    b.addEventListener('click', onClick);
    return b;
}

/**
 * Draw (or remove) the bar. Rule #32: the existing bar is removed FIRST, before any early return, because a
 * fixed element on <body> is not swept away by the router's page swap.
 */
export function renderDownloadBar() {
    if (typeof document === 'undefined') return;
    document.getElementById('download-bar')?.remove();

    const entries = [];
    for (const job of state.jobs.values()) if (!FINAL.has(job.state)) entries.push(job);
    for (const job of state.shown.values()) if (FINAL.has(job.state)) entries.push(job);
    if (entries.length === 0 && !state.notice) return;

    const bar = document.createElement('div');
    bar.id = 'download-bar';
    bar.className = 'bg-body border-top shadow-sm px-3 py-2';
    bar.setAttribute('role', 'group');
    bar.setAttribute('aria-label', 'Downloads');
    let offset = 0;
    for (const id of OTHER_BOTTOM_BARS) { const o = document.getElementById(id); if (o) offset += o.offsetHeight || 0; }
    bar.style.cssText = `position:fixed;left:0;right:0;bottom:${offset}px;z-index:1070;`
        + 'padding-bottom:calc(0.5rem + env(safe-area-inset-bottom, 0px));';

    for (const job of entries) {
        const d = describeJob(job, { backgroundFetch: backgroundFetchSupported() });
        const row = document.createElement('div');
        row.className = 'd-flex flex-wrap align-items-center gap-2';
        row.dataset.downloadJob = job.id;
        row.dataset.songbook = job.songbook;
        const col = document.createElement('div');
        col.className = 'flex-grow-1';
        col.style.minWidth = '12rem';
        const text = document.createElement('div');
        text.className = 'small';
        text.textContent = d.text;
        col.appendChild(text);
        if (d.hint) {
            const hint = document.createElement('div');
            hint.className = 'small text-muted';
            hint.textContent = d.hint;
            col.appendChild(hint);
        }
        if (d.showBar) {
            const p = document.createElement('progress');
            p.className = 'w-100';
            p.max = d.max; p.value = d.value;
            p.setAttribute('aria-label', `${job.name} download progress`);
            col.appendChild(p);
        }
        row.appendChild(col);
        if (d.canPause) row.appendChild(button('Pause', () => pauseDownload(job.id)));
        if (d.canResume) row.appendChild(button('Resume', () => resumeDownload(job.id), 'btn-primary'));
        if (d.canCancel) row.appendChild(button('Cancel Download', () => cancelDownload(job.id)));
        if (d.canRetry) row.appendChild(button('Try Again', () => { state.shown.delete(job.id); startDownload(job.songbook, job.name); }, 'btn-primary'));
        if (d.canRemove) row.appendChild(button('Remove', () => { state.shown.delete(job.id); removeSavedSongbook(job.songbook); renderDownloadBar(); }));
        if (FINAL.has(job.state)) row.appendChild(button('Dismiss', () => { state.shown.delete(job.id); renderDownloadBar(); }));
        bar.appendChild(row);
    }
    if (state.notice) {
        const row = document.createElement('div');
        row.className = 'd-flex flex-wrap align-items-center gap-2';
        const t = document.createElement('div');
        t.className = 'small flex-grow-1';
        t.textContent = state.notice.text;
        row.appendChild(t);
        if (state.notice.actionLabel) row.appendChild(button(state.notice.actionLabel, () => { const a = state.notice.action; state.notice = null; renderDownloadBar(); a && a(); }, 'btn-primary'));
        row.appendChild(button('Dismiss', () => { state.notice = null; renderDownloadBar(); }));
        bar.appendChild(row);
    }
    document.body.appendChild(bar);
}

/** Listen once for the worker's reports. Safe to call more than once. */
let _listening = false;
export function bootDownloads() {
    if (_listening || typeof navigator === 'undefined' || !navigator.serviceWorker) return;
    _listening = true;
    navigator.serviceWorker.addEventListener('message', (ev) => {
        const msg = ev.data || {};
        if (msg.type === DOWNLOAD_MSG.STATE) applyStateMessage(msg);
    });
    /* W4: the worker needs the person's switches, and needs to know when the person leaves so it can hand a running download
       to the browser. Both are best effort: a failure here never touches the download itself. */
    sendDownloadSettings();
    /* profile-sync dispatches this on `document` (like settings.js listens), so it must be heard there. */
    if (typeof document !== 'undefined') document.addEventListener(EVT_PROFILE_APPLIED, () => { sendDownloadSettings(); });
    /* "Wi-Fi only": when the browser reports a change of connection, ask the worker to look again (it carries on if allowed now). */
    if (typeof navigator !== 'undefined' && navigator.connection && typeof navigator.connection.addEventListener === 'function') {
        navigator.connection.addEventListener('change', () => { send({ type: DOWNLOAD_MSG.STATUS }); });
    }
    if (typeof document !== 'undefined') {
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'hidden' && hasRunningDownload()) send({ type: DOWNLOAD_MSG.LEAVING });
        });
    }
}
if (typeof document !== 'undefined') bootDownloads();
