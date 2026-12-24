// RemoteControlSurfaceView.swift
// IHFeatures
//
// ELI5: The actual remote control — shows what song's up on the TV right
// now, and lets you jump to another song, move between verses/lines, black
// the screen out (or bring it back), and nudge the TV's look. Nothing you
// tap here changes anything ON THIS SCREEN directly — it just tells the TV
// what you want, and the TV's own next update is what actually redraws
// this screen.
//
// DETAILED: #1422 (`.claude/apple-phase2-pr7-spec.md` §6.3 — BINDING,
// Decision D-7: STATELESS/REFLECTIVE). Every control here renders from the
// `IHRPState` the coordinator's `.controlling` phase carries and every
// interaction ONLY calls `sendIntent(...)` — nothing is optimistically
// toggled locally. The TV is the single display authority (strategy
// §2.4.1) and its `.state` broadcast (which echoes our OWN intents back,
// §1.1) is the ONLY thing that ever updates this view. This is what makes
// multi-remote last-writer-wins correct BY CONSTRUCTION: when another
// remote changes the display, this surface just re-renders the next
// broadcast — there is no local shadow state to fight over.
//
// **Content INVARIANT (binding):** every intent sent from here is a
// ~200-byte navigation intent (a song id, an index, an enum case) — no
// lyric text ever crosses this seam in either direction this view can
// observe (`IHRPMessage.swift`'s own header invariant).
import IHAuth
import IHLive
import IHDesign
import IHModels
import SwiftUI

/// The actual controlling surface — see this file's header for the
/// stateless/reflective design.
public struct RemoteControlSurfaceView: View {
    let tvName: String
    let state: IHRPState
    let rootViewModel: AppRootViewModel
    let onIntent: (IHRPMessage) -> Void
    let onDisconnect: () -> Void
    /// The PR-14 Service-Mode mirror (#1425, strategy §2.4.1) — `nil` on
    /// every call site that hasn't wired one up yet (defaults to `nil` so
    /// existing/preview construction stays source-compatible).
    let serviceMirror: ServiceMirrorController?

    @State private var isPresentingSongPicker = false
    /// R2 (#2346): plays a set list on the TV one song at a time, through the app's one TV link.
    @State private var setlistDriver = RemoteSetlistDriver(link: RemoteLinkController.shared)
    /// T0 (#2332): the text size this phone last asked for, used only when an
    /// older TV does not report its own (`IHRPState.textScale` is absent).
    @State private var lastSentTextScale: Double?

    public init(
        tvName: String, state: IHRPState, rootViewModel: AppRootViewModel,
        onIntent: @escaping (IHRPMessage) -> Void, onDisconnect: @escaping () -> Void,
        serviceMirror: ServiceMirrorController? = nil
    ) {
        self.tvName = tvName
        self.state = state
        self.rootViewModel = rootViewModel
        self.onIntent = onIntent
        self.onDisconnect = onDisconnect
        self.serviceMirror = serviceMirror
    }

    @Environment(\.horizontalSizeClass) private var horizontalSizeClass

    public var body: some View {
        // #2283 step 12: on a wide screen (open Duo, iPad) the song and line controls sit beside the
        // display, look and mirror cards, each in its own scroll area. On a narrow screen (a normal or
        // closed phone) ALL the cards are in ONE scroll area, one under the other: two scroll areas
        // stacked on a phone would make the page scroll in two places at once.
        Group {
            if horizontalSizeClass == .compact {
                ScrollView {
                    VStack(spacing: 16) {
                        headerCard
                        songCard
                        sectionsCard
                        lineCard
                        setlistCard
                        displayCard
                        appearanceCard
                        mirrorCard
                    }
                    .padding()
                }
            } else {
                IHAdaptivePair(style: .split, axes: .horizontal) {
                    ScrollView {
                        VStack(spacing: 16) {
                            headerCard
                            songCard
                            lineCard
                            setlistCard
                        }
                        .padding()
                    }
                } secondary: {
                    ScrollView {
                        VStack(spacing: 16) {
                            sectionsCard
                            displayCard
                            appearanceCard
                            mirrorCard
                        }
                        .padding()
                    }
                }
            }
        }
        .navigationTitle(tvName)
        .sheet(isPresented: $isPresentingSongPicker) {
            RemoteSongPickerView(
                rootViewModel: rootViewModel,
                onSelect: { songId in onIntent(.selectSong(songId: songId, componentIndex: nil, lineIndex: nil)) },
                onPrepare: { songId in onIntent(.prepare(songId: songId)) }
            )
        }
    }

    // MARK: - 1. Header

    private var headerCard: some View {
        HStack {
            // #1562 A-1: `.combine` scoped to ONLY the status dot + name/song
            // labels — the PREVIOUS `.combine` sat on the whole `HStack`,
            // which swallowed the "Disconnect" `Button` into the SAME
            // element and made it untappable by VoiceOver (lost its button
            // trait + `.destructive` role). The Button now stays a SIBLING,
            // outside this nested group — same fix as `ServiceMirrorCard
            // .armedRow`.
            HStack {
                Circle()
                    .fill(.green)
                    .frame(width: 10, height: 10)
                    .accessibilityHidden(true)
                VStack(alignment: .leading, spacing: 2) {
                    Text(tvName).font(.headline)
                    Text(songTitleText)
                        .font(.subheadline)
                        .foregroundStyle(.secondary)
                }
            }
            .accessibilityElement(children: .combine)
            Spacer(minLength: 12)
            Button("Disconnect", role: .destructive, action: onDisconnect)
        }
        .ihGlassCard()
    }

    // MARK: - 2. Song

    private var songCard: some View {
        VStack(spacing: 12) {
            Button {
                isPresentingSongPicker = true
            } label: {
                Label("Choose Song…", systemImage: "music.note.list")
                    .frame(maxWidth: .infinity, minHeight: 44)
            }
            .buttonStyle(.borderedProminent)

            HStack {
                remoteButton("Previous verse", systemImage: "chevron.left") { onIntent(.prevComponent) }
                Spacer()
                // The TV resolves arrangement order itself — this remote
                // never counts components (`IHRPMessage.swift:89-92`).
                Text("Verse")
                    .font(.subheadline)
                    .foregroundStyle(.secondary)
                Spacer()
                remoteButton("Next verse", systemImage: "chevron.right") { onIntent(.nextComponent) }
            }
        }
        .ihGlassCard()
    }

    // MARK: - 2b. Sections and set list (R2, #2346)

    /// The song's sections, from THIS phone's own copy of the song (never the TV link).
    private var sectionsCard: some View {
        RemoteSectionsCard(state: state, rootViewModel: rootViewModel, onIntent: onIntent)
    }

    private var setlistCard: some View {
        RemoteSetlistCard(rootViewModel: rootViewModel, driver: setlistDriver)
    }

    // MARK: - 3. Line

    private var lineCard: some View {
        HStack {
            remoteButton("Previous line", systemImage: "arrow.up") { onIntent(.prevLine) }
            Spacer()
            remoteButton("Scroll up", systemImage: "arrow.up.to.line") { onIntent(.scroll(delta: -1)) }
            Spacer()
            remoteButton("Scroll down", systemImage: "arrow.down.to.line") { onIntent(.scroll(delta: 1)) }
            Spacer()
            remoteButton("Next line", systemImage: "arrow.down") { onIntent(.nextLine) }
        }
        .ihGlassCard()
    }

    // MARK: - 4. Display

    private var displayCard: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text("Display").font(.subheadline).foregroundStyle(.secondary)
            Picker("Display", selection: displayStateBinding) {
                Text("Lyrics").tag(IHRPDisplayState.lyrics)
                Text("Black").tag(IHRPDisplayState.blackout)
                Text("Logo").tag(IHRPDisplayState.logo)
                Text("Freeze").tag(IHRPDisplayState.frozen)
            }
            // `.segmented` is UNAVAILABLE on watchOS (#1549) — this screen
            // is never shown on the watch (`iHymnsWatch` links the whole
            // IHFeatures target, so it must still COMPILE there);
            // `.automatic` is a compile-only fallback, non-watch keeps
            // `.segmented` unchanged.
            #if os(watchOS)
            .pickerStyle(.automatic)
            #else
            .pickerStyle(.segmented)
            #endif
        }
        .ihGlassCard()
    }

    private var displayStateBinding: Binding<IHRPDisplayState> {
        Binding(get: { state.displayState }, set: { onIntent(.setDisplayState($0)) })
    }

    // MARK: - 5. Appearance

    private var appearanceCard: some View {
        VStack(alignment: .leading, spacing: 8) {
            Text("Appearance").font(.subheadline).foregroundStyle(.secondary)
            // `Menu` is UNAVAILABLE on watchOS (#1549) — this screen is
            // never shown on the watch (`iHymnsWatch` links the whole
            // IHFeatures target, so it must still COMPILE there); `EmptyView`
            // is a compile-only stub, non-watch keeps the real theme menu
            // unchanged.
            #if os(watchOS)
            EmptyView()
            #else
            Menu {
                ForEach(Self.themeOptions, id: \.self) { theme in
                    Button {
                        onIntent(.setAppearance(theme: theme, textScale: nil))
                    } label: {
                        // T0 (#2332): show which choice the TV reports (newer TVs only).
                        if state.backdrop == theme {
                            Label(Self.themeTitle(theme), systemImage: "checkmark")
                        } else {
                            Text(Self.themeTitle(theme))
                        }
                    }
                }
            } label: {
                Label("Theme", systemImage: "paintbrush")
            }
            #endif
            HStack {
                Text("Text Size")
                Spacer()
                Button {
                    sendTextScale(larger: false)
                } label: {
                    Image(systemName: "textformat.size.smaller")
                }
                .accessibilityLabel("Smaller text")
                Button {
                    sendTextScale(larger: true)
                } label: {
                    Image(systemName: "textformat.size.larger")
                }
                .accessibilityLabel("Larger text")
            }
        }
        .ihGlassCard()
    }

    /// The menu name for a theme id: the backdrop's own title, or the id capitalised for the extra entry.
    private static func themeTitle(_ id: String) -> String {
        ProjectionBackdrop(rawValue: id)?.title ?? id.capitalized
    }

    /// T0 (#2332): an ABSOLUTE size worked out from the TV's reported size, so
    /// every press moves it (the old fixed 0.9 / 1.1 did nothing the second time).
    private func sendTextScale(larger: Bool) {
        let next = RemoteAppearanceRules.nextTextScale(
            reported: state.textScale, lastSent: lastSentTextScale, larger: larger
        )
        lastSentTextScale = next
        onIntent(.setAppearance(theme: nil, textScale: next))
    }

    /// T0 (#2332): the song name comes from this phone's own song list, never
    /// from the TV link. "Song not available" when this account may not see it.
    private var songTitleText: String {
        guard state.songId != nil else { return "Nothing selected" }
        var songs: [SongSummary]?
        if case .loaded(let loaded) = rootViewModel.catalogueLoadState { songs = loaded }
        return RemoteAppearanceRules.displayTitle(for: state.songId, in: songs) ?? "Loading song name…"
    }

    /// The backdrop choices (L2, #2338): the ONE list `ProjectionBackdrop` (`IHDesign`), the same one the TV
    /// draws from, so the menu and the TV cannot disagree. (Before L2 these were free-text names the TV stored
    /// and ignored; the ids are unchanged, so an older TV still just stores them.) "highContrast" stays as the
    /// last entry for the same reason: the TV treats it as black and keeps its own high-contrast switch.
    private static let themeOptions = ProjectionBackdrop.allCases.map(\.id) + ["highContrast"]

    // MARK: - 6. Congregant mirror (#1425)

    /// Only shown once a `serviceMirror` has been wired up AND the account
    /// is actually signed in (`service_broadcast` is an auth-required
    /// endpoint — offering the card to a signed-out browsing session would
    /// just produce a guaranteed `.unauthorized` on the first tap).
    @ViewBuilder
    private var mirrorCard: some View {
        if let serviceMirror, rootViewModel.sessionState.isSignedIn {
            ServiceMirrorCard(controller: serviceMirror, currentState: state)
        }
    }

    private func remoteButton(_ label: String, systemImage: String, action: @escaping () -> Void) -> some View {
        Button(action: action) {
            Image(systemName: systemImage)
                .frame(minWidth: 44, minHeight: 44)
        }
        .accessibilityLabel(label)
    }
}
