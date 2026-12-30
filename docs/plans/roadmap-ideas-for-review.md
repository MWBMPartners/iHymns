# After-launch ideas, for the owner to review

**Date:** 2026-12-30 · **Status:** not yet confirmed by the owner (D-209) · **Count to review:** 114

These ideas are placed in the milestone "8. After launch: ideas and improvements" for now. Asked whether that is right, the owner answered: "I'll review them first".

To move one, name its number and the stage it belongs to. The "what it gives" lines are a short summary written by the assistant from the issue text, not checked against the code.

## Already confirmed as after launch (nothing to review)

The owner moved lyrics that follow the music in time to after launch (D-211):

- [#1082](https://github.com/MWBMPartners/iHymns/issues/1082): the words light up in time with the music.
- [#1117](https://github.com/MWBMPartners/iHymns/issues/1117): the same, working in the app with no signal.
- [#1127](https://github.com/MWBMPartners/iHymns/issues/1127): timing worked out automatically for many more songs.

## Access and licences (4)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1079](https://github.com/MWBMPartners/iHymns/issues/1079) | v_ChristianSongs adoption — fence public read paths on the Christian corpus (#1066) | Only Christian songs show in iHymns even if the song store is later shared with other collections. |
| [#1121](https://github.com/MWBMPartners/iHymns/issues/1121) | Licence-expiry watch + renewal nudges | A church is warned before one of its licences runs out. |
| [#1123](https://github.com/MWBMPartners/iHymns/issues/1123) | Contributor reputation + graduated trust tiers | Trusted contributors get their changes through with less waiting. |
| [#1768](https://github.com/MWBMPartners/iHymns/issues/1768) | MRL-based content gating for non-Public-Domain music notation (sheet music / MusicXML / chords / MIDI) — the music analogue of the CCLI lyrics gate, toggleable + tier-expressible | Sheet music and chords that are not public domain open only for those with a music copying licence. |

## Accounts and sign-in (6)

| Issue | Title | What it would give a user |
|---|---|---|
| [#309](https://github.com/MWBMPartners/iHymns/issues/309) | feat(auth): OAuth2/SSO and 2FA/TOTP via SIGNula.id integration | One sign-in across the owner's products, with an optional second security code. |
| [#1032](https://github.com/MWBMPartners/iHymns/issues/1032) | Consolidate favourites/setlist/history sync into a shared StateSync helper | Nothing you would see: tidier code for keeping favourites, set lists and history in step. |
| [#1033](https://github.com/MWBMPartners/iHymns/issues/1033) | Make offline user-data sync operation-based with conflict detection | Changes made offline on two devices are less likely to overwrite each other. |
| [#1327](https://github.com/MWBMPartners/iHymns/issues/1327) | WebMS-Intra sync engine — consume the dormant external-system integration hook (org / venue / service-schedule) | A church's venues and service times could come across from its church-management system. |
| [#1404](https://github.com/MWBMPartners/iHymns/issues/1404) | Backend: Safari-session handoff (one-time scoped mint + exchange) | Someone signed in on the website could sign in to the Apple app in one tap. |
| [#1924](https://github.com/MWBMPartners/iHymns/issues/1924) | Optional expected-version precondition on the collab/token set-list write core (concurrent-collaborator LWW) | Two people editing one shared set list at once no longer lose each other's changes. |

## Admin and reports (12)

| Issue | Title | What it would give a user |
|---|---|---|
| [#315](https://github.com/MWBMPartners/iHymns/issues/315) | feat(admin): songbook completion dashboard | Editors see how complete each songbook is and what is missing. |
| [#324](https://github.com/MWBMPartners/iHymns/issues/324) | chore(infra): CDN for application static assets | Pages and pictures load faster around the world. |
| [#341](https://github.com/MWBMPartners/iHymns/issues/341) | feat(monetisation): ad platform integration support (AdSense, etc.) | The site could carry adverts to help pay for running it. |
| [#1023](https://github.com/MWBMPartners/iHymns/issues/1023) | Add request error-rate &amp; latency-percentile dashboard to the admin Analytics area | Admins see whether the site is slow or producing errors. |
| [#1024](https://github.com/MWBMPartners/iHymns/issues/1024) | Surface MySQL slow-query findings in the admin Diagnostics console | Admins see which database look-ups are slowing things down. |
| [#1035](https://github.com/MWBMPartners/iHymns/issues/1035) | Add API versioning + deprecation headers and a machine-readable changelog action | Apps and outside users are told in advance when the programming interface changes. |
| [#1106](https://github.com/MWBMPartners/iHymns/issues/1106) | Multi-tenant org API + field-projection (#1090 P9) | Organisations could fetch just their own data, and only the parts they need. |
| [#1131](https://github.com/MWBMPartners/iHymns/issues/1131) | Source-provenance + license-eligibility envelope on read records | Anyone receiving song data can see where it came from and whether it may be passed on. |
| [#1132](https://github.com/MWBMPartners/iHymns/issues/1132) | Path-versioned /api/v1/ read contract (facade over ?action=) | Outside developers get a stable, versioned way to read songs. |
| [#1133](https://github.com/MWBMPartners/iHymns/issues/1133) | Public read API keys with scope + tier gating | Approved partners could be given keys to read songs, which can be withdrawn. |
| [#1134](https://github.com/MWBMPartners/iHymns/issues/1134) | Identity-reconciliation batch resolve endpoint | Other systems could match their song lists to iHymns in one request. |
| [#1456](https://github.com/MWBMPartners/iHymns/issues/1456) | Apple: Phase-2 server-synced usage stats (cross-device, #1448-dependent) | "Your Activity" in the Apple app would follow you between devices. |

## App features (8)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1411](https://github.com/MWBMPartners/iHymns/issues/1411) | Backend (FUTURE, paid tiers): iap_verify + App Store Server Notifications v2 | Paid plans bought in the Apple app would be recognised on your account. |
| [#1431](https://github.com/MWBMPartners/iHymns/issues/1431) | Apple P3: CarPlay audio (+ stretch: stationary lyric display) | Listen to your favourite hymns and set lists in the car. |
| [#1432](https://github.com/MWBMPartners/iHymns/issues/1432) | Apple P3: SharePlay group hymn-sing (FaceTime GroupActivities) | Sing through a hymn together over FaceTime. |
| [#1433](https://github.com/MWBMPartners/iHymns/issues/1433) | Apple P3: Translation framework — user-invoked lyric translation overlay | See a machine translation of lyrics where no proper one exists. |
| [#1434](https://github.com/MWBMPartners/iHymns/issues/1434) | Apple (future): StoreKit 2 paid tiers + Apple Family Sharing (IHStore client) | Buy extra features in the Apple app, shared with your family. |
| [#1463](https://github.com/MWBMPartners/iHymns/issues/1463) | Web: PHP-served manifest.json for related_applications (native-install promotion) — for consideration | Browsers on phones would suggest installing the app. |
| [#1544](https://github.com/MWBMPartners/iHymns/issues/1544) | App i18n: translate the iHymns UI (Web/PWA + Apple) + Manage→Translations + 'Translator' privilege | The buttons and messages could be shown in other languages. |
| [#2358](https://github.com/MWBMPartners/iHymns/issues/2358) | Apple HomeView: can iHymns support it? (waiting on Apple developer details) | iHymns could run on Apple's home display, if Apple allows other apps on it. |

## Build, release and tests (5)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1467](https://github.com/MWBMPartners/iHymns/issues/1467) | Apple Team ID drift-proofing: cross-check (or single-source) the UI apple_team_id vs the APPLE_TEAM_ID GitHub secret | Nothing you would see: stops a setting mismatch from breaking Apple web links. |
| [#1527](https://github.com/MWBMPartners/iHymns/issues/1527) | Consider snapshot testing for iHymnsKit SwiftUI views (projection canvas, etc.) | Fewer visual mistakes reach the TV and projector screens. |
| [#1672](https://github.com/MWBMPartners/iHymns/issues/1672) | Standing check for dead internal deep-links — third instance of the same class | Fewer admin links that do nothing when clicked. |
| [#1702](https://github.com/MWBMPartners/iHymns/issues/1702) | Should the orphan guard grow a JS-exports check? (an exported symbol with no importer) | Nothing you would see: finds unused code automatically. |
| [#2492](https://github.com/MWBMPartners/iHymns/issues/2492) | Set up platform work branches after launch | Nothing you would see: separate work branches for web and Apple work. |

## Database and backups (8)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1078](https://github.com/MWBMPartners/iHymns/issues/1078) | Identity-map curator UI + history logging + song-merge integration (#1066) | Editors can see and correct a song's identifiers on other music services. |
| [#1085](https://github.com/MWBMPartners/iHymns/issues/1085) | \[GATED — DB-merge decision\] iLyricsDB bridge migration — ILyricsDBSongId + bridge views (#1066) | Nothing yet: groundwork for joining with the iLyricsDB database, if that is agreed. |
| [#1086](https://github.com/MWBMPartners/iHymns/issues/1086) | \[GATED — DB-merge decision\] Federated read path using the identity map (#1066) | Nothing yet: reading songs across both databases, if they are joined. |
| [#1144](https://github.com/MWBMPartners/iHymns/issues/1144) | Normalize setlist song-membership (JSON blob → tblSetlistSongs junction) | Admins could see which set lists use a song, and removed songs would be handled cleanly. |
| [#1145](https://github.com/MWBMPartners/iHymns/issues/1145) | DB-merge reconciliation view layer (iHymns ↔ iLyricsDB shape bridge) | Nothing you would see: helps a possible future database merge. |
| [#1780](https://github.com/MWBMPartners/iHymns/issues/1780) | For consideration: make "explicit $db bypasses the request cache" a named seam, not a per-call convention | Nothing you would see: tidier code around saved licence types. |
| [#1844](https://github.com/MWBMPartners/iHymns/issues/1844) | Convention: a rename-to-view migration must sweep earlier migrations + probes for old-name SHOW INDEX / ALTER / index-probe references | Nothing you would see: a rule to stop database upgrades breaking each other. |
| [#2064](https://github.com/MWBMPartners/iHymns/issues/2064) | tblSongIdentityMap.SourceOfTruth / MappingStatus are ENUMs — widen to VARCHAR + central app-validated map (rule #20 debt, from #1747) | Nothing you would see: new kinds of song identifier can be added without a database change. |

## Design and accessibility (7)

| Issue | Title | What it would give a user |
|---|---|---|
| [#744](https://github.com/MWBMPartners/iHymns/issues/744) | Multi-locale CLDR display names — Spanish UI shows "Inglés (Estados Unidos)" not "English (United States)" | Language names would appear in your own language. |
| [#1167](https://github.com/MWBMPartners/iHymns/issues/1167) | CVD: proper luminance-preserving daltonization / CVD-safe palette presets | Better colour choices for people with colour blindness. |
| [#1186](https://github.com/MWBMPartners/iHymns/issues/1186) | Export dropdowns: add per-format app-logo icons (needs brand assets + trademark OK) | Each export format shows its app's logo, so it is easier to pick. |
| [#1272](https://github.com/MWBMPartners/iHymns/issues/1272) | feat(ui): per-user chart display preferences (font size/colour, persisted across songs) | Your chosen text size and colour follow you from song to song. |
| [#1519](https://github.com/MWBMPartners/iHymns/issues/1519) | Shared set list OG thumbnail: two-column layout (title left, songs right; icon+Setlist header, iHymns footer) | A clearer preview picture when a set list is shared. |
| [#2007](https://github.com/MWBMPartners/iHymns/issues/2007) | for consideration: "opens in new window" cue on external/portal links (WCAG G201, advisory) | You are told when a link will open in a new window. |
| [#2310](https://github.com/MWBMPartners/iHymns/issues/2310) | native-feel R7: stop the page bouncing or pulling to refresh by accident | The page no longer bounces or reloads by accident in the middle of a service. |

## Docs and tracker (4)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1136](https://github.com/MWBMPartners/iHymns/issues/1136) | \[reference\] Ideas explicitly not recommended now (rationale on record) | Nothing: a record of ideas advised against, and why. |
| [#1158](https://github.com/MWBMPartners/iHymns/issues/1158) | Program: backfill detailed code annotations (ELI5 + detailed) across the codebase | Nothing you would see: fuller notes in the code. |
| [#1604](https://github.com/MWBMPartners/iHymns/issues/1604) | House rule needed: a comment that describes the wrong mechanism is worse than no comment — four found in one session | Nothing you would see: a rule about accurate code notes. |
| [#1794](https://github.com/MWBMPartners/iHymns/issues/1794) | Ranked new-work proposals (2026-08-10 pass) — for consideration | Nothing: an old ranked list of ideas, overtaken by the milestones. |

## Import and export (20)

| Issue | Title | What it would give a user |
|---|---|---|
| [#412](https://github.com/MWBMPartners/iHymns/issues/412) | export hymn lyrics as LyricsFile (.lyrics) via MeedyaSuite-core | Export lyrics in a shareable format that keeps word-by-word timing. |
| [#888](https://github.com/MWBMPartners/iHymns/issues/888) | feat(editor): import a .pro file as a ProPresenter styling template | Exported slides look like your own ProPresenter design. |
| [#1060](https://github.com/MWBMPartners/iHymns/issues/1060) | Import: MediaShout (.smscript / .sscript XML + JSON library export) | Bring songs in from MediaShout. |
| [#1061](https://github.com/MWBMPartners/iHymns/issues/1061) | Export: MediaShout (.smscript — single song + songbook zip) | Send songs out to MediaShout. |
| [#1087](https://github.com/MWBMPartners/iHymns/issues/1087) | Import/Export: G-Presenter (gpresenter.com) lyrics interchange | Exchange songs with G-Presenter (needs a sample file first). |
| [#1097](https://github.com/MWBMPartners/iHymns/issues/1097) | Forte .fnf → MusicXML converter (blocked-on-tooling) (#1090 N8) | Bring in scores written in Forte (needs a suitable tool first). |
| [#1109](https://github.com/MWBMPartners/iHymns/issues/1109) | Import diagnostics — graceful degradation + secure unparseable-file submission + admin review (#1090) | A file that cannot be imported gives a clear message and can be sent in for help. |
| [#1153](https://github.com/MWBMPartners/iHymns/issues/1153) | Import songs from the OpenLyrics public repo (admin-manual + optional scheduled), dedupe-safe | The library gains the public-domain hymns published by OpenLyrics, without duplicates. |
| [#1154](https://github.com/MWBMPartners/iHymns/issues/1154) | \[catalogue/backlog\] OpenLyrics techniques — remaining optional interchange enrichments | Better exchange of song details with other worship software. |
| [#1156](https://github.com/MWBMPartners/iHymns/issues/1156) | Convert MIDI → MusicXML notation (via a notation engine, human-reviewed) | Turn a MIDI tune into sheet music, checked by a person. |
| [#1804](https://github.com/MWBMPartners/iHymns/issues/1804) | Optimise the vendored mPDF font footprint (~88MB) added for #1767 server-PDF | Nothing you would see: smaller files to install for making PDFs. |
| [#1805](https://github.com/MWBMPartners/iHymns/issues/1805) | #1767 print-templates: remaining polish — preview thumbnails (AL) + org-default templates (K) | Small previews of print layouts, and a default layout for each organisation. |
| [#1926](https://github.com/MWBMPartners/iHymns/issues/1926) | Extend the large-export progress yield to the text-format exporters (not just the PP7 bundle) | Large exports no longer freeze the page. |
| [#1978](https://github.com/MWBMPartners/iHymns/issues/1978) | Expose tblSongMedia.Visibility on the native admin API when one exists (#1968 P4 follow-on) | An admin app could control who sees a song's media files. |
| [#1979](https://github.com/MWBMPartners/iHymns/issues/1979) | feat(export): embed tblSongMedia into .probundle exports (CURRENT_RESOURCE URLs) — #1968 P4 export follow-on | ProPresenter exports would include the song's pictures and audio. |
| [#1981](https://github.com/MWBMPartners/iHymns/issues/1981) | ProPresenter fixture sanitiser scrubs only RTF lyrics, not CCLI/copyright/arrangement metadata | Nothing you would see: cleans private details from test files. |
| [#1982](https://github.com/MWBMPartners/iHymns/issues/1982) | feat(pp7): capture/emit song key ↔ presentation.music (chord round-trip C6) — #1968 P6 | The song's key is carried to and from ProPresenter. |
| [#1994](https://github.com/MWBMPartners/iHymns/issues/1994) | Fold the MARCXML songbook-import funnels onto the shared songbook_admin core | Nothing you would see: one way of creating songbooks on import. |
| [#2062](https://github.com/MWBMPartners/iHymns/issues/2062) | OpenLyrics import: capture per-line &lt;verse translit&gt; as transliteration rows (#2062 Part B — design ready) | Imports keep the sound-it-out spelling of each line. |
| [#2067](https://github.com/MWBMPartners/iHymns/issues/2067) | Lyrics-conflict detection (populate tblLyricsConflicts) + wire the ingest.conflicted webhook | Editors are told when incoming lyrics disagree with what is stored. |

## Live services and set lists (4)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1269](https://github.com/MWBMPartners/iHymns/issues/1269) | feat(churchms-integration): iHymns-side contract for the ChurchMS/WebMS service planner (WebMS-Intra #128) + setlist⇄plan bridge | Plan a service in the church system with hymns looked up in iHymns. |
| [#1274](https://github.com/MWBMPartners/iHymns/issues/1274) | feat(rehearse-audio): in-app metronome (audible click + visual flash, tempo-following in setlists) | A click or flash keeps the band in time. |
| [#1275](https://github.com/MWBMPartners/iHymns/issues/1275) | feat(presentation): dual-output two-page sheet-music / score external display mirroring | Show two pages of sheet music on a second screen. |
| [#1797](https://github.com/MWBMPartners/iHymns/issues/1797) | Spike: ProPresenter-specific driver shim over the generic service_drive contract (#1770 §10 S1) | ProPresenter could drive the congregation's phones during a service. |

## Security (1)

| Issue | Title | What it would give a user |
|---|---|---|
| [#1468](https://github.com/MWBMPartners/iHymns/issues/1468) | Provider-key rotation UI (guided workflow / opt-in auto-rotate) — parked; owner chose manual §9 for now | An administrator could change service passwords and keys from the admin pages. |

## Songs and editor (35)

| Issue | Title | What it would give a user |
|---|---|---|
| [#316](https://github.com/MWBMPartners/iHymns/issues/316) | feat(editor): verification workflow — submit for review | Changes are checked by someone before they go live. |
| [#320](https://github.com/MWBMPartners/iHymns/issues/320) | feat(i18n): transliteration support for non-Latin scripts | Sing along from a version written in your own alphabet. |
| [#944](https://github.com/MWBMPartners/iHymns/issues/944) | Works: ISWC API integration (ISWCnet + MusicBrainz) and Music Rights Organisation IDs | Works show rights-society numbers and more accurate credits. |
| [#1039](https://github.com/MWBMPartners/iHymns/issues/1039) | Add synonym expansion and diacritic folding to live MySQL search | Search finds more, such as different spellings or words with accents. |
| [#1090](https://github.com/MWBMPartners/iHymns/issues/1090) | EPIC: Enhancement program phase — schema foundation + worship surfaces + importers + bug fixes (#1090) | Umbrella for several larger features: live worship screens, importers and fixes. |
| [#1103](https://github.com/MWBMPartners/iHymns/issues/1103) | Industry ID lookups (ISWC/ISRC/IPI) + MusicBrainz enrichment + API (#1090 P6) | Songs and people carry industry identifier numbers, filled in from MusicBrainz. |
| [#1105](https://github.com/MWBMPartners/iHymns/issues/1105) | Corpus Quality Linter + public submit-a-correction path (#1090 P8) | Mistakes in songs are found and listed, and anyone can suggest a correction. |
| [#1107](https://github.com/MWBMPartners/iHymns/issues/1107) | Annotation voting — sort-only, never auto-publish (#1090 P10) | People can vote on song notes to show reviewers which to check first. |
| [#1108](https://github.com/MWBMPartners/iHymns/issues/1108) | Semantic search over song embeddings (#1090 P11) | "Songs like this" and search by meaning. |
| [#1112](https://github.com/MWBMPartners/iHymns/issues/1112) | Scripture cross-reference index (tblSongScriptureRefs, OSIS) — owner-confirmed | Find songs by Bible passage. |
| [#1113](https://github.com/MWBMPartners/iHymns/issues/1113) | Topical / liturgical taxonomy + 'this week' calendar panel | Browse by church season or occasion, with a "this week" panel. |
| [#1114](https://github.com/MWBMPartners/iHymns/issues/1114) | Lectionary mapping (RCL → readings → hymns via scripture index) | Hymns suggested for this Sunday's readings. |
| [#1118](https://github.com/MWBMPartners/iHymns/issues/1118) | Rehearsal mode — audio-synced highlight + A/B loop + slow tempo | Practise a hymn with highlighted words, a repeating section and a slower speed. |
| [#1119](https://github.com/MWBMPartners/iHymns/issues/1119) | Hymn-story / author-context devotional layer | Read the story behind a hymn and its writers. |
| [#1128](https://github.com/MWBMPartners/iHymns/issues/1128) | Hymnary.org + CCLI SongSelect enrichment | Richer song details such as metre, tune and licence number. |
| [#1155](https://github.com/MWBMPartners/iHymns/issues/1155) | Link sheet music to the right level — tune / work / song / arrangement (FRBR score-attach model) | Sheet music attached to the right thing, so one score serves every copy of a tune. |
| [#1221](https://github.com/MWBMPartners/iHymns/issues/1221) | Duplicate detection — deferred signal/UX enhancements (for consideration) | Better spotting of duplicate songs. |
| [#1260](https://github.com/MWBMPartners/iHymns/issues/1260) | Data-cleanup epic: collapse scraped repeat-refrains + triage mis-parsed sections (re-opens pure-C) | Cleaner songs, without the same chorus repeated needlessly. |
| [#1346](https://github.com/MWBMPartners/iHymns/issues/1346) | Extend the permalink-redirect pattern to Works / Credit-People / Tunes (lower priority) | Old links to works, people and tunes still lead somewhere. |
| [#1376](https://github.com/MWBMPartners/iHymns/issues/1376) | SOTD phase 2: full per-country civic observances + offset-based hemisphere | Song of the Day follows national days and your half of the world. |
| [#1461](https://github.com/MWBMPartners/iHymns/issues/1461) | Web: add /compare/&lt;SongIdA&gt;/&lt;SongIdB&gt; route + AASA entry (backend half of #1455) | A web link that shows two songs side by side. |
| [#1726](https://github.com/MWBMPartners/iHymns/issues/1726) | IntAppsAPI A: verify gateway liveness and register the ihymns app (BLOCKING prerequisite) | Nothing you would see: a first check before linking to the owner's shared service gateway. |
| [#1738](https://github.com/MWBMPartners/iHymns/issues/1738) | Owner decision: may curator-entered name parts UPDATE an existing tblCreditPeople row? | A decision on whether an editor's spelling of a person's name replaces the stored one. |
| [#1760](https://github.com/MWBMPartners/iHymns/issues/1760) | Mirror MeedyaSuite-core's identifier_types registry as the upstream source for iHymns's identifier vocabulary (+ sync guard) — for consideration | Nothing you would see: identifier types shared with another of the owner's projects. |
| [#1793](https://github.com/MWBMPartners/iHymns/issues/1793) | Duplicate-song (#1783) — deferred follow-ups (for consideration) | A copied song keeps a few more details. |
| [#1801](https://github.com/MWBMPartners/iHymns/issues/1801) | Consider unifying the two musician dedup surfaces (bulk-promote + musician-duplicates) | One place instead of two for tidying duplicate musicians. |
| [#1807](https://github.com/MWBMPartners/iHymns/issues/1807) | Add a generated TitleSortKey column so search's SQL ORDER BY becomes article-aware | Search results sort titles ignoring "The" and "A". |
| [#1848](https://github.com/MWBMPartners/iHymns/issues/1848) | Adopt musicianReapOrphanedAutoRow on the whole-song save + revision-restore rename paths | Fewer leftover empty musician entries. |
| [#1895](https://github.com/MWBMPartners/iHymns/issues/1895) | #43 follow-up: converge Songbook Publisher create/edit picker asymmetry (from #1865) | The songbook publisher field behaves the same when adding and editing. |
| [#1903](https://github.com/MWBMPartners/iHymns/issues/1903) | Search follow-ups (post-#1039 fold-aware search) — for consideration | Search also finds other words with the same meaning, such as Saviour and Savior. |
| [#1910](https://github.com/MWBMPartners/iHymns/issues/1910) | Line-grain source provenance (tblLyricLineSourceWork) — deferred in #1860 §6 | A single line can be credited to the hymn it came from. |
| [#1931](https://github.com/MWBMPartners/iHymns/issues/1931) | Paginate/virtualise the /tag/&lt;slug&gt; song list for very large themes | Very large theme pages load faster. |
| [#1932](https://github.com/MWBMPartners/iHymns/issues/1932) | /themes: an optional grouped-by-parent (category) browse view | Browse themes grouped by category. |
| [#1935](https://github.com/MWBMPartners/iHymns/issues/1935) | Revision blame/revert (#1122): extend to structured groups (sections, credits, tags, links) | See who changed a section, credit or link, and undo it. |
| [#2460](https://github.com/MWBMPartners/iHymns/issues/2460) | Scripture references have no editor or importer writing them | Editors can add Bible references to a song. |
