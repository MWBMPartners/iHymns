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

test('at the end of the set, Next does nothing (it does not fall into the songbook)', async ({ page }) => {
    await openSongInSet(page, { ids: ['CP-1', 'CP-2'], place: 1 });
    await page.keyboard.press('ArrowRight');
    await page.waitForTimeout(400);
    await expect(page).toHaveURL(/\/song\/CP-2$/);
});

test('a song that is not in the set uses the songbook neighbour', async ({ page }) => {
    await page.addInitScript(([key, ctx]) => sessionStorage.setItem(key, JSON.stringify(ctx)),
        [CTX_KEY, { songIds: ['CP-1', 'CP-2'], titles: {}, name: 'Sunday', source: 'own', sourceId: 'x' }]);
    await page.goto('/song/ZZ-5');
    await expect(page.locator('#setlist-song-nav')).toHaveCount(0);
    await page.keyboard.press('ArrowRight');
    await expect(page).toHaveURL(/\/song\/SB-NEXT-OF-ZZ-5$/);
});
