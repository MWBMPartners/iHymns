// RecentlyDeletedSetlistsView.swift
// IHFeatures
//
// ELI5: The "Recently Deleted" screen: set lists you deleted in the last 30 days. Each has Restore (it comes
// back as a new set list) and Delete for Good (asks first, because that cannot be undone).
//
// DETAILED: #2300 phase A5, the Apple twin of the web's `renderRecentlyDeleted` (W7). iPhone, iPad, Mac and
// Vision only. Signed-out people are told why the screen is empty. A site that keeps no copies yet answers
// `available: false`, which is shown as "nothing here", not as an error. Problems are worded from
// `AccountRefusal` through `SetlistSafetyMessages` (status plus reason word, never the server's sentence).
// Restoring goes through `restoreDeletedSetlist`, which pulls the new list in; "Delete for good" always asks.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHModels
import SwiftUI

struct RecentlyDeletedSetlistsView: View {
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    private enum Phase { case loading, loaded(DeletedSetlistsResult), failed(String) }

    @State private var phase: Phase = .loading
    @State private var notice: String?
    @State private var problem: String?
    @State private var busyId: String?
    @State private var confirmingForGood: DeletedSetlist?

    var body: some View {
        NavigationStack {
            Form {
                Section { Text(SetlistSafetyMessages.deletedIntro).font(.footnote).foregroundStyle(.secondary) }
                ProfileResultSection(problem: problem, notice: notice)
                switch phase {
                case .loading:
                    Section { ProgressView().accessibilityLabel("Loading recently deleted set lists") }
                case .failed(let message):
                    Section {
                        Text(message).ihProblemLabel(message)
                        Button("Try Again") { Task { await load() } }
                            .accessibilityHint("Loads the list again.")
                    }
                case .loaded(let result):
                    if !rootViewModel.sessionState.isSignedIn {
                        Section { Text(SetlistSafetyMessages.signedOut) }
                    } else if !result.available {
                        Section { Text(SetlistSafetyMessages.deletedNotAvailable) }
                    } else if result.lists.isEmpty {
                        Section { Text(SetlistSafetyMessages.deletedEmpty) }
                    } else {
                        ForEach(result.lists) { list in row(list) }
                    }
                }
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle(SetlistSafetyMessages.deletedTitle)
            .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Done") { dismiss() } } }
            .alert(
                SetlistSafetyMessages.confirmForGoodTitle,
                isPresented: Binding(get: { confirmingForGood != nil }, set: { if !$0 { confirmingForGood = nil } }),
                presenting: confirmingForGood
            ) { list in
                Button("Delete for Good", role: .destructive) { Task { await deleteForGood(list) } }
                Button("Cancel", role: .cancel) {}
            } message: { _ in
                Text(SetlistSafetyMessages.confirmForGoodMessage)
            }
            .task { await load() }
        }
        .ihProfileSheetSize()
    }

    private func row(_ list: DeletedSetlist) -> some View {
        let expired = list.reason == "expired"
        return Section {
            VStack(alignment: .leading, spacing: 4) {
                HStack {
                    Text(list.name).font(.headline)
                    if expired { Text("Expired").font(.caption).foregroundStyle(.secondary) }
                }
                Text(SetlistSafetyMessages.songCount(list.songCount)).font(.footnote).foregroundStyle(.secondary)
                KeptCopyTime.text(expired ? "Expired" : "Deleted", list.deletedAt).font(.footnote).foregroundStyle(.secondary)
            }
            .accessibilityElement(children: .combine)
            KeptSongsDisclosure(name: list.name, songs: list.songs)
            Button { Task { await restore(list) } } label: { Label("Restore", systemImage: "arrow.uturn.backward") }
                .disabled(busyId != nil)
                .accessibilityLabel("Restore \(list.name)")
                .accessibilityHint("Brings it back as a new set list.")
            Button(role: .destructive) { confirmingForGood = list } label: { Label("Delete for Good", systemImage: "trash") }
                .disabled(busyId != nil)
                .accessibilityLabel("Delete \(list.name) for good")
                .accessibilityHint("Asks first. It cannot be brought back afterwards.")
        }
    }

    private func load() async {
        phase = .loading
        guard rootViewModel.sessionState.isSignedIn else {
            phase = .loaded(DeletedSetlistsResult(available: true, lists: []))
            return
        }
        do { phase = .loaded(try await rootViewModel.loadRecentlyDeletedSetlists()) }
        catch { phase = .failed(SetlistSafetyMessages.loadDeletedFailure(AccountRefusal(error))) }
    }

    private func restore(_ list: DeletedSetlist) async {
        guard busyId == nil else { return }
        busyId = list.id; problem = nil; notice = nil
        defer { busyId = nil }
        do {
            try await rootViewModel.restoreDeletedSetlist(list.setlistId)
            notice = SetlistSafetyMessages.restored
        } catch {
            let refusal = AccountRefusal(error)
            if refusal.status == 404 { notice = SetlistSafetyMessages.goneAlready } else { problem = SetlistSafetyMessages.restoreFailure(refusal) }
        }
        await load()
    }

    private func deleteForGood(_ list: DeletedSetlist) async {
        guard busyId == nil else { return }
        busyId = list.id; problem = nil; notice = nil
        defer { busyId = nil }
        do {
            try await rootViewModel.deleteSetlistForGood(list.setlistId)
            notice = SetlistSafetyMessages.deletedForGood
        } catch {
            let refusal = AccountRefusal(error)
            if refusal.status == 404 { notice = SetlistSafetyMessages.goneAlready } else { problem = SetlistSafetyMessages.forGoodFailure(refusal) }
        }
        await load()
    }
}
#endif
