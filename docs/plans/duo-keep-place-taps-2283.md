# Plan: keep the song you TAPPED when an iPhone Duo opens or closes, and after a relaunch (#2283)

**Date:** 2026-12-22 · **Status:** built (see closing line) · **Carries out:** D-021 / D-022 (OD-2 "one adapting layout") and the owner's answer "Ask for a different design" to the question "only songs opened by a link are saved; accept?".
**Planned by:** Opus, high effort (Phase 2). **Built by:** Sonnet or Haiku as each step in section 7 says. **Reviews:** Opus plus Codex (rule A6).
**Parent plan:** `docs/plans/iphone-duo-2283.md` section 3.1.

---

## 1. The problem, in plain words

On iPhone and iPad the app is one tab container (`AdaptiveTabShell.swift`). Each list section (Home, Songbooks, Search, Favourites, Setlists) is a two-column split view: the list on one side, and on the other a "song side" that is a navigation stack bound to a saved path in `AppNavigationState.paths` (`AppNavigationState+Paths.swift`).

* A song opened by a **link, App Intent or Spotlight** goes through `AppNavigationState.open(_:in:)`, which writes the saved path. That survives the Duo opening and closing (seen in the UI test `testSongSurvivesOpeningAndClosing`).
* A song opened by **tapping a row in the list** does not. The row is a `NavigationLink(value:)` in the list column. Apple's documentation for `NavigationSplitView` says: *"Tapping or clicking a NavigationLink that appears in an earlier column sets the view that the stack displays over its root view."* So the split view swaps what the song side shows **by itself** and never writes our path (the builder tried and confirmed this; recorded in `docs/HANDOFF.md`). The tap even clears an earlier saved path (`testTappingAfterALinkShowsTheTappedSong` checks `depth 0`).
* Nothing is saved across a **relaunch** at all today (no `@SceneStorage`, no saved place).

The owner wants a tapped song to be kept exactly like a linked one: across closed ↔ open ↔ half-open, and after the app is closed and reopened.

**The root cause is that the app does not own the thing the user chose.** The fix in every design below is to make every tap in the list column go through state the app owns.

---

## 2. Facts this plan rests on

| Fact | Source |
|---|---|
| A link in an earlier column replaces what the later column's stack shows; a link in the same column pushes onto it. The link's value must have a matching `navigationDestination` in that stack. | [Apple doc] `NavigationSplitView` overview (developer.apple.com, fetched today) |
| A split view "coordinates with the List in its first column": selecting a row updates the detail, and "programmatic changes that you make to the selection property also affect both the list appearance and the presented detail view." | [Apple doc] `NavigationSplitView` |
| When narrow, the split view collapses into one stack and "shows the last column that displays useful information". `preferredCompactColumn` lets the app say which column is on top, and the back button changes it from `.detail` to `.sidebar`. | [Apple doc] `NavigationSplitView`, `init(columnVisibility:preferredCompactColumn:sidebar:detail:)` |
| Column visibility is ignored while collapsed. | [Apple doc] `NavigationSplitView` |
| Apple's own sample for this exact shape (selection in the sidebar, a `NavigationStack(path:)` in the detail, saved with `@SceneStorage` as encoded data) is "Bringing robust navigation structure to your SwiftUI app" (WWDC22). | [Apple doc] sample page (only its abstract could be read; the page is script-rendered) |
| Links **inside** the song side (a song in a songbook's song list, a related song, a work member, a set list entry) are in the same column as the stack, so they already push onto the saved path. Only the five list-column screens are affected. | Code: `SongbookSongsView.swift`, `SetlistDetailView.swift`, `RelatedSongsShelfView.swift`, `SongWorksSection.swift` are only ever shown on the song side |
| The five list-column screens and their links: `CatalogueListView` (a `List`, rows `NavigationLink(value: song.id)`), `FavoritesView` (a `List`, `NavigationLink(value: favorite.songId)`), `SetlistsView` (a `List`, `NavigationLink(value: setlist)`, with swipe-to-delete), `HomeView` (a `ScrollView` of cards: Song of the Day and Continue Reading are `NavigationLink(value: SongID)`; "Your Activity" and "Browse Songbooks" are view links `NavigationLink { … }`), `SongbooksView` (a `ScrollView` grid, `NavigationLink(value: book)`). | Code |
| `SongID`, `Songbook` and `Setlist` are already `Codable`. `SongPagerRequest` and `SongNavigationContext` are not (they are only `[SongID]` plus one `SongID`, so adding `Codable` is trivial). | Code: `IHModels/SongID.swift`, `Songbook.swift`, `Setlist.swift`, `IHFeatures/SongNavigationContext.swift` |
| The same list screens run on Mac and Vision inside a different 3-column split (`RootContainerView.splitView`) that must not change. | Code |
| Xcode's DocumentationSearch tool asked for approval in Xcode and was not usable here, so Apple pages were read from developer.apple.com's documentation data instead. | This session |

**Not verified (the spike in step 0 measures them before anything is built):** whether a selection set by a plain button (not a `List` row) shows the song side while collapsed once `preferredCompactColumn` is set to `.detail`; whether the split view changes `preferredCompactColumn` by itself when the Duo opens or closes; whether `@SceneStorage` survives an XCUITest "press Home, then terminate".

---

## 3. Three designs

### Design A (recommended): "the tapped item is the song side's starting screen" (Apple's selection pattern)

* Add one typed, saveable value for "what this section's song side is showing", and keep the existing `NavigationPath` only for screens pushed **on top of it**:

  ```swift
  // IHFeatures/SectionRoute.swift (new)
  public enum SectionRoute: Hashable, Codable, Sendable {
      case song(SongID)
      case pager(SongPagerRequest)     // a song inside a songbook or set list, swipeable
      case songbook(Songbook)
      case setlist(Setlist.ID)         // by id: the set list may have changed or been deleted
      case activity                    // Home's "Your Activity" card
      case songbooksBrowser            // Home's "Browse Songbooks" card
  }
  // AppNavigationState
  public var selection: [RootSection: SectionRoute] = [:]
  public var compactColumn: [RootSection: NavigationSplitViewColumn] = [:]
  ```

* The song side becomes `NavigationStack(path: pathBinding(for: section)) { routeRoot(selection[section]) }`, where `routeRoot` shows the chosen screen, or today's "Select a Song" placeholder when nothing is chosen. When the selection changes, the path on top is cleared (Apple's sample does the same), so a new tap never leaves an old pushed screen behind.
* **List screens** (Search, Favourites, Setlists) use `List(…, selection: $selection)` with rows `NavigationLink(value: SectionRoute.song(id))`. The split view then does its documented job: highlights the row on iPad and the open Duo, pushes the song when collapsed, and clears the selection when the reader taps Back.
* **Card and grid screens** (Home, Songbooks) cannot use list selection (they are not lists), so their tiles become a shared button that sets the selection **and** sets `compactColumn[section] = .detail`, which is bound to the split view's `preferredCompactColumn`. When the reader taps Back while collapsed, the split view sets it back to `.sidebar`; the shell then clears that section's selection (only when the change did not come from a width change; see step 0, fact 4).
* Links, App Intents and Spotlight call the same `show(_:in:)` that a tap does, so "linked" and "tapped" can never behave differently again.
* **Relaunch:** the whole place (selected section, each section's selection, and each section's path on top, best effort) is saved with `@SceneStorage` as encoded data and restored on first appearance (section 5).

| For | Against |
|---|---|
| Apple's documented pattern for exactly this case; the split view, not our code, keeps the choice across collapse and expand, which is what a Duo opening and closing is | Two kinds of list-column control (list selection, and a button for cards and tiles) |
| The chosen row is highlighted on iPad and the open Duo, as in Mail and Notes (today's sidebar links highlight; a pure-button design would lose that) | Back-while-collapsed for the card and tile screens relies on `preferredCompactColumn`, which the spike must confirm |
| The typed `SectionRoute` is easy to test, to save, to clear at sign-out and to check on restore | More files touched than design B (five list screens, the shell, the state) |
| Mac and Vision unchanged: the shared link view falls back to today's typed links there | |

### Design B: "every tap goes through the saved path" (the smallest change)

* Keep `paths` as the only record. Replace each list-column link with a shared `IHSectionLink` that, inside the iPhone/iPad shell, is a button calling `popToRoot(section)` then `open(value, in: section)` (exactly what a deep link does today, already proven by the UI test), and sets `compactColumn = .detail`. Outside the shell (Mac, Vision, sheets) it is today's `NavigationLink(value:)`.
* Relaunch: save `paths` with `NavigationPath.codable` (needs `SongPagerRequest` to be `Codable`).

| For | Against |
|---|---|
| Smallest change; reuses the path that already works for links | Loses the highlighted row on iPad and the open Duo (a button row is never "selected"), a visible regression for every iPad user |
| One record, not two | `NavigationPath` is opaque: the app cannot ask "which song is open?" to highlight a row, to clear a set list at sign-out, or to check a restored set list still exists; its saved form fails as a whole if any one value cannot be decoded |
| | Back-while-collapsed lands on the song side's placeholder root before the list unless the spike shows otherwise (not seen) |
| | Rows in the three `List` screens lose the system chevron and row look, so they need a hand-made copy (polish risk, rule C6) |

### Design C: "the screen reports what it shows" (considered, not recommended)

Leave the taps alone; each destination screen, on appearing, writes "I am showing song X in section S" to `AppNavigationState`, and the shell replays it after an open, close or relaunch. Rejected: it guesses after the fact, depends on appear-timing (which SwiftUI does not promise during a collapse), and replaying it on top of what the split view already shows can show the song twice. This is the "keep it by guessing" shape rule #51 warns against.

### Recommendation

**Design A.** It is the pattern Apple documents for list-and-detail split views, it keeps the row highlight people expect on iPad and an open Duo, and it gives the app a plain, typed record of the reader's place that can be tested, saved, checked and cleared. Design B is the fallback if the spike (step 0) shows list selection does not survive the Duo opening and closing inside the `.sidebarAdaptable` tab view.

---

## 4. Behaviour the reader will see (design A)

| Situation | What happens |
|---|---|
| Closed Duo (or any iPhone): tap a song in Search | the song opens (pushed), as today |
| …then open the phone flat or half-open | list on the left page with that row highlighted, the same song on the right page |
| …then close it again | the same song, full screen; Back returns to the list |
| Open phone: tap a songbook tile, then song 3 | right page shows the songbook's songs, then song 3 on top; closing and reopening keeps both; Back on the right page returns to the songbook's songs |
| Tap Back while closed, then open the phone | the right page shows "Select a Song" (the reader said they were done with it) |
| Close the app (Home, or switch away) and come back later, even after iOS ended it in the background | the same section, the same song, and the screens on top of it |
| Force-quit from the app switcher | starts fresh on Home (Apple's convention for scene restoration; owner question Q2) |
| A set list that was open is deleted on another device, then the app relaunches | that place is dropped quietly; the Setlists list shows |
| Sign out | any open set list is cleared from the saved place (set lists are personal; rule #54/#56 spirit) |
| A store build (D-017/D-018) restores a song the reader can no longer read | the song screen's existing access rules apply, exactly as for a tap; nothing new is shown |
| Mac, Vision | no change |

Settled from the owner's principles, not asked (A2.3): "Back while closed forgets the song" (what is saved matches what the reader last did; trivially changeable to Mail's "keep it" behaviour later); a restored place that no longer exists is dropped, not shown as an error; nothing personal survives sign-out.

---

## 5. Saving the place for a relaunch

* New `SavedPlace` (Codable): `selectedSection`, `selection: [RootSection: SectionRoute]`, `paths: [RootSection: NavigationPath.CodableRepresentation]`, and a `version: Int = 1`.
* Stored with `@SceneStorage("ihymns.place")` as `Data` in `AdaptiveTabShell` (per window, so it is already right for two windows later, OD-5). Written whenever `selectedSection`, `selection` or `paths` change (debounced to the next run loop, not on every keystroke); read once on first appearance, **before** any deep link from launch is applied, so a launch link always wins.
* Decoding is forgiving: a bad or older blob, or a path that fails to decode, drops that part only (selection kept, path empty), never crashes, never shows an error.
* After set lists load, a restored `.setlist(id)` or a `.pager` from a set list whose id is gone is removed. At sign-out (`AppRootViewModel+Auth.swift` sign-out path), every `.setlist` route and every path in the Setlists section is cleared.
* Debug readout: keep `debug.pathDepths` and add `debug.place` (for example `search=song:HYM-0003+0`), Debug builds only, so UI tests read the real state instead of guessing.

---

## 6. Exact files to change

Paths under `appApple/Packages/iHymnsKit/Sources/IHFeatures/` unless stated.

| File | Change |
|---|---|
| `SectionRoute.swift` (new) | the enum above, plus `routeRoot` view builder (moves the four destinations out of `SectionDestinations.swift` and adds `.activity` → `UsageStatsView`, `.songbooksBrowser` → `SongbooksView`) |
| `SongNavigationContext.swift` | add `Codable` to `SongNavigationContext` and `SongPagerRequest` |
| `AppNavigationState.swift` | add `selection`, `compactColumn` |
| `AppNavigationState+Paths.swift` | add `show(_ route:in:)` (sets section, selection, compact column; clears that path), `clearSelection(_:)`, `selectionBinding(for:)`, `compactColumnBinding(for:)`; keep `open` for pushes on top; `popToRoot` also clears selection |
| `SavedPlace.swift` (new) | the Codable snapshot, encode/decode, `pruning(existingSetlistIds:)`, `clearingPersonal()` |
| `AdaptiveTabShell.swift` | `ListAndSongSplit`: `NavigationSplitView(columnVisibility:preferredCompactColumn:)`, song side rooted on the selection, clear path on selection change, Back-while-collapsed clears selection, environment value giving list screens the selection; `@SceneStorage` save/restore; debug readout |
| `SectionLink.swift` (new, shared, modularity rule) | `IHSectionLink(route) { label }`: in the shell, `NavigationLink(value: route)` for list rows or a button for cards/tiles (sets selection and compact column); outside the shell, today's typed `NavigationLink(value:)` so Mac/Vision are unchanged. `IHSectionList` picks `List(data, selection:)` only when the shell provides a selection |
| `CatalogueListView.swift`, `FavoritesView.swift`, `SetlistsView.swift` | rows use `IHSectionLink`; list uses `IHSectionList` (swipe actions kept) |
| `HomeView.swift` | the four cards use `IHSectionLink` (`.song`, `.song`, `.activity`, `.songbooksBrowser`) |
| `SongbooksView.swift` | tiles use `IHSectionLink(.songbook(book))` |
| `SectionDestinations.swift` | still registers the four destinations for screens pushed on top (unchanged list) |
| `RootContainerView.swift` | `openInPlace` calls `navigationState.show(.song(songId), in: section)` |
| `AppRootViewModel+Auth.swift` (or the sign-out hook the shell observes) | clear personal routes at sign-out |
| `Tests/IHFeaturesTests/AppNavigationPathsTests.swift` | extend (section 8) |
| `Tests/IHFeaturesTests/SavedPlaceTests.swift` (new) | section 8 |
| `appApple/UITests/DuoPoseTests.swift` | section 8 |
| `tests/test-apple-duo-navigation.js` | update rules (section 8) |
| `docs/plans/iphone-duo-2283.md`, `docs/HANDOFF.md`, `CHANGELOG.md`, `WHATS-NEW.md` | correct the "Limit" note; changelog; a user bullet ("Your place is kept when you open or close iPhone Duo, and when you come back to the app") |

Not changed: Mac/Vision `splitView`, `IHymnsApp.swift` (it only sets `selectedSection` and `pendingDeepLink`), the song screens themselves.

---

## 7. Steps, in order

Each step: commit and push to the working branch, update #2283. Retry limit: two attempts per step, then stop and report. Builds and UI tests run on the owner's Mac (A22) on the iOS 27.3 iPhone Duo simulator (`A3871C53-A3CA-49E6-A2AD-4A3C4F5D8429`), an iPad simulator and a plain iPhone simulator.

| # | Step | Tier | Size | Depends on |
|---|---|---|---|---|
| 0 | **Spike (throwaway, not committed):** in a scratch copy of `ListAndSongSplit`, measure on the 27.3 Duo sim with hinge changes: (1) a `List(selection:)` row in the list column pushes when closed, highlights when open, and the selection survives closed → flat → half-open → closed; (2) a button that sets the selection plus `preferredCompactColumn = .detail` shows the song when closed; (3) Back while closed sets `preferredCompactColumn` to `.sidebar`; (4) whether opening or closing the Duo changes `preferredCompactColumn` by itself; (5) `@SceneStorage` survives "press Home, terminate, relaunch" in XCUITest. Write the five answers into #2283. If (1)–(3) fail, switch to design B and tell the coordinator before building | Sonnet | S | — |
| 1 | `SectionRoute`, `Codable` on the pager types, `AppNavigationState` additions, `show`/`clearSelection`/bindings; unit tests | Sonnet | S | 0 |
| 2 | `SavedPlace` with forgiving decode, pruning, sign-out clearing; unit tests | Sonnet | S | 1 |
| 3 | `SectionLink.swift`: `IHSectionLink`, `IHSectionList`, environment value; previews for in-shell and out-of-shell | Sonnet | S | 1 |
| 4 | Shell: `ListAndSongSplit` on selection plus compact-column binding, path cleared on new selection, Back-while-closed rule (using step 0 fact 4), `@SceneStorage` save/restore, launch-link-wins ordering, debug readout. **Review (Opus + Codex)** | Sonnet | M | 1–3 |
| 5 | Convert the five list-column screens to `IHSectionLink` / `IHSectionList` (mechanical, pattern from step 3) | Haiku | S | 3 |
| 6 | `RootContainerView.openInPlace` → `show(.song…)`; sign-out hook; set list pruning after load | Haiku | S | 2, 4 |
| 7 | Guard test update (`tests/test-apple-duo-navigation.js`) with its broken-sample self-test | Sonnet | S | 4, 5 |
| 8 | UI tests (section 8) and run them on Duo, iPad and iPhone simulators; attach screenshots | Sonnet | M | 4–6 |
| 9 | Docs: correct the parent plan and handoff, changelog, What's New bullet, #2283 comment; record the owner's design choice as a new decision in `docs/decisions/` (it supersedes nothing; it settles the "Ask for a different design" answer) | Haiku | S | 8 |

---

## 8. Tests

**Unit (`swift test`, `IHFeaturesTests`):**
* `show(.song(a), in: .search)` sets section, selection and compact column `.detail`, and empties the Search path; a second `show` replaces the first and empties pushes on top.
* `clearSelection` and `popToRoot` clear both selection and path; other sections untouched.
* `SavedPlace` round-trips every `SectionRoute` case and a path holding `SongID`, `SongPagerRequest`, `Songbook`; a garbled blob, an unknown `version`, or one undecodable path gives an empty or partial place without throwing.
* `pruning(existingSetlistIds:)` removes a missing set list and any pager that came from it; `clearingPersonal()` removes every set list route and the Setlists path, keeps songs.
* A launch deep link applied after restore wins.

**Guard (`tests/test-apple-duo-navigation.js`, tree-derived, comments stripped, rule #34):**
* the song side's stack is bound to the saved path **and** rooted on the section's selection;
* the split view binds `preferredCompactColumn` to the saved compact column;
* none of the five list-column files contains a bare `NavigationLink(value:` or a view-destination `NavigationLink {` (they must use `IHSectionLink`), with the file list derived from the tree (the sections `hasListAndSongSplit` returns true for, in `AppNavigationState+Paths.swift`, mapped to their root views through the `sectionRoot` switch in `AdaptiveTabShell.swift`), not typed;
* `@SceneStorage` is used in the shell;
* the existing rules stay; the self-test proves every new rule fails on a broken sample.

**UI (`appApple/UITests/DuoPoseTests.swift`, existing `iHymnsUITests` target, hinge helpers `closed = 0`, `halfOpen = 1.8`, `flat = .pi`):**
1. `testTappedSongSurvivesOpeningAndClosing` (Duo): launch on Search closed, tap "Nearer, My God, to Thee", check a lyric; flat: lyric on the right page and the row's `isSelected` is true; half-open: lyric still there; closed: lyric still there and `debug.place` shows `search=song:…`.
2. `testTappedSongbookSongSurvives` (Duo): open flat, Songbooks, tap the HYM tile, tap song 3; close then reopen: song 3 shown; Back on the song side shows the songbook's songs.
3. `testHomeCardTapSurvives` (Duo): tap Song of the Day closed, open flat: same song on the right page.
4. `testBackWhileClosedForgetsTheSong` (Duo): closed, tap a song, Back, open flat: "Select a Song" placeholder, `debug.place` empty for Search.
5. `testTappedSongSurvivesRelaunch` (every device, no hinge needed): tap a song in Favourites (or Search), `XCUIDevice.shared.press(.home)`, wait 2 s, `app.terminate()`, relaunch: same section and song. If step 0 shows XCUITest's terminate wipes scene storage, this test instead relaunches after backgrounding only and the force-quit case is checked by hand (recorded as NOT RUN for automation).
6. Update `testTappingAfterALinkShowsTheTappedSong`: after the tap, `debug.place` shows the tapped song and the path is empty (it used to expect only `depth 0`).
7. iPad: `testIPadRowIsHighlighted`: tap a Search row, it is selected, rotate, still selected and the song is shown.
8. Keep the existing five Duo tests and the iPad sidebar-button test green.

---

## 9. Risks

1. **List selection inside a `.sidebarAdaptable` tab view on a Duo** is the one thing no Apple page shows directly; step 0 measures it before any building, and design B is ready if it fails.
2. **Back-while-collapsed** for the two non-list screens depends on `preferredCompactColumn` behaving as documented; a wrong "clear on width change" would forget the song as the phone opens (the opposite of the goal). Step 0 fact 4 and UI test 1 guard it.
3. **Two records per section** (selection plus path on top) could drift; `show` always clears the path, and the guard test checks the stack is rooted on the selection.
4. **Restoring a set list or a store-hidden song**: pruning and the existing access rules handle it; unit and UI tests cover it.
5. **Mac and Vision** share the list screens; `IHSectionLink` falls back to today's links outside the shell, and the Mac/Vision builds must still be built (step 8).
6. **Scene storage is cleared by a force-quit** (Apple convention). If the owner wants the place kept even then, `SavedPlace` can be written to `UserDefaults` instead; same code, different store (Q2).

---

## 10. Owner questions (to be asked by the coordinator as question cards)

**Q1 · Which design?** *Blocks building; step 0 can run first.*
A: the tapped item becomes the song side's starting screen, using Apple's list-selection pattern; the chosen row stays highlighted on iPad and the open Duo (**recommended**). B: every tap is turned into a saved "link-style" open; smallest change, but rows lose their highlight on iPad and the open Duo. C: screens report what they show and the app replays it; not recommended (guesswork, can show a song twice).

**Q2 · After a force-quit from the app switcher, should iHymns still reopen the last song?** *Does not block; trivially changeable.*
A: No, start fresh on Home after a force-quit, but restore after every other kind of close; Apple's normal behaviour, and per window, so it suits two windows later (**recommended**). B: Yes, always reopen the last song, even after a force-quit (saved in the app's own settings, one place for the whole app).

---

**Closing line:** Shipped (design A, D-023) on the local branch `chore/llm-rules-v3.7.0` (not pushed) in commits c70f5c07, 5e754141, ba282a84, 67a192ee, c2270e5a plus the review fixes listed on issue #2283. Historical from here.
