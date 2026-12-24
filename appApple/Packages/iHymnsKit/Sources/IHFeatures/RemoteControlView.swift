// RemoteControlView.swift
// IHFeatures
//
// ELI5: The "TV Remote" screen itself — shows every TV you already trust
// plus any nearby ones you don't, lets you pair a new one (by scanning or
// pasting), and swaps to the actual remote control the moment you're
// connected. It also politely explains WHY it's about to ask for local
// -network permission before the system prompt just appears out of nowhere.
//
// DETAILED: #1422 (`.claude/apple-phase2-pr7-spec.md` §6.3). Owns the ONE
// `RemoteControlCoordinator` for this screen (the `TVRootView.swift:54-61`
// "build the composition root in `init`" pattern) and renders entirely from
// its `uiPhase` — this view never reaches into `RemoteControlSession`/
// `RemoteSessionActor` itself. `scenePhase` drives `setScenePhaseActive(_:)`
// (strategy §2.4.4's "backgrounded remote = detached, TV holds state, <1s
// reconnect"). Also owns the ONE PR-14 `ServiceMirrorController` (#1425,
// strategy §2.4.1) for this screen, built here (not by the coordinator)
// because it needs `rootViewModel.apiClient`/`isSignedInNow()` — collaborators
// the coordinator itself never touches.
import IHAPI
import IHAuth
import IHLive
import SwiftUI

/// The remote-control screen scaffold — see this file's header.
public struct RemoteControlView: View {
    private let rootViewModel: AppRootViewModel
    /// R1 (#2345): the ONE app-wide link, owned by `RemoteLinkController`. This screen shows it
    /// and drives it; leaving the screen does NOT end it. Only "Disconnect" does.
    private var coordinator: RemoteControlCoordinator { RemoteLinkController.shared.coordinator }
    @State private var serviceMirror: ServiceMirrorController
    @State private var isPresentingPairingSheet = false
    /// #1424 — presents `ManualConnectSheet` ("Connect by Address").
    @State private var isPresentingManualSheet = false
    @State private var hasSeenPrimer = IHSettingsStore().hasSeenLocalNetworkPrimer

    public init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
        // Captures the LOCAL `rootViewModel` parameter (not `self
        // .rootViewModel`, which isn't assignable-from yet at this point in
        // `init`) — `[weak rootViewModel]` is legal here the same way
        // `RemoteControlCoordinator`'s own `discoveryTask`/`eventsTask`
        // capture `[weak self]` inside a `@Sendable` `Task {}` closure: a
        // reference to a `@MainActor`-isolated class is safe to hold and
        // `await`-call from any concurrency domain, isolation is enforced
        // at the call, not the capture.
        _serviceMirror = State(initialValue: ServiceMirrorController(send: { [weak rootViewModel] sessionId, songId, componentIndex, displayState in
            guard let rootViewModel, await rootViewModel.isSignedInNow() else { throw APIError.unauthorized }
            return try await rootViewModel.apiClient.serviceBroadcast(
                sessionId: sessionId, songId: songId, componentIndex: componentIndex, displayState: displayState
            )
        }))
    }

    public var body: some View {
        content
            .navigationTitle("TV Remote")
            .task {
                coordinator.serviceMirror = serviceMirror
                await RemoteLinkController.shared.startLink()
            }
            .onChange(of: coordinator.savedTVs.count) { _, _ in RemoteLinkController.shared.refreshPairedFlag() }
            .onChange(of: rootViewModel.sessionState) { _, newValue in
                // #1425 — a mirror MUST be authenticated to call
                // `service_broadcast`; if the account signs out mid-mirror,
                // stop it rather than let it keep failing silently.
                if !newValue.isSignedIn {
                    serviceMirror.disarm()
                }
            }
            .sheet(isPresented: $isPresentingPairingSheet) {
                PairingPayloadEntrySheet(
                    onResolved: { string in
                        isPresentingPairingSheet = false
                        coordinator.handleScannedOrPasted(string)
                    },
                    onCancel: { isPresentingPairingSheet = false }
                )
            }
            .sheet(item: Binding(
                get: { coordinator.pendingTVSignIn },
                set: { if $0 == nil { coordinator.dismissTVSignIn() } }
            )) { request in
                // S2 (#2334): the TV asked this phone to approve its sign-in. Nothing happens
                // until the person taps a button inside the sheet.
                ApproveTVSheet(request: request, rootViewModel: rootViewModel, onClose: { coordinator.dismissTVSignIn() })
            }
            .sheet(isPresented: $isPresentingManualSheet) {
                ManualConnectSheet(
                    onConnect: { host, port in
                        isPresentingManualSheet = false
                        coordinator.connectByAddress(hostInput: host, portInput: port)
                    },
                    onCancel: { isPresentingManualSheet = false }
                )
            }
    }

    @ViewBuilder
    private var content: some View {
        switch coordinator.uiPhase {
        case .browsing:
            browsingView
        case .connecting(let tvName, _), .reconnecting(let tvName, _):
            browsingView.overlay(alignment: .bottom) { connectingBanner(tvName: tvName) }
        case .codeEntry(let tvName, let failedAttempts):
            PairingCodeEntrySheet(
                tvName: tvName, failedAttempts: failedAttempts,
                onSubmit: { code in Task { await coordinator.submitCode(code) } },
                onCancel: { Task { await coordinator.cancelPairing() } }
            )
        case .controlling(let tvName, let state):
            RemoteControlSurfaceView(
                tvName: tvName, state: state, rootViewModel: rootViewModel,
                onIntent: { message in Task { await coordinator.sendIntent(message) } },
                onDisconnect: { Task { await coordinator.disconnect() } },
                serviceMirror: serviceMirror
            )
        case .suspended(let tvName):
            ContentUnavailableView("Reconnecting to \(tvName)…", systemImage: "antenna.radiowaves.left.and.right")
        case .confirmingFingerprint(let tvName, let fingerprintHex):
            // #1424 — the TOFU interstitial (spec §6.3, Decision D-3):
            // full-screen, not a sheet, so Cancel is unambiguous (the
            // `.codeEntry` precedent).
            FingerprintConfirmView(
                tvName: tvName, fingerprintHex: fingerprintHex,
                onConfirm: { coordinator.confirmFingerprint() },
                onCancel: { Task { await coordinator.cancelPairing() } }
            )
        }
    }

    // MARK: - Browsing (list / primer / empty state)

    @ViewBuilder
    private var browsingView: some View {
        if !hasSeenPrimer {
            localNetworkPrimerCard
        } else if let notice = coordinator.notice, coordinator.rows.isEmpty, coordinator.failedRemovals.isEmpty {
            ContentUnavailableView("Couldn't Connect", systemImage: "wifi.exclamationmark", description: Text(notice))
                .toolbar { pairingToolbar }
        } else if coordinator.rows.isEmpty, coordinator.failedRemovals.isEmpty {
            emptyStateView
                .toolbar { pairingToolbar }
        } else {
            List {
                if let notice = coordinator.notice {
                    Section {
                        Text(notice).foregroundStyle(.secondary)
                    }
                }
                ForEach(coordinator.failedRemovals.keys.sorted(), id: \.self) { fingerprint in
                    if let name = coordinator.failedRemovals[fingerprint] {
                        Section {
                            Text("Couldn’t confirm that the saved pairing for \(name) was removed. Retry before restarting the app. To block this remote on the TV, revoke it in the TV’s settings.")
                            Button("Retry removal") {
                                Task { await coordinator.retryForgettingTV(fingerprint) }
                            }
                        }
                    }
                }
                ForEach(coordinator.rows) { row in
                    rowView(row)
                }
                cantFindYourTVSection
            }
            .toolbar { pairingToolbar }
        }
    }

    /// #1424 — the "expect connectivity without discovery" rung (strategy
    /// §2.4.5): a venue's VPN'd-in remote or an AP-isolated network never
    /// sees anything in `coordinator.rows` at all, so this affordance has
    /// to be reachable from EVERY browsing state, not just the empty one.
    private var cantFindYourTVSection: some View {
        Section("Can't find your TV?") {
            Button("Connect by Address…") { isPresentingManualSheet = true }
            NavigationLink("Troubleshoot Connection…") {
                // #1424 Opus-review fix L1 — the troubleshooter's own
                // "Connect by Address" button used to dead-end (dismiss
                // with no connect); it now forwards straight to THIS
                // screen's one coordinator, same as the toolbar/empty-state
                // entry points below.
                NetworkTroubleshooterView(onConnectByAddress: { host, port in
                    coordinator.connectByAddress(hostInput: host, portInput: port)
                })
            }
        }
    }

    private var localNetworkPrimerCard: some View {
        ContentUnavailableView {
            Label("Find Your TV", systemImage: "wifi")
        } description: {
            Text("iHymns will ask to find devices on your local network — that's how it finds your Apple TV.")
        } actions: {
            Button("Continue") {
                hasSeenPrimer = true
                Task { await coordinator.acknowledgeLocalNetworkPrimer() }
            }
        }
    }

    private var emptyStateView: some View {
        ContentUnavailableView {
            Label("No TVs Yet", systemImage: "appletv")
        } description: {
            #if os(iOS)
            Text("Open iHymns on your Apple TV, then scan the QR code in its Settings → Remote Control.")
            #else
            // #1424 — macOS/visionOS gain their first fully self-contained
            // NEW-pair path that needs no payload string conveyed from the
            // TV at all (PR-7 §4.3 noted "that TV waits for PR-8").
            Text(
                "Open iHymns on your Apple TV, then scan the QR code in its Settings → Remote Control… "
                    + "paste the pairing code from the TV screen, or connect by address below."
            )
            #endif
        } actions: {
            Button("Enter Code") { isPresentingPairingSheet = true }
            Button("Connect by Address…") { isPresentingManualSheet = true }
            NavigationLink("Troubleshoot Connection…") {
                // #1424 Opus-review fix L1 — the troubleshooter's own
                // "Connect by Address" button used to dead-end (dismiss
                // with no connect); it now forwards straight to THIS
                // screen's one coordinator, same as the toolbar/empty-state
                // entry points below.
                NetworkTroubleshooterView(onConnectByAddress: { host, port in
                    coordinator.connectByAddress(hostInput: host, portInput: port)
                })
            }
        }
    }

    private func connectingBanner(tvName: String) -> some View {
        HStack(spacing: 8) {
            ProgressView()
            Text("Connecting to \(tvName)…")
            Spacer()
            Button("Cancel") { Task { await coordinator.disconnect() } }
        }
        .padding()
        .background(.thinMaterial)
    }

    @ToolbarContentBuilder
    private var pairingToolbar: some ToolbarContent {
        #if os(iOS)
        ToolbarItem(placement: .primaryAction) {
            Button {
                isPresentingPairingSheet = true
            } label: {
                Label("Scan", systemImage: "qrcode.viewfinder")
            }
        }
        #endif
        ToolbarItem(placement: .primaryAction) {
            Button {
                isPresentingPairingSheet = true
            } label: {
                Label("Enter Code", systemImage: "keyboard")
            }
        }
    }

    // MARK: - Rows

    @ViewBuilder
    private func rowView(_ row: RemoteTVListRow) -> some View {
        switch row.kind {
        case .paired(let record):
            Button {
                coordinator.connect(row: row)
            } label: {
                pairedRowLabel(record, isNearby: row.isNearby)
            }
            .buttonStyle(.plain)
            // `.swipeActions` is UNAVAILABLE on tvOS (the `SetlistsView.swift`
            // precedent this mirrors) — moot here in practice (this screen is
            // only ever reached from the `iHymns` app shell's `.live` tab,
            // never tvOS's `TVRootView`), but `IHFeatures` still compiles for
            // every platform (`Package.swift`), so the guard is required for
            // this FILE to build there at all.
            #if os(tvOS)
            .contextMenu {
                Button("Forget", role: .destructive) { Task { await coordinator.forget(record) } }
            }
            #else
            .swipeActions(edge: .trailing) {
                Button("Forget", role: .destructive) { Task { await coordinator.forget(record) } }
            }
            #endif
        case .nearbyUnpaired(let service):
            nearbyRowLabel(service)
        }
    }

    /// A saved, connectable TV — spec §4 path C.
    private func pairedRowLabel(_ record: PairedTVRecord, isNearby: Bool) -> some View {
        HStack {
            Image(systemName: "appletv")
            VStack(alignment: .leading, spacing: 2) {
                Text(record.name)
                if let lastConnectedAt = record.lastConnectedAt {
                    Text(lastConnectedAt, style: .relative).font(.caption).foregroundStyle(.secondary)
                }
            }
            Spacer(minLength: 12)
            if isNearby {
                Text("Nearby").font(.caption).foregroundStyle(.secondary)
            }
        }
        .accessibilityElement(children: .combine)
        .accessibilityLabel(isNearby ? "\(record.name), nearby" : record.name)
    }

    /// An UNPAIRED nearby TV — informational only (spec §4 row C′): tapping
    /// this row itself does nothing (`RemoteControlCoordinator.connect(row:)`
    /// no-ops for `.nearbyUnpaired`); the ONLY affordance is the button
    /// below, which opens the SAME scan/paste sheet the toolbar does.
    private func nearbyRowLabel(_ service: LANRemoteDiscoveredService) -> some View {
        VStack(alignment: .leading, spacing: 6) {
            HStack {
                Image(systemName: "appletv")
                Text(service.name)
                Spacer(minLength: 12)
                Text("Nearby").font(.caption).foregroundStyle(.secondary)
            }
            Text("To pair, scan the QR code shown on this TV.")
                .font(.caption)
                .foregroundStyle(.secondary)
            Button("Scan or Enter Code") { isPresentingPairingSheet = true }
                .font(.caption)
        }
        .accessibilityElement(children: .combine)
    }
}
