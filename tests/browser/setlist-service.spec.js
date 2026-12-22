// ============================================================================
// tests/browser/setlist-service.spec.js — swipe and arrow keys follow the set
// list (#2305, D-037, plan phase W1a)
//
// Copyright (c) 2026 iHymns. All rights reserved.
//
// WHAT IT PROVES, IN A REAL BROWSER
//   1. With a set list armed, a left / right arrow press moves to the SET's
//      neighbour (not the songbook's) — exactly once.
//   2. That still works with the "keyboard shortcuts" setting switched off.
//   3. Only one Previous/Next pair is visible while the set bar shows
//      (song.php's own links are hidden by CSS).
//   4. A song that appears twice keeps its place (second copy -> the slot
//      after it).
//   5. A song that is not in the set falls back to the songbook neighbour.
//
// NO DATABASE NEEDED: the song page fragment (`/api?page=song&id=…`) is
// answered by this spec with a tiny fixture shaped like song.php's output
// (`.page-song[data-song-id]` plus `.song-navigation` with data-song-nav
// links), so the test depends only on the real JS and CSS.
//
// STATUS: written alongside the change; NOT RUN in the sandbox it was written
// in (needs Playwright + Chromium). Run: npx playwright test setlist-service
// ============================================================================

import { test, expect } from '@playwright/test';
import { ensureVendorStubs } from './browser-helpers.js';

const CTX_KEY = 'ihymns_playlist_context';
const SHORTCUTS_KEY = 'ihymns_keyboardShortcuts';

/** The songbook says: CP-2's neighbours are SB-1 and SB-3 (never in the set). */
function songFragment(id) {
    return `<div class="page-song" data-song-id="${id}">
      <h1>Song ${id}</h1>
      <nav class="song-navigation"><div class="d-flex justify-content-between">
        <a href="/song/SB-PREV-OF-${id}" data-navigate="song" data-song-nav="prev">songbook prev</a>
        <a href="/song/SB-NEXT-OF-${id}" data-navigate="song" data-song-nav="next">songbook next</a>
      </div></nav></div>`;
}

test.beforeAll(() => { ensureVendorStubs(); });

test.beforeEach(async ({ page }) => {
    await page.route('**/api?*page=song*', async (route) => {
        const id = new URL(route.request().url()).searchParams.get('id') || 'X-0';
        await route.fulfill({ status: 200, contentType: 'text/html', body: songFragment(id) });
    });
});

async function openSongInSet(page, { ids, place, shortcuts = true }) {
    await page.addInitScript(([key, ctx, sk, on]) => {
        sessionStorage.setItem(key, JSON.stringify(ctx));
        if (!on) localStorage.setItem(sk, 'false');
    }, [CTX_KEY, { songIds: ids, titles: {}, name: 'Sunday', source: 'own', sourceId: 'x', place }, SHORTCUTS_KEY, shortcuts]);
    await page.goto(`/song/${ids[place ?? 0]}`);
    await expect(page.locator('.page-song')).toBeVisible();
}

test('the right arrow goes to the next song in the SET, once', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2', 'MP-9'], place: 0 });
    await expect(page.locator('#setlist-song-nav')).toBeVisible();
    await page.keyboard.press('ArrowRight');
    await expect(page).toHaveURL(/\/song\/CP-2$/);
    /* "exactly once": one press must not have walked on to MP-9 */
    await page.waitForTimeout(400);
    await expect(page).toHaveURL(/\/song\/CP-2$/);
});

test('the set arrows work with keyboard shortcuts switched off', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2', 'MP-9'], place: 1, shortcuts: false });
    await page.keyboard.press('ArrowLeft');
    await expect(page).toHaveURL(/\/song\/CP-1$/);
});

test('only one Previous / Next pair is visible while the set bar shows', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2'], place: 0 });
    await expect(page.locator('#setlist-song-nav')).toBeVisible();
    await expect(page.locator('.song-navigation')).toBeHidden();
});

test('a repeated song keeps its copy', async ({ page }) => {
    await openSongInSet(page, { ids: ['A-1', 'B-2', 'A-1', 'C-3'], place: 2 });
    await page.keyboard.press('ArrowRight');
    await expect(page).toHaveURL(/\/song\/C-3$/);
});

test('at the end of the set, Next shows the end-of-list screen (it does not fall into the songbook)', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2'], place: 1 });
    await page.keyboard.press('ArrowRight');
    await expect(page.locator('#setlist-end-screen')).toBeVisible();
    await expect(page).toHaveURL(/\/song\/CP-2$/);
});

// ---- W1b (#2305): live order, end screen, big buttons, wake lock ----

test('the end screen: Tab stays inside it, Escape closes it', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2'], place: 1 });
    await page.locator('[data-playlist-end]').click();
    await expect(page.locator('#setlist-end-screen')).toBeVisible();
    for (let i = 0; i < 5; i++) await page.keyboard.press('Tab');
    expect(await page.evaluate(() => !!document.activeElement.closest('#setlist-end-screen'))).toBe(true);
    await page.keyboard.press('Escape');
    await expect(page.locator('#setlist-end-screen')).toHaveCount(0);
    await expect(page).toHaveURL(/\/song\/CP-2$/);
});

test('the end screen never survives a navigation', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2'], place: 1 });
    await page.locator('[data-playlist-end]').click();
    await expect(page.locator('#setlist-end-screen')).toBeVisible();
    await page.evaluate(() => window.history.pushState({}, '', '/song/CP-1'));
    await page.goBack();
    await page.evaluate(() => document.dispatchEvent(new CustomEvent('ihymns:setlists-changed')));
    await page.locator('#setlist-end-screen [data-end-action="leave"]').click();
    await expect(page.locator('#setlist-end-screen')).toHaveCount(0);
    await expect(page.locator('#setlist-song-nav')).toHaveCount(0);
});

test('set bar buttons are at least 44px tall and wide', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2', 'MP-9'], place: 1 });
    for (const sel of ['[data-playlist-nav="prev"]', '[data-playlist-nav="next"]', '.playlist-bar-exit']) {
        const box = await page.locator(sel).boundingBox();
        expect(box.height).toBeGreaterThanOrEqual(43.5);
        expect(box.width).toBeGreaterThanOrEqual(43.5);
    }
});

test('another device re-orders the set: the person stays on their song and is told', async ({ page }) => {
    const list = (ids) => [{ id: 'x', name: 'Sunday', songs: ids.map((id) => ({ id, title: 'Song ' + id })), updatedAt: new Date().toISOString() }];
    await page.addInitScript(([k, v]) => localStorage.setItem(k, JSON.stringify(v)), ['ihymns_setlists', list(['CP-1', 'CP-2', 'MP-9'])]);
    await openSongInSet(page, { ids: ['CP-1', 'CP-2', 'MP-9'], place: 1 });
    await page.evaluate((v) => {
        localStorage.setItem('ihymns_setlists', JSON.stringify(v));
        document.dispatchEvent(new CustomEvent('ihymns:setlists-changed'));
    }, list(['CP-1', 'MP-9', 'CP-2']));
    await expect(page.locator('#setlist-song-nav .playlist-bar-pos')).toHaveText('3 of 3');
    await expect(page).toHaveURL(/\/song\/CP-2$/);
});

test('the screen wake lock is requested while a set is active, also on the set list page', async ({ page }) => {
    await page.addInitScript(() => {
        window.__wl = 0;
        Object.defineProperty(navigator, 'wakeLock', { configurable: true, value: {
            request: async () => { window.__wl++; return { released: false, release: async () => {}, addEventListener() {} }; },
        } });
    });
    await openSongInSet(page, { ids: ['CP-1', 'CP-2'], place: 0 });
    await expect.poll(() => page.evaluate(() => window.__wl)).toBeGreaterThan(0);
    await page.goto('/setlist');
    expect(await page.evaluate(() => window.__wl)).toBeGreaterThan(0);
});

test('a song that is not in the set uses the songbook neighbour', async ({ page }) => {
    await page.addInitScript(([key, ctx]) => sessionStorage.setItem(key, JSON.stringify(ctx)),
        [CTX_KEY, { songIds: ['CP-1', 'CP-2'], titles: {}, name: 'Sunday', source: 'own', sourceId: 'x' }]);
    await page.goto('/song/ZZ-5');
    await expect(page.locator('#setlist-song-nav')).toHaveCount(0);
    await page.keyboard.press('ArrowRight');
    await expect(page).toHaveURL(/\/song\/SB-NEXT-OF-ZZ-5$/);
});

// ---- Service mode screen (#2305, plan phase W2a) — NOT RUN in the sandbox ----

test('service mode: top strip, big buttons, List sheet, Back to service, End service asks first', async ({ page }) => {
    await page.addInitScript(([key, ctx, rkey, rec]) => {
        sessionStorage.setItem(key, JSON.stringify(ctx));
        localStorage.setItem(rkey, JSON.stringify(rec));
    }, [CTX_KEY, { songIds: ['CP-1', 'CP-2', 'MP-9'], titles: { 'CP-1': 'One', 'CP-2': 'Two', 'MP-9': 'Nine' }, name: 'Sunday', source: 'own', sourceId: 'x', place: 1 },
        'ihymns_service_mode', { v: 1, listId: 'x', name: 'Sunday', place: 1, active: true, startedAt: Date.now(), expiresAt: Date.now() + 3600000 }]);
    await page.goto('/song/CP-2');
    await expect(page.locator('#service-top-strip')).toContainText('Song 2 of 3');
    await expect(page.locator('#setlist-song-nav .playlist-bar-btn').first()).toBeVisible();
    const box = await page.locator('#setlist-song-nav [data-playlist-nav="next"]').boundingBox();
    expect(box.height).toBeGreaterThanOrEqual(44);
    await page.locator('[data-service-list]').click();
    await expect(page.locator('#service-list-sheet [aria-current="true"]')).toContainText('Two');
    await page.keyboard.press('Escape');
    await expect(page.locator('#service-list-sheet')).toHaveCount(0);
    await page.locator('[data-service-end]').click();
    await expect(page.locator('#service-end-confirm')).toBeVisible();
    await page.locator('[data-service-cancel]').click();
    await expect(page.locator('#service-top-strip')).toBeVisible();
    await page.goto('/setlist');
    await expect(page.locator('#service-back-strip')).toContainText('Back to service');
    await expect(page.locator('#service-top-strip')).toHaveCount(0);
});

// ---------------------------------------------------------------------------
// Two-level controls (#2305, plan phase W2b). NOT RUN in the sandbox it was
// written in (needs Playwright + Chromium). Run: npx playwright test setlist-service
// ---------------------------------------------------------------------------
test('in a service, Page Down scrolls first; the second press at the end moves on', async ({ page }) => {
    await page.addInitScript(() => {
        localStorage.setItem('ihymns_service_mode', JSON.stringify({
            v: 1, listId: 'x', name: 'Sunday', place: 0, active: true, startedAt: Date.now(), expiresAt: Date.now() + 3600000,
        }));
    });
    await openSongInSet(page, { ids: ['A-1', 'B-2'], place: 0 });
    await page.evaluate(() => { document.querySelector('.page-song').style.minHeight = '3000px'; });
    await page.keyboard.press('PageDown');
    await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
    await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
    await page.keyboard.press('PageDown');
    await expect(page.locator('#service-edge-prompt')).toContainText('press again');
    await expect(page).toHaveURL(/A-1/);
    await page.keyboard.press('PageDown');
    await expect(page).toHaveURL(/B-2/);
});

// ---------------------------------------------------------------------------
// Present carries on (#2305, plan phase W3). NOT RUN in the sandbox it was
// written in (needs Playwright + Chromium). Run: npx playwright test setlist-service
// ---------------------------------------------------------------------------
test('in a service, Present shows "Next song" after the last slide and re-opens on the next song', async ({ page }) => {
    await page.unroute('**/api?*page=song*');
    await page.route('**/api?*page=song*', async (route) => {
        const id = new URL(route.request().url()).searchParams.get('id') || 'X-0';
        await route.fulfill({
            status: 200, contentType: 'text/html',
            body: `<div class="page-song" data-song-id="${id}"><h1>Song ${id}</h1>
              <div class="lyric-component"><span class="lyric-label">Verse 1</span><div class="lyric-line">Words of ${id}</div></div></div>`,
        });
    });
    await page.addInitScript(() => {
        localStorage.setItem('ihymns_service_mode', JSON.stringify({
            v: 1, listId: 'x', name: 'Sunday', place: 0, active: true, startedAt: Date.now(), expiresAt: Date.now() + 3600000,
        }));
    });
    await openSongInSet(page, { ids: ['A-1', 'B-2'], place: 0 });
    await page.keyboard.press('p');
    await expect(page.locator('.presentation-overlay')).toBeVisible();
    await page.locator('.present-next').click();
    await expect(page.locator('.present-label')).toHaveText('Next song');
    await page.locator('.present-next').click();
    await expect(page).toHaveURL(/\/song\/B-2$/);
    await expect(page.locator('.presentation-overlay')).toBeVisible();
    await expect(page.locator('.present-lyrics')).toContainText('Words of B-2');
    /* B-2 is the last song: no title slide after its words. */
    await expect(page.locator('.present-next')).toBeDisabled();
});

// W4 — a plan's non-song step is a cue card in a running service (#2305).
// STATUS: written alongside the change; NOT RUN in the sandbox it was written in.
test('a cue card shows the step name, counts in "N of M" and moves on with Next', async ({ page }) => {
    await ensureVendorStubs(page);
    await page.route('**/api?page=song*', async (route) => {
        const id = new URL(route.request().url()).searchParams.get('id') || 'A-1';
        await route.fulfill({ status: 200, contentType: 'text/html', body: songFragment(id) });
    });
    await page.addInitScript(() => {
        sessionStorage.setItem('ihymns_playlist_context', JSON.stringify({
            songIds: ['A-1', 'cue:p', 'B-2'], titles: { 'A-1': 'Alpha', 'cue:p': 'Prayer', 'B-2': 'Bravo' },
            name: 'Sunday', source: 'own', sourceId: 'x', service: true, place: 0,
        }));
        localStorage.setItem('ihymns_service_mode', JSON.stringify({
            v: 1, listId: 'x', name: 'Sunday', place: 0, active: true, startedAt: Date.now(), expiresAt: Date.now() + 3600000,
        }));
    });
    await page.goto('/song/A-1');
    await page.locator('[data-playlist-cue="next"]').click();
    await expect(page.locator('#service-cue-card .service-cue-title')).toHaveText('Prayer');
    await expect(page.locator('.service-cue-count')).toContainText('Step 2 of 3');
    await page.locator('[data-cue-show]').click();
    await expect(page.locator('.present-lyrics')).toHaveText('Prayer');
    await page.keyboard.press('Escape');
    await page.locator('[data-cue-next]').click();
    await expect(page).toHaveURL(/\/song\/B-2$/);
    await expect(page.locator('#service-cue-card')).toHaveCount(0);
});
