// AppIconChoice.swift
// IHFeatures
//
// Copyright © 2026 MWBM Partners Ltd. All rights reserved.
//
// ELI5: In Settings on iPhone and iPad, a person can swap the burgundy app icon for a black-and-white one
// that is easier to see.
//
// DETAILED: D-221 (#2274). Apple offers no colour-blind icon style and no way for an icon to follow an
// accessibility setting, so the person chooses it here; it never switches on by itself. The system
// remembers the choice itself (`alternateIconName`), so nothing is stored or synced by the app, and it
// stays on this device. The alternate name must match `ASSETCATALOG_COMPILER_ALTERNATE_APPICON_NAMES`
// in the Xcode project; `tests/test-apple-app-icon.js` checks that.
// https://developer.apple.com/documentation/uikit/uiapplication/setalternateiconname(_:completionhandler:)
import SwiftUI

/// The icons a person can choose between.
enum IHAppIconChoice: String, CaseIterable, Sendable {
    case standard
    case highContrast

    /// The name the system knows this icon by; `nil` means the app's own (standard) icon.
    var alternateName: String? {
        switch self {
        case .standard: nil
        case .highContrast: "AppIcon-HighContrast"
        }
    }

    var title: String {
        switch self {
        case .standard: "Standard"
        case .highContrast: "High Contrast"
        }
    }

    /// Reads the system's current choice. A name this version does not know counts as the standard icon.
    init(alternateName: String?) {
        self = Self.allCases.first { $0.alternateName == alternateName } ?? .standard
    }

    static let explanation = "High Contrast is a black-and-white icon that is easier to pick out. "
        + "It works best with the light or dark icon style. It changes the icon on this device only."
    static let failure = "The icon could not be changed. Please try again."

    /// Posted after a change (`object`: did it work), so a row open in another window reads the system's choice again.
    static let didChange = Notification.Name("app.ihymns.appIconChoiceDidChange")
}

#if os(iOS)
import UIKit

/// The "App Icon" row in Settings, Appearance.
struct AppIconChoiceRow: View {
    @State private var choice = IHAppIconChoice.standard
    @State private var failed = false
    @State private var isChanging = false
    @Environment(\.scenePhase) private var scenePhase

    var body: some View {
        // Some devices and managed profiles do not allow another icon; show nothing there.
        if UIApplication.shared.supportsAlternateIcons {
            VStack(alignment: .leading, spacing: 4) {
                Picker("App Icon", selection: Binding(get: { choice }, set: { change(to: $0) })) {
                    ForEach(IHAppIconChoice.allCases, id: \.self) { option in
                        Text(option.title).tag(option)
                    }
                }
                .disabled(isChanging)
                // Read by VoiceOver as its own item, so the picker needs no hint saying the same thing.
                Text(failed ? IHAppIconChoice.failure : IHAppIconChoice.explanation)
                    .font(.caption)
                    .foregroundStyle(.secondary)
            }
            // The icon belongs to the whole app, so another iPad window may have changed it since this
            // row appeared. Side by side, both windows stay active, hence the notification as well.
            .onAppear { readSystemChoice() }
            .onChange(of: scenePhase) { _, phase in if phase == .active { readSystemChoice() } }
            .onReceive(NotificationCenter.default.publisher(for: IHAppIconChoice.didChange)) { note in
                // Another window changing it makes an earlier failure here out of date.
                if note.object as? Bool == true { failed = false }
                readSystemChoice()
            }
        }
    }

    private func readSystemChoice() {
        choice = IHAppIconChoice(alternateName: UIApplication.shared.alternateIconName)
    }

    private func change(to new: IHAppIconChoice) {
        guard !isChanging else { return }
        // Compare with what the system has, not with what this row last showed.
        guard new.alternateName != UIApplication.shared.alternateIconName else {
            failed = false
            return readSystemChoice()
        }
        isChanging = true
        failed = false
        Task { @MainActor in
            var succeeded = false
            do {
                // The system shows its own "You have changed the icon" notice.
                try await UIApplication.shared.setAlternateIconName(new.alternateName)
                succeeded = true
            } catch {
                failed = true
                AccessibilityNotification.Announcement(IHAppIconChoice.failure).post()
            }
            // Show what the system really has, not what was asked for.
            readSystemChoice()
            isChanging = false
            NotificationCenter.default.post(name: IHAppIconChoice.didChange, object: succeeded)
        }
    }
}
#endif
