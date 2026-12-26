// SyncStatusViews.swift
// IHFeatures
//
// ELI5: The one-line "has it reached my account?" status (with a Retry button), the "Saving is paused" banner (with a
// Check Again button), and the "Add this device's items to your account?" question.
//
// DETAILED: #2300 phase A6 (the web's W5 and W8). All three are pure renderers of `AppRootViewModel.syncLine()` and
// `syncMonitor`; they own no queue and send nothing themselves. Every control has a label and a hint. Text uses system
// text styles so Larger Text just works, and wraps instead of cutting off; nothing depends on colour alone (each state
// has words and a symbol that is hidden from VoiceOver because the words already say it). VoiceOver is told only when the
// STATE changes (never for the passing minutes), the same rule as the web. The question is an alert with exactly two
// buttons; closing it by any other means counts as "Keep Only on This Device", which sends nothing and loses nothing.
// Watch has no screens for this; tvOS shows the line and banner but its question is the same alert (the focus engine
// handles it).
import SwiftUI

/// The one-line status, drawn only while signed in.
public struct SyncStatusLineView: View {
    let rootViewModel: AppRootViewModel

    public init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
    }

    public var body: some View {
        // Redrawn each minute so "2 min ago" stays true; VoiceOver is NOT told about the minutes (see the header).
        TimelineView(.periodic(from: .now, by: 60)) { context in
            let line = rootViewModel.syncLine(now: context.date)
            if line.state != .hidden {
                content(line)
                    .onChange(of: line.state) { _, newState in
                        if newState != .hidden, newState != .idle { AccessibilityNotification.Announcement(line.text).post() }
                    }
            }
        }
        .task { await rootViewModel.refreshSyncStatus() }
    }

    private func content(_ line: SyncLine) -> some View {
        HStack(alignment: .firstTextBaseline, spacing: 8) {
            Image(systemName: Self.symbol(line.state))
                .foregroundStyle(.secondary)
                .accessibilityHidden(true)
            Text(line.text)
                .font(.footnote)
                .fixedSize(horizontal: false, vertical: true)
                .accessibilityLabel("Account sync: \(line.text)")
            Spacer(minLength: 8)
            if line.showsRetry {
                Button(SyncStatusRules.retryLabel) { Task { await rootViewModel.retrySync() } }
                    .font(.footnote)
                    .buttonStyle(.bordered)
                    .disabled(rootViewModel.syncMonitor.isRetrying)
                    .accessibilityLabel("Retry sync")
                    .accessibilityHint("Tries to send your waiting changes to your account again.")
            }
        }
    }

    private static func symbol(_ state: SyncLineState) -> String {
        switch state {
        case .hidden, .idle: return "arrow.triangle.2.circlepath"
        case .offline: return "wifi.slash"
        case .connecting: return "arrow.triangle.2.circlepath"
        case .problem: return "exclamationmark.triangle"
        case .waiting: return "clock"
        case .synced: return "checkmark.circle"
        }
    }
}

/// "Saving is paused. Your changes are kept on this device." with a way to check again. Nothing is drawn when saving is not paused.
public struct SavingPausedBanner: View {
    let rootViewModel: AppRootViewModel
    /// True where the banner sits on a plain screen (not inside a Form row), so it needs its own margin.
    let padded: Bool

    public init(rootViewModel: AppRootViewModel, padded: Bool = false) {
        self.rootViewModel = rootViewModel
        self.padded = padded
    }

    public var body: some View {
        if rootViewModel.sessionState.isSignedIn, rootViewModel.writesPausedNow {
            VStack(alignment: .leading, spacing: 6) {
                Label(SyncStatusRules.pausedBanner, systemImage: "pause.circle")
                    .font(.subheadline)
                    .fixedSize(horizontal: false, vertical: true)
                Text(SyncStatusRules.pausedResumeHint)
                    .font(.footnote)
                    .foregroundStyle(.secondary)
                    .fixedSize(horizontal: false, vertical: true)
                Button(SyncStatusRules.checkAgainLabel) { Task { await rootViewModel.retrySync() } }
                    .font(.footnote)
                    .buttonStyle(.bordered)
                    .disabled(rootViewModel.syncMonitor.isRetrying)
                    .accessibilityLabel("Check again whether saving is paused")
                    .accessibilityHint("Asks the site now. If saving is back on, your waiting changes are sent.")
            }
            .padding(12)
            .frame(maxWidth: .infinity, alignment: .leading)
            .background(.thinMaterial, in: RoundedRectangle(cornerRadius: 12))
            .padding(padded ? 12 : 0)
            .accessibilityElement(children: .contain)
            .onAppear { AccessibilityNotification.Announcement(SyncStatusRules.pausedBanner).post() }
        }
    }
}

/// "3 items only on this device" with an "Add to My Account" button, for items made before signing in. Drawn only while
/// signed in, with the account open, and when there is something to add. Pressing the button is a deliberate Add.
public struct DeviceOnlyItemsSection: View {
    let rootViewModel: AppRootViewModel

    public init(rootViewModel: AppRootViewModel) {
        self.rootViewModel = rootViewModel
    }

    public var body: some View {
        let monitor = rootViewModel.syncMonitor
        if monitor.deviceOnlyCount > 0, !monitor.isConnecting {
            Section {
                Text(MergeAskRules.deviceOnlyRowText(count: monitor.deviceOnlyCount))
                Button(MergeAskRules.addLabel) { Task { await rootViewModel.addDeviceItemsToAccount() } }
                    .accessibilityHint(MergeAskRules.deviceOnlyRowHint)
            }
        }
    }
}

extension View {
    /// Asks "Add this device's items to your account?" whenever `syncMonitor.mergeQuestion` is open. Attach once, high up.
    public func mergeAskDialog(_ rootViewModel: AppRootViewModel) -> some View {
        modifier(MergeAskDialog(rootViewModel: rootViewModel))
    }
}

private struct MergeAskDialog: ViewModifier {
    let rootViewModel: AppRootViewModel

    func body(content: Content) -> some View {
        let monitor = rootViewModel.syncMonitor
        content.alert(
            MergeAskRules.title,
            isPresented: Binding(
                get: { monitor.mergeQuestion != nil },
                // Closed any other way than a button: the safe answer (nothing sent, nothing lost).
                set: { if !$0, monitor.mergeQuestion != nil { rootViewModel.submitMergeAnswer(.keepOnDevice) } }
            ),
            presenting: monitor.mergeQuestion
        ) { _ in
            Button(MergeAskRules.addLabel) { rootViewModel.submitMergeAnswer(.add) }
                .accessibilityHint(MergeAskRules.addHint)
            Button(MergeAskRules.keepLabel, role: .cancel) { rootViewModel.submitMergeAnswer(.keepOnDevice) }
                .accessibilityHint(MergeAskRules.keepHint)
        } message: { question in
            Text(question.message + "\n\n" + MergeAskRules.detail)
        }
    }
}
