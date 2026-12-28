# Website links open in the iHymns app (#2396), and the screens they open (#2397)

Written 2026-12-28 by an Opus planning agent, from the code at `bef62826` and read-only checks of the live sites. **Status: plan only.** Nothing was built, no test was run and nothing was tried on a device.

Decisions followed, not re-asked: D-013 and D-015 (which build goes to whom, and which server it uses), D-017 to D-020 (public-domain rule), D-028 (web, then Apple, then Android), D-040 (tests never touch the Keychain), D-070 (large screens), D-100 (Codex review at the end of the queue).

**In short:** much of this exists. The four working sites already publish a correct Apple permission file, and the app already lists those four sites. It still fails for many real links, because **the app does not understand the song address that the website's own Share button makes** (`/song/9GNCSBM34K`). Songbook series and collections have **no public web page and no API action**, so those must be made on the web first. `rc.ihymns.app` does not exist on the internet yet.

## 1. Words used here

- **Universal Link**: Apple's way for a tapped `https://` link to open an app instead of the browser. **App Link**: the same idea on Android.
- **Permission file**: a small file each site serves that says which app may open which addresses. Apple's is `/.well-known/apple-app-site-association` ("AASA"); Android's is `/.well-known/assetlinks.json`.
- **App's site list**: the matching list inside the app (Apple calls it Associated Domains). A link opens the app only if both sides agree.
- **Link reader**: the app code that turns an address into a screen (`DeepLinkRouter` in `IHAppSupport/DeepLink.swift`).
- **Song number id / permanent id**: `CP-0117`, and the short random `9GNCSBM34K` that survives renumbering. The website accepts both.
- **Restricted reader**: someone who may see only songs a person has confirmed as public domain (rule #57).

## 2. How Apple's links behave (facts that limit what we can promise)

From Apple's documentation, including technical note TN3155:

- **Typing or pasting an address into Safari's address bar never opens the app.** Safari can show an "Open" banner instead. Tapping a link on a page of the *same* site also stays in Safari. Links tapped in Messages, Mail, Notes and most apps do open the app. Some other browsers do not support this at all.
- If the app is not installed, the website opens as normal. Nothing needs building for that.
- A person can choose "open in browser" by pressing and holding a link; the device remembers it.
- The permission file must be served directly. Apple does not follow redirects for it.
- Apple keeps its own copy, refreshed within about a day. Devices read that copy when the app is installed and then about weekly, so a change can take **a week or more** to reach an installed app. Reinstalling is quickest. For development builds only, adding `?mode=developer` to a site in the app's list skips Apple's copy.
- Alpha, beta, release-candidate and App Store builds are all the same app (`app.ihymns`), so a device holds one of them. **Every build must therefore list every site.** The app loads the song from *its own* server (D-015), whichever site the link names. The sites share one database, so it is the same song.

## 3. What was checked on the live sites (2026-12-28)

| Check | ihymns.app | www | beta | dev | rc |
|---|---|---|---|---|---|
| Permission file: 200, JSON, real team id `Y5XK559SV9`, no redirect | pass | pass | pass | pass | **fail: no such address** |
| Apple's stored copy is the same | pass | pass | pass | pass | **fail: 404** |
| Android file | placeholder text | placeholder text | empty | empty | none |

So `apple_team_id` is already right on every site that exists. The channel gate, maintenance page and "hide from search engines" setting do not touch the file.

**The owner's three examples (CP-0117, JP-0327, MP-0965) are not confirmed as public domain.** Asked the way a signed-out store app asks, dev and beta answer "not found" for all three. Production still sends the words (checked for all three), so it does not apply the rule yet. So with a store build and nobody signed in, these links will open the app and show "Song not available". That follows D-018. See question 2.

## 4. Every kind of link: what works and what does not

"Permission" = listed in Apple's file. "Reader" = the app understands it. This is from reading the code.

| Address | Web | Permission | Reader | Native screen |
|---|---|---|---|---|
| `/song/CP-0117` | yes | yes | yes | yes |
| `/song/9GNCSBM34K` (what Share makes) | yes | yes | **no** | yes |
| `/song/` with odd ids (`Misc-msjhxaw5i048`; 11 of 16,089 songs) or an internal "IL" id | yes | yes | **no** | yes |
| `/song/cp-117` (small letters, short number) | yes | yes | yes, but treated as a different song from `CP-0117` | yes |
| `/song/CP-0117/anything` | yes | yes | **no** | yes |
| `/songbook/CP`, `/songbooks` | yes | yes | yes | yes |
| `/songbook/CIS1908`, `/songbook/SOF1` (digits) | yes | yes | **no** | yes |
| `/musician/<name>`, `/person/<name>` | yes | yes | yes | yes, basic |
| `/people/<name>`, `/writer/<name>` (old forms) | yes | **no** | **no** | yes, basic |
| `/work/<name>` | yes | yes | yes | yes, basic |
| `/works/<name>` | yes | **no** | **no** | yes, basic |
| `/tune/<name>` | yes | **no** | **no** | **none** |
| `/series/<name>` | **no page** | **no** | **no** | **none** |
| `/collection/<name>` | **no page** | **no** | **no** | **none** |
| `/setlist/shared/<id>` | yes | yes | only ids using 0-9 and a-f | yes |
| `/setlists/shared/<id>` | yes | **no** | **no** | yes |
| `/isrc/`, `/iswc/`, `/ccli/`, `/ipi/`, `/isni/`, `/bowi/` lookups | yes | **no** | **no** | song, work or musician |
| `/live/...`, `/?page=...` | not real pages | **yes** | **no** | app opens, then bounces to the browser |
| `/publisher/`, `/tag/`, `/profile/`, `/manage/` | yes | no | no | stays on the website |

## 5. Gaps found

Paths: `web/` = `appWeb/public_html/`, `kit/` = `appApple/Packages/iHymnsKit/Sources/`. Line numbers are as of `bef62826`.

1. **Permanent song ids are rejected** (`kit/IHModels/SongID.swift`: letters, dash, digits only), while the site shares them (`web/js/modules/share.js` ~58) and accepts them (`web/index.php:388`). **This is the biggest fault.**
2. **rc is missing** from both app site lists (`appApple/Apps/iHymns/Generated/iHymns.entitlements`, `iHymns-macOS.entitlements`), the reader (`DeepLink.swift` ~161), and the site's own host lists (`web/includes/config.php:582`, `web/includes/webhooks.php:97`). `ihymns_environment()` and `deploy.yml` do not know rc either (#2279).
3. **Songbook and shared-set-list patterns are too narrow** in the reader (section 4).
4. **Apple's file claims links the app cannot open** (`/live/*`, `/?page=`) and omits ones it should.
5. **A database fault can publish a wrong file.** With no team id available it answers "200 OK" with the made-up id `TEAMID` (`.well-known/apple-app-site-association.php` ~95). Apple could store that and break links for new installs.
6. **The file mixes Apple's old and new formats** (`appID` beside `appIDs`, and an empty `apps`). Apple says not to. It also sends two conflicting cache instructions.
7. **The Safari banner passes only a path, not a full address** (`web/index.php:1154`), which the reader rejects. No code was found that updates it as someone moves around the site. It appears only once the App Store listing is verified.
8. **A hidden or missing song shows "Something went wrong (error 404)"** (`APIError+UserFacing.swift`), not the neutral "Song not available" that D-019 chose for set lists. No words leak.
9. **One odd song id can break a whole musician page:** `CreditPerson.songId` must be a strict `SongID`, and Charles Wesley's live data has `Misc-msjhxaw5i048`. The main song index skips such songs, so they are missing from the app.
10. **On iPhone and iPad only songs open in place;** every other link opens as a sheet over the app (`RootContainerView.swift:255`). `SectionRoute` has no musician, work, tune, series or collection.
11. **`assetlinks.json` is served as the wrong type** (`application/manifest+json`, `web/.htaccess:430`; Android requires `application/json`).
12. **Stale records:** #1757 says there is no tune action, but `api.php:1957` has one. #1758 recommended not adding the old address forms; the owner's request replaces that. `Provisioning-Runbook.md` still has old warnings about Apple's file.

## 6. Part A build order (#2396)

One commit per step, each with its tests. **Sonnet builds; Opus reviews the whole part** (Codex at the end of the queue, D-100).

- **A1. Link reader (Sonnet).** Accept every "yes" row of section 4 except series, collection and tune (Part B). Add a `SongLinkID` type for anything `/song/` accepts, ask `song_detail` with it, then use **the id the server returns** everywhere (favourites, saved copies, history), so `cp-117` and `CP-0117` are one song. If offline, look the permanent id up in the saved song index. Leave `SongID` itself strict. Lookup links use the existing `song_by_identifier` and `musician_by_identifier`. Anything not understood still opens the browser.
- **A2. rc everywhere (Sonnet).** Both app site lists, the reader, `config.php`, `webhooks.php`. It is harmless before rc exists. The rc server itself is #2279.
- **A3. "Song not available" screen (Sonnet).** 404: neutral, no title, no reason. 410: "This song has been removed." Offline: say so and offer Try Again. The buttons depend on question 2.
- **A4. Apple's file (Sonnet).** Add `/works/*`, `/people/*`, `/writer/*`, `/setlists/shared/*` and the six lookups. Narrow `/setlist/*` to `/setlist/shared/*`. Remove `/live/*` and `/?page=`. Use only the new format. Send one cache instruction. If the team id cannot be read, answer **503** so that Apple is not given a wrong file.
- **A5. Safari banner (Sonnet).** Full `https://` address, updated by the page router on every move, and only on pages the app can open.
- **A6. Android file (Sonnet).** Serve it as `application/json` and keep it empty (`[]`) until the Android app has a signing key. Real Android links come with that app (D-028).
- **A7. Guards (Sonnet; Opus checks each can fail).** Lists come from the files, never typed twice:
  - both app site lists, the reader and the server's host list are the same set;
  - every address in Apple's file is understood by the reader, and every one the reader understands is in the file, using one shared examples file that both the PHP and Swift tests read;
  - the shape of Apple's file, and its team id against `DEVELOPMENT_TEAM` in `Config/Shared.xcconfig` (#1467);
  - 503 when the team id is missing; no redirect rule touches `/.well-known/`.
- **A8. Records (Sonnet).** `CHANGELOG.md`, the Apple change log (D-090), `WHATS-NEW.md`, help, the runbook, and #1757, #1758, #1467.

**Order matters:** the app must understand an address *before* Apple's file claims it, or the app opens and immediately throws the person back to the browser. Release A1 to A3 in an app build first, then A4 on that channel's website.

## 6a. Testing links from an Xcode-installed build (Debug only)

An app installed straight from Xcode does not always see the website's link-permission file, because Apple keeps a saved copy of it for each website. To skip that saved copy, the **Debug** build uses its own permission lists, `appApple/Apps/iHymns/Generated/iHymns-Debug.entitlements` (iPhone, iPad) and `iHymns-macOS-Debug.entitlements` (Mac). They are copies of the normal lists with `?mode=developer` added to every `applinks:` line. Release, TestFlight and App Store builds still use the normal lists, which never carry that text. Guard: `tests/test-apple-debug-link-entitlements.js`.

To test on a real iPhone or iPad:

1. On the device: Settings > Developer > turn on **Associated Domains Development**. (The Developer menu appears once the device has been used with Xcode.)
2. Install the Debug build from Xcode. After the first time this change reaches your build, **delete the app and install it again** so Apple re-reads the permissions.
3. Open a link such as `https://ihymns.app/song/CP-0117` **from another app** (Notes or Messages). Typing it into Safari's address bar does not open the app; that is how Apple's links work.
4. Check the website's file claims the path: `https://ihymns.app/.well-known/apple-app-site-association` must list `/song/*` for `Y5XK559SV9.app.ihymns`.

## 7. Part B build order (#2397): the screens

What each screen needs, after checking `api.php`:

| Screen | Data today | Native today | To do |
|---|---|---|---|
| Musician | `musician` (`:2027`) | `CreditPersonDetailView`, titled "Person" | rename; add other names, places, links; survive odd song ids |
| Work | `work` (`:1926`) | `WorkDetailView` | make the tune a link; show the parts of a medley |
| Tune | `tune` (`:1957`) | none | new screen |
| Series | **none**; only a name and colour inside `songbooks` | none | new web page, action and screen |
| Collection | **none**; staff-only actions | none | new web page, action and screen |

- **B1. Series and collection pages and actions (Sonnet).** One shared PHP reader for each, used by both the web page and the API (rule #22). Addresses `/series/<name>` (promised in `schema.sql`) and `/collection/<name>` (the public word is "Collection", rule #24). API actions `songbook_series` and `collection`. Add them to the page router, titles, sitemap, search-visibility rule, `api-docs.yaml` and the reading limit. No database change is needed: both tables already have the short name used in the address.
- **B2. Public-domain rule (Sonnet builds, Opus checks).** Collection songs use the same checks as other public lists: not deleted, in a visible songbook, and `songAudienceSql()`. Counts are of songs this person can see, so a hidden song is not hinted at. `tune` already applies the stricter music rule, and `work` and `musician` already apply theirs. An unknown and a hidden collection both answer 404. Series list only visible songbooks.
- **B3. Shared Apple parts (Sonnet).** One details layout (heading, facts, links, song list) used by all five screens, and new `SectionRoute` cases so links **open in place** on iPhone and iPad, not as a sheet. Follow D-070: list beside details on large screens. Song rows skip a bad row instead of failing the page.
- **B4. Tune, Series and Collection screens; improve Musician and Work (Sonnet).** Also reachable by tapping: tune from a song or work, series from a songbook (joins the "i" button in #2377). Each has Share, which makes a normal `https://ihymns.app/...` link. Apple TV and Watch are not included: a link cannot sensibly be tapped there, and those apps claim no sites.
- **B5. Reader, then Apple's file (Sonnet)** for `/tune/*`, `/series/*`, `/collection/*`, in the order given in section 6. The A7 guards cover them automatically.
- **B6. Tests and records (Sonnet).** Server tests for a restricted reader, a licensed reader, a staff-only collection and a hidden songbook; Swift tests for reading each answer and each address. Run Swift only with `bash appApple/Scripts/swift-test-isolated.sh`.

**Suggested overall order:** A1, A2, A3 (the owner's three examples), then A4 to A8, then B1 to B6.

## 8. Settled from existing decisions and principles (not asked)

- All sites go in every build: the owner asked for it, and all builds share one app id.
- Lookup links (`/isrc/` and similar) are included: they are another form of a direct song, work or musician link.
- Publisher and theme links stay on the website: the owner's lists do not name them and no native screen exists. File an issue marked `for consideration`.
- Sharing saved passwords between website and app is a separate feature and is left out.
- Every collection already marked "public" gets a page, because that is what the setting says. They were never visible before, so the owner should look through the list first (section 9).

## 9. What needs the owner

1. **Apple Developer website:** Certificates, Identifiers & Profiles > Identifiers > `app.ihymns` > check **Associated Domains** is ticked. If it was off, the signing profiles must be renewed, including the one for the Mac download. Not checked: it needs the owner's sign-in. The site names themselves are not entered there.
2. **rc.ihymns.app:** web address and hosting folder (#2279), then the deploy step. rc links cannot work until then.
3. **`/manage/configuration`:** nothing to change. The team id is correct on all four sites. Check rc once it exists.
4. **`/manage/catalogues`:** look through collections marked "public" before B1 reaches the main site.
5. **Moving the website changes to beta and main,** each by a pull request the owner approves. Each site serves its own copy of Apple's file.
6. **Device checks, all NOT RUN:**
   - [ ] Each of the three example links, from Messages, Mail and Notes, on each site
   - [ ] A link made by the website's Share button
   - [ ] App closed, app already open, app not installed (the website should open)
   - [ ] Signed out, and signed in with a licence
   - [ ] Typed into Safari (stays in Safari, as expected); banner, once the app is in the App Store
   - [ ] Another browser, for example Chrome
   - [ ] iPhone, iPad with two windows, Mac (App Store and download versions), Vision
   - [ ] One link for each row of section 4, with no bounce to the browser
   - [ ] Press and hold a link: both choices are offered
   - Helpful: Settings > Developer > Universal Links > Diagnostics on the device; `swcutil verify` on a Mac.

## 10. Questions for the owner (drafted)

**Q1. Who should be able to open a collection marked "Curated only"?**
Background: a collection is a hand-picked list of songs. On the admin page each one is marked "public", "curated" or "admin only". Collections have never had a public page, so "curated" has never had an effect. We are about to add pages, so it needs a meaning. Songs a person may not see stay hidden whichever you choose.
- **A. Staff only (recommended).** Visitors who open its link see "not found", as with "admin only". Nothing becomes public by surprise, and you can mark a collection "public" at any time.
- **B. Anyone with the link.** The page opens from a link, but iHymns does not list it and asks search engines not to. Good for sharing quietly, but somebody could guess the address.
- **C. Everyone.** The same as "public". Simple, but the word "curated" then does nothing.

*Why A:* the label reads as "for curators only", and opening something up later is easier than taking it back.

**Q2. When someone taps a link to a song they are not allowed to see, what should the app offer?**
Background: the App Store app shows people who are not signed in only songs confirmed as public domain (your earlier decisions D-017 and D-018). Your three example songs are not confirmed, so for those people each link will open the app but not the song. People signed in with a suitable licence, such as CCLI, will see it. The app will never show the title or the reason.
- **A. "Song not available", with a Sign In button when nobody is signed in (recommended).** A licensed person can sign in and go straight to the song.
- **B. "Song not available" and nothing else.** The most cautious for Apple's review, but a licensed person who is signed out gets no hint of what to do.
- **C. As A, plus "Open on the website".** This helps where the website shows more than the app. But the app would then be pointing people, including Apple's reviewer, to words it is meant to hold back.

*Why A:* it helps the people who are entitled to the song, without hinting that hidden songs exist or sending anyone around the rule.
