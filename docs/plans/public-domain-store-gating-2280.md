# Plan: only confirmed public-domain songs for signed-out and unlicensed viewers (#2280)

**Date:** 2026-12-21 · **Status:** plan only, nothing built · **Decisions this carries out:** D-017, D-018 (`docs/decisions/017-store-apps-public-domain-only.md`, `018-public-domain-scope-and-rules.md`)
**Planned by:** Opus (Phase 2). **Built by:** Sonnet or Haiku, as each step says (section 7).

## 0. The rule in one paragraph

When the rule is in force for a request, a viewer who is **restricted** (not signed in, or signed in without a qualifying licence, which includes the Apple review account) sees only songs whose **lyrics** a person has **confirmed** are public domain (PD). For those songs:

| Lyrics confirmed PD | Music confirmed PD | What a restricted viewer gets |
|---|---|---|
| yes | yes | everything (words, chords, tune, sheet music, MIDI, MusicXML, audio, video) |
| yes | no | the words only. No chords, tune, sheet music, MIDI, MusicXML, audio or video |
| no | yes | nothing. The song does not exist for them (no title, no number, no search hit) |
| no | no | nothing |

An **unrestricted** viewer (signed in, holding a qualifying licence) gets exactly what they get today. A date-based suggestion (`includes/pd_suggest.php`, the `LyricsPdFromYear`/`MusicPdFromYear` columns) never counts as confirmed (D-018).

Restricted is the safe default. If anything needed to decide is missing or fails, the request is treated as restricted, and if the confirmation columns are missing the song list is empty. This is deliberately **fail-closed**, unlike the rest of content gating, which fails open (rule #28 C, `includes/content_gating.php` lines 47-55). The reason is the one `contentGating_userHasCcli()` already gives for licences (`content_gating.php` lines 155-159): a licensing gate must fail closed. Content gating can fail open because an admin's master switch is the real gate. The store path in section 2 does not wait for any admin switch, so it has no such backstop.

---

## 1. Every place song content leaves the server, and what each does

"Visibility" below means the song is filtered out in SQL, so it never appears at all. "Music strip" means the music fields are removed from a song that is visible. "Staff" means an admin or editor surface. Staff surfaces are left alone because curators must see what they curate. That follows from the owner's principles; it is not an owner decision.

**The two chokepoints.** Most reads already go through `SongData::_visible()` (`includes/SongData.php` lines 382-391, used about 30 times in that file). In public mode it already adds the "songbook not disabled" check. Adding the PD visibility check there covers every SongData read at once. Reads written as raw SQL outside SongData already make a visibility decision under the #1765 census (`songServableSql()`, `includes/songbook_visibility.php` line 276, enforced by `tests/php/test-songbook-visibility-guard.php`). They get a **separate** new predicate, not one folded into `songServableSql()`. Some `songServableSql()` callers are write or recount paths, such as SongCount recomputes and analytics. Folding the PD check in would let an unlicensed curator's request quietly write PD-only counts. That would be a silent, wrong write.

| # | Where | What leaves | Today | Under the rule |
|---|---|---|---|---|
| 1 | `api.php` `song_detail` / `song_data` (line 1352) | full song | `contentGatingApply()` line 1466, dormant | Visibility (`getSongById` goes through `_visible()`, SongData line ~4783), so a hidden song is a plain 404. Music strip runs in a new pre-pass at the top of `contentGatingApply()`, which runs even when content gating is off |
| 2 | `random` (line 1222) | one whole song | `contentGatingApply()` line 1281 | `getRandomSong` picks from visible songs only, then the music strip |
| 3 | `song_of_the_day` (line 1299), `includes/SongOfTheDay.php` (`pickId`, `previewSnippet`) | title and a lyric snippet | ungated | Pick only from lyrics-confirmed songs **for everyone** whenever the rule is on for the channel (one pick per day, one cache, safe). See the defaults in section 8 |
| 4 | `search` / `search_num` (lines 1075, 1199), `SongData::searchSongs` (line 3485), snippets at lines 4069-4148 | titles, numbers, lyric snippets, and the fact that a lyric query matched | ungated | Visibility in the SQL, so a copyrighted song cannot even be found by quoting its words. Snippets then come only from visible rows |
| 5 | `songs_index` (line 2127), `getSongsSlimIndex` | every title and number (the PWA keeps this offline) | ungated; ETag from a version signal | Visibility. The ETag must also include the viewer type (section 5) |
| 6 | `songs`, `songs_list` (lines 2067, 2101), `getSongsIndex` (line 2352) | titles, pages of songs | ungated (except the hidden compile flag, below) | Visibility |
| 7 | `bulk_songs` (line 2446), `songbook_export` (line 1551) | whole songbooks of songs | `accessApplySong()` per song (line 1646) | `getSongs($abbr)` visibility, then the music strip per song. `Cache-Control: public` (line 2555) becomes `private` whenever the rule is on |
| 8 | `bulk_audio` (line 2570) | audio URLs (legacy `/data/audio/<id>.mp3`) | `contentGatingMediaAllowed('audio')` line 2670 | Only songs whose music is confirmed PD |
| 9 | `song-media.php` (line 287) | media bytes (audio, MIDI, sheet music, MusicXML, video) by id | kind-only tier check | New per-song check before serving: lyrics confirmed AND music confirmed, otherwise 404. Uses the reserved `$songFacts` parameter of `accessMediaAllowed()` (`includes/access_resolver.php` lines 206-211) |
| 10 | `audio-media.php`, and the **static** `/data/audio/*.mp3` files served by Apache | MP3 bytes | the static files are reachable by anyone who guesses the URL; the seal in `.htaccess` lines 181-200 is still commented out | `audio-media.php` gets the same check as row 9. **The static path cannot be gated.** See risk R3 |
| 11 | `includes/pages/song.php` (the HTML song page), `includes/song_page_gating.php` | words, chords, media buttons, notes | `songPageGatingDecide()`, dormant | Visibility (the page asks `getSongById`). The music strip goes into `songPageGatingDecide()` so the page and the API agree (its golden test is updated in the same commit) |
| 12 | Page fragments in `api.php` `switch ($page)`: home, songbooks, songbook, search, tag, themes, musician, writer, work, tune, publisher, identifier, link, stats, setlist-shared (`includes/pages/*.php`) | titles, numbers, counts, first lines | shared-cache fragments (`$_cacheablePages`, line 743) | Visibility through SongData and the new raw predicate. Counts come only from visible songs. Songbooks with no visible songs are hidden, and their page is a 404. A tune page lists only songs whose music is confirmed. Caching: section 5 |
| 13 | `songbooks` action (line 819), `SongData::getSongbooks` (line 639) | book list with `songCount` (the saved `tblSongbooks.SongCount`) | ungated | For a restricted viewer: hide books with no visible song, and give a live count of visible songs instead of the saved number (section 4.5) |
| 14 | `stats` (line 875), `getStats` | totals | ungated | Totals of visible songs only |
| 15 | `song_links`, `related_songs`, `song_translations`, `songs_by_tag`, `popular_songs`, `tags`, `popular_tags`, `song_by_identifier`, `work`, `tune`, `credit_person`, `musician`, `publisher_detail` (lines 1793, 12416, 8292, 11973, 11178, 11903, 11941, 1677, 919/956, 1972, 898, 2009) | titles and ids of other songs | mostly through SongData or raw SQL with `songServableSql()` | Visibility. A whole-song translation is its own song with its own flags |
| 16 | `my_most_viewed`, `song_history` (lines 11326, 11257), `includes/my_most_viewed.php` | titles joined from `tblSongs` | ungated | Visibility on the join. The person's own stored history rows are not deleted (see row 18) |
| 17 | `setlist_get` / shared set lists (line 3107, `includes/SharedSetlist.php` `sharedSetlistResolveWire`, which stores `title` at line 567) | titles typed or saved into a set list | ungated | For a restricted viewer, a non-visible song becomes a neutral "Song not available" entry with no title or number (owner decision O5) |
| 18 | `user_setlists`, `favorites`, `user_markup_list`, `account_export` | the person's own saved data | own data | Left as is: it is their own data, and rule #54 requires the export to be complete. Opening any of those songs goes through rows 1 and 11 |
| 19 | Live Follow `live_follow_join` / `live_follow_poll` (lines 26396, 26562), Service Mode `service_join` / `service_poll` (lines 27084, 27248) | `currentSongId` plus `StateJson`, a free-form record the host writes | ungated | The follower fetches the song through row 1, so it is gated there. `StateJson` may carry titles: **NOT VERIFIED** (R6). When the current song is not visible to a restricted follower, the follower client shows "not available here" (O5) |
| 20 | `includes/live_activity_push.php` (title lookup at line 320) | the song title on the lock screens of follower devices | ungated | Leave `songTitle` out whenever the song is not lyrics-confirmed and the rule is on for the channel. One push can reach devices of both kinds, so the safe answer is the same for all of them |
| 21 | `og-image.php` (line 443) | share card with the title and about 4 lyric lines | entity gate only | Unfurlers are anonymous, so they are restricted. A non-visible song gives the generic branding card. Set-list cards use row 17's rule |
| 22 | `index.php` song route (lines 386-410), `<title>`, `og:*`, JSON-LD (line 1401) | title, description, structured data | through `getSongById` | Covered by the chokepoint: a non-visible song is a 404 with generic meta |
| 23 | `sitemap.xml.php` (lines 410, 539) | song URLs | the hidden compile flag `APP_CONFIG['features']['public_domain_only']` | Crawlers are anonymous: only visible songs are listed. Replace the hidden flag with the new core |
| 24 | `print_usage_context` (line 11695), `manage/print-pdf.php` | printed words and chords | session sign-in only | Same visibility and music strip. Print is a song emitter even though it sits under `/manage` |
| 25 | `manage/service-projection.php` | projected words | org admin | Same core. Projection is a public display, not curation |
| 26 | `admin_export` (json/csv/xml/opensong/videopsalm), `missing_songs` (line 2415, editors only), `/manage/*`, `manage/editor/api.php` and `api2.php`, `ccli_report` | everything | staff or org-licence reporting | **Staff, left alone.** But these must use an unrestricted reader. `missing_songs` uses the shared public `$songData` (`api.php` line 711), so an unlicensed editor would get non-PD numbers reported as "missing". Each staff site moves to `SongData::forAdmin()`, or carries a `@pd-scope-exempt:` marker the guard checks |
| 27 | Webhooks (`includes/webhook_events.php` `song.created`/`song.updated`), CueRCode QR, e-mail notices | ids or titles sent to systems an admin set up | admin-configured | Left alone: server-to-server, set up by an admin, not a viewer. Recorded as an exempt marker |
| 28 | Third-party API keys (`apiKeyFromRequest`, `content:gated` bypass, `access_context.php` lines 112-131) | anything | `content:gated` bypasses gating | A key with no user counts as signed out. A vetted `content:gated` key counts as licensed (section 8 defaults) |

**The existing hidden flag.** `config.php` line 493 (`'public_domain_only' => false, /* HIDDEN */`) is read in only three places: `SongData` lines 2371 and 2603, and the sitemap. It was never applied to search, the slim index, song detail or media, which shows why a hidden switch is not a safe way to do this. It is retired in favour of the new core.

---

## 2. How "this is a store build" reaches the server, without being a switch that gives more

**Two inputs, and either one turns the rule on. Neither can ever turn it off.**

1. **A per-channel site setting**, `pd_scope_channels` (alpha / beta / production), using exactly the rule #50 shape: one `tblAppSettings` row read through `ihymns_environment()` and `ihymns_parse_channels_csv()` (`includes/environment.php` lines 20, 81), an admin card on `/manage/configuration`, `'none'` as the "nothing ticked" marker, and `web_only:configuration-secrets` in the API-coverage guard. When a channel is ticked, **every** request on that docroot follows the rule: web, PWA, the apps and any API client, decided only by who is signed in. This is how D-018's "the same rule for the web/PWA and the API" is met. The code default is `'none'`, so nothing changes on the web until the owner ticks a channel (O2).
2. **A request header from store builds:** `X-iHymns-Content-Scope: public-domain`. The Apple release script stamps an Info.plist key (`IHContentScope = public-domain`) next to the existing `IHAPIChannel` (`appApple/Packages/iHymnsKit/Sources/IHAPI/APIEnvironment.swift` lines 54-68), and `APIClient.swift` sends the header next to `X-API-Version` (line 218). The Android store flavours do the same. The server accepts only that exact value; any other value, or no header, adds nothing.

**Why this is not a switch a user can flip to get more.** The header can only narrow what is shown. Leaving it out gives exactly what that channel's web site gives to anyone with a browser. Once the channel is ticked, leaving it out gives the same restricted view. So nobody gains anything by removing it, and it is a statement of compliance, not access control. Who sees more is decided only by sign-in plus licence (section 3), on the web and in the apps alike.

**Why the App Review cannot read this as different content for reviewers.** No code anywhere asks "is this the reviewer?". The review account is an ordinary account with no licence (section 3), so in a store build it sees exactly what every signed-out person and every unlicensed account sees, on any device. D-018 rules out a reviewer-only mode, and this design has none.

**The web and PWA never send or read the header.** They follow the rule only through the channel setting, by who is signed in.

**Clients are told what they got.** `app_status` and `auth_me` gain `contentScope: "public-domain" | "licensed"`, and every song-bearing response carries the response header `X-iHymns-Content-Scope`. Clients use this to empty their caches when it changes (section 5). Clients branch on that field, never on any wording (rule #35).

---

## 3. Who counts as licensed, and how the Apple review account is represented

**This is the decision that blocks the build (O1).** "Today's behaviour" is ambiguous in a way that matters:

- New accounts default to the `free` tier (`appWeb/.sql/schema.sql` line 947), and the `free` tier grants **CanViewCopyrighted = 1** (seed at line 2198, and the fallback matrix in `includes/ccli_validator.php` `checkTierAccess()`). So if "licensed" means "my tier allows copyrighted songs", **anyone who signs up for a free account**, including the review account, sees copyrighted lyrics in the store apps. That would defeat D-017.
- The licence registry already says something different: `ihymns_basic` is "Free iHymns plan licence: public-domain songs only" (`schema.sql` line ~5621). The tier and the licence disagree today (listed as a finding).

**Recommended (O1 option B):** "qualifying licence" means the person holds, through `getUserEffectiveLicenceTypes()` (`includes/licences.php` line 480: personal plus their organisation chain, unexpired), at least one licence type whose coverage includes `lyrics_display` (`licenceCovers()`, `includes/licence_registry.php` line 239; kinds at lines 56-62). On the seed data that is `ccli`, and any `custom` licence a curator marks as covering lyric display. Such a person is unrestricted: the rule does nothing for them, and the existing gating (dormant today) decides the rest, so D-018's "exactly as the existing setup already decides" holds. Coverage, not tier, is used because showing a copyrighted text needs a legal licence, and the tier says nothing about that.

**The Apple review account needs no special representation.** It is a normal password account (D-015) with no licence and in no licensed organisation, so option B makes it restricted automatically. This is the strongest guarantee against a "hidden reviewer mode": nothing in the code knows it exists. No hard-coded user id, and no special tier. A tier could not force it down anyway, because `resolveEffectiveTier()` takes the **highest** of the personal and organisation tiers (`ccli_validator.php` line 163). For safety:

- a pre-submission checklist line in `appApple/dev-docs/app-store/review-notes.md`: "the review account holds no licence and belongs to no organisation";
- a read-only admin check (reusing the gating-wizard simulation, `includes/gating_wizard.php`) showing "this account would see: public-domain only".

If the owner chooses option A instead (the tier decides), the review account must be set to the `public` tier and kept out of every organisation, and every free sign-up in a store app sees copyrighted songs.

---

## 4. Data work

**4.1 The existing flag is not enough.** `tblSongs.LyricsPublicDomain` / `MusicPublicDomain` (`schema.sql` lines 297-298) are set by:

- the curator checkbox (`manage/editor/save_song_core.php` lines 270, 622; `api2.php` line 760);
- revision restore (`manage/editor/api.php` line 1486);
- every importer, copied straight from the file (`includes/song_importers.php` lines 568, 9083);
- the original seed, which set both flags automatically whenever the copyright text contained "public domain" or "PD" (`tools/parse-songs.js` lines 754-788).

Nothing records **who** set the flag, so "a person confirmed" (D-018) cannot be told apart from "an import or a text match set it". A curator who re-saves a song that already had the box ticked has not confirmed anything either.

**4.2 New columns (one migration, designed once: rules #19 and #20).** `appWeb/.sql/migrate-pd-confirmation.php` adds to `tblSongs`:

- `LyricsPdConfirmedAt DATETIME NULL`, `LyricsPdConfirmedBy INT NULL` (FK to `tblUsers`, `ON DELETE SET NULL`)
- `MusicPdConfirmedAt DATETIME NULL`, `MusicPdConfirmedBy INT NULL` (FK, same)
- an index `idx_Songs_PdServe (LyricsPublicDomain, LyricsPdConfirmedAt)` for the visibility check

A song counts as lyrics-confirmed when `LyricsPublicDomain = 1 AND LyricsPdConfirmedAt IS NOT NULL`, and the same pattern applies to music. There is no ENUM. The DDL must be identical in `schema.sql`, with one `migration-registry.php` entry and a real probe (all four columns present), and an `@migration-adds` tag per column. Shared includes are found through `IHYMNS_INCLUDES_DIR` (rule #41). Datetime columns, not a status word: the only states are "confirmed by this person at this time" and "not confirmed". A second vocabulary would be a hand-set field the act of confirming already answers (rule #44).

**4.3 How curators confirm.** One write core, `includes/pd_confirm.php` (`pdConfirmApplyOnFlagWrite()`, `pdConfirmSongs()`, `pdUnconfirm()`), that every funnel calls (rule #22):

- **Editor2 metadata tab** (`manage/editor/v2/metadata-tab.js`): next to each PD checkbox, a status line: "Confirmed by X on date", or "Not confirmed" with a **Confirm** button. Ticking the box (0 to 1) by someone with the new entitlement `confirm_public_domain` stamps the person and the time. Unticking clears them. Saving with the box already ticked changes nothing. No new form field: the tick itself is the confirmation (rule #44).
- **A review page** `/manage/public-domain-review`, with the API twin `admin_pd_confirm` (rule #48, documented in `api-docs.yaml`). It lists flagged-but-unconfirmed songs with the evidence: copyright text, the `pd_suggest` year and its basis, first-published year and credit death dates. Curators can confirm one song at a time, or a whole songbook after a typed confirmation (O4). Each song is stamped and activity-logged.
- **Importers never stamp.** **Revision restore** keeps the stamp only if the flag value does not change. **Merge** keeps the surviving row's stamp.
- A guard derives every write to `LyricsPublicDomain`/`MusicPublicDomain` from the tree and requires each to call the core.

**4.4 Backfill and its risks.** **No automatic backfill** (recommended). Revision history cannot show a real confirmation (4.1), and the seed flags came from a text match. The consequence: **the store apps show no songs until curators confirm some.** The review page sorted by evidence is how that gets done. Needed before submission: enough confirmed songs for review and screenshots (#2275, #2276). How many songs carry the flag today is **NOT RUN**, because the database was not queried. A read-only query for the owner: ``SELECT COUNT(*) FROM `tblSongs` WHERE `LyricsPublicDomain` = 1``.

**4.5 Songbooks with no confirmed songs.** For a restricted viewer they are hidden from lists, the home tiles and search filters, and their page is a 404. The count shown is a live count of visible songs (`COUNT` grouped by `SongbookAbbr`, served by the new index), **not** a new saved column. A saved PD count would need every flag write to call `songbookRecomputeSongCount()` (`includes/songbook_count.php` line 144), which is a new way for the number to drift. The live count can be measured later and made a saved column only if it proves slow. `tblSongbooks.IsPublicDomain` stays informational only (`schema.sql` line 187).

---

## 5. Caching: a restricted answer must never reach an unrestricted viewer, or the reverse

There are only **two kinds of answer**, restricted and licensed. That is the cache dimension, never the individual person (rule #6).

1. **Server, shared-cache fragments** (`api.php` lines 743-845). Fragments compute the viewer type with `pdScopeForRequest()`. That is free for a signed-out visitor and one licence read for a signed-in one. Restricted answers keep today's caching. **Licensed answers** get `Cache-Control: private` and a type marker in the ETag. The ETag is already a hash of the body (line 1040), so a 304 can never cross types. The existing `Vary: Cookie, Authorization` (line 1043) gains `X-iHymns-Content-Scope`. The precedent is the gated `page=song` (lines 764-783).
2. **ETags not computed from the body**: `songs_index` (`includes/songs_index_etag.php`, lines 2140-2165) and any other signal-based ETag **must add the viewer type to their inputs**. Otherwise a device that cached the full index while signed in would get a 304 for it after signing out.
3. **`Cache-Control: public` responses** that carry songs (`songbook_export`/`bulk_songs` line 2555, and any other found by the guard) become `private` whenever the rule is on for the request. Whether a CDN or other shared cache sits in front of the sites is **NOT VERIFIED** (R4). `private` is correct either way.
4. **PWA service worker** (`service-worker.js.php`; `swResponseCacheable()` at line 376, precache of `songs_index`/home/songbooks at lines 902 and 1061, the saved and recent caches). Each stored response keeps its `X-iHymns-Content-Scope`. When `contentScope` changes (sign-in, sign-out, licence lost, read from `app_status`/`auth_me`), the SW **deletes every song-bearing entry whose type differs**: index, pages, recent, saved and media. Sign-out does this through `clearPersonalDataAtSignOut()` (`js/modules/account-data-owner.js` line 204; rule #54), with the licensed caches added to the sign-out clearing list. A restricted entry shown to a licensed user only shows too little, and the next network fetch replaces it.
5. **Native apps** (D-017: the apps must not cache anything else). The Apple `IHPersistence` stores (`OfflineStore+SavedSongs`, `CachedSongDetail`, `CachedSongSummary`, `CachedMediaFile`, set lists and favourites), `RecentlyViewedStore`, the Spotlight index (`IHAppSupport/SpotlightIndexer.swift`), Handoff, and the Now Singing live activity are all **emptied of licensed content when `contentScope` changes or on sign-out**, and Spotlight is rebuilt only from what was served. Android does the same. Because the server never sends a restricted viewer anything else, the apps only ever hold licensed content after a licensed sign-in.

---

## 6. Tests that prove a copyrighted song is never returned

All are built from the tree, never from a typed list, and each is mutation-proven: break it, watch it fail, restore it (rule #34). Each test file keeps a mutation log, as `test-songbook-visibility-guard.php` does.

| Test | What it proves | How it can fail (mutations to run) |
|---|---|---|
| `tests/php/test-pd-scope-guard.php` (static) | Every code unit reading `FROM/JOIN tblSongs` either calls `songAudienceSql(` or SongData's `_visible(` (public mode), or carries `@pd-scope-exempt: <reason>`. It reuses `tests/php/lib/php_source_units.php` and the same detector as the #1694 and #1765 guards, with a minimum-count floor | Remove the predicate from `_visible()`. Remove one exempt marker. Add an unmarked `SELECT … FROM tblSongs` in a scratch file. Break the walker (the floor fails) |
| `tests/php/test-pd-scope-endpoints.php` (real database, `IHYMNS_TEST_DSN`, in the lint job with MariaDB, `.github/workflows/test.yml` line 306) | Seeds five sentinel songs: both confirmed, lyrics-only confirmed, music-only confirmed, copyrighted, and flagged-but-unconfirmed. A songbook holds only the copyrighted song. Every `?action=` and `?page=` is derived with `tests/php/lib/dispatch_parser.php`, minus exempt markers, with a floor. Each is called as: signed out with the channel ticked; signed out with the store header (channel not ticked); unlicensed Bearer; a review-shaped account (free tier, no licence); a CCLI-licensed organisation member; a presence token. Checks that no restricted body contains a hidden song's title, number, lyric or id, or a lyrics-only song's chord, media id or audio URL. Checks that the licensed bodies are **byte-identical** to the rule-off baseline (proving "today's behaviour") | Drop the music strip. Ignore the header. Treat free tier as licensed. Remove the songbook-hiding check. Skip a new endpoint (it fails until classified) |
| `tests/php/test-pd-scope-media.php` | `song-media.php`, `audio-media.php` and `bulk_audio` refuse media of non-confirmed music for a restricted viewer | Remove the per-song check |
| `tests/php/test-pd-scope-cache.php` | Licensed answers are never `public`. The songs_index ETag differs by type. `Vary` includes the header | Remove the type from `songsIndexEtag()` |
| `tests/php/test-pd-confirm-core.php` (real database) | Ticking stamps a confirmation, unticking clears it, re-saving changes nothing, importers never stamp, restore and merge rules hold. Every flag-write site found in the tree calls the core | Write the flag directly in one funnel |
| `tests/php/test-gating-noop.php` / `test-gating-equivalence.php` (extended) | With the rule off for the request, everything is byte-identical (the rule #28 A contract still holds) | Make the pre-pass run unconditionally |
| `tests/test-sw-content-scope.js`, extending `tests/test-sign-out-clearing.js` | The SW deletes cache entries of the other type when the type changes. Sign-out clears licensed caches | Skip the deletion |
| `tests/test-apple-content-scope.js` (Swift source guard via `tests/lib/swift-source.js`; real behaviour in `swift test` on macOS CI) | Release builds send the header on every request. Every offline store and the Spotlight indexer are emptied when the type changes | Remove the header line. Remove one store from the purge |

---

## 7. Build steps, in order

Data comes first, so curators can start confirming while the rest is built. Retry limit: 2 attempts per step, then stop and report. Every step ends with commit and push to the working branch, and the issue updated.

| # | Step | Model | Size |
|---|---|---|---|
| 1 | Gather: list exactly which song-payload keys are "music" (chords inside `components`, the `tune` block, `media` kinds, `arrangements`, `hasAudio`/`hasSheetMusic`, MusicXML) and every song-reading `?action=`/`?page=`, using `dispatch_parser.php`. Facts only | Haiku | S |
| 2 | Migration `migrate-pd-confirmation.php` plus `schema.sql`, registry entry and probe (4.2) | Sonnet | S |
| 3 | `includes/pd_confirm.php`, the `confirm_public_domain` entitlement, wired into every flag-write funnel; `test-pd-confirm-core.php` | Sonnet | M |
| 4 | Curator UI: Editor2 status and Confirm button; `/manage/public-domain-review` plus `admin_pd_confirm` (api-docs, API-coverage mapping, activity log) | Sonnet | M |
| 5 | `includes/pd_scope.php`: channel setting and admin card (rule #50 shape), header read, viewer type (O1 option B, presence and `content:gated` per section 8), `songAudienceSql()` (fails closed), `pdScopeApplySong()` music strip; viewer struct gains the type (update the `ACCESS_VIEWER_KEYS` test) | Sonnet | L |
| 6 | Wire the chokepoints: `SongData::_visible()` public mode plus book list and counts; every raw public SQL site the guard reports; the pre-pass in `contentGatingApply()`/`contentGatingMediaAllowed()`; `songPageGatingDecide()`; media endpoints; bulk endpoints; OG image, `index.php` meta, sitemap (retire the hidden flag); live-activity title; set-list and live placeholders; staff sites moved to `forAdmin()` or marked | Sonnet | L |
| 7 | Caching (section 5 parts 1-4): ETags, `private`, `Vary`, the response header, `contentScope` in `app_status`/`auth_me`, SW deletion and sign-out clearing | Sonnet | M |
| 8 | Guards from section 6 (server and JS), with mutation logs | Sonnet | L |
| 9 | Apple: stamp `IHContentScope` in the release script (Haiku, S); `APIClient` header; read `contentScope`; empty offline stores, Spotlight, recents and Handoff on change and on sign-out; Swift source guard (Sonnet, M) | Haiku + Sonnet | M |
| 10 | Android: the same for the store flavours | Sonnet | M |
| 11 | Docs: `api-docs.yaml` (header and field), help and privacy copy, `WHATS-NEW.md` bullet, wiki, `DEV_NOTES.md`, a new project rule entry in `.claude/CLAUDE.md`, review-notes checklist line | Haiku | S |
| 12 | Cross-tool review by Codex at High effort against every applicable standard (A6), up to 3 rounds | (Codex) | M |
| 13 | Owner: confirm songs; create the review account with no licence; tick channels (O2) | owner | |

---

## 8. Risks, what could not be checked, and owner decisions

**Settled from the owner's principles (not asked; can be changed in one line):**

- Fail closed on this rule (section 0).
- Staff and admin surfaces are left alone (section 1, row 26).
- Webhooks and admin-set integrations are left alone (row 27).
- Song of the Day picks from lyrics-confirmed songs for everyone while the rule is on (row 3).
- A vetted `content:gated` API key counts as licensed; a key with no user counts as signed out (row 28).
- For a lyrics-only song, the **tune name and link are hidden** along with the music, because D-018 lists "tune" under music.
- Per-line translations and annotations (`tblLyricLineTranslations`/`tblLyricLineAnnotations`) are **dropped** for restricted viewers, because they have no confirmation of their own and a modern translation can carry its own copyright.
- Every Apple Release build sends the header, including the notarised Mac DMG (one build path; D-015).
- A directly requested hidden song returns the same 404 as a missing one, with the machine word `reason: "not_available"` (rule #35).

**Risks:**

- **R1.** No songs show in the store apps until curators confirm them (4.4). That blocks store submission, but it is the correct result.
- **R2.** Ticking `production` removes every copyrighted song from signed-out web visitors: search results, shared links, bookmarks, the sitemap, and so search-engine traffic. That is what D-018 asks for. It is flagged so the switch-on is deliberate (O2).
- **R3.** Legacy MP3s at `/data/audio/<SongId>.mp3` are served by Apache with no check (`.htaccess` lines 171-200, seal commented out). The apps will never be given such a URL, but anyone can still fetch copyrighted audio by guessing it. This was already true before this plan. Closing it needs the #1358 seal per environment. Suggested tracker issue.
- **R4.** A CDN or other shared cache in front of the sites: NOT VERIFIED. Everything licensed is marked `private`, so this only matters for misconfigured intermediaries.
- **R5.** A recording of a public-domain tune can itself be copyrighted. `tblSongMedia` has no rights column (checked in `schema.sql`). D-018 is followed literally: both confirmed means audio is shown. Suggested tracker issue: per-media rights.
- **R6.** Live Follow `StateJson` is free-form data the host writes and may contain titles: NOT VERIFIED. Step 1 must check `js/modules/live-follow.js` and `live-host-console.js`, and scrub titles for restricted followers if present.
- **R7.** App Store risk: licensed users see more than the review account. D-018 decided this and it is not reopened. Note that Apple asks for full reviewer access (Guideline 2.1) and frowns on undisclosed features (2.3.1); store text must stay within D-018 (#2276).
- **R8.** There is no `rc` channel in `ihymns_environment()` (`includes/environment.php` lines 20-40), and `rc.ihymns.app` is not set up (D-015). An rc docroot would currently read as `production`.
- **R9.** Editing the lyrics of a confirmed song keeps the confirmation. An editor could replace PD words with copyrighted ones. It is logged in the activity log; a re-check prompt is a possible follow-up issue.
- **R10.** Unlicensed curators browsing the **public** site see the restricted view. That is intended, but may surprise them.

**Not checked:** database counts; CDN presence; whether the SW's Cache API honours `Vary`; `StateJson` contents; whether any account holds `ihymns_pro` today (under option B a paying Pro member without a lyric licence would be restricted); every Apple and Android runtime behaviour (Swift could not be built here). No SQL was run and nothing was built.

**Owner decisions needed:**

| # | Decision | Options and what each does to people | Recommendation and why | Blocks |
|---|---|---|---|---|
| O1 | Who counts as "licensed" | **A.** The tier says so: every free account sees copyrighted songs, including in store apps, and the review account must be manually set to the public tier. **B.** Holding a licence that covers showing lyrics (CCLI, or a custom licence marked that way): free accounts and the review account see PD only; an iHymns Pro member without such a licence also sees PD only. **C.** A, but change the free tier's "copyrighted" setting to off: a live data change that affects every existing account | **B.** It is the legal question (does someone hold rights to show these words?), it needs no special handling for the reviewer, and it matches the `ihymns_basic` description. Reply "A, B or C" | Step 5 |
| O2 | When the web follows the rule | Tick alpha now and beta/production later, or all at once, or leave the web off until later (the stores still work through the header) | Tick **alpha** once built; tick **beta and production** after curators have confirmed a useful set, because R2 hits signed-out visitors and search traffic. Reply with the order | Nothing (deploy-time) |
| O3 | Does a Service Mode congregant (signed out, but in a live service of a CCLI-licensed church) count as licensed? | **Yes:** they see the songs the church is licensed for, as rule #26 and #1324 already allow. **No:** congregants in store apps see PD only, even in their own church | **Yes.** It is the licensing basis the owner already accepted, and it is "the existing setup". A reviewer cannot reach it without a real church's live code | Step 5 |
| O4 | Can a curator confirm a whole songbook at once? | **Yes,** after a typed confirmation, with each song stamped and logged. **No:** one song at a time (thousands of clicks) | **Yes.** It is still a person's decision, logged per song, and per-song review of large PD hymnals is unrealistic | Step 4 |
| O5 | What a restricted viewer sees for a hidden song inside a set list or live session | A neutral "Song not available" entry (no title or number), or silently leave it out | **Neutral entry.** Leaving it out makes a follower's screen look stuck or broken mid-service. It names nothing | Step 6 |

**Found along the way (not fixed):**

- The `free` tier grants copyrighted lyrics while `ihymns_basic`, which gives that tier, says "public-domain songs only" (`schema.sql` lines 947, 2198, ~5621).
- The hidden `public_domain_only` compile flag covers only 3 of the many read paths (section 1).
- The original seed set both PD flags from a copyright text match (`tools/parse-songs.js` lines 754-788).
