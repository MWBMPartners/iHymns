# Full admin analytics, without watching individuals (#2398)

**Status:** plan only, 28 December 2026. Written from the code. Nothing was built, run against a database or measured on a live site.
**Joins up:** #945 (older, larger wish list), #1023 (errors and speed), #1459 (what an event may carry), #1456 (personal stats stay on the device), #201 (Android, last by D-028).
**Decisions followed:** D-015 (privacy answers say what is really sent), D-017 to D-020 (public-domain rule), D-026 (times shown in local time), D-028 (web, then Apple, then Android). No earlier decision covers consent for our own analytics, the country source or how long logs are kept, so those are asked in section 9.

## Words used here
- **Event:** one short note that something happened, such as "a song was opened". **Visit:** one spell of using iHymns, from opening it to leaving it.
- **Daily totals (roll-up):** each night the events are added up into a small table of counts; reports read only that table. **Permission (consent):** the person says yes first. **Opt-out:** it happens unless the person switches it off. **Country file:** a file on our own server that says which country a block of internet (IP) addresses belongs to.
- **GA:** Google Analytics. **Funnel:** how many visits get from one step to the next. **Cohort:** everyone who first came in the same week.
- **Small-number rule:** a count that is too small is not shown, because it could point at one person.

## 1. What exists today
| What | Where | Notes |
|---|---|---|
| The page: top 15 songs, songbooks, searches, searches with no result, 4 totals, 7/30/90 days, CSV | `appWeb/public_html/manage/analytics.php` (377 lines) | No charts, comparison, filters or sortable tables |
| Song opens | `tblSongHistory`, written by `song_view` (`api.php` about 12936) | Song, person if signed in, time; site and kind of app only where the new account sync is on |
| Words searched | `tblSearchQueries` (`api.php` 1221) | No person stored; kept for ever |
| Events from the Apple app | `tblAppAnalyticsEvents`, `analytics_ingest` (`api.php` about 16082, `includes/analytics_ingest.php`) | 4 events: screen, song, search count, offline save. No person, device or address. **No page shows them.** Deleted after 90 days |
| Every request | `tblActivityLog` (`includes/activity_log.php` 856) | Person, address, browser, referrer, time taken. An audit and fault-finding log, kept for ever unless a setting is filled in (`.sql/cleanup.php` 190) |
| Printing and projecting | `tblSongUsageEvents` (`includes/print_usage.php`) | Only for organisations with a live CCLI licence and songs with a CCLI number, so it is **not** a count of all use |
| Services and Live Follow | `tblLiveFollowSessions` | Rows are deleted about a day after they end, so history is lost |
| Set lists, sharing, dates | `tblUserSetlists`, `tblSharedSetlists`, `tblSetlistSchedule` | Good source for totals |
| Google, Microsoft, Plausible, Matomo, Fathom | `includes/config.php` 428, `index.php` 1323 | Code exists, every ID is empty, so **nothing is sent to any outside service** |
| Country, charts | `includes/ip_geolocation.php`; no chart library | Country is used only by the activity log. The country file it looks for (`appWeb/.geoip/`) and its reader are not in the repository |

**What people are told:** the privacy page (sections 2.1 to 2.5) says analytics are off by default, searches are counted without the person, and addresses are used "transiently". The Apple switch "Share Anonymous Usage Data" is off by default. The Apple privacy file declares email, saved content, song views and a device number.

### Faults to fix first, whatever is decided
1. **The request log goes further than the privacy page says.** It stores the full address line of each request, including typed search words, beside the signed-in person and their internet address (checked by running `activityLogScrubQuery()`: `q` is not blanked). Deleting an account later blanks the address and browser in those rows, but not the words. Blank search words and contact details in the log, and in the stored referrer, before anything else is built.
2. **The activity log page sends visitors' addresses to three outside lookup services** (`ip_geolocation.php` 279 to 291), one over an unencrypted link and whose free service is for non-commercial use only. None is named on the privacy page. Stop using them.
3. **Addresses and typed searches are kept with no end date** (`tblActivityLog`, `tblIpReputation`, `tblSearchQueries`).
4. **Today's totals mix the test sites and uploaded history into real use:** the page does not call `songHistoryCountableSql()`, which "Most popular" does.
5. **Unused outside-service code would break the rules if an ID were filled in:** Google loads for "Do Not Track" visitors without asking (`index.php` 1338); Matomo and Fathom load without asking; `analytics.js` starts from "yes".
6. `admin_analytics_searches` checks a role, not the `view_analytics` permission the page uses. The Apple event route allows 20 calls a minute per address, which a whole church on one connection shares.
7. The Apple app sends typed words to the server's search, which stores them. The privacy file does not declare "Search history"; check Apple's wording and add it if it applies. Missing documents the rules require: `docs/privacy/data-inventory.md` (B5) and `THIRD-PARTY-NOTICES.md` (B14).

## 2. What is missing
**New** = must start collecting. **Have** = can be worked out from what is stored. **Never** = will not be collected.

| Report | State | How |
|---|---|---|
| World regions and countries | New | Country worked out in memory when an event arrives; only the two-letter code is kept; world region from a fixed list. Never a town or precise place; a spare region column stays unused unless the owner asks |
| Phones, tablets, computers, TVs; system; browser; app version; installed web app | New | Short family names worked out from the browser's own label, which is then thrown away |
| User popularity: active and new accounts, growth, by kind of app | Have | Counts of accounts only. Read as "how popular iHymns is with people", never a ranking of people |
| New and returning visits, staying power by week (cohorts) | New | The device itself says "first used in week X, now in week Y". Needs permission. No ID is sent |
| Organisations: members, services run, songs shown, scheduled lists, prints | Have, plus New | Totals per organisation. Songs shown need one new server count, because the CCLI record is partial |
| Set lists: made, changed, shared, opened, played, dated; songs per list; most-used songs | Have, plus New for played | A song appears only when lists from enough different accounts hold it |
| Present and big screen: starts, length, songs shown, how it was connected, by app | New | Website Present, Service Projection, Apple TV, AirPlay, cable, Cast (#2393) |
| Where visitors come from (acquisition) | New | Only the other site's name, plus fixed campaign tags on our own links |
| Pages, first and last page, one-page visits; visits, length, pages per visit | New | Page **type** and public item ID, never the full address; one summary when the visit ends |
| Funnel: search, open, add to set list, present | New | The visit summary says which steps were reached, in order |
| Happening now (last 30 minutes) | New | Totals only |
| Songs, songbooks, musicians, works, themes, languages; top searches and searches with no result | Have | From song opens; only words used often enough |
| Errors and speed (#1023) | Have | Error share and typical, slow and slowest times, from the request log |
| Links into the app (#2396), shares, prints, exports, offline saves, audio, installs | New | One event each |
| Extra breakdowns (GA "custom dimensions") | Have | A fixed list in one file; a new one is one line, not a database change |
| Age, gender, interests, screen recordings, heat maps, following one person, advertising | Never | Using a hymn app can reveal religious belief, which UK and EU law protects specially |

## 3. Privacy basis
Read on 28 December 2026: the UK regulator's guidance (ICO, updated April 2026) lets a site count overall use without asking first if that is the only purpose, people are clearly told and there is a simple off switch; it does not allow following individuals. The French regulator has a similar rule and suggests keeping data 25 months at most. Other countries may be stricter, and the UK page did not confirm the date its rule takes effect, so check that in step 0. **This is not legal advice; the owner decides legal questions.**
1. **Basic counts** store and read nothing on the device for counting, and send no ID of any kind. **Return visits** need a first-use week kept on the device, so they always need permission. Question 2 decides the default for basic counts.
2. One Settings control on every app: **Off / Basic counts / Basic counts and return visits**. "Do Not Track" and "Global Privacy Control" (browser signals meaning "do not track me") count as Off. The control always exists; today the web one appears only when an outside service is set up. A past "yes" to an outside service is not a yes to this.
3. The internet address is used in memory to find the country, then dropped. **Not even a scrambled version is kept**, because a scrambled address still works as an ID. So we honestly count visits, not signed-out "people". Analytics must not use `ihymnsGeoLookup()`, which saves addresses in `tblIpReputation`.
4. **Small numbers:** any row under 10 visits (a setting, never below 5) joins "Other (small numbers)". If "Other" is itself too small, the next smallest row joins it, so nothing can be worked out by subtraction. Search words need 5 uses. The same rule covers tables, charts, CSV and the API. Filters may never combine more than country, kind of app and one other breakdown.
5. **How long:** events 30 days; daily totals 25 months, then monthly totals only; typed searches 90 days, with anything like an email address, phone number or long number dropped on arrival.
6. **Download and delete:** events and totals hold no person, so there is nothing to download or delete. Saved views belong to an administrator and follow the existing export and erasure map (rule 54).
7. **Organisations:** totals are about what the organisation did. "Active members" shows only from 5 members. No event carries an organisation, because a small church plus a country and device could point at one person.
8. **Before building:** a written risk assessment (a "DPIA", `docs/privacy/dpia-analytics.md`) for the owner to sign, needed because of the religious-belief point and possible use by children; and the data inventory.
9. **Documents that change with the code:** privacy page sections 2.1, 2.3, 2.4, 2.5, 3, 8 and 9; Settings text; help. Extend `test-privacy-page-promises.php` to compare the page's day counts and switch names with the real constants.
10. **Apple privacy answers:** product interaction is already declared. Review adding coarse location (country only), performance data and search history, all "not linked, not tracking", against Apple's wording on the day. No tracking prompt is needed.

## 4. Data model: one forward-looking batch
One migration, `migrate-analytics-expansion.php`: matching `schema.sql` in the same commit, one registry entry whose check covers every object, words not fixed lists (VARCHAR, never ENUM), every name in backticks, shared files found through `IHYMNS_INCLUDES_DIR`.
- **`tblAppAnalyticsEvents` gains** `EventKey` (random, one per event, unique, so a repeat send counts once), `OccurredOn` (date), `Channel`, `ClientKind` (browser, installed web app, app), `DeviceClass`, `OsFamily`, `OsMajor`, `BrowserFamily`, `AppVersion`, `CountryCode`, `RegionCode` (spare), `LanguageCode`, `ScreenKey`, `SongId`, `ReferrerDomain`, `Campaign`, `ValueInt`. Still no person, device, visit or organisation.
- **`tblAnalyticsTotals`**: `Grain` (day or month), `PeriodStart`, `Channel`, `Metric`, `Dimension`, `DimensionValue`, `Platform`, `CountryCode`, `EventCount`, `ValueSum`. All but the last two form the key; blanks are `''`, not NULL. A new report is a new value, not a new table.
- **`tblAnalyticsOrgTotals`**: the same shape with `OrgId`, removed with the organisation.
- **`tblAnalyticsSavedViews`** (person, name, filters, shared or not) and **`tblAnalyticsNotes`** (a date and a label such as "Launch day", drawn on charts). **`tblSearchQueries` gains** `Channel` and `Platform` only; the words are never stored beside a country.

**Nightly adding-up** (`includes/analytics_rollup.php`): one named lock; each of the last 8 days is rebuilt in one transaction, so running it twice is safe; events more than 7 days late are dropped; events are deleted only after their day is added up. It runs from a keyed web address like the account-deletion job. If that did not run, opening the page catches up a few days, within a time limit. A first run fills in past song opens and set lists, so the page is not empty on day one. Live sessions are counted as they start, because their rows vanish. **Never counted twice:** the song reports read `tblSongHistory` only. The `song_opened` event is used only for funnels.

## 5. One way of collecting, for every app
- **One list of events** in `includes/analytics_vocabulary.php`, each with the only details it may carry. This settles #1459 A2: an unknown detail is refused, and free text cannot be sent at all. The JavaScript, Swift and Kotlin lists are checked against it by a test.
- **Events:** the 4 of today, plus `visit_end`, `share`, `favourite_add`, `setlist_create`, `setlist_add_song`, `setlist_play`, `present_start`, `present_end`, `screen_connect`, `live_host`, `live_join`, `print`, `export`, `audio_play`, `app_install`, `account_created`, `link_opened`, `return_visit` and `load_time` (the last two only with permission).
- **`visit_end`** is worked out in memory: length band, pages band, first and last page type, steps reached. That gives visits, entry, exit and funnels with no ID.
- **One route:** the existing `analytics_ingest`, up to 50 events a call. When a page closes, browsers can only send without our usual safety header, so this action joins the short list that checks the sending site instead. The limit becomes generous per address, because a congregation shares one. Known robots are dropped. Staff devices do not send.
- **Offline:** basic counts wait in memory only. With permission, they use the existing saved queue (`js/modules/offline-queue.js`; a small file on Apple), 200 events or 7 days at most. Choosing Off empties it at once.
- `js/modules/analytics.js` becomes the one sender. Outside services stay unused, and their faults (section 1, item 5) are fixed or the code removed, following question 1.

## 6. The admin pages
**Menu inside Analytics:** Overview · Audience · Where from · Behaviour · Songs and songbooks · Search · Set lists · Present and big screen · Organisations · Devices · World map · Errors and speed.
- **Overview answers three questions:** is use growing, who and where, what needs attention (searches with no result, a rise in errors). Each total shows its change and a plain sentence, for example "Visits are up 12% on the 28 days before".
- **One bar on every page:** dates (7, 28, 90 days, 12 months, own dates), compare with the period before or last year, country, kind of app, songbook, language, site (live by default). It sits in the page address, so a view can be bookmarked or shared; a link's filters are always honoured (rule 33).
- **Charts:** Chart.js 4 (MIT licence, on the approved list), kept on our server with its fingerprint in `APP_CONFIG['libraries']`, loaded on these pages only. Lines for time, bars for ranking, no pies above 5 parts, never two scales on one chart. The map is a small fixed drawing made from `world-atlas` (ISC licence), coloured in steps, with a table beside it; no outside map service.
- **For everyone:** every chart has a heading, a one-sentence summary and a "Show as table" button. Points are reached with the arrow keys and read aloud. Colours come from one palette checked for light, dark, high-contrast and colour-blind modes, and lines also differ by dash and direct label. Nothing moves when reduced motion is on. Tables use `admin-table-responsive` and sortable headings (remove this page from the allow-list in `test-admin-tables-sortable.php`). Charts stack on phones. **Click to narrow:** choosing a country, day or device filters the page, with a removable label. **CSV:** any table, same filters and small-number rule, UTC labelled, through `ihymns_fputcsv()`. **Saved views and notes:** name a set of filters, share it with other administrators, mark a date.
- **Empty and small states say which it is:** "Nothing yet, counting began on 4 January", "Too few to show safely", "The nightly count last ran 3 days ago" or "This could not be loaded". A failed query never shows 0, as it does today.
- **Who sees what:** the site pages need `view_analytics`; errors also need `view_diagnostics`, as #1023 proposed. A separate page, `/manage/my-analytics`, shows an organisation's own administrators only their own organisation, built like `/manage/my-ccli-report` (membership decides, a forged number is refused, no site-wide query in its code). It uses a new `view_org_analytics` permission.
- **API:** `admin_analytics_report`, `org_analytics_report`, and saved-view and note actions, sharing one report file with the pages and listed in `api-docs.yaml`.

**Other ideas, not in this work (issues if wanted):** a weekly email summary; alerts when errors jump; a "songs people look for and we do not have" list that opens a new-song draft; a public "sung around the world this week" panel from the same safe totals.

## 7. Build order
| Step | What | Built by |
|---|---|---|
| 0 | Risk assessment, data inventory and notices file: Opus drafts, **the owner signs the assessment** | Opus |
| 1 | Section 1 faults 1, 2, 4, 5, 6; privacy page wording. Ships alone, first. Fault 3 deletes live data, so it waits for question 4 | Sonnet |
| 2 | Migration, event list, new checks in `analytics_ingest`, browser-label reader, small-number rule | Sonnet |
| 3 | Country file reader (`maxmind-db/reader`; confirm its licence first) and monthly update (question 3) | Sonnet |
| 4 | Nightly adding-up, first fill, deletion, keyed address | Sonnet |
| 5 | Web sender, Settings control, notice, offline waiting | Sonnet |
| 6 | Report file, API, Overview, Songs, Search, chart and table module | Sonnet |
| 7 | Audience, Where from, Behaviour, Devices, map, Errors and speed | Sonnet |
| 8 | Set lists, Present, Organisations, `/manage/my-analytics`, saved views, notes; then help, API description, changelogs, wiki (Haiku) | Sonnet |
| 9 | Apple: event list, Present and set-list events, saved queue, control wording, privacy file, all platforms | Sonnet |
| 10 | Android and Fire OS (#201), last | Sonnet |

Opus reviews after steps 1, 5, 8 and 9; the second tool reviews at the end of the queue (D-100). Steps 1 to 4 show nothing new to visitors. Step 5 is behind a per-site switch that starts off, so it can run on alpha first.

## 8. Tests, and what only a live site can prove
Each test finds what it checks from the code, is shown to fail by breaking the code, and names what it cannot see (rule 34).
- **`test-analytics-no-identity`:** the event and total tables have no person, device, visit or address column; no analytics file reads a sign-in or calls `ihymnsGeoLookup()`. **`test-activity-log-scrub`** (extended): search words, email addresses and similar are blanked in the address line and the referrer. Written first, shown failing on today's code.
- **`test-analytics-vocabulary`:** PHP, JavaScript, Swift and later Kotlin agree; every event has a sender and a report; unknown details are refused.
- **`test-analytics-small-numbers`:** table of cases including subtraction; every page, chart, CSV and API result passes through the one rule. **`test-analytics-rollup`** (real database): run twice, same totals; late events; no deletion before adding up; test sites kept apart.
- **`test-analytics-consent`:** every choice, Do Not Track, and Off emptying the queue; nothing written to the device without permission. **`test-org-analytics-scope`:** an organisation page cannot reach another organisation or a site-wide total.
- **Charts:** every chart has a table, name and summary; palette contrast is calculated; the library is pinned and fingerprinted. Existing checks for the schema, migrations, API coverage, gates, privacy page and responsive tables must pass.

**NOT RUN, needs the live site or real devices:** country accuracy; whether the site sits behind Cloudflare; speed on the shared server with real numbers (aim: pages under half a second); whether closing-page messages arrive from iPhone Safari; the nightly job; robots getting through; VoiceOver and NVDA on charts; Apple's review of the privacy answers.
**Known limits, to be stated on the page:** private networks (VPNs) show the wrong country; an iPad in Safari often says it is a Mac; blocked or switched-off visits are missing, so figures are a floor; signed-out people cannot be counted, only visits.

## 9. Questions for the owner
**1. Should iHymns do its own counting, or add an outside analytics service?** An outside service, such as Google Analytics, receives information about each visitor.
- **A. Our own only (recommended).** Everything in this plan, inside iHymns admin, with nothing about visitors sent to another company. The unused code for outside services is removed.
- **B. Our own, plus a switch for a privacy-focused service** (Plausible or Matomo), off to begin with. A second opinion on the figures, but another company to name on the privacy page and usually a fee.
- **C. Google Analytics as the main tool.** Most features and least building, but visitors must be asked first, many say no, Google receives data about people using a hymn app, and it cannot report on organisations or set lists properly.
- *Why A:* only our own counting can cover set lists, services and organisations, and it keeps a sensitive subject, people's worship, private. This would close the outside-service half of #945.

**2. How much may be counted before a person says yes?** "Basic counts" means totals such as "a phone in Kenya opened a song", with nothing saved on the device for counting and no ID. "Return visits" means the device remembers the week it first used iHymns, so you can see whether people come back.
- **A. Website: basic counts on, with a clear notice and an off switch; return visits only after a yes. Apps: ask once, off until the person agrees (recommended).** Good website figures from day one, and the Apple app keeps its present promise.
- **B. Ask first for everything, everywhere.** The most cautious in every country, but many people ignore the question, so countries and devices would be badly undercounted.
- **C. Basic counts on everywhere, apps included, with an off switch.** Fullest figures, but it changes what the Apple app promises today ("off by default") and may draw questions in Apple's review.
- *Why A:* it follows the UK guidance as read in December 2026 and gives useful figures. Some countries may be stricter, so the risk assessment you sign will say so plainly.

**3. Which country list should we use?** To say "Kenya" we look up the visitor's internet address in a list, then throw the address away. All these lists are approximate.
- **A. DB-IP Lite, a free file on our own server, refreshed monthly (recommended).** Needs a small "IP Geolocation by DB-IP" link on the pages that show countries. Its licence (Creative Commons Attribution) is not on your approved list, so this needs your yes.
- **B. MaxMind GeoLite2, also a free file on our server.** Well known, but it needs an account and a secret key, has its own contract, and old copies must be destroyed within 30 days of a new one.
- **C. Cloudflare's country label.** No file at all, but it works only if every site is behind Cloudflare, which has not been checked.
- *Why A:* no address leaves our server, no account, and the only duty is a link.

**4. How long should the detailed activity log keep internet addresses and typed searches?** The log records every request for security and fault-finding. Today it keeps full addresses, and the separate list of typed searches, for ever, while the privacy page says addresses are kept only as long as needed. Your choice also applies to old records, which cannot be brought back.
- **A. Blank addresses and browser details after 90 days; keep who changed what; delete typed searches after 90 days (recommended).** Admin history stays complete, and there are three months to look into a problem.
- **B. The same after 30 days.** More private, but a problem noticed late may be impossible to trace.
- **C. Keep everything for ever and change the privacy page to say so.** Best for investigations, hardest to justify to a regulator, and more to lose if data were ever stolen.
- *Why A:* it makes the privacy page true without losing the record of who edited songs. The length becomes a setting. A dry run shows how many records would change, and a backup is taken, before anything is removed.

**Settled from your stated principles, not your own decisions (say if any is wrong):** no lists or rankings of individual people; countries, not towns; small numbers hidden below 10, adjustable; events kept 30 days and daily totals 25 months; organisation administrators see only their own organisation; test sites kept out of the main figures; staff use not counted.

**Sources checked, 28 December 2026:** [ICO exceptions guidance](https://ico.org.uk/for-organisations/direct-marketing-and-privacy-and-electronic-communications/guidance-on-the-use-of-storage-and-access-technologies/what-are-the-exceptions/) · [CNIL audience measurement](https://www.cnil.fr/fr/cookies-solutions-pour-les-outils-de-mesure-daudience) · [DB-IP Lite](https://db-ip.com/db/lite.php) · [GeoLite2 agreement](https://www.maxmind.com/en/geolite2/eula) · [ip-api.com terms](https://ip-api.com/docs/legal). Library licences read from npm.
