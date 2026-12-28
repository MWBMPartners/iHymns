// RemoteLinkController.swift
// IHFeatures
//
// ELI5: The ONE owner of the phone's link to the TV. The TV Remote screen, the "Show on TV" buttons,
// the bar at the bottom and Siri all go through it, so leaving a screen no longer drops the TV.
// Only the "Disconnect" button ends the link.
//
// DETAILED: R1 (#2345), plan `docs/plans/apple-tv-programme.md` section R1.
//  - It is the only place a `RemoteControlCoordinator` is created (guard: `tests/test-apple-show-on-tv.js`),
//    lazily, so building this object starts no networking (`tests/test-apple-launch-crash-shapes.js`
//    and the launch rule: nothing networks before the first screen).
//  - No view stops it. Leaving the app suspends it (`setScenePhaseActive(false)`); coming back resumes
//    it quietly to the same TV, and "Show on TV" reads the TV's state before it sends (`ShowOnTVFlow`).
//  - It only looks for TVs after someone has paired or asked (battery): `prepare()` reads the saved
//    list and nothing else; the first "Show on TV" or the TV Remote screen starts the link.
//  - Prompts (choose a TV, replace someone else's song, the TV may not show it) are plain values the
//    root view shows; nothing is decided silently.
import Foundation
import IHLive
import IHModels
import Observation

@MainActor
@Observable
public final class RemoteLinkController {
    /// The app-wide instance (the Watch relay hub and Siri's intent reach it the same way).
    public static let shared = RemoteLinkController()

    /// Something the person has to answer or read after "Show on TV".
    public enum Prompt: Equatable {
        case chooseTV([TVChoice], songId: SongID)
        case confirmReplace(tvName: String, songId: SongID)
        /// The TV may not show this song: it needs a sign-in (S2).
        case notAvailable(tvName: String)
        case unreachable(tvName: String?)
        case notConfirmed(tvName: String, songId: SongID)
        case noTV
    }

    public struct TVChoice: Equatable, Identifiable, Sendable {
        public let fingerprint: String
        public let name: String
        public var id: String { fingerprint }
    }

    /// The two lines shown when "Show on TV" is tapped with no TV paired (D-075).
    public static let noTVExplanation = "Show on TV puts this song on your Apple TV's big screen.\nFirst pair your TV: open iHymns on the TV, then scan the code it shows."

    public var prompt: Prompt?
    /// True while one "Show on TV" is being worked out (a second tap does nothing: no double send).
    public private(set) var isShowing = false
    /// At least one TV is paired, so the "Show on TV" buttons and the bar are offered.
    public private(set) var hasPairedTV = false

    @ObservationIgnored private var coordinatorStorage: RemoteControlCoordinator?
    @ObservationIgnored private let makeCoordinator: @MainActor () -> RemoteControlCoordinator
    /// The song this phone last put on the TV, by TV fingerprint. In memory only.
    @ObservationIgnored private var lastSent: [String: SongID] = [:]
    @ObservationIgnored private var pollInterval: Duration = .milliseconds(60)

    public convenience init() {
        self.init(makeCoordinator: { RemoteControlCoordinator() })
    }

    /// For tests: hand in a coordinator built on an in-memory store.
    init(makeCoordinator: @escaping @MainActor () -> RemoteControlCoordinator) {
        self.makeCoordinator = makeCoordinator
    }

    /// The one coordinator, built the first time something needs it.
    public var coordinator: RemoteControlCoordinator {
        if let coordinatorStorage { return coordinatorStorage }
        let made = makeCoordinator()
        coordinatorStorage = made
        return made
    }

    /// The ONE "also mirror to web congregants" controller (review S3). Every remote screen (the TV
    /// Remote section, the sheet from a song, the sheet from the bar) reads this same object, so
    /// opening a second one never forgets that mirroring is switched on. `make` runs only the first time.
    @ObservationIgnored private var mirrorStorage: ServiceMirrorController?

    public func serviceMirror(making make: () -> ServiceMirrorController) -> ServiceMirrorController {
        if let mirrorStorage { return mirrorStorage }
        let made = make()
        mirrorStorage = made
        coordinator.serviceMirror = made
        return made
    }

    // MARK: - Where the questions are shown (review S5)

    /// The screens that can show a "Show on TV" question, oldest first, kept PER WINDOW (an iPad or Mac
    /// can have several). The question is shown by the newest screen of the window that was tapped: when
    /// a song is open in a sheet, the sheet's host asks (a question hung on the screen under a sheet
    /// cannot appear), and when the sheet closes the one underneath takes over.
    public private(set) var promptHostsByWindow: [UUID: [UUID]] = [:]
    /// The window whose button was tapped last; the question is asked there (nil: any window).
    public private(set) var askingWindow: UUID?

    /// The place hosts are kept when a screen has no window id (a wiring slip): "any window".
    static let anyWindow = UUID(uuidString: "00000000-0000-0000-0000-000000000000")!

    public func registerPromptHost(_ id: UUID, window: UUID?) {
        let window = window ?? Self.anyWindow
        var hosts = promptHostsByWindow[window] ?? []
        if !hosts.contains(id) { hosts.append(id) }
        promptHostsByWindow[window] = hosts
    }

    public func unregisterPromptHost(_ id: UUID, window: UUID?) {
        let window = window ?? Self.anyWindow
        var hosts = promptHostsByWindow[window] ?? []
        hosts.removeAll { $0 == id }
        promptHostsByWindow[window] = hosts.isEmpty ? nil : hosts
    }

    /// True when `id` is the screen that should show the current question.
    /// A missing window id is filed under the "any window" key. What that does: a screen with no window id
    /// answers whichever window was tapped (it is the newest there); and when the tap itself has no window id,
    /// the newest screen of EVERY window answers. So a wiring slip shows the question (possibly in more than
    /// one window) instead of failing silently.
    public func isPromptHost(_ id: UUID, window: UUID?) -> Bool {
        let window = window ?? Self.anyWindow
        if let askingWindow, window != Self.anyWindow, askingWindow != window { return false }
        return promptHostsByWindow[window]?.last == id
    }

    /// Whether a coordinator has been built yet (a scene change never builds one).
    var hasCoordinator: Bool { coordinatorStorage != nil }

    // MARK: - Lifecycle

    /// Reads the trusted-TV list so the buttons know whether to show. No networking. Safe to repeat.
    public func prepare() async {
        await coordinator.loadSavedTVs()
        refreshPairedFlag()
    }

    /// Re-reads "is a TV paired" from the coordinator (after pairing or forgetting a TV).
    public func refreshPairedFlag() {
        hasPairedTV = hasCoordinator && !coordinator.savedTVs.isEmpty
    }

    /// Called from the app root when the scene goes active or to the background.
    public func setScenePhaseActive(_ active: Bool) async {
        guard hasCoordinator, coordinator.isStarted else { return }
        await coordinator.setScenePhaseActive(active)
    }

    /// The TV Remote screen's "I'm showing" call: starts the link (a repeat does nothing).
    public func startLink() async {
        await coordinator.start()
        refreshPairedFlag()
    }

    /// The one explicit end of the link ("Disconnect").
    public func disconnect() async {
        guard hasCoordinator else { return }
        await coordinator.disconnect()
    }

    // MARK: - What the bar shows

    public struct NowShowing: Equatable {
        public enum Link: Equatable { case connected, connecting, reconnecting }
        public let tvName: String
        public let songId: SongID?
        public let link: Link
    }

    /// `nil` when no link is up or coming up.
    public var nowShowing: NowShowing? {
        guard hasCoordinator else { return nil }
        switch coordinator.uiPhase {
        case .controlling(let tvName, let state): return NowShowing(tvName: tvName, songId: state.songId, link: .connected)
        case .connecting(let tvName, _): return NowShowing(tvName: tvName, songId: nil, link: .connecting)
        case .reconnecting(let tvName, _), .suspended(let tvName): return NowShowing(tvName: tvName, songId: nil, link: .reconnecting)
        case .browsing, .codeEntry, .confirmingFingerprint: return nil
        }
    }

    /// The connected TV's name, for Siri's check. `nil` when not connected.
    public var connectedTVName: String? {
        guard hasCoordinator, case .controlling(let name, _) = coordinator.uiPhase else { return nil }
        return name
    }

    public func nextSection() { send(.nextComponent) }
    public func previousSection() { send(.prevComponent) }
    /// R2 (#2346): "warm up this song on the TV", used for the next song of a set list.
    public func prepareOnTV(_ songId: SongID) { send(.prepare(songId: songId)) }

    private func send(_ message: IHRPMessage) {
        guard hasCoordinator else { return }
        Task { await coordinator.sendIntent(message) }
    }

    // MARK: - Show on TV

    /// "Show on TV" from a button. Returns at once; the result is `prompt` (or nothing, on success).
    public func showOnTV(_ songId: SongID, from window: UUID? = nil) {
        askingWindow = window
        // No TV paired: explain and offer pairing straight away, WITHOUT starting any networking, so the
        // phone's local-network question never appears before the person has chosen to pair (D-075).
        if !hasPairedTV {
            prompt = .noTV
            return
        }
        Task { _ = await showOnTV(songId, interactive: true, confirmedReplace: false) }
    }

    /// The prompt's "Replace" answer.
    public func confirmReplace(songId: SongID) {
        prompt = nil
        Task { _ = await showOnTV(songId, interactive: true, confirmedReplace: true) }
    }

    /// The prompt's "Choose this TV" answer.
    public func choose(_ choice: TVChoice, songId: SongID) {
        prompt = nil
        Task { _ = await showOnTV(songId, interactive: true, confirmedReplace: false, fingerprint: choice.fingerprint) }
    }

    public func dismissPrompt() { prompt = nil }

    /// The whole flow. `interactive` false (Siri) never sets a prompt; the outcome is returned instead.
    @discardableResult
    public func showOnTV(
        _ songId: SongID, interactive: Bool, confirmedReplace: Bool, fingerprint: String? = nil
    ) async -> ShowOnTVResult {
        guard !isShowing else { return .busy }
        isShowing = true
        defer { isShowing = false }
        await startLink()
        // Which TV?
        if !isControlling {
            let saved = coordinator.savedTVs
            if saved.isEmpty { return finish(.noTV, interactive: interactive) }
            let target: PairedTVRecord
            if let fingerprint, let match = saved.first(where: { $0.fingerprintHex == fingerprint }) {
                target = match
            } else if saved.count == 1, let only = saved.first {
                target = only
            } else {
                let choices = saved.map { TVChoice(fingerprint: $0.fingerprintHex, name: $0.name) }
                return finish(.chooseTV(choices, songId: songId), interactive: interactive)
            }
            coordinator.connectToSaved(fingerprint: target.fingerprintHex)
        }
        let tvName = nowShowing?.tvName ?? coordinator.savedTVs.first?.name ?? "the TV"
        let fingerprint = coordinator.currentFingerprint
        let outcome = await ShowOnTVFlow.run(
            songId: songId, link: self, lastSentByThisPhone: fingerprint.flatMap { lastSent[$0] }, confirmedReplace: confirmedReplace
        )
        switch outcome {
        case .shown, .alreadyShowing:
            if let fingerprint { lastSent[fingerprint] = songId }
            return .shown
        case .needsReplaceConfirmation:
            return finish(.confirmReplace(tvName: tvName, songId: songId), interactive: interactive)
        case .notAvailable: return finish(.notAvailable(tvName: tvName), interactive: interactive)
        case .unreachable: return finish(.unreachable(tvName: tvName), interactive: interactive)
        case .notConfirmed: return finish(.notConfirmed(tvName: tvName, songId: songId), interactive: interactive)
        }
    }

    /// What `showOnTV(_:interactive:…)` reports (Siri reads it; buttons read `prompt`).
    public enum ShowOnTVResult: Equatable {
        case shown
        case busy
        case needs(Prompt)
    }

    private func finish(_ prompt: Prompt, interactive: Bool) -> ShowOnTVResult {
        if interactive { self.prompt = prompt }
        return .needs(prompt)
    }

    private var isControlling: Bool { connectedTVName != nil }
}

// MARK: - The link the flow reads and writes

extension RemoteLinkController: ShowOnTVLinking {
    var refusalCount: Int { coordinator.contentRefusalCount }

    private var latestState: IHRPState? {
        guard case .controlling(_, let state) = coordinator.uiPhase else { return nil }
        return state
    }

    func waitForControlling(timeout: TimeInterval) async -> IHRPState? {
        await poll(timeout: timeout) { self.latestState }
    }

    func waitForState(timeout: TimeInterval, matches: @escaping @Sendable (IHRPState) -> Bool) async -> IHRPState? {
        let refusals = coordinator.contentRefusalCount
        return await poll(timeout: timeout) {
            if self.coordinator.contentRefusalCount > refusals { return nil }
            guard let state = self.latestState, matches(state) else { return nil }
            return state
        }
    }

    func send(_ message: IHRPMessage) async {
        await coordinator.sendIntent(message)
    }

    /// Checks `probe` about every 60 ms until it returns a value or the time is up. A refusal ends
    /// `waitForState` early (the probe sees the count change and the caller then reads it).
    private func poll(timeout: TimeInterval, _ probe: () -> IHRPState?) async -> IHRPState? {
        let deadline = Date().addingTimeInterval(timeout)
        let refusals = coordinator.contentRefusalCount
        while true {
            if let found = probe() { return found }
            if coordinator.contentRefusalCount > refusals { return nil }
            if Date() >= deadline || Task.isCancelled { return nil }
            try? await Task.sleep(for: pollInterval)
        }
    }
}
