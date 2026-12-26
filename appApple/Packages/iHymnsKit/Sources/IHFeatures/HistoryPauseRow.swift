// HistoryPauseRow.swift
// IHFeatures
//
// ELI5: The "Pause history" switch in Settings. While it is on, the songs you open are not added to your Recently Viewed
// list under your name.
//
// DETAILED: #2300 phase A6 (the web's W14 "Pause history", registry id `privacy.pauseHistory`). The switch is saved to the
// account straight away through `song_history_pause` (it works even where the wider settings sync is off) and also
// follows the person to other devices through the shared-settings sync (`ProfileSettingBindings`). The switch only
// changes to the new position once the account has taken it: a refusal puts it back and says why in words made from
// status plus reason word (rule #35). A paused SITE (the site-wide brake) refuses it like any other account change, and
// the "Saving is paused" banner explains and offers Check Again. Not offered signed out, or on a site that does not know
// the account features.
import IHAPI
import SwiftUI

extension AppRootViewModel {
    /// Pauses or resumes the person's viewing history. Returns nil when the account took it, otherwise the sentence to show.
    public func setHistoryPaused(_ paused: Bool) async -> String? {
        let session = syncMonitor.sessionNumber
        do {
            _ = try await apiClient.songHistoryPause(paused: paused)
            if session == syncMonitor.sessionNumber { await noteSyncSuccess() }
            return nil
        } catch {
            if session == syncMonitor.sessionNumber { await noteSyncFailure(error) }
            return HistoryPauseMessages.failure(AccountRefusal(error))
        }
    }
}

enum HistoryPauseMessages {
    static func failure(_ refusal: AccountRefusal) -> String {
        switch (refusal.status, refusal.reason) {
        case (nil, _):
            return "You're offline, or iHymns could not be reached. The switch was not changed."
        case (409, .historyPauseUnavailable?):
            return "This cannot be changed on this site yet."
        case (409, _) where refusal.isSavingPaused:
            return AccountProfileMessages.pausedHere
        case (401, _):
            return "You are no longer signed in on this device. Sign in again, then try again."
        default:
            return "That could not be changed just now. Please try again."
        }
    }
}

struct HistoryPauseRow: View {
    let rootViewModel: AppRootViewModel
    @AppStorage("ihPauseHistory") private var paused = false
    @State private var message: String?
    @State private var isChanging = false
    @State private var isPresentingHistory = false

    var body: some View {
        Section {
            Toggle("Pause history", isOn: Binding(get: { paused }, set: { change(to: $0) }))
                .disabled(isChanging)
                .accessibilityHint("While on, songs you open are not added to your Recently Viewed list. Songs already there stay.")
            #if os(iOS) || os(macOS) || os(visionOS)
            Button("Manage Viewing History") { isPresentingHistory = true }
                .accessibilityHint("Opens your viewing history, where you can remove a song or clear the list.")
            #endif
            if let message {
                Text(message)
                    .font(.footnote)
                    .foregroundStyle(.red)
                    .ihProblemLabel(message)
            }
        } header: {
            Text("Viewing history")
        } footer: {
            Text("A song still counts your visit in its totals, but not your name.")
        }
        .ihAnnounce(message)
        #if os(iOS) || os(macOS) || os(visionOS)
        .sheet(isPresented: $isPresentingHistory) { ViewingHistoryView(rootViewModel: rootViewModel) }
        #endif
    }

    private func change(to wanted: Bool) {
        guard !isChanging else { return }
        isChanging = true
        message = nil
        Task {
            // The switch moves only once the account has taken the change.
            if let problem = await rootViewModel.setHistoryPaused(wanted) { message = problem } else { paused = wanted }
            isChanging = false
        }
    }
}
