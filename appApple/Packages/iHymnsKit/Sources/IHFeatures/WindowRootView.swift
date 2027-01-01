// WindowRootView.swift
// iHymns (IHFeatures)
//
// ELI5: The content of ONE app window. Each window has its own place in the app (its own tab, its own open
// song, its own reading spread), so two windows on an iPad or an open iPhone Duo do not move together.
//
// DETAILED (#2283 step 14, plan 6.4; step 13 for the screen): `IHymnsApp` used to build one
// `AppNavigationState` and one pending-link slot for the whole app. They now live here, per window, in
// `@State`; the app-wide pieces (`AppRootViewModel`, the `WindowRegistry` mailbox, the `PhonePresenter`) are
// passed in. A window:
//  - registers itself with the registry (so Siri / Shortcuts requests reach the window used last) and
//    marks itself active when its scene becomes active;
//  - handles the links aimed at it (`onOpenURL`, web-link and Spotlight activities, and `pendingDeepLink`),
//    exactly as `IHymnsApp` did, so a new window opened for a song (`NewWindowRequest`) shows that song;
//  - keeps its own saved place (`@SceneStorage` in `AdaptiveTabShell` is already per scene);
//  - publishes its state as a focused scene value so Mac menu commands act on the focused window;
//  - on iPhone/iPad (iOS 27.0+) registers the outside-screen content, enabled only in the active window;
//  - empties the outside screen when what the reader may see changes (content scope, sign-in): D-017.
#if os(iOS) || os(macOS) || os(visionOS)
import CoreSpotlight
#endif
import IHAppSupport
import IHDesign
import SwiftUI

/// The focused window's navigation state, for Mac menu commands.
public struct WindowNavigationKey: FocusedValueKey {
    public typealias Value = AppNavigationState
}

extension FocusedValues {
    public var ihWindowNavigation: AppNavigationState? {
        get { self[WindowNavigationKey.self] }
        set { self[WindowNavigationKey.self] = newValue }
    }
}

public struct WindowRootView: View {
    private let rootViewModel: AppRootViewModel
    private let registry: WindowRegistry
    private let presenter: PhonePresenter?

    @State private var windowId = UUID()
    @State private var navigationState = AppNavigationState()
    @State private var incomingDeepLink: DeepLink?
    @Environment(\.openURL) private var openURL
    @Environment(\.scenePhase) private var scenePhase

    public init(rootViewModel: AppRootViewModel, registry: WindowRegistry, presenter: PhonePresenter?) {
        self.rootViewModel = rootViewModel
        self.registry = registry
        self.presenter = presenter
    }

    public var body: some View {
        RootContainerView(viewModel: rootViewModel, navigationState: navigationState, incomingDeepLink: $incomingDeepLink)
            .environment(presenter)
            // The animated opening (D-051): once per launch, over the first screen, tap to skip.
            .ihOpening()
            .phonePresentAccessory(presenter, isActiveWindow: registry.isActive(id: windowId))
            .focusedSceneValue(\.ihWindowNavigation, navigationState)
            #if os(iOS)
            .modifier(ShakeToShuffle(rootViewModel: rootViewModel, navigationState: navigationState, presenter: presenter) {
                registry.isActive(id: windowId)
            })
            #endif
            .onOpenURL { handle(url: $0) }
            .onContinueUserActivity(NSUserActivityTypeBrowsingWeb) { activity in
                guard let url = activity.webpageURL else { return }
                handle(url: url)
            }
            .modifier(SpotlightTapModifier { handle(url: $0) })
            .onContinueService { continueService($0) }
            .onChange(of: navigationState.pendingDeepLink) { _, newValue in
                guard let newValue else { return }
                incomingDeepLink = newValue
                navigationState.pendingDeepLink = nil
            }
            .onChange(of: registry.mailbox.pendingDeepLink) { _, _ in registry.drainMailbox() }
            .onChange(of: registry.mailbox.selectedSection) { _, _ in registry.drainMailbox() }
            .onChange(of: scenePhase, initial: true) { _, phase in
                if phase == .active { registry.markActive(id: windowId) }
            }
            .onChange(of: rootViewModel.appStatus?.contentScope) { _, _ in presenter?.clear() }
            .onChange(of: rootViewModel.sessionState.isSignedIn) { _, _ in presenter?.clear() }
            .onAppear {
                registry.register(id: windowId, state: navigationState)
                if scenePhase == .active { registry.markActive(id: windowId) }
            }
            .onDisappear { registry.unregister(id: windowId) }
    }

    /// A service handed off from another device (#2305 A6): decided from THIS device's own live set lists, by slot.
    /// Missing set list or slot: land on the set lists, start nothing.
    private func continueService(_ target: ServiceHandoff.Target) {
        navigationState.libraryShelf = .setlists
        switch ServiceHandoff.resolve(target, in: rootViewModel.setlists) {
        case .openService(let songId, let slot):
            let context = SongNavigationContext(songIds: rootViewModel.setlists.first { $0.id == target.setlistId }?.songs.map(\.songId) ?? [songId])
            navigationState.show(.pager(SongPagerRequest(songId: songId, context: context, setlistId: target.setlistId, slot: slot)), in: .library)
        case .openSetlist(let id):
            navigationState.show(.setlist(id), in: .library)
        case .missing:
            navigationState.go(to: .library)
        }
    }

    /// Resolves `url` through the router and either presents it in this window or hands it to the system browser.
    private func handle(url: URL) {
        guard let link = DeepLinkRouter.resolve(url) else {
            openURL(url)
            return
        }
        // One song opens straight from this action (#2580, see `AppNavigationState.openSong`).
        #if os(iOS)
        if case .song(let songId) = link { navigationState.openSong(songId); return }
        #endif
        incomingDeepLink = link
    }
}

/// Spotlight tap handling, on the platforms that have Spotlight (iOS, macOS, visionOS).
private struct SpotlightTapModifier: ViewModifier {
    let onURL: (URL) -> Void

    func body(content: Content) -> some View {
        #if os(iOS) || os(macOS) || os(visionOS)
        content.onContinueUserActivity(CSSearchableItemActionType) { activity in
            guard let url = SpotlightIndexer.tapURL(fromActivityUserInfo: activity.userInfo) else { return }
            onURL(url)
        }
        #else
        content
        #endif
    }
}
