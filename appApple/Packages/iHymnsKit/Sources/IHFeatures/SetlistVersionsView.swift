// SetlistVersionsView.swift
// IHFeatures
//
// ELI5: The "Earlier Versions" screen for one set list: the saved copies, newest first. Each can be previewed,
// and "Use This Version" puts it back, after first saving what the list says now, so you can come back to it
// from this same screen.
//
// DETAILED: #2300 phase A5, the Apple twin of the web's `renderVersionsScreen` / `_useVersion` (W6). iPhone,
// iPad, Mac and Vision only. "Use This Version" always asks first, and goes through
// `AppRootViewModel.useSetlistVersion`, which sends the current state to the account BEFORE the restore and
// refuses to restore if that send fails (rule #62). A site with no versions table answers `available: false`.
#if os(iOS) || os(macOS) || os(visionOS)
import IHAPI
import IHModels
import SwiftUI

struct SetlistVersionsView: View {
    let setlistId: String
    let setlistName: String
    let rootViewModel: AppRootViewModel

    @Environment(\.dismiss) private var dismiss

    private enum Phase { case loading, loaded(SetlistVersionsResult), failed(String) }

    @State private var phase: Phase = .loading
    @State private var notice: String?
    @State private var problem: String?
    @State private var isBusy = false
    @State private var confirming: SetlistVersion?

    var body: some View {
        NavigationStack {
            Form {
                Section { Text(setlistName).font(.footnote).foregroundStyle(.secondary) }
                ProfileResultSection(problem: problem, notice: notice)
                switch phase {
                case .loading:
                    Section { ProgressView().accessibilityLabel("Loading earlier versions") }
                case .failed(let message):
                    Section {
                        Text(message).ihProblemLabel(message)
                        Button("Try Again") { Task { await load() } }
                            .accessibilityHint("Loads the versions again.")
                    }
                case .loaded(let result):
                    if !result.available {
                        Section { Text(SetlistSafetyMessages.versionsNotAvailable) }
                    } else if result.versions.isEmpty {
                        Section { Text(SetlistSafetyMessages.versionsEmpty) }
                    } else {
                        ForEach(result.versions) { version in row(version) }
                    }
                }
            }
            .ihAnnounce(problem ?? notice)
            .navigationTitle(SetlistSafetyMessages.versionsTitle)
            .toolbar { ToolbarItem(placement: .cancellationAction) { Button("Done") { dismiss() } } }
            .alert(
                SetlistSafetyMessages.confirmUseVersionTitle,
                isPresented: Binding(get: { confirming != nil }, set: { if !$0 { confirming = nil } }),
                presenting: confirming
            ) { version in
                Button("Use This Version") { Task { await use(version) } }
                Button("Cancel", role: .cancel) {}
            } message: { _ in
                Text(SetlistSafetyMessages.confirmUseVersionMessage)
            }
            .task { await load() }
        }
        .ihProfileSheetSize()
    }

    private func row(_ version: SetlistVersion) -> some View {
        Section {
            VStack(alignment: .leading, spacing: 4) {
                Text(SetlistSafetyMessages.versionLabel(version)).font(.headline)
                Text("\(version.name) \u{00B7} \(SetlistSafetyMessages.songCount(version.songCount))").font(.footnote).foregroundStyle(.secondary)
                KeptCopyTime.text("Saved", version.savedAt).font(.footnote).foregroundStyle(.secondary)
            }
            .accessibilityElement(children: .combine)
            KeptSongsDisclosure(name: version.name, songs: version.songs)
            Button { confirming = version } label: { Label("Use This Version", systemImage: "clock.arrow.circlepath") }
                .disabled(isBusy)
                .accessibilityLabel("Use the version saved \(KeptCopyTime.date(version.savedAt).map { $0.formatted(date: .abbreviated, time: .shortened) } ?? "earlier")")
                .accessibilityHint("Asks first. What the list says now is saved first.")
        }
    }

    private func load() async {
        phase = .loading
        do { phase = .loaded(try await rootViewModel.loadSetlistVersions(setlistId)) }
        catch { phase = .failed(SetlistSafetyMessages.loadVersionsFailure(AccountRefusal(error))) }
    }

    private func use(_ version: SetlistVersion) async {
        guard !isBusy else { return }
        isBusy = true; problem = nil; notice = nil
        defer { isBusy = false }
        do {
            try await rootViewModel.useSetlistVersion(setlistId: setlistId, versionId: version.versionId)
            notice = SetlistSafetyMessages.versionUsed
        } catch {
            problem = SetlistSafetyMessages.useVersionFailure(error)
        }
        await load()
    }
}
#endif
