// SongPagerView.swift
// IHFeatures
//
// ELI5: A thin wrapper around the normal song-reading screen that also
// lets you swipe left/right — or press the on-screen arrows / the ← → keys
// on a Mac/iPad keyboard — to move to the next/previous song in whatever
// list you opened it from (a songbook, or a setlist).
//
// DETAILED: #185's "Swipe navigation between songs with animations."
// Deliberately does NOT touch `SongDetailView.swift` at all (that file is
// already near the repo's LOC-budget tripwire and is a large, already-
// well-tested surface — churning its internals for this would be exactly
// the "rewrite what's already good" this task's brief warns against).
// Instead this wraps a plain `SongDetailView`, swapping which `SongID` it's
// given via `.id(currentSongId)` — a well-known SwiftUI technique for
// getting a genuine insert/remove `.transition` out of a value change (see
// e.g. Apple's own "Animating Views and Transitions" guide, and the common
// `.id()` + `.transition()` + explicit `.animation(value:)` pairing) — so
// each swipe/keypress tears down the old `SongDetailView` (and its
// `SongDetailViewModel`) and mounts a completely FRESH one for the new
// song, the exact same lifecycle as if the user had popped back and pushed
// a new song normally. No shared mutable state to get subtly wrong between
// songs.
//
// GESTURE SAFETY: the horizontal swipe is attached via `.simultaneousGesture`
// (never `.gesture`/`.highPriorityGesture`), so it never competes with or
// blocks `SongDetailView`'s own vertical `ScrollView` — both gesture
// recognizers see the same touch stream, and this view only ACTS once the
// drag ends, only if the movement was decisively more horizontal than
// vertical. A normal vertical scroll through the lyrics is therefore
// unaffected.
//
// ONLY used from the two places a "next song" is genuinely sequential:
// `SongbookSongsView` (paging through a hymnal) and `SetlistDetailView`
// (paging through a setlist) — see `SongNavigationContext.swift`'s header
// for why every other origin (Home, Search, Favourites, related-songs
// shelves, credit "more by this person") keeps pushing a bare `SongID`
// straight to `SongDetailView`, unchanged.
import IHAppSupport
import IHLive
import IHModels
import SwiftUI

/// Wraps `SongDetailView` with swipe/keyboard paging through a
/// `SongNavigationContext`'s ordered song list.
///
/// ELI5: "Show this song — and let me flip to the next/previous one in the
/// list I came from."
public struct SongPagerView: View {
    private let context: SongNavigationContext
    private let rootViewModel: AppRootViewModel
    private let setlistId: String?

    /// Where we are, as a SLOT in the running order (never a bare song id, so a song that appears
    /// twice pages correctly, #2305 / rule #51). `SongDetailView` is mounted fresh per page via
    /// `.id(paging.pageKey)`, as this file's header describes.
    @State private var paging: ServicePaging

    @State private var lastDirection: PageDirection = .forward
    /// How far the finger has dragged the page sideways right now (it follows the finger, then springs back or turns).
    @State private var dragOffset: CGFloat = 0
    /// A short, quiet note ("Order changed: Next is now X"); clears itself after a few seconds.
    @State private var orderNote: String?
    @State private var moveTick = 0
    @State private var edgeTick = 0
    /// This screen's name on the app's one shared screen-awake list (`KeepAwakeLedger`), so letting go
    /// here never switches off a song screen that still wants the screen awake (review S6).
    @State private var awakeOwner = "pager-" + UUID().uuidString
    /// True between this screen appearing and disappearing (a reset must not re-hold for a screen that is not showing).
    @State private var onScreen = false
    /// The set-list bar's measured height (D-125).
    @State private var barHeight: CGFloat = 0

    @Environment(\.dismiss) private var dismiss
    @Environment(\.scenePhase) private var scenePhase
    /// Reduce Motion (native-feel rule A4, #2305): a fade instead of a slide, and no spring-back animation.
    @Environment(\.accessibilityReduceMotion) private var reduceMotion

    public init(
        initialSongId: SongID, context: SongNavigationContext, rootViewModel: AppRootViewModel,
        setlistId: String? = nil, slot: Int? = nil
    ) {
        self.context = context
        self.rootViewModel = rootViewModel
        self.setlistId = setlistId
        // A context that does not hold the song (benign: the list changed underneath) pages as a list of one.
        let start = ServicePaging(songIds: context.songIds, songId: initialSongId, slot: slot)
            ?? ServicePaging(songIds: [initialSongId], songId: initialSongId, slot: 0)!
        _paging = State(initialValue: start)
    }

    /// True while paging through a set list: the bottom bar, live order, haptics and keep-awake apply.
    private var isService: Bool { setlistId != nil }

    public var body: some View {
        // `DragGesture` is UNAVAILABLE on tvOS (D-1, #1504's tvOS-build gate); the bar and toolbar
        // buttons remain the tvOS-reachable paging affordance.
        page
            .serviceHandoff(setlistId: setlistId, slot: paging.index)
            .blocksShake(when: isService)
            #if !os(tvOS)
            .offset(x: dragOffset)
            .simultaneousGesture(swipeGesture)
            #endif
            .safeAreaInset(edge: .bottom, spacing: 0) {
                if isService { serviceBar }
            }
            .overlay(alignment: .top) { noteView }
            .toolbar { if !isService { pagerToolbar } }
            .onAppear { onScreen = true; if isService { KeepAwakeLedger.shared.hold(awakeOwner); tellLiveActivity(); startWatchService() } }
            .onDisappear {
                onScreen = false
                KeepAwakeLedger.shared.release(awakeOwner)
                if isService {
                    rootViewModel.hostServiceRunChanged(nil, nextTitle: nil)
                    RemoteControlRelayHub.shared.clearService()
                }
            }
            // Sign-out or a change of what this account may see: let the screen sleep (same rule as every holder).
            .onReceive(NotificationCenter.default.publisher(for: .ihContentScopeDidReset)) { note in
                KeepAwakeLedger.shared.release(awakeOwner)
                // The same reason rule as the single song screen: a sign-in or scope change leaves the service on screen.
                if isService, scenePhase == .active, SongKeepAwakeRules.holdsAgainAfterReset(reasonRaw: note.userInfo?[ContentScopeReset.reasonKey] as? String, onScreen: onScreen) {
                    KeepAwakeLedger.shared.hold(awakeOwner)
                }
            }
            .onChange(of: paging.pageKey) { _, _ in tellLiveActivity(); tellWatch() }
            .onChange(of: liveTitlesKey) { _, _ in tellLiveActivity(); tellWatch() }
            .onChange(of: scenePhase) { _, phase in
                guard isService else { return }
                if phase == .background {
                    KeepAwakeLedger.shared.release(awakeOwner)
                } else if phase == .active, onScreen {
                    KeepAwakeLedger.shared.hold(awakeOwner)
                }
            }
            .onChange(of: liveIds) { _, newIds in applyLiveOrder(newIds) }
            .task(id: orderNote) {
                guard orderNote != nil else { return }
                try? await Task.sleep(for: .seconds(5))
                orderNote = nil
            }
            #if os(iOS)
            // Apple Pencil (#2305 A5): double-tap = next song, squeeze (on release) = previous song, through the
            // same `go(_:)` as the buttons and swipe. Only while a service is open. Needs a real Pencil: NOT RUN.
            .onPencilDoubleTap { _ in if isService { go(.next) } }
            .onPencilSqueeze { phase in
                if isService, case .ended = phase { go(.previous) }
            }
            #endif
            #if !os(tvOS)
            .sensoryFeedback(.selection, trigger: moveTick)
            .sensoryFeedback(.warning, trigger: edgeTick)
            #endif
    }

    private var page: some View {
        SongDetailView(songId: paging.currentSongId, rootViewModel: rootViewModel)
            .id(paging.pageKey)
            .transition(pageTransition)
            .animation(reduceMotion ? nil : .snappy(duration: 0.3), value: paging.pageKey)
    }

    // MARK: - Live order and titles

    /// The order as it is NOW: re-read from the stored set list on every change (another device's
    /// sync, a reorder), never a snapshot taken when the person opened the song (D-038 answer 1).
    private var liveIds: [SongID] {
        if let setlist = liveSetlist { return setlist.songs.map(\.songId) }
        return context.songIds
    }

    private var liveSetlist: Setlist? {
        guard let setlistId else { return nil }
        return rootViewModel.setlists.first { $0.id == setlistId }
    }

    /// The title of the song at `slot`, or `nil` when none is known or it may not be shown (D-017..D-020).
    private func title(at slot: Int?) -> String? {
        guard let slot, paging.songIds.indices.contains(slot), let entries = liveSetlist?.songs else { return nil }
        let id = paging.songIds[slot]
        let raw = (entries.indices.contains(slot) && entries[slot].songId == id)
            ? entries[slot].title : entries.first { $0.songId == id }?.title
        var catalogueIds: Set<SongID>?
        if case .loaded(let songs) = rootViewModel.catalogueLoadState { catalogueIds = Set(songs.map(\.songId)) }
        return ServicePaging.visibleTitle(raw, songId: id, scope: rootViewModel.appStatus?.contentScope ?? ContentScopeMemory().load(), catalogueIds: catalogueIds)
    }

    private func applyLiveOrder(_ newIds: [SongID]) {
        guard isService else { return }
        let before = paging.nextSongId
        let change = paging.reconcile(to: newIds)
        let nextSlot = paging.hasNext ? paging.index + 1 : nil
        switch change {
        case .removed:
            orderNote = "This song was removed from the set list"
        case .moved, .same:
            if change == .moved || before != paging.nextSongId {
                orderNote = paging.orderChangedNote(title: title(at: nextSlot))
            }
        }
        if let orderNote {
            AccessibilityNotification.Announcement(orderNote).post()
        }
    }

    // MARK: - Bar and note

    private var serviceBar: some View {
        ServicePagerBar(
            positionLabel: paging.positionLabel,
            nextLine: paging.nextLine(title: title(at: paging.hasNext ? paging.index + 1 : nil)),
            previousTitle: title(at: paging.hasPrevious ? paging.index - 1 : nil),
            nextTitle: title(at: paging.hasNext ? paging.index + 1 : nil),
            hasPrevious: paging.hasPrevious,
            hasNext: paging.hasNext,
            onPrevious: { go(.previous) },
            onNext: { go(.next) },
            onList: { dismiss() }
        )
        #if os(iOS)
        // D-125 (#2403): the strip sits above this bar, so the shell needs to know how tall it is.
        .onGeometryChange(for: CGFloat.self) { $0.size.height } action: { barHeight = $0 }
        .registersBottomBar(height: barHeight)
        #endif
    }

    @ViewBuilder
    private var noteView: some View {
        if let orderNote {
            Text(orderNote)
                .font(.callout)
                .padding(.horizontal, 14)
                .padding(.vertical, 8)
                .background(.regularMaterial, in: Capsule())
                .padding(.top, 8)
                .transition(.opacity.combined(with: .move(edge: .top)))
                .accessibilityIdentifier("service-order-note")
        }
    }

    // MARK: - Paging

    @discardableResult
    private func go(_ direction: ServicePaging.Direction) -> ServicePaging.StepResult {
        lastDirection = direction == .next ? .forward : .backward
        let result = paging.step(direction)
        switch result {
        case .moved: moveTick += 1
        case .atStart, .atEnd: edgeTick += 1
        }
        return result
    }

    /// The next song's title for the Live Activity card, or nil when none is known or it may not be shown.
    private var nextTitleForActivity: String? { paging.hasNext ? title(at: paging.index + 1) : nil }

    /// Changes whenever the next title does, so the card is refreshed once the catalogue or the set list loads.
    private var liveTitlesKey: String { nextTitleForActivity ?? "" }

    private func tellLiveActivity() {
        guard isService else { return }
        rootViewModel.hostServiceRunChanged(paging, nextTitle: nextTitleForActivity)
    }

    /// Tells the Apple Watch where the service is up to (the same already-filtered next title the card gets).
    private func tellWatch() {
        guard isService else { return }
        RemoteControlRelayHub.shared.publishService(paging.watchRun(nextTitle: nextTitleForActivity))
    }

    /// Lets the watch's Previous / Next / Digital Crown move this pager. The step publishes the new place
    /// before it returns, so the watch's reply already shows it.
    private func startWatchService() {
        RemoteControlRelayHub.shared.registerServiceStepper { step in
            let result = go(step == .next ? .next : .previous)
            tellWatch()
            return result
        }
        tellWatch()
    }

    private func goToPrevious() { go(.previous) }
    private func goToNext() { go(.next) }
    private var hasPrevious: Bool { paging.hasPrevious }
    private var hasNext: Bool { paging.hasNext }

    /// Slides the incoming song in from the direction opposite where it
    /// "came from" and the outgoing song out the same way — a forward page
    /// (next song) slides new-in-from-trailing/old-out-to-leading; a
    /// backward page (previous song) mirrors that.
    private var pageTransition: AnyTransition {
        if reduceMotion { return .opacity }
        switch lastDirection {
        case .forward:
            return .asymmetric(
                insertion: .move(edge: .trailing).combined(with: .opacity),
                removal: .move(edge: .leading).combined(with: .opacity)
            )
        case .backward:
            return .asymmetric(
                insertion: .move(edge: .leading).combined(with: .opacity),
                removal: .move(edge: .trailing).combined(with: .opacity)
            )
        }
    }

    // MARK: - Swipe gesture

    // `DragGesture` itself (the whole TYPE, not just this usage) is
    // UNAVAILABLE on tvOS (D-1, #1504) — this property is entirely absent
    // from a tvOS compile, matching `body`'s own `#if os(tvOS)` branch above
    // (which never references it there).
    #if !os(tvOS)
    /// Width (points) of the strip along the left edge that the system keeps for its swipe-back. Our own
    /// song-changing swipe ignores any drag that starts inside it (#2404).
    static let systemBackEdgeWidth: CGFloat = 28

    /// `.onEnded`-only (never tracks `.onChanged`) — this view never
    /// repositions anything mid-drag, so there's nothing for it to fight
    /// the descendant `ScrollView` over; it just reads the FINAL
    /// translation and decides, after the fact, whether that read like a
    /// deliberate horizontal swipe.
    private var swipeGesture: some Gesture {
        DragGesture(minimumDistance: 40)
            .onChanged { value in
                // A drag that starts at the left screen edge belongs to the system's swipe-back (#2404).
                guard value.startLocation.x > Self.systemBackEdgeWidth else { dragOffset = 0; return }
                // The page follows the finger only for a clearly sideways drag, only when the person
                // allows swiping (Settings, D-038 answer 6), and with resistance (half speed, and
                // stiffer still at the first or last song) so it reads as a gentle pull.
                guard IHSettingsStore().swipeToChangeSong else { return }
                let h = value.translation.width
                guard abs(h) > abs(value.translation.height) * 1.5 else { dragOffset = 0; return }
                let atEdge = (h < 0 && !paging.hasNext) || (h > 0 && !paging.hasPrevious)
                dragOffset = h * (atEdge ? 0.15 : 0.5)
            }
            .onEnded { value in
                defer { withAnimation(reduceMotion ? nil : .snappy(duration: 0.25)) { dragOffset = 0 } }
                guard IHSettingsStore().swipeToChangeSong else { return }
                // Never also change song when the same drag is the system's swipe-back from the left edge (#2404).
                guard value.startLocation.x > Self.systemBackEdgeWidth else { return }
                let horizontal = value.translation.width
                let vertical = value.translation.height
                // Clearly more horizontal than vertical and past a real distance, so a vertical
                // scroll or an incidental diagonal wobble never changes song.
                guard abs(horizontal) > abs(vertical) * 1.5, abs(horizontal) > 60 else { return }
                if horizontal < 0 { goToNext() } else { goToPrevious() }
            }
    }
    #endif

    // MARK: - Toolbar

    /// Previous/Next buttons — the visible, discoverable, mouse/keyboard
    /// -reachable counterpart to the swipe gesture above (not every user
    /// discovers a swipe, and Mac trackpad/mouse users have no swipe at
    /// all). `.navigation` placement mirrors where Mail/Podcasts put their
    /// own message/episode prev-next controls. Bare arrow-key shortcuts
    /// (no modifier) match that same convention; safe here because
    /// `SongDetailView` has no text field to steal cursor-movement keys
    /// from.
    @ToolbarContentBuilder
    private var pagerToolbar: some ToolbarContent {
        ToolbarItemGroup(placement: pagerToolbarPlacement) {
            Button {
                goToPrevious()
            } label: {
                Label("Previous Song", systemImage: "chevron.left")
            }
            .disabled(!hasPrevious)
            // `.keyboardShortcut` is UNAVAILABLE on tvOS (D-1, #1504) — no
            // physical keyboard concept there; the button itself stays
            // focusable/selectable via the Siri Remote regardless. Also
            // UNAVAILABLE on watchOS (#1549, same "no hardware keyboard"
            // reasoning) — this screen is never shown on the watch anyway
            // (`iHymnsWatch` links the whole IHFeatures target, so it must
            // still COMPILE there).
            #if !os(tvOS) && !os(watchOS)
            .keyboardShortcut(.leftArrow, modifiers: [])
            #endif
            .help("Previous Song")

            Button {
                goToNext()
            } label: {
                Label("Next Song", systemImage: "chevron.right")
            }
            .disabled(!hasNext)
            #if !os(tvOS) && !os(watchOS)
            .keyboardShortcut(.rightArrow, modifiers: [])
            #endif
            .help("Next Song")
        }
    }

    /// `.navigation` is UNAVAILABLE on watchOS (#1549) — this screen is
    /// never shown on the watch anyway (`iHymnsWatch` links the whole
    /// IHFeatures target, so it must still COMPILE there); `.automatic` is
    /// a compile-only fallback, non-watch keeps `.navigation` unchanged.
    private var pagerToolbarPlacement: ToolbarItemPlacement {
        #if os(watchOS)
        .automatic
        #else
        .navigation
        #endif
    }
}

/// Which way the most recent page happened — see `pageTransition`'s doc
/// comment for how this drives the slide direction.
private enum PageDirection {
    case forward
    case backward
}
