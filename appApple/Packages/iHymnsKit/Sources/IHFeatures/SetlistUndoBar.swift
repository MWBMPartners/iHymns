// SetlistUndoBar.swift
// IHFeatures
//
// ELI5: The "Deleted 'Sunday Service'. Undo" bar at the bottom of the set lists screen. It stays for ten
// seconds, and the Undo button is a real button, so VoiceOver, the keyboard and Switch Control reach it.
//
// DETAILED: #2300 phase A5. Reads `pendingSetlistDeletes`; the timer lives in the view model, not here, so
// leaving the screen does not change when the delete happens. VoiceOver is told the moment a delete starts.
#if os(iOS) || os(macOS) || os(visionOS)
import SwiftUI

struct SetlistUndoBar: View {
    let rootViewModel: AppRootViewModel

    var body: some View {
        if let latest = rootViewModel.pendingSetlistDeletes.last(where: { !$0.isCommitting }) {
            HStack(spacing: 12) {
                Text(SetlistSafetyMessages.deleted(latest.setlist.name))
                    .lineLimit(2)
                Spacer(minLength: 8)
                Button("Undo") { Task { await rootViewModel.undoDeleteSetlist(latest.id) } }
                    .buttonStyle(.borderedProminent)
                    .accessibilityLabel("Undo deleting \(latest.setlist.name)")
                    .accessibilityHint(SetlistSafetyMessages.undoHint)
            }
            .padding()
            .background(.regularMaterial, in: RoundedRectangle(cornerRadius: 12))
            .padding(.horizontal)
            .padding(.bottom, 8)
            .accessibilityElement(children: .contain)
            .onAppear { announce(latest.setlist.name) }
            .onChange(of: latest.id) { _, _ in announce(latest.setlist.name) }
        }
    }

    private func announce(_ name: String) {
        AccessibilityNotification.Announcement(SetlistSafetyMessages.deleted(name) + " " + SetlistSafetyMessages.undoHint).post()
    }
}
#endif
