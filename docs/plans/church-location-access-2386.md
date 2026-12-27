# Songs open by themselves at church: location access (#2386)

Written 2026-12-27 by an Opus planning agent from the real code. **Status: plan only.** Nothing was built or run.
Decisions followed, not re-asked: D-083, D-084 (this feature), D-017 to D-020 (public-domain rule), D-028 (Android last), D-030 (the Watch is a remote), D-081 (automatic offline words).

**In short:** most of the groundwork exists: churches already have buildings with a map point, a radius and service times, and a random "presence pass" already opens a licensed church's songs. This plan adds a second way to get that pass (being inside the circle), a tool so churches can set it up themselves, and the opening-times rules. The two largest gaps are that church admins cannot reach the buildings page today, and that nothing checks a church is genuine.

Words used here: **church** = an organisation in iHymns. **Pass** = the random code the server gives a device after it proves it is at a church (`tblServicePresence.PresenceToken`). **Restricted reader** = someone who may see only confirmed public-domain songs (rule #57).

## 1. What exists today

Paths are under `appWeb/public_html/` unless shown.

| Piece | Where | State |
|---|---|---|
| Buildings: point, **radius (0 to 50,000 m)**, time zone | `tblOrgVenues`; `includes/venue_admin.php`; `manage/venues.php` | Built. The radius is saved but no access check uses it |
| Service times: weekly, fortnightly, monthly, one-off, end date, skipped dates, own time zone | `tblOrgServiceSchedules` | Built. "When is the next one?" is worked out inside `manage/venues.php` (`venueNextOccurrences()`), so nothing else can use it. A fortnightly time with no start date matches **every** week |
| Who can edit them | `manage/venues.php` needs `manage_organisations` (iHymns admins only). The API (`org_admin_venue_save`, `org_admin_schedule_save` and the deletes) already allows a church's own admins | **Gap:** church admins have no page |
| The pass | `service_join` in `api.php`; `includes/service_mode.php` | Built, no account needed. Every pass must belong to a running live session, seen in the last 180 seconds |
| Pass opens songs | `serviceMode_presenceCcliNumber()`, asked by `content_access.php`, `access_context.php`, `pd_scope.php`, `licences.php`, `song_page_gating.php`, `print_usage.php`, `pages/song.php` | Built. Looks for a **CCLI** licence only |
| What each licence covers | `tblLicenceTypes.CoversJson`, `includes/licence_registry.php` | Built. CCLI: showing and printing words. MRL: sheet music and chords |
| Proof a church is genuine | `organisation_create`, `org_admin_licence_add` in `api.php` | **None.** Any signed-in person can create a church, become its owner and type a licence number |
| Address search | `js/modules/place-search.js`, `manage/places-api.php` (free Photon and Nominatim services) | Built. There is no map picture |
| Browser location | `.htaccess` sends `Permissions-Policy: ... geolocation=()` | **Blocked for the whole site.** Must become `geolocation=(self)` |
| Privacy page | `includes/pages/privacy.php` 2.7: "no location tracking ... not by your location" | Would become untrue |
| Apple | `APIClient.swift` sends the pass on every request; `AppRootViewModel+ContentScope.swift`; no location code or permission text; `appApple/dev-docs/app-store/app-privacy-answers.md` says location is not collected | Pass built, location not |
| Saved songs when access changes | `js/modules/content-scope.js`; Swift `ContentScope` | **Empties all saved songs** each time a reader changes between restricted and licensed. With location that would happen on arriving and on leaving every week |
| WebMS-Intra | Sibling checkout, read only, commit `7abcab30`: `web/_apps/calendar/export.php`, `web/_core/Ical.php` | Publishes public events as a standard calendar file: `/calendar/export?all=1` or `?series=N`, with time zones, repeats and skipped dates. **NOT VERIFIED** on a running site |

The feature shows a difference only where songs are being held back: where the public-domain rule applies (a ticked channel or a store app) or `content_gating_enabled` is on.

## 2. Design

**Boundary: a circle.** Point plus radius, 50 to 500 m, suggested 150 m. A drawn outline would look exact but be no better: indoors a phone is often tens of metres out, and we round the position too. A church with two sites adds two buildings. `BoundaryJson` is reserved for an outline later. The editor offers address search (existing), "Use where I am now", the numbers, and a small map showing the circle. The map uses Leaflet (BSD-2 licence, copied into our site, pinned like our other libraries) with OpenStreetMap pictures, on this admin page only, with their credit shown. OpenStreetMap may withdraw access, so everything must work without the map.

**The check** (`location_access_check`, POST, no sign-in sent):
1. The device rounds its position to three decimal places (moves it by up to about 65 m) and sends it with how accurate the phone says it is. Fewer decimals would mean about 1 km, too rough for a building.
2. The server refuses a reading worse than 200 m ("not exact enough, use the code"). Otherwise it finds open churches where distance is at most radius + 65 m + the phone's own error (counted up to 50 m). If several match, the nearest wins.
3. It answers with a pass, the church's name and when to check again, or a reason word: `outside`, `closed` (with next opening), `not_exact`, `unavailable`. It never returns distances or boundaries.

**One unlock path.** `tblServicePresence` gains `Source` (`code` or `location`) and `SessionId` may be empty. `serviceMode_presenceCcliNumber()` stays the only judge and gains one branch for location passes. On every request that branch re-reads that the building and church are active, location is on, approval stands (question 1) and the licence is live, so switching off takes effect at once. Channel filtering (rule #26) stays. The church-licence test already repeated in that function becomes one shared helper. If a person also types the live code, the code pass wins, and the location check does not replace it while the service runs.

**How long a pass lasts.** 20 minutes, or the end of opening time plus its margin if sooner. While the app is on screen it checks again every 10 minutes and on return to the app. A clear "outside" ends the pass at once; a failed reading lets it run out. To avoid flicker at the edge, renewal allows 50 m more than arrival. Words already on screen stay until the reader leaves that song.

**No background use.** One reading at a time, medium accuracy, only while the app is open. Never "Always" permission.

**Songs opened by a pass are never kept.** The server marks those songs `temporary`, and web, Apple and automatic offline words (D-081) do not save them. `contentScope` goes back to describing the account only, with a separate `temporaryAccess` field for the pass, so arriving or leaving no longer empties a person's saved songs. When a pass ends, lists reload and temporary songs leave memory. This covers code passes too.

**Privacy.** Being at a church can reveal a person's religion, which the law treats as sensitive. So:
- The position is used once in memory, never written to the database, logs, activity log or error text. It is sent by POST so it cannot land in a web address.
- A location pass holds the building, times and a random value, **not** the device id or account. It is deleted within an hour of ending.
- Location checks do not call `logActivity()`, which stores the network address and account.
- Limits follow `service_join`: only failed checks count, keyed by a hashed network address, so a congregation sharing one connection is never blocked.

**Faking.** A phone's position can be faked and a one-time number would not stop that, so we add none and say so plainly to churches. What limits harm: short passes, the 500 m cap, church opt-in, approval, and off switches for the church, iHymns admins and each channel (`location_access_channels`, default none, fails closed).

**Opening times (D-084).** Each building has `LocationHours`: `always` (default) or `times`. Choosing `times` is refused until at least one future time exists; deleting the last one is refused until the church adds another or returns to `always`. If all times have passed, it stays closed and the page says why. The existing times table is reused:
- Repeating times as today, plus ticking several days at once and a `Purpose` of `service` or `opening`, so weekday opening hours do not clutter "Start service".
- "Cancel this date" adds a skipped date. "Change this date" adds the skipped date plus a one-off time linked to it. "Extra date" is a one-off.
- Margins before and after, 15 minutes each by default, 0 to 60.
- The next-date rules move to a shared `includes/venue_schedule.php`, worked out in the building's time zone so clock changes are right, including services that pass midnight. Fortnightly times must have a start date.

**WebMS-Intra.** The church pastes its public calendar link into a "Bring times in from a calendar" box; any standard calendar link works, not only WebMS-Intra. It picks which event titles count and sees a preview before saving. We store dated one-off times for the next 60 days (`Source` = `calendar`, with the event's own id so repeats do not double up), refreshed daily and by an "Update now" button. Hand-entered times are never touched. If a refresh fails, the last good dates stay and the page shows a warning. Links go through `network_guard.php`. Personal WebMS-Intra links (`/calendar.ics?token=`) are refused because they hold private events.

**What people see.** No question at launch. Where a song is unavailable, on the Live Service screen and in Settings there is "At church? Open songs here", shown only if a church on this site uses it. Tapping it explains, then the device asks. After that it works by itself, with an off switch in Settings kept on that device. A small line says "Songs opened by St Mary's". It works without an account, as the code does (D-019).
- Apple permission text: "iHymns checks whether you are at a church that shares its songs here. Your location is checked once each time and is not kept."
- If Precise Location is off, iPhone gives an area kilometres wide, so the app asks for one exact reading or offers the code.
- iPhone and iPad first. Mac, Apple TV and Watch keep the code; Mac becomes a follow-up issue. Android apps later use the same API.

**Church's agreement (stored with who, when and which wording):** "I confirm this circle covers only our building and grounds, that our licences allow songs to be shown there at the times we choose, and that we are responsible for this. I understand location is a convenience check: it can be faked, and people just outside may get in. We can switch it off or require the on-screen code at any time."

**Who sets it up.** `/manage/venues` opens to a church's own admins for their own churches only, using the same rules as My Organisations. The menu entry and page gate must match, and **every** list and save must check ownership, because today the page relies on admins only.

**Database, one migration, all additive** (mirrored in `schema.sql`; words stored as text, never fixed lists):
- `tblOrgVenues`: `AccessMode` (`code` default, `location`), `LocationHours`, `OpenBeforeMins`, `OpenAfterMins`, `LocationAckAt`, `LocationAckBy`, `LocationAckVersion`, `LocationApprovedAt`, `LocationApprovedBy`, `BoundaryJson`, and an index for finding nearby buildings.
- `tblOrgServiceSchedules`: `Purpose`, `Source`, `SourceRef`, unique per building, source and reference.
- `tblServicePresence`: `Source`; `SessionId` may be empty.
- New `tblOrgCalendarLinks`: building, link, title filter, last fetch, last result.

The two "who" columns link to people, so the data export and account deletion checks (rule #54) must cover them.

## 3. Build plan

Sonnet builds and Haiku does mechanical work, both at medium effort. Opus reviews at high effort, with Codex as the second reviewer. Each step is committed on its own.

| # | Step | Tier | Proof |
|---|---|---|---|
| 0 | Written privacy risk assessment (our privacy standard B5 requires it before building, because this touches religion) | Opus | The owner reads and accepts it |
| 1 | Migration, `schema.sql`, registry entry | Sonnet | Schema and registry guards; run twice on MariaDB |
| 2 | `includes/venue_schedule.php`; `venues.php` uses it with the same preview | Sonnet | Table of cases: both clock changes, past midnight, fortnightly, last Sunday, skipped, changed and extra dates |
| 3 | `includes/location_access.php` (distance, choice, pass), the new branch, shared licence helper, the answer to question 3, channel switch, clean-up | Sonnet | Real database: each condition switched off alone closes access; wrong channel refused; code passes unchanged |
| 4 | `temporary` and `temporaryAccess` on the server and web; pass songs never saved | Sonnet | Arrive and leave: saved public-domain songs remain, church songs are gone |
| 5 | **Opus review of 1 to 4** (security and privacy) | Opus | No serious finding left |
| 6 | `location_access_check`, header change, `api-docs.yaml` | Sonnet | A marker position is searched for in every table and log afterwards and must not appear; limits; a restricted reader outside gets nothing new |
| 7 | Venues page for church admins: agreement, circle, map, times editor, approval list; API twins for every action | Sonnet | API coverage and gate guards; an admin of church A cannot read or change church B |
| 8 | Website: `js/modules/location-access.js`, button, setting, "opened by" line | Sonnet | Node tests with a fake location; native-feel and polish guards |
| 9 | Calendar link: reader, preview, daily refresh | Sonnet | Sample files including WebMS-Intra's; private addresses refused; failed refresh keeps the last dates |
| 10 | Privacy page 2.7, help, terms, `WHATS-NEW.md`, `CHANGELOG.md`, wiki, rule #26 and the "never location" notes in code | Haiku; Sonnet for privacy text | `test-privacy-page-promises.php` ties the 20 minutes, one hour and button names to the code |
| 11 | **Opus review of 6 to 10**, then the owner ticks alpha | Opus | |
| 12 | Apple: location reader behind a protocol, screens, permission text, privacy file and store answers, review notes | Sonnet | Swift tests with a fake reader, only through `swift-test-isolated.sh --filter`; Apple native-feel guard |
| 13 | **Opus review of 12**; try on real phones at a real building | Opus, owner | Needs the owner |

Database tests: `docker start ihymns-test-mariadb`, then `IHYMNS_TEST_DSN="host=127.0.0.1;port=43811;user=root;pass="`. Every new guard is broken on purpose once to prove it can fail. No test touches the Keychain. Step 9 can be left out without holding up the rest. Step 12 waits for the Apple files another builder has open.

## 4. Owner questions

**Q1. Should iHymns staff approve each church before its location access goes live?**
*Why:* any signed-in person can create a church and type a licence number, and nothing checks either. With location, that could open copyrighted songs to everyone within 500 m of any spot, with nobody running a service.
- **A. Yes, once per church building.** The church sets everything up and sees "Waiting for approval". You approve from a list. Moving the point or enlarging the circle asks again. Churches wait for you.
- **B. No.** It works at once. A false church stays open until someone notices.

*Recommendation: A.* It is one tick per building, and it is the only real check that the church exists.

**Q2. Which iHymns plan must the church have?** "Basic" is the free plan and "Pro" is the paid one. A song licence such as CCLI (the common church licence for song words) is needed either way.
*Why:* you said the church must have an iHymns licence. The on-screen code asks for none today, and this decides whether location is a paid feature.
- **A. Either plan.** Any approved church can use it.
- **B. Pro only.** Small churches on the free plan keep the code.

*Recommendation: A.* It keeps location in line with the code, and you can move it to Pro later.

**Q3. Should visitors get only what the church's licences cover, or everything?** CCLI covers song words. Sheet music and chords need a separate music licence (MRL).
*Why:* today a pass from a church with only CCLI also opens the recordings, and on some settings the sheet music. Location would do that for many more people.
- **A. Only what is covered, for location and the code.** Words with CCLI, sheet music with MRL, recordings only with a licence that covers them. People joining by code at a CCLI-only church would lose recordings of copyrighted songs.
- **B. Everything, as the code does now.** Simpler for visitors, but churches may share things they have no licence for.

*Recommendation: A.* D-083 speaks of "the songs a church's licence covers", and the list of what each licence covers is already in the database.

**Q4. Should the first App Store version include location?**
*Why:* D-018 says not to mention non-public-domain songs during Apple's review. Apple requires every feature to be described to the reviewer, so location cannot be included quietly.
- **A. Website first, then an app update after the first approval.** Your internal alpha testers can have it sooner. App users use the code until then.
- **B. In the first version.** Everyone gets it at once, but the review notes must explain church licences, which goes against D-018 and could slow approval.

*Recommendation: A.* It keeps D-018 intact and lets the website prove the feature first.

**Settled from principles (easy to change):** circle, not outline; 50 to 500 m; 20-minute pass and 15-minute margins; no account needed; first use is a tap, then automatic; per-device setting; church admins manage their own buildings; calendar link pulled by iHymns; Leaflet with OpenStreetMap; iPhone and iPad before Mac; songs opened by a pass are never saved.

**NOT VERIFIED:** whether CCLI and MRL terms allow showing songs outside services, which the "always open" default permits (the church's agreement covers responsibility, but the terms were not read); WebMS-Intra links on a live site; how often Safari asks for permission again; real accuracy inside church buildings; how the daily clean-up job is scheduled on the server; whether Apple would count the short-lived building pass as collected location (plan: declare location, not linked to the person, to be safe).
