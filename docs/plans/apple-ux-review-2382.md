# Full review of the Apple apps: iPhone, iPad, Mac, Vision and Watch (#2382)

**Status:** plan only, 27 December 2026. Read from the code and from the store pictures of 22 December. **Nothing was built or run**, so anything about a real device is marked NOT VERIFIED. **Not repeated here:** Home (`docs/plans/apple-home-review-2376.md`), songbook details (`docs/plans/songbook-details-2377.md`), Apple TV (`docs/plans/apple-tv-programme.md`).
**Decisions followed:** D-017 to D-020, D-022, D-023, D-027, D-030, D-031, D-033, D-035 to D-038, D-040, D-041, D-043 to D-045, D-047, D-051, D-054 to D-058, D-060, D-061, D-065, D-070, D-071.
**Brand today:** decided: the Hymn Board icon, burgundy, the name "iHymns" with the store subtitle "Digital Christian Songbook". **Not finished** (#2298): the colour system, heading font, wordmark and the one shared file of colours and sizes ("design tokens"). So this plan adds no new colours; the new look comes last.

## 1. Findings

Paths: `F/` = `appApple/Packages/iHymnsKit/Sources/IHFeatures/`, `D/` = `.../Sources/IHDesign/`.

| Where | What exists, and the gap | Evidence |
|---|---|---|
| Song, all but TV (#2380) | Title drawn in the header and again in the page. Previous/Next arrows share the header, which probably causes the "…" (NOT VERIFIED) | `F/SongDetailView.swift`, `F/SongDetailHeaderView.swift`, `F/SongPagerView.swift` |
| Song (#2380) | Words are fixed at 17 points (website: 18 px) in a serif letter (small strokes, like a printed book) and **ignore the phone's own text size**, which D-027 requires | `D/IHReadingMode.swift` |
| Song (#2380) | **Size buttons do exist**: two small "A" buttons in the bottom bar. They show in the December pictures, but the owner could not find them. Whether they appear when a song is opened inside a tab is NOT VERIFIED. Missing from Settings, and from the Mac's song pop-up | `F/SongDetailToolbar.swift` |
| Song | Language, credits, rights and media come before the words, so words start about halfway down an iPhone | `F/SongDetailView.swift` |
| TV remote (#2381) | **Fully built** (search, number pad, sections, set lists, text size), but reached only by More → Live → TV Remote. The "Show on TV" button is hidden until a TV is already paired. The small "now showing" bar does not open the remote. Help and the welcome tour never mention it | `F/LiveHubView.swift`, `F/ShowOnTVViews.swift`, `F/TVNowShowingBar.swift`, `F/HelpView.swift`, `F/OnboardingPage.swift` |
| iPhone tabs | Seven sections, but only four fit: Set lists, Live and Settings sit behind "More" | `F/AppNavigationState.swift` |
| Search | Finds title, number and songbook only. The remote's search and Siri already find words inside songs | `F/AppRootViewModel+Search.swift`, `F/RemoteWordSearch.swift` |
| Favourites, set lists | Need an account; the heart is greyed out with no reason shown on touch. The website keeps both on the device without one. No sorting; no date on a set list (#2379) | `F/FavoritesView.swift`, `F/SetlistsView.swift` |
| Services | D-037 extras not found: "Ready for Worship" check, leader's notes, whole service on one page | `F/SetlistDetailView.swift` |
| Account (#2372, #2373) | "Global_Admin" shown. Also raw song codes, language codes, "error 500" and device type names in several screens; the Watch shows the song's code, not its title | `F/AccountView.swift`, `F/OfflineStorageView.swift`, `F/LyricLineEnrichmentSheet.swift`, `F/APIError+UserFacing.swift`, `F/WatchRelay/RemoteControlCoordinator+WatchRelay.swift` |
| Sync (#2374) | Every unknown fault becomes "Couldn't sync". It tries again when the connection returns or something is edited, not by itself after a server fault. Cause of the owner's failure: NOT DIAGNOSED | `F/SyncStatusRules.swift`, `F/AppRootViewModel+SyncStatus.swift` |
| Settings | **The Colour Vision choice changes nothing**: it is saved but no drawing code reads it. The in-app Reduce Motion and Reduce Transparency settings are not read either (#2321). No lyric size | `D/IHCVDMode.swift`, `F/SettingsView.swift` |
| First run | Opening animation, then a four-page tour that omits the TV remote and live services; fixed-size icons (#2322) | `F/OnboardingView.swift` |
| Offline | Songs are kept only when saved by hand; favourites and set-list songs are not kept for you | `F/SongDetailToolbar.swift`, `F/SongbookBulkSaveView.swift` |
| Accessibility | Verses are not headings for VoiceOver (#2329), banner contrast (#2323), fixed-size cards (#2328). "Connected" is a green dot only | `F/LiveStatusBanner.swift`, `F/RelatedSongsShelfView.swift` |
| iPad | Good list-beside-words layout and companion page; words are one narrow column with empty sides; nothing reacts to a pointer (#2325) | `F/RootContainerView.swift` |
| Mac | Few keyboard commands (find, help, "Go"); no View menu for text size; song pop-up lacks most tools | `F/SongDetailToolbar.swift` |
| Vision | Same three panes as Mac; blue links on glass are hard to read; no floating controls. Never run (#2330) | `F/RootContainerView.swift` |
| Watch | TV remote and service screens work in code. The crown (side wheel) does nothing in the TV remote; no song order, no watch-face shortcut | `F/WatchRelay/WatchRemoteView.swift`, `F/WatchRelay/WatchServiceView.swift` |
| Around the system | Ten Siri shortcuts, Spotlight search, Handoff and a Live Activity exist. No widgets (#2326, #1414), few touch vibrations (#2327), text not ready for translation (#2324) | `F/`, `appApple/iHymns.xcodeproj` |
| Apple TV (consistency) | Already has large text, clear Home rows and QR joining; the other platforms should borrow its plain labels | `docs/plans/apple-tv-programme.md` |

## 2a. Candidates settled from principles or earlier decisions (just do them)

Size: S under a day, M a few days, L a week or more.

**Song screen**
1. Show the title once: in full in the page; the header shows it only after you scroll past it. Why: #2380. (S)
2. Words follow the phone's text size, including the dyslexia letter style, and the automatic check learns to spot this gap. Why: D-027. (S)
3. Reproduce the "no size control" report on a device first, then make the control always visible. Why: #2380. (S)
4. Raise the starting size to about 20 points on iPhone and 22 on larger screens. Why: "too small"; still adjustable. (S)
5. People following a live service see the words at their own chosen size and style. Why: one reading setting everywhere. (S)
6. Keep the screen awake while a song is open; change key, capo and chord style. Why: D-027, #2292. (S + M)
7. Mac: a View menu with bigger, smaller and actual size, and all song tools in the pop-up. Why: Mac habit. (S)

**TV remote (#2381)**
8. Always show "Show on TV"; with no TV paired it opens pairing with a two-line explanation. Why: people cannot find a hidden button. (S)
9. Tapping the "now showing" bar opens the full remote; "Connected" is written in words. Why: obvious next step, and not colour alone. (S)
10. Explain the TV remote in Help and the welcome. Why: it is the main way to drive the TV (D-044). (S)

**Finding and keeping songs**
11. Main Search finds words inside songs, showing the matching line. Why: already built for the remote. (M)
12. Plain list rows with the songbook's name, not cards inside lists with codes. Why: clearer, less clutter. (S)
13. Sort and search in Favourites; date on set lists (#2379). Why: matches the website. (M)
14. "Set list" spelled one way everywhere; every switched-off button says why. Why: consistency. (S)
15. Finish the D-037 extras. Why: already approved. (L)

**Plain names and messages**
16. Account shows "Global Admin", "Curator" and so on (#2372), with a new automatic check for raw internal names on every screen (#2373). Why: owner request. (M)
17. The Watch shows the song title. Why: a code means nothing on a wrist. (S)
18. Sync says what is wrong and what to do, retries quietly by itself, and records the fault kind for support (#2374). Why: a dead-end message helps nobody. (M, after the current sync work lands)
19. Errors without numbers; "Danger Zone" becomes "Delete account"; the shared empty and error design with a Retry button. Why: D-033. (M)

**Settings and accessibility**
20. Group Settings as on the website and label each "Follows you" or "This device only". Why: D-035. (M)
21. Make the Colour Vision choice work; until it does, hide it. Why: a setting must do something. (S to hide, M to build with the design tokens)
22. Honour Reduce Motion and Reduce Transparency; fix banner contrast, tour icons and cards at large text (#2321, #2322, #2323, #2328). Why: accessibility standard. (M)
23. Verses become VoiceOver headings, so a person can jump verse to verse (#2329). Why: D-036. (S)
24. Pointer highlights on iPad and Mac; light vibrations when saving and when the TV accepts a command (#2325, #2327). Why: native feel. (S)
25. Vision: system text colours on glass. Watch: crown moves between verses in the TV remote. Why: readable, and matches the service screen. (S)
26. "What's new" sheet after an update. Why: D-033. (S)

## 2b. Candidates for the owner to decide, most important first

1. **What should the tabs along the bottom of the iPhone be?** D-030 kept seven until alpha feedback; the owner not finding the TV remote is that feedback, and three of the seven are hidden behind "More". (L)
   - A: five tabs: Home, Songbooks, Search, Library (favourites, set lists, saved songs, history), Live & TV; Settings moves to a person button at the top. Nothing hidden, but favourites take one more tap. B: keep seven with "More": no change to learn, but set lists and TV stay hidden. C: keep seven and let people choose the order: flexible, but newcomers still miss things.
   - **Recommend A:** everything is one tap from view. iPad, Mac and Vision still list every section in their sidebar.
2. **Where should the TV remote always be reachable?** (S)
   - A: a TV button at the top of Home and on every song, as well as its tab: found from anywhere, at the cost of one more button. B: only in its tab: tidier, but easy to miss mid-song. C: buttons appear only after a TV is paired: cleanest for people without a TV, but nobody discovers it.
   - **Recommend A:** discovery is the actual complaint; a setting can hide it.
3. **May people keep favourites and set lists without an account?** (M)
   - A: yes, on that device, and offered to their account when they later sign in: works straight away, but lost if the app is deleted first. B: favourites only: simpler, but set lists still need sign-in. C: account needed, as now: always backed up, but newcomers meet a greyed-out heart.
   - **Recommend A:** the website already does it, and Apple's reviewers tend to object to needless sign-in (exact rule NOT VERIFIED).
4. **What letter style should the words use?** Today they are in a "book" style with small strokes; the rest of the app is plain. Both come with the device, so D-031 ("lyrics stay in a system font") allows either. (S)
   - A: plain by default, with a choice of Plain, Book or Dyslexia-friendly. B: plain only: simplest, no choice. C: keep the book style: familiar from printed hymnals, but still looks out of place.
   - **Recommend A:** fixes the complaint and keeps the book look for those who like it.
5. **How should people change text size and reading options?** (M)
   - A: one "Aa" button opening a panel (size, letter style, spacing, chords), plus pinching the words. B: keep two small A buttons, made clearer: one tap, but size only. C: only in Settings: uncluttered, but you must leave the song.
   - **Recommend A:** it is the pattern people know from Apple's Books and Safari.
6. **What should you see first when a song opens?** (S)
   - A: title, number and author on one line, then the words; other details at the end under "About this song", with the copyright line always under the words. B: details first, as now: complete, but you scroll before singing. C: words only, details behind a button: cleanest, but writers get less notice.
   - **Recommend A:** people open a song to sing it, and writers are still credited.
7. **Which song buttons stay on show on an iPhone?** The rest go under "…". (S)
   - A: Aa, Favourite, Add to set list, Show on TV. B: as now (Compare, sizes, Download, Favourite): set lists and TV stay hidden. C: people choose their own: flexible, but more to build and explain.
   - **Recommend A:** the everyday four; Compare, Share and Download stay one tap away in the menu.
8. **Should favourites and set-list songs be saved for use without internet automatically?** (M)
   - A: on, words only, with a switch: a church with poor signal just works, for a little storage. B: off, but offered: no surprise, but most never turn it on. C: by hand, as now: full control, easily forgotten.
   - **Recommend A:** words take very little space. Songs a person may no longer see are still removed (D-017 rules).
9. **What should a new person see first, after the opening animation?** (S)
   - A: one short screen: pick your songbooks, or skip. B: today's four-page tour, corrected: explains more, but most people skip it. C: nothing, with small tips as you go: fastest, but tips can interrupt.
   - **Recommend A:** quick, and it makes Home useful at once. The TV remote gets one line there.
10. **Which widgets should we make?** Widgets are small panels on the Home or Lock Screen; a control is a button in Control Center (#2326, #1414). (L)
    - A: Song of the Day, Next set list, and a "Next verse" control for whoever is leading. B: Song of the Day only: quick, but little help on a Sunday. C: none for this release: sooner to ship, less visible.
    - **Recommend A, in that order**, so the first can ship alone.
11. **Which website song tools come to Apple next?** Choose any. (M each)
    - Report a mistake: better lyrics for everyone. My notes and highlights: personal study. Print or PDF: rehearsal sheets. Practice mode: hides words so you can learn them. Singing parts: who sings what. Automatic scrolling: hands-free playing.
    - **Recommend the first three:** most useful to most people.
12. **On an iPad or Mac, may a song use two columns?** (M)
    - A: a choice in the Aa panel, offered when the screen is wide: often a whole hymn without scrolling. B: automatic when it fits: no setting, but the layout can jump between songs. C: one column, as now: simple, wasted space.
    - **Recommend A:** the reader stays in control. An open foldable iPhone keeps its D-022 layout.
13. **How far should the Apple Vision version go?** (M or L)
    - A: comfortable basics: floating controls, readable text, a separate words window you can enlarge. B: a full surrounding worship scene: striking, but costly for few users. C: leave as it is: usable, but hard to read in places.
    - **Recommend A:** it feels made for the device without a large bill.
14. **What should the Apple Watch gain, while staying a remote (D-030)?** (M)
    - A: the service's song order with tap to jump, the double-tap finger gesture for Next, and a watch-face shortcut. B: gesture and shortcut only: smaller job, but no jumping. C: nothing now.
    - **Recommend A:** all three help a leader with busy hands.
15. **When should the app's own buttons and menus appear in other languages?** Songs already come in many languages; this is only the app's wording. (M, then M per language)
    - A: prepare now, release in English, then add the owner's first chosen language. B: wait for several languages before release: broader launch, but later. C: English only: least work, but costly to undo.
    - **Recommend A:** preparing early is cheap. If A, which language first?
16. **Should the buttons fade away while someone reads a song?** (S)
    - A: yes, on scrolling down, back with a tap, and never while VoiceOver is on. B: always shown: predictable, less room for words. C: a separate full-screen button: clear, but one more button.
    - **Recommend A:** more words on a small screen; a switch turns it off.

## 3. Build order and testing
One builder at a time in the Apple code. **Start only when the current account-sync work in `IHFeatures` is committed.**

| Step | Work | Who |
|---|---|---|
| 1 | Reproduce the size-button report, then 2a items 1 to 7 and 2b decisions 4 to 7 and 16 | Sonnet |
| 2 | TV remote: 2a items 8 to 10, decision 2 | Sonnet; Haiku for Help text |
| 3 | Plain names, sync wording, errors: 2a items 16 to 19 | Sonnet; Haiku for spelling (item 14) |
| 4 | Tabs and Library (decision 1) together with the Home plan, then songbook details (#2377) | Sonnet |
| 5 | Settings and accessibility: 2a items 20 to 24 | Sonnet |
| 6 | Search, favourites, no-account saving, offline: 2a items 11 to 13, decisions 3 and 8 | Sonnet |
| 7 | iPad, Vision, Watch, widgets, welcome, service extras, song tools, translation: the rest | Sonnet |
| 8 | New brand look, through the design tokens only | Sonnet, after #2298 |

- **Review:** Opus at high effort after each step, then a different AI tool (rule A6). At most three rounds. Each agreed candidate becomes an issue under #2382, and each answer a decision record.
- **Swift tests:** only `bash appApple/Scripts/swift-test-isolated.sh --filter <name>`. The Keychain is never touched (D-040).
- **Source checks:** each rule here gets an automatic check that finds its own file list, and is proved by breaking the code and watching it fail. Extend `tests/test-native-feel-apple.js`, `tests/test-apple-duo-navigation.js`, `tests/test-apple-show-on-tv.js` and `tests/test-apple-sync-status.js`.
- **Five-platform check every step:** `bash appApple/Scripts/check.sh build`, plus an unsigned Apple Vision Simulator build, which that script does not yet include (add it in step 1). **By eye (#2330):** smallest and largest iPhone, iPad both ways, Mac, Vision, Watch; light, dark, largest text, VoiceOver.

## 4. Web/PWA redesign on the finished brand

**Not started, and it should wait.** These must be settled first under #2298: colours for light, dark, high contrast and colour-blind modes; the one heading font; the wordmark; text sizes and spacing (D-031), with contrast measured (D-033).

Suggested order: (1) the one design-tokens file, the tool that writes it out for web and Apple, and a check that they match (none exists yet); (2) Apple, already mostly drawn from shared colour names; (3) the website and installed web app, replacing leftover older colours, then the admin pages; (4) store pictures last (D-043). This Apple-then-web order is for the new look only; #2299's general order is unchanged. Lyrics stay in the device's own letters throughout. No questions yet: the brand work will raise its own.
