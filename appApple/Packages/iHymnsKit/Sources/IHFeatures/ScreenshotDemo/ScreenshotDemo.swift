// ScreenshotDemo.swift
// IHFeatures / ScreenshotDemo
//
// ELI5: The on/off switch for "demo mode", used only to photograph the app
// for the App Store. Debug builds only; a Release build has no such switch.
//
// DETAILED: Turned on by the launch argument `-IHYMNS_SCREENSHOT_DEMO` (and
// optionally `-IHYMNS_DEMO_SCREEN <home|songbooks|search|song|settings>`,
// `-IHYMNS_DEMO_SONG <HYM-0001>`, `-IHYMNS_DEMO_QUERY <text>`). Everything
// is inside `#if DEBUG`, so App Review never sees hidden functionality
// (issue #2275, decisions 013..016).
#if DEBUG
import Foundation
#if os(macOS)
import AppKit
#endif
import IHAPI
import IHAppSupport
import IHAuth
import IHLive
import IHModels
import IHPersistence

public enum ScreenshotDemo {
    public static var isEnabled: Bool { ProcessInfo.processInfo.arguments.contains("-IHYMNS_SCREENSHOT_DEMO") }

    private static func argument(_ name: String) -> String? {
        let args = ProcessInfo.processInfo.arguments
        guard let index = args.firstIndex(of: name), index + 1 < args.count else { return nil }
        return args[index + 1]
    }

    /// Builds the app's view model on the pretend server, an in-memory
    /// database and an empty token store (signed out, no personal data).
    @MainActor
    public static func makeViewModel() -> AppRootViewModel {
        IHSettingsStore().hasSeenOnboarding = true
        #if os(macOS)
        sizeMacWindow()
        #endif
        let apiClient = APIClient(environment: .dev, session: DemoURLProtocol.makeSession())
        let session = SessionController(tokenStore: DemoTokenStore(), apiClient: apiClient)
        // swiftlint:disable:next force_try
        let store = try! OfflineStore(path: nil)
        return AppRootViewModel(
            sessionController: session,
            apiClient: apiClient,
            offlineStore: store,
            liveFollowEngine: LiveFollowEngine(apiClient: apiClient),
            serviceModeEngine: ServiceModeEngine(apiClient: apiClient)
        )
    }

    #if os(macOS)
    /// Sizes the Mac window to exactly 1440 x 900 points (2880 x 1800 pixels on a
    /// Retina screen, one of the sizes App Store Connect accepts for the Mac).
    @MainActor
    static func sizeMacWindow() {
        Task { @MainActor in
            try? await Task.sleep(for: .seconds(1))
            if ProcessInfo.processInfo.arguments.contains("-IHYMNS_DEMO_DARK") { NSApp.appearance = NSAppearance(named: .darkAqua) }
            guard let window = NSApp.windows.first(where: { $0.isVisible }) else { return }
            window.setFrame(NSRect(x: 60, y: 60, width: 1440, height: 900), display: true)
        }
    }
    #endif

    /// Apple TV: which tab to open (Home is the first tab; the tab order lives in `TVTab`).
    static var tvTab: Int {
        switch argument("-IHYMNS_DEMO_SCREEN") {
        case "home": TVTab.home.rawValue
        case "songbooks": TVTab.songbooks.rawValue
        case "search": TVTab.search.rawValue
        case "settings": TVTab.settings.rawValue
        default: TVTab.project.rawValue
        }
    }

    /// Apple TV: a song to put on the big screen, when the "project" screen is asked for.
    static var tvProjectedSong: SongID? {
        argument("-IHYMNS_DEMO_SCREEN") == "song" ? SongID(rawValue: argument("-IHYMNS_DEMO_SONG") ?? "HYM-0001") : nil
    }

    /// Moves the app to the requested screen once it has started.
    @MainActor
    public static func applyLaunchRoute(model: AppRootViewModel, navigation: AppNavigationState) {
        if let query = argument("-IHYMNS_DEMO_QUERY") { model.searchText = query }
        switch argument("-IHYMNS_DEMO_SCREEN") {
        case "songbooks": navigation.go(to: .songbooks)
        case "search": navigation.go(to: .search)
        case "number": navigation.go(to: .number)
        case "library": navigation.go(to: .library)
        case "live": navigation.go(to: .live)
        case "settings": navigation.go(to: .settings)
        case "song":
            if let id = SongID(rawValue: argument("-IHYMNS_DEMO_SONG") ?? "HYM-0001") {
                // Wait until the first screen exists, so the app's own change
                // handler sees the link arrive.
                Task { @MainActor in
                    try? await Task.sleep(for: .seconds(2))
                    navigation.pendingDeepLink = .song(id)
                }
            }
        default: break
        }
    }
}

private actor DemoTokenStore: TokenStoring {
    func save(_ token: String) async throws {}
    func load() async throws -> String? { nil }
    func delete() async throws {}
}
#endif
