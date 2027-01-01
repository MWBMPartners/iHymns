# Apple apps: Number, Shuffle and the bottom tabs

**Status:** plan only, 1 January 2027. Read from the code on `chore/llm-rules-v3.8.0`; nothing was built or run.
**Issues:** #2385 (shuffle), #2382 (tabs, D-074), #2297 and #2376 (number entry on Home), #2384 (preferred languages), #2340 and #2346 (number pads already built for TV and the phone remote).
**Decisions followed:** D-017 to D-020, D-022, D-030, D-040, D-074, D-075, D-082, D-085, D-118, D-124, D-130, D-134.
**One owner answer is needed**, and only for step 7 (section 8). Steps 1 to 6 can start without it.

`F/` = `appApple/Packages/iHymnsKit/Sources/IHFeatures/`.

## 1. What exists today

| Platform | Navigation now | Number | Shuffle |
|---|---|---|---|
| iPhone | `F/AdaptiveTabShell.swift`: one `TabView` over all seven `RootSection` cases (Home, Songbooks, Search, Favourites, Setlists, Live, Settings). iPhone shows five slots, so the first four show and the other three sit behind "More". Hidden while a song is open (D-118) | Typing "1008" or "MP 1008" in Search works. A keypad exists only inside the TV remote (`F/PhoneNumberPadView.swift`) | None |
| iPad, open Duo | The same `TabView` as a sidebar or top tabs (`.sidebarAdaptable`), list beside song | As iPhone | None |
| Mac, Vision | `F/RootContainerView.swift`: three columns, all seven sections in the sidebar. Mac has Command-1 to 7 and Command-F | Search only | None |
| Apple TV | `F/TVRootView.swift`: Home, Project, Songbooks, Search, Live, Settings | Built: `F/TVNumberPadView.swift` on Project | None |
| Watch | `WatchRootView`: a remote only (D-030) | None | None |

**D-074 (five default tabs, a Library tab, a choice of up to seven) is decided but not built.**

**Shake to shuffle is not built anywhere.** No branch, and no commit in the history, contains `motionShake` or `motionEnded`, and the website has no shake code either. It exists only as D-082 and issue #2385. So "the version in dev" does not have it yet.

**The website:**
- Number (`js/modules/numpad.js`): a pop-up with a songbook list, the number, a keypad, delete and go. Go opens `BOOK-0000` directly. Up to four digits. It leaves out Misc, whose songs have no numbers, and starts on the person's default songbook.
- Shuffle (`js/modules/shuffle.js`): a top-bar button offering "all songbooks" or one songbook, answered by `?action=random`.

**Lookup in the app.** `NumberEntryModel` and `CatalogueNumberQuery` search only the song list the app already holds. That list comes from `songs_index` and is held in `catalogueLoadState`. There is no random pick in the Swift code.

**Offline.** The list is also copied to `OfflineStore`, but only Siri uses the copy (`songSummariesForIntents()`). If the list fails to load, Search and any number pad have nothing. A song's words open offline only if that song was saved.

## 2. Apple's guidance (checked on developer.apple.com, 1 January 2027)

Xcode's own documentation search was not available to this session, so the web pages were read instead.

- **Tab bars:** tabs are for navigation, not actions. Avoid overflow: when space runs out the last slot becomes "More", which is "harder for people to reach and notice". If people choose their own tabs, aim for a default of five or fewer.
- **`TabContent.hidden(_:)`** (iOS 18+) keeps a hidden tab's state. Apple's own example hides different tabs at phone and wide widths, and changes the selection when the width changes.
- **Undo and redo:** shaking an iPhone is the standard Undo gesture, and Apple says not to redefine it. Our answer: off by default (D-082), and never while there is something to undo.
- **Shake events** travel up the responder chain and can end at the app delegate. `UIAccessibility.isShakeToUndoEnabled` reports the person's own Shake to Undo setting.

**What follows:** six tabs like the website cannot all show on an iPhone. Number is a real screen, so it may be a tab. Shuffle is an action, so as a tab (D-085) it opens a small Shuffle screen with a button and never acts just because the tab was selected.

## 3. Only songs the person may see (rule #57)

The server filters `songs_index` (`SongData::_visible()` adds the public-domain condition). Both features pick **only from that list** and never call `?action=random`. Opening a song still asks the server, which refuses if the answer has changed. A hidden number and a missing number give the same words: "No song with that number here".

**Two existing faults must be fixed first, because these features would make them easier to meet:**

1. **Sign-out keeps the old song list in memory on iPhone, iPad, Mac and Vision.** `clearContentScopeAtSignOut()` empties the stored copies but not `catalogueLoadState`. Only the TV reloads (`TVHomeViewModel.handleScopeReset`). A licensed person's titles stay in Search until a refresh or relaunch. The words are still refused by the server.
2. **The stored list never forgets a withdrawn song.** `OfflineStore.upsert(_:)` adds and replaces rows but never removes one missing from the new list, so its title can still appear offline.

## 4. What each platform gets

| Platform | Number | Shuffle button | Shake |
|---|---|---|---|
| iPhone | Tab; "Go to Number" in a song's "..." menu (sheet); Home button | Top bar of Home, Search, Songbooks and Number; "Another Random Song" in a song's "..." menu; optional tab | Yes, off by default |
| iPad, open Duo | Same section: keypad on the list side, song beside it | Same | Yes, off by default |
| Mac | Sidebar section; Go menu "Go to Number..." (Shift-Command-G); type digits, Return opens | Toolbar; Go menu "Random Song" (Shift-Command-R) | No: no shake |
| Vision | Sidebar section | Toolbar | No |
| Apple TV | Already built | A "Random song" tile on Home, sent to the screen; hidden while following a service | No |
| Watch | None: it stays a remote (D-030) | None | No |

**Number screen:** songbook picker ("Any book" first), large number, keys 1 to 9, delete, 0, Go.
- It shows the matching title before Go. Several matches are listed to choose from.
- Go is enabled only for exactly one match.
- The last book is remembered on the device.
- Songbooks without numbers are not listed.
- A chosen song opens in the Number section, so Back returns to the keypad.

**Shuffle:** one tap opens any song the person may see. Touch and hold offers "From a songbook", like the website. On a song page the new song is placed on top, so Back returns to the song being read. Repeated shuffles replace each other instead of piling up.

**Language:** uses the languages chosen in the app's Search filter now. Songs with no language always count. When #2384 lands, its saved preference feeds the same input. If nothing fits: "No songs available in your chosen languages."

**Offline:** Number uses the stored list; a match that is not saved is shown as "Not saved on this device" and cannot be opened. Shuffle picks only from saved songs; with none: "Save some songs to shuffle without internet."

## 5. Tabs

**Recommended iPhone default: Home, Search, Number, Songbooks, Library.** Library holds Favourites, Set Lists, Saved and History. Settings opens from a person button at the top (D-074). Live & TV leaves the default five and is reached from a button at the top of Home, the TV button on every song (D-075), the live banner, or by adding it as a tab. This changes D-074's default, so it needs the owner (section 8).

**How it is built:**
- Sections become home, search, number, songbooks, library, live, settings, shuffle.
- One pure `TabPlan` says which show at phone width (the default or the person's choice) and at wide width (all). `AdaptiveTabShell` applies it with `.hidden(...)`, so folding a Duo does not rebuild the screens.
- Library is one section with a shelf choice at the top of its list. It reuses `FavoritesView`, `SetlistsView`, `OfflineStorageView` and `ViewingHistoryView`.
- Everything that sets `selectedSection` today goes through one `go(to:)`. A section not in the bar opens as a sheet, so a Siri shortcut or the live banner can never select a tab that is not there.
- Home cannot be removed.
- The Tab Bar settings screen says that with more than five tabs, iPhone shows four and puts the rest under More.
- Old saved places that name `favorites` or `setlists` must become Library. Decoding an unknown section currently throws and loses the whole saved place.

## 6. Accessibility

- **VoiceOver:** "Delete last digit", "Go to song 237, Amazing Grace". Matches are announced politely as digits change (as the TV pad does). Shuffle announces "Random song: title, songbook, number". The selected shelf has the selected trait.
- **Dynamic Type:** text styles only. Keys at least 56 points. The screen scrolls, and the keypad and matches sit side by side in landscape. The shelf choice becomes a menu at accessibility sizes.
- **Keyboard:** digits, Delete, Return and Escape work.
- **Reduce Motion:** no dice or spinning effects at all; a changed song uses the existing transition rules.
- **Haptic:** one light tick when a song is picked.
- **Shake is never the only way.** It acts only when ALL are true: our switch is on; the system Shake to Undo setting is on; the app is active; no text field is being edited and nothing can be undone; no sheet or alert is open; no set-list service, live session, outside screen or TV remote is active; two seconds have passed since the last one. If the system setting is off, our switch is disabled and says where to change it.
- Shake needs no motion permission.

## 7. Steps (Sonnet, medium effort, in order; one commit each)

Before starting: read `docs/standards/native-feel-apple.md`; keep every Swift file under 400 lines (`appApple/Scripts/loc-budget.sh`). Swift tests only with `bash appApple/Scripts/swift-test-isolated.sh --filter <name>`. Build check: `bash appApple/Scripts/check.sh build`. Never touch the Keychain.

1. **Fix the two faults in section 3.**
   - In `clearContentScopeAtSignOut`, set `catalogueLoadState = .idle` and then load again, for every sign-out. Make a list request that started before the sign-out unable to write its answer afterwards (compare the session number, as `refreshContentScope` does). Avoid a double load on TV.
   - Add `OfflineStore.replaceAllSongSummaries(_:)` (delete and insert in one transaction) and use it in `syncSystemIndexes`.
   - Tests first, in `AppRootViewModelContentScopeTests` and `AppRootViewModelSystemIndexTests`: titles gone after sign-out; a late answer ignored; a withdrawn song gone from the stored list.
2. **One song source.** New `F/AppRootViewModel+SongPool.swift`: the loaded list, otherwise the stored list, plus which it was and which songs are saved. Make `songSummariesForIntents()` use it. Test: online, offline, empty, signed out.
3. **Shared keypad.** Move the keys and number display out of `PhoneNumberPadView` into `F/NumberKeypad.swift`, and keep the TV remote looking the same. Add `goTarget(in:)` to `NumberEntryModel`. Give `NumberEntryMemory` a key parameter so phone and TV remember separately. Extend `NumberEntryModelTests`.
4. **Number screen.** `F/NumberEntryView.swift` as in section 4. Add it as a sheet from a song's "..." menu and from Home, and add the Mac menu item. Opening goes through `AppNavigationState.show` on iPhone and iPad, and the existing song sheet on Mac and Vision.
5. **Shuffle.** `F/SongShuffle.swift`, a pure function: songs, languages, optional book, saved-only, the current song (never picked twice running unless it is the only one), and a random generator passed in. Add `F/ShuffleButton.swift`, the places in section 4, the TV tile, and the Mac menu item. Tests: fixed generator; only songs from the given list; language and no-language songs; book; offline; empty; never repeats.
6. **Shake.** `F/ShakeRules.swift` (pure, one test per condition in section 6), then an iOS-only app delegate (`@UIApplicationDelegateAdaptor`; there is none today) that overrides `motionEnded`. **First prove on a throwaway simulator (Device, Shake) that the event arrives** with a list showing, a song showing and a text field active. If it does not, stop and report. Add the Settings switch "Shake to Shuffle", off.
7. **Tabs (after the owner's answer).**
   - 7a: `TabPlan` and the new sections, `go(to:)`, and saved-place migration, with tests including an old saved place.
   - 7b: the Library screen.
   - 7c: the person button, and the Live & TV button on Home. Both must exist before any tab is removed.
   - 7d: switch `AdaptiveTabShell` to the plan. Check folding from Live and Settings.
   - 7e: update the Mac and Vision sidebar, the Command numbers, `KeyboardShortcutsOverlayView`, the UI tests and the screenshot routes.
8. **Choose your tabs.** Settings, Tab Bar: reorder, add, remove, reset; at most seven; Shuffle and Live & TV offered. Kept on the device first.
9. **Make the choice follow the person (D-074).** One new registry entry in `includes/profile_registry.php`, the bundled `profile-schema.json` and `ProfileSyncMapping.swift`. This touches web PHP, so wait until no other helper is working there. Check: `tests/test-profile-registry-lockstep.js`.

**With each step:** `appApple/WHATS-NEW.md` when a person can notice it, Help (`F/HelpView.swift`), the four-page tour (D-086 asks for a Shuffle mention), `CHANGELOG.md`, and the issues.

**Source check, new `tests/test-apple-number-shuffle.js`** (finds files from the tree; break each rule once and watch it fail):
- number and shuffle code never names `apiClient` or a `random` action;
- shake handling exists in one place and asks `ShakeRules`;
- nothing outside `AppNavigationState` sets `selectedSection` directly;
- every place with shake has a visible Shuffle button.

Also run `test-native-feel-apple.js`, `test-apple-gestures.js`, `test-apple-duo-navigation.js`, `test-apple-song-screen*.js`, `test-apple-phone-remote.js`, `test-apple-content-scope.js`.

**Review:** Opus, high effort, after steps 1, 6 and 7, then a different AI tool (A6).
**By eye, still to do:** smallest and largest iPhone, Duo folding, iPad, Mac, Vision, TV; largest text; VoiceOver; a real shake on a real phone, including while typing.

**Settled from existing principles, not owner answers:** Number opens as a screen and not over the page; "From a songbook" stays as an extra choice (D-082 rules it out only as the default); iPad, Mac and Vision use the same section list as iPhone; Watch gets neither feature.

## 8. For the owner

**Which five buttons should be along the bottom of the iPhone?** An iPhone shows five at most; a sixth pushes some behind a "More" button. On 27 December you chose Home, Songbooks, Search, Library and Live & TV (D-074). Adding Number means one must give way. Library is one button holding favourites, set lists, saved songs and history.

| Option | What a person sees |
|---|---|
| **A. Home, Search, Number, Songbooks, Library (recommended)** | Closest to the website. Live & TV moves to a button at the top of Home; the TV button stays on every song. Joining a service takes one extra step from other screens |
| B. Home, Search, Number, Library, Live & TV | Live & TV stays. Browsing songbooks starts from Home instead |
| C. Keep the 27 December five | Number is a button at the top of Home and Search: one more tap, not "front and centre" |
| D. All six from the website | The iPhone shows only four, and puts the other two behind "More" |

**Why A:** it does what you asked, matches the website, and hides nothing. People who use Live & TV every week can add it back in Settings. iPad, Mac and Vision have room for everything, so nothing is lost there.
