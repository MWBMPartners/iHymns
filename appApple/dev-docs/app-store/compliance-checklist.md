# App Review Guidelines compliance checklist

Issue #2276 · Decisions D-013 to D-017. Method: the store text and review notes were written from the Swift screens and the website, then checked against each guideline below. **"Met" means the text or the source does it; nothing was run on a device or sent to Apple** (no build, screenshot or upload in this task). Re-read the current guideline text at https://developer.apple.com/app-store/review/guidelines/ before each submission (NOT RUN: not fetched here).

## Owner rule D-017: public-domain songs only (blocks submission)

| Item | How it is met | Could NOT be verified |
|---|---|---|
| Store apps show only confirmed public-domain songs | The store text calls the app "public-domain hymns", says it excludes songs still under copyright, and mentions no CCLI, licensed or modern worship songs. Review notes say the same and tell the owner not to submit before #2280. | **The app does not yet enforce it.** Today a Release build reads the whole live catalogue (`IHAPI/APIEnvironment.swift`). Until #2280 (store builds send a "public-domain only" setting; server enforces it on every app endpoint; apps cache nothing else) is built and checked on a real build, the store text would be untrue. Do not submit before then. Screenshots (#2275) must use confirmed public-domain songs. |

## 1. Safety

| Item | How it is met | Could NOT be verified |
|---|---|---|
| 1.1 Objectionable content | Old public-domain hymn texts; nothing user-written shown to others. | Every song was not read. |
| 1.2 User-generated content | None shown to others. Song requests go to curators; live codes show the leader's catalogue songs. | "Go Live" read in code, not run. |
| 1.5 Developer information | Support URL https://ihymns.app/help; privacy URL set. | The help page's contact route on the live site was not checked. |
| 1.6 Data security | HTTPS only; Keychain custody for sign-in. | No security test here. |

## 2. Performance

| Item | How it is met | Could NOT be verified |
|---|---|---|
| 2.1 Completeness, demo account | Review notes with sign-in placeholders (CREATE BEFORE SUBMIT). | The review account does not exist; the human-check exemption is not set. |
| 2.1 / 2.3 Placeholder content | Placeholder widget removed (a992049c). Script bans "lorem", "TODO", "placeholder", "coming soon". | `PhaseZeroSkeletonView.swift` exists in source: check it cannot be reached in Release. No screens viewed. |
| 2.3 Accurate metadata | Each claim maps to a screen (list below). | Screenshots are #2275 and not made. |
| 2.3.1 No other platforms, price or test-channel words | Script bans other platform names, "free", "beta", "alpha", "TestFlight". | |
| 2.3.8 Age rating | `age-rating-answers.md`, aim 4+. | Live questionnaire not read. |
| 2.5.1 Public APIs only | Apple frameworks only (SwiftUI, WatchConnectivity, ActivityKit, Network). | No binary scan. |
| 2.5.4 Background modes | Audio mode justified by real playback (audit). | |

## 3. Business

| Item | How it is met | Could NOT be verified |
|---|---|---|
| 3.1 / 3.1.1 Payments | No purchases, subscriptions, donations or StoreKit; the text mentions no price or payment. | "Find This Elsewhere" links come from the server and may include music-store "buy" links. Linking out is allowed, but confirm none is presented as a way to buy iHymns content. |
| 3.2 Other business models | No ads, no rewards. | |

## 4. Design

| Item | How it is met | Could NOT be verified |
|---|---|---|
| 4.0 / 4.2 Quality and minimum functionality | Native SwiftUI reader with search, offline, setlists, live. | No screens viewed. |
| 4.1 Copycats | Own name; icon derived from the web icon (D-014). | |
| 4.2.3 Standalone | Works without a companion; the Watch app needs the iPhone (companion key added). | Not archive-tested. |
| 4.5.4 Push | No notification permission prompt exists in code; Live Activity push only. | Not run with real push. |
| 4.8 Login services | Own username/password or emailed code only; no outside login, so Sign in with Apple is not required. | |

## 5. Legal

| Item | How it is met | Could NOT be verified |
|---|---|---|
| 5.1.1(i) Privacy policy | https://ihymns.app/privacy in App Store Connect and in-app (Legal). | Policy text not re-read against `app-privacy-answers.md`. |
| 5.1.1(ii) Consent | Usage analytics off by default; explicit switch. | |
| 5.1.1(iii) Minimisation | Browsing needs no account. | |
| 5.1.1(v) Account deletion | In app: Settings > Account > Delete Account; asks for password or emailed code, then deletes. Review notes say where. | Not run against the live server; the review account must be deletable or a spare one given. |
| 5.1.2 Data sharing | No third-party sharing, no tracking; App Privacy answers mirror the manifests. | Not run through Xcode's Privacy Report; "User ID" row open (see `app-privacy-answers.md`). |
| 5.2 Intellectual property | Public-domain hymns only (D-017, once #2280 is done); no claim of affiliation with churches, publishers or licensing bodies; no brand names in the text. | Public-domain status of each song is the server data's claim, not checked here. |

## Feature evidence (text claim → source)

Browse, search, language filter: `OnboardingPage.swift`, `HelpView.swift`, `CatalogueListView.swift`. Song of the Day: `SongOfTheDayHeroCard.swift`. Compare, writers, works: `SongComparisonView.swift`, `CreditPersonDetailView.swift`, `WorkDetailView.swift`. Text size, chords, audio, sheet music: `SongDetailToolbar.swift`, `SongMediaSection.swift`, `SheetMusicView.swift`. Theme, colour-vision, dyslexia: `SettingsView.swift`. Favourites, setlists, share: `FavoritesView.swift`, `SetlistsView.swift`, `SetlistDetailView.swift`. Offline: `OfflineStorageView.swift`. Live: `LiveHubView.swift`, `LiveJoinSheet.swift`, `LiveHostControlsView.swift`. Apple TV and remote: `TVRootView.swift`, `RemoteControlView.swift`. Watch remote: `WatchRelay/WatchRemoteView.swift`. Siri and Shortcuts: `AppIntents/`. Sign-in and deletion: `LoginView.swift`, `AccountView.swift`, `AccountDeleteView.swift`. Analytics off by default: `IHSettingsStore.swift:94-95`.

## Left out of the store text on purpose

"Free", Sign in with Apple (README mentions it; no code exists), CCLI and other brand names, copyright or licensing talk (D-017), song and language counts, Dynamic Island, Home Screen widgets (only a Live Activity remains), practice mode (web only).

## NOT RUN (summary)

No build, simulator run, screenshot or App Store Connect check. Whether the Release build reaches the intended server, whether Mac, Vision and TV pass Apple's checks, and the live age-rating form are untested.
