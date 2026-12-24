// ProjectionSceneView.swift
// IHFeatures
//
// ELI5: The actual tvOS "Project" screen — the full-bleed canvas from
// `ProjectionCanvasView`, PLUS the Siri Remote acting as the FIRST driver of
// `ProjectionViewModel` (swipe to move through the song; Play/Pause = next section,
// hold = blank, see `TVPlayPausePressView`), PLUS a translucent control strip and a song picker so an
// operator can actually get a song on screen in the first place.
//
// DETAILED: #1504 (`.claude/apple-phase2-pr5-spec.md` §5.2). This is the
// FIRST of the seam's three eventual drivers (§1: Siri Remote here, the LAN
// bridge in PR-6, a server-poll loop in PR-15) — every intent below calls
// the EXACT SAME `ProjectionViewModel` methods PR-6's bridge will call from
// `TVListenerActor.controlEvents`, proving the seam is genuinely
// driver-agnostic rather than accidentally Siri-Remote-shaped.
//
// The Siri-Remote-only modifiers (`.onMoveCommand`/`.onPlayPauseCommand`,
// tvOS-exclusive SwiftUI APIs) are `#if os(tvOS)`-guarded so this file still
// compiles for the macOS `swift test`/build gate (spec §5.2) — the tap-to-
// reveal-strip gesture is guarded alongside them, since `isStripVisible`
// starts already-`true` on every OTHER platform (there is no remote swipe
// to "reveal" it with there; strategy §2.2's projector role is tvOS-only).
import IHAppSupport
import IHDesign
import IHLive
import IHModels
import SwiftUI

/// The tvOS projection screen: canvas + Siri-Remote driver + control strip
/// + song picker.
public struct ProjectionSceneView: View {
    let rootViewModel: AppRootViewModel
    let viewModel: ProjectionViewModel

    /// Whether the translucent control strip is showing — starts hidden on
    /// tvOS (a Siri-Remote tap reveals it, strategy §2.2), always visible
    /// everywhere else (previews/other platforms have no such gesture).
    @State private var isStripVisible: Bool

    /// Manually opened via the "Choose Song" strip button — `showPicker`
    /// below ALSO forces this true whenever no song is loaded at all, so
    /// the picker can't be dismissed away from a genuinely empty screen.
    @State private var isPickingSong = false

    /// The last `.failed`/`.unavailable` message from `selectSong`, if any
    /// — a transient overlay `Text` (spec §5.2's "fetch-failure surface").
    @State private var selectSongMessage: String?

    /// Which page of a long section the TV is showing, and how many the canvas says there are.
    /// Pages live INSIDE one section: the section number other devices see never changes (#2337).
    @State private var pageIndex = 0
    @State private var pageCount = 1

    /// The one-time remote picture (#2339) and the number pad (#2340).
    @State private var isShowingRemoteHelp = false
    @State private var isEnteringNumber = false
    private let remoteHelpStore = TVRemoteHelpStore()

    /// Keep-awake and the quiet idle screen (#2342). Time is checked every few seconds.
    @State private var idle = TVIdleController(owner: "project")
    @Environment(\.scenePhase) private var scenePhase
    @Environment(\.accessibilityReduceMotion) private var reduceMotion
    /// X1 (#2349): VoiceOver puts the strip on screen by itself; high contrast can also be set by hand.
    @Environment(\.accessibilityVoiceOverEnabled) private var voiceOverRunning
    @AppStorage(TVAccessibilitySettings.highContrastKey) private var handSetHighContrast = false

    /// Where the Siri Remote's focus starts: on the first strip button when the strip is up, else the screen.
    private enum FocusTarget: Hashable { case screen, stripFirst }
    @FocusState private var focus: FocusTarget?

    /// The strip is shown when asked for (a click) or whenever VoiceOver is on.
    private var stripShown: Bool {
        TVAccessibilityRules.stripIsShown(requested: isStripVisible, voiceOverRunning: voiceOverRunning)
    }

    public init(rootViewModel: AppRootViewModel, viewModel: ProjectionViewModel) {
        self.rootViewModel = rootViewModel
        self.viewModel = viewModel
        #if os(tvOS)
        _isStripVisible = State(initialValue: false)
        #else
        _isStripVisible = State(initialValue: true)
        #endif
    }

    public var body: some View {
        TVPlayPausePressView(
            isEnabled: !showPicker && !isEnteringNumber,
            isHelpShowing: isShowingRemoteHelp,
            onPress: { idle.noteInput(); _ = viewModel.handlePlayPause($0, advance: advanceSection) },
            onHelpDismiss: dismissRemoteHelp
        ) { screen }
    }

    private var screen: some View {
        ZStack(alignment: .bottom) {
            canvas
            if stripShown { controlStrip }
            if let selectSongMessage { errorOverlay(selectSongMessage) }
            if showPicker { songPicker }
            if isEnteringNumber { numberPad }
            if isShowingRemoteHelp { TVRemoteHelpOverlay(onClose: dismissRemoteHelp) }
            if idle.showsIdleScreen { TVIdleView(onWake: { idle.noteInput() }) }
        }
        .animation(reduceMotion ? nil : .easeInOut(duration: 1.5), value: idle.showsIdleScreen)
        .defaultFocus($focus, stripShown ? .stripFirst : .screen)
        .task { await rootViewModel.loadCatalogueIfNeeded() }
        .task {
            while !Task.isCancelled {
                try? await Task.sleep(for: .seconds(15))
                idle.tick()
            }
        }
        .onAppear { syncIdle() }
        .onDisappear { idle.release() }
        .onChange(of: viewModel.displayState) { syncIdle() }
        .onChange(of: isPickingSong) { syncIdle() }
        .onChange(of: isEnteringNumber) { syncIdle() }
        .onChange(of: scenePhase) { idle.setSceneActive(scenePhase == .active) }
        .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { _ in
            // A sign-out or a change of what this TV may show: let go first, then look at what is really left.
            idle.release()
            Task { @MainActor in syncIdle() }
        }
        .onChange(of: viewModel.position) { pageIndex = 0 }
        .onChange(of: pageIndex) {
            // A long section is shown a page at a time: say which page, never the words.
            if voiceOverRunning && pageCount > 1 { AccessibilityNotification.Announcement("Page \(pageIndex + 1) of \(pageCount)").post() }
        }
        .onChange(of: selectSongMessage) { _, message in
            if let message { AccessibilityNotification.Announcement(message).post() }
        }
        .onChange(of: viewModel.song?.songId) {
            pageIndex = 0
            syncIdle()
            if viewModel.song != nil && selectSongMessage == Self.signInNotice {
                selectSongMessage = nil
                isPickingSong = false
            }
            showRemoteHelpIfFirstTime()
        }
        .onAppear(perform: showRemoteHelpIfFirstTime)
        .onReceive(NotificationCenter.default.publisher(for: .tvRemoteHelpRequested)) { _ in
            isShowingRemoteHelp = true
        }
        #if os(tvOS)
        .focusable()
        .focused($focus, equals: .screen)
        .onMoveCommand(perform: handleMove)
        .onTapGesture { idle.noteInput(); isStripVisible.toggle() }
        #endif
    }

    /// Tells the idle controller what is on this screen. A song, a blackout, a logo, a freeze or an
    /// open picker or number pad all count as "something is up".
    private func syncIdle() {
        let somethingUp = viewModel.song != nil || viewModel.displayState != .lyrics || isPickingSong || isEnteringNumber
        idle.update(showingSomething: somethingUp)
    }

    /// "Next section" for the Play/Pause button: walks the pages of a long verse first, like a
    /// swipe right does.
    private func advanceSection() {
        if pageIndex < pageCount - 1 && viewModel.position.lineIndex == nil { pageIndex += 1 } else { viewModel.nextComponent() }
    }

    private func showRemoteHelpIfFirstTime() {
        if viewModel.song != nil && !remoteHelpStore.hasSeen { isShowingRemoteHelp = true }
    }

    private func dismissRemoteHelp() {
        remoteHelpStore.markSeen()
        isShowingRemoteHelp = false
    }

    private var numberPad: some View {
        TVNumberPadView(
            catalogue: rootViewModel.loadedCatalogue,
            onShow: { summary in
                isEnteringNumber = false
                selectSong(summary)
            },
            onClose: { isEnteringNumber = false }
        )
    }

    private var canvas: some View {
        let content = viewModel.renderedContent
        return ProjectionCanvasView(
            song: content.song,
            componentIndex: content.position.componentIndex,
            lineIndex: content.position.lineIndex,
            displayState: viewModel.displayState,
            isLoading: viewModel.isLoadingSong,
            textScale: viewModel.textScale,
            style: TVAccessibilityRules.projectionStyle(handSetHighContrast: handSetHighContrast,
                backdrop: ProjectionBackdrop(themeHint: viewModel.appearanceThemeHint)),
            pageIndex: pageIndex,
            isCaptionPinned: stripShown,
            onPageCountChange: { pageCount = $0 }
        )
        .tvProjectionAccessibility(viewModel)
    }

    /// Auto-shown whenever nothing is projected yet — the real affordance
    /// for "the canvas has no song selected" (`ProjectionCanvasView`'s own
    /// placeholder text just describes that state, it doesn't offer a fix).
    private var showPicker: Bool {
        isPickingSong || (viewModel.song == nil && !isEnteringNumber)
    }

    #if os(tvOS)
    private func handleMove(_ direction: MoveCommandDirection) {
        idle.noteInput()
        switch direction {
        case .left:
            if pageIndex > 0 && viewModel.position.lineIndex == nil { pageIndex -= 1 } else { viewModel.prevComponent() }
        case .right:
            if pageIndex < pageCount - 1 && viewModel.position.lineIndex == nil { pageIndex += 1 } else { viewModel.nextComponent() }
        case .up: viewModel.prevLine()
        case .down: viewModel.nextLine()
        @unknown default: break
        }
    }

    #endif

    /// Lyrics · Blackout · Logo · Freeze/Unfreeze · Choose Song — every
    /// button calls straight into `ProjectionViewModel`, the same intents a
    /// future LAN remote (PR-6) would issue.
    private var controlStrip: some View {
        VStack(spacing: 16) {
            HStack(spacing: 20) {
                Button("Lyrics") { viewModel.setDisplayState(.lyrics) }
                    .focused($focus, equals: .stripFirst)
                Button("Blackout") { viewModel.setDisplayState(.blackout) }
                Button("Logo") { viewModel.setDisplayState(.logo) }
                Button(viewModel.displayState == .frozen ? "Unfreeze" : "Freeze") {
                    viewModel.setDisplayState(viewModel.displayState == .frozen ? .lyrics : .frozen)
                }
                Button("Choose Song") { isPickingSong = true }
                Button("Number") { isEnteringNumber = true }
                if viewModel.displayState == .frozen {
                    IHBadge("Frozen", tint: IHColorTokens.accent)
                }
            }
            // X1 (#2349): Larger Text, High Contrast and (VoiceOver only) Read Words.
            TVAccessibilityControls(viewModel: viewModel)
        }
        .padding()
        .ihGlassCard()
        .padding(.bottom, 40)
        .accessibilityElement(children: .contain)
        .accessibilityLabel("Controls")
    }

    /// A focusable list of the loaded catalogue (`AppRootViewModel
    /// .filteredSongs`, unfiltered here — no search field on a projector
    /// screen) rendered with the shared `SongSummaryRow` — never a
    /// bespoke row.
    private var songPicker: some View {
        VStack(alignment: .leading, spacing: 12) {
            Text("Choose a Song").font(.title2.bold()).foregroundStyle(IHProjectionPalette.palette(for: .standard).lyric.color)
                .accessibilityAddTraits(.isHeader)
            if selectSongMessage == Self.signInNotice {
                HStack(spacing: 20) {
                    Text(Self.signInNotice).foregroundStyle(IHProjectionPalette.palette(for: .standard).lyric.color)
                    signInButton()
                }
                .accessibilityElement(children: .contain)
            }
            Button("Type a Number") { isEnteringNumber = true }
            List(rootViewModel.filteredSongs) { summary in
                Button { selectSong(summary) } label: {
                    SongSummaryRow(summary)
                }
                .buttonStyle(.plain)
                .accessibilityLabel("\(summary.songbookAbbreviation) \(summary.displayNumber), \(summary.title)")
                .accessibilityHint("Shows this song on the screen")
            }
            // `.scrollContentBackground` is unavailable on tvOS (D-1,
            // #1504) — its `List` already renders on a transparent/focus-
            // engine-driven background there, so hiding the default
            // background is only meaningful (and only compiles) elsewhere.
            #if !os(tvOS)
            .scrollContentBackground(.hidden)
            #endif
        }
        .padding()
        .background(IHProjectionPalette.palette(for: .standard).background.color.opacity(0.85))
    }

    private func selectSong(_ summary: SongSummary) {
        Task {
            switch await viewModel.selectSong(songId: summary.songId) {
            case .shown:
                selectSongMessage = nil
                isPickingSong = false
            case .unavailable:
                selectSongMessage = Self.signInNotice
            case .failed(let message):
                selectSongMessage = message
            }
        }
    }

    static let signInNotice = "Sign in on this TV to show this song."

    /// The refusal notice, with a real way forward: a large "Sign in" button.
    private func signInButton() -> some View {
        Button {
            NotificationCenter.default.post(name: .ihTVSignInRequested, object: nil)
        } label: {
            Label("Sign in", systemImage: "person.crop.circle")
                .font(.title3.bold())
                .padding(.horizontal, 24).padding(.vertical, 8)
        }
        .accessibilityLabel("Sign in")
        .accessibilityHint("Opens Settings, Account, to sign in on this TV.")
    }

    private func errorOverlay(_ message: String) -> some View {
        Text(message)
            .foregroundStyle(IHProjectionPalette.palette(for: .standard).lyric.color)
            .padding()
            .ihGlassCard()
            .padding(.top, 40)
    }
}
