# iHymns

> **A multiplatform Christian lyrics application for worship enhancement**

[![Version: 1.3.0 Alpha](https://img.shields.io/badge/Version-1.3.0%20Alpha-orange.svg)](#environments)
[![License: Proprietary](https://img.shields.io/badge/License-Proprietary-red.svg)](LICENSING.md)
[![Security Policy](https://img.shields.io/badge/Security-Policy-brightgreen.svg)](SECURITY.md)
[![Platform: Web](https://img.shields.io/badge/Platform-Web%20PWA-blue.svg)](#platforms)
[![Platform: Apple](https://img.shields.io/badge/Platform-iOS%20%7C%20iPadOS%20%7C%20macOS%20%7C%20tvOS%20%7C%20watchOS%20%7C%20visionOS-black.svg)](#platforms)
[![Platform: Android](https://img.shields.io/badge/Platform-Android-green.svg)](#platforms)

---

## About

**iHymns** provides searchable hymn and worship-song lyrics from a curated library of hymnals, designed to enhance Christian worship across all devices. Browse, search, and save your favourite hymns — online or offline — in any of the ~20 languages currently catalogued.

**Website**: [www.iHymns.app](https://www.iHymns.app) (**Alpha**: [dev.iHymns.app](https://dev.iHymns.app) · **Beta**: [beta.iHymns.app](https://beta.iHymns.app) · **Release Candidate (RC)**: [rc.iHymns.app](https://rc.iHymns.app))

---

## Platforms

| Platform | Technology | Status |
| --- | --- | --- |
| Web PWA | HTML5, CSS3, Bootstrap 5.3, vanilla JS, PHP 8.4 / 8.5 (8.6 prepared), MySQL 5.7+ / MariaDB 10.3+ (the activity-log clean-up job alone needs MySQL 8+ / MariaDB 10.5+) | **Alpha** (v1.3.0) |
| Apple Universal (iOS / iPadOS / macOS / tvOS / watchOS / visionOS) | Swift 6.3, SwiftUI, one SwiftPM package (`iHymnsKit`) shared across four thin app shells | Phase 1 + Phase 2 code-complete (iHymnsKit SwiftPM package; watch relay, tvOS projector, Live Activities, App Intents); consolidated and CI-compiled but unreleased; device matrices and APNs provisioning owner-gated |
| Android / Fire OS | Kotlin, Jetpack Compose | Scaffold / in progress |

The Apple app is a single Universal purchase (bundle `app.ihymns`) spanning every Apple platform, with native-only extras — Sign in with Apple, an offline-first cache, Universal Links, Home Screen widgets — layered on top of web-app feature parity. It is in active development and not yet published to the App Store or TestFlight; see the [Native Apps](wiki/Native-Apps-(Apple-&-Android).md) wiki page for current status.

---

## Features

### Song browsing & search

- **Full-text search** — title, lyrics, songbook, song number, writer, composer (Fuse.js client-side + MySQL FULLTEXT). Multi-language with primary-subtag filtering.
- **Accent- & apostrophe-folded search** (#1039) — song / songwriter / tune / place search folds accents and smart apostrophes to base characters, so "Café" matches "cafe" and "don't" matches "dont"; works online and in the offline cache.
- **Scripture search** — `Ps 23`, `1 Cor 13`, `Rev 21` etc. via abbreviation expansion + curated tags (#397).
- **Alternative titles** (#832) — songs and songbooks carry "also known as …" entries that surface in search and the public page (search for *Faith's Review and Expectation* finds *Amazing Grace*).
- **Songbook browser** — alphabetical index, language filter, downloadable per book.
- **Live search suggestions** (#1936) — the `/search` box shows a quick-jump dropdown of up to 8 matching song titles as you type; pick one to go straight to that song, or arrow down into the full results list below (#1903). Reuses the existing search read at a low limit with a shared ARIA-combobox helper — no new endpoint.
- **Number search** — numeric keypad with physical keyboard support; configurable live search.
- **Default songbook** — pre-selects in number search, keyboard quick-jump, and shuffle.
- **Formatted lyrics** — verse, chorus, refrain, bridge with optional numbering and chorus highlighting.
- **Who sings each line** (#2073) — where a hymn marks parts for different groups ("the women sing these two lines, then the men, then everyone"), that is recorded as real information about who sings, not as words of the song. A small label sits above each group's lines, a phrase echoed back by another group is shown as an echo, and a song sung in a round gets an extra Presentation-mode slide showing the staggered order each voice comes in. Screen readers announce the grouping properly; the label never leaks into the projected words. Imports from OpenLyrics and similar formats keep these markings instead of dropping them, and a curator review queue at `/manage/vocal-parts-review` turns markings already sitting in old lyric text into real assignments.
- **Multi-language medleys** (#858) — per-component language overrides apply correct screen-reader pronunciation, browser hyphenation, and JSON-LD `inLanguage` indexing.
- **Multi-level list sorting** (#1786) — a **Sort ▾** control on every catalogue list (songbooks, a songbook's songs, favourites, search results, theme / musician / tune / publisher / work / identifier pages) builds up to 3 sort levels; remembered per surface on the device and synced to the account when signed in.

### Worship tools

- **Favourites** — save songs with custom tags for quick access.
- **Setlists** — create, arrange, and share worship setlists with custom component arrangements. **Playback mode** (#1533) — tap any song in an own or shared setlist to arm a floating prev/next nav bar with keyboard navigation, working identically for shared lists.
- **Setlist scheduling & collaboration** — schedule setlists for a date / time with an "Up next" overview; invite collaborators by email with enforced view / edit permissions, who are notified and see the setlist under "Shared with me" (#398, #1638).
- **Set-list share-by-link** (#1790 / #1791) — a playlist-first read-only **view link** (no account) and a revocable **edit link** whose per-link audience (anyone with the link / signed-in only) an organisation can clamp; the server re-resolves the audience on every write.
- **Presentation mode** — fullscreen lyrics display with configurable auto-scroll.
- **Practice / memorisation mode** — Full / Dimmed / Hidden cycle with tap-to-reveal (#402).
- **Shuffle** — random song from any songbook; highlights your default.
- **Translation linking** — songs linked to equivalent translations in other languages.
- **Song media** (#853) — curators upload audio (MP3 / M4A / OGG / WAV / FLAC / ALAC), sheet music (PDF), MIDI, and MusicXML via the Song Editor; served behind a gated `/song-media/<id>` route with HTTP Range support for audio scrubbing.
- **Transpose** — shift song key up / down (persisted per song); where a curator has recorded a song's original key, tempo and time signature (#298), the song page shows it and Transpose names the key you've transposed *into*.
- **Setlist templates & service plans** (#301) — save a setlist's running order as a reusable template and apply it to start a new setlist with labelled rows (song and non-song) ready to fill in; templates are owner-editable only.
- **Export & Present** (#1565–#1570) — the Export ▾ menu on every song and songbook page downloads the song in 8 worship-software formats (OpenSong, OpenLyrics / OpenLP, ProPresenter 6, ProPresenter 7+, VideoPsalm, FreeShow, Proclaim, ChordPro); Present opens a full-screen one-stanza view.
- **ProPresenter 7+ import/export, both directions** (epic #1968) — the Song Editor imports a genuine ProPresenter `.pro` file, a `.probundle` (one or more presentations plus media), or a `.proplaylist` service order (arriving as a ready-made set list); export back to `.probundle` round-trips chords (positioned custom-attributes, not inline brackets) and, where the song has a public background video or image, embeds that media so the file plays on the receiving machine without anything missing. Every decoder/encoder is cross-validated against real, independently-produced ProPresenter files, not just its own round-trip.
- **Print templates & PDF** (#1767) — print a song or set list through a curator-designed template; signed-in users also get **Download PDF** (server-rendered — a whole set list becomes one file) and, where the org holds a CCLI licence, a copies-count prompt logged to the CCLI report with an enforced footer notice.
- **Organisation logos** (#1830, extended #1840) — a church uploads its logo (SVG or PNG, in any of ten brand-guide shapes — primary, combined, wide, stacked, symbol-only, name-only, alternative, single-colour, light-on-dark, app icon), optionally with light/dark theme-paired versions of each, from **Manage → Organisations**; a print template's **Logo** block prints the best available shape automatically or a specific one a curator chooses. The branding now also shows up in the app header (signed-in members), as a corner-bug on the Service-Projection screen (operator-toggleable), and — with a new per-org **brand colour** — as a coloured band on a shared set-list's social-preview picture. SVG uploads pass through a dedicated hardened sanitiser before storage.
- **Go Live** (#1268 / #1798) — any signed-in user taps **Go Live** on a song and shares a six-character code; others follow along on their own devices, no account needed. A host declares a session length (30 min / 1 h / 2 h / until ended) and can **Extend** it live; an org admin can extend a member's session on their behalf. Distinct from church service (below), which is venue / organisation-based.
- **Church service** (#1323 / #1335) — congregants join a live service via a venue-displayed rotating code and follow songs in sync (org venues + recurring schedules, anonymous presence tokens, two broadcaster UIs at `/manage/service-projection` and `/manage/service-lead`). Ships dormant behind `content_gating_enabled` with a CCLI-licence content gate.

### Catalogue

- **Compilers / editors** (#831) — songbooks credit the people who compiled / edited them, linking to the Credit-People registry.
- **External links** (#833) — MusicBrainz-style typed links registry across songs / songbooks / credit-people: Hymnary.org, IMSLP, Wikipedia, Wikidata, Internet Archive, MusicBrainz, VIAF, YouTube, Spotify, etc. Curator-driven categorisation; surfaces as JSON-LD `sameAs` for SEO.
- **External-link patterns** (#845) — curator-editable URL → link-type registry replaces hard-coded JS rules; new providers are a row insert.
- **Works** (#840) — composition grouping links the same hymn across translations, arrangements, and songbooks (mirrors MusicBrainz Work ↔ Recording).
- **Medley composition + custom section names** (#1860 / #1907) — a Work can be defined as an ordered list of constituent Works, so a medley shows a read-only "Medley of: A, B, C" line on the song page and `/work/<slug>`, with each song section optionally pointing at the Work it excerpts; and a curator can give any section a custom display name (e.g. "Kyrie", or one-click its language name) instead of the automatic "Verse 1 / Chorus" — display-only, so the section type still drives chorus highlighting and every export format.
- **IETF BCP 47** (#681 → #738) — all language tags through the IANA registry + CLDR native-name overlay; an in-app picker composes language / script / region / variant.
- **Parent songbooks** (#782) — express series and family relationships between songbooks ("Mission Praise" → "MP Combined" → "MP Combined Music Edition").
- **Official / unofficial songbooks + Collections** (#1223) — official and unofficial songbooks surface together as one "Songbooks" family (presentation only); unofficial books carry the shared "Unofficial" badge. Curated cross-songbook groupings are user-labelled **Collections** (internally `tblCatalogues`); managed at `/manage/catalogues`.
- **Publishers registry** (#93, epic #1765) — the songbook publisher promoted from free text to a first-class registry of persons and companies (`tblPublishers`, with imprint grouping, aliases, and a public `/publisher/<slug>` page); managed at `/manage/publishers`.
- **Songbook publication metadata + MARCXML** (#1765) — songbooks/series/collections carry a disable flag, a public-domain flag, and ARK / OpenLibrary / ISBN / ISSN identifiers (Google Books as an external-link provider); MARCXML import and export via the pure `includes/marcxml.php`.
- **Songbook display label** (#1332) — an optional free-text `DisplayAbbr` gives a richer user-facing abbreviation (e.g. "Psalty") while the real `Abbreviation` stays the SongId prefix.
- **Standard theme vocabulary** (#1152 / #1222) — the CCLI / SongSelect OpenLyrics theme taxonomy is seeded as a 2-level hierarchy; curator tags are canonicalised into standard themes from `/manage/tags`.
- **Duplicate & counterpart detection** (#1215 / #1216) — fuzzy cross-book matching via the shared `includes/song_similarity.php` scorer; the unified review UI at `/manage/duplicate-songs` links, unlinks, dismisses, and merges (the former `/manage/song-link-suggestions` is now a 302 redirect).
- **Musician registry duplicate detection** (#1785) — a sibling live scan for the Musicians registry (`includes/musician_duplicates.php`, extending the same shared NAME-similarity scorer): fold-equal byte variants, fuzzy near-misses, and curated-alias matches surface at `/manage/musician-duplicates` for one-click merge or dismiss, with a lifespan-conflict guard on the risky class of merge. Every merge affordance across the app now shows why two similar names look alike and which registry row is which.
- **Permanent catalogue ids (ILIDs)** (#1860) — every song, songbook, Work, musician, tune, publisher, Collection and media row now mints a permanent, grammar-disjoint internal id (`IL<letter><digits>`, e.g. `ILS0000012345`) on create; the public-facing `song_detail`/`page=musician`/`page=publisher`/`page=tune`/`/song-media/<id>` reads all resolve either id form transparently. Groundwork for the future iLyricsDB merge — the id is minted and dual-addressed now, ahead of any cross-database join.
- **Tunes registry** (#1748) — hymn tunes (e.g. *HYFRYDOL*, *OLD HUNDREDTH*) as first-class entities with aliases, composer/arranger/harmoniser/source credits and a public `/tune/<slug>` page; managed at `/manage/tunes`, and the Song Editor's Tune Name field is a find-or-create picker into the same registry.

### Discovery

- **Popular songs** — homepage shows trending songs (server-side view counts with client-side fallback).
- **Browse by theme** — filter songs by thematic tags; a searchable **`/themes` A–Z index** (#1148) lists every theme with a type-to-filter box and letter jump bar, each linking to its `/tag/<slug>` page, and the home "Popular themes" counts show the visible-song count via one shared count core.
- **Related songs** — content-based similarity matching using TF-IDF cosine similarity.
- **Song of the Day** (#108, language-aware in #855) — daily featured song respecting the user's active "Show languages" filter, with English fallback when the filter excludes English and we have no themed match.
- **Recently viewed** — quick access to your recent songs.

### Multilingual UX

- **"Show languages" filter** — pill-toggle group on the home page; per-user preference syncs across devices via `tblUsers.PreferredLanguagesJson` (#736).
- **Songbook visibility** (#857) — a songbook surfaces under any language filter that matches **any of its contained songs**, not just its own primary language.
- **Language-name tooltips** (#856) — every language pill / badge in the UI shows the full English language name on hover, resolved against `tblLanguages`.
- **Accept-Language honoured server-side** via the `X-Preferred-Languages` header injected into every fetch.

### Offline & PWA

- **Offline downloads** — individual songbooks or all at once.
- **Bulk download API** — optimised endpoint fetches entire songbooks in a handful of requests.
- **Rate-limited public reads** — the heaviest sessionless reads (`song_detail`, `search`, `songs_index`, `related_songs`, bulk) carry a fixed-window per-requester limit (per token where present, else per IP) that returns `429` + `Retry-After`; generous enough that real clients never trip it, fail-open and dormant until `migrate-add-read-rate-limit.php` runs (#1354).
- **Offline audio** — opt-in pre-cache so playback works without a connection (#401).
- **Per-songbook size readout + eviction** — Settings shows actual cached bytes per songbook with a remove-from-offline button (#401).
- **Background downloads** — continue when navigating away from Settings.
- **Auto-update** — optional automatic update of saved offline songs; service-worker update toast (#396).
- **Service worker** — precaches all app assets; cache version auto-derived from `infoAppVer.php` so every alpha build invalidates cleanly.
- **Conditional catalogue refresh** — the offline slim index (`songs_index`) is revalidated via `If-None-Match`/`ETag`; an unchanged catalogue costs a 304 with no body instead of the full payload (#1921).
- **Offline indicator** — shows connection status in UI.
- **DB-direct reads, client-cache fallback** — song reads come live from MySQL (epic #1010 / WS-J; there is no server-side `songs.json` corpus cache and no JSON read fallback). When MySQL is unavailable the server returns a themed 503 (WS-K #1021); previously-downloaded songbooks remain available from the client offline cache.
- **What's New page** (#1583) — `/whats-new` shows what changed in every release, taken from `WHATS-NEW.md` on every deploy; linked from the footer version number and the environment-badge dropdown.

### Appearance & accessibility

- **Themes** — light, dark, high contrast, and system-adaptive modes.
- **Colour vision deficiency** — accessible palette with pattern-based songbook indicators.
- **WCAG 2.1 AA** — screen-reader support, ARIA landmarks, keyboard shortcuts (toggleable via Accessibility settings, #406).
- **Responsive songbook names** — full name by default, abbreviation on narrow screens.
- **Adjustable font size** — lyrics scale from 14px to 28px.
- **Reduced motion** — respects `prefers-reduced-motion` and manual toggle.
- **Safe areas** — respects device notch, camera cutout, and home indicator on all screens.
- **Emphasise Links** (#1984) — an opt-in toggle (Settings → Appearance) that gives in-text links an accent colour and an underline, for anyone who wants links to stand out more than the site's normal understated hover-only styling. Off by default; the underline was added alongside the colour on 2026-08-30 so the opt-in state clears WCAG AA text-contrast in both light and dark theme.

### Authentication & access

- **Magic-link sign-in** — primary auth path (email + 6-digit code); password sign-in available as a fallback (#395).
- **Cross-subdomain cookie** — `HttpOnly`, `SameSite=Lax`, `Secure` auth cookie on `.ihymns.app` with 30-day sliding expiry survives iOS ITP (#390).
- **Roles** — Global Admin, Admin, Editor, User; capability-based entitlements editable at runtime by a global admin. Song deletion (`delete_songs`, Editor+) is now a recoverable soft delete (#1694/#1695, epic #1692) — deleted songs are hidden from every read surface but listed with **Restore** at `/manage/deleted-songs`; the old cascade delete survives only as the separate, irreversible **Purge** action, gated by its own `purge_songs` entitlement and reachable only from the deleted state.
- **Signed-in devices** (#1409 / #1511, auto-naming + rename #1975) — Settings → Security and devices lists every device signed in to your account and lets you sign out any other one remotely. Each device gets a friendly auto-derived name ("Chrome on Windows", "Safari on iPhone") from its browser at sign-in time, and you can rename any of them.
- **Channel gating** — alpha / beta subdomains require the relevant access entitlement.
- **Content access tiers** — public, free, CCLI, premium, pro with organisation licensing (#640). An organisation can hold **several licences side by side** (e.g. CCLI for the lyrics, an MRL for the music), each with its own number, expiry and active flag, managed at `/manage/my-organisations` (member self-service) or `/manage/organisations` (global admin) through one shared core (#1969).
- **Extensible content gating** — server-side enforcement strips gated fields (lyric body, media) from the API by the requester's tier cap (#1353); the capability set is an extensible registry (`TIER_CAPS`, #1352) — a new gateable feature is **one line plus a migration card**, no schema change. Entirely dormant (a verified no-op) until `content_gating_enabled='1'`.
- **Songs and song-media respect `checkContentAccess()`** — the gated `/song-media/<id>` endpoint enforces the same restriction rules as the public song page, and (#1388) additionally applies a tier-cap gate to the media bytes themselves — not just the affordance — mirrored across `/song-media/<id>`, the offline `bulk_audio` manifest, and `songbook_export`. Still entirely dormant until `content_gating_enabled='1'`.
- **2026-08-30 security & accessibility audit** — two passes across the day. Security: the Database Setup dashboard's action links gained a CSRF check; the outbound clients for CueRCode, IntApps and Internet Archive now refuse to contact a private/internal address (including one written as a bracketed IPv6 or numeric-IPv4 literal) even if an admin-typed URL points at one; a stored-XSS gap in the publisher page's structured-data block was closed; a licence-expiry check that had only been enforced on one of two code paths no longer lets an expired organisation licence keep granting paid-tier access. Accessibility: a whole-app WCAG 2.1 AA review (0 Critical, 2 High, 8 Medium, 10 Low findings, all fixed) raised colour contrast across admin buttons, badges and small text; five pop-up panels (the keyboard-shortcuts guide, presentation mode, song comparison, the quick song-number picker) now properly trap and return keyboard focus; every song, songbook, tag, musician, publisher, tune and work page sets a real browser-tab title instead of a generic one; the opt-in **Emphasise Links** accessibility option now adds an underline as well as colour; and dozens of smaller labelling gaps were filled in across the admin area and the classic song editor. See [Security](SECURITY.md) for the summary.

### Community

- **Song request form** — public, rate-limited, honeypot-protected (#403); admin triage queue at `/manage/requests`. Signed-in requesters can track their own submissions' status (Pending / Reviewed / Added / Declined) on the request page (#280).
- **Web Push notifications** (#311) — per-device opt-in from Settings, one checkbox per notification kind (`webPushKinds()` registry). VAPID (RFC 8292) + payload encryption (RFC 8291/8188) are implemented and RFC-vector-verified; entirely dormant until a site operator generates a keypair, and no push has yet been delivered to a real device.

### Administration

- **Search engine visibility** (#2025) — a Settings card lets an admin choose, independently for each of the three site copies (production, beta preview, dev), whether it should be listed by search engines like Google. Production is listed by default; the beta and dev copies are hidden by default, so an in-progress song page on a preview site can't turn up in a web search alongside the real one. Switching a copy off is a full search-engine hide (it stops appearing in the sitemap, tells search engines not to list any of its pages, and drops its sitemap link from `robots.txt`) while the site itself keeps working normally for everyone the whole time. The site's sitemap (`/sitemap.xml`) was also hardened the same day: it's generated live from the database with an honest last-changed date per entry, split into a paginated index so it never runs into the sitemap size limits as the catalogue grows, and reuses a cached response when nothing has changed since a crawler's last visit.
- **Guided setup wizards** — eight step-by-step wizards, all built on one shared stepper framework, walk an admin through the setup screens that most benefit from a bit of hand-holding instead of a bare form: adding a new external-link provider, songbook, live-service venue, organisation or song; connecting an external service (IntAppsAPI, CueRCode, CAPTCHA, email, Sign in with Apple, outbound webhooks) from the **Settings** page; getting a brand-new install running end to end from **Database Setup**; and safely turning content locking on from the **Gating Hub**. Every wizard is purely additive — the classic manual form or switch it walks through is always still there, unchanged — and each one finishes with a live connection test, a real preview, or a plain summary of what it just did before anything changes.
- **The backend is fully API-covered** — the Web/PWA and both native apps (Apple, Android/FireOS) reach every admin/curator capability, not just consumer reads, through `api.php` and the editor API (`manage/editor/api2.php`) exclusively; there is no `/manage/*.php` write reachable only from a browser session. The 2026-08-28/29 API-coverage program added roughly 90 new `admin_*`/`org_admin_*` registry-CRUD and org-self-service actions and gave the editor API `Authorization: Bearer` support (alongside the existing session cookie) so a native curator app can authenticate the same way `api.php` already does. A standing, mutation-tested guard (`tests/php/test-manage-action-api-coverage.php`) derives the full action list from the source tree on every run and fails if a new admin page ever grows an action without API coverage or an explicit web-only reason — see the [Architecture](wiki/Architecture.md) wiki page.
- **Song Editor** — the granular per-edit **v2 editor** (#1601) is the default at `/manage/editor/` (which forwards to it); what you type waits until you press Save, unless an administrator has turned auto-save on. Multi-select bulk actions — **verify**, **tag** (add or remove), **move**, **delete** and **export** — now run directly in the v2 editor's bulk toolbar (#1628). Eight tabs: Metadata, Structure (lyrics, a chords box, the Arrangement running-order editor, per-component language overrides #858, per-line translations/annotations #1088, section types sourced from a live `tblSongPartTypes` registry #1869), Credits, Links, Tags, **Media** (#853), Preview, Revisions.
- **Metadata that fills itself in** (#1862, epic #1863) — the Metadata tab derives the copyright display line live from Copyright Year(s)/Holder (a free-text override remains for a genuinely custom statement), suggests Public Domain from a credited contributor's death date or an admin-configurable publication-year fallback (never auto-ticked), and shows Audio/Sheet-music availability as a read-only line derived from the Media tab — the old manual checkboxes are gone. Across the app, every field that references a registry (Tune Name, Copyright Holder, Publisher, group members, song/songbook pickers, …) is now a find-or-create search-select rather than free text (#1863, #1864–#1869).
- **Revision history** — every save writes `tblSongRevisions`; a per-song Revisions tab with per-revision Restore + global audit log at `/manage/revisions` (#400). The v2 Revisions tab also shows a per-revision **field-level diff** before you restore, and a **Field history** view (#1122) — one row per field showing who last changed it and when, with a per-field **Revert** that undoes just that one field as a new edit (never rewriting history) without discarding other changes. Restore puts back the song as a revision left it; the oldest revision can also put back the song as it was before that edit.
- **Database setup** — web-accessible installer with backup restore upload, **pre-flight summary**, pre-restore auto-snapshot, transactional data-load, and live migration cards that auto-hide when fully applied (#820, #824, #405).
- **Activity logging** — audit trail for significant actions (logins, admin writes, backup restores, song-media uploads).
- **CCLI Usage Report** (#1861) — the system-wide report at `/manage/ccli-report` now filters by organisation (or "Unattributed"); a self-serve **`/manage/my-ccli-report`** lets an organisation admin pull their own org's usage without the system-wide report's permission. Usage that could be attributed to either a personal or an organisational CCLI licence now prefers the organisation's.
- **Analytics** — GA4, Plausible, Clarity, Matomo, Fathom with GDPR consent; admin dashboard with top songs / books / queries + zero-result queries + CSV export (#404).
- **Client error surfacing** (#1582) — uncaught browser errors show one generic toast and are beaconed (deduplicated, privacy-scrubbed) to the Activity Log (`Action=client.jserror`).

---

## Admin Portal

Accessible at **`/manage/`** (alias: `/admin/`) for users with the appropriate role. 49 destinations registered in the shared admin nav (`manage/includes/admin-links.php`), organised as Dashboard + 7 groups (the #1822 reorg split the live-service pages into their own group and gave every group a plain-English name).

| Group | Surfaces |
| --- | --- |
| **Dashboard** | Library + activity snapshot, quick-links |
| **Songs** | Song Editor · Song Requests · Edit History (`/manage/revisions`) · Missing Numbers · Find Duplicates (`/manage/duplicate-songs`) · Voice-part suggestions (`/manage/vocal-parts-review`, #2073) · Deleted Songs (`/manage/deleted-songs`, #1694) |
| **Song Library** | Songbooks · Songbook Series · Collections (`/manage/catalogues`) · Works (`/manage/works`) · Tunes (`/manage/tunes`, #1748) · Publishers (`/manage/publishers`) · Musicians (`/manage/musicians`, incl. Add in Bulk + a registry-duplicate review companion at `/manage/musician-duplicates`, #1785) · Languages · Tags & Themes (`/manage/tags`) · Link Types (`/manage/external-link-types`) · Print Templates · Scan Import (`/manage/ia-reconcile`) |
| **Live** | Venues (`/manage/venues`) · Church service screen (`/manage/service-projection`) · Lead a church service (`/manage/service-lead`) |
| **People** | Users · User Groups · Organisations · My Organisations · My CCLI Report (`/manage/my-ccli-report`, #1861) |
| **Access & Permissions** | Content Access (`/manage/gating`) · Content Restrictions · Membership Tiers (`/manage/tiers`) · Licence Types (`/manage/licence-types`) · Feature Access (`/manage/feature-gating`) · Role Permissions (`/manage/entitlements`) |
| **System & Reports** | Analytics · CCLI Usage Report · Data Health · Activity Log · Database Structure Check (`/manage/schema-audit`) · Database Query Tool (`/manage/diagnostics`) · Database Setup · Settings (`/manage/configuration`) · Connected Apps (`/manage/intapps-status`) · Content Lock Safety Check (`/manage/gating-noop-verify`) · Notifications · API Keys · Webhooks (`/manage/webhooks`, #1909) |
| **Help** | Help / Guides · API Docs (Swagger UI) |

Every write on these pages is CSRF-protected via `validateCsrfRequest()` — a robust same-origin check (requires `X-Requested-With`, validates any present `Origin`/`Referer` host) that also accepts a valid session token, so writes never fail on a stale baked token (#1352-family). DB error messages are never leaked to clients (see server error log).

---

## Quick Start

### Prerequisites

- **PHP 8.4 or 8.5** with `mysqli` extension (PHP 8.6 is prepared: CI runs it as an advisory check)
- **MySQL 5.7+** or **MariaDB 10.3+** (InnoDB). Only the activity-log clean-up job needs more: MySQL 8+ or MariaDB 10.5+. The rest of the app keeps this minimum.
- **Node.js v22+** and **npm v10+** (for build tools)

### 1. Clone & install

```bash
git clone https://github.com/MWBMPartners/iHymns.git
cd iHymns
npm install
git config core.hooksPath tools/githooks
```

### 2. Set up the database

```bash
# Interactive installer — prompts for MySQL credentials, creates all base tables
php appWeb/.sql/install.php
```

Or use the **web-based installer** at `/manage/setup-database.php` (accessible during initial setup or as a global admin): run **Install Tables**, then click **Apply all pending** to bring every migration up to date.

> **A note on the old one-shot database dump.** Earlier versions of this file described loading
> `appWeb/.sql/.fulldata/ihymns-full.sql` as a shortcut. That is no longer a supported route and the
> file is no longer in the repository. It was last refreshed on 1 June 2026 and had drifted badly:
> it creates 80 tables where the current schema has 166, and it does not contain `tblLyricLines` at
> all — which is where song lyrics have lived since #1235. Following those old instructions today
> gives you a database that is missing most of the app and cannot store a single lyric line.
> Use `schema.sql` plus **Apply all pending**, as described just above.

### 3. Create admin user

Visit `/manage/setup` in the browser to create the initial admin account. The first account becomes the **Global Admin**.

### 4. Add song content

There is no `songs.json` corpus feeding the database any more — song reads are live MySQL end to end (epic #1010; see rule #17 in `.claude/CLAUDE.md`). Import real song content straight into the database through the Song Editor's bulk importer at **`/manage/editor/import2.php`** — upload a `.zip` of song files (OpenSong, OpenLyrics/OpenLP, ProPresenter, VideoPsalm, ChordPro, iHymns interchange JSON, and more) and it inserts everything as a background job; or restore a real backup via `/manage/setup-database`'s restore-upload flow.

`npm run parse-songs` still exists as a local convenience for eyeballing `.SourceSongData/` raw text files — it writes a `tmp/songs.json` file (gitignored) that nothing else in the app reads any more; it is not part of the setup path.

### 5. Start dev server

```bash
npm run dev    # PHP dev server at http://localhost:8000
```

---

## Database Setup

iHymns uses MySQL with a `tblCamelCase` schema spanning 166 tables (`CREATE TABLE` statements in `appWeb/.sql/schema.sql`). The full migration manifest lives in `appWeb/public_html/manage/setup-database.php` (`$friendlyTitles`); see the [Database & Migrations](wiki/Database-&-Migrations.md) wiki page for an authoritative per-table reference.

### Database prerequisites

- MySQL 5.7+ or MariaDB 10.3+ with InnoDB support (the activity-log clean-up job alone needs MySQL 8+ / MariaDB 10.5+)
- PHP 8.4 or 8.5 with `mysqli` extension (8.6 prepared, advisory in CI)
- A database created for iHymns:

```sql
CREATE DATABASE ihymns CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

### Step 1 — interactive installer

```bash
php appWeb/.sql/install.php
```

The wizard tests the connection, writes credentials to `appWeb/.auth/db_credentials.php` (mode `0600`), creates all base tables from `schema.sql`, and seeds default reference data (user groups, languages, access tiers, app settings).

### Step 2 — migrations

Migrations under `appWeb/.sql/migrate-*.php` add features incrementally (every one is idempotent — re-running a fully-applied migration is a no-op):

- IETF BCP 47 language tagging + IANA registry import + CLDR overlay (#681 / #738)
- Multi-language tables for songs and songbooks (#778)
- Parent songbooks (#782) · Songbook compilers (#831) · Alternative titles (#832)
- External-links registry + backfills (#833) · External-link URL patterns (#845)
- Works composition grouping (#840)
- Song media uploads (#853) · Song component language overrides (#858)
- Song arrangement persistence (#892) — `tblSongs.ArrangementJson` so the Song Editor's Structure-tab arrangement (e.g. "Verse 1, Verse 2, Verse 1, …" with refrain between verses) round-trips through save → reload.
- Bulk-import diagnostics (#906 / #907) — `tblBulkImportJobs.PerSongbookJson` carries per-songbook created/skipped/failed counts so the import summary surfaces a per-book breakdown instead of an opaque "X skipped"; `tblBulkImportJobs.PhaseLabel` lets the worker advertise its current phase ("walking-zip", "parsing-songs", "flushing-songbooks") so the progress UI never shows a silent 0%.
- Duplicate / counterpart detection + unified review (#1215 / #1216) · standard CCLI/OpenLyrics theme vocabulary (#1152)
- Org venues + recurring service schedules + live-follow sessions (church service, #1323 / #1335) · songbook `DisplayAbbr` (#1332)
- Plus: bulk-import jobs (#676), song revisions, credit-people registry, organisation licences, activity log (#535), and many more.

Migrations are **not auto-applied on deploy**. On shared hosting the operator is web-only (no CLI/SSH), so run them via `/manage/setup-database` — the registry-driven dashboard with per-migration pending probes and an **"Apply all pending"** action. A `php appWeb/.sql/migrate-<name>.php` CLI route also exists where shell access is available.

### Step 3 — initial admin

Navigate to `/manage/setup` in the browser. The first account created becomes the Global Admin.

### Web-based setup (no CLI)

For shared hosting:

1. Copy `appWeb/.auth/db_credentials.example.php` to `db_credentials.php` and edit with your MySQL details.
2. Navigate to `/manage/setup-database.php`.
3. Run **Install** to create base tables.
4. Click **Apply all pending** (or run each migration card in order — the dashboard shows pending migrations above the fold).
5. Visit `/manage/setup` to create the admin account, then sign in and use the Song Editor's bulk importer (`/manage/editor/import2.php`) to bring in song content.

---

## Environments

| Branch | Subdomain | Purpose |
| --- | --- | --- |
| `alpha` | `dev.ihymns.app` | Development / Alpha testing |
| `beta` | `beta.ihymns.app` | Beta testing |
| `main` | `ihymns.app` | Production |

Deployment is automated via GitHub Actions (SFTP). See `DEV_NOTES.md` for full deployment architecture.

Versioning is **tag-free and Conventional-Commit-driven** (#1963 → #1965 → the marketing-version/build-number split — supersedes the earlier tag-derived scheme): the version anchor is the **committed `MAJOR.MINOR.PATCH`** in `infoAppVer.php`'s `Version.Number` (currently `1.3.0`) — a real semver string, never the commit count folded into the patch digit. A second, separate number — the build number (`git rev-list --count HEAD`) — climbs on every single deploy and is shown alongside the version, never merged into it (`iHymns v1.3.0 · build <n>`). No git tags, no GitHub Releases. On `alpha`, a Conventional-Commit prefix on the squash-merge subject decides the bump: `feat:` → minor, `feat!:`/`fix!:`/any `!`/a line-anchored `BREAKING CHANGE:` → major, an explicit whole-line `Release: patch` footer on the merge message → patch (a deliberate "this is a bug-fix release" signal), everything else → build-number-only; `deploy.yml` then commits the bumped `Version.Number` straight back (`[skip ci]`, a normal branch push, never a tag). See `DEV_NOTES.md` for the full pipeline.

---

## Project Structure

```text
iHymns/
├── .claude/              Claude AI context, ProjectBrief.md, project-rules.md
├── .github/workflows/    CI/CD: deploy, changelog, test/lint, Apple/Android (15 workflows)
├── .SourceSongData/      Raw song text files (local-only, gitignored; historical import source — the live database is the source of truth)
├── tools/                Build tools & song-data parser
├── data/                 Empty placeholder (kept in git via .gitkeep) — the old tracked songs.json corpus was retired; songs live in MySQL only
├── appWeb/               Web PWA application
│   ├── .auth/                Database credentials (NOT in git)
│   ├── .sql/                 Schema, installers, migrations
│   ├── uploads/songs/        Song media uploads (audio files; off the public docroot)
│   ├── public_html/          Web app source (deployed)
│   │   ├── includes/             Shared PHP (SongData, MediaStorage, language_names, …)
│   │   ├── js/modules/           ES modules (song-of-the-day, offline-ui, …)
│   │   ├── manage/               Admin area + Song Editor
│   │   └── song-media.php        Gated streaming endpoint (#853)
│   └── .bulk_import_uploads/  Staging for bulk-import ZIPs
├── appApple/             Native Apple Universal app (Swift / SwiftUI, iHymnsKit package) — Phase 1 + Phase 2 code-complete, consolidated and CI-compiled, unreleased
├── appAndroid/           Android app (Kotlin / Compose) — scaffold / in progress
├── wiki/                 Developer & user wiki pages, tracked in this repository
├── help/                 User documentation
├── Project_Plan.md       Detailed project plan
├── PROJECT_STATUS.md     Current status tracker
├── CHANGELOG.md          Change log
└── DEV_NOTES.md          Developer notes & deployment setup
```

**Correction (2026-09-07).** This section used to list a folder called `iHymns.wiki/` in the tree, and
several links above pointed into it. That folder is **not part of this repository** — it is ignored by
git on purpose, because it is where you may optionally clone GitHub's own separate wiki repository if
you want a local copy. Every one of those links was therefore dead on GitHub. The wiki pages that
really are tracked here live in **`wiki/`**, and the links now point there. If you do want the
separate GitHub wiki checked out alongside this one, this still works and is still ignored by git:

```bash
git clone https://github.com/MWBMPartners/iHymns.wiki.git
```

---

## Documentation

| Document | Description |
| --- | --- |
| [`.claude/ProjectBrief.md`](.claude/ProjectBrief.md) | **Current-state snapshot** — version, phase, schema summary, in-flight initiatives. Auto-loaded by Claude Code; the canonical "where are we" reference. |
| [`.claude/ProjectOverview.md`](.claude/ProjectOverview.md) | Original multi-platform scoping document. |
| [`.claude/project-rules.md`](.claude/project-rules.md) | Naming, data-access layers, error handling, i18n, test discipline. |
| [`Project_Plan.md`](Project_Plan.md) | Architecture, milestones, tech stack. |
| [`PROJECT_STATUS.md`](PROJECT_STATUS.md) | Current progress tracker. |
| [Project board](https://github.com/orgs/MWBMPartners/projects/18) | Every open issue by stage and status (visible to organisation members). The stages are the GitHub milestones. |
| [`CHANGELOG.md`](CHANGELOG.md) | All changes by version. |
| [`DEV_NOTES.md`](DEV_NOTES.md) | Deployment, secrets, architecture decisions. |
| [`wiki/`](wiki/) | **Comprehensive developer & user documentation** — API reference, database & migrations, deployment, security, PWA features, setlists & arrangements. Tracked in this repository; also published as the GitHub wiki. |

---

## License

Copyright © 2026 MWBM Partners Ltd. All rights reserved.

This software is proprietary. Unauthorized copying, modification, or distribution is strictly prohibited.

Third-party components retain their respective licences (MIT, Apache 2.0, BSD, etc.). See **[LICENSING.md](LICENSING.md)** for the full dependency-licence breakdown, song-content rights position, and trademark notes.

Security: to report a vulnerability privately, see **[SECURITY.md](SECURITY.md)**.

---

## Credits

- **MWBM Partners Ltd** — Development & maintenance
- Song data sourced from published hymnals and songbooks; respective publishers and rights-holders credited per song

---

Built with love for worship.
