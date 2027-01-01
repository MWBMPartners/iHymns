// SettingsView.swift
// IHFeatures
//
// ELI5: The app's Settings screen — pick your theme, a colour-vision mode,
// turn the dyslexia-friendly reading style on/off, choose whether to share
// anonymous usage stats, get to your Account (sign in/out), and see the app
// version. On a developer build it also lets you point the app at a
// different server copy.
//
// DETAILED: #182 (Apple P1 Settings). A single `Form` reachable from the
// app shell's `Settings` section (`RootContainerView`, which replaced the
// old standalone `Account` tab with this screen and nests Account INSIDE it
// — the conventional iOS "Apple ID at the top of Settings" shape, and it
// keeps the compact-width `TabView` at 7 tabs instead of overflowing into a
// system "More" tab). The view is a PURE renderer of `SettingsViewModel`
// (every picker/toggle is a `$settings.…` binding whose `didSet` persists
// straight to `IHSettingsStore`) plus `AppRootViewModel` (read-only, for the
// Account row's signed-in summary) — it owns no persistence or network logic
// of its own, mirroring every other screen in this package.
//
// The dyslexia toggle here persists the preference (#182); the actual
// lyric-RENDERING change it drives lands in #1412 (`IHReadingMode` +
// `IHLyricTypography`, injected at `RootContainerView`). The environment
// picker is compiled in ONLY under `DEBUG` (see `APIEnvironment
// .defaultForBuild`'s own note on why a `#if` can't distinguish TestFlight
// from the App Store) so a shipping user can never accidentally point the
// app at a stale docroot.
//
// #187 UPDATE (offline support + data management) — adds `storageSection`,
// a single `NavigationLink` into the new `OfflineStorageView` (its own
// screen, not inlined here, so this file doesn't have to grow a whole
// list-management UI directly) — this task's "Data management UI... a
// 'Storage & Offline' section reachable from Settings" requirement.
//
// #1446 UPDATE — adds `activitySection` (a "Your Activity" row into the new
// `UsageStatsView`), placed between `storageSection` and `privacySection`
// per the comparison-usage plan's §2.4: NOT a new tab/sidebar section
// (`RootContainerView` deliberately caps the compact `TabView` at 7 tabs,
// its own #182 header) — this is the SAME "one row, real content lives on
// the pushed screen" shape `storageSection` already established.
//
// #185 UPDATE (Apple Phase 1, navigation & UX consolidation) — adds a
// "Keyboard Shortcuts" row to `aboutSection`, presenting the SAME
// `KeyboardShortcutsOverlayView` the Mac ⌘/ command opens
// (`IHymnsApp.swift`). Kept reachable here on EVERY platform (not just
// macOS) — an external keyboard can be paired with an iPhone/iPad too, and
// there's no harm in a sighted list of shortcuts on a device that happens
// not to have one attached right now.
//
// #190 UPDATE (Apple Phase 1, help/legal/first-run) — adds `helpSection`:
// three `NavigationLink`s into `HelpView`/`LegalView`/`AcknowledgementsView`
// (their own screens, not inlined here — same "one row, real content lives
// on the pushed screen" shape `storageSection` already established). Also
// replaces the former private `appVersion` computed property with the
// shared `IHAppSupport.IHAppVersion.marketingAndBuild` the moment
// `AcknowledgementsView` needed the identical value too (the repo's
// modularity rule).
import IHAPI
import IHAppSupport
import IHDesign
import SwiftUI

/// The Settings screen — appearance, accessibility, privacy, account, and
/// (developer builds only) the API-environment override.
public struct SettingsView: View {
    /// Read-only, for the Account row's "signed in as …" summary. Accessing
    /// its `@Observable` state inside `body` is enough for SwiftUI to refresh
    /// this row when the session changes — no `@Bindable` needed for a
    /// read-only reference.
    private let rootViewModel: AppRootViewModel
    /// D-094: device-only switch for hiding the song buttons while reading.
    @AppStorage(IHReadingKeys.fadeButtons) private var fadeSongButtons = true
    /// D-102: device-only switch for keeping the screen awake while a song is open.
    @AppStorage(IHReadingKeys.keepAwake) private var keepScreenAwake = true
    /// D-075: device-only switch for the "Show on TV" button on songs.
    @AppStorage(ShowOnTVButton.showButtonKey) private var showTVButton = true

    /// The settings the pickers/toggles below bind to. `@Bindable` so
    /// `$settings.theme` etc. yield the two-way bindings `Picker`/`Toggle`
    /// require; the model's own `didSet` observers do the persistence.
    @Bindable private var settings: SettingsViewModel

    /// #185 — flips the "Keyboard Shortcuts" row's sheet; see this file's
    /// header for why this is reachable from every platform, not just macOS.
    @State private var isPresentingKeyboardShortcuts = false

    public init(rootViewModel: AppRootViewModel, settings: SettingsViewModel) {
        self.rootViewModel = rootViewModel
        self._settings = Bindable(settings)
    }

    public var body: some View {
        Form {
            accountSection
            appearanceSection
            openingSection
            accessibilitySection
            storageSection
            activitySection
            privacySection
            #if os(iOS) || os(macOS) || os(visionOS)
            if rootViewModel.sessionState.isSignedIn, rootViewModel.offersProfileScreens {
                HistoryPauseRow(rootViewModel: rootViewModel) // #2300 A6
            }
            #endif
            helpSection
            #if DEBUG
            developerSection
            #endif
            aboutSection
        }
        .navigationTitle("Settings")
        .sheet(isPresented: $isPresentingKeyboardShortcuts) {
            KeyboardShortcutsOverlayView()
        }
    }

    // MARK: - Account

    /// A single navigation row into the existing `AccountView` (sign in/out,
    /// identity) — #182's "include the Account section (embed/link the
    /// existing `AccountView`)". The subtitle summarises session state so the
    /// user sees at a glance whether they're signed in without drilling in.
    private var accountSection: some View {
        Section {
            NavigationLink {
                AccountView(rootViewModel: rootViewModel)
            } label: {
                Label {
                    VStack(alignment: .leading, spacing: 2) {
                        Text("Account")
                        Text(accountSummary)
                            .font(.caption)
                            .foregroundStyle(.secondary)
                    }
                } icon: {
                    Image(systemName: "person.crop.circle")
                }
            }
            .accessibilityHint("Sign in or out, and manage your devices.")
            // #2300 A6: has what I changed reached my account, and is saving paused?
            if rootViewModel.sessionState.isSignedIn {
                SyncStatusLineView(rootViewModel: rootViewModel)
                SavingPausedBanner(rootViewModel: rootViewModel)
            }
        }
    }

    /// "Signed in as @name" when a session exists, otherwise a sign-in nudge.
    private var accountSummary: String {
        if rootViewModel.sessionState.isSignedIn {
            if let username = rootViewModel.currentUser?.username {
                return "Signed in as @\(username)"
            }
            return "Signed in"
        }
        return "Not signed in — tap to sign in"
    }

    // MARK: - Appearance

    /// Theme + colour-vision-deficiency pickers, mirroring the web's
    /// `ihymns_theme` / `ihymns_cvd_mode` choices one-for-one (see
    /// `IHAppearanceTheme` / `IHCVDMode`).
    private var appearanceSection: some View {
        Section("Appearance") {
            Picker("Theme", selection: $settings.theme) {
                ForEach(IHAppearanceTheme.allCases, id: \.self) { theme in
                    Text(theme.displayName).tag(theme)
                }
            }

            Picker("Colour Vision", selection: $settings.cvdMode) {
                ForEach(IHCVDMode.allCases, id: \.self) { mode in
                    Text(mode.displayName).tag(mode)
                }
            }
            .accessibilityHint("Changes colours to suit your type of colour vision.")

            #if os(iOS)
            AppIconChoiceRow() // D-221, iPhone and iPad only
            NavigationLink {
                TabBarSettingsView()
            } label: {
                Label("Tab Bar", systemImage: "dock.rectangle")
            }
            #endif
        }
    }

    // MARK: - Opening (D-051)

    /// "Show opening" (on by default) and "Opening sound" (off by default). Same switches on every platform.
    private var openingSection: some View {
        Section {
            IHOpeningSettingsRows()
        } header: {
            Text("Opening")
        } footer: {
            Text("The short animation when iHymns starts. It plays once each time the app opens, and you can tap to skip it. The sound is off unless you turn it on, follows your silent switch, and never stops other audio. With Reduce Motion on, you see a still picture that fades instead.")
        }
    }

    // MARK: - Accessibility

    private static var hasHideButtons: Bool {
        #if os(iOS)
        true
        #else
        false
        #endif
    }

    private static var hasKeepAwake: Bool {
        #if os(visionOS)
        false
        #else
        true
        #endif
    }

    /// The dyslexia-friendly reading toggle (#1412). This screen persists the
    /// choice; `RootContainerView` reads it back into the `\.ihReadingMode`
    /// environment so the lyric views actually re-render (that wiring is
    /// #1412's job).
    private var accessibilitySection: some View {
        Section {
            ReadingStylePicker()
                .accessibilityHint("Plain, Book or Dyslexia-Friendly letters for the words of songs.")
            ReadingLineSpacingPicker()
            Toggle("Show the TV Button on Songs", isOn: $showTVButton)
                .accessibilityHint("Turn this off if you do not use an Apple TV. The TV Remote stays under Live.")
            #if !os(visionOS)
            // Vision manages the display itself, so the switch would do nothing there.
            Toggle("Keep Screen Awake on a Song", isOn: $keepScreenAwake)
                .accessibilityHint("Stops the screen going dark while a song is open. It lets go when you leave the song or put the app away. A set-list service keeps the screen awake whatever this says.")
            #endif
            #if os(iOS)
            ShakeToShuffleToggle()
            // Only iPhone and iPad have a bottom bar to slide away; on a Mac or Vision the switch would do nothing (review 20).
            Toggle("Hide Buttons While Reading", isOn: $fadeSongButtons)
                .accessibilityHint("Slides the song buttons away as you scroll down. Tap the words to bring them back. It never happens while VoiceOver is on.")
            #endif
            Toggle("Swipe to Change Song", isOn: $settings.swipeToChangeSong)
                .accessibilityHint("Lets you move through a set list with a sideways swipe. The Previous and Next buttons always work.")
        } header: {
            Text("Accessibility")
        } footer: {
            Text(SettingsFooterText.accessibility(hasHideButtons: Self.hasHideButtons, hasKeepAwake: Self.hasKeepAwake))
        }
    }

    // MARK: - Storage & Offline

    /// A single navigation row into `OfflineStorageView` (#187) — mirrors
    /// `accountSection`'s "one row, real content lives on the pushed
    /// screen" shape.
    private var storageSection: some View {
        Section {
            NavigationLink {
                OfflineStorageView(rootViewModel: rootViewModel)
            } label: {
                Label("Storage & Offline", systemImage: "arrow.down.circle")
            }
        } footer: {
            Text("See and manage the songs you've saved for offline reading.")
        }
    }

    // MARK: - Your Activity

    /// A single navigation row into `UsageStatsView` (#1446) — mirrors
    /// `storageSection`'s "one row, real content lives on the pushed
    /// screen" shape. Local-only: see that screen's own header for why this
    /// is NOT gated on `analyticsConsentEnabled` below.
    private var activitySection: some View {
        Section {
            NavigationLink {
                UsageStatsView(rootViewModel: rootViewModel)
            } label: {
                Label("Your Activity", systemImage: "chart.bar.fill")
            }
        } footer: {
            Text("Your reading streak, most-viewed songs, and more — calculated on this device only.")
        }
    }

    // MARK: - Privacy

    /// First-party, consent-gated analytics opt-in — default OFF, no Apple
    /// ATT prompt (strategy §3.1). The persisted flag a future #189 must see
    /// as `true` before it ever sends a single ping.
    private var privacySection: some View {
        Section {
            Toggle("Share Anonymous Usage Data", isOn: $settings.analyticsConsentEnabled)
                .accessibilityHint("Off by default. Sends anonymous counts only, never who you are.")
        } header: {
            Text("Privacy")
        } footer: {
            Text("Off by default. When on, iHymns collects anonymous, first-party usage counts to improve the app — never your identity, and never shared with third parties or ad networks.")
        }
    }

    // MARK: - Help & Legal (#190)

    /// Three rows into their own screens — mirrors `storageSection`'s "one
    /// row, real content lives on the pushed screen" shape exactly.
    private var helpSection: some View {
        Section {
            NavigationLink {
                HelpView()
            } label: {
                Label("Help", systemImage: "questionmark.circle")
            }
            NavigationLink {
                LegalView()
            } label: {
                Label("Legal", systemImage: "doc.text")
            }
            NavigationLink {
                AcknowledgementsView()
            } label: {
                Label("Acknowledgements", systemImage: "text.book.closed")
            }
        }
    }

    // MARK: - Developer (DEBUG-only)

    #if DEBUG
    /// The API-environment override — Development / Beta / Production, or
    /// "Automatic" (`nil` → `APIEnvironment.defaultForBuild`). Takes effect
    /// on the NEXT launch (see `IHSettingsStore.apiEnvironmentOverride`).
    private var developerSection: some View {
        Section {
            Picker("Environment", selection: $settings.apiEnvironmentOverride) {
                Text("Automatic (\(APIEnvironment.defaultForBuild.displayName))")
                    .tag(APIEnvironment?.none)
                ForEach(APIEnvironment.allCases, id: \.self) { environment in
                    Text(environment.displayName).tag(APIEnvironment?.some(environment))
                }
            }
        } header: {
            Text("Developer")
        } footer: {
            Text("Which backend copy this device talks to. Takes effect the next time you open the app. Developer builds only.")
        }
    }
    #endif

    // MARK: - About

    /// App version + build, read straight from the shell's `Info.plist` so it
    /// always matches the installed binary (never a hard-coded string that
    /// could drift from `Config/Versioning.xcconfig`).
    private var aboutSection: some View {
        Section("About") {
            LabeledContent("Version", value: IHAppVersion.marketingAndBuild)
            Button {
                isPresentingKeyboardShortcuts = true
            } label: {
                Label("Keyboard Shortcuts", systemImage: "keyboard")
            }
            .accessibilityHint("Shows the list of keyboard shortcuts.")
        }
    }
}


/// The small print under the Accessibility settings, written so it names only the switches this device has.
enum SettingsFooterText {
    static func accessibility(hasHideButtons: Bool, hasKeepAwake: Bool) -> String {
        var onDevice = ["Book", "Line Spacing"]
        if hasKeepAwake { onDevice.append("Keep Screen Awake on a Song") }
        if hasHideButtons { onDevice.append("Hide Buttons While Reading") }
        onDevice.append("the TV button switch")
        let list = onDevice.dropLast().joined(separator: ", ") + " and " + onDevice.last!
        return "Letter Style sets the letters used for the words of songs: Plain, Book (a printed-hymnbook look) or Dyslexia-Friendly (a special font with extra spacing). The Dyslexia-Friendly choice follows you to your other devices when you are signed in; \(list) are saved on this device only. Letter Style and Line Spacing can also be changed from the Aa button on any song. Swipe to Change Song lets you move through a set list with a sideways swipe; the Previous and Next buttons always work.\(hasKeepAwake ? " A set-list service keeps the screen awake whatever Keep Screen Awake on a Song says." : "")"
    }
}
